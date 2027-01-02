import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { createPublicKey, verify, webcrypto } from "node:crypto";
import { describe, expect, it, vi } from "vitest";
import { assertButtonsLabelInName } from "./support/label-in-name-guard.mjs";

import {
	accessibleLabel,
	awayClashesAfterChange,
	awayClashesAfterNotice,
	awayDatesAddForm,
	awayDatesClashWarning,
	awayDatesPeriodList,
	awayDaysLabel,
	canonicalJson,
	clockDisagreesWithSite,
	createNotificationOfferController,
	dialogTabbableElements,
	emergencyInfoRequestAnswered,
	emergencyInfoRequestCard,
	notificationsSettingsCard,
	personalTerritoryCardTitle,
	personalTerritoryDetailSection,
	personalTerritoryDueBadge,
	personalTerritoryMapNodes,
	personalTerritoryRequestStatusCard,
	personalTerritoryReturnFlow,
	personalTerritoryViewState,
	renderLoadErrorState,
	shepherdingHouseholdPicker,
	shepherdingVisitorPicker,
	shepherdingVisitorText,
	enrollmentClaimDecision,
	buildFieldServiceOverseerPayload,
	fieldServiceMeetingForNotice,
	fieldServiceMeetingNoticeItem,
	fieldServiceMeetingsSection,
	fieldServiceOverseerDates,
	focusElement,
	focusSectionHeading,
	formFieldset,
	groupReportsTitle,
	hallDutyChoice,
	hallDutyOptions,
	hallDutyRequestValue,
	hallFillRequest,
	hasScope,
	isDefinitivePairingRejection,
	isTerritoryOnlyDevice,
	matchesConnectionRecoveryCandidate,
	matchesConnectedDevice,
	mountAccessibleModal,
	nameAccessibleDialog,
	normalizePairingCode,
	ownHallDutiesThisWeek,
	ownHallDutySentence,
	ownHallDutyWeeks,
	ownsConnectedRecord,
	ownsEnrollmentJournal,
	ownsRefreshJournal,
	parseAssignmentOverview,
	parseAssignmentSelfService,
	parseAwayDates,
	messagesForSavedCopy,
	messagesStillShowing,
	NOTICE_CATEGORY_LABELS,
	NOTICE_FILE_TYPES,
	noticeBoardRights,
	noticeFilesText,
	noticeProposalRequests,
	parseCongregationMessages,
	parseGroupLeader,
	parseHallDuties,
	parseNextPublicTalk,
	parseNoticeProposals,
	parseOwnNotices,
	parseOverviewFieldServiceMeetings,
	parseOverviewShepherdingVisits,
	parsePublisherNotices,
	parsePublisherRequests,
	parseScheduleRevisionHistory,
	parseScheduleUndoReceipt,
	parseSupportCopy,
	parsePublicTalkHospitality,
	publisherNoticeKindLabel,
	scheduleHistoryTargets,
	scheduleRestoreScope,
	scheduleRevisionLabel,
	formatWordPressUtcTime,
	parseFieldServiceMeetingsBundle,
	fieldServiceMeetingTypeLabel,
	fieldServiceRepeatLabel,
	fieldServiceWhenLabel,
	normalizeFieldServiceStartTime,
	nextFieldServiceOccurrence,
	buildFieldServiceArrangementSavePayload,
	buildFieldServiceDateSavePayload,
	parseShepherdingBundle,
	filterShepherdingCalls,
	shepherdingVisitorsLine,
	groupShepherdingHouseholds,
	buildShepherdingCallSavePayload,
	parseGroupVisitsBundle,
	parseGroupVisitsGenerateResponse,
	filterGroupVisits,
	suggestedGroupVisitStart,
	suggestedGroupVisitEnd,
	buildGroupVisitSavePayload,
	parseConnectLinksOverview,
	parseCreatedConnectLink,
	parseCreatedPublisherLink,
	parseCreatedWebCode,
	connectLinkOnSite,
	webAppAddressOnSite,
	groupedWebCode,
	webCodeShareText,
	revokeNameMatches,
	hospitalityGroupsText,
	OWN_GROUP_HOSPITALITY_TEXT,
	participantPairRequestBody,
	participantWebErrorMessage,
	preserveContainedFocus,
	runWithBusyButtonFocus,
	rawP256SignatureToDer,
	refreshFailureSettlement,
	settleRefreshFailure,
	shepherdingCompanionsText,
	shepherdingVisitsSection,
	SPECIAL_EVENT_TYPES,
	SPECIAL_EVENT_LABELS,
	SPECIAL_EVENT_NOTES_LIMIT,
	specialEventTypeLabel,
	parseOverviewSpecialEvents,
	specialEventsSection,
	parseScheduleSpecialEvents,
	specialEventsForWeek,
	specialEventsWeekBanners,
	parseSpecialEventItem,
	parseSpecialEventsBundle,
	specialEventCancelsText,
	filterSpecialEvents,
	buildSpecialEventSavePayload,
	shiftIsoDate,
	scheduleAssignmentIsMine,
	siteTimeText,
	validEnrollmentJournal,
	validateAdminProfile,
	validateAdminSession,
	validateDisconnectConfirmation,
	validateProfile,
	validateRotatedSession,
	validateSession,
	withoutInvisibleMarks,
	zoomLinkHref,
	createPdfShareController,
	deliverPdf,
	isJpegBytes,
	isPdfBytes,
	isS13FileName,
	issuableCardsForGroup,
	issuableCardsForRequest,
	parsePersonalTerritories,
	parsePersonalTerritoryReturn,
	parseTerritoryAssignmentResponse,
	parseTerritoryCard,
	parseTerritoryPortfolio,
	parseTerritoryRequestResponse,
	parseTerritoryRequests,
	parseTerritoryServantState,
	personalTerritoryRequestBody,
	s13FileName,
	shortSiteDate,
	siteDateFromUtc,
	territoryApproveBlocker,
	territoryApproveBody,
	territoryHolderText,
	territoryIssueBody,
	territoryRecordQuery,
	territoryReturnBody,
	specialTerritoryTypeLabel,
	territoryTypesInUse,
	TEXT_SCALE_STORAGE_KEY,
	TEXT_SCALES,
	normalizeTextScale,
	OFFLINE_COPY_PREF_KEY,
	OFFLINE_SNAPSHOT_MAX_AGE_MS,
	OFFLINE_SNAPSHOT_CLOCK_SKEW_MS,
	OFFLINE_SNAPSHOT_REWRITE_MS,
	OFFLINE_MAP_BATCH_LIMIT,
	OFFLINE_READ_TIMEOUT_MS,
	fetchWithTimeout,
	isOfflineSnapshotFresh,
	offlineAssignmentsCopy,
	offlineScheduleCopy,
	parseParticipantSchedule,
	rebaseScheduleToday,
	scheduleRoleLabel,
	scheduleSectionLabel,
	scheduleSectionsForWeek,
	scheduleShowsPartSection,
	scheduleWeekBounds,
	scheduleWeekRangeLabel,
	scheduleWeekStart,
	rebaseAssignmentOverview,
	shouldFallbackToOffline,
	formatOfflineBytes,
	formatSavedCopyTime,
	validateWebPushStatus,
	NOTIFICATION_BLOCKED_BROWSER_STEPS,
	NOTIFICATION_BLOCKED_STEPS,
	NOTIFICATION_OFFER_DISMISSED_KEY,
	NOTIFICATION_OFFER_PAUSE_MS,
	notificationBlockedCard,
	notificationOfferAfterStatus,
	notificationOfferCard,
	notificationOfferErrorText,
	notificationOfferPause,
	notificationOfferStep,
	parseInbox,
	formatInboxBadge,
	inboxButtonLabel,
	inboxCategoryLabel,
	parseEmergencyInfoConfirmation,
	parseEmergencyInfoRequest,
	parseSelfEmergencyInfo,
	buildSelfEmergencyInfoPayload,
	sameSelfEmergencyRecord,
	selfEmergencyNotSavedText,
	parseSelfReportsOverview,
	buildSelfReportPayload,
	DRAFT_BADGE,
	NOT_PUBLISHED_YET,
	SCHEDULE_DRAFT_ARCHIVED_TEXT,
	SCHEDULE_DRAFT_KINDS,
	SCHEDULE_DRAFT_NAMES,
	SCHEDULE_PUBLISH_UNCERTAIN_TEXT,
	classifySchedulePublishFailure,
	parseScheduleDraftDetail,
	parseScheduleDrafts,
	parseUnpublishedMonths,
	scheduleDraftNeed,
	scheduleDraftWords,
	scheduleMonthLabel,
	scheduleNotPublished,
	scheduleNotPublishedMonthText,
	scheduleNotPublishedText,
	scheduleOwnerMonth,
	schedulePublishWentThrough,
	schedulePublishWords,
	schedulePublishedText,
	unpublishedScheduleKinds,
	unpublishedScheduleMonths,
} from "../assets/participant-web-core-v1.mjs";

const revision = "a".repeat(64);

function item(overrides = {}) {
	return {
		id: "meeting:one:reader",
		occurrenceDate: "2030-01-10",
		type: "meeting_part",
		title: "Bible reading",
		role: "reader",
		roleLabel: "Reader",
		status: "active",
		contextLabel: null,
		previousDate: null,
		rescheduled: false,
		circuitVisit: false,
		bucket: "today",
		revision,
		...overrides,
	};
}

function response(items) {
	return {
		from: "2030-01-01",
		to: "2030-04-30",
		overview: {
			contractVersion: 1,
			generatedAt: "2030-01-10T08:30:00+02:00",
			timezone: "Africa/Johannesburg",
			from: "2030-01-01",
			to: "2030-04-30",
			today: "2030-01-10",
			weekStart: "2030-01-07",
			weekEnd: "2030-01-13",
			revision,
			items,
		},
	};
}

describe("participant web protocol helpers", () => {
	it("settles pairing only for exact WordPress rejection tuples", () => {
		for (const [status, code] of [
			[400, "clm_invalid_request"],
			[401, "clm_invalid_pairing"],
			[403, "clm_https_required"],
			[409, "clm_device_already_paired"],
			[409, "clm_pairing_target_inactive"],
			[413, "clm_too_large"],
			[415, "clm_unsupported_media_type"],
			[426, "clm_mobile_client_update_required"],
			[429, "clm_rate_limited"],
		]) {
			expect(isDefinitivePairingRejection(status, code)).toBe(true);
		}
		for (const [status, code] of [
			[400, ""],
			[401, "proxy_denied"],
			[403, ""],
			[403, "rest_forbidden"],
			[409, "clm_version_conflict"],
			[418, "proxy_denied"],
			[429, "unknown_error"],
			[500, "clm_internal_error"],
		]) {
			expect(isDefinitivePairingRejection(status, code)).toBe(false);
		}
	});

	it("builds the exact version-two participant web pairing request", () => {
		const body = participantPairRequestBody(
			"A".repeat(43),
			"public-key",
			"0.1.63-extra-version-text-that-is-truncated-safely"
		);

		expect(body).toStrictEqual({
			pairingCode: "A".repeat(43),
			pairingVersion: 2,
			mode: "participant",
			publicKey: "public-key",
			deviceName: "Participant web app",
			platform: "web",
			appVersion: "0.1.63-extra-version-text-that-is-trunca",
		});
		expect(Object.keys(body)).toStrictEqual([
			"pairingCode",
			"pairingVersion",
			"mode",
			"publicKey",
			"deviceName",
			"platform",
			"appVersion",
		]);
		expect(Object.isFrozen(body)).toBe(true);
	});

	it("replaces stale-client and server errors with safe web-specific guidance", () => {
		expect(participantWebErrorMessage(426, "Update the Android app.")).toMatch(
			/Close it completely and reopen it, or refresh this page/
		);
		expect(participantWebErrorMessage(503, "proxy details")).toBe(
			"The congregation server could not complete the request. Try again."
		);
		expect(participantWebErrorMessage(409, "The code expired.")).toBe(
			"The code expired."
		);
	});

	it("canonicalizes nested JSON exactly and rejects unsupported values", () => {
		expect(canonicalJson({ z: [3, { b: true, a: null }], a: "value" })).toBe(
			'{"a":"value","z":[3,{"a":null,"b":true}]}'
		);
		expect(() => canonicalJson({ unsafe: undefined })).toThrow(/Unsupported canonical JSON/);
	});

	it("converts WebCrypto raw P-256 signatures to OpenSSL-compatible DER", async () => {
		const keys = await webcrypto.subtle.generateKey(
			{ name: "ECDSA", namedCurve: "P-256" },
			true,
			["sign", "verify"]
		);
		const message = new TextEncoder().encode("participant-web-signature-contract");
		const raw = new Uint8Array(
			await webcrypto.subtle.sign({ name: "ECDSA", hash: "SHA-256" }, keys.privateKey, message)
		);
		const der = rawP256SignatureToDer(raw);
		const spki = await webcrypto.subtle.exportKey("spki", keys.publicKey);
		const publicKey = createPublicKey({
			key: Buffer.from(spki),
			format: "der",
			type: "spki",
		});

		expect(raw).toHaveLength(64);
		expect(der[0]).toBe(0x30);
		expect(verify("sha256", message, { key: publicKey, dsaEncoding: "der" }, der)).toBe(true);
		expect(() => rawP256SignatureToDer(new Uint8Array(63))).toThrow(/64 bytes/);
	});

	it("encodes zero and high-bit ECDSA integers without ambiguity", () => {
		expect(Array.from(rawP256SignatureToDer(new Uint8Array(64)))).toEqual([
			0x30, 0x06, 0x02, 0x01, 0x00, 0x02, 0x01, 0x00,
		]);
		const raw = new Uint8Array(64);
		raw[0] = 0x80;
		raw[32] = 0x7f;
		const der = rawP256SignatureToDer(raw);
		expect(Array.from(der.slice(0, 5))).toEqual([0x30, 0x45, 0x02, 0x21, 0x00]);
		expect(der[5]).toBe(0x80);
		expect(Array.from(der.slice(37, 40))).toEqual([0x02, 0x20, 0x7f]);
	});

	it("parses and derives only active overview counts", () => {
		const parsed = parseAssignmentOverview(response([
			item(),
			item({
				id: "service:one",
				occurrenceDate: "2030-01-12",
				type: "service",
				status: "cancelled",
				bucket: "thisWeek",
			}),
			item({
				id: "talk:one:chairman",
				occurrenceDate: "2030-02-03",
				type: "public_talk",
				status: "needs_review",
				bucket: "upcoming",
			}),
		]));

		expect(parsed.counts).toEqual({
			today: 1,
			restOfWeek: 0,
			thisWeek: 1,
			upcoming: 0,
			past: 0,
			cancelled: 1,
			needsReview: 1,
			total: 3,
		});
		expect(Object.isFrozen(parsed.items)).toBe(true);
	});

	it("accepts WordPress fixed-offset timezones without browser-specific Intl support", () => {
		const fixedOffsetResponse = response([item()]);
		fixedOffsetResponse.overview.timezone = "+02:00";
		expect(parseAssignmentOverview(fixedOffsetResponse).timezone).toBe("+02:00");
		fixedOffsetResponse.overview.timezone = "+13:99";
		expect(() => parseAssignmentOverview(fixedOffsetResponse)).toThrow(/timezone is invalid/);
	});

	it("rejects normalized calendar times and impossible RFC 3339 offsets", () => {
		for (const generatedAt of [
			"2030-02-31T08:30:00+02:00",
			"2030-01-10T24:00:00+02:00",
			"2030-01-10T08:60:00+02:00",
			"2030-01-10T08:30:60+02:00",
			"2030-01-10T08:30:00+14:01",
			"2030-01-10T08:30:00+24:00",
		]) {
			const invalid = response([item()]);
			invalid.overview.generatedAt = generatedAt;
			expect(() => parseAssignmentOverview(invalid), generatedAt).toThrow(/generation time/);
		}

		const precise = response([item()]);
		precise.overview.generatedAt = "2030-01-10T06:30:00.123456Z";
		expect(parseAssignmentOverview(precise).generatedAt).toBe(precise.overview.generatedAt);
	});

	it("rejects hidden direction and line controls without excluding international labels", () => {
		for (const title of [
			"First line\nSecond line",
			"Tabbed\tlabel",
			"Next\u0085line",
			"Trusted\u202Efdp.exe",
			"Isolated\u2066text\u2069",
		]) {
			expect(() => parseAssignmentOverview(response([item({ title })])), title).toThrow(/title/);
		}

		const international = "Frère André — שלום — مرحبًا";
		expect(parseAssignmentOverview(response([
			item({ title: international, roleLabel: international }),
		])).items[0].title).toBe(international);
	});

	it("rejects duplicate IDs, false buckets, and oversized overviews", () => {
		expect(() => parseAssignmentOverview(response([item(), item()]))).toThrow(/duplicate/);
		expect(() => parseAssignmentOverview(response([item({ bucket: "upcoming" })]))).toThrow(/bucket/);
		expect(() => parseAssignmentOverview(response(
			Array.from({ length: 1001 }, (_, index) => item({ id: `meeting:${index}:reader` }))
		))).toThrow(/too large/);
	});

	it("accepts the shipped mixed-case support-role IDs", () => {
		// Support_Roles::stored_id() permits /\A[a-z][A-Za-z0-9]{0,39}\z/ and the
		// shipped defaults are camelCase. One rejected item discards the entire
		// overview, so a participant with a support duty would see an empty app.
		for (const role of ["hallAttendant", "parkingAttendant1", "rovingMicLeft", "soundControl2"]) {
			const parsed = parseAssignmentOverview(response([
				item({ id: `support:one:${role}`, type: "support", role, roleLabel: "Hall attendant" }),
			]));

			expect(parsed.items[0].role).toBe(role);
		}

		expect(() => parseAssignmentOverview(response([item({ role: "1invalid role" })]))).toThrow(/role/);
	});

	it("matches schedule rows only by linked participant id", () => {
		expect(scheduleAssignmentIsMine("publisher-1", "publisher-1")).toBe(true);
		expect(scheduleAssignmentIsMine("publisher-1", "publisher-2")).toBe(false);
		expect(scheduleAssignmentIsMine(null, "publisher-1")).toBe(false);
		expect(scheduleAssignmentIsMine("publisher-1", "")).toBe(false);
		expect(scheduleAssignmentIsMine(" publisher-1 ", "publisher-1")).toBe(true);
	});

	it("keeps site-calendar date arithmetic stable over leap days", () => {
		expect(shiftIsoDate("2028-02-28", 1)).toBe("2028-02-29");
		expect(shiftIsoDate("2028-02-29", 1)).toBe("2028-03-01");
		expect(() => shiftIsoDate("2027-02-29", 1)).toThrow(/Invalid date/);
	});

	it("retains an exact pre-rotation rate limit and clears only its journal", () => {
		const privateKey = Object.freeze({ kind: "private-key" });
		const storageKey = Object.freeze({ kind: "storage-key" });
		const record = {
			schema: 1,
			state: "connected",
			deviceId: "device-web-1",
			privateKey,
			storageKey,
			sessionEnvelope: Object.freeze({ iv: "iv", ciphertext: "ciphertext" }),
			sessionVersion: 7,
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};

		const settlement = refreshFailureSettlement(record, 429, "clm_rate_limited");

		expect(settlement.retainConnection).toBe(true);
		expect(settlement.replacement).toEqual({
			...record,
			refreshStartedAt: null,
			refreshOwner: null,
			refreshLeaseUntil: 0,
		});
		expect(settlement.replacement.privateKey).toBe(privateKey);
		expect(settlement.replacement.storageKey).toBe(storageKey);
		expect(settlement.replacement.sessionEnvelope).toBe(record.sessionEnvelope);
		expect(settlement.replacement.sessionVersion).toBe(7);
	});

	it("passes the exact refresh settlement through the journal CAS boundary", async () => {
		const record = {
			state: "connected",
			deviceId: "device-web-1",
			sessionEnvelope: Object.freeze({ iv: "iv", ciphertext: "ciphertext" }),
			sessionVersion: 7,
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};
		const calls = [];
		const settleClaim = async (...args) => {
			calls.push(args);
			return true;
		};

		const retained = await settleRefreshFailure({
			record,
			status: 429,
			code: "clm_rate_limited",
			expectedVersion: 7,
			owner: "owner-one",
			deviceId: "device-web-1",
			settleClaim,
		});

		expect(retained).toEqual({ retainConnection: true, settled: true });
		expect(calls).toEqual([[
			7,
			"owner-one",
			"device-web-1",
			{
				...record,
				refreshStartedAt: null,
				refreshOwner: null,
				refreshLeaseUntil: 0,
			},
		]]);

		calls.length = 0;
		const recovery = {
			state: "recovery-required",
			recoveryReason: "refresh",
		};
		const removed = await settleRefreshFailure({
			record,
			status: 401,
			code: "clm_mobile_auth_failed",
			expectedVersion: 7,
			owner: "owner-one",
			deviceId: "device-web-1",
			settleClaim,
			uncertainReplacement: recovery,
		});

		expect(removed).toEqual({ retainConnection: false, settled: true });
		expect(calls).toEqual([[7, "owner-one", "device-web-1", recovery]]);
	});

	it("retains the server-proven non-rotating 503 refresh outcome", () => {
		const record = {
			state: "connected",
			deviceId: "device-web-1",
			sessionVersion: 7,
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};

		expect(refreshFailureSettlement(
			record,
			503,
			"clm_mobile_refresh_not_rotated"
		)).toEqual({
			retainConnection: true,
			replacement: {
				...record,
				refreshStartedAt: null,
				refreshOwner: null,
				refreshLeaseUntil: 0,
			},
		});
	});

	// WordPress may have rotated, but the new credentials never reached this
	// copy, so they were never used and the old refresh credential still
	// recovers the connection (see Mobile::refresh() on the server).
	it.each([
		["no answer arrived", undefined, undefined, true],
		["the request timed out before an answer", undefined, "", true],
		["WordPress failed", 500, "clm_internal_error", false],
		["the gateway failed", 502, "", false],
		["WordPress was unavailable", 503, "", false],
		["the gateway timed out", 504, "", false],
	])("keeps the connection to try again when %s", (_name, status, code, unanswered) => {
		const record = {
			state: "connected",
			deviceId: "device-web-1",
			sessionVersion: 7,
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};

		expect(refreshFailureSettlement(record, status, code, unanswered)).toEqual({
			retainConnection: true,
			replacement: {
				...record,
				refreshStartedAt: null,
				refreshOwner: null,
				refreshLeaseUntil: 0,
			},
		});
	});

	it("reports a failed journal settlement without retaining ambiguous state", async () => {
		const rejected = await settleRefreshFailure({
			record: { refreshStartedAt: "2030-01-10T08:30:00.000Z" },
			status: 429,
			code: "clm_rate_limited",
			expectedVersion: 7,
			owner: "owner-one",
			deviceId: "device-web-1",
			settleClaim: async () => {
				throw new Error("IndexedDB unavailable");
			},
		});

		expect(rejected).toEqual({ retainConnection: true, settled: false });
	});

	it.each([
		[401, ""],
		[401, "rest_not_logged_in"],
		[403, "clm_forbidden"],
		[408, ""],
		[429, "another_rate_limit"],
		[200, ""],
		[201, "local_unexpected_success_status"],
		[600, ""],
		[undefined, undefined],
	])("keeps the connection for proxy, firewall, captive-portal, and unexpected refresh answers (%s, %s)", (status, code) => {
		const record = {
			state: "connected",
			deviceId: "device-web-1",
			sessionVersion: 7,
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};
		const cleared = {
			...record,
			refreshStartedAt: null,
			refreshOwner: null,
			refreshLeaseUntil: 0,
		};

		expect(refreshFailureSettlement(record, status, code)).toEqual({
			retainConnection: true,
			replacement: cleared,
		});
		expect(refreshFailureSettlement(record, status, code, false)).toEqual({
			retainConnection: true,
			replacement: cleared,
		});
	});

	it("ends the connection only on answered 401 clm_mobile_auth_failed with a matching clock", () => {
		const record = {
			state: "connected",
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};

		expect(refreshFailureSettlement(record, 401, "clm_mobile_auth_failed")).toEqual({
			retainConnection: false,
			replacement: null,
		});
		expect(refreshFailureSettlement(record, 401, "clm_mobile_auth_failed", false, false)).toEqual({
			retainConnection: false,
			replacement: null,
		});
	});

	it("tells a wrong clock from the answer's Date header, a minute inside what WordPress allows", () => {
		const sent = Date.UTC(2030, 0, 10, 8, 30);
		const date = (difference) => new Date(sent + difference).toUTCString();
		for (const difference of [240_000, -240_000, 3_600_000, -86_400_000]) {
			expect(clockDisagreesWithSite(date(difference), [sent])).toBe(true);
			// Corrected on the way, or put wrong: one of the two moments is enough.
			expect(clockDisagreesWithSite(date(difference), [sent, sent + difference])).toBe(true);
			expect(clockDisagreesWithSite(date(0), [sent, sent + difference])).toBe(true);
		}
		for (const header of [date(0), date(239_000), date(-239_000), null, undefined, "", "yesterday"]) {
			expect(clockDisagreesWithSite(header, [sent, sent + 400])).toBe(false);
		}
	});

	it("keeps the connection for a wrong clock on 401 clm_mobile_auth_failed only when clockWrong is literal true", async () => {
		const record = { state: "connected", refreshStartedAt: "2030-01-10T08:30:00.000Z", refreshOwner: "owner-one", refreshLeaseUntil: 123456 };
		const cleared = { state: "connected", refreshStartedAt: null, refreshOwner: null, refreshLeaseUntil: 0 };
		expect(refreshFailureSettlement(record, 401, "clm_mobile_auth_failed", false, true)).toEqual({ retainConnection: true, replacement: cleared });
		for (const clockWrong of [false, 1, "true", {}, null]) {
			expect(refreshFailureSettlement(record, 401, "clm_mobile_auth_failed", false, clockWrong)).toEqual({
				retainConnection: false,
				replacement: null,
			});
		}

		const calls = [];
		const settled = await settleRefreshFailure({
			record, status: 401, code: "clm_mobile_auth_failed", clockWrong: true, expectedVersion: 7, owner: "owner-one", deviceId: "device-web-1",
			settleClaim: async (...args) => calls.push(args), uncertainReplacement: { state: "recovery-required" },
		});
		expect(settled).toEqual({ retainConnection: true, settled: true });
		expect(calls).toEqual([[7, "owner-one", "device-web-1", cleared]]);
	});

	it("treats only a literal true as an unanswered refresh on 401 clm_mobile_auth_failed", () => {
		const record = {
			state: "connected",
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
			refreshOwner: "owner-one",
			refreshLeaseUntil: 123456,
		};
		expect(refreshFailureSettlement(record, 401, "clm_mobile_auth_failed", true)).toEqual({
			retainConnection: true,
			replacement: {
				...record,
				refreshStartedAt: null,
				refreshOwner: null,
				refreshLeaseUntil: 0,
			},
		});
		for (const unanswered of [false, 1, "true", {}, null]) {
			expect(refreshFailureSettlement(
				record,
				401,
				"clm_mobile_auth_failed",
				unanswered
			)).toEqual({
				retainConnection: false,
				replacement: null,
			});
		}
	});

	it("matches a refresh journal only to its exact device, version, and owner", () => {
		const journal = {
			state: "connected",
			deviceId: "device-web-1",
			sessionVersion: 7,
			refreshOwner: "owner-one",
			refreshStartedAt: "2030-01-10T08:30:00.000Z",
		};
		expect(ownsRefreshJournal(journal, 7, "owner-one", "device-web-1")).toBe(true);
		expect(ownsRefreshJournal(journal, 8, "owner-one", "device-web-1")).toBe(false);
		expect(ownsRefreshJournal(journal, 7, "owner-two", "device-web-1")).toBe(false);
		expect(ownsRefreshJournal(journal, 7, "owner-one", "device-web-2")).toBe(false);
		expect(ownsRefreshJournal({ ...journal, refreshStartedAt: null }, 7, "owner-one", "device-web-1")).toBe(false);
	});

	it("matches an enrollment journal only to its exact schema, origin, and owner", () => {
		const journal = {
			schema: 1,
			state: "provisional",
			origin: "https://congregation.example",
			deviceId: "",
			sessionVersion: 0,
			enrollmentOwner: "owner-one",
			enrollmentStartedAt: "2030-01-10T08:30:00.000Z",
			enrollmentLeaseUntil: 1_894_287_060_000,
		};
		expect(ownsEnrollmentJournal(journal, 1, "owner-one", journal.origin)).toBe(true);
		expect(ownsEnrollmentJournal(journal, 2, "owner-one", journal.origin)).toBe(false);
		expect(ownsEnrollmentJournal(journal, 1, "owner-two", journal.origin)).toBe(false);
		expect(ownsEnrollmentJournal(journal, 1, "owner-one", "https://other.example")).toBe(false);
		expect(ownsEnrollmentJournal({ ...journal, state: "connected" }, 1, "owner-one", journal.origin)).toBe(false);
		expect(ownsEnrollmentJournal({ ...journal, deviceId: "device-web-1" }, 1, "owner-one", journal.origin)).toBe(false);
		expect(ownsEnrollmentJournal({ ...journal, enrollmentStartedAt: null }, 1, "owner-one", journal.origin)).toBe(false);
	});

	it("accepts only the exact disconnect confirmation contract", () => {
		expect(validateDisconnectConfirmation({ success: true })).toEqual({ success: true });
		for (const invalid of [
			null,
			{},
			[],
			{ success: false },
			{ success: true, extra: "not allowed" },
		]) {
			expect(() => validateDisconnectConfirmation(invalid)).toThrow(
				"WordPress did not confirm that this device was disconnected."
			);
		}
	});

	it("allows only empty or expired enrollment state to be claimed", () => {
		const now = 1_894_287_000_000;
		const origin = "https://congregation.example";
		const maximumLease = 60_000;
		const journal = {
			schema: 1,
			state: "provisional",
			origin,
			deviceId: "",
			publicKeySpki: "AA==",
			sessionEnvelope: null,
			sessionVersion: 0,
			refreshStartedAt: null,
			refreshOwner: null,
			refreshLeaseUntil: 0,
			connectionOwner: null,
			enrollmentStartedAt: new Date(now).toISOString(),
			enrollmentOwner: "A".repeat(24),
			enrollmentLeaseUntil: now + maximumLease,
		};
		const decide = (record) => enrollmentClaimDecision(
			record,
			now,
			1,
			origin,
			maximumLease
		);

		expect(decide(null)).toBe("claim");
		const expiredStartedAt = now - maximumLease - 1;
		const expired = {
			...journal,
			enrollmentStartedAt: new Date(expiredStartedAt).toISOString(),
			enrollmentLeaseUntil: expiredStartedAt + maximumLease,
		};
		expect(validEnrollmentJournal(expired, 1, origin, now, maximumLease)).toBe(true);
		expect(decide(expired)).toBe("claim");
		expect(decide(journal)).toBe("busy");
		expect(decide({
			...journal,
			enrollmentLeaseUntil: now + maximumLease + 1,
		})).toBe("blocked");
		expect(decide({
			...journal,
			enrollmentStartedAt: new Date(now).toUTCString(),
		})).toBe("blocked");
		expect(decide({ state: "connected" })).toBe("connected");
		expect(decide({ state: "unexpected" })).toBe("blocked");
		expect(decide("damaged")).toBe("blocked");
	});

	it("prevents a stale pairing or disconnect from matching a newer device", () => {
		const connection = {
			schema: 1,
			state: "connected",
			origin: "https://congregation.example",
			deviceId: "device-b",
			sessionVersion: 1,
			connectionOwner: "owner-b",
		};
		expect(ownsConnectedRecord(
			connection,
			1,
			"owner-b",
			connection.origin,
			"device-b"
		)).toBe(true);
		expect(ownsConnectedRecord(
			connection,
			1,
			"owner-a",
			connection.origin,
			"device-a"
		)).toBe(false);
		expect(matchesConnectedDevice(connection, 1, connection.origin, "device-b")).toBe(true);
		expect(matchesConnectedDevice(connection, 1, connection.origin, "device-a")).toBe(false);
		expect(matchesConnectedDevice({
			...connection,
			state: "provisional",
			deviceId: "",
		}, 1, connection.origin, "device-a")).toBe(false);
	});

	it("matches only the exact connected record inspected for local recovery", () => {
		const candidate = {
			schema: 0,
			state: "connected",
			origin: "https://congregation.example",
			deviceId: "device-old",
			publicKeySpki: "old-public-key",
			sessionEnvelope: { iv: "old-iv", ciphertext: "old-ciphertext" },
			sessionVersion: 1,
			refreshStartedAt: null,
			refreshOwner: null,
			refreshLeaseUntil: 0,
			connectionOwner: "owner-old",
			enrollmentStartedAt: null,
			enrollmentOwner: null,
			enrollmentLeaseUntil: 0,
		};
		expect(matchesConnectionRecoveryCandidate({ ...candidate }, candidate)).toBe(true);
		expect(matchesConnectionRecoveryCandidate({
			...candidate,
			schema: 1,
			deviceId: "device-new",
			connectionOwner: "owner-new",
			publicKeySpki: "new-public-key",
			sessionEnvelope: { iv: "new-iv", ciphertext: "new-ciphertext" },
		}, candidate)).toBe(false);
		expect(matchesConnectionRecoveryCandidate({
			...candidate,
			state: "provisional",
			deviceId: "",
		}, candidate)).toBe(false);
		expect(matchesConnectionRecoveryCandidate({
			...candidate,
			sessionVersion: 2,
		}, candidate)).toBe(false);
		expect(matchesConnectionRecoveryCandidate(
			{ ...candidate, sessionEnvelope: [] },
			{ ...candidate, sessionEnvelope: [] }
		)).toBe(true);
		expect(matchesConnectionRecoveryCandidate(
			{ ...candidate, sessionEnvelope: { iv: "new", ciphertext: "valid-shape" } },
			{ ...candidate, sessionEnvelope: [] }
		)).toBe(false);
		const provisional = {
			...candidate,
			state: "provisional",
			deviceId: "",
			sessionEnvelope: null,
			sessionVersion: 0,
			refreshStartedAt: null,
			refreshOwner: null,
			refreshLeaseUntil: 0,
			connectionOwner: null,
			enrollmentStartedAt: "2030-01-10T08:30:00.000Z",
			enrollmentOwner: "A".repeat(24),
			enrollmentLeaseUntil: 1_894_287_060_000,
		};
		expect(matchesConnectionRecoveryCandidate(
			{ ...provisional },
			provisional
		)).toBe(true);
		expect(matchesConnectionRecoveryCandidate(
			{ ...provisional, enrollmentOwner: "B".repeat(24) },
			provisional
		)).toBe(false);
		expect(matchesConnectionRecoveryCandidate(candidate, provisional)).toBe(false);
		const recovery = {
			schema: 1,
			state: "recovery-required",
			origin: candidate.origin,
			recoveryReason: "pairing",
			recoveryCreatedAt: "2030-01-10T08:30:00.000Z",
			recoveryId: "A".repeat(24),
		};
		expect(matchesConnectionRecoveryCandidate({ ...recovery }, recovery)).toBe(true);
		expect(matchesConnectionRecoveryCandidate({
			...recovery,
			recoveryId: "B".repeat(24),
		}, recovery)).toBe(false);
		expect(matchesConnectionRecoveryCandidate({
			...recovery,
			recoveryReason: "refresh",
		}, recovery)).toBe(false);
	});

	it("preserves case in one-time codes and accepts only narrow web sessions", () => {
		const code = `${"Ab_9-".repeat(8)}Ab_`;
		expect(code).toHaveLength(43);
		expect(normalizePairingCode(` ${code.slice(0, 20)}\n${code.slice(20)} `)).toBe(code);

		// Short web codes (since plugin 0.1.221) are read as WordPress reads them.
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-web-pairing-codes-v1.json"), "utf8"),
		);
		expect(fixture.cases.length).toBeGreaterThan(15);
		for (const entry of fixture.cases) {
			if (entry.canonical === null) {
				expect(() => normalizePairingCode(entry.input), entry.name).toThrow(
					"Enter the 12-character code from your administrator.",
				);
			} else {
				expect(normalizePairingCode(entry.input), entry.name).toBe(entry.canonical);
			}
		}
		expect(fixture.alphabet).toBe("0123456789ABCDEFGHJKMNPQRSTVWXYZ");
		expect(fixture.grouped.display).toBe(fixture.grouped.code.match(/.{4}/g).join("-"));
		expect(normalizePairingCode(fixture.grouped.display)).toBe(fixture.grouped.code);
		expect(() => normalizePairingCode(null)).toThrow();

		const session = {
			deviceId: "device-web-1",
			mode: "participant",
			scopes: ["session:self", "assignments:self"],
			accessToken: "A".repeat(43),
			accessExpiresAt: "2030-01-10 09:00:00",
			refreshToken: "B".repeat(43),
			refreshExpiresAt: "2030-02-10 09:00:00",
		};
		expect(validateSession(session)).toMatchObject({
			deviceId: "device-web-1",
			mode: "participant",
		});
		expect(() => validateSession({
			...session,
			scopes: ["schedule:read", "assignments:self"],
		})).toThrow(/not created for the participant web app/);
		expect(() => validateSession({
			...session,
			refreshToken: session.accessToken,
		})).toThrow(/Invalid connection credentials/);
		expect(() => validateSession({
			...session,
			refreshExpiresAt: session.accessExpiresAt,
		})).toThrow(/must outlive/);

		expect(validateProfile({
			deviceId: session.deviceId,
			mode: "participant",
			scopes: session.scopes,
			participant: {
				participantId: "participant-1",
				displayName: "Example Participant",
			},
			canManageShepherding: true,
		}, session.deviceId)).toMatchObject({
			participant: { displayName: "Example Participant" },
			canManageShepherding: true,
		});
		expect(() => validateProfile({
			deviceId: "another-device",
			mode: "participant",
			scopes: session.scopes,
			participant: { participantId: null, displayName: null },
		}, session.deviceId)).toThrow(/different device/);
	});

	it("requires both refreshed credentials to be new across the prior token pair", () => {
		const previous = validateSession({
			deviceId: "device-web-1",
			mode: "participant",
			scopes: ["session:self", "assignments:self"],
			accessToken: "A".repeat(43),
			accessExpiresAt: "2030-01-10 09:00:00",
			refreshToken: "B".repeat(43),
			refreshExpiresAt: "2030-02-10 09:00:00",
		});
		const rotated = validateSession({
			...previous,
			accessToken: "C".repeat(43),
			accessExpiresAt: "2030-01-11 09:00:00",
			refreshToken: "D".repeat(43),
			refreshExpiresAt: "2030-02-11 09:00:00",
		});

		expect(validateRotatedSession(previous, rotated)).toBe(rotated);
		for (const [field, credential] of [
			["accessToken", previous.accessToken],
			["accessToken", previous.refreshToken],
			["refreshToken", previous.accessToken],
			["refreshToken", previous.refreshToken],
		]) {
			expect(() => validateRotatedSession(
				previous,
				{ ...rotated, [field]: credential }
			)).toThrow(/did not rotate both connection credentials/);
		}
	});

	it("reads the notice board as the shared fixture has it", () => {
		const board = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-board-v1.json"), "utf8"));
		const [letter, cleaning] = parseCongregationMessages(board.sender);
		expect(letter).toMatchObject({ title: "Letter from the branch", audienceType: "elders", isPinned: true });
		expect(letter.attachments).toEqual([{ ...board.sender.messages[0].attachments[0], createdAt: "" }]);
		expect(cleaning).toMatchObject({ isStanding: true, audienceType: "group", audienceGroupId: 4, audienceLabel: "Group 3" });
		expect(Object.keys(NOTICE_CATEGORY_LABELS)).toEqual(board.limits.categories);
		expect(messagesForSavedCopy(board.sender).messages.map((notice) => notice.id)).toEqual(["notice-2"]);
		expect(parseCongregationMessages(board.olderApps)).toHaveLength(2);
	});

	it("reads a notice that is only a title and a document without the words for older apps, also from the saved copy", () => {
		const read = (name) => JSON.parse(readFileSync(resolve(process.cwd(), `contracts/fixtures/${name}`), "utf8")).documentOnly;
		const { message } = read("mobile-notice-board-v1.json");
		const [notice] = parseCongregationMessages({ messages: [message] });
		expect(notice).toMatchObject({ title: message.title, body: "", attachments: [{ fileName: "Announcements.pdf" }] });
		expect(noticeFilesText(notice.attachments)).toBe("PDF document");
		// The saved copy is WordPress's own answer, encrypted as JSON.
		const saved = JSON.parse(JSON.stringify(messagesForSavedCopy({ messages: [message] })));
		expect(parseCongregationMessages(saved)).toEqual([notice]);
		// Only noText says so: the same words in another notice are somebody's.
		const { noText, ...written } = message;
		expect(noText).toBe(true);
		expect(parseCongregationMessages({ messages: [written] })[0].body).toBe(message.body);

		const { elder, withFile } = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-proposals-v1.json"), "utf8"));
		const [waiting, fresh] = parseNoticeProposals({ ...elder, waiting: [read("mobile-notice-proposals-v1.json").waiting, withFile.waiting] }).waiting;
		expect([waiting.body, waiting.current.body, fresh.body]).toEqual(["", "", ""]);
	});

	it("reads who sends and who approves notices from the board, and nothing on an older plugin", () => {
		const board = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-board-v1.json"), "utf8"));
		expect(noticeBoardRights(board.sender)).toEqual({ canPropose: false, canApprove: true });
		expect(noticeBoardRights({ messages: [], canSend: false, version: "a".repeat(32), canPropose: true })).toEqual({ canPropose: true, canApprove: false });
		for (const older of [null, undefined, board.olderApps, { canPropose: "true", canApprove: 1 }]) {
			expect(noticeBoardRights(older)).toEqual({ canPropose: false, canApprove: false });
		}
	});

	it("reads the notices for approval as the shared fixture has them", async () => {
		const proposals = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-proposals-v1.json"), "utf8"));
		for (const who of ["elder", "approver"]) {
			const { contractVersion, attachmentsEnabled, attachmentsSetupMessage, attachmentMaxBytes, attachmentMaxTotalBytes, maxAttachments, acceptedAttachmentTypes, ...answer } = proposals[who];
			expect(contractVersion).toBe(1);
			// Only who sends adds files.
			answer.fileLimits = who === "approver" ? null : {
				filesEnabled: attachmentsEnabled, filesSetupMessage: attachmentsSetupMessage, maxFiles: maxAttachments, maxFileBytes: attachmentMaxBytes, maxTotalBytes: attachmentMaxTotalBytes,
			};
			if (who === "elder") expect(NOTICE_FILE_TYPES.split(",")).toEqual(acceptedAttachmentTypes);
			expect(parseNoticeProposals(proposals[who])).toEqual(answer);
			// Keys of a later plugin are not in the way.
			const later = structuredClone({ ...proposals[who], later: 1 });
			for (const row of [...later.waiting, ...later.answered, ...later.groups, ...later.notices]) row.later = { more: true };
			expect(parseNoticeProposals(later)).toEqual(answer);
		}

		const asked = [];
		const requests = noticeProposalRequests(async (method, route, body) => {
			asked.push([method, `/clm-mobile/v1/${route}`, body]);
			return proposals.elder;
		});
		expect((await requests.list()).waiting).toHaveLength(1);
		await requests.send(proposals.sendNew);
		await requests.withdraw("a-1");
		await requests.approve("a-1", []);
		await requests.approve("a-1", ["file-7"]);
		await requests.decline("a-1", "");
		expect(asked).toEqual([
			["GET", proposals.routes.list.path, null],
			["POST", proposals.routes.send.path, proposals.sendNew],
			...[["withdraw", null], ["approve", null], ["approve", proposals.withFile.approve], ["decline", null]]
				.map(([action, body]) => ["POST", proposals.routes[action].path.replace("{id}", "a-1"), body]),
		]);
	});

	it("leaves out a notice for approval it cannot show, and refuses an answer that is none", () => {
		const { approver } = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-proposals-v1.json"), "utf8"));
		const [fresh, change] = approver.waiting;
		const shown = (waiting) => parseNoticeProposals({ ...approver, waiting }).waiting.map(({ id }) => id);
		for (const broken of [
			null, [], { ...fresh, id: "../x" }, { ...fresh, kind: "later" }, { ...fresh, title: "" }, { ...fresh, body: "a".repeat(4001) },
			{ ...fresh, expiryDays: "14" }, { ...fresh, createdAt: "2030-01-10" }, { ...fresh, authorName: "Two\nlines" },
			{ ...change, noticeId: null }, { ...change, current: { ...change.current, body: "" } }, { ...fresh, attachments: [{ id: "file-7" }] },
		]) {
			expect(shown([broken, { ...fresh, id: "still-here" }])).toEqual(["still-here"]);
		}
		expect(shown([fresh, fresh])).toEqual([fresh.id]);
		// A notice that is off the board, one without a title, and an audience a later plugin adds.
		const read = parseNoticeProposals({
			...approver,
			waiting: [{ ...change, current: null, outdated: true, audienceType: "overseers" }, { ...change, id: "second", current: { ...change.current, title: "", expiresAt: null, isStanding: true } }],
		}).waiting;
		expect(read[0]).toMatchObject({ current: null, outdated: true, audienceType: "elders" });
		expect(read[1].current).toMatchObject({ title: "", expiresAt: null, isStanding: true });
		expect(parseNoticeProposals({ ...approver, answered: [{ ...approver.answered[0], status: "withdrawn" }, { ...approver.answered[0], resolvedByName: null }] }).answered)
			.toMatchObject([{ status: "declined", resolvedByName: "" }]);

		for (const bad of [
			null, [], {}, { ...approver, contractVersion: 2 }, { ...approver, answeredDays: 0 }, { ...approver, waiting: undefined },
			{ ...approver, waiting: Array.from({ length: 201 }, () => fresh) }, { ...approver, answered: {} }, { ...approver, groups: null }, { ...approver, notices: "" },
		]) {
			expect(() => parseNoticeProposals(bad)).toThrow();
		}
	});

	it("knows the Inbox updates about notices for approval", () => {
		const { inbox } = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-notice-proposals-v1.json"), "utf8"));
		const items = inbox.kinds.map((kind, index) => ({
			id: `n-${index}`, kind, category: inbox.category, title: "Notice board", body: "Open the notice board.",
			targetTab: "assignments", createdAt: "2030-01-10 09:00:00", readAt: null,
		}));
		const read = parseInbox({ items, unreadCount: 3, version: "a".repeat(64) }).items;
		expect(read.map(({ kind }) => kind)).toEqual(inbox.kinds);
		expect(read.map(({ category }) => inboxCategoryLabel(category))).toEqual(["Notice board", "Notice board", "Notice board"]);
	});

	it("accepts congregation messages and rejects anything it could not show safely", () => {
		const message = (overrides = {}) => ({
			id: "m-1",
			body: "Meeting moved to 7 pm.\nBring a friend.",
			authorName: "Josh Rowan",
			createdAt: "2030-01-10 09:00:00",
			expiresAt: "2030-01-17 09:00:00",
			mine: false,
			...overrides,
		});

		const parsed = parseCongregationMessages({ messages: [message(), message({ id: "m-2" })], canSend: false, version: "a".repeat(32) });
		expect(parsed).toEqual([
			{
				id: "m-1",
				title: "",
				body: "Meeting moved to 7 pm.\nBring a friend.",
				category: "general",
				isPinned: false,
				isStanding: false,
				audienceType: "all",
				audienceGroupId: null,
				audienceLabel: "",
				authorName: "Josh Rowan",
				createdAt: "2030-01-10 09:00:00",
				updatedAt: null,
				expiresAt: "2030-01-17 09:00:00",
				attachments: [],
				mine: false,
			},
			{
				id: "m-2",
				title: "",
				body: "Meeting moved to 7 pm.\nBring a friend.",
				category: "general",
				isPinned: false,
				isStanding: false,
				audienceType: "all",
				audienceGroupId: null,
				audienceLabel: "",
				authorName: "Josh Rowan",
				createdAt: "2030-01-10 09:00:00",
				updatedAt: null,
				expiresAt: "2030-01-17 09:00:00",
				attachments: [],
				mine: false,
			},
		]);
		expect(Object.isFrozen(parsed[0])).toBe(true);
		expect(parseCongregationMessages({ messages: [] })).toEqual([]);
		// Structured Notice Board notice with encrypted PDF attachment.
		const structured = parseCongregationMessages({
			messages: [
				message({
					id: "board-1",
					title: "Monthly Accounts",
					category: "accounts",
					isPinned: true,
					isStanding: true,
					audienceType: "elders",
					audienceLabel: "Elders",
					attachments: [{ id: "att-1", fileName: "accounts.pdf", mimeType: "application/pdf", byteSize: 4096, createdAt: "2030-01-10 09:00:00" }],
				}),
			],
		});
		expect(structured[0].title).toBe("Monthly Accounts");
		expect(structured[0].category).toBe("accounts");
		expect(structured[0].isPinned).toBe(true);
		expect(structured[0].isStanding).toBe(true);
		expect(structured[0].attachments).toHaveLength(1);
		expect(structured[0].attachments[0].mimeType).toBe("application/pdf");
		// 4,000 characters, counted the way WordPress counts them.
		expect(parseCongregationMessages({ messages: [message({ body: "😀".repeat(4000) })] })[0].body).toHaveLength(8000);

		// An audience a later version adds is a limited one, so it is not saved either.
		const known = message({ id: "m-1", audienceType: "pioneers" });
		const answer = { messages: [message(), known, message({ id: "m-2", audienceType: "elders" }), message({ id: "m-3", audienceType: "overseers" })], canSend: true };
		answer.messages[0].id = "m-0";
		expect(parseCongregationMessages(answer).map((item) => item.audienceType)).toEqual(["all", "pioneers", "elders", "elders"]);
		expect(messagesForSavedCopy(answer)).toEqual({ messages: [answer.messages[0], known] });
		expect(messagesForSavedCopy(null)).toEqual({ messages: [] });

		const dated = parseCongregationMessages({ messages: [message(), message({ id: "m-2", isStanding: true })] });
		const end = Date.parse("2030-01-17T09:00:00Z");
		expect(messagesStillShowing(dated, end - 1)).toHaveLength(2);
		expect(messagesStillShowing(dated, end).map((item) => item.id)).toEqual(["m-2"]);

		for (const bad of [
			null,
			[],
			{ messages: "nope" },
			{ messages: Array.from({ length: 51 }, (_, index) => message({ id: `m-${index}` })) },
			{ messages: [message(), message()] },
			{ messages: [message({ id: "../x" })] },
			{ messages: [message({ title: "a".repeat(121) })] },
			{ messages: [message({ body: "" })] },
			{ messages: [message({ body: "   " })] },
			{ messages: [message({ body: "a".repeat(4001) })] },
			{ messages: [message({ body: "bad\u202eltr" })] },
			{ messages: [message({ body: "tab\there" })] },
			{ messages: [message({ authorName: "Two\nlines" })] },
			{ messages: [message({ authorName: 42 })] },
			{ messages: [message({ createdAt: "2030-01-10T09:00:00Z" })] },
			{ messages: [message({ attachments: [{ id: "att-1", fileName: "evil.html", mimeType: "text/html", byteSize: 100 }] })] },
		]) {
			expect(() => parseCongregationMessages(bad)).toThrow();
		}
	});
});

describe("the congregation's next public talk", () => {
	const hospitality = { canOffer: true, arranged: false, mine: false };
	const talk = (overrides = {}) => ({
		id: "talk-1",
		date: "2030-04-14",
		talkNumber: 23,
		title: "Who Really Rules the World?",
		speakerName: "Vic Visitor",
		isLocal: false,
		hospitality,
		...overrides,
	});

	it("parses the talk and its hospitality", () => {
		// A plugin older than 0.1.192 names no groups: anyone may offer.
		expect(parseNextPublicTalk(talk())).toEqual(talk({ livestream: null, hospitality: { ...hospitality, groups: [] } }));
		expect(Object.isFrozen(parseNextPublicTalk(talk()))).toBe(true);
		expect(parseNextPublicTalk(null)).toBeNull();
		expect(parseNextPublicTalk(undefined)).toBeNull();
	});

	it("allows the details that are not known yet", () => {
		const unknown = parseNextPublicTalk(talk({ talkNumber: null, title: "", speakerName: "" }));
		expect(unknown.talkNumber).toBeNull();
		expect(unknown.title).toBe("");
		expect(unknown.speakerName).toBe("");
	});

	it("counts characters, not UTF-16 units, against the server's limits", () => {
		expect(parseNextPublicTalk(talk({ title: "😀".repeat(200) })).title).toHaveLength(400);
		expect(() => parseNextPublicTalk(talk({ title: "😀".repeat(201) }))).toThrow(/title/);
		expect(parseNextPublicTalk(talk({ speakerName: "a".repeat(201) })).speakerName).toHaveLength(201);
		expect(() => parseNextPublicTalk(talk({ speakerName: "a".repeat(202) }))).toThrow(/speaker/);
	});

	it.each([
		["a bad id", { id: "bad id" }],
		["a bad date", { date: "2030-02-30" }],
		["a talk number of zero", { talkNumber: 0 }],
		["a talk number of 1000", { talkNumber: 1000 }],
		["a fractional talk number", { talkNumber: 2.5 }],
		["a missing local flag", { isLocal: undefined }],
		["a control character", { title: "Bad\u0007" }],
		["missing hospitality", { hospitality: undefined }],
	])("rejects %s", (_name, overrides) => {
		expect(() => parseNextPublicTalk(talk(overrides))).toThrow();
	});

	it("only the host's own offer can be marked as theirs", () => {
		expect(parsePublicTalkHospitality({ canOffer: true, arranged: true, mine: true })).toEqual({ canOffer: true, arranged: true, mine: true, groups: [] });
		expect(() => parsePublicTalkHospitality({ canOffer: true, arranged: false, mine: true })).toThrow();
		expect(() => parsePublicTalkHospitality({ canOffer: "yes", arranged: false, mine: false })).toThrow();
		expect(() => parsePublicTalkHospitality([])).toThrow();
	});

	it("reads the groups that may offer, as every device sees them in the shared fixture", () => {
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-public-talk-hospitality-groups-v1.json"), "utf8"),
		);
		for (const [view, { states }] of Object.entries(fixture.views)) {
			for (const [talkId, state] of Object.entries(states)) {
				const parsed = parsePublicTalkHospitality(state);
				expect(parsed.groups, `${view} ${talkId}`).toEqual(state.groups ?? []);
				expect(parsed.canOffer, `${view} ${talkId}`).toBe(state.canOffer);
				expect(Object.isFrozen(parsed.groups)).toBe(true);
			}
		}
		const state = (groups) => ({ canOffer: false, arranged: false, mine: false, groups });
		for (const bad of [
			"Group 2",
			[{ id: 0, label: "Group 2" }],
			[{ id: 2.5, label: "Group 2" }],
			[{ id: 2 }],
			[{ id: 2, label: "a".repeat(121) }],
			[{ id: 2, label: "Bad\u0007" }],
			Array.from({ length: 201 }, (_, index) => ({ id: index + 1, label: "Group" })),
		]) {
			expect(() => parsePublicTalkHospitality(state(bad))).toThrow();
		}
	});

	it("says which groups look after hospitality, or that it is the person's own group", () => {
		expect(hospitalityGroupsText([{ id: 2, label: "Group 2" }])).toBe("Group 2 is looking after hospitality for this speaker.");
		expect(hospitalityGroupsText([{ id: 1, label: "Group 1" }, { id: 2, label: "Group 2" }])).toBe(
			"Group 1 and Group 2 are looking after hospitality for this speaker.",
		);
		expect(
			hospitalityGroupsText([{ id: 1, label: "North" }, { id: 2, label: "South" }, { id: 3, label: "Hillside" }]),
		).toBe("North, South and Hillside are looking after hospitality for this speaker.");
		expect(OWN_GROUP_HOSPITALITY_TEXT).toBe("Your group is looking after hospitality for this speaker.");
	});
});

describe("hall cleaning plan", () => {
	const plan = (overrides = {}) => ({
		canEdit: false,
		ownGroupId: 1,
		thisWeek: "2026-10-12",
		from: "2026-10-12",
		sharedCongregation: "Riverton South",
		groups: [{ id: 1, label: "Group 1" }, { id: 2, label: "Group 2" }],
		weeks: [
			{
				weekStart: "2026-10-12",
				cleaning: { groupId: 1, shared: false, label: "Group 1" },
				gardening: { groupId: 2, shared: false, label: "Group 2" },
			},
			{
				weekStart: "2026-10-19",
				cleaning: { groupId: null, shared: true, label: "Riverton South" },
				gardening: null,
			},
		],
		...overrides,
	});

	it("reads the plan and says which duties are the person's group's this week", () => {
		const parsed = parseHallDuties(plan());
		expect(parsed.weeks[1].cleaning).toEqual({ groupId: null, shared: true, label: "Riverton South", congregationId: null });
		// A server before plugin 0.1.200 lists no congregations.
		expect(parsed.congregations).toBeNull();
		expect(parsed.weeks[1].gardening).toBeNull();
		expect(Object.isFrozen(parsed)).toBe(true);
		expect(ownHallDutiesThisWeek(parsed)).toEqual(["cleaning"]);
		expect(ownHallDutiesThisWeek(parseHallDuties(plan({ ownGroupId: 2 })))).toEqual(["gardening"]);
		expect(ownHallDutiesThisWeek(parseHallDuties(plan({ ownGroupId: null })))).toEqual([]);
		// The other congregation's week is nobody's here.
		expect(ownHallDutiesThisWeek(parseHallDuties(plan({ thisWeek: "2026-10-19" })))).toEqual([]);
		expect(ownHallDutiesThisWeek(null)).toEqual([]);
		// Extra fields from a newer server are ignored.
		expect(parseHallDuties({ ...plan(), note: "new" }).canEdit).toBe(false);
	});

	it("tells the person about next week's duty from this week's Monday on", () => {
		const group = (id) => ({ groupId: id, shared: false, label: `Group ${id}` });
		const weeks = [
			{ weekStart: "2026-12-21", cleaning: group(2), gardening: group(1) },
			{ weekStart: "2026-12-28", cleaning: group(1), gardening: group(1) },
			{ weekStart: "2027-01-04", cleaning: group(3), gardening: null },
		];
		const shown = (overrides) => ownHallDutyWeeks(parseHallDuties(plan({ thisWeek: "2026-12-21", from: "2026-12-21", weeks, ...overrides })));

		expect(shown({})).toEqual([
			{ weekStart: "2026-12-21", nextWeek: false, duties: ["gardening"] },
			{ weekStart: "2026-12-28", nextWeek: true, duties: ["cleaning", "gardening"] },
		]);
		// Nothing next week; then the same week once it has come; and never the week after next.
		expect(shown({ ownGroupId: 2 })).toEqual([{ weekStart: "2026-12-21", nextWeek: false, duties: ["cleaning"] }]);
		expect(shown({ thisWeek: "2026-12-28" })).toEqual([{ weekStart: "2026-12-28", nextWeek: false, duties: ["cleaning", "gardening"] }]);
		expect(shown({ ownGroupId: 3 })).toEqual([]);
		expect(shown({ ownGroupId: 3, thisWeek: "2026-12-28" })).toEqual([{ weekStart: "2027-01-04", nextWeek: true, duties: ["cleaning"] }]);
		// No group, no plan, and a plan that ends this week.
		expect(shown({ ownGroupId: null })).toEqual([]);
		expect(ownHallDutyWeeks(null)).toEqual([]);
		expect(shown({ thisWeek: "2027-01-04" })).toEqual([]);

		// A page left open: the congregation's date moves the weeks on, and never back.
		const sunday = parseHallDuties(plan({ thisWeek: "2026-12-21", from: "2026-12-21", weeks }));
		const later = (today) => ownHallDutyWeeks(sunday, today).map((week) => [week.weekStart, week.nextWeek]);
		expect(later("2026-12-27")).toEqual([["2026-12-21", false], ["2026-12-28", true]]);
		expect(later("2026-12-28")).toEqual([["2026-12-28", false]]);
		expect(later("2027-01-03")).toEqual([["2026-12-28", false]]);
		expect(later("2027-01-04")).toEqual([]);
		for (const kept of ["2026-12-14", "", "tomorrow", null, undefined]) {
			expect(later(kept)).toEqual([["2026-12-21", false], ["2026-12-28", true]]);
		}

		expect(ownHallDutySentence({ nextWeek: false, duties: ["cleaning"] })).toBe("Your group cleans the hall this week.");
		expect(ownHallDutySentence({ nextWeek: false, duties: ["gardening"] })).toBe("Your group does the gardening this week.");
		expect(ownHallDutySentence({ nextWeek: true, duties: ["cleaning"] })).toBe("Your group cleans the hall next week.");
		expect(ownHallDutySentence({ nextWeek: true, duties: ["cleaning", "gardening"] })).toBe("Your group does the hall cleaning and the gardening next week.");
	});

	it("refuses a malformed plan", () => {
		for (const bad of [
			null,
			[],
			plan({ canEdit: "yes" }),
			plan({ ownGroupId: 0 }),
			plan({ thisWeek: "2026-13-01" }),
			plan({ sharedCongregation: "" }),
			plan({ groups: [{ id: "1", label: "Group 1" }] }),
			plan({ weeks: [{ weekStart: "2026-10-12", cleaning: { groupId: 1, shared: true, label: "x" }, gardening: null }] }),
			plan({ weeks: [{ weekStart: "2026-10-12", cleaning: { groupId: null, shared: false, label: "x" }, gardening: null }] }),
			plan({ weeks: [{ weekStart: "2026-10-12", cleaning: { groupId: 1, shared: false, label: "a\u202eb" }, gardening: null }] }),
			plan({ weeks: Array.from({ length: 61 }, () => ({ weekStart: "2026-10-12", cleaning: null, gardening: null })) }),
		]) {
			expect(() => parseHallDuties(bad)).toThrow("Invalid hall cleaning plan.");
		}
	});

	it("turns editor choices into request values and back", () => {
		expect(hallDutyChoice(null)).toBe("");
		expect(hallDutyChoice({ groupId: null, shared: true, label: "P" })).toBe("shared");
		expect(hallDutyChoice({ groupId: 4, shared: false, label: "G" })).toBe("4");
		expect(hallDutyRequestValue("")).toBeNull();
		expect(hallDutyRequestValue("shared")).toBe("shared");
		expect(hallDutyRequestValue("4")).toBe(4);
		for (const bad of ["04", "x", "0", "1.5", "c:0", "c:256", "c:x", "c:"]) {
			expect(() => hallDutyRequestValue(bad)).toThrow("Invalid hall duty choice.");
		}
		expect(hallDutyChoice({ groupId: null, shared: true, label: "L", congregationId: 2 })).toBe("c:2");
		expect(hallDutyRequestValue("c:2")).toEqual({ congregationId: 2 });
	});

	const fixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-hall-duties-v2.json"), "utf8"));

	it("reads the contract fixture's plan with the hall's congregations", () => {
		const parsed = parseHallDuties(fixture.plan);
		expect(parsed.congregations).toEqual(fixture.plan.congregations);
		expect(parsed.weeks).toEqual(fixture.plan.weeks);
		// A congregation's week is never the person's own group's.
		expect(ownHallDutiesThisWeek(parsed)).toEqual(["cleaning"]);
		expect(ownHallDutiesThisWeek(parseHallDuties({ ...fixture.plan, thisWeek: "2026-10-19" }))).toEqual([]);
		for (const bad of [
			{ ...fixture.plan, congregations: [{ id: 1, name: "A" }, { id: 1, name: "B" }] },
			{ ...fixture.plan, congregations: [{ id: 1, name: "A" }, { id: 2, name: "a" }] },
			{ ...fixture.plan, congregations: [{ id: 0, name: "A" }] },
			{ ...fixture.plan, congregations: Array.from({ length: 5 }, (_, index) => ({ id: index + 1, name: `C${index}` })) },
			{ ...fixture.plan, congregations: "Lakeside" },
			{ ...fixture.plan, weeks: [{ weekStart: "2026-10-12", cleaning: { groupId: 1, shared: false, label: "G", congregationId: 1 }, gardening: null }] },
			{ ...fixture.plan, weeks: [{ weekStart: "2026-10-12", cleaning: { groupId: null, shared: true, label: "L", congregationId: 256 }, gardening: null }] },
		]) {
			expect(() => parseHallDuties(bad)).toThrow("Invalid hall cleaning plan.");
		}
	});

	it("offers groups, then the hall's congregations, and keeps what is still chosen", () => {
		const parsed = parseHallDuties(fixture.plan);
		expect(hallDutyOptions(parsed, null)).toEqual([
			["", "Not planned"],
			["1", "Group 1"],
			["2", "Group 2"],
			["c:1", "Lakeside Demo Congregation"],
			["c:2", "Hillview Demo Congregation"],
		]);
		// A closed group, and a congregation no longer listed, stay while chosen.
		expect(hallDutyOptions(parsed, parsed.weeks[2].cleaning)[1]).toEqual(["3", "Old group (closed)"]);
		expect(hallDutyOptions(parsed, { groupId: null, shared: true, label: "Gone", congregationId: 7 }).at(-1)).toEqual(["c:7", "Gone (no longer listed)"]);
		// An older server: its one shared congregation.
		expect(hallDutyOptions(parseHallDuties(plan()), null).at(-1)).toEqual(["shared", "Riverton South"]);
	});

	it("saves exactly the contract's request values", () => {
		const parsed = parseHallDuties(fixture.plan);
		const week = (weekStart, cleaning, gardening) => ({ weekStart, cleaning: hallDutyRequestValue(cleaning), gardening: hallDutyRequestValue(gardening) });
		expect({ weeks: [week("2026-11-02", "2", "c:2"), week("2026-10-26", hallDutyChoice(parsed.weeks[2].cleaning), "")] }).toEqual(fixture.save);
	});

	it("builds the rotation helper's request and refuses an unclear one", () => {
		expect(hallFillRequest("2026-10-26", "4", "both", ["2", "", "c:1"])).toEqual(fixture.fill.request);
		expect(hallFillRequest("2026-10-26", 8, "gardening", ["c:2"]).duties).toEqual(["gardening"]);
		expect(() => hallFillRequest("2026-10-27", 4, "both", ["1"])).toThrow("Choose the first week.");
		expect(() => hallFillRequest("2026-10-26", 61, "both", ["1"])).toThrow("Choose 1 to 60 weeks.");
		expect(() => hallFillRequest("2026-10-26", 4, "lawn", ["1"])).toThrow("Choose cleaning, gardening, or both.");
		expect(() => hallFillRequest("2026-10-26", 4, "both", ["", "shared"])).toThrow("Choose at least one group or congregation for the pattern.");
		expect(() => hallFillRequest("2026-10-26", 4, "both", Array.from({ length: 11 }, () => "1"))).toThrow("Use up to 10 turns in the pattern.");
	});
});

describe("administrator web session validation", () => {
	const coordinatorScopes = [
		"schedule:read",
		"assignments:self",
		"schedule:candidates",
		"schedule:swap",
		"service-schedule:candidates",
		"service-schedule:swap",
		"public-talks:candidates",
		"public-talks:swap",
		"support-roster:candidates",
		"support-roster:swap",
		"field-service:read",
		"field-service:write",
		"territories:cards:read",
		"territories:request",
		"territories:complete",
		"territories:manage",
		"participants:read",
		"participants:write",
		"emergency:read",
	];
	const territoryOnlyScopes = [
		"session:self",
		"territories:cards:read",
		"territories:request",
		"territories:complete",
		"field-service:read",
		"field-service:write",
	];

	function adminSession(overrides = {}) {
		return {
			deviceId: "device-admin-1",
			mode: "admin",
			scopes: coordinatorScopes,
			accessExpiresAt: "2030-01-10 09:00:00",
			refreshExpiresAt: "2030-02-10 09:00:00",
			...overrides,
		};
	}

	function adminProfile(overrides = {}) {
		return {
			deviceId: "device-admin-1",
			mode: "admin",
			scopes: coordinatorScopes,
			participant: {
				participantId: "participant-1",
				displayName: "Example Coordinator",
			},
			wpRole: "clm_coordinator",
			wpRoleLabel: "Coordinator",
			isAdministrator: false,
			...overrides,
		};
	}

	it("accepts canonical Coordinator and Group-Overseer scope sets", () => {
		const coordinator = validateAdminSession(adminSession());

		expect(coordinator).toMatchObject({
			deviceId: "device-admin-1",
			mode: "admin",
			accessExpiresAt: "2030-01-10 09:00:00",
			refreshExpiresAt: "2030-02-10 09:00:00",
		});
		expect([...coordinator.scopes]).toEqual(coordinatorScopes);
		expect(Object.isFrozen(coordinator)).toBe(true);
		expect(Object.isFrozen(coordinator.scopes)).toBe(true);

		const overseer = validateAdminSession(adminSession({ scopes: territoryOnlyScopes }));

		expect([...overseer.scopes]).toEqual(territoryOnlyScopes);
		expect(isTerritoryOnlyDevice(overseer.scopes)).toBe(true);
		expect(isTerritoryOnlyDevice(coordinator.scopes)).toBe(false);

		const secretary = validateAdminSession(adminSession({
			scopes: ["schedule:read", "schedule:candidates", "schedule:swap", "participants:read"],
		}));
		expect([...secretary.scopes]).toEqual([
			"schedule:read",
			"schedule:candidates",
			"schedule:swap",
			"participants:read",
		]);
	});

	it("matches the administrator device only when an expectation is given", () => {
		expect(validateAdminSession(adminSession()).deviceId).toBe("device-admin-1");
		expect(validateAdminSession(adminSession(), null).deviceId).toBe("device-admin-1");
		expect(validateAdminSession(adminSession(), "device-admin-1").deviceId).toBe("device-admin-1");
		expect(() => validateAdminSession(adminSession(), "device-admin-2")).toThrow(
			/Invalid connection device/
		);
		expect(() => validateAdminSession(adminSession({ deviceId: "not a device!!" }))).toThrow(
			/Invalid connection device/
		);
	});

	it("rejects reordered, duplicated, unknown, partial-pair, and empty scope sets", () => {
		const swapped = [...coordinatorScopes];
		const candidateIndex = swapped.indexOf("schedule:candidates");
		const swapIndex = swapped.indexOf("schedule:swap");
		[swapped[candidateIndex], swapped[swapIndex]] = [swapped[swapIndex], swapped[candidateIndex]];
		expect(() => validateAdminSession(adminSession({ scopes: swapped }))).toThrow(/canonical order/);

		expect(() => validateAdminSession(
			adminSession({ scopes: [...territoryOnlyScopes].reverse() })
		)).toThrow(/schedule:read/);

		expect(() => validateAdminSession(
			adminSession({ scopes: [...coordinatorScopes, "schedule:read"] })
		)).toThrow(/duplicates/);

		expect(() => validateAdminSession(
			adminSession({ scopes: ["schedule:read", "schedule:launch"] })
		)).toThrow(/Unsupported administrator scope/);

		expect(() => validateAdminSession(
			adminSession({ scopes: ["schedule:read", "schedule:candidates"] })
		)).toThrow(/granted together/);

		expect(() => validateAdminSession(adminSession({ scopes: [] }))).toThrow(
			/Invalid administrator scopes/
		);
		expect(() => validateAdminSession(adminSession({ scopes: "schedule:read" }))).toThrow(
			/Only administrator connections/
		);
	});

	it("rejects mode mismatches and participant scopes presented as admin", () => {
		expect(() => validateAdminSession(
			adminSession({ mode: "participant", scopes: ["session:self", "assignments:self"] })
		)).toThrow(/Only administrator connections/);
		expect(() => validateAdminSession(adminSession({ mode: "participant" }))).toThrow(
			/Only administrator connections/
		);
		expect(() => validateAdminSession(
			adminSession({ scopes: ["session:self", "assignments:self"] })
		)).toThrow(/schedule:read/);
		expect(() => validateAdminSession(null)).toThrow(/Invalid administrator connection/);
	});

	it("requires the administrator refresh connection to outlive the access connection", () => {
		expect(() => validateAdminSession(
			adminSession({ refreshExpiresAt: "2030-01-10 09:00:00" })
		)).toThrow(/must outlive/);
		expect(() => validateAdminSession(
			adminSession({ accessExpiresAt: "not-a-time" })
		)).toThrow(/Invalid connection access expiry/);
	});

	it("validates administrator profiles with optional identity and role display", () => {
		const profile = validateAdminProfile(adminProfile(), "device-admin-1");

		expect(profile).toMatchObject({
			deviceId: "device-admin-1",
			mode: "admin",
			wpRole: "clm_coordinator",
			wpRoleLabel: "Coordinator",
			isAdministrator: false,
		});
		expect([...profile.scopes]).toEqual(coordinatorScopes);
		expect(profile.participant).toEqual({
			participantId: "participant-1",
			displayName: "Example Coordinator",
		});
		expect(Object.isFrozen(profile)).toBe(true);
		expect(Object.isFrozen(profile.scopes)).toBe(true);
		expect(Object.isFrozen(profile.participant)).toBe(true);

		const unlinked = validateAdminProfile(adminProfile({
			scopes: territoryOnlyScopes,
			participant: null,
			wpRole: "clm_group_overseer",
			wpRoleLabel: "Group Overseer",
			isAdministrator: true,
		}), "device-admin-1");
		expect(unlinked.participant).toBe(null);
		expect(unlinked.isAdministrator).toBe(true);

		const anonymous = validateAdminProfile(adminProfile({
			participant: { participantId: null, displayName: null },
			wpRole: null,
			wpRoleLabel: null,
		}), "device-admin-1");
		expect(anonymous.participant).toEqual({ participantId: null, displayName: null });
		expect(anonymous.wpRole).toBe(null);
		expect(anonymous.wpRoleLabel).toBe(null);
	});

	it("rejects administrator profiles bound to another device, mode, or scope set", () => {
		expect(() => validateAdminProfile(adminProfile(), "device-admin-2")).toThrow(/different device/);
		expect(() => validateAdminProfile(
			adminProfile({ mode: "participant", scopes: ["session:self", "assignments:self"] }),
			"device-admin-1"
		)).toThrow(/not an administrator web-app connection/);
		expect(() => validateAdminProfile(
			adminProfile({ scopes: ["schedule:read", "support-roster:swap"] }),
			"device-admin-1"
		)).toThrow(/granted together/);
		expect(() => validateAdminProfile(
			adminProfile({ participant: { participantId: "bad id!", displayName: "Example" } }),
			"device-admin-1"
		)).toThrow(/Invalid administrator profile/);
		expect(() => validateAdminProfile(
			adminProfile({ participant: "participant-1" }),
			"device-admin-1"
		)).toThrow(/Invalid administrator profile/);
		expect(() => validateAdminProfile(
			adminProfile({ wpRole: "administrator" }),
			"device-admin-1"
		)).toThrow(/Invalid administrator profile/);
		expect(() => validateAdminProfile(
			adminProfile({ wpRoleLabel: 42 }),
			"device-admin-1"
		)).toThrow(/role label/);
		expect(() => validateAdminProfile(
			adminProfile({ isAdministrator: "yes" }),
			"device-admin-1"
		)).toThrow(/Invalid administrator profile/);
	});

	it("exposes pure administrator scope helpers", () => {
		expect(hasScope(coordinatorScopes, "schedule:swap")).toBe(true);
		expect(hasScope(coordinatorScopes, "session:self")).toBe(false);
		expect(hasScope(territoryOnlyScopes, "territories:manage")).toBe(false);
		expect(hasScope(null, "schedule:read")).toBe(false);
		expect(hasScope(coordinatorScopes, null)).toBe(false);
		expect(isTerritoryOnlyDevice(territoryOnlyScopes)).toBe(true);
		expect(isTerritoryOnlyDevice([...territoryOnlyScopes].reverse())).toBe(false);
		expect(isTerritoryOnlyDevice(coordinatorScopes)).toBe(false);
		expect(isTerritoryOnlyDevice("territories:cards:read")).toBe(false);
	});

	it("keeps participant validators strict against administrator material", () => {
		expect(() => validateSession(adminSession())).toThrow(
			/Only participant connections are supported/
		);
		expect(() => validateSession({
			deviceId: "device-admin-1",
			mode: "participant",
			scopes: territoryOnlyScopes,
			accessToken: "A".repeat(43),
			accessExpiresAt: "2030-01-10 09:00:00",
			refreshToken: "B".repeat(43),
			refreshExpiresAt: "2030-02-10 09:00:00",
		})).toThrow(/not created for the participant web app/);
		expect(() => validateProfile(adminProfile(), "device-admin-1")).toThrow(
			/not a participant web-app connection/
		);
	});
});

describe("parseSupportCopy", () => {
	const fixture = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-schedule-v2.json"), "utf8"),
	);
	const shared = fixture.weeks[0].supportCopy;
	const clone = () => JSON.parse(JSON.stringify(shared));

	it("reads the shared WordPress weekly message blocks", () => {
		const copy = parseSupportCopy(shared);
		expect(copy.sections.map((section) => section.key)).toEqual(["security", "sound"]);
		expect(copy.sections.map((section) => section.label)).toEqual(["Security", "Microphones & Sound"]);
		expect(copy.sections[0].message.endsWith("*SECURITY*\n- Welcome attendant: Jordan Example")).toBe(true);
		expect(copy.message).toContain("*MICROPHONES & SOUND*\n- Sound operator 1: UNASSIGNED");
		expect(copy.complete).toBe(false);
	});

	it("is absent for older plugins and devices that may not copy", () => {
		expect(parseSupportCopy(undefined)).toBeNull();
		expect(parseSupportCopy(null)).toBeNull();
	});

	it("drops a malformed block instead of failing the schedule", () => {
		const badMessage = clone();
		badMessage.message = 7;
		expect(parseSupportCopy(badMessage)).toBeNull();
		const bidi = clone();
		bidi.sections[0].message += "\u202e";
		expect(parseSupportCopy(bidi)).toBeNull();
	});

	it("gives sections without configured roles no button", () => {
		const emptySound = clone();
		emptySound.sections[1].total = 0;
		expect(parseSupportCopy(emptySound).sections.map((section) => section.key)).toEqual(["security"]);
		emptySound.sections[0].total = 0;
		expect(parseSupportCopy(emptySound)).toBeNull();
	});
});

describe("invisible characters in responses", () => {
	// Built from code points so no editor can turn an escape into the real,
	// invisible character.
	const mark = (codePoint) => String.fromCodePoint(codePoint);
	const LRM = mark(0x200e);
	const RLM = mark(0x200f);
	const RLO = mark(0x202e);
	const ISOLATE = mark(0x2066);
	const POP_ISOLATE = mark(0x2069);
	const ARABIC_MARK = mark(0x061c);
	const NEXT_LINE = mark(0x85);
	const LINE_SEPARATOR = mark(0x2028);
	const ZWNJ = mark(0x200c);
	const ZWJ = mark(0x200d);

	it("lets an overview through whose names, titles and labels carry pasted direction marks", () => {
		// One such name used to discard the participant's whole overview.
		const raw = response([
			item({
				title: `Bible reading${LRM}`,
				roleLabel: `Roving microphone — left${RLM}`,
				contextLabel: `${ISOLATE}Midweek${POP_ISOLATE}`,
			}),
		]);
		expect(() => parseAssignmentOverview(raw)).toThrow(/title/);

		const parsed = parseAssignmentOverview(withoutInvisibleMarks(raw));

		expect(parsed.items[0].title).toBe("Bible reading");
		expect(parsed.items[0].roleLabel).toBe("Roving microphone — left");
		expect(parsed.items[0].contextLabel).toBe("Midweek");
	});

	it("removes spoofing controls instead of rendering them, and keeps the words apart", () => {
		expect(withoutInvisibleMarks(`Trusted${RLO}fdp.exe`)).toBe("Trustedfdp.exe");
		expect(withoutInvisibleMarks(`Arabic${ARABIC_MARK} mark`)).toBe("Arabic mark");
		expect(withoutInvisibleMarks(`Next${NEXT_LINE}line`)).toBe("Nextline");
		expect(withoutInvisibleMarks(`First${LINE_SEPARATOR}Second`)).toBe("First Second");
		expect(withoutInvisibleMarks(`Word${mark(0x0b)}paste`)).toBe("Word paste");
	});

	it("keeps international text, joiners, emoji, and the line breaks field checks decide on", () => {
		for (const text of [
			"Frère André — שלום — مرحبًا",
			`می${ZWNJ}خواهم`,
			`👨${ZWJ}👩${ZWJ}👧`,
			"First line\nSecond line",
			"Tabbed\tlabel",
		]) {
			expect(withoutInvisibleMarks(text), text).toBe(text);
		}
		// Single-line fields still refuse a line feed or tab, as before.
		expect(() => parseAssignmentOverview(withoutInvisibleMarks(response([item({ title: "Tabbed\tlabel" })])))).toThrow(/title/);
	});

	it("copies nested data without changing other values or the prototype", () => {
		const raw = JSON.parse(`{"__proto__":{"polluted":"yes${LRM}"},"list":[1,true,null,"a${LRM}b",{"x":"y${RLM}"}],"n":2}`);
		const clean = withoutInvisibleMarks(raw);

		expect(clean).not.toBe(raw);
		expect(Object.getPrototypeOf(clean)).toBe(Object.prototype);
		expect(Object.prototype.hasOwnProperty.call(clean, "__proto__")).toBe(true);
		expect(clean["__proto__"]).toEqual({ polluted: "yes" });
		expect(({}).polluted).toBeUndefined();
		expect(clean.list).toEqual([1, true, null, "ab", { x: "y" }]);
		expect(clean.n).toBe(2);
		expect(raw.list[3]).toBe(`a${LRM}b`);
	});
});

// The shared login fixture that the plugin's pairing and renewal answers are
// tested with. Since plugin 0.1.183 a login never expires on its own.
describe("logins that never expire", () => {
	const fixture = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-login-v1.json"), "utf8"),
	);

	it("accepts the participant and administrator logins WordPress sends", () => {
		expect(fixture.neverExpires).toBe("9999-12-31 23:59:59");

		const participant = validateSession(fixture.web);
		expect(participant.refreshExpiresAt).toBe(fixture.neverExpires);
		expect(participant.accessExpiresAt).toBe(fixture.web.accessExpiresAt);

		const administrator = validateAdminSession(fixture.admin, fixture.admin.deviceId);
		expect(administrator.refreshExpiresAt).toBe(fixture.neverExpires);
		expect(administrator.scopes).toEqual(fixture.admin.scopes);
	});
});

// The territory servant contract shared with the plugin and Android.
describe("territory servant tools", () => {
	const fixture = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-territory-servant-v1.json"), "utf8"),
	);
	const clone = () => JSON.parse(JSON.stringify(fixture.servant));
	const request = (id) => parseTerritoryServantState(fixture.servant).requests.find((entry) => entry.id === id);
	const sortedKeys = (value) => Object.keys(value).sort();

	it("reads a servant's cards, who has each one and the requests", () => {
		const state = parseTerritoryServantState(fixture.servant);
		expect(state.isTerritoryServant).toBe(true);
		expect(state.today).toBe("2030-01-01");
		expect(state.currentServiceYear).toBe(2030);
		expect(state.recordServiceYears).toEqual([2030, 2029, 2028, 2027, 2026, 2025]);
		expect(state.timeZone).toBe("Africa/Johannesburg");
		expect(state.requests[0].note).toBe("Need a card for Saturday\nNorth side please");
		expect(state.portfolio.accessMode).toBe("all");
		expect(state.portfolio.cards.map((card) => card.territoryId)).toEqual(["terr-1", "terr-2", "terr-3", "terr-4"]);
		expect(state.cardStates.map((card) => card.territoryId)).toEqual(["terr-1", "terr-2", "terr-3", "terr-4"]);
		expect(state.cardStates.map(territoryHolderText)).toEqual([
			"Out: Group 1 since 2 Nov 2029",
			"Out: circuit overseer Brother Visiting since 15 Dec 2029",
			"Available",
			"Not given out by a group",
		]);
		expect(state.requests.map((entry) => [entry.id, entry.status, entry.territoryId])).toEqual([
			["req-1", "open", null],
			["req-2", "open", "terr-3"],
			["req-3", "declined", "terr-1"],
		]);
		expect(Object.isFrozen(state)).toBe(true);
		expect(Object.isFrozen(state.cardStates[0].holder)).toBe(true);
	});

	it("tells everyone else nothing but that they are not a territory servant", () => {
		expect(parseTerritoryServantState(fixture.notServant)).toEqual({ contractVersion: 1, isTerritoryServant: false });
		// Anything else sent with a "no" is ignored.
		expect(parseTerritoryServantState({ ...fixture.servant, isTerritoryServant: false })).toEqual({ contractVersion: 1, isTerritoryServant: false });
		expect(issuableCardsForGroup(parseTerritoryServantState(fixture.notServant), 2)).toEqual([]);
	});

	it("refuses a malformed answer instead of showing a wrong list", () => {
		const bad = [
			null,
			[],
			{ ...fixture.notServant, contractVersion: 2 },
			{ contractVersion: 1, isTerritoryServant: "yes" },
		];
		const change = (edit) => {
			const raw = clone();
			edit(raw);
			bad.push(raw);
		};
		change((raw) => { raw.today = "2030-02-30"; });
		change((raw) => { raw.recordServiceYears = [2029, 2030]; });
		change((raw) => { raw.recordServiceYears = []; });
		change((raw) => { raw.portfolio.accessMode = "allocated"; });
		change((raw) => { raw.cardStates.pop(); });
		change((raw) => { raw.cardStates.reverse(); });
		change((raw) => { raw.cardStates[2].holder = raw.cardStates[0].holder; });
		change((raw) => { raw.cardStates[2].groupId = null; });
		change((raw) => { raw.cardStates[0].holder.type = "visitor"; });
		change((raw) => { raw.cardStates[0].holder.since = "2029-11-31"; });
		change((raw) => { raw.cardStates[0].holder.name = "Group‮ 1"; });
		change((raw) => { raw.requests[0].status = "pending"; });
		change((raw) => { raw.requests[1].id = raw.requests[0].id; });
		change((raw) => { delete raw.timeZone; });
		for (const zone of [null, 120, "", " ", "x".repeat(65), "Africa/", "/UTC", "Africa//Johannesburg", "Africa/Johannesburg ", "1Africa", "Europe/Lon don", "Europé/Paris", "+2:00", "+02:00:00", "02:00", "+15:00", "-02:60", "+0200", "UTC+2:00"]) {
			change((raw) => { raw.timeZone = zone; });
		}
		for (const raw of bad) {
			expect(() => parseTerritoryServantState(raw)).toThrow();
		}
	});

	it("reads a request note with line breaks, as the server keeps them", () => {
		const note = (value) => {
			const raw = clone();
			raw.requests[0].note = value;
			return parseTerritoryServantState(raw).requests[0].note;
		};
		expect(note("Need a card\r\nfor Saturday\rNorth side")).toBe("Need a card\nfor Saturday\nNorth side");
		expect(note("Two\tcolumns\n\nand a blank line")).toBe("Two\tcolumns\n\nand a blank line");
		expect(note("é".repeat(500))).toBe("é".repeat(500));
		expect(note(" \n ")).toBeNull();
		expect(note(null)).toBeNull();
		for (const bad of ["Bell\u0007", "Nul\u0000", "Back\u0008space", "Escape\u001b", "Override\u202e", "Line\u2028separator", "x".repeat(501), 5]) {
			expect(() => note(bad)).toThrow("Invalid territory response request note.");
		}
		// The administrator's GET territory-requests list uses the same parser.
		const own = parseTerritoryRequests({ groups: fixture.servant.portfolio.groups, requests: fixture.servant.requests });
		expect(own.requests[0].note).toBe("Need a card for Saturday\nNorth side please");
		// And a response cleaned of pasted invisible marks still parses.
		const cleaned = parseTerritoryServantState(withoutInvisibleMarks({
			...clone(),
			requests: [{ ...fixture.servant.requests[0], note: "Line\u2028two\u200f\r\nthree" }],
		}));
		expect(cleaned.requests[0].note).toBe("Line two\nthree");
	});

	it("refuses more requests or cards than the server ever sends", () => {
		expect(fixture.limits).toMatchObject({ maxRequests: 500, maxCards: 500 });
		const requests = (count) => Array.from({ length: count }, (_, index) => ({ ...fixture.servant.requests[2], id: `req-${index + 1}` }));
		const withRequests = (count) => ({ ...clone(), requests: requests(count) });
		expect(parseTerritoryServantState(withRequests(fixture.limits.maxRequests)).requests).toHaveLength(500);
		expect(() => parseTerritoryServantState(withRequests(fixture.limits.maxRequests + 1))).toThrow("The territory request list is too large.");
		expect(() => parseTerritoryRequests({ groups: [], requests: requests(fixture.limits.maxRequests + 1) })).toThrow("The territory request list is too large.");

		const cards = (count) => {
			const raw = clone();
			raw.portfolio.cards = Array.from({ length: count }, (_, index) => ({ ...fixture.servant.portfolio.cards[3], territoryId: `terr-x${index}`, number: index + 1 }));
			raw.cardStates = raw.portfolio.cards.map((card) => ({ territoryId: card.territoryId, groupId: null, issuable: false, holder: null }));
			raw.requests = [];
			return raw;
		};
		expect(parseTerritoryServantState(cards(fixture.limits.maxCards)).cardStates).toHaveLength(500);
		expect(() => parseTerritoryServantState(cards(fixture.limits.maxCards + 1))).toThrow("The territory portfolio is too large.");
	});

	it("reads every time zone WordPress can send", () => {
		const zone = (value) => parseTerritoryServantState({ ...clone(), timeZone: value }).timeZone;
		for (const value of ["Africa/Johannesburg", "UTC", "Europe/London", "America/Argentina/Buenos_Aires", "Etc/GMT+5", "Etc/GMT-14", "America/Port-au-Prince", "+02:00", "-05:30", "+00:00", "+14:00", "-14:00", "+05:45", "x".repeat(64)]) {
			expect(zone(value)).toBe(value);
		}
	});

	it("shows a request's UTC time as the site's date", () => {
		const state = parseTerritoryServantState(fixture.servant);
		expect(siteDateFromUtc(state.requests[0].createdAt, state.timeZone)).toBe("2029-12-30");
		// 01:30 on 5 Nov in Johannesburg (UTC+2, no daylight saving) is stored as 23:30 on 4 Nov.
		expect(siteDateFromUtc("2029-11-04 23:30:00", "Africa/Johannesburg")).toBe("2029-11-05");
		expect(siteDateFromUtc("2029-11-04 21:59:59", "Africa/Johannesburg")).toBe("2029-11-04");
		expect(siteDateFromUtc("2029-12-31 23:00:00", "UTC")).toBe("2029-12-31");
		expect(siteDateFromUtc("2030-01-01 03:00:00", "America/New_York")).toBe("2029-12-31");
		for (const [time, zone] of [["2029-02-30 10:00:00", "UTC"], ["2029-11-04T23:30:00Z", "UTC"], ["2029-11-04 24:00:00", "UTC"], [null, "UTC"], ["2029-11-04 23:30:00", 120], ["2029-11-04 23:30:00", ""], ["2029-11-04 23:30:00", "+15:00"], ["2029-11-04 23:30:00", "Europe/Lon don"], ["2029-11-04 23:30:00", null]]) {
			expect(siteDateFromUtc(time, zone)).toBeNull();
		}
	});

	it("uses the offset of each time's own day in a daylight-saving zone", () => {
		// London is UTC+0 in January and UTC+1 (BST) in July: 23:30 UTC is still
		// 15 January in winter but already 16 July in summer.
		expect(siteDateFromUtc("2030-01-15 23:30:00", "Europe/London")).toBe("2030-01-15");
		expect(siteDateFromUtc("2030-07-15 23:30:00", "Europe/London")).toBe("2030-07-16");
		// 00:30 BST on 20 Oct 2029 is still 20 Oct when read after the clocks go back.
		expect(siteDateFromUtc("2029-10-19 23:30:00", "Europe/London")).toBe("2029-10-20");
		expect(siteDateFromUtc("2029-11-05 23:30:00", "Europe/London")).toBe("2029-11-05");
		// Southern hemisphere: Sydney is UTC+11 in January and UTC+10 in July.
		expect(siteDateFromUtc("2030-01-15 12:30:00", "Australia/Sydney")).toBe("2030-01-15");
		expect(siteDateFromUtc("2030-01-15 13:30:00", "Australia/Sydney")).toBe("2030-01-16");
		expect(siteDateFromUtc("2030-07-15 13:30:00", "Australia/Sydney")).toBe("2030-07-15");
		expect(siteDateFromUtc("2030-07-15 14:00:00", "Australia/Sydney")).toBe("2030-07-16");
	});

	it("adds a fixed offset directly", () => {
		expect(siteDateFromUtc("2029-11-04 23:30:00", "+02:00")).toBe("2029-11-05");
		expect(siteDateFromUtc("2029-11-04 21:59:59", "+02:00")).toBe("2029-11-04");
		expect(siteDateFromUtc("2029-11-04 22:00:00", "+02:00")).toBe("2029-11-05");
		expect(siteDateFromUtc("2030-01-01 03:00:00", "-05:00")).toBe("2029-12-31");
		expect(siteDateFromUtc("2030-01-01 05:29:59", "-05:30")).toBe("2029-12-31");
		expect(siteDateFromUtc("2030-01-01 05:30:00", "-05:30")).toBe("2030-01-01");
		expect(siteDateFromUtc("2029-12-31 18:15:00", "+05:45")).toBe("2030-01-01");
		expect(siteDateFromUtc("2029-12-31 12:00:00", "+14:00")).toBe("2030-01-01");
		expect(siteDateFromUtc("2029-12-31 12:00:00", "-14:00")).toBe("2029-12-30");
		expect(siteDateFromUtc("2029-12-31 23:00:00", "+00:00")).toBe("2029-12-31");
		expect(siteDateFromUtc("2024-02-28 23:00:00", "+01:00")).toBe("2024-02-29");
		// A fixed offset never needs Intl.
		const intl = vi.spyOn(Intl, "DateTimeFormat").mockImplementation(function () {
			throw new RangeError("No time zone data.");
		});
		try {
			expect(siteDateFromUtc("2029-11-04 23:30:00", "+02:00")).toBe("2029-11-05");
			expect(intl).not.toHaveBeenCalled();
		} finally {
			intl.mockRestore();
		}
	});

	it("shows the UTC date when this browser cannot use the site's zone", () => {
		// A well-formed name the runtime does not know.
		expect(siteDateFromUtc("2029-11-04 23:30:00", "Mars/Olympus_Mons")).toBe("2029-11-04");
		expect(siteDateFromUtc("2029-11-04 23:30:00", "Not_A_Zone")).toBe("2029-11-04");
		// A runtime without time zone data at all.
		const intl = vi.spyOn(Intl, "DateTimeFormat").mockImplementation(function () {
			throw new RangeError("Invalid time zone specified.");
		});
		try {
			expect(siteDateFromUtc("2029-11-04 23:30:00", "Pacific/Auckland")).toBe("2029-11-04");
			expect(intl).toHaveBeenCalled();
		} finally {
			intl.mockRestore();
		}
		// And the real zone works again afterwards.
		expect(siteDateFromUtc("2029-11-04 23:30:00", "Pacific/Auckland")).toBe("2029-11-05");
	});

	it("offers Approve for a named card only while that card is in and its group's", () => {
		const blocker = (edit, id = "req-2") => {
			const raw = clone();
			edit(raw);
			const state = parseTerritoryServantState(raw);
			return territoryApproveBlocker(state, state.requests.find((entry) => entry.id === id));
		};
		expect(blocker(() => {})).toBeNull();
		expect(blocker(() => {}, "req-1")).toBeNull();
		expect(blocker((raw) => {
			raw.cardStates[2] = { territoryId: "terr-3", groupId: 1, issuable: false, holder: { type: "group", name: "Group 1", since: "2029-12-31", isYou: false } };
		})).toBe("Territory 3 is out. Decline it, or mark the card returned first.");
		expect(blocker((raw) => { raw.cardStates[2].groupId = 1; })).toBe("Territory 3 now belongs to another group. Decline it, or change that in WordPress.");
		expect(blocker((raw) => {
			raw.cardStates[2].groupId = null;
			raw.cardStates[2].issuable = false;
		})).toBe("Territory 3 is not given out by a group. Decline it, or change that in WordPress.");
		expect(blocker((raw) => { raw.cardStates[2].issuable = false; })).toBe("Territory 3 cannot be given out now. Decline it, or change that in WordPress.");
		expect(blocker((raw) => {
			raw.portfolio.cards.splice(2, 1);
			raw.cardStates.splice(2, 1);
		})).toBe("Territory 3 is no longer in the list. Decline the request.");
		expect(blocker((raw) => {
			raw.cardStates[2].issuable = false;
			raw.cardStates[2].holder = { type: "group", name: "Group 2", since: "2029-12-31", isYou: false };
		}, "req-1")).toBe("No free card for this group. Choose one in WordPress.");
	});

	it("offers only the free cards of the request's group", () => {
		const state = parseTerritoryServantState(fixture.servant);
		expect(issuableCardsForGroup(state, 2).map((card) => card.territoryId)).toEqual(["terr-3"]);
		expect(issuableCardsForGroup(state, 1)).toEqual([]);
	});

	it("offers a publisher's own request every free card, and a group's request only its group's", () => {
		const raw = JSON.parse(JSON.stringify(fixture.servant));
		// The publisher is in Group 1; the only free card is Group 2's.
		raw.requests[0] = { ...raw.requests[0], groupId: 1, participantId: "p-pub1", requesterName: "Publisher One" };
		const state = parseTerritoryServantState(raw);
		const own = state.requests.find((entry) => entry.id === "req-1");
		expect(issuableCardsForRequest(state, own).map((card) => card.territoryId)).toEqual(["terr-3"]);
		expect(territoryApproveBlocker(state, own)).toBeNull();
		// The same request from the group itself keeps the group rule.
		const groups = { ...own, participantId: null, requesterName: "" };
		expect(issuableCardsForRequest(state, groups)).toEqual([]);
		expect(territoryApproveBlocker(state, groups)).toBe("No free card for this group. Choose one in WordPress.");
		// A request that names its card has nothing to choose.
		expect(issuableCardsForRequest(state, state.requests.find((entry) => entry.id === "req-2"))).toEqual([]);
		expect(issuableCardsForRequest(parseTerritoryServantState(fixture.notServant), own)).toEqual([]);

		// With every card out, the publisher's request is not said to lack a card "for this group".
		raw.cardStates[2].issuable = false;
		raw.cardStates[2].holder = { type: "group", name: "Group 2", since: "2029-12-31", isYou: false };
		const none = parseTerritoryServantState(raw);
		const ownAgain = none.requests.find((entry) => entry.id === "req-1");
		expect(issuableCardsForRequest(none, ownAgain)).toEqual([]);
		expect(territoryApproveBlocker(none, ownAgain)).toBe("No free card to give out. Choose one in WordPress.");
	});

	it("says who has a card in one short line", () => {
		expect(shortSiteDate("2029-11-02")).toBe("2 Nov 2029");
		expect(territoryHolderText({ issuable: false, holder: { type: "overseer", name: "Brother Example", since: "2029-11-02", isYou: true } })).toBe("Out: you since 2 Nov 2029");
		expect(territoryHolderText({ issuable: false, holder: { type: "overseer", name: "Brother Example", since: null, isYou: false } })).toBe("Out: Brother Example");
		expect(territoryHolderText({ issuable: false, holder: { type: "circuit_overseer", name: null, since: "2030-01-01", isYou: false } })).toBe("Out: circuit overseer since 1 Jan 2030");
	});

	it("builds every write body exactly as the contract", () => {
		const issueGroup = territoryIssueBody({ assigneeType: "group", circuitOverseerName: "Ignored", dateAssigned: "2030-01-01" });
		expect(issueGroup).toEqual(fixture.issueGroupRequest);
		const issueCircuit = territoryIssueBody({ assigneeType: "circuit_overseer", circuitOverseerName: "  Brother Visiting ", dateAssigned: "2030-01-01" });
		expect(issueCircuit).toEqual(fixture.issueCircuitOverseerRequest);
		const returned = territoryReturnBody({ dateCompleted: "2030-01-01" });
		expect(returned).toEqual(fixture.returnRequest);
		const openEnded = territoryApproveBody(request("req-1"), { assigneeType: "group", dateAssigned: "2030-01-01", territoryId: "terr-3" });
		expect(openEnded).toEqual(fixture.approveOpenEndedRequest);
		// A request that names a card never sends one.
		const named = territoryApproveBody(request("req-2"), { assigneeType: "group", dateAssigned: "2030-01-01", territoryId: "terr-1" });
		expect(named).toEqual(fixture.approveSpecificCardRequest);

		for (const [body, route] of [[issueGroup, "issue"], [issueCircuit, "issue"], [returned, "return"], [openEnded, "approve"], [named, "approve"]]) {
			for (const key of sortedKeys(body)) expect(fixture.routes[route].bodyKeys).toContain(key);
		}
		// Mark returned always sends a date: the form's, or the server's today.
		expect(territoryReturnBody({ dateCompleted: null, today: "2030-01-01" })).toEqual(fixture.returnRequest);
		expect(territoryReturnBody({ dateCompleted: "", today: "2030-01-01" })).toEqual(fixture.returnRequest);
		expect(territoryReturnBody({ dateCompleted: "2029-12-31", today: "2030-01-01" })).toEqual({ dateCompleted: "2029-12-31" });
		expect(() => territoryReturnBody()).toThrow("Choose the date the card came back.");
		expect(() => territoryReturnBody({ today: "2030-02-30" })).toThrow("Choose the date the card came back.");
	});

	it("refuses a body the server would refuse", () => {
		expect(() => territoryIssueBody({ assigneeType: "overseer", dateAssigned: "2030-01-01" })).toThrow("Choose who gets the card.");
		expect(() => territoryIssueBody({ assigneeType: "circuit_overseer", circuitOverseerName: "  ", dateAssigned: "2030-01-01" })).toThrow("Enter the circuit overseer's name.");
		expect(() => territoryIssueBody({ assigneeType: "circuit_overseer", circuitOverseerName: "x".repeat(191) })).toThrow("Enter the circuit overseer's name.");
		expect(() => territoryIssueBody({ assigneeType: "group", dateAssigned: "2030-1-1" })).toThrow();
		expect(() => territoryReturnBody({ dateCompleted: "yesterday" })).toThrow();
		expect(() => territoryApproveBody(request("req-1"), { assigneeType: "group", dateAssigned: "2030-01-01" })).toThrow("Choose a card to give out.");
	});

	it("reads the answers to give out, mark returned, approve and decline", () => {
		const issued = parseTerritoryAssignmentResponse(fixture.issueResponse);
		expect([issued.territoryNumber, issued.assigneeType, issued.overseerName, issued.serviceYear, issued.dateCompleted]).toEqual([3, "group", "Group 2", "2030", null]);
		expect(parseTerritoryAssignmentResponse(fixture.returnResponse).dateCompleted).toBe("2030-01-01");
		expect(parseTerritoryAssignmentResponse(fixture.approveResponse).territoryId).toBe("terr-3");
		const declined = parseTerritoryRequestResponse(fixture.declineResponse);
		expect([declined.id, declined.status]).toEqual(["req-2", "declined"]);
		expect(() => parseTerritoryAssignmentResponse({})).toThrow();
		expect(() => parseTerritoryAssignmentResponse({ assignment: { ...fixture.issueResponse.assignment, serviceYear: "30" } })).toThrow();
		expect(() => parseTerritoryRequestResponse({ request: { ...fixture.declineResponse.request, status: "gone" } })).toThrow();
	});

	it("reads a card's type, and never refuses the list for one it does not know", () => {
		const portfolio = fixture.servant.portfolio;
		const typed = (territoryType) => parseTerritoryPortfolio({ ...portfolio, cards: [{ ...portfolio.cards[0], territoryType }] }).cards[0];
		expect(parseTerritoryPortfolio(portfolio).cards.map((card) => card.territoryType)).toEqual(["house_to_house", "house_to_house", "business", "house_to_house"]);
		expect(parseTerritoryCard({ ...fixture.card, territoryType: "letter_writing" }).territoryType).toBe("letter_writing");
		// An older plugin sends none; anything that is no key at all is taken the same way.
		for (const value of [undefined, null, "", 4, "Phone calls", "<b>"]) expect(typed(value).territoryType).toBe("house_to_house");
		expect(specialTerritoryTypeLabel(typed(undefined))).toBe("");
		expect(specialTerritoryTypeLabel({})).toBe("");
		expect(specialTerritoryTypeLabel(typed("business"))).toBe("Business");
		expect(specialTerritoryTypeLabel(typed("letter_writing"))).toBe("Letter writing");
		expect(specialTerritoryTypeLabel(typed("phone_calls"))).toBe("Phone calls");
		expect(territoryTypesInUse(["phone_calls", "letter_writing", undefined, "house_to_house"].map((territoryType) => ({ territoryType })))).toEqual([
			{ type: "house_to_house", label: "House-to-house", count: 2 },
			{ type: "letter_writing", label: "Letter writing", count: 1 },
			{ type: "phone_calls", label: "Phone calls", count: 1 },
		]);
	});

	it("reads a card with its saved map and roads", () => {
		const card = parseTerritoryCard(fixture.card);
		expect(card.mapCard).toEqual({ ...fixture.card.mapCard });
		expect(card.highlightedRoads).toEqual(["Old Main Road", "Knoll Falls Road"]);
		expect(() => parseTerritoryCard({ ...fixture.card, mapCard: { ...fixture.card.mapCard, width: 800 } })).toThrow();
		// The administrator portfolio and request lists share these parsers.
		expect(parseTerritoryPortfolio(fixture.servant.portfolio).cards).toHaveLength(4);
		expect(parseTerritoryRequests({ groups: fixture.servant.portfolio.groups, requests: fixture.servant.requests }).groups).toHaveLength(2);
	});

	it("names and checks the S-13 territory record", () => {
		expect(territoryRecordQuery(fixture.recordQuery.serviceYear)).toEqual({ serviceYear: "2030" });
		expect(() => territoryRecordQuery(30)).toThrow();
		// The server's range, 2000 to 2200.
		expect(territoryRecordQuery(2000)).toEqual({ serviceYear: "2000" });
		expect(territoryRecordQuery(2200)).toEqual({ serviceYear: "2200" });
		expect(() => territoryRecordQuery(1999)).toThrow();
		expect(() => territoryRecordQuery(2201)).toThrow();
		expect(s13FileName(2030)).toBe(fixture.recordFileName);
		expect(new RegExp(fixture.routes.record.fileNamePattern).test(s13FileName(2030))).toBe(true);
		expect(s13FileName(2030, fixture.recordFileName)).toBe(fixture.recordFileName);
		expect(s13FileName(2030, "field-service-report.pdf")).toBe(fixture.recordFileName);
		expect(() => s13FileName(2030, "clm-s13-service-year-2029.pdf")).toThrow("another service year");
		expect(isS13FileName(fixture.recordFileName)).toBe(true);
		for (const name of ["clm-s13-service-year-20300.pdf", "clm-s13-service-year-2030.pdf.exe", "../clm-s13-service-year-2030.pdf", null]) {
			expect(isS13FileName(name)).toBe(false);
		}
	});

	it("accepts only a whole PDF and a whole JPEG", () => {
		const text = (value) => new TextEncoder().encode(value);
		expect(isPdfBytes(text("%PDF-1.7\n1 0 obj\n%%EOF\n"))).toBe(true);
		expect(isPdfBytes(text("<html>not a pdf at all</html>"))).toBe(false);
		expect(isPdfBytes(text("%PDF-1.7\n1 0 obj cut off here"))).toBe(false);
		expect(isPdfBytes(text("%PDF-1.7\n1 0 obj\n%%EOF\n"), 10)).toBe(false);
		expect(isJpegBytes(new Uint8Array([0xff, 0xd8, 1, 2, 0xff, 0xd9]))).toBe(true);
		expect(isJpegBytes(new Uint8Array([0x89, 0x50, 0x4e, 0x47]))).toBe(false);
	});

	it("shares the PDF, or asks for a fresh tap, or downloads it", async () => {
		const file = new File([new TextEncoder().encode("%PDF-1.7\n%%EOF\n")], "clm-s13-service-year-2030.pdf", { type: "application/pdf" });
		const shared = [];
		const sharing = { canShare: () => true, share: async (data) => { shared.push(data); } };
		expect(await deliverPdf(file, { navigator: sharing }, true)).toBe("shared");
		expect(shared[0]).toEqual({ files: [file], title: "clm-s13-service-year-2030.pdf" });

		const refusing = { canShare: () => true, share: async () => { throw Object.assign(new Error("tap"), { name: "NotAllowedError" }); } };
		expect(await deliverPdf(file, { navigator: refusing }, true)).toBe("needs-tap");

		const clicked = [];
		const urls = { createObjectURL: () => "blob:test", revokeObjectURL: () => {} };
		const doc = {
			body: { append: () => {} },
			createElement: () => ({ click() { clicked.push(this.download); }, remove() {} }),
		};
		expect(await deliverPdf(file, { navigator: {}, document: doc, URL: urls }, true)).toBe("downloaded");
		expect(clicked).toEqual(["clm-s13-service-year-2030.pdf"]);

		const appended = [];
		const appendChildDoc = {
			body: { appendChild: (el) => { appended.push(el.download); } },
			createElement: () => ({ click() {}, remove() {} }),
		};
		expect(await deliverPdf(file, { navigator: {}, document: appendChildDoc, URL: urls }, true)).toBe("downloaded");
		expect(appended).toEqual(["clm-s13-service-year-2030.pdf"]);
	});

	it("createPdfShareController handles shared, cancelled, downloaded, needs-tap retry, stale generation, byte zeroing, and errors", async () => {
		const samplePdf = () => new TextEncoder().encode("%PDF-1.7\ncontent\n%%EOF\n");
		const makeUi = (label = "Share PDF") => ({
			button: { disabled: false, textContent: label },
			status: { textContent: "" },
		});

		// 1. shared outcome + byte zeroing + button lock/unlock
		{
			const { button, status } = makeUi("Share rota (PDF)");
			const bytes = samplePdf();
			let lockedDuringFetch = false;
			let preparingSeen = "";
			const delivered = [];
			const controller = createPdfShareController({
				button,
				status,
				defaultLabel: "Share rota (PDF)",
				preparingText: "Preparing the rota…",
				deliver: async (file, _env, allowRetry) => {
					delivered.push({ name: file.name, allowRetry });
					return "shared";
				},
			});
			const outcome = await controller.share({
				fetchPdf: async () => {
					lockedDuringFetch = button.disabled;
					preparingSeen = status.textContent;
					return { bytes, filename: "clm-hall-rota.pdf" };
				},
			});
			expect(outcome).toBe("shared");
			expect(lockedDuringFetch).toBe(true);
			expect(preparingSeen).toBe("Preparing the rota…");
			expect(button.disabled).toBe(false);
			expect(button.textContent).toBe("Share rota (PDF)");
			expect(status.textContent).toBe("The PDF was handed to the share sheet.");
			expect(delivered).toEqual([{ name: "clm-hall-rota.pdf", allowRetry: true }]);
			expect([...bytes].every((b) => b === 0)).toBe(true);
		}

		// 2. cancelled outcome
		{
			const { button, status } = makeUi();
			const bytes = samplePdf();
			const controller = createPdfShareController({
				button,
				status,
				deliver: async () => "cancelled",
			});
			const outcome = await controller.share({
				fetchPdf: async () => ({ bytes, filename: "report.pdf" }),
			});
			expect(outcome).toBe("cancelled");
			expect(button.disabled).toBe(false);
			expect(button.textContent).toBe("Share PDF");
			expect(status.textContent).toBe("Sharing was cancelled.");
			expect([...bytes].every((b) => b === 0)).toBe(true);
		}

		// 3. needs-tap retry then downloaded (default long copy + custom short copy)
		{
			const { button, status } = makeUi("Share S-13 PDF");
			let fetchCount = 0;
			const deliverCalls = [];
			const controller = createPdfShareController({
				button,
				status,
				defaultLabel: "Share S-13 PDF",
				deliver: async (file, _env, allowRetry) => {
					deliverCalls.push({ name: file.name, allowRetry });
					return allowRetry ? "needs-tap" : "downloaded";
				},
			});
			const first = await controller.share({
				fetchPdf: async () => {
					fetchCount += 1;
					return { bytes: samplePdf(), filename: "s13-2030.pdf" };
				},
			});
			expect(first).toBe("needs-tap");
			expect(controller.pending()?.name).toBe("s13-2030.pdf");
			expect(controller.buttonLabel()).toBe("Tap to share s13-2030.pdf");
			expect(button.textContent).toBe("Tap to share s13-2030.pdf");
			expect(status.textContent).toBe("The PDF is ready. Tap again to choose where to send it.");
			expect(button.disabled).toBe(false);

			const second = await controller.share({
				fetchPdf: async () => {
					fetchCount += 1;
					return { bytes: samplePdf(), filename: "should-not-fetch.pdf" };
				},
			});
			expect(second).toBe("downloaded");
			expect(fetchCount).toBe(1);
			expect(deliverCalls).toEqual([
				{ name: "s13-2030.pdf", allowRetry: true },
				{ name: "s13-2030.pdf", allowRetry: false },
			]);
			expect(controller.pending()).toBeNull();
			expect(button.textContent).toBe("Share S-13 PDF");
			expect(status.textContent).toBe("The PDF was downloaded. Open it from your Files or Downloads.");
		}

		// 4. custom short downloaded copy
		{
			const { button, status } = makeUi();
			const controller = createPdfShareController({
				button,
				status,
				downloadedText: "The PDF was downloaded.",
				deliver: async () => "downloaded",
			});
			const outcome = await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "schedule.pdf" }),
			});
			expect(outcome).toBe("downloaded");
			expect(status.textContent).toBe("The PDF was downloaded.");
		}

		// 5. stale generation via reset(), external getGeneration, and isCurrent: () => false still zeroes bytes
		{
			const { button, status } = makeUi();
			const bytes = samplePdf();
			let delivered = false;
			let staleNotified = false;
			let extGen = 0;
			const controller = createPdfShareController({
				button,
				status,
				getGeneration: () => extGen,
				deliver: async () => {
					delivered = true;
					return "shared";
				},
			});
			const outcome = await controller.share({
				fetchPdf: async () => {
					extGen += 1;
					return { bytes, filename: "stale.pdf" };
				},
				onStale: () => {
					staleNotified = true;
					status.textContent = "";
				},
			});
			expect(outcome).toBe("stale");
			expect(delivered).toBe(false);
			expect(staleNotified).toBe(true);
			expect(status.textContent).toBe("");
			expect(button.disabled).toBe(false);
			expect([...bytes].every((b) => b === 0)).toBe(true);

			const bytes2 = samplePdf();
			const overlayClosed = await controller.share({
				isCurrent: () => false,
				fetchPdf: async () => ({ bytes: bytes2, filename: "closed.pdf" }),
			});
			expect(overlayClosed).toBe("stale");
			expect([...bytes2].every((b) => b === 0)).toBe(true);
		}

		// 6. validation failure zeroes bytes and runs error cleanup
		{
			const { button, status } = makeUi("Share S-13 PDF");
			const badBytes = new TextEncoder().encode("<html>bad</html>");
			const errors = [];
			const controller = createPdfShareController({
				button,
				status,
				defaultLabel: "Share S-13 PDF",
			});
			const outcome = await controller.share({
				fetchPdf: async () => ({ bytes: badBytes, filename: "bad.pdf" }),
				validateBytes: (b) => {
					if (!isPdfBytes(b)) throw new Error("Not a valid PDF.");
				},
				onError: (err, info) => {
					errors.push({ message: err.message, stale: info.stale });
				},
			});
			expect(outcome).toBe("error");
			expect([...badBytes].every((b) => b === 0)).toBe(true);
			expect(button.disabled).toBe(false);
			expect(button.textContent).toBe("Share S-13 PDF");
			expect(status.textContent).toBe("");
			expect(errors).toEqual([{ message: "Not a valid PDF.", stale: false }]);
		}

		// 7. pre-flight canShare returning false skips fetch and button lock
		{
			const { button, status } = makeUi();
			let fetched = false;
			const controller = createPdfShareController({ button, status });
			const outcome = await controller.share({
				canShare: () => false,
				fetchPdf: async () => {
					fetched = true;
					return { bytes: samplePdf(), filename: "x.pdf" };
				},
			});
			expect(outcome).toBeNull();
			expect(fetched).toBe(false);
			expect(button.disabled).toBe(false);
		}
	});

	it("createPdfShareController syncs aria-label across needs-tap, settle, reset, error, and stale paths", async () => {
		const samplePdf = () => new TextEncoder().encode("%PDF-1.7\ncontent\n%%EOF\n");
		const makeDomUi = (label = "Share PDF", initialAriaLabel = null) => {
			const container = document.createElement("div");
			const button = document.createElement("button");
			button.type = "button";
			button.textContent = label;
			if (initialAriaLabel !== null) button.setAttribute("aria-label", initialAriaLabel);
			const status = document.createElement("p");
			container.append(button, status);
			return { container, button, status };
		};

		// 1. explicit accessibleContext: needs-tap -> settle, needs-tap -> reset, needs-tap -> error, stale skip
		{
			const context = "S-89 for Part 4: Starting a Conversation, week of 4 Jul 2030";
			const { container, button, status } = makeDomUi("Share PDF", accessibleLabel("Share PDF", context));
			let nextOutcome = "needs-tap";
			let extGen = 0;
			const controller = createPdfShareController({
				button,
				status,
				defaultLabel: "Share PDF",
				accessibleContext: context,
				getGeneration: () => extGen,
				deliver: async () => nextOutcome,
			});

			assertButtonsLabelInName(container, "explicit accessibleContext initial");
			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "S-89_2030_07_04_part_4.pdf" }),
			})).toBe("needs-tap");
			expect(button.textContent).toBe("Tap to share S-89_2030_07_04_part_4.pdf");
			expect(button.getAttribute("aria-label")).toBe(`Tap to share S-89_2030_07_04_part_4.pdf: ${context}`);
			assertButtonsLabelInName(container, "explicit accessibleContext needs-tap");

			// Stale share must not touch textContent or aria-label.
			expect(await controller.share({
				deliver: async () => {
					extGen += 1;
					return "shared";
				},
			})).toBe("stale");
			expect(button.textContent).toBe("Tap to share S-89_2030_07_04_part_4.pdf");
			expect(button.getAttribute("aria-label")).toBe(`Tap to share S-89_2030_07_04_part_4.pdf: ${context}`);

			// Settle restores default visible label and aria-label.
			nextOutcome = "downloaded";
			expect(await controller.share()).toBe("downloaded");
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe(`Share PDF: ${context}`);
			assertButtonsLabelInName(container, "explicit accessibleContext settled");

			// needs-tap -> reset() restores default visible label and aria-label.
			nextOutcome = "needs-tap";
			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "S-89_2030_07_04_part_4.pdf" }),
			})).toBe("needs-tap");
			expect(button.getAttribute("aria-label")).toBe(`Tap to share S-89_2030_07_04_part_4.pdf: ${context}`);
			controller.reset();
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe(`Share PDF: ${context}`);
			assertButtonsLabelInName(container, "explicit accessibleContext reset");

			// needs-tap -> non-stale error restores default visible label and aria-label.
			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "S-89_2030_07_04_part_4.pdf" }),
			})).toBe("needs-tap");
			expect(await controller.share({
				deliver: async () => {
					throw new Error("Share failed");
				},
			})).toBe("error");
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe(`Share PDF: ${context}`);
			assertButtonsLabelInName(container, "explicit accessibleContext error");
		}

		// 2. pre-existing aria-label without accessibleContext: updates on needs-tap and restores on settle, reset, error
		{
			const initialAria = "Share PDF: July 2030 schedule";
			const { container, button, status } = makeDomUi("Share PDF", initialAria);
			let nextOutcome = "needs-tap";
			let extGen = 0;
			const controller = createPdfShareController({
				button,
				status,
				defaultLabel: "Share PDF",
				getGeneration: () => extGen,
				deliver: async () => nextOutcome,
			});

			assertButtonsLabelInName(container, "pre-existing aria-label initial");
			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "schedule-2030-07.pdf" }),
			})).toBe("needs-tap");
			expect(button.textContent).toBe("Tap to share schedule-2030-07.pdf");
			expect(button.getAttribute("aria-label")).toBe("Tap to share schedule-2030-07.pdf");
			assertButtonsLabelInName(container, "pre-existing aria-label needs-tap");

			// Stale share skips aria-label changes.
			expect(await controller.share({
				deliver: async () => {
					extGen += 1;
					return "shared";
				},
			})).toBe("stale");
			expect(button.getAttribute("aria-label")).toBe("Tap to share schedule-2030-07.pdf");

			// Settle restores original aria-label.
			nextOutcome = "shared";
			expect(await controller.share()).toBe("shared");
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe(initialAria);
			assertButtonsLabelInName(container, "pre-existing aria-label settled");

			// needs-tap -> reset() restores original aria-label.
			nextOutcome = "needs-tap";
			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "schedule-2030-07.pdf" }),
			})).toBe("needs-tap");
			expect(button.getAttribute("aria-label")).toBe("Tap to share schedule-2030-07.pdf");
			controller.reset();
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe(initialAria);

			// needs-tap -> error restores original aria-label.
			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "schedule-2030-07.pdf" }),
			})).toBe("needs-tap");
			expect(await controller.share({
				deliver: async () => {
					throw new Error("Retry failed");
				},
			})).toBe("error");
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe(initialAria);
			assertButtonsLabelInName(container, "pre-existing aria-label error");
		}

		// 3. button without accessibleContext or aria-label gains no new aria-label attribute
		{
			const { container, button, status } = makeDomUi("Share S-13 PDF");
			let nextOutcome = "needs-tap";
			const controller = createPdfShareController({
				button,
				status,
				defaultLabel: "Share S-13 PDF",
				deliver: async () => nextOutcome,
			});

			expect(await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "s13-2030.pdf" }),
			})).toBe("needs-tap");
			expect(button.textContent).toBe("Tap to share s13-2030.pdf");
			expect(button.getAttribute("aria-label")).toBeNull();
			assertButtonsLabelInName(container, "no aria-label needs-tap");

			nextOutcome = "shared";
			expect(await controller.share()).toBe("shared");
			expect(button.textContent).toBe("Share S-13 PDF");
			expect(button.getAttribute("aria-label")).toBeNull();

			controller.reset();
			expect(button.getAttribute("aria-label")).toBeNull();
		}
	});

	it("createPdfShareController restores keyboard focus across outcomes, guards re-entrancy, supports button-less calls, and avoids focus theft", async () => {
		const samplePdf = () => new TextEncoder().encode("%PDF-1.7\ncontent\n%%EOF\n");
		document.body.innerHTML = "";
		const dialog = document.createElement("div");
		dialog.setAttribute("role", "dialog");
		const button = document.createElement("button");
		button.type = "button";
		button.textContent = "Share PDF";
		const otherButton = document.createElement("button");
		otherButton.type = "button";
		otherButton.textContent = "Close";
		const status = document.createElement("p");
		dialog.append(button, otherButton, status);
		document.body.appendChild(dialog);

		// 1. Focus restores after downloaded, shared, cancelled, needs-tap (and retry), and error outcomes.
		for (const nextOutcome of ["downloaded", "shared", "cancelled"]) {
			const controller = createPdfShareController({
				button,
				status,
				deliver: async () => nextOutcome,
			});
			button.focus();
			expect(document.activeElement).toBe(button);
			const outcome = await controller.share({
				fetchPdf: async () => {
					expect(button.disabled).toBe(true);
					button.blur();
					expect(document.activeElement).toBe(document.body);
					return { bytes: samplePdf(), filename: `${nextOutcome}.pdf` };
				},
			});
			expect(outcome).toBe(nextOutcome);
			expect(button.disabled).toBe(false);
			expect(document.activeElement).toBe(button);
		}

		// 2. needs-tap updates label/aria-label and restores focus so a second trigger delivers immediately.
		{
			button.setAttribute("aria-label", "Share PDF: S-13");
			let deliverStep = 0;
			const controller = createPdfShareController({
				button,
				status,
				deliver: async () => {
					deliverStep += 1;
					if (deliverStep === 1) {
						button.blur();
						return "needs-tap";
					}
					button.blur();
					return "shared";
				},
			});
			button.focus();
			const first = await controller.share({
				fetchPdf: async () => {
					button.blur();
					return { bytes: samplePdf(), filename: "s13-2030.pdf" };
				},
			});
			expect(first).toBe("needs-tap");
			expect(button.textContent).toBe("Tap to share s13-2030.pdf");
			expect(button.getAttribute("aria-label")).toBe("Tap to share s13-2030.pdf");
			expect(button.disabled).toBe(false);
			expect(document.activeElement).toBe(button);

			const second = await controller.share();
			expect(second).toBe("shared");
			expect(button.textContent).toBe("Share PDF");
			expect(button.getAttribute("aria-label")).toBe("Share PDF: S-13");
			expect(button.disabled).toBe(false);
			expect(document.activeElement).toBe(button);
		}

		// 3. error outcome restores focus to the button.
		{
			const controller = createPdfShareController({ button, status });
			button.focus();
			const outcome = await controller.share({
				fetchPdf: async () => {
					button.blur();
					throw new Error("PDF unavailable");
				},
			});
			expect(outcome).toBe("error");
			expect(button.disabled).toBe(false);
			expect(document.activeElement).toBe(button);
		}

		// 4. Re-entrant share() while btn.disabled is true returns null without starting a duplicate fetch.
		{
			let resolveFetch;
			let fetchCalls = 0;
			const controller = createPdfShareController({
				button,
				status,
				deliver: async () => "downloaded",
			});
			const firstPromise = controller.share({
				fetchPdf: () => {
					fetchCalls += 1;
					return new Promise((resolve) => { resolveFetch = resolve; });
				},
			});
			expect(button.disabled).toBe(true);
			const duplicate = await controller.share({
				fetchPdf: async () => {
					fetchCalls += 1;
					return { bytes: samplePdf(), filename: "dup.pdf" };
				},
			});
			expect(duplicate).toBeNull();
			expect(fetchCalls).toBe(1);
			resolveFetch({ bytes: samplePdf(), filename: "first.pdf" });
			expect(await firstPromise).toBe("downloaded");
			expect(button.disabled).toBe(false);
		}

		// 5. Button-less share() still works.
		{
			const controller = createPdfShareController({
				status,
				deliver: async () => "downloaded",
			});
			const outcome = await controller.share({
				fetchPdf: async () => ({ bytes: samplePdf(), filename: "headless.pdf" }),
			});
			expect(outcome).toBe("downloaded");
		}

		// 6. Does not steal focus if user moved focus to another connected element while in flight.
		{
			const controller = createPdfShareController({
				button,
				status,
				deliver: async () => "downloaded",
			});
			button.focus();
			await controller.share({
				fetchPdf: async () => {
					otherButton.focus();
					return { bytes: samplePdf(), filename: "moved.pdf" };
				},
			});
			expect(document.activeElement).toBe(otherButton);
		}

		// 7. Does not restore focus when the modal closes (hidden) or button disconnects while in flight.
		{
			const controller = createPdfShareController({
				button,
				status,
				deliver: async () => "downloaded",
			});
			button.focus();
			await controller.share({
				fetchPdf: async () => {
					button.blur();
					dialog.hidden = true;
					return { bytes: samplePdf(), filename: "closed.pdf" };
				},
			});
			expect(document.activeElement).toBe(document.body);
			dialog.hidden = false;

			button.focus();
			await controller.share({
				fetchPdf: async () => {
					button.blur();
					button.remove();
					return { bytes: samplePdf(), filename: "removed.pdf" };
				},
			});
			expect(document.activeElement).toBe(document.body);
		}
	});
});

describe("field service meetings and shepherding visits on the Overview", () => {
	const meetingsFixture = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-field-service-meetings-v1.json"), "utf8"),
	);
	const shepherdingFixture = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-shepherding-v1.json"), "utf8"),
	);
	// The congregation's today in both fixtures, and the end of the Overview's range.
	const today = meetingsFixture.bundle.today;
	const to = shiftIsoDate(today, 106);
	const fixtureMeetings = meetingsFixture.assignments.fieldServiceMeetings;
	const fixtureVisits = shepherdingFixture.assignments.shepherdingVisits;
	const overviewKeys = Object.keys(fixtureMeetings[0]);
	// The bundle's one-off, as GET /assignments carries it: the same keys as the fixture's Overview items.
	const oneOff = {
		...Object.fromEntries(
			overviewKeys.map((key) => [key, meetingsFixture.bundle.meetings.find((meeting) => meeting.key === "fsm-one-1")[key] ?? null]),
		),
		youConduct: false,
	};
	const meeting = (overrides = {}) => ({ ...fixtureMeetings[0], ...overrides });
	const away = () => meetingsFixture.rotation.assignmentsAwayDate;
	const visit = (overrides = {}) => ({ ...fixtureVisits[0], ...overrides });
	const meetings = (list) => parseOverviewFieldServiceMeetings({ fieldServiceMeetings: list }, today, to);
	// A site date as the Overview's cards show it, "Saturday, 16 January" in English.
	const siteDate = (value) => new Intl.DateTimeFormat(undefined, { weekday: "long", day: "numeric", month: "long", timeZone: "UTC" })
		.format(new Date(`${value}T12:00:00Z`));
	const visits = (list) => parseOverviewShepherdingVisits({ shepherdingVisits: list }, today, to);

	it("reads the shared fixture's meetings exactly, cancelled ones included", () => {
		expect(today).toBe(shepherdingFixture.bundle.today);
		const parsed = meetings(fixtureMeetings);
		expect(parsed).toEqual(fixtureMeetings);
		expect(parsed.map((entry) => entry.status)).toEqual(["scheduled", "cancelled"]);
		expect(Object.isFrozen(parsed)).toBe(true);
		expect(Object.isFrozen(parsed[0])).toBe(true);
		expect(meetings([oneOff])).toEqual([oneOff]);
	});

	it("knows which meetings the person conducts, and no other value than true means it", () => {
		const own = meetingsFixture.assignmentsYouConduct.fieldServiceMeetings;
		expect(meetings(own).map((entry) => entry.youConduct)).toEqual(own.map((entry) => entry.youConduct));
		expect(own.map((entry) => entry.youConduct)).toContain(true);
		const card = (entry) => fieldServiceMeetingsSection(document, meetings([entry])).querySelector("article").textContent;
		expect(card(own[0])).toContain("You conduct");
		expect(card(own[0])).not.toContain("Conductor:");
		for (const value of [undefined, null, "true", 1]) expect(meetings([meeting({ youConduct: value })])[0].youConduct).toBe(false);
	});

	it("shows a whole-congregation meeting, and an away brother's rotation date without a conductor", () => {
		const away = meetingsFixture.rotation.assignmentsAwayDate;
		const whole = meeting({ key: "fsm-arr-whole-1|2027-01-17", date: "2027-01-17", startTime: "09:30", groupName: meetingsFixture.limits.wholeCongregationName });
		const parsed = meetings([away, whole, fixtureMeetings[0]]);
		expect(parsed.map((entry) => [entry.date, entry.groupName, entry.conductorName])).toEqual([
			["2027-01-16", "Group 1", "Alan Elder"],
			["2027-01-17", "Whole congregation", "Alan Elder"],
			["2027-01-23", "Group 1", null],
		]);
		const cards = [...fieldServiceMeetingsSection(document, parsed).querySelectorAll("article")];
		expect(cards[1].textContent).toContain("Whole congregation");
		expect(cards[2].textContent).not.toContain("Conductor:");
	});

	it("reads each meeting's type, and shows it before the group, but not the ordinary one", () => {
		const labels = meetingsFixture.types.labels;
		expect(Object.keys(labels)).toEqual(meetingsFixture.limits.types);
		expect(meetings(fixtureMeetings).map((entry) => entry.type)).toEqual(["midweek", "midweek"]);
		expect(meetings([away()]).map((entry) => entry.type)).toEqual(["midweek"]);
		const category = (entry) => fieldServiceMeetingsSection(document, meetings([entry])).querySelector(".clm-assignment-category");
		for (const [type, label] of Object.entries(labels)) {
			expect(meetings([meeting({ type })])[0].type).toBe(type);
			// "Midweek" is no news, and wrong for the group's meeting on a Saturday.
			const named = type !== "midweek";
			expect(category(meeting({ type })).textContent).toBe(named ? `${label} · Group 1` : "Group 1");
			// The type alone when the meeting has no group name.
			expect(category(meeting({ type, groupName: null }))?.textContent ?? null).toBe(named ? label : null);
		}
	});

	it("shows a Cart Witnessing meeting as the fixture sends it, with no conductor line", () => {
		const cart = meetingsFixture.types.assignmentsCart;
		expect(Object.keys(cart)).toEqual(overviewKeys);
		const parsed = meetings([cart]);
		expect(parsed).toEqual([cart]);
		const card = fieldServiceMeetingsSection(document, parsed).querySelector("article");
		expect([...card.querySelectorAll("p")].map((node) => node.textContent)).toEqual([
			`${siteDate("2027-01-16")} at ${siteTimeText("09:00")}`,
			"Cart Witnessing · Group 1",
		]);
		expect(card.querySelector("h3").textContent).toBe("Main Road shops");
		expect(card.textContent).not.toContain("Conductor");
		expect(card.textContent).not.toContain("No conductor");
		// Whatever the type, a meeting with no name has no conductor line.
		const none = fieldServiceMeetingsSection(document, meetings([meeting({ conductorName: null })])).querySelector("article");
		expect(none.textContent).not.toContain("Conductor");
	});

	it("keeps a meeting whose type is missing or unknown, and shows its group only", () => {
		const before = Object.fromEntries(Object.entries(fixtureMeetings[0]).filter(([key]) => key !== "type"));
		expect(Object.keys(before)).toHaveLength(overviewKeys.length - 1);
		for (const entry of [before, meeting({ type: "evening_witnessing" }), meeting({ type: null }), meeting({ type: 7 }), meeting({ type: "toString" }), meeting({ type: "" })]) {
			const parsed = meetings([entry]);
			expect(parsed).toHaveLength(1);
			expect(parsed[0].type).toBeNull();
			expect(parsed[0].key).toBe(fixtureMeetings[0].key);
			const card = fieldServiceMeetingsSection(document, parsed).querySelector("article");
			expect(card.querySelector(".clm-assignment-category").textContent).toBe("Group 1");
			expect(card.textContent).toContain("Conductor: Alan Elder");
		}
		// Neither a type nor a group name: no category line at all.
		const bare = fieldServiceMeetingsSection(document, meetings([meeting({ type: "nothing", groupName: null })])).querySelector("article");
		expect(bare.querySelector(".clm-assignment-category")).toBeNull();
		// A card drawn from a meeting an older copy of this file parsed (no type key) still shows its group.
		const older = fieldServiceMeetingsSection(document, [Object.freeze({ ...meetings([meeting()])[0], type: undefined })]).querySelector("article");
		expect(older.querySelector(".clm-assignment-category").textContent).toBe("Group 1");
	});

	it("reads the shared fixture's visits exactly, without notes or the household's id", () => {
		const parsed = visits(fixtureVisits);
		expect(parsed).toEqual(fixtureVisits);
		expect(Object.keys(parsed[0]).sort()).toEqual(["householdName", "id", "otherVisitors", "status", "visitDate"]);
		expect(Object.isFrozen(parsed[0].otherVisitors)).toBe(true);
	});

	it("shows none when an older server leaves the lists out, or sends something else", () => {
		for (const value of [undefined, null, {}, "meetings", 5, true]) {
			expect(parseOverviewFieldServiceMeetings({ fieldServiceMeetings: value }, today, to)).toEqual([]);
			expect(parseOverviewShepherdingVisits({ shepherdingVisits: value }, today, to)).toEqual([]);
		}
		for (const response of [null, undefined, [], "x", {}]) {
			expect(parseOverviewFieldServiceMeetings(response, today, to)).toEqual([]);
			expect(parseOverviewShepherdingVisits(response, today, to)).toEqual([]);
		}
		expect(parseOverviewFieldServiceMeetings({ fieldServiceMeetings: fixtureMeetings }, "soon", to)).toEqual([]);
		expect(parseOverviewShepherdingVisits({ shepherdingVisits: fixtureVisits }, today, null)).toEqual([]);
	});

	it.each([
		["an item that is not an object", null],
		["a list for an item", []],
		["a string for an item", "fsm-1"],
		["a missing key", { key: undefined }],
		["a key with a space", { key: "fsm one" }],
		["a key that is too long", { key: "a".repeat(301) }],
		["an impossible date", { date: "2027-02-30" }],
		["a date before the congregation's today", { date: "2027-01-10" }],
		["a date after the Overview's range", { date: shiftIsoDate(today, 107) }],
		["an unknown status", { status: "postponed" }],
		["a missing status", { status: undefined }],
		["a time without its leading zero", { startTime: "8:30" }],
		["an hour past 23", { startTime: "24:00" }],
		["a minute past 59", { startTime: "08:60" }],
		["a number for the time", { startTime: 830 }],
		["no location", { locationLabel: undefined }],
		["an empty location", { locationLabel: "" }],
		["a blank location", { locationLabel: "   " }],
		["a location over 120 characters", { locationLabel: "a".repeat(121) }],
		["a location over two lines", { locationLabel: "Kingdom Hall\nBack room" }],
		["a group name over 120 characters", { groupName: "a".repeat(121) }],
		["a number for the group", { groupName: 1 }],
		["a control character in the conductor's name", { conductorName: "Alan\u0007Elder" }],
		["a conductor's name over 255 characters", { conductorName: "a".repeat(256) }],
		["Zoom text over 500 characters", { zoomUrl: `https://zoom.example/${"a".repeat(480)}` }],
		["a number for the Zoom text", { zoomUrl: 123 }],
		["notes over 1000 characters", { locationNotes: "a".repeat(1001) }],
		["an object for the notes", { locationNotes: { text: "Back door" } }],
	])("leaves out only the meeting with %s", (_name, overrides) => {
		const bad = overrides === null || Array.isArray(overrides) || typeof overrides === "string"
			? overrides
			: meeting({ key: "fsm-bad|2027-01-20", date: "2027-01-20", ...overrides });
		expect(meetings([fixtureMeetings[0], bad, fixtureMeetings[1]]).map((entry) => entry.key)).toEqual(
			fixtureMeetings.map((entry) => entry.key),
		);
	});

	it("counts characters like the server's mb_strlen, and keeps line breaks only where they belong", () => {
		expect(meetings([meeting({ locationLabel: "😀".repeat(120) })])[0].locationLabel).toHaveLength(240);
		expect(meetings([meeting({ locationLabel: "😀".repeat(121) })])).toEqual([]);
		expect(meetings([meeting({ locationNotes: "é".repeat(1000) })])[0].locationNotes).toHaveLength(1000);
		const [parsed] = meetings([meeting({
			locationLabel: "Zoë — back door",
			locationNotes: "Park on the street\r\nRing\tthe bell",
			zoomUrl: "https://zoom.example/j/123\nPasscode: 4567",
		})]);
		expect(parsed.locationLabel).toBe("Zoë — back door");
		expect(parsed.locationNotes).toBe("Park on the street\nRing\tthe bell");
		expect(parsed.zoomUrl).toBe("https://zoom.example/j/123\nPasscode: 4567");
	});

	it("treats blank or absent optional text as none", () => {
		const [parsed] = meetings([meeting({ groupName: undefined, conductorName: "", zoomUrl: "  ", locationNotes: undefined })]);
		expect(parsed.groupName).toBeNull();
		expect(parsed.conductorName).toBeNull();
		expect(parsed.zoomUrl).toBeNull();
		expect(parsed.locationNotes).toBeNull();
	});

	it("shows at most eight meetings, by date and time, each once", () => {
		const dates = ["2027-01-20", "2027-01-12", "2027-01-15", "2027-01-13", "2027-01-18", "2027-01-14", "2027-01-19", "2027-01-17", "2027-01-16"];
		const list = dates.map((date) => meeting({ key: `fsm-arr|${date}`, date }));
		list.push(meeting({ key: "fsm-arr|2027-01-12", date: "2027-01-12", locationLabel: "A repeat" }));
		list.push(meeting({ key: "fsm-evening|2027-01-12", date: "2027-01-12", startTime: "07:00" }));
		const parsed = meetings(list);
		expect(parsed).toHaveLength(8);
		expect(parsed.map((entry) => entry.key)).toEqual([
			"fsm-evening|2027-01-12",
			"fsm-arr|2027-01-12",
			"fsm-arr|2027-01-13",
			"fsm-arr|2027-01-14",
			"fsm-arr|2027-01-15",
			"fsm-arr|2027-01-16",
			"fsm-arr|2027-01-17",
			"fsm-arr|2027-01-18",
		]);
		expect(parsed[1].locationLabel).toBe("Kingdom Hall");
	});

	it.each([
		["an item that is not an object", null],
		["a bad id", { id: "shep call" }],
		["a completed visit", { status: "completed" }],
		["a cancelled visit", { status: "cancelled" }],
		["an unknown status", { status: "done" }],
		["an impossible date", { visitDate: "2027-13-01" }],
		["a visit before the congregation's today", { visitDate: "2027-01-10" }],
		["a visit after the Overview's range", { visitDate: shiftIsoDate(today, 107) }],
		["no household", { householdName: undefined }],
		["a blank household", { householdName: " " }],
		["a household over two lines", { householdName: "Dora\nPublisher" }],
		["no list of the other visitors", { otherVisitors: undefined }],
		["a name for the other visitors", { otherVisitors: "Ben Servant" }],
		["six other visitors", { otherVisitors: ["A", "B", "C", "D", "E", "F"] }],
		["a blank visitor", { otherVisitors: ["Ben Servant", ""] }],
		["a number for a visitor", { otherVisitors: [7] }],
	])("leaves out only the visit with %s", (_name, overrides) => {
		const bad = overrides === null ? null : visit({ id: "shep-bad", visitDate: "2027-01-15", ...overrides });
		const later = visit({ id: "shep-later", visitDate: "2027-01-21", status: "postponed", otherVisitors: [] });
		expect(visits([fixtureVisits[0], bad, later]).map((entry) => entry.id)).toEqual(["shep-call-3", "shep-later"]);
	});

	it("shows at most twenty visits, by date, each once", () => {
		const list = Array.from({ length: 25 }, (_, index) => visit({ id: `shep-${index}`, visitDate: shiftIsoDate(today, 25 - index) }));
		list.push(visit({ id: "shep-24", visitDate: shiftIsoDate(today, 60), householdName: "A repeat" }));
		const parsed = visits(list);
		expect(parsed).toHaveLength(20);
		expect(parsed[0].id).toBe("shep-24");
		expect(parsed[0].visitDate).toBe(shiftIsoDate(today, 1));
		expect(parsed.every((entry, index) => index === 0 || parsed[index - 1].visitDate <= entry.visitDate)).toBe(true);
		expect(parsed.some((entry) => entry.householdName === "A repeat")).toBe(false);
	});

	it("links Zoom text only when it is one https address", () => {
		expect(zoomLinkHref("https://zoom.example/j/123")).toBe("https://zoom.example/j/123");
		expect(zoomLinkHref("  https://zoom.example/j/123?pwd=abc  ")).toBe("https://zoom.example/j/123?pwd=abc");
		for (const text of [
			"http://zoom.example/j/123",
			"javascript:alert(1)",
			"data:text/html,<script>alert(1)</script>",
			"zoom.example/j/123",
			"Meeting ID 123 456 7890",
			"https://zoom.example/j/123\nPasscode: 4567",
			"https://zoom.us@elsewhere.example/j/123",
			"https://user:secret@zoom.example/j/123",
			"https://",
			"",
			null,
			undefined,
			42,
		]) {
			expect(zoomLinkHref(text), String(text)).toBeNull();
		}
	});

	it("says who else goes on a visit", () => {
		expect(shepherdingCompanionsText([])).toBe("Just you");
		expect(shepherdingCompanionsText(["Ben Servant"])).toBe("With Ben Servant");
		expect(shepherdingCompanionsText(["Ben Servant", "Carl Elder"])).toBe("With Ben Servant and Carl Elder");
		expect(shepherdingCompanionsText(["Ben", "Carl", "Dan"])).toBe("With Ben, Carl and Dan");
	});

	it("shows a site-local time in the reader's clock style", () => {
		const expected = new Intl.DateTimeFormat(undefined, { hour: "numeric", minute: "2-digit", timeZone: "UTC" })
			.format(new Date(Date.UTC(2000, 0, 1, 8, 30)));
		expect(siteTimeText("08:30")).toBe(expected);
		expect(siteTimeText("8:30")).toBe("8:30");
	});

	it("draws the meetings: details for a scheduled one, only Cancelled for a cancelled one", () => {
		expect(fieldServiceMeetingsSection(document, [])).toBeNull();
		const section = fieldServiceMeetingsSection(document, meetings([...fixtureMeetings, oneOff]));
		expect(section.querySelector("h2").textContent).toBe("Field service meetings");
		expect(section.getAttribute("aria-labelledby")).toBe(section.querySelector("h2").id);
		const cards = [...section.querySelectorAll("article")];
		expect(cards.map((card) => card.querySelector("h3").textContent)).toEqual(["Kingdom Hall", "Brother Servant's home", "Kingdom Hall"]);
		for (const card of cards) expect(card.getAttribute("aria-labelledby")).toBe(card.querySelector("h3").id);
		expect(new Set(cards.map((card) => card.querySelector("h3").id)).size).toBe(3);

		const [saturday, oneOffCard, cancelled] = cards;
		const texts = (card) => [...card.querySelectorAll("p")].map((node) => node.textContent);
		expect(texts(saturday)).toEqual([
			`${siteDate("2027-01-16")} at ${siteTimeText("08:30")}`,
			"Group 1",
			"Conductor: Alan Elder",
			"Use the back entrance",
		]);
		expect(saturday.querySelector("a")).toBeNull();

		const link = oneOffCard.querySelector("a");
		expect(link.textContent).toBe("https://zoom.example/j/123");
		expect(link.getAttribute("href")).toBe("https://zoom.example/j/123");
		expect(link.target).toBe("_blank");
		expect(link.rel).toBe("noopener noreferrer");
		expect(link.parentElement.textContent).toBe("Zoom: https://zoom.example/j/123");

		expect(cancelled.className).toContain("clm-assignment-card--cancelled");
		expect(texts(cancelled).at(-1)).toBe("Cancelled");
		expect(cancelled.textContent).not.toContain("Alan Elder");
		expect(cancelled.textContent).not.toContain("Use the back entrance");
	});

	it("knows what a \"Can't make it?\" notice is about, only on a meeting the person conducts", () => {
		const contract = meetingsFixture.cannotMakeIt;
		const own = meetings(meetingsFixture.assignmentsYouConduct.fieldServiceMeetings);
		expect(own).toEqual(meetingsFixture.assignmentsYouConduct.fieldServiceMeetings);
		expect(own.map(fieldServiceMeetingNoticeItem).map((item) => item?.id ?? null)).toEqual([contract.request.target, "fsm:fsm-one-1:2027-01-19", null, null]);
		expect(fieldServiceMeetingNoticeItem(own[0])).toEqual({
			id: contract.request.target,
			type: "field_service",
			title: "Field service meeting",
			roleLabel: "Group 1, 08:30",
			occurrenceDate: "2027-01-16",
			status: "active",
			askLabel: "Can\u2019t make it?",
		});

		// Nothing on a cancelled meeting, on somebody else's, or for a target this page cannot read.
		expect(fieldServiceMeetingNoticeItem({ ...own[0], status: "cancelled" })).toBeNull();
		expect(meetings(fixtureMeetings).map(fieldServiceMeetingNoticeItem)).toEqual([null, null]);
		for (const broken of ["meeting:a-1", "fsm:x", "fsm:a b:2027-01-16", 7, undefined]) {
			expect(meetings([meeting({ noticeTarget: broken })])[0].noticeTarget).toBeNull();
		}
	});

	it("Change overseer sends the conductor of one date and nothing else, as the contract says", () => {
		const contract = meetingsFixture.changeOverseer;
		const bundle = parseFieldServiceMeetingsBundle(meetingsFixture.bundle);
		const [weekly, single, cancelled] = bundle.meetings;
		const carl = contract.request.conductorParticipantId;
		expect(buildFieldServiceOverseerPayload({ ...weekly, date: contract.request.date }, carl)).toEqual({ error: null, payload: contract.request });
		expect(buildFieldServiceOverseerPayload(cancelled, carl)).toEqual({ error: null, payload: contract.requestStored });
		expect(buildFieldServiceOverseerPayload(weekly, "")).toEqual({ error: meetingsFixture.wording.changeOverseer.missing, payload: null });
		expect(buildFieldServiceOverseerPayload(weekly, weekly.conductorParticipantId)).toEqual({ error: null, payload: null });

		expect(fieldServiceOverseerDates(bundle, { arrangementId: "fsm-arr-sat-1" })).toEqual([weekly]);
		expect(fieldServiceOverseerDates(bundle, { key: single.key })).toEqual([single]);
		expect(fieldServiceOverseerDates({ meetings: [{ ...weekly, type: "cart_witnessing" }] }, { arrangementId: "fsm-arr-sat-1" })).toEqual([]);

		// This morning's meeting is over: the dates start at the next one, unless it is opened from that date itself.
		const { started, firstOffered } = contract.held;
		const raw = Object.entries(started).map(([date, begun]) => ({ ...meetingsFixture.bundle.meetings[0], key: `fsm-arr-sat-1|${date}`, date, started: begun }));
		const later = parseFieldServiceMeetingsBundle({ ...meetingsFixture.bundle, meetings: raw });
		const dates = (which) => fieldServiceOverseerDates(later, which).map((meeting) => meeting.date);
		expect(dates({ arrangementId: "fsm-arr-sat-1" })).toEqual([firstOffered]);
		expect(dates({ arrangementId: "fsm-arr-sat-1", key: raw[1].key })).toEqual([firstOffered]);
		expect(dates({ arrangementId: "fsm-arr-sat-1", key: raw[0].key })).toEqual(Object.keys(started));
		// An older plugin does not say it, and nothing is left out.
		const unsaid = { ...raw[0] };
		delete unsaid.started;
		expect(parseFieldServiceMeetingsBundle({ ...meetingsFixture.bundle, meetings: [unsaid] }).meetings[0].started).toBe(false);

		expect(fieldServiceMeetingForNotice(bundle, "fsm:fsm-arr-sat-1:2027-01-16")).toBe(weekly);
		expect(fieldServiceMeetingForNotice(bundle, "fsm:fsm-one-1:2027-01-19")).toBe(single);
		for (const gone of ["fsm:fsm-one-1:2027-01-20", "fsm:fsm-arr-sat-1:2027-02-06", "meeting:a-1", null]) {
			expect(fieldServiceMeetingForNotice(bundle, gone)).toBeNull();
		}

		// Candidate awayDates are validated and deduplicated, and absent awayDates from older plugins default to [].
		const olderCandidate = { ...meetingsFixture.bundle.candidates[1] };
		delete olderCandidate.awayDates;
		const withAway = parseFieldServiceMeetingsBundle({
			...meetingsFixture.bundle,
			candidates: [
				{ ...meetingsFixture.bundle.candidates[0], awayDates: ["2027-01-16", "2027-01-16", "not-a-date", 42] },
				olderCandidate,
			],
		});
		expect(withAway.candidates[0].awayDates).toEqual(["2027-01-16"]);
		expect(withAway.candidates[1].awayDates).toEqual([]);
	});

	it("shows other Zoom text and every name as plain text", () => {
		const hostile = '<img src="x" onerror="alert(1)">';
		const section = fieldServiceMeetingsSection(document, meetings([
			meeting({ locationLabel: hostile, conductorName: hostile, zoomUrl: "Meeting ID 123 456\nPasscode: 4567", locationNotes: hostile }),
		]));
		expect(section.querySelector("img")).toBeNull();
		expect(section.querySelector("a")).toBeNull();
		expect(section.querySelector("h3").textContent).toBe(hostile);
		expect(section.querySelector(".clm-assignment-zoom").textContent).toBe("Zoom: Meeting ID 123 456\nPasscode: 4567");
		expect(section.querySelector(".clm-assignment-notes").textContent).toBe(hostile);

		const visitsSection = shepherdingVisitsSection(document, visits([visit({ householdName: hostile, otherVisitors: [hostile] })]));
		expect(visitsSection.querySelector("img")).toBeNull();
		expect(visitsSection.querySelector("h3").textContent).toBe(`Visit to ${hostile}`);
	});

	it("draws the visits with who else goes, and says when one is postponed or Date TBD", () => {
		expect(shepherdingVisitsSection(document, [])).toBeNull();
		const section = shepherdingVisitsSection(document, visits([
			...fixtureVisits,
			visit({ id: "shep-call-4", visitDate: "2027-01-28", status: "postponed", householdName: "Eve Publisher", otherVisitors: [] }),
		]));
		expect(section.querySelector("h2").textContent).toBe("Shepherding visits");
		const cards = [...section.querySelectorAll("article")];
		expect(cards.map((card) => card.querySelector("h3").textContent)).toEqual([
			"Visit to Dora Publisher and Sam Publisher",
			"Visit to Dora Publisher",
			"Visit to Eve Publisher",
		]);
		expect(cards[0].querySelector(".clm-assignment-date").textContent).toBe("Date TBD");
		expect(cards[1].querySelector(".clm-assignment-role").textContent).toBe("With Ben Servant");
		expect(cards[1].querySelector(".clm-assignment-status")).toBeNull();
		expect(cards[1].querySelector(".clm-assignment-date").textContent).toBe(siteDate("2027-01-14"));
		expect(cards[2].querySelector(".clm-assignment-role").textContent).toBe("Just you");
		expect(cards[2].querySelector(".clm-assignment-status").textContent).toBe("Postponed");
	});

	it("exposes the four text-scale presets and falls back to default", () => {
		expect(TEXT_SCALE_STORAGE_KEY).toBe("clm-app-text-scale");
		expect(TEXT_SCALES.map((entry) => entry.id)).toEqual(["small", "default", "large", "extra_large"]);
		expect(normalizeTextScale("large")).toBe("large");
		expect(normalizeTextScale("extra_large")).toBe("extra_large");
		expect(normalizeTextScale("unknown")).toBe("default");
		expect(normalizeTextScale(null)).toBe("default");
	});

	it("validates offline snapshot freshness and clock skew limits", () => {
		expect(OFFLINE_COPY_PREF_KEY).toBe("clm-app-keep-offline-copy");
		expect(OFFLINE_SNAPSHOT_MAX_AGE_MS).toBe(30 * 24 * 60 * 60 * 1000);
		expect(OFFLINE_SNAPSHOT_CLOCK_SKEW_MS).toBe(24 * 60 * 60 * 1000);
		expect(OFFLINE_SNAPSHOT_REWRITE_MS).toBe(60 * 60 * 1000);
		expect(OFFLINE_MAP_BATCH_LIMIT).toBe(20);

		const now = Date.UTC(2030, 0, 15, 12, 0, 0);
		expect(isOfflineSnapshotFresh(now - 1000, now)).toBe(true);
		expect(isOfflineSnapshotFresh(now - OFFLINE_SNAPSHOT_MAX_AGE_MS + 1000, now)).toBe(true);
		expect(isOfflineSnapshotFresh(now - OFFLINE_SNAPSHOT_MAX_AGE_MS - 1, now)).toBe(false);
		expect(isOfflineSnapshotFresh(now + OFFLINE_SNAPSHOT_CLOCK_SKEW_MS - 1000, now)).toBe(true);
		expect(isOfflineSnapshotFresh(now + OFFLINE_SNAPSHOT_CLOCK_SKEW_MS + 1000, now)).toBe(false);
		expect(isOfflineSnapshotFresh(0, now)).toBe(false);
		expect(isOfflineSnapshotFresh("bad", now)).toBe(false);
	});

	it("falls back offline only for transient network/server errors, never 401/403", () => {
		expect(shouldFallbackToOffline(new TypeError("Failed to fetch"))).toBe(true);
		expect(shouldFallbackToOffline({ name: "AbortError" })).toBe(true);
		expect(shouldFallbackToOffline({ status: 0 })).toBe(true);
		expect(shouldFallbackToOffline({ status: 503 })).toBe(true);
		expect(shouldFallbackToOffline({ status: 500 })).toBe(true);
		expect(shouldFallbackToOffline({ status: 401 })).toBe(false);
		expect(shouldFallbackToOffline({ status: 403 })).toBe(false);
		expect(shouldFallbackToOffline({ status: 400 })).toBe(false);
	});

	it("formats offline byte sizes and saved-copy timestamps", () => {
		expect(formatOfflineBytes(0)).toBe("0 B");
		expect(formatOfflineBytes(500)).toBe("500 B");
		expect(formatOfflineBytes(2048)).toBe("2.0 KB");
		expect(formatOfflineBytes(1.5 * 1024 * 1024)).toBe("1.5 MB");
		const label = formatSavedCopyTime(Date.UTC(2030, 0, 15, 12, 30, 0));
		expect(typeof label).toBe("string");
		expect(label.length).toBeGreaterThan(0);
		expect(formatSavedCopyTime(0)).toBe("");
	});

	it("validates Web Push subscription status responses", () => {
		const validKey = "B" + "A".repeat(86);
		const parsed = validateWebPushStatus({
			vapidPublicKey: validKey,
			subscribed: true,
			notifyMessages: false,
			notifyAssignments: true,
		});
		expect(parsed).toEqual({
			vapidPublicKey: validKey,
			subscribed: true,
			notifyMessages: false,
			notifyAssignments: true,
			notifyInbox: true,
			notifyReports: true,
			// An older plugin does not send the key: reminders count as available.
			reportRemindersAvailable: true,
		});
		expect(validateWebPushStatus({ vapidPublicKey: validKey, reportRemindersAvailable: false }).reportRemindersAvailable).toBe(false);
		expect(validateWebPushStatus({ vapidPublicKey: validKey, reportRemindersAvailable: 0 }).reportRemindersAvailable).toBe(true);
		expect(
			validateWebPushStatus({
				vapidPublicKey: validKey,
				subscribed: true,
				notifyMessages: true,
				notifyAssignments: false,
				notifyInbox: false,
				notifyReports: false,
			})
		).toMatchObject({ notifyInbox: false, notifyReports: false });
		expect(() => validateWebPushStatus(null)).toThrow();
		expect(() => validateWebPushStatus({ vapidPublicKey: "short" })).toThrow();
	});

	it("offers notifications only where a tap could turn them on, and subscribes unasked only a new connection on an allowed device", () => {
		const base = { supported: true, standalone: true, permission: "default", dismissed: false };
		expect(notificationOfferStep(base)).toBe("offer");
		expect(notificationOfferStep({ ...base, permission: "granted" })).toBe("check");
		expect(notificationOfferStep({ ...base, permission: "denied" })).toBe("blocked");
		expect(notificationOfferStep({ ...base, permission: "denied", dismissed: true })).toBe("none");
		expect(notificationOfferStep({ ...base, permission: "denied", standalone: false })).toBe("none");
		expect(notificationOfferStep({ ...base, permission: "unsupported" })).toBe("none");
		expect(notificationOfferStep({ ...base, supported: false })).toBe("none");
		expect(notificationOfferStep({ ...base, standalone: false })).toBe("none");
		expect(notificationOfferStep({ ...base, dismissed: true })).toBe("none");
		expect(notificationOfferStep({ ...base, permission: "granted", dismissed: true })).toBe("none");

		expect(notificationOfferAfterStatus({ subscribed: true, workerReady: true, freshConnection: true })).toBe("none");
		expect(notificationOfferAfterStatus({ subscribed: false, workerReady: false, freshConnection: true })).toBe("none");
		expect(notificationOfferAfterStatus({ subscribed: false, workerReady: true, freshConnection: true })).toBe("subscribe");
		expect(notificationOfferAfterStatus({ subscribed: false, workerReady: true, freshConnection: false })).toBe("offer");
		expect(NOTIFICATION_OFFER_DISMISSED_KEY).toBe("clm-app-notification-offer-dismissed");

		expect(notificationOfferErrorText(Object.assign(new Error("Tap Enable notifications"), { code: "notifications_not_allowed" })))
			.toBe("Notifications were not allowed. You can turn them on later in Settings.");
		expect(notificationOfferErrorText(new Error("You are offline."))).toBe("You are offline.");
		expect(notificationOfferErrorText(null)).toBe("Notifications could not be turned on. You can try again in Settings.");
	});

	it("draws the Turn on notifications card and asks from the tap itself, with every kind on", async () => {
		const enabled = [];
		let dismissed = 0;
		let finishEnable = () => {};
		const webPush = {
			enable: (kinds) => {
				enabled.push(kinds);
				return new Promise((resolve) => {
					finishEnable = resolve;
				});
			},
			dismissOffer: () => {
				dismissed += 1;
			},
		};
		const messages = [];
		let done = 0;
		const callbacks = {
			onMessage: (text, kind, focus) => messages.push({ text, kind, focus }),
			onDone: () => {
				done += 1;
			},
		};
		const card = notificationOfferCard(document, webPush, callbacks);
		document.body.append(card);
		const heading = card.querySelector("h2");
		expect(heading?.textContent).toBe("Notifications");
		expect(card.getAttribute("aria-labelledby")).toBe(heading?.id);
		const [turnOn, notNow] = Array.from(card.querySelectorAll("button"));
		expect(turnOn.textContent).toBe("Turn on notifications");
		expect(turnOn.type).toBe("button");
		expect(notNow.textContent).toBe("Not now");
		expect(notNow.type).toBe("button");
		expect(card.contains(document.activeElement)).toBe(false);

		turnOn.click();
		// Synchronously, inside the tap.
		expect(enabled).toEqual([{ notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true }]);
		expect(turnOn.disabled).toBe(true);
		expect(notNow.disabled).toBe(true);
		turnOn.click();
		notNow.click();
		expect(enabled).toHaveLength(1);
		expect(dismissed).toBe(0);
		finishEnable({ subscribed: true });
		await vi.waitFor(() => expect(done).toBe(1));
		expect(messages).toEqual([
			{ text: "Notifications are on for this device. You can choose which alerts you get in Settings.", kind: "success", focus: true },
		]);

		const second = notificationOfferCard(document, { enable: () => Promise.reject(new Error("blocked")), dismissOffer: webPush.dismissOffer }, callbacks);
		second.querySelectorAll("button")[1].click();
		expect(dismissed).toBe(1);
		expect(done).toBe(2);
		expect(messages.at(-1)).toEqual({ text: "You can turn on notifications later in Settings.", kind: "info", focus: true });

		const third = notificationOfferCard(document, { enable: () => Promise.reject(new Error("Notifications are blocked.")) }, callbacks);
		third.querySelectorAll("button")[0].click();
		await vi.waitFor(() => expect(done).toBe(3));
		expect(messages.at(-1)).toEqual({ text: "Notifications are blocked.", kind: "error", focus: true });
		card.remove();
	});

	it("rests the card as Not now does when the device's question is answered Don't Allow, and only then", async () => {
		let dismissed = 0;
		let done = 0;
		const messages = [];
		const callbacks = {
			onMessage: (text, kind, focus) => messages.push({ text, kind, focus }),
			onDone: () => {
				done += 1;
			},
		};
		const refusing = (error) => ({
			enable: () => Promise.reject(error),
			dismissOffer: () => {
				dismissed += 1;
			},
		});
		const blocked = Object.assign(new Error("Notifications are blocked for this app."), { code: "notifications_blocked" });
		notificationOfferCard(document, refusing(blocked), callbacks).querySelectorAll("button")[0].click();
		await vi.waitFor(() => expect(done).toBe(1));
		expect(dismissed).toBe(1);
		expect(messages.at(-1)).toEqual({ text: "Notifications are blocked for this app.", kind: "error", focus: true });

		// The question closed without an answer, or anything else that went wrong: no rest.
		const unanswered = Object.assign(new Error("Tap Enable notifications"), { code: "notifications_not_allowed" });
		notificationOfferCard(document, refusing(unanswered), callbacks).querySelectorAll("button")[0].click();
		await vi.waitFor(() => expect(done).toBe(2));
		notificationOfferCard(document, refusing(new Error("You are offline.")), callbacks).querySelectorAll("button")[0].click();
		await vi.waitFor(() => expect(done).toBe(3));
		expect(dismissed).toBe(1);

		// A page without dismissOffer still closes the card.
		notificationOfferCard(document, { enable: () => Promise.reject(blocked) }, callbacks).querySelectorAll("button")[0].click();
		await vi.waitFor(() => expect(done).toBe(4));
	});

	it("rests the card for 7 days after Not now, by the device's clock", () => {
		vi.useFakeTimers();
		try {
			const tapped = Date.UTC(2026, 11, 3, 8, 0, 0);
			expect(NOTIFICATION_OFFER_PAUSE_MS).toBe(7 * 24 * 60 * 60 * 1000);
			// Nothing kept: offered.
			expect(notificationOfferPause(null, tapped)).toEqual({ dismissed: false, store: null });
			expect(notificationOfferPause("", tapped)).toEqual({ dismissed: false, store: null });

			vi.setSystemTime(tapped + 60_000);
			expect(notificationOfferPause(String(tapped))).toEqual({ dismissed: true, store: null });
			vi.setSystemTime(tapped + 6 * 24 * 60 * 60 * 1000 + 23 * 60 * 60 * 1000);
			expect(notificationOfferPause(String(tapped))).toEqual({ dismissed: true, store: null });
			vi.setSystemTime(tapped + NOTIFICATION_OFFER_PAUSE_MS - 1);
			expect(notificationOfferPause(String(tapped)).dismissed).toBe(true);
			vi.setSystemTime(tapped + NOTIFICATION_OFFER_PAUSE_MS);
			expect(notificationOfferPause(String(tapped))).toEqual({ dismissed: false, store: null });
			vi.setSystemTime(tapped + 30 * 24 * 60 * 60 * 1000);
			expect(notificationOfferPause(String(tapped))).toEqual({ dismissed: false, store: null });
		} finally {
			vi.useRealTimers();
		}
	});

	it("reads any value that is not a time, or a time ahead of the clock, as Not now tapped just now", () => {
		const now = Date.UTC(2026, 11, 3, 8, 0, 0);
		for (const stored of ["1", "0", "true", "yes", "1700000000000.5", "-5", "12345678901234567890", " 1764748800000"]) {
			expect(notificationOfferPause(stored, now)).toEqual({ dismissed: true, store: String(now) });
		}
		// The clock was put back: rests 7 days from now, not longer.
		expect(notificationOfferPause(String(now + 3 * 24 * 60 * 60 * 1000), now)).toEqual({ dismissed: true, store: String(now) });
		// The time kept for the migrated "1" then rests the card for the usual 7 days.
		expect(notificationOfferPause(String(now), now + NOTIFICATION_OFFER_PAUSE_MS - 1).dismissed).toBe(true);
		expect(notificationOfferPause(String(now), now + NOTIFICATION_OFFER_PAUSE_MS).dismissed).toBe(false);
	});

	it("draws the blocked card with the Settings app's steps and only Not now, never asking the device", () => {
		let enabled = 0;
		let dismissed = 0;
		const webPush = {
			enable: () => {
				enabled += 1;
				return Promise.resolve({ subscribed: true });
			},
			dismissOffer: () => {
				dismissed += 1;
			},
		};
		const messages = [];
		let done = 0;
		const card = notificationBlockedCard(document, webPush, {
			onMessage: (text, kind, focus) => messages.push({ text, kind, focus }),
			onDone: () => {
				done += 1;
			},
		});
		document.body.append(card);
		try {
			expect(card.dataset.clmNotificationOffer).toBe("1");
			expect(card.dataset.clmNotificationOfferKind).toBe("blocked");
			const heading = card.querySelector("h2");
			expect(heading?.textContent).toBe("Notifications");
			expect(card.getAttribute("aria-labelledby")).toBe(heading?.id);
			expect(card.querySelector("p")?.textContent).toContain("Notifications are blocked for this app");
			const steps = Array.from(card.querySelectorAll("ol li")).map((item) => item.textContent);
			expect(steps).toEqual([...NOTIFICATION_BLOCKED_STEPS]);
			expect(steps.join(" ")).toContain("Open the Settings app on this iPhone or iPad.");
			expect(steps).toContain("Tap Notifications, then Cong. Assistant (or the name you gave this app on your Home Screen).");
			expect(steps.join(" ")).toContain("Turn on Allow Notifications.");
			expect(steps.join(" ")).toContain("Come back to this app");
			const buttons = Array.from(card.querySelectorAll("button"));
			expect(buttons.map((button) => button.textContent)).toEqual(["Not now"]);
			expect(buttons[0].type).toBe("button");
			expect(buttons[0].dataset.clmNotificationOfferLater).toBe("1");
			expect(card.contains(document.activeElement)).toBe(false);

			buttons[0].click();
			buttons[0].click();
			expect(dismissed).toBe(1);
			expect(done).toBe(1);
			expect(enabled).toBe(0);
			expect(messages).toEqual([
				{ text: "You can allow notifications later in the Settings app on this device.", kind: "info", focus: true },
			]);
		} finally {
			card.remove();
		}
	});

	it("gives the iPhone or iPad's Settings steps only there, and the browser's site settings anywhere else", () => {
		const messages = [];
		const build = (isAppleDevice) => notificationBlockedCard(document, { dismissOffer: () => {}, isAppleDevice }, {
			onMessage: (text) => messages.push(text),
			onDone: () => {},
		});
		const stepsOf = (card) => Array.from(card.querySelectorAll("ol li")).map((item) => item.textContent);

		const apple = build(() => true);
		expect(stepsOf(apple)).toEqual([...NOTIFICATION_BLOCKED_STEPS]);
		apple.querySelector("button").click();

		const browser = build(() => false);
		expect(stepsOf(browser)).toEqual([...NOTIFICATION_BLOCKED_BROWSER_STEPS]);
		expect(stepsOf(browser)).toEqual([
			"Open this browser’s settings for this site (Site settings, or Permissions).",
			"Set Notifications to Allow.",
			"Come back to this app and tap Turn on notifications.",
		]);
		expect(browser.textContent).not.toContain("iPhone or iPad");
		browser.querySelector("button").click();

		expect(messages).toEqual([
			"You can allow notifications later in the Settings app on this device.",
			"You can allow notifications later in this browser’s settings for this site.",
		]);
	});

	it("parses the shared mobile inbox fixture and formats badges/categories", () => {
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-inbox-v1.json"), "utf8")
		);
		const parsed = parseInbox(fixture.inbox);
		expect(parsed.unreadCount).toBe(3);
		expect(parsed.items).toHaveLength(4);
		expect(parsed.items[0].title).toBe("Field service report");
		expect(parsed.items[0].targetTab).toBe("field_service");
		expect(inboxCategoryLabel(parsed.items[0].category)).toBe("Field service report");
		expect(inboxCategoryLabel(parsed.items[3].category)).toBe("Talk away");
		expect(formatInboxBadge(0)).toBe("");
		expect(formatInboxBadge(3)).toBe("3");
		expect(formatInboxBadge(120)).toBe("99+");
		// The button's name says what the badge's number means.
		expect(inboxButtonLabel(0)).toBe("Inbox");
		expect(inboxButtonLabel(1)).toBe("Inbox, 1 unread update");
		expect(inboxButtonLabel(120)).toBe("Inbox, 120 unread updates");
		expect(() => parseInbox({ items: "bad" })).toThrow();
	});

	it("leaves out one inbox item it cannot read and keeps the rest", () => {
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-inbox-v1.json"), "utf8")
		);
		const [first, second, ...rest] = fixture.inbox.items;
		const parsed = parseInbox({
			...fixture.inbox,
			items: [
				// A body over the 500-character limit (an older server could send one).
				{ ...first, body: "x".repeat(501) },
				// No destination, and a destination this app does not know: the Overview.
				{ ...second, id: `${second.id}-null-tab`, targetTab: null },
				{ ...second, id: `${second.id}-new-tab`, targetTab: "hall_duties" },
				// A kind and a category from a newer server.
				{ ...second, id: `${second.id}-new-kind`, kind: "hall_duty_assigned" },
				{ ...second, id: `${second.id}-new-category`, category: "hall_duty" },
				"not an item",
				second,
				// A repeated ID is left out; the first copy stays.
				{ ...second, title: "Repeated" },
				...rest,
				// A later copy of the skipped item still shows.
				first,
			],
		});
		expect(parsed.items.map((item) => item.id)).toEqual([
			...["-null-tab", "-new-tab", "-new-kind", "-new-category"].map((ending) => `${second.id}${ending}`),
			second.id,
			...rest.map((item) => item.id),
			first.id,
		]);
		// What this app does not know shows as a plain update that opens the Overview.
		expect(parsed.items.slice(0, 5).map((item) => [item.kind, item.category, item.targetTab])).toEqual([
			["assignment_assigned", "midweek_part", "assignments"],
			["assignment_assigned", "midweek_part", "assignments"],
			["update", "midweek_part", "assignments"],
			["assignment_assigned", "update", "assignments"],
			["assignment_assigned", "midweek_part", "assignments"],
		]);
		expect(inboxCategoryLabel(parsed.items[3].category)).toBe("Update");
		expect(parsed.items[4].title).toBe(second.title);
		// A code that is not one at all is still a broken item.
		for (const broken of [{ kind: "Hall Duty" }, { kind: 7 }, { category: "<b>hall</b>" }, { category: "" }]) {
			expect(parseInbox({ ...fixture.inbox, items: [{ ...second, ...broken }] }).items).toEqual([]);
		}
		expect(parsed.unreadCount).toBe(fixture.inbox.unreadCount);
		expect(Object.isFrozen(parsed.items)).toBe(true);

		// Every item unreadable: an empty inbox, not an error.
		expect(parseInbox({ ...fixture.inbox, items: [{ ...first, body: "" }] }).items).toEqual([]);
	});

	it("reads the notices about requests waiting for an answer", () => {
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-inbox-v1.json"), "utf8")
		);
		const parsed = parseInbox({ ...fixture.inbox, ...fixture.requestNotices });
		expect(parsed.unreadCount).toBe(2);
		expect(parsed.items.map((item) => [item.kind, inboxCategoryLabel(item.category), item.title, item.body])).toEqual([
			["publisher_request", "Midweek meeting", "A publisher can’t do a part", "Ada Example can’t do Bible Reading (Student) on Thu 24 Jan 2030."],
			["territory_request", "Territory", "Territory card request", "Group 1 asked for Territory 11 (Oak Ridge)."],
		]);
	});

	it("reads the shared inbox edge fixture: shows the valid items, skips or falls back for the rest", () => {
		const edge = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-inbox-edge-v1.json"), "utf8")
		);
		const ids = parseInbox(edge.inbox).items.map((item) => item.id);
		for (const id of edge.expected.alwaysShownIds) {
			expect(ids).toContain(id);
		}
		const known = [...edge.expected.alwaysShownIds, ...edge.expected.mayBeSkippedIds];
		const unknown = parseInbox(edge.inbox).items.find((item) => item.id === "notif-kind-unknown");
		expect(inboxCategoryLabel(unknown.category)).toBe(edge.expected.fallbackCategoryLabel);
		expect(ids.every((id) => known.includes(id))).toBe(true);
		expect(
			parseInbox(edge.inbox).items.every((item) => ["assignments", "field_service"].includes(item.targetTab))
		).toBe(true);
	});

	it("still rejects an inbox answer whose envelope is wrong", () => {
		const fixture = JSON.parse(
			readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-inbox-v1.json"), "utf8")
		);
		const inbox = fixture.inbox;
		expect(() => parseInbox(null)).toThrow("The inbox response is invalid.");
		expect(() => parseInbox([])).toThrow("The inbox response is invalid.");
		expect(() => parseInbox({ ...inbox, items: undefined })).toThrow("The inbox response is invalid.");
		expect(() => parseInbox({ ...inbox, items: Array.from({ length: 201 }, () => inbox.items[0]) }))
			.toThrow("The inbox response is invalid.");
		expect(() => parseInbox({ ...inbox, unreadCount: -1 })).toThrow("The inbox unread count is invalid.");
		expect(() => parseInbox({ ...inbox, unreadCount: "3" })).toThrow("The inbox unread count is invalid.");
		expect(() => parseInbox({ ...inbox, version: "not-hex" })).toThrow("The inbox version is invalid.");
		expect(() => parseInbox({ ...inbox, versionToken: "zz" })).toThrow("The inbox version token is invalid.");
	});
});

describe("a saved Overview read on a later day", () => {
	// Saved on Thursday 10 January 2030, Johannesburg time.
	const saved = () => parseAssignmentOverview(response([
		item({ id: "thursday", occurrenceDate: "2030-01-10", bucket: "today" }),
		item({ id: "sunday", occurrenceDate: "2030-01-13", bucket: "thisWeek" }),
		item({ id: "later", occurrenceDate: "2030-01-22", bucket: "upcoming" }),
		item({ id: "cancelled", occurrenceDate: "2030-01-27", bucket: "upcoming", status: "cancelled" }),
	]));
	const buckets = (overview) => Object.fromEntries(overview.items.map((entry) => [entry.id, entry.bucket]));

	it("sorts the items for today when it is opened later the same week", () => {
		const overview = rebaseAssignmentOverview(saved(), Date.parse("2030-01-13T10:00:00+02:00"));
		expect([overview.today, overview.weekStart, overview.weekEnd]).toEqual(["2030-01-13", "2030-01-07", "2030-01-13"]);
		expect(buckets(overview)).toEqual({ thursday: "past", sunday: "today", later: "upcoming", cancelled: "upcoming" });
		expect(overview.counts).toMatchObject({ today: 1, restOfWeek: 0, thisWeek: 1, upcoming: 1, past: 1, cancelled: 1, total: 4 });
		expect(Object.isFrozen(overview) && Object.isFrozen(overview.items)).toBe(true);
	});

	it("moves to the week it is opened in, two weeks later", () => {
		const overview = rebaseAssignmentOverview(saved(), Date.parse("2030-01-22T06:00:00+02:00"));
		expect([overview.today, overview.weekStart, overview.weekEnd]).toEqual(["2030-01-22", "2030-01-21", "2030-01-27"]);
		expect(buckets(overview)).toEqual({ thursday: "past", sunday: "past", later: "today", cancelled: "thisWeek" });
		expect(overview.counts).toMatchObject({ today: 1, restOfWeek: 0, thisWeek: 1, upcoming: 0, past: 2 });
		// The range the copy covers is unchanged.
		expect([overview.from, overview.to]).toEqual(["2030-01-01", "2030-04-30"]);
	});

	it("uses the congregation's date, not the device's or UTC's", () => {
		// 23:30 UTC on the 10th is already the 11th in Johannesburg.
		expect(rebaseAssignmentOverview(saved(), Date.parse("2030-01-10T23:30:00Z")).today).toBe("2030-01-11");
	});

	it("leaves a copy read the same day, or with the clock set back, as it was saved", () => {
		const overview = saved();
		expect(rebaseAssignmentOverview(overview, Date.parse("2030-01-10T21:00:00+02:00"))).toBe(overview);
		expect(rebaseAssignmentOverview(overview, Date.parse("2029-12-25T12:00:00Z"))).toBe(overview);
		expect(rebaseAssignmentOverview({ ...overview, timezone: "Nowhere/Invalid" }, Date.parse("2030-01-13T10:00:00Z")).today).toBe("2030-01-10");
	});

	it("sorts the administrator Overview too, which carries no week of its own", () => {
		const { weekStart, weekEnd, counts, ...adminShaped } = saved();
		void weekStart; void weekEnd; void counts;
		const overview = rebaseAssignmentOverview(adminShaped, Date.parse("2030-01-13T10:00:00+02:00"));
		expect(buckets(overview).sunday).toBe("today");
		expect(overview.counts.today).toBe(1);
	});
});

describe("what the saved copy keeps of GET /assignments", () => {
	it("keeps the Overview, the next talk, the group's meetings and group visits, and nothing else", () => {
		const answer = {
			...response([item()]),
			contractVersion: 2,
			assignments: [{ id: "raw" }],
			nextPublicTalk: { id: "talk-1" },
			fieldServiceMeetings: [{ key: "fsm-1" }],
			groupVisits: [{ id: "visit-1" }],
			shepherdingVisits: [{ id: "shep-1", householdName: "Dora Publisher", otherVisitors: ["Ben Servant"] }],
			selfService: { notices: [{ id: "notice-1" }] },
		};
		const copy = offlineAssignmentsCopy(answer);
		expect(Object.keys(copy).sort()).toEqual(["fieldServiceMeetings", "from", "groupVisits", "nextPublicTalk", "overview", "to"]);
		expect(JSON.stringify(copy)).not.toContain("Dora Publisher");
		// What is kept still reads as an Overview.
		expect(parseAssignmentOverview(copy).items).toHaveLength(1);
		expect(parseOverviewShepherdingVisits(copy, "2030-01-10", "2030-04-30")).toEqual([]);
		// An older server's answer has no extras to copy.
		expect(Object.keys(offlineAssignmentsCopy(response([]))).sort()).toEqual(["from", "overview", "to"]);
		expect(offlineAssignmentsCopy(null)).toBeNull();
	});
});

describe("reads that give up on a silent network", () => {
	it("stops waiting after the limit with an error the saved copy can stand in for", async () => {
		expect(OFFLINE_READ_TIMEOUT_MS).toBe(12_000);
		vi.useFakeTimers();
		const signals = [];
		vi.stubGlobal("fetch", (url, options) => new Promise((resolve, reject) => {
			signals.push(options.signal);
			options.signal.addEventListener("abort", () => reject(new DOMException("Aborted", "AbortError")));
		}));
		try {
			const pending = fetchWithTimeout("https://example.test/wp-json/clm-mobile/v1/assignments", { method: "GET" }, 12_000);
			const outcome = pending.then(() => null, (error) => error);
			await vi.advanceTimersByTimeAsync(11_999);
			expect(signals[0].aborted).toBe(false);
			await vi.advanceTimersByTimeAsync(1);
			const error = await outcome;
			expect(error.message).toBe("WordPress did not answer in time. Check your connection and try again.");
			expect(shouldFallbackToOffline(error)).toBe(true);
		} finally {
			vi.useRealTimers();
			vi.unstubAllGlobals();
		}
	});

	it("passes an answer and a network failure through, and leaves a request without a limit alone", async () => {
		const calls = [];
		const failure = new TypeError("Failed to fetch");
		vi.stubGlobal("fetch", async (url, options) => {
			calls.push(options);
			if (String(url).endsWith("/down")) throw failure;
			return "answer";
		});
		try {
			expect(await fetchWithTimeout("https://example.test/up", { method: "GET" }, 12_000)).toBe("answer");
			expect(calls[0].signal).toBeInstanceOf(AbortSignal);
			await expect(fetchWithTimeout("https://example.test/down", { method: "GET" }, 12_000)).rejects.toBe(failure);
			expect(await fetchWithTimeout("https://example.test/up", { method: "POST" }, 0)).toBe("answer");
			expect(calls[2].signal).toBeUndefined();
		} finally {
			vi.unstubAllGlobals();
		}
	});
});

describe("participant schedule (since plugin 0.1.221)", () => {
	const fixture = () => JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-schedule-participant-v1.json"), "utf8"),
	);
	const managerFixture = () => JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-schedule-v2.json"), "utf8"),
	);

	it("reads the participant view of GET /schedule, read-only", () => {
		const schedule = parseParticipantSchedule(fixture());
		expect(schedule.today).toBe("2030-01-09");
		expect(schedule.terminology).toEqual({
			midweekMeetingLabel: "Thursday meeting",
			weekendMeetingLabel: "Sunday meeting",
			publicTalkLabel: "Public talk",
		});
		const week = schedule.weeks[0];
		expect(week.parts.map((part) => part.id)).toEqual([
			"part-chairman", "part-opening-comments", "part-bible-reading", "part-demonstration", "part-living",
		]);
		const demonstration = week.parts[3];
		expect(demonstration.slots.map((slot) => [slot.role, slot.assignment?.participantId ?? null])).toEqual([
			["student", "participant-student"],
			["assistant", null],
		]);
		expect(week.parts[4].startTimeOverride).toBe("20:05");
		expect(week.supportAssignments.map((row) => [row.roleLabel, row.meetingScope])).toEqual([
			["Hall attendant", "both"],
			["Platform", "weekend"],
		]);
		expect(schedule.serviceAssignments.map((row) => row.kind)).toEqual(["weekday_group_lead", "cart_group"]);
		expect(schedule.publicTalks[0].hospitality).toEqual({ canOffer: true, arranged: false, mine: false, groups: [] });
		// Nothing that could offer a change is kept, whatever the answer says.
		const json = JSON.stringify(schedule);
		for (const key of ["canChange", "canEdit", "canClear", "expectedToken", "rowVersion", "supportCopy", "supportPolicy", "actionReason"]) {
			expect(json).not.toContain(`"${key}"`);
		}
	});

	it("reads a manager's answer the same way, keeping no manager field", () => {
		const schedule = parseParticipantSchedule(managerFixture());
		const json = JSON.stringify(schedule);
		expect(schedule.weeks[0].parts.find((part) => part.circuitVisitRole === "serviceTalk").externalSpeakerName).toBe("Morgan Example");
		for (const key of ["canManagePublicTalks", "canChange", "expectedToken", "speakerCongregation", "supportCopy"]) {
			expect(json).not.toContain(`"${key}"`);
		}
	});

	it("refuses a malformed or oversized answer", () => {
		expect(() => parseParticipantSchedule(null)).toThrow();
		expect(() => parseParticipantSchedule({ ...fixture(), contractVersion: "2" })).toThrow();
		expect(() => parseParticipantSchedule({ ...fixture(), from: "2030-02-30" })).toThrow();
		expect(() => parseParticipantSchedule({ ...fixture(), from: "2030-02-01", to: "2030-01-01" })).toThrow();
		const badDate = fixture();
		badDate.weeks[0].meetingDate = "next week";
		expect(() => parseParticipantSchedule(badDate)).toThrow();
		const badName = fixture();
		badName.weeks[0].parts[0].assignmentSlots[0].assignment.displayName = "Alex\u202eExample";
		expect(() => parseParticipantSchedule(badName)).toThrow();
		const badId = fixture();
		badId.publicTalks[0].id = "talk with spaces";
		expect(() => parseParticipantSchedule(badId)).toThrow();
		const tooManyWeeks = fixture();
		tooManyWeeks.weeks = Array.from({ length: 1001 }, () => fixture().weeks[0]);
		expect(() => parseParticipantSchedule(tooManyWeeks)).toThrow();
		const tooManyParts = fixture();
		const parts = Array.from({ length: 100 }, () => tooManyParts.weeks[0].parts[0]);
		tooManyParts.weeks = Array.from({ length: 31 }, () => ({ ...tooManyParts.weeks[0], parts }));
		expect(() => parseParticipantSchedule(tooManyParts)).toThrow(/too large/);
	});

	it("starts weeks on Monday and labels them as Android does", () => {
		expect(scheduleWeekStart("2030-01-09")).toBe("2030-01-07");
		expect(scheduleWeekStart("2030-01-07")).toBe("2030-01-07");
		expect(scheduleWeekStart("2030-01-13")).toBe("2030-01-07");
		expect(scheduleWeekRangeLabel("2026-10-07")).toBe("5\u201311 October 2026");
		expect(scheduleWeekRangeLabel("2026-10-01")).toBe("28 September \u2013 4 October 2026");
		expect(scheduleWeekRangeLabel("2026-01-01")).toBe("29 December 2025 \u2013 4 January 2026");
	});

	it("bounds the weeks by the range and anything outside it", () => {
		const schedule = parseParticipantSchedule(fixture());
		expect(scheduleWeekBounds(schedule)).toEqual({ first: "2029-12-31", last: "2030-01-28" });
		const raw = fixture();
		raw.publicTalks[0].date = "2030-02-09";
		expect(scheduleWeekBounds(parseParticipantSchedule(raw))).toEqual({ first: "2029-12-31", last: "2030-02-04" });
	});

	it("shows one week's items: meetings by meeting date, the support team by either meeting", () => {
		const raw = fixture();
		// The weekend falls in the next week; the team shows in both.
		raw.weeks[0].meetingDate = "2030-01-13";
		raw.weeks[0].weekendDate = "2030-01-14";
		const schedule = parseParticipantSchedule(raw);
		const first = scheduleSectionsForWeek(schedule, "2030-01-09");
		expect(first.meetingWeeks).toHaveLength(1);
		expect(first.supportTeams).toHaveLength(1);
		expect(first.publicTalks).toHaveLength(1);
		expect(first.serviceAssignments).toHaveLength(2);
		const next = scheduleSectionsForWeek(schedule, "2030-01-14");
		expect(next.meetingWeeks).toHaveLength(0);
		expect(next.supportTeams).toHaveLength(1);
		expect(next.publicTalks).toHaveLength(0);
		const all = scheduleSectionsForWeek(schedule, null);
		expect(all.meetingWeeks).toHaveLength(1);
		expect(all.serviceAssignments).toHaveLength(2);
		// A week with no support role held has no support team.
		raw.weeks[0].supportAssignments = [];
		expect(scheduleSectionsForWeek(parseParticipantSchedule(raw), "2030-01-09").supportTeams).toEqual([]);
	});

	it("shows a section chip once per section, never on the opening parts", () => {
		const parts = parseParticipantSchedule(fixture()).weeks[0].parts;
		expect(parts.map((_, index) => scheduleShowsPartSection(parts, index))).toEqual([false, false, true, true, true]);
		expect(scheduleShowsPartSection([parts[2], parts[2]], 1)).toBe(false);
		expect(scheduleSectionLabel("ministry")).toBe("APPLY YOURSELF TO THE FIELD MINISTRY");
		expect(scheduleSectionLabel("other_section")).toBe("Other Section");
		expect(scheduleRoleLabel("watchtower_reader")).toBe("Watchtower Reader");
	});

	it("moves a saved schedule's today on to the congregation's date now, never back", () => {
		const saved = parseParticipantSchedule(fixture());
		expect(saved.today).toBe("2030-01-09");
		// A week later, in the site's time zone (Africa/Johannesburg, UTC+2).
		const later = rebaseScheduleToday(saved, Date.parse("2030-01-16T10:00:00+02:00"));
		expect(later.today).toBe("2030-01-16");
		expect(scheduleWeekStart(later.today)).toBe("2030-01-14");
		expect(later.weeks).toBe(saved.weeks);
		expect(Object.isFrozen(later)).toBe(true);
		// 23:30 UTC is already the next day at the congregation.
		expect(rebaseScheduleToday(saved, Date.parse("2030-01-10T23:30:00Z")).today).toBe("2030-01-11");
		// The same day, or a device clock behind the copy, leaves it as saved.
		expect(rebaseScheduleToday(saved, Date.parse("2030-01-09T20:00:00+02:00"))).toBe(saved);
		expect(rebaseScheduleToday(saved, Date.parse("2029-12-01T10:00:00+02:00"))).toBe(saved);
		// An unknown time zone, or an older server's answer without a date, too.
		const unknownZone = { ...saved, timezone: "Not/AZone" };
		expect(rebaseScheduleToday(unknownZone, Date.parse("2030-01-16T10:00:00Z"))).toBe(unknownZone);
		const noToday = { ...saved, today: null };
		expect(rebaseScheduleToday(noToday, Date.parse("2030-01-16T10:00:00Z"))).toBe(noToday);
		const noZone = { ...saved, timezone: null };
		expect(rebaseScheduleToday(noZone, Date.parse("2030-01-16T10:00:00Z"))).toBe(noZone);
		expect(rebaseScheduleToday(null)).toBe(null);
	});

	it("saves only the schedule itself for offline viewing", () => {
		const raw = {
			...managerFixture(),
			publisherNotices: [{ id: "notice-1" }],
			hospitalityGroupChoices: [{ id: 1, label: "Group 1" }],
			canManageGroupVisits: true,
		};
		const copy = offlineScheduleCopy(raw);
		expect(Object.keys(copy)).toEqual([
			"contractVersion", "congregationName", "from", "to", "today", "timezone", "terminology",
			"supportRoles", "serviceKinds", "weeks", "serviceAssignments", "publicTalks",
		]);
		expect("supportCopy" in copy.weeks[0]).toBe(false);
		expect(copy.weeks[0].parts).toEqual(raw.weeks[0].parts);
		expect(raw.weeks[0].supportCopy).not.toBeNull();
		// What was saved still reads back as the schedule.
		expect(parseParticipantSchedule(copy).weeks).toHaveLength(1);
	});
});

// Schedules that stay a draft until they are published (plugin 0.1.329).
describe("schedule drafts", () => {
	const contract = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-schedule-drafts-v1.json"), "utf8"),
	);
	const participant = (change = {}) => ({
		...JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-schedule-participant-v1.json"), "utf8")),
		...change,
	});
	const TODAY = "2030-01-09";
	const none = { midweek: [], support: [], service: [], publicTalks: [] };

	it("uses the words of the contract", () => {
		expect(DRAFT_BADGE).toBe(contract.words.badge);
		expect(NOT_PUBLISHED_YET).toBe(contract.words.emptyUnpublished);
		expect(SCHEDULE_DRAFT_NAMES).toEqual(contract.words.names);
		expect(SCHEDULE_DRAFT_KINDS).toEqual(Object.keys(contract.words.names));
	});

	it("reads the months that are not published, and none from an older plugin", () => {
		expect(parseUnpublishedMonths(contract.unpublishedMonths)).toEqual(contract.unpublishedMonths);
		for (const missing of [undefined, null, {}]) expect(parseUnpublishedMonths(missing)).toEqual(none);
		// A schedule that a later plugin adds is not known here.
		expect(parseUnpublishedMonths({ ...contract.unpublishedMonths, cleaning: ["2030-01"] })).toEqual(contract.unpublishedMonths);
		for (const broken of [[], "2030-01", { midweek: "2030-01" }, { midweek: ["2030-13"] }, { midweek: ["January"] }, { support: [1] }]) {
			expect(() => parseUnpublishedMonths(broken), JSON.stringify(broken)).toThrow(/Invalid schedule/);
		}
		const schedule = parseParticipantSchedule(participant({ unpublishedMonths: contract.unpublishedMonths }));
		expect(schedule.unpublishedMonths).toEqual(contract.unpublishedMonths);
		expect(scheduleNotPublished(schedule, "support", "2030-01")).toBe(true);
		expect(scheduleNotPublished(schedule, "midweek", "2030-01")).toBe(false);
		// The saved copy keeps them, and one saved before them reads as published.
		const copy = offlineScheduleCopy(participant({ unpublishedMonths: contract.unpublishedMonths }));
		expect(parseParticipantSchedule(copy).unpublishedMonths).toEqual(contract.unpublishedMonths);
		const older = participant();
		delete older.unpublishedMonths;
		expect(parseParticipantSchedule(older).unpublishedMonths).toEqual(none);
		expect(scheduleNotPublished(null, "support", "2030-01")).toBe(false);
	});

	it("knows the month a date is published with: its Monday's, except for the first-week afternoon", () => {
		expect(scheduleOwnerMonth("2030-01-31")).toBe("2030-01");
		expect(scheduleOwnerMonth("2030-02-02")).toBe("2030-01");
		expect(scheduleOwnerMonth("2030-02-02", "weekday_group_lead")).toBe("2030-01");
		expect(scheduleOwnerMonth("2030-02-02", "first_week_afternoon_lead")).toBe("2030-02");
		expect(scheduleMonthLabel("2030-01")).toBe("January 2030");
		expect(scheduleMonthLabel("2030-01", false)).toBe("January");
	});

	it("reads which names of a talk, a weekend and a week wait", () => {
		const raw = participant();
		raw.publicTalks[0].draftRoles = [...contract.publisherTalk.draftRoles, "singer"];
		expect(parseParticipantSchedule(raw).publicTalks[0].draftRoles).toEqual(["speaker"]);
		delete raw.publicTalks[0].draftRoles;
		expect(parseParticipantSchedule(raw).publicTalks[0].draftRoles).toEqual([]);
		raw.publicTalks[0].draftRoles = [1];
		expect(() => parseParticipantSchedule(raw)).toThrow();
		expect(parseParticipantSchedule(participant()).weeks[0].scheduleMonth).toBe("2030-01");
	});

	it("says a week has nothing published yet only of a schedule that is in use, and of a meeting that is held", () => {
		const hidden = { midweek: ["2030-01"], support: ["2030-01"], service: ["2030-01"], publicTalks: ["2030-01"] };
		const kinds = (change) => unpublishedScheduleKinds(parseParticipantSchedule({ ...participant({ unpublishedMonths: hidden }), ...change }), "2030-01-07");
		expect(kinds({})).toEqual(["midweek", "support", "service", "publicTalks"]);
		expect(kinds({ publicTalks: [] })).toEqual(["midweek", "support", "service"]);
		expect(kinds({ serviceAssignments: [] })).toEqual(["midweek", "support", "publicTalks"]);
		expect(kinds({ unpublishedMonths: none })).toEqual([]);
		const [week] = participant().weeks;
		expect(kinds({ weeks: [{ ...week, weekendCancelled: true }] })).toEqual(["midweek", "support", "service"]);
		expect(kinds({ weeks: [{ ...week, cancelled: true, midweekCancelled: true, weekendCancelled: true }] })).toEqual(["midweek", "service"]);
	});

	it("computes unpublished months per active schedule kind across all dates or one week, skipping months with visible rows", () => {
		const [week] = participant().weeks;
		const [talk] = participant().publicTalks;
		const [service] = participant().serviceAssignments;
		const schedule = parseParticipantSchedule({
			...participant({
				unpublishedMonths: {
					midweek: ["2030-01", "2030-02", "2030-03"],
					support: ["2030-01", "2030-03", "2030-02"],
					service: ["2030-01", "2030-02"],
					publicTalks: ["2030-01", "2030-02", "2030-03"],
				},
			}),
			weeks: [
				// January has both midweek programme and support team.
				{ ...week, scheduleMonth: "2030-01" },
				// February has a midweek programme card (no support team), and its weekend meeting is cancelled.
				{ ...week, id: "week-2", meetingDate: "2030-02-07", nominalMeetingDate: "2030-02-07", weekendDate: "2030-02-10", scheduleMonth: "2030-02", supportAssignments: [], weekendCancelled: true },
			],
			publicTalks: [{ ...talk, date: "2030-01-13" }],
			serviceAssignments: [
				{ ...service, date: "2030-01-10", participantName: "Jordan Example" },
				{ ...service, id: "svc-2", date: "2030-02-08", participantId: null, participantName: null },
			],
		});
		expect(unpublishedScheduleMonths(schedule, null)).toEqual({
			// January and February already render midweek programme cards; March has none.
			midweek: ["2030-03"],
			// January has support rows; February and March do not (sorted chronologically).
			support: ["2030-02", "2030-03"],
			// January has a named service row; February only has an unnamed row.
			service: ["2030-02"],
			// January has a talk, February has a cancelled weekend card; March has none.
			publicTalks: ["2030-03"],
		});
		// Single-week mode only evaluates that week's owner month.
		expect(unpublishedScheduleMonths(schedule, "2030-02-04")).toEqual({
			midweek: [],
			support: ["2030-02"],
			service: ["2030-02"],
			publicTalks: [],
		});
		// Unused kinds (zero items across loaded dates) produce no unpublished months.
		const unused = parseParticipantSchedule({
			...participant({ unpublishedMonths: { midweek: ["2030-02"], support: ["2030-02"], service: ["2030-02"], publicTalks: ["2030-02"] } }),
			publicTalks: [],
			serviceAssignments: [],
		});
		expect(unpublishedScheduleMonths(unused, null)).toEqual({
			midweek: ["2030-02"],
			support: ["2030-02"],
			service: [],
			publicTalks: [],
		});
		expect(scheduleNotPublishedMonthText("support", "2026-11")).toBe("The names for November 2026 will show here once they are published.");
		expect(scheduleNotPublishedMonthText("publicTalks", "2026-11")).toBe("The public talks for November 2026 will show here once they are published.");
	});

	it("reads the summaries of whoever plans, and null for everybody else", () => {
		const drafts = parseScheduleDrafts(contract.drafts);
		expect(drafts.map(({ kind, month, published, waiting, people, firstDate, urgent }) => ({ kind, month, published, waiting, people, firstDate, urgent })))
			.toEqual(contract.drafts.map(({ kind, month, published, waiting, people, firstDate, urgent }) => ({ kind, month, published, waiting, people, firstDate, urgent })));
		expect(parseScheduleDrafts(undefined)).toBeNull();
		expect(parseScheduleDrafts([])).toEqual([]);
		expect(parseScheduleDrafts([{ kind: "cleaning" }, contract.drafts[0]])).toHaveLength(1);
		const [first] = contract.drafts;
		for (const broken of [{}, "drafts", [null], [{ ...first, waiting: -1 }], [{ ...first, waiting: "1" }], [{ ...first, month: "2030-1" }], [{ ...first, published: "yes" }], [{ ...first, firstDate: "soon" }]]) {
			expect(() => parseScheduleDrafts(broken), JSON.stringify(broken)).toThrow();
		}
	});

	it("words the bar of a month: what waits, when the first is, and the button", () => {
		const [midweek, support, service, talks] = parseScheduleDrafts(contract.drafts);
		expect(scheduleDraftWords(support, TODAY)).toEqual({
			text: "January 2030 is not published yet. 2 names are hidden from publishers.",
			first: "The first is tomorrow.",
			button: "Publish January…",
		});
		expect(scheduleDraftWords(midweek, TODAY)).toEqual({ text: "1 name in January 2030 waits to be published.", first: "", button: "Publish 1 name…" });
		expect(scheduleDraftWords(service, TODAY)).toBeNull();
		expect(scheduleDraftWords({ ...talks, waiting: 0, firstDate: null }, TODAY)).toEqual({ text: scheduleNotPublishedText(["2030-02"]), first: "", button: null });
		expect(scheduleNotPublishedText(["2030-02"])).toBe("February 2030 is not published yet. Names you choose stay hidden until you publish.");
		expect(scheduleNotPublishedText(["2030-01", "2030-02"])).toBe("January 2030 and February 2030 are not published yet. Names you choose stay hidden until you publish.");
		// Among the things to do only while the first name is near, and not once it is over.
		expect(scheduleDraftNeed(support, TODAY)).toEqual({ title: "Publish the support roster", line: "January 2030: 2 names, the first is tomorrow" });
		expect(scheduleDraftNeed(support, "2030-01-10").line).toBe("January 2030: 2 names, the first is today");
		expect(scheduleDraftNeed(support, "2030-01-11")).toBeNull();
		expect(scheduleDraftNeed(midweek, TODAY)).toBeNull();
	});

	it("reads one month with its names and words the Publish dialog", () => {
		const detail = parseScheduleDraftDetail(contract.detail);
		expect(detail.stateToken).toBe(contract.publish.request.expectedToken);
		const words = schedulePublishWords(detail);
		expect(words.title).toBe("Publish the support roster for January 2030?");
		expect(words.people).toBe("1 person will get a notice, and everyone will see these names.");
		expect(words.withoutApp).toBe("1 person doesn’t use the app: tell them yourself.");
		expect(words.dates.map(({ lines }) => lines[0].noApp)).toEqual(["", "No app"]);
		// The answer of a server that does not say who has the app, and one where nobody has it.
		const everybody = schedulePublishWords(parseScheduleDraftDetail({ ...contract.detail, withoutApp: undefined }));
		expect([everybody.people, everybody.withoutApp]).toEqual(["2 people will get a notice, and everyone will see these names.", ""]);
		const nobody = schedulePublishWords(parseScheduleDraftDetail({ ...contract.detail, withoutApp: 2 }));
		expect([nobody.people, nobody.withoutApp]).toEqual(["Everyone will see these names. Nobody gets a notice.", "2 people don’t use the app: tell them yourself."]);
		expect(words.problems).toBe("1 name needs a look.");
		expect(words.dates.map(({ date, lines }) => [date, lines.map(({ name, role, problem }) => [name, role, problem])])).toEqual([
			["2030-01-10", [["Jordan Example", "Welcome attendant", ""]]],
			["2030-01-17", [["Robin Example", "Welcome attendant", "Away on this date"]]],
		]);
		const talk = schedulePublishWords(parseScheduleDraftDetail({ ...contract.detail, kind: "publicTalks", month: "2030-02", people: 0, withoutApp: 0, picks: contract.talkPicks }));
		expect(talk.people).toBe("Everyone will see these names. Nobody gets a notice.");
		expect(talk.problems).toBe("");
		expect(talk.dates[0].lines[0].role).toBe("Public talk (No. 12 — Example title)");
		// A cancelled meeting is said once for its date.
		const cancelled = schedulePublishWords(parseScheduleDraftDetail({ ...contract.detail, picks: contract.detail.picks.map((pick) => ({ ...pick, held: pick.date !== "2030-01-10" })) }));
		expect(cancelled.dates.map(({ notHeld }) => notHeld)).toEqual(["No meeting on this date: nobody is told.", ""]);
		// A part's title has up to 500 characters, and the server adds the role and the classroom.
		const long = `${"T".repeat(500)} (Assistant), Auxiliary classroom 2`;
		expect(parseScheduleDraftDetail({ ...contract.detail, picks: [{ ...contract.detail.picks[0], label: long }] }).picks[0].label).toBe(long);
		for (const broken of [null, {}, { ...contract.detail, stateToken: "short" }, { ...contract.detail, kind: "cleaning" }, { ...contract.detail, picks: null }, { ...contract.detail, picks: [{ name: "No date" }] }]) {
			expect(() => parseScheduleDraftDetail(broken), JSON.stringify(broken)?.slice(0, 60)).toThrow();
		}
	});

	it("says how many people get a notice once it is published", () => {
		const published = parseScheduleDraftDetail(contract.publish.response);
		expect(published.told).toBe(1);
		expect(published.withoutApp).toBe(1);
		expect(published.offlineFollowUp).toEqual([
			{ date: "2030-01-17", participantId: "participant-away", name: "Robin Example", label: "Welcome attendant", context: "" },
		]);
		expect(schedulePublishedText(published.told)).toBe("Published. 1 person gets a notice.");
		expect(schedulePublishedText(2)).toBe("Published. 2 people get a notice.");
		expect(schedulePublishedText(1)).toBe("Published. 1 person gets a notice.");
		expect(schedulePublishedText(0)).toBe("Published.");
	});

	it("groups conflicts and offline follow-up assignments by person for callouts and copy text", () => {
		const detail = parseScheduleDraftDetail({
			...contract.detail,
			withoutApp: 3,
			offlineFollowUp: [
				{ date: "2030-01-10", participantId: "p-grace", name: "Grace Mokoena", label: "Microphone carrier", context: "" },
				{ date: "2030-01-17", participantId: "p-grace", name: "Grace Mokoena", label: "Microphone carrier", context: "" },
				{ date: "2030-01-24", participantId: "p-sam", name: "Samuel Jacobs", label: "Stage attendant", context: "Main hall" },
				// Whom Robin replaces: he is told, not Robin, who has the app.
				{ date: "2030-01-24", participantId: "p-fay", name: "Fay Example", label: "Watchtower conductor", context: "no longer assigned" },
			],
			picks: [
				{ date: "2030-01-10", held: true, participantId: "p-grace", name: "Grace Mokoena", label: "Microphone carrier", context: "", problem: null, noApp: true },
				{ date: "2030-01-10", held: true, participantId: "p-robin", name: "Robin Example", label: "Welcome attendant", context: "", problem: "away", noApp: false },
				{ date: "2030-01-17", held: true, participantId: "p-grace", name: "Grace Mokoena", label: "Microphone carrier", context: "", problem: null, noApp: true },
				{ date: "2030-01-24", held: true, participantId: "p-sam", name: "Samuel Jacobs", label: "Stage attendant", context: "Main hall", problem: "left", noApp: true },
			],
		});
		const words = schedulePublishWords(detail);
		expect(words.hasCallouts).toBe(true);
		expect(words.totalNames).toBe(4);
		expect(words.conflicts.map(({ name, role, reason }) => [name, role, reason])).toEqual([
			["Robin Example", "Welcome attendant", "Away on this date"],
			["Samuel Jacobs", "Stage attendant (Main hall)", "No longer in the congregation"],
		]);
		expect(words.offline.map(({ name, items }) => [name, items.length])).toEqual([
			["Grace Mokoena", 2],
			["Samuel Jacobs", 1],
			["Fay Example", 1],
		]);
		expect(words.offlineText.split("\n")).toHaveLength(3);
		expect(words.offlineText).not.toContain("Robin Example");
		expect(words.offlineText).toContain("(Watchtower conductor (no longer assigned))");
		expect(words.offlineText).toContain("Grace Mokoena — ");
		expect(words.offlineText).toContain("(Microphone carrier), ");
		expect(words.offlineText).toContain("Samuel Jacobs — ");
		expect(words.offlineText).toContain("(Stage attendant (Main hall))");
	});

	it("classifies publish failures and verifies publish completion matching Android", () => {
		expect(SCHEDULE_DRAFT_ARCHIVED_TEXT).toBe("This month is archived. Restore it in WordPress before you publish it.");
		expect(SCHEDULE_PUBLISH_UNCERTAIN_TEXT).toBe("WordPress did not answer, so it is not certain that this was published. Check your connection and try again.");

		expect(classifySchedulePublishFailure({ status: 409, code: "nothing_to_publish" })).toBe("published_already");
		expect(classifySchedulePublishFailure({ status: 409, code: "clm_nothing_to_publish" })).toBe("published_already");
		expect(classifySchedulePublishFailure({ status: 409, code: "draft_changed" })).toBe("draft_changed");
		expect(classifySchedulePublishFailure({ status: 409, code: "clm_draft_changed" })).toBe("draft_changed");
		expect(classifySchedulePublishFailure({ status: 409, code: "month_archived" })).toBe("month_archived");
		expect(classifySchedulePublishFailure({ status: 409, code: "clm_month_archived" })).toBe("month_archived");
		expect(classifySchedulePublishFailure({ status: 403, code: "clm_forbidden" })).toBe("refused");
		expect(classifySchedulePublishFailure({ status: 400, code: "bad_request" })).toBe("refused");
		expect(classifySchedulePublishFailure({ status: 500, code: "internal_server_error" })).toBe("uncertain");
		expect(classifySchedulePublishFailure({ status: 504 })).toBe("uncertain");
		expect(classifySchedulePublishFailure(new TypeError("Failed to fetch"))).toBe("uncertain");
		expect(classifySchedulePublishFailure(null)).toBe("uncertain");

		expect(schedulePublishWentThrough({ published: true, waiting: 0 })).toBe(true);
		expect(schedulePublishWentThrough({ published: true, waiting: 1 })).toBe(false);
		expect(schedulePublishWentThrough({ published: false, waiting: 0 })).toBe(false);
		expect(schedulePublishWentThrough(null)).toBe(false);
	});

	it("knows the reminder in the inbox", () => {
		const { inbox } = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-inbox-v1.json"), "utf8"));
		const [read] = parseInbox({ ...inbox, unreadCount: 1, items: [{ ...inbox.items[0], ...contract.inbox }] }).items;
		expect(read).toMatchObject({ kind: "schedule_draft", category: "midweek_part", occurrenceDate: "2030-01-15", month: 1, year: 2030 });
	});
});

// Group overseers' reports on the publisher connection (plugin 0.1.226): GET me's groupLeader.
describe("group leader flag on GET me", () => {
	const groupLeaderFixture = JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-group-leader-v1.json"), "utf8"),
	);
	// The fixture's profiles are Android publisher connections; a web connection carries
	// session:self instead of schedule:read and the same groupLeader.
	const webProfile = (profile) => ({ ...profile, scopes: ["session:self", "assignments:self"] });

	it("reads the fixture's leader and keeps what the page needs", () => {
		const profile = validateProfile(webProfile(groupLeaderFixture.meLeader), groupLeaderFixture.meLeader.deviceId);
		expect(profile.groupLeader).toEqual({
			groups: [{ id: 3, label: "Group 2", role: "overseer" }],
			canReadReports: true,
			canEnterMissingReports: true,
		});
		expect(Object.isFrozen(profile.groupLeader)).toBe(true);
		expect(Object.isFrozen(profile.groupLeader.groups[0])).toBe(true);
		expect(groupReportsTitle(profile.groupLeader)).toBe("Group 2 reports");
	});

	it("reads a publisher who leads no group, and an older plugin, as none", () => {
		expect("groupLeader" in groupLeaderFixture.meNotLeader).toBe(false);
		const profile = validateProfile(webProfile(groupLeaderFixture.meNotLeader), groupLeaderFixture.meNotLeader.deviceId);
		expect(profile.groupLeader).toBeNull();
		expect(profile.participant.displayName).toBe("Ruth Moyo");
	});

	it("reads anything malformed as leading no group, without refusing the profile", () => {
		const leader = groupLeaderFixture.meLeader.groupLeader;
		const group = leader.groups[0];
		for (const bad of [
			null, [], "Group 2", {}, { ...leader, groups: [] }, { ...leader, groups: "3" },
			{ ...leader, canReadReports: false }, { ...leader, canReadReports: "true" },
			{ ...leader, groups: [{ ...group, id: "3" }] }, { ...leader, groups: [{ ...group, id: 0 }] },
			{ ...leader, groups: [{ ...group, id: 1.5 }] }, { ...leader, groups: [{ ...group, label: "" }] },
			{ ...leader, groups: [{ ...group, label: "  " }] }, { ...leader, groups: [{ ...group, label: "Group\u202e2" }] },
			{ ...leader, groups: [{ ...group, label: "x".repeat(201) }] }, { ...leader, groups: [{ ...group, role: "elder" }] },
			{ ...leader, groups: [group, group] }, { ...leader, groups: [null] },
		]) {
			expect(parseGroupLeader(bad), JSON.stringify(bad)).toBeNull();
			const profile = validateProfile(
				{ ...webProfile(groupLeaderFixture.meLeader), groupLeader: bad },
				groupLeaderFixture.meLeader.deviceId,
			);
			expect(profile.groupLeader).toBeNull();
		}
	});

	it("offers filling in only when WordPress says so, and names several groups together", () => {
		const leader = groupLeaderFixture.meLeader.groupLeader;
		expect(parseGroupLeader({ ...leader, canEnterMissingReports: false }).canEnterMissingReports).toBe(false);
		expect(parseGroupLeader({ ...leader, canEnterMissingReports: undefined }).canEnterMissingReports).toBe(false);
		const two = parseGroupLeader({
			...leader,
			groups: [...leader.groups, { id: 4, label: "Group 3", role: "assistant" }],
		});
		expect(two.groups.map((group) => group.role)).toEqual(["overseer", "assistant"]);
		expect(groupReportsTitle(two)).toBe("Your groups' reports");
		expect(groupReportsTitle(null)).toBe("Group reports");
	});
});

describe("Schedule history, requests, away dates, and self-service parsers", () => {
	it("parses assignment self-service, away dates, and own notices fail-closed", () => {
		const selfService = parseAssignmentSelfService({
			selfService: {
				today: "2030-01-07",
				awayDates: true,
				noticeMinDays: 3,
				reasonMaxLength: 200,
				noticeTargets: {
					"meeting:a-1": { until: "2030-01-11" },
					"bad target!": { until: "2030-01-11" },
				},
				notices: [
					{ id: "n-1", target: "meeting:a-1", date: "2030-01-14", status: "sent", sentAt: "2030-01-07T09:00:00Z" },
					{ id: "n-bad", target: "meeting:a-2", date: "not-a-date", status: "sent" },
				],
			},
		});
		expect(selfService.awayDates).toBe(true);
		expect(Object.keys(selfService.noticeTargets)).toEqual(["meeting:a-1"]);
		expect(selfService.notices).toHaveLength(1);
		expect(selfService.notices[0].withdrawUntil).toBe("2030-01-07");
		expect(parseAssignmentSelfService({})).toBeNull();

		const own = parseOwnNotices({
			notices: [{ id: "n-2", target: "talk:t-1:chairman", date: "2030-01-20", status: "seen", withdrawUntil: null }],
		});
		expect(own).toHaveLength(1);
		expect(own[0].seen).toBe(true);

		const away = parseAwayDates({
			today: "2030-01-07",
			latestStart: "2032-01-07",
			maxLengthDays: 366,
			noteMaxLength: 200,
			canAdd: true,
			periods: [
				{ key: "a".repeat(64), start: "2030-02-01", end: "2030-02-05", days: "both", note: "Family trip", addedInApp: true },
				{ key: null, start: "2030-03-01", end: "2030-03-01", days: "weekend", note: "", addedInApp: false },
			],
		});
		expect(away.periods).toHaveLength(2);
		expect(away.periods[0].key).toBe("a".repeat(64));
		expect(away.periods[1].key).toBeNull();
	});

	it("parses publisher requests fixture, skips unknown kinds, and validates revision history and undo receipts", () => {
		const fixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-publisher-requests-v1.json"), "utf8"));
		const requests = parsePublisherRequests(fixture.requests);
		expect(requests.open).toHaveLength(3);
		expect(requests.handled).toHaveLength(2);
		expect(requests.kinds).toEqual(fixture.requests.kinds);
		expect(publisherNoticeKindLabel(requests.open[0].kind)).toBe("Midweek meeting");
		expect(publisherNoticeKindLabel(requests.open[2].kind)).toBe("Field service meeting");

		const partialNotices = parsePublisherNotices([
			fixture.requests.publisherNotices[0],
			{ ...fixture.requests.publisherNotices[0], id: "unknown-1", kind: "future_kind" },
		]);
		expect(partialNotices).toHaveLength(1);

		const token = "b".repeat(64);
		const history = parseScheduleRevisionHistory({
			stateToken: token,
			revisions: [{
				id: "rev-1",
				action: "before_reassign",
				actorName: "Chris Coordinator",
				createdAt: "2030-01-07 09:00:00",
				assignmentCount: 12,
				restorable: true,
			}],
			archived: false,
		});
		expect(history.revisions[0].restorable).toBe(true);
		expect(scheduleRevisionLabel("meeting_week", history.revisions[0].action)).toBe("Before an assignment was changed");
		expect(scheduleRestoreScope("support_month")).toContain("support team");
		expect(formatWordPressUtcTime("2030-01-07 09:00:00").length).toBeGreaterThan(0);

		expect(parseScheduleUndoReceipt({ undo: { weekId: "w-1", revisionId: "r-1", stateToken: token } }, "meeting_week")).toEqual({
			kind: "meeting_week",
			weekId: "w-1",
			revisionId: "r-1",
			stateToken: token,
		});
		expect(parseScheduleUndoReceipt({ assignment: { revisionId: "r-2", stateToken: token } }, "support_month")?.revisionId).toBe("r-2");
		expect(parseScheduleUndoReceipt({ revisionId: "r-3", stateToken: token }, "service_month")?.revisionId).toBe("r-3");
		expect(parseScheduleUndoReceipt({ checkpointRevisionId: "r-4", stateToken: token }, "meeting_week", "w-1", true)?.revisionId).toBe("r-4");

		const schedule = {
			midweekMeetingLabel: "Thursday meeting",
			weeks: [{ id: "week-1", meetingDate: "2030-01-03", weekendDate: "2030-01-05" }],
		};
		const targets = scheduleHistoryTargets(schedule, "2029-12-31", ["schedule:swap", "support-roster:swap", "service-schedule:swap"]);
		expect(targets.map((t) => t.kind)).toEqual(["meeting_week", "support_month", "support_month", "service_month", "service_month"]);
	});
});

describe("Admin Ops parity parsers and payload builders", () => {
	const fsmFixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-field-service-meetings-v1.json"), "utf8"));
	const shepFixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-shepherding-v1.json"), "utf8"));
	const visitsFixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-group-visits-v1.json"), "utf8"));
	const connectFixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-connect-links-v1.json"), "utf8"));

	it("parses field service meetings fixture and validates arrangement/date payloads", () => {
		const bundle = parseFieldServiceMeetingsBundle(fsmFixture.bundle);
		expect(bundle.arrangements).toHaveLength(1);
		expect(fieldServiceWhenLabel(bundle.arrangements[0])).toBe("Every Saturday at 08:30");
		expect(fieldServiceMeetingTypeLabel("cart_witnessing")).toBe("Cart Witnessing");
		expect(fieldServiceRepeatLabel("monthly", 6, 1)).toBe("First Saturday of the month");
		expect(normalizeFieldServiceStartTime("8.30")).toBe("08:30");
		expect(normalizeFieldServiceStartTime("830")).toBe("08:30");
		expect(normalizeFieldServiceStartTime("25:00")).toBeNull();
		expect(nextFieldServiceOccurrence("monthly", 6, 5, "2027-01-31")).toBe("2027-02-27");

		const createRes = buildFieldServiceArrangementSavePayload({
			groupId: 1,
			weekday: 3,
			startTime: "9:15",
			locationLabel: "Kingdom Hall",
			conductorParticipantId: "participant-servant-2",
			zoomUrl: "",
			locationNotes: "",
			takesTurns: false,
			conductorRotation: [],
			rotationStartDate: null,
			type: "midweek",
			repeat: "weekly",
			monthWeek: null,
		});
		expect(createRes.error).toBeNull();
		expect(createRes.payload).toEqual(fsmFixture.saveArrangementCreate.request);

		const cartErr = buildFieldServiceArrangementSavePayload({
			groupId: 0,
			weekday: 3,
			startTime: "09:00",
			locationLabel: "Square",
			type: "cart_witnessing",
			repeat: "weekly",
		});
		expect(cartErr.error).toContain("Cart Witnessing");

		const dateUpdate = buildFieldServiceDateSavePayload({
			groupId: 1,
			startTime: "09:00",
			locationLabel: "Kingdom Hall",
			conductorParticipantId: "participant-elder-1",
			zoomUrl: "",
			locationNotes: "Use the back entrance",
			type: "midweek",
		}, bundle.meetings[0]);
		expect(dateUpdate.error).toBeNull();
		expect(dateUpdate.payload).toEqual({
			arrangementId: "fsm-arr-sat-1",
			date: "2027-01-16",
			startTime: "09:00",
		});
	});

	it("parses shepherding calls and group visits fixtures and checks constraints", () => {
		const shep = parseShepherdingBundle(shepFixture.bundle);
		expect(shep.calls).toHaveLength(3);
		expect(shep.canDelete).toBe(true);
		expect(parseShepherdingBundle({ ...shepFixture.bundle, canDelete: false }).canDelete).toBe(false);
		expect(shepherdingVisitorsLine(shep.calls[0].visitors)).toBe("Alan Elder (elder) and Ben Servant (ministerial servant)");
		expect(filterShepherdingCalls(shep.calls, shep.today, "upcoming").map((c) => c.id)).toEqual(["shep-call-3", "shep-call-1"]);
		expect(filterShepherdingCalls(shep.calls, shep.today, "completed").map((c) => c.id)).toEqual(["shep-call-2"]);
		expect(filterShepherdingCalls(shep.calls, shep.today, "past").map((c) => c.id)).toEqual(["shep-call-2"]);
		const futureCompleted = { ...shep.calls[0], id: "shep-call-4", status: "completed" };
		expect(filterShepherdingCalls([futureCompleted, shep.calls[2]], shep.today, "upcoming").map((c) => c.id)).toEqual(["shep-call-3"]);
		expect(filterShepherdingCalls([futureCompleted, shep.calls[2]], shep.today, "completed").map((c) => c.id)).toEqual(["shep-call-4"]);

		const sections = groupShepherdingHouseholds(shep.households);
		expect(sections.map((s) => (s.kind === "group" ? [s.label, s.members.map((m) => m.displayName)] : s.entry.displayName))).toEqual([
			["Publisher family", ["Dora Publisher", "Sam Publisher"]],
			"Eve Publisher",
		]);

		const oneVisitor = buildShepherdingCallSavePayload({
			visitDate: "2027-01-20",
			householdIds: ["participant-household-8"],
			status: "planned",
			visitorIds: ["participant-elder-1"],
			notes: "",
		}, null, shep);
		expect(oneVisitor.error).toContain("two");

		const noElder = buildShepherdingCallSavePayload({
			visitDate: "2027-01-20",
			householdIds: ["participant-household-8"],
			status: "planned",
			visitorIds: ["participant-servant-2", "participant-servant-4"],
			notes: "",
		}, null, {
			...shep,
			visitors: [
				...shep.visitors,
				{ id: "participant-servant-4", displayName: "Dan Servant", appointment: "ministerial_servant" },
			],
		});
		expect(noElder.error).toContain("elder");

		const tbdCreate = buildShepherdingCallSavePayload({
			dateTbd: true,
			visitDate: "",
			householdIds: ["participant-household-9", "participant-household-7"],
			status: "planned",
			visitorIds: ["participant-elder-1", "participant-servant-2"],
			notes: "",
		}, null, shep);
		expect(tbdCreate.error).toBeNull();
		expect(tbdCreate.payload.visitDate).toBeNull();
		expect(tbdCreate.payload.householdParticipantIds).toEqual(["participant-household-9", "participant-household-7"]);

		const legacyEdit = buildShepherdingCallSavePayload({
			dateTbd: false,
			visitDate: shep.calls[1].visitDate,
			householdIds: shep.calls[1].households.map((h) => h.participantId),
			status: shep.calls[1].status,
			visitorIds: shep.calls[1].visitors.map((v) => v.participantId),
			notes: "Updated note",
		}, shep.calls[1], shep);
		expect(legacyEdit.error).toBeNull();
		expect(legacyEdit.payload).toEqual({
			id: "shep-call-2",
			rowVersion: 1,
			notes: "Updated note",
		});

		const gv = parseGroupVisitsBundle(visitsFixture.bundle);
		expect(gv.visits).toHaveLength(2);
		expect(filterGroupVisits(gv.visits, gv.today, "upcoming")).toHaveLength(2);
		expect(suggestedGroupVisitStart("2026-11-24")).toBe("2026-11-28");
		expect(suggestedGroupVisitEnd("2026-11-28")).toBe("2026-11-29");
		const badSpan = buildGroupVisitSavePayload({
			groupId: 2,
			startDate: "2027-02-01",
			endDate: "2027-02-10",
			status: "planned",
			notes: "",
		}, null, gv);
		expect(badSpan.error).toContain("7 days");
		const gen = parseGroupVisitsGenerateResponse(visitsFixture.generate.response);
		expect(gen.visits).toHaveLength(1);
		expect(gen.skippedEvents[0].label).toBe("Circuit Assembly");
	});

	it("counts the visitors only when they change, checks the elder rule on a date change, and keeps Date TBD calls planned or postponed", () => {
		const shep = parseShepherdingBundle(shepFixture.bundle);
		// shep-call-2 was saved before two were required: Carl Elder alone.
		const legacy = { ...shep.calls[1], status: "postponed" };
		const draftOf = (call, change = {}) => ({
			dateTbd: call.visitDate === null,
			visitDate: call.visitDate || "",
			householdIds: call.households.map((h) => h.participantId),
			status: call.status,
			visitorIds: call.visitors.map((v) => v.participantId),
			notes: call.notes || "",
			...change,
		});

		// A date change alone keeps the one visitor, as WordPress, Android and the console do.
		const moved = buildShepherdingCallSavePayload(draftOf(legacy, { visitDate: "2027-01-20" }), legacy, shep);
		expect(moved).toEqual({ error: null, payload: { id: "shep-call-2", rowVersion: 1, visitDate: "2027-01-20" } });
		const toTbd = buildShepherdingCallSavePayload(draftOf(legacy, { dateTbd: true, visitDate: "" }), legacy, shep);
		expect(toTbd).toEqual({ error: null, payload: { id: "shep-call-2", rowVersion: 1, visitDate: null } });

		// A changed list must hold exactly two: none, one and three are refused alike.
		for (const visitorIds of [[], ["participant-elder-1"], ["participant-elder-1", "participant-servant-2", "participant-elder-3"]]) {
			expect(buildShepherdingCallSavePayload(draftOf(legacy, { visitorIds }), legacy, shep).error).toBe("Choose two visiting brothers.");
		}

		// The elder rule is checked again when only the date changes, to Date TBD too.
		const servants = {
			...shep,
			visitors: [...shep.visitors, { id: "participant-servant-4", displayName: "Dan Servant", appointment: "ministerial_servant" }],
		};
		const noElderCall = {
			...shep.calls[0],
			visitors: [
				{ participantId: "participant-servant-2", name: "Ben Servant", appointment: "ministerial_servant" },
				{ participantId: "participant-servant-4", name: "Dan Servant", appointment: "ministerial_servant" },
			],
		};
		expect(buildShepherdingCallSavePayload(draftOf(noElderCall, { notes: "Bring the brochure" }), noElderCall, servants).error).toBeNull();
		expect(buildShepherdingCallSavePayload(draftOf(noElderCall, { visitDate: "2027-01-21" }), noElderCall, servants).error).toContain("elder");
		expect(buildShepherdingCallSavePayload(draftOf(noElderCall, { dateTbd: true, visitDate: "" }), noElderCall, servants).error).toContain("elder");

		// A call with no date can only be planned or postponed, as WordPress refuses it (date_required).
		const tbd = shep.calls.find((c) => c.visitDate === null);
		for (const status of ["completed", "cancelled"]) {
			expect(buildShepherdingCallSavePayload(draftOf(tbd, { status }), tbd, shep).error)
				.toBe("Choose the visit date before marking the call done or cancelled.");
			expect(buildShepherdingCallSavePayload(draftOf(shep.calls[1], { dateTbd: true, visitDate: "", status }), shep.calls[1], shep).error)
				.toBe("Choose the visit date before marking the call done or cancelled.");
			expect(buildShepherdingCallSavePayload(draftOf(tbd, { status, dateTbd: false, visitDate: "2027-01-22" }), tbd, shep).payload)
				.toEqual({ id: tbd.id, rowVersion: tbd.rowVersion, visitDate: "2027-01-22", status });
		}
		expect(buildShepherdingCallSavePayload(draftOf(tbd, { status: "postponed" }), tbd, shep).payload)
			.toEqual({ id: tbd.id, rowVersion: tbd.rowVersion, status: "postponed" });
		expect(buildShepherdingCallSavePayload({
			dateTbd: true,
			visitDate: "",
			householdIds: ["participant-household-8"],
			status: "completed",
			visitorIds: ["participant-elder-1", "participant-servant-2"],
			notes: "",
		}, null, shep).error).toBe("Choose the visit date before marking the call done or cancelled.");
	});

	it("parses connect links fixture and performs tolerant two-step name matching", () => {
		const overview = parseConnectLinksOverview(connectFixture.overview);
		expect(overview.people).toHaveLength(2);
		expect(overview.links).toHaveLength(4);
		const created = parseCreatedConnectLink(connectFixture.created);
		expect(created.participantName).toBe("Jordan Ellis");

		expect(revokeNameMatches("  jordan  ellis ", "Jordan Ellis")).toBe(true);
		expect(revokeNameMatches("josé o'brien", "José\u00AD O’Brien")).toBe(true);
		expect(revokeNameMatches("Alex", "Jordan Ellis")).toBe(false);
		expect(revokeNameMatches("", "")).toBe(false);
	});

	it("reads plugin 0.1.230's combined connect list: kinds, availability, reasons, device and webCodes", () => {
		const sent = connectFixture.combined.overviewAsSecretary;
		const overview = parseConnectLinksOverview(sent);
		expect(overview.webCodes).toBe(true);
		expect(overview.decidesKind).toBe(true);
		expect(overview.people.map((p) => [p.id, p.kind, p.roleLabel, p.available, p.reason])).toEqual([
			["participant-1", "publisher", null, true, null],
			["participant-2", "publisher", null, true, null],
			["participant-3", "administrator", "Secretary", true, null],
			["participant-4", "administrator", "Coordinator", false, "Only the Coordinator can connect another administrator's app."],
		]);
		expect(overview.links.map((l) => [l.id, l.clientType, l.kind, l.roleLabel])).toEqual([
			["admin-link-waiting", "android", "administrator", "Secretary"],
			["0f7c1b2a-5d4e-4c3b-9a8f-7e6d5c4b3a21", "android", "publisher", null],
			["code-waiting", "web", "publisher", null],
			["link-used", "android", "publisher", null],
			["link-revoked", "android", "publisher", null],
			["link-expired", "android", "publisher", null],
		]);
		// Since plugin 0.1.333 a publisher can be unavailable too (an elder, for the Service Overseer).
		const elder = connectFixture.combined.elderAsServiceOverseer;
		const [listed] = parseConnectLinksOverview({ ...sent, people: [elder] }).people;
		expect([listed.kind, listed.available, listed.reason]).toEqual(["publisher", false, connectFixture.combined.refusals.publisherOpensMore.reasons.elder]);
		// webCodes false is still a plugin that decides the kind.
		const noCodes = parseConnectLinksOverview({ ...sent, webCodes: false });
		expect([noCodes.webCodes, noCodes.decidesKind]).toEqual([false, true]);
	});

	it("reads an older plugin's list as before, and never fails on keys it does not know", () => {
		const old = parseConnectLinksOverview(connectFixture.overview);
		expect([old.webCodes, old.decidesKind]).toEqual([false, false]);
		expect(old.people.every((p) => p.kind === "publisher" && p.available && p.reason === null && p.roleLabel === null)).toBe(true);
		expect(old.links.every((l) => l.clientType === "android" && l.kind === "publisher")).toBe(true);

		const odd = structuredClone(connectFixture.combined.overviewAsSecretary);
		odd.webCodes = "yes";
		Object.assign(odd.people[0], { kind: "elder", available: "true", reason: "x".repeat(301), roleLabel: "Secretary" });
		Object.assign(odd.people[1], { available: false, reason: 42 });
		Object.assign(odd.people[2], { roleLabel: 42 });
		Object.assign(odd.links[0], { clientType: "watch", kind: null, roleLabel: "Secretary" });
		Object.assign(odd.links[1], { clientType: null });
		const parsed = parseConnectLinksOverview(odd);
		expect([parsed.webCodes, parsed.decidesKind]).toEqual([false, false]);
		// An unknown kind is "other"; anything but a plain true is unavailable; unreadable text is left out.
		expect([parsed.people[0].kind, parsed.people[0].available, parsed.people[0].reason, parsed.people[0].roleLabel]).toEqual(["other", false, null, null]);
		expect([parsed.people[1].available, parsed.people[1].reason]).toEqual([false, null]);
		expect([parsed.people[2].kind, parsed.people[2].roleLabel]).toEqual(["administrator", null]);
		expect([parsed.links[0].clientType, parsed.links[0].kind, parsed.links[0].roleLabel]).toEqual(["other", "publisher", null]);
		expect(parsed.links[1].clientType).toBe("android");
	});

	it("reads a new publisher link and web code with exactly the contract's keys", () => {
		const link = parseCreatedPublisherLink(connectFixture.combined.createdPublisherLink);
		expect(link).toEqual({ ...connectFixture.created, clientType: "android", kind: "publisher", roleLabel: null });
		const code = parseCreatedWebCode(connectFixture.createdWeb);
		expect(code).toEqual({ ...connectFixture.createdWeb, roleLabel: null });

		const publisherLink = connectFixture.combined.createdPublisherLink;
		const web = connectFixture.createdWeb;
		const { kind: _linkKind, ...linkWithoutKind } = publisherLink;
		const { kind: _webKind, ...webWithoutKind } = web;
		void _linkKind;
		void _webKind;
		for (const bad of [
			connectFixture.created,
			linkWithoutKind,
			{ ...publisherLink, extra: 1 },
			{ ...publisherLink, clientType: "web" },
			connectFixture.combined.createdAdminLink,
			{ ...publisherLink, expiresAt: "tomorrow" },
			{ ...publisherLink, url: "http://example.test/clm/connect/#c=x&r=%2F" },
			null,
			[],
		]) {
			expect(() => parseCreatedPublisherLink(bad)).toThrow();
		}
		for (const bad of [
			webWithoutKind,
			{ ...web, extra: 1 },
			{ ...web, clientType: "android" },
			connectFixture.combined.createdAdminWeb,
			{ ...web, code: "7KQ4-M9X2-B6TD" },
			{ ...web, code: "7KQ4M9X2B6TI" },
			{ ...web, code: "7kq4m9x2b6td" },
			{ ...web, appUrl: "http://example.test/clm/app/" },
			{ ...web, appUrl: "not a url" },
			{ ...web, expiresAt: "2030-01-02T12:00:00Z" },
			{ ...web, participantName: "" },
		]) {
			expect(() => parseCreatedWebCode(bad)).toThrow();
		}
	});

	it("checks that a new link or web app address is on this site, as Android does", () => {
		const root = "https://example.test/wp-json/clm-mobile/v1/";
		const url = connectFixture.combined.createdPublisherLink.url;
		expect(connectLinkOnSite(url, root)).toBe(true);
		expect(connectLinkOnSite(connectFixture.link, "https://example.test/wp-json/clm-mobile/v1")).toBe(true);
		expect(connectLinkOnSite(url.replace("/clm/connect/#", "/clm/connect#"), root)).toBe(true);
		for (const bad of [
			url.replace("example.test", "elsewhere.test"),
			url.replace("https:", "http:"),
			url.replace("https://", "https://user@"),
			url.replace("/clm/connect/", "/clm/other/"),
			url.replace("%2Fv1", "%2Fv2"),
			`${url}&m=a`,
			connectFixture.combined.createdAdminLink.url,
			url.replace("&r=", "&r=%2F%2F"),
			url.replace("#c=", "#c=a+b&x="),
			url.replace(/#c=[^&]+/, "#c=short"),
			`${url}&c=again`,
			`${url} `,
			"",
		]) {
			expect(connectLinkOnSite(bad, root)).toBe(false);
		}
		expect(connectLinkOnSite(url, "https://elsewhere.test/wp-json/clm-mobile/v1/")).toBe(false);

		const appUrl = connectFixture.createdWeb.appUrl;
		expect(webAppAddressOnSite(appUrl, root)).toBe(true);
		for (const bad of [
			appUrl.replace("example.test", "elsewhere.test"),
			appUrl.replace("https:", "http:"),
			appUrl.replace("https://", "https://user:pass@"),
			`${appUrl}#x`,
			appUrl.replace("example.test", "example.test:8443"),
			` ${appUrl}`,
			42,
		]) {
			expect(webAppAddressOnSite(bad, root)).toBe(false);
		}
	});

	it("groups a web code and builds exactly the fixture's share text", () => {
		expect(groupedWebCode("7KQ4M9X2B6TD")).toBe("7KQ4-M9X2-B6TD");
		expect(webCodeShareText(parseCreatedWebCode(connectFixture.createdWeb))).toBe(connectFixture.iphoneShareText);
		expect(webCodeShareText(connectFixture.combined.createdAdminWeb)).toBe(connectFixture.combined.adminShareText);
	});

	it("parses self emergency info, validates edits, and preserves unchanged coordinates", () => {
		const fixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-self-emergency-info-v1.json"), "utf8"));
		const parsed = parseSelfEmergencyInfo(fixture.response);
		expect(parsed.hasFamily).toBe(true);
		expect(parsed.canEdit).toBe(true);
		expect(parsed.payload?.contactName).toBe("Ruth Moyo");
		expect(parsed.payload?.currentAddress?.latitude).toBe(-26.2041);

		const readOnly = parseSelfEmergencyInfo(fixture.responseNotPrimary);
		expect(readOnly.hasFamily).toBe(true);
		expect(readOnly.canEdit).toBe(false);

		const noFamily = parseSelfEmergencyInfo(fixture.responseNoFamily);
		expect(noFamily.hasFamily).toBe(false);
		expect(noFamily.payload).toBeNull();

		const missingPhone = buildSelfEmergencyInfoPayload({
			...parsed.payload,
			contactPhone: "  ",
		}, parsed);
		expect(missingPhone.error).toContain("phone");

		const validSave = buildSelfEmergencyInfoPayload({
			...parsed.payload,
			contactPhone: "082 555 0000",
		}, parsed);
		expect(validSave.error).toBeNull();
		expect(validSave.payload).toEqual({
			...fixture.saveRequest,
			contactPhone: "082 555 0000",
		});

		const changedAddress = buildSelfEmergencyInfoPayload({
			...parsed.payload,
			currentAddress: {
				...parsed.payload.currentAddress,
				line1: "789 New Street",
			},
		}, parsed);
		expect(changedAddress.payload?.currentAddress?.latitude).toBeNull();
		expect(changedAddress.payload?.currentAddress?.longitude).toBeNull();
	});

	it("parses self reports fixture and validates hours and pioneer rules", () => {
		const fixture = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-self-reports-v1.json"), "utf8"));
		const overview = parseSelfReportsOverview(fixture.overview);
		// The web app has no use for the reminder settings the answer carries (plugin 0.1.289).
		expect(parseSelfReportsOverview({ ...fixture.overview, reminderSchedule: fixture.reminderSchedule })).toEqual(overview);
		expect(overview.periods).toHaveLength(2);
		expect(overview.people).toHaveLength(4);
		const anele = overview.people[2];
		const octEntry = anele.reports[0];

		const ok = buildSelfReportPayload(anele, octEntry, {
			sharedInMinistry: true,
			bibleStudies: "2",
			auxiliaryPioneer: false,
			hours: "",
			remarks: "Note",
		});
		expect(ok.error).toBeNull();
		expect(ok.payload).toEqual({
			participantId: anele.participantId,
			month: 10,
			year: 2026,
			sharedInMinistry: true,
			bibleStudies: 2,
			auxiliaryPioneer: false,
			hours: null,
			remarks: "Note",
		});

		const nonPioneerHours = buildSelfReportPayload(anele, octEntry, {
			sharedInMinistry: true,
			bibleStudies: "0",
			auxiliaryPioneer: false,
			hours: "15",
			remarks: "",
		});
		expect(nonPioneerHours.error).toContain("Only pioneers");

		const auxAutoShared = buildSelfReportPayload(anele, octEntry, {
			sharedInMinistry: false,
			bibleStudies: "0",
			auxiliaryPioneer: true,
			hours: "30",
			remarks: "",
		});
		expect(auxAutoShared.error).toBeNull();
		expect(auxAutoShared.payload?.sharedInMinistry).toBe(true);
		expect(auxAutoShared.payload?.hours).toBe(30);
	});
});

describe("special events & weeks (since plugin 0.1.234)", () => {
	const fixture = () => JSON.parse(
		readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-special-events-v1.json"), "utf8"),
	);

	it("matches contract event types, labels, and overview/schedule public projections", () => {
		const f = fixture();
		expect(SPECIAL_EVENT_TYPES).toEqual(f.types.order);
		for (const type of SPECIAL_EVENT_TYPES) {
			expect(SPECIAL_EVENT_LABELS[type]).toBe(f.types.labels[type]);
			expect(specialEventTypeLabel(type)).toBe(f.types.labels[type]);
		}
		expect(specialEventTypeLabel("unknown")).toBe("Special event");

		const overviewEvents = parseOverviewSpecialEvents(f.assignments, f.bundle.today);
		expect(overviewEvents).toHaveLength(3);
		expect(overviewEvents.map((e) => e.id)).toEqual([
			"event-circuit-1",
			"event-branch-2",
			"event-memorial-3",
		]);
		const section = specialEventsSection(document, overviewEvents);
		expect(section).not.toBeNull();
		expect(section.textContent).toContain("Special events");
		expect(section.textContent).toContain("CO Visit — Br. Samuel Ndlovu");
		expect(section.textContent).toContain("Special branch visit streaming");
		expect(specialEventsSection(document, [])).toBeNull();

		const scheduleEvents = parseScheduleSpecialEvents(f.schedule.specialEvents);
		expect(scheduleEvents).toHaveLength(1);
		const overlapping = specialEventsForWeek({ specialEvents: scheduleEvents }, "2027-01-11");
		expect(overlapping).toHaveLength(1);
		expect(specialEventsForWeek({ specialEvents: scheduleEvents }, "2027-01-25")).toHaveLength(0);
		const banners = specialEventsWeekBanners(document, overlapping);
		expect(banners).toHaveLength(1);
		expect(banners[0].textContent).toContain("Circuit Overseer visit");
		expect(banners[0].textContent).toContain("CO Visit — Br. Samuel Ndlovu");
	});

	it("preserves specialEvents in offline copies when present", () => {
		const f = fixture();
		const assignmentCopy = offlineAssignmentsCopy({
			from: "2027-01-11",
			to: "2027-02-11",
			overview: { today: "2027-01-11", items: [] },
			specialEvents: f.assignments.specialEvents,
			shepherdingVisits: [{ id: "private" }],
		});
		expect(assignmentCopy.specialEvents).toEqual(f.assignments.specialEvents);
		expect("shepherdingVisits" in assignmentCopy).toBe(false);

		const schedCopy = offlineScheduleCopy({
			contractVersion: 1,
			from: "2027-01-11",
			to: "2027-02-11",
			weeks: [],
			serviceAssignments: [],
			publicTalks: [],
			specialEvents: f.schedule.specialEvents,
			canManageSpecialEvents: true,
		});
		expect(schedCopy.specialEvents).toEqual(f.schedule.specialEvents);
		expect("canManageSpecialEvents" in schedCopy).toBe(false);
	});

	it("parses, filters, and validates Coordinator special events CRUD", () => {
		const f = fixture();
		const parsed = parseSpecialEventsBundle(f.bundle);
		expect(parsed.today).toBe("2027-01-11");
		expect(parsed.events).toHaveLength(4);
		expect(filterSpecialEvents(parsed.events, parsed.today, "upcoming").map((e) => e.id)).toEqual([
			"event-circuit-1",
			"event-branch-2",
			"event-memorial-3",
		]);
		expect(filterSpecialEvents(parsed.events, parsed.today, "past").map((e) => e.id)).toEqual([
			"event-assembly-4",
		]);
		expect(filterSpecialEvents(parsed.events, parsed.today, "all")).toHaveLength(4);

		const single = parseSpecialEventItem(f.bundle.events[1]);
		expect(single.label).toBe("Special Branch Visit Streaming");

		const badTitle = buildSpecialEventSavePayload({
			type: "memorial",
			label: "   ",
			startDate: "2027-03-22",
			endDate: "2027-03-22",
		});
		expect(badTitle.error).toContain("title");

		const badDates = buildSpecialEventSavePayload({
			type: "convention",
			label: "Convention",
			startDate: "2027-08-10",
			endDate: "2027-08-08",
		});
		expect(badDates.error).toContain("End date");

		// WordPress does not require the Circuit Overseer's name (Events::values).
		const blankCoDraft = {
			type: "circuit-visit",
			label: "CO Visit",
			startDate: "2027-01-12",
			endDate: "2027-01-17",
			circuitOverseerName: "",
		};
		const newBlankCo = buildSpecialEventSavePayload(blankCoDraft);
		expect(newBlankCo.error).toBeNull();
		expect("circuitOverseerName" in newBlankCo.payload).toBe(false);
		const editedBlankCo = buildSpecialEventSavePayload(blankCoDraft, parsed.events[0]);
		expect(editedBlankCo.error).toBeNull();
		expect(editedBlankCo.payload.circuitOverseerName).toBe("");

		const ok = buildSpecialEventSavePayload(f.create.request);
		expect(ok.error).toBeNull();
		expect(ok.payload).toEqual(f.create.request);
	});

	it("sends which meetings an event cancels only to a WordPress that knows it, and never for a circuit visit", () => {
		const f = fixture();
		const bundle = parseSpecialEventsBundle(f.bundle);
		expect(bundle.cancellingTypes).toEqual(f.bundle.cancellingTypes);
		expect(parseSpecialEventsBundle({ ...f.bundle, cancellingTypes: undefined }).cancellingTypes).toBeNull();
		const assembly = bundle.events.find((event) => event.id === "event-assembly-4");
		expect(specialEventCancelsText(assembly)).toBe("Cancels the weekend meeting");
		expect(specialEventCancelsText({ cancelsMidweek: true, cancelsWeekend: true })).toBe("Cancels both meetings");
		expect(specialEventCancelsText({ cancelsMidweek: null, cancelsWeekend: null })).toBe("");

		const { cancelsMidweek, cancelsWeekend, ...olderDraft } = f.create.request;
		expect([cancelsMidweek, cancelsWeekend]).toEqual([false, true]);
		expect(buildSpecialEventSavePayload(olderDraft).payload).toEqual(olderDraft);
		const visit = buildSpecialEventSavePayload({ ...f.create.request, type: "circuit-visit" }).payload;
		expect(visit).not.toHaveProperty("cancelsMidweek");
		expect(visit).not.toHaveProperty("cancelsWeekend");
	});

	it("sends the weekend programme only for a circuit visit, and only when the draft has it", () => {
		const f = fixture();
		const bundle = parseSpecialEventsBundle(f.bundle);
		expect(bundle.weekendProgramme).toBe(true);
		expect(parseSpecialEventsBundle({ ...f.bundle, weekendProgramme: undefined }).weekendProgramme).toBe(false);
		const visit = bundle.events.find((event) => event.type === "circuit-visit");
		expect([visit.publicTalkTitle, visit.concludingTalkTitle, visit.weekendClosingSongNumber]).toEqual(["Is There Life After Death?", null, 54]);
		const draft = { type: "circuit-visit", label: "Visit", startDate: "2027-01-12", endDate: "2027-01-17", circuitOverseerName: "S" };
		expect(buildSpecialEventSavePayload(draft).payload).not.toHaveProperty("publicTalkTitle");
		const weekend = { publicTalkTitle: " Hope\t", concludingTalkTitle: "", weekendClosingSongNumber: "12" };
		expect(buildSpecialEventSavePayload({ ...draft, ...weekend }).payload).toMatchObject({ publicTalkTitle: "Hope", concludingTalkTitle: null, weekendClosingSongNumber: 12 });
		expect(buildSpecialEventSavePayload({ ...draft, ...weekend, type: "memorial" }).payload).not.toHaveProperty("publicTalkTitle");
		expect(buildSpecialEventSavePayload({ ...draft, ...weekend, weekendClosingSongNumber: "1000" }).error).toMatch(/between 1 and 999/);
		expect(buildSpecialEventSavePayload({ ...draft, ...weekend, concludingTalkTitle: "x".repeat(501) }).error).toMatch(/Concluding talk title must be 500/);
	});

	it("keeps who conducts in the saved schedule, and not why one is needed", () => {
		const saved = offlineScheduleCopy({ weekends: [
			{ date: "2027-01-17", circuitVisit: null, conductor: { participantId: null, name: null, regular: true, needed: true, reason: "Ben is away that day.", version: "v" } },
			{ date: "2027-01-24", circuitVisit: null, conductor: null },
		] });
		expect(JSON.stringify(saved)).not.toMatch(/away/);
		expect(saved.weekends[0].conductor).toEqual({ participantId: null, name: null, regular: true, needed: true });
	});

	it("saves a pasted tab or line break as a space instead of calling the title too long", () => {
		const pasted = buildSpecialEventSavePayload({
			type: "circuit-visit",
			label: "Circuit Assembly\t2027",
			startDate: "2027-01-12",
			endDate: "2027-01-17",
			circuitOverseerName: "Samuel\r\nNdlovu",
			serviceTalkTitle: "Walk\tWorthily",
		});
		expect(pasted.error).toBeNull();
		expect(pasted.payload.label).toBe("Circuit Assembly 2027");
		expect(pasted.payload.circuitOverseerName).toBe("Samuel Ndlovu");
		expect(pasted.payload.serviceTalkTitle).toBe("Walk Worthily");
		const tooLong = buildSpecialEventSavePayload({
			type: "memorial",
			label: "x".repeat(191),
			startDate: "2027-03-22",
			endDate: "2027-03-22",
		});
		expect(tooLong.error).toBe("Title must be 190 characters or less.");
	});

	it("reads the Coordinator list one event at a time", () => {
		const f = fixture();
		expect(SPECIAL_EVENT_NOTES_LIMIT).toBe(f.limits.notesMaxChars);
		const [circuit, branch, memorial] = f.bundle.events;
		const parsed = parseSpecialEventsBundle({
			today: f.bundle.today,
			events: [
				{ ...circuit, notes: "n".repeat(f.limits.notesMaxChars) },
				{ ...branch, type: "pioneer-school" },
				{ ...memorial, id: "event-bad-dates", endDate: "2027-03-01" },
				{ ...memorial, closingSongNumber: 5000 },
				{ ...memorial, id: "event-no-title", label: "" },
				{ ...circuit },
			],
		});
		expect(parsed.events.map((event) => event.id)).toEqual(["event-circuit-1", "event-branch-2", "event-memorial-3"]);
		expect(parsed.events[0].notes).toHaveLength(f.limits.notesMaxChars);
		expect(parsed.events[0].readOnly).toBe(false);
		expect(parsed.events[1]).toMatchObject({ type: "other", readOnly: true, label: branch.label });
		expect(parsed.events[2]).toMatchObject({ closingSongNumber: null, readOnly: true });
		expect(parseSpecialEventsBundle(f.bundle).events.every((event) => event.readOnly === false)).toBe(true);
	});

	it("names each Schedule banner by its h2 title, at the level of the Schedule sections", () => {
		const f = fixture();
		const banners = specialEventsWeekBanners(document, parseScheduleSpecialEvents(f.schedule.specialEvents));
		expect(banners).toHaveLength(1);
		expect(banners[0].tagName).toBe("SECTION");
		const title = banners[0].querySelector("h2");
		expect(title?.textContent).toBe("CO Visit — Br. Samuel Ndlovu");
		expect(banners[0].getAttribute("aria-labelledby")).toBe(title?.id);
		expect(banners[0].querySelector("h3")).toBeNull();
	});

	it("keeps the Schedule's weeks to the loaded dates however long an event runs", () => {
		const schedule = parseParticipantSchedule({
			...JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-schedule-participant-v1.json"), "utf8")),
			specialEvents: [{ id: "event-campaign", type: "other", label: "Special campaign", startDate: "2029-10-01", endDate: "2030-09-30" }],
		});
		expect(schedule.specialEvents).toHaveLength(1);
		expect(scheduleWeekBounds(schedule)).toEqual({ first: "2029-12-31", last: "2030-01-28" });
	});
});

describe("shared accessible modal controller", () => {
	it("assigns aria-labelledby from h2, h3, or .clm-ops-dialog-title with unique IDs and falls back to aria-label", () => {
		const d1 = document.createElement("div");
		const h2 = document.createElement("h2");
		h2.textContent = "Edit away dates";
		d1.append(h2);
		nameAccessibleDialog(d1);
		expect(d1.getAttribute("role")).toBe("dialog");
		expect(d1.getAttribute("aria-modal")).toBe("true");
		expect(h2.id).toMatch(/^clm-dialog-title-\d+$/);
		expect(d1.getAttribute("aria-labelledby")).toBe(h2.id);

		const d2 = document.createElement("div");
		const h3 = document.createElement("h3");
		h3.className = "clm-ops-dialog-title";
		h3.textContent = "Add publisher";
		d2.append(h3);
		nameAccessibleDialog(d2);
		expect(h3.id).toMatch(/^clm-dialog-title-\d+$/);
		expect(h3.id).not.toBe(h2.id);
		expect(d2.getAttribute("aria-labelledby")).toBe(h3.id);

		const d3 = document.createElement("div");
		const body = document.createElement("p");
		body.textContent = "No heading here";
		d3.append(body);
		nameAccessibleDialog(d3, "Confirmation");
		expect(d3.getAttribute("aria-labelledby")).toBeNull();
		expect(d3.getAttribute("aria-label")).toBe("Confirmation");
	});

	it("traps Tab and Shift+Tab in DOM order, collapses radio groups, and skips disabled/hidden controls", () => {
		document.body.innerHTML = "";
		const main = document.createElement("main");
		const opener = document.createElement("button");
		opener.type = "button";
		opener.textContent = "Open";
		main.append(opener);
		document.body.append(main);
		opener.focus();

		const overlay = document.createElement("div");
		overlay.className = "clm-ops-dialog-overlay";
		const dialog = document.createElement("div");
		dialog.setAttribute("role", "dialog");
		const heading = document.createElement("h2");
		heading.textContent = "Assign brother";
		const firstInput = document.createElement("input");
		firstInput.type = "text";
		const disabledBtn = document.createElement("button");
		disabledBtn.disabled = true;
		disabledBtn.textContent = "Disabled";
		const radio1 = document.createElement("input");
		radio1.type = "radio";
		radio1.name = "choice";
		const radio2 = document.createElement("input");
		radio2.type = "radio";
		radio2.name = "choice";
		radio2.checked = true;
		const closeBtn = document.createElement("button");
		closeBtn.type = "button";
		closeBtn.textContent = "Close";
		dialog.append(heading, firstInput, disabledBtn, radio1, radio2, closeBtn);
		overlay.append(dialog);

		const controller = mountAccessibleModal({ overlay, dialog, host: document.body });
		expect(document.activeElement).toBe(heading);
		expect(dialogTabbableElements(dialog)).toEqual([firstInput, radio2, closeBtn]);

		// Shift+Tab from heading wraps to last tabbable control.
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", shiftKey: true, cancelable: true }));
		expect(document.activeElement).toBe(closeBtn);

		// Tab from last control wraps to first control.
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", shiftKey: false, cancelable: true }));
		expect(document.activeElement).toBe(firstInput);

		// Shift+Tab from first control wraps back to last control.
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", shiftKey: true, cancelable: true }));
		expect(document.activeElement).toBe(closeBtn);

		controller.close();
		expect(document.activeElement).toBe(opener);
	});

	it("applies background inert with reference-counted restoration across nested modals and respects save/dirty guards", () => {
		document.body.innerHTML = "";
		const bg = document.createElement("main");
		const hiddenBg = document.createElement("aside");
		hiddenBg.setAttribute("aria-hidden", "true");
		const opener = document.createElement("button");
		opener.type = "button";
		opener.textContent = "Trigger";
		bg.append(opener);
		document.body.append(bg, hiddenBg);
		opener.focus();

		const overlay1 = document.createElement("div");
		overlay1.className = "clm-ops-dialog-overlay";
		const dialog1 = document.createElement("div");
		dialog1.setAttribute("role", "dialog");
		const h1 = document.createElement("h2");
		h1.textContent = "First modal";
		const input1 = document.createElement("input");
		dialog1.append(h1, input1);
		overlay1.append(dialog1);

		let saving = true;
		const modal1 = mountAccessibleModal({
			overlay: overlay1,
			dialog: dialog1,
			host: document.body,
			canDismiss: () => !saving,
		});
		expect(bg.hasAttribute("inert")).toBe(true);
		expect(bg.getAttribute("aria-hidden")).toBe("true");
		expect(document.documentElement.classList.contains("clm-dialog-open")).toBe(true);

		// Save lock blocks Escape and backdrop click.
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", cancelable: true }));
		overlay1.dispatchEvent(new MouseEvent("click", { bubbles: true }));
		expect(modal1.isOpen()).toBe(true);

		// Open a second stacked modal; background inert count increments.
		const overlay2 = document.createElement("div");
		overlay2.className = "clm-ops-dialog-overlay";
		const dialog2 = document.createElement("div");
		dialog2.setAttribute("role", "dialog");
		const h2 = document.createElement("h2");
		h2.textContent = "Second modal";
		dialog2.append(h2);
		overlay2.append(dialog2);
		const modal2 = mountAccessibleModal({ overlay: overlay2, dialog: dialog2, host: document.body });

		// Closing second modal keeps background inert because first modal is still open.
		modal2.close({ restoreFocus: false });
		expect(bg.hasAttribute("inert")).toBe(true);

		// Dirty form blocks backdrop click even after saving completes, while Escape still closes.
		saving = false;
		input1.dispatchEvent(new Event("input", { bubbles: true }));
		overlay1.dispatchEvent(new MouseEvent("click", { bubbles: true }));
		expect(modal1.isOpen()).toBe(true);

		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", cancelable: true }));
		expect(modal1.isOpen()).toBe(false);
		expect(bg.hasAttribute("inert")).toBe(false);
		expect(bg.getAttribute("aria-hidden")).toBeNull();
		expect(hiddenBg.getAttribute("aria-hidden")).toBe("true");
		expect(document.documentElement.classList.contains("clm-dialog-open")).toBe(false);
		expect(document.activeElement).toBe(opener);
	});

	const modalParts = (title) => {
		const overlay = document.createElement("div");
		overlay.className = "clm-ops-dialog-overlay";
		const dialog = document.createElement("div");
		dialog.setAttribute("role", "dialog");
		const heading = document.createElement("h2");
		heading.textContent = title;
		const close = document.createElement("button");
		close.type = "button";
		close.textContent = "Close";
		dialog.append(heading, close);
		overlay.append(dialog);
		return { overlay, dialog, heading, close };
	};
	const hiddenFromUse = (node) => {
		for (let current = node; current && current !== document.documentElement; current = current.parentElement) {
			if (current.hasAttribute("inert") || current.getAttribute("aria-hidden") === "true") return true;
		}
		return false;
	};
	const pageWithPanel = () => {
		document.body.innerHTML = "";
		const main = document.createElement("main");
		const nav = document.createElement("nav");
		const panel = document.createElement("section");
		const content = document.createElement("div");
		const opener = document.createElement("button");
		opener.type = "button";
		opener.textContent = "Open";
		content.append(opener);
		panel.append(content);
		main.append(nav, panel);
		const toast = document.createElement("div");
		document.body.append(main, toast);
		return { main, nav, panel, content, opener, toast };
	};

	it("never gives the focus to a text field or heading that merely still had it when the dialog opened", () => {
		const { content, opener } = pageWithPanel();
		const search = document.createElement("input");
		search.type = "search";
		const title = document.createElement("h2");
		title.tabIndex = -1;
		content.append(search, title);

		// An iPhone leaves the focus in the search field when a button is tapped.
		for (const stale of [search, title]) {
			stale.focus();
			const parts = modalParts("Edit publisher");
			const controller = mountAccessibleModal({ overlay: parts.overlay, dialog: parts.dialog, host: document.body });
			expect(controller.opener).toBeNull();
			const focused = vi.spyOn(stale, "focus");
			controller.close();
			expect(focused).not.toHaveBeenCalled();
			expect(document.activeElement).not.toBe(stale);
		}

		// A button or link that has the focus is the opener, and one the caller names is used as it is.
		opener.focus();
		let parts = modalParts("Edit publisher");
		let controller = mountAccessibleModal({ overlay: parts.overlay, dialog: parts.dialog, host: document.body });
		expect(controller.opener).toBe(opener);
		controller.close();
		expect(document.activeElement).toBe(opener);
		search.focus();
		parts = modalParts("Edit publisher");
		controller = mountAccessibleModal({ overlay: parts.overlay, dialog: parts.dialog, host: document.body, opener });
		controller.close();
		expect(document.activeElement).toBe(opener);
	});

	it("leaves the focus where the caller put it, and gives it only to an opener that is still there and can take it", () => {
		const { content, opener } = pageWithPanel();
		const savedRow = document.createElement("button");
		savedRow.type = "button";
		savedRow.textContent = "Saved row";
		content.append(savedRow);
		const open = () => {
			opener.focus();
			const parts = modalParts("Add hours");
			return mountAccessibleModal({ overlay: parts.overlay, dialog: parts.dialog, host: document.body });
		};

		// The caller placed the focus before closing: it stays there.
		let controller = open();
		savedRow.focus();
		controller.close();
		expect(document.activeElement).toBe(savedRow);

		// restoreFocus false moves nothing.
		controller = open();
		const focused = vi.spyOn(opener, "focus");
		controller.close({ restoreFocus: false });
		expect(focused).not.toHaveBeenCalled();
		expect(document.activeElement).not.toBe(opener);

		// An opener that can no longer take the focus is left alone.
		controller = open();
		focused.mockClear();
		opener.disabled = true;
		controller.close();
		expect(focused).not.toHaveBeenCalled();
		opener.disabled = false;

		// So is one that was drawn again meanwhile.
		controller = open();
		focused.mockClear();
		opener.remove();
		controller.close();
		expect(focused).not.toHaveBeenCalled();
		expect(document.activeElement).toBe(document.body);
	});

	it("keeps a body-level dialog usable when a dialog in the panel opens over it, and the other way round", () => {
		for (const order of ["body first", "panel first"]) {
			for (const closeFirst of ["body", "panel"]) {
				const { main, nav, panel, content, toast } = pageWithPanel();
				const bodyParts = modalParts("Section dialog");
				const panelParts = modalParts("Shell dialog");
				const mountBody = () => mountAccessibleModal({ overlay: bodyParts.overlay, dialog: bodyParts.dialog, host: document.body, opener: null });
				const mountPanel = () => mountAccessibleModal({ overlay: panelParts.overlay, dialog: panelParts.dialog, host: panel, opener: null });
				let bodyModal;
				let panelModal;
				if (order === "body first") {
					bodyModal = mountBody();
					expect(hiddenFromUse(main)).toBe(true);
					panelModal = mountPanel();
				} else {
					panelModal = mountPanel();
					expect(hiddenFromUse(content)).toBe(true);
					expect(hiddenFromUse(panel)).toBe(false);
					bodyModal = mountBody();
				}
				const label = `${order}, ${closeFirst} closed first`;
				// Both open: neither is inert or hidden, and the page around them is.
				expect(hiddenFromUse(bodyParts.overlay), label).toBe(false);
				expect(hiddenFromUse(panelParts.overlay), label).toBe(false);
				expect(hiddenFromUse(content), label).toBe(true);
				expect(hiddenFromUse(nav), label).toBe(true);
				expect(hiddenFromUse(toast), label).toBe(true);
				// The one opened last has the keyboard.
				const top = order === "body first" ? panelParts : bodyParts;
				document.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", cancelable: true }));
				expect(top.dialog.contains(document.activeElement), label).toBe(true);

				const [first, second, left] = closeFirst === "body"
					? [bodyModal, panelModal, panelParts]
					: [panelModal, bodyModal, bodyParts];
				first.close();
				// The one left is usable, and the page behind it still is not.
				expect(left.overlay.isConnected, label).toBe(true);
				expect(hiddenFromUse(left.overlay), label).toBe(false);
				expect(hiddenFromUse(content), label).toBe(true);
				expect(hiddenFromUse(nav), label).toBe(true);
				expect(hiddenFromUse(toast), label).toBe(true);
				expect(document.documentElement.classList.contains("clm-dialog-open"), label).toBe(true);
				left.close.focus();
				document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", cancelable: true }));
				expect(second.isOpen(), label).toBe(false);
				for (const node of [main, nav, panel, content, toast]) {
					expect(node.hasAttribute("inert"), label).toBe(false);
					expect(node.hasAttribute("aria-hidden"), label).toBe(false);
				}
				expect(document.documentElement.classList.contains("clm-dialog-open"), label).toBe(false);
			}
		}
	});

	it("lets the page go when a dialog was taken off the page without being closed", () => {
		const { main, content } = pageWithPanel();
		let closedFor = "";
		const gone = modalParts("Gone");
		const goneModal = mountAccessibleModal({
			overlay: gone.overlay,
			dialog: gone.dialog,
			host: document.body,
			opener: null,
			onClose: ({ reason }) => { closedFor = reason; },
		});
		expect(hiddenFromUse(content)).toBe(true);
		gone.overlay.remove();
		// The next key lets the page go.
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Tab", cancelable: true }));
		expect(goneModal.isOpen()).toBe(false);
		expect(closedFor).toBe("removed");
		expect(main.hasAttribute("inert")).toBe(false);
		expect(main.hasAttribute("aria-hidden")).toBe(false);

		// So does the next dialog that opens: the one that went does not keep Escape from it.
		const lost = modalParts("Lost");
		const lostModal = mountAccessibleModal({ overlay: lost.overlay, dialog: lost.dialog, host: document.body, opener: null });
		lost.overlay.remove();
		const next = modalParts("Next");
		const nextModal = mountAccessibleModal({ overlay: next.overlay, dialog: next.dialog, host: document.body, opener: null });
		expect(lostModal.isOpen()).toBe(false);
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", cancelable: true }));
		expect(nextModal.isOpen()).toBe(false);
		expect(main.hasAttribute("inert")).toBe(false);
	});

	it("checks onBeforeDismiss on Escape and backdrop click before closing", () => {
		const { main } = pageWithPanel();
		const parts = modalParts("Guarded");
		const input = document.createElement("input");
		parts.dialog.append(input);
		let allowDismiss = false;
		const reasons = [];
		const dismissed = [];
		const modal = mountAccessibleModal({
			overlay: parts.overlay,
			dialog: parts.dialog,
			host: document.body,
			opener: null,
			onBeforeDismiss: (reason, state) => {
				reasons.push([reason, state.edited]);
				return allowDismiss;
			},
			onDismiss: (reason) => dismissed.push(reason),
		});

		input.dispatchEvent(new Event("input", { bubbles: true }));
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", cancelable: true }));
		parts.overlay.dispatchEvent(new MouseEvent("click", { bubbles: true }));
		expect(modal.isOpen()).toBe(true);
		expect(reasons).toEqual([["escape", true], ["backdrop", true]]);
		expect(dismissed).toEqual([]);

		allowDismiss = true;
		document.dispatchEvent(new KeyboardEvent("keydown", { key: "Escape", cancelable: true }));
		expect(modal.isOpen()).toBe(false);
		expect(dismissed).toEqual(["escape"]);
		expect(main.hasAttribute("inert")).toBe(false);
	});
});

describe("accessibleLabel", () => {
	it("places the visible label first followed by context with normalized whitespace", () => {
		expect(accessibleLabel("Move up", "Group 1")).toBe("Move up: Group 1");
		expect(accessibleLabel("  Prepare   message ", " weekly   assignments for 2026-12-21 ")).toBe("Prepare message: weekly assignments for 2026-12-21");
		expect(accessibleLabel("Send early", "report for November 2026")).toBe("Send early: report for November 2026");
	});

	it("returns only the normalized visible label when context is empty or missing", () => {
		expect(accessibleLabel("Move up")).toBe("Move up");
		expect(accessibleLabel("Move up", "")).toBe("Move up");
		expect(accessibleLabel("Move up", "   \t\n  ")).toBe("Move up");
		expect(accessibleLabel("  Move   down  ", null)).toBe("Move down");
		expect(accessibleLabel("Restore this version", undefined)).toBe("Restore this version");
	});

	it("falls back to normalized context when visible text is empty", () => {
		expect(accessibleLabel("", "Close dialog")).toBe("Close dialog");
		expect(accessibleLabel("   ", "  Dismiss  ")).toBe("Dismiss");
		expect(accessibleLabel("", "")).toBe("");
	});
});

describe("personal publisher territories", () => {
	// The same answers the plugin's and the Android app's tests read.
	const fixture = () => JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-personal-territories-v1.json"), "utf8"));

	it("reads the list WordPress sends, with who asked", () => {
		const parsed = parsePersonalTerritories(fixture().list);
		expect(parsed.groupId).toBe(1);
		expect(parsed.cards[0]).toMatchObject({ number: 10, groupLabel: "Group 1", daysOut: 95, isDueSoon: true, isOverdue: false });
		expect(parsed.requests[0]).toMatchObject({ participantId: "p-pub1", requesterName: "Sam Publisher" });
	});

	it("reads one card with the same checks as every territory card", () => {
		expect(parseTerritoryCard(fixture().card)).toMatchObject({ territoryId: "terr-1", number: 10 });
	});

	it("reads the answer to returning a card", () => {
		expect(parsePersonalTerritoryReturn(fixture().returned)).toEqual({ territoryNumber: 10, dateCompleted: "2030-04-10" });
		expect(() => parsePersonalTerritoryReturn({})).toThrow();
	});

	it("sends what the routes accept", () => {
		const { requestBody, publishers } = fixture();
		expect(personalTerritoryRequestBody(requestBody)).toEqual(requestBody);
		expect(personalTerritoryRequestBody({})).toEqual({});
		expect(territoryIssueBody({ assigneeType: "publisher", participantId: publishers[0].id, dateAssigned: "2030-01-01" })).toEqual({
			assigneeType: "publisher",
			participantId: "p-pub1",
			dateAssigned: "2030-01-01",
		});
		expect(() => territoryIssueBody({ assigneeType: "publisher", participantId: "", dateAssigned: "2030-01-01" })).toThrow();
	});
});

describe("shared UI builders", () => {
	const flushMicrotasks = async () => {
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();
	};

	describe("notificationsSettingsCard", () => {
		it("handles unavailable, unsupported (standalone and Home Screen), and denied states", () => {
			const unavailable = notificationsSettingsCard(document, null);
			expect(unavailable.textContent).toContain("Push notifications are unavailable in this web shell.");

			const unsupportedHome = notificationsSettingsCard(document, {
				isSupported: () => false,
				isStandalone: () => false,
			});
			expect(unsupportedHome.textContent).toContain("Add Congregation Assistant to your Home Screen first");

			const unsupportedStandalone = notificationsSettingsCard(document, {
				isSupported: () => false,
				isStandalone: () => true,
			});
			expect(unsupportedStandalone.textContent).toContain("Push notifications are not available in this browser.");

			const deniedFallback = notificationsSettingsCard(document, {
				isSupported: () => true,
				permission: () => "denied",
			});
			expect(deniedFallback.textContent).toContain("Re-enable them in your device Settings app under Notifications.");

			const deniedCustom = notificationsSettingsCard(document, {
				isSupported: () => true,
				permission: () => "denied",
				blockedMessage: () => "Custom blocked message.",
			});
			expect(deniedCustom.textContent).toContain("Custom blocked message.");
		});

		it("serializes preference saves, rolls back on error, shows reportsOffNote, and moves focus on disable/enable", async () => {
			let resolveFirstSave;
			let resolveSecondSave;
			let callCount = 0;
			const savedPayloads = [];
			const messages = [];
			const onEnabled = vi.fn();

			const webPush = {
				isSupported: () => true,
				permission: () => "granted",
				getStatus: vi.fn().mockResolvedValue({
					subscribed: true,
					notifyMessages: true,
					notifyAssignments: true,
					notifyInbox: true,
					notifyReports: false,
					reportRemindersAvailable: false,
				}),
				updatePreferences: vi.fn((payload) => {
					savedPayloads.push(payload);
					callCount += 1;
					if (callCount === 1) {
						return new Promise((resolve) => { resolveFirstSave = resolve; });
					}
					if (callCount === 2) {
						return new Promise((resolve) => { resolveSecondSave = resolve; });
					}
					return Promise.reject(new Error("Save failed"));
				}),
				sendTest: vi.fn().mockResolvedValue({}),
				disable: vi.fn().mockResolvedValue({
					subscribed: false,
					notifyMessages: true,
					notifyAssignments: true,
					notifyInbox: true,
					notifyReports: true,
				}),
				enable: vi.fn().mockResolvedValue({
					subscribed: true,
					notifyMessages: true,
					notifyAssignments: true,
					notifyInbox: true,
					notifyReports: true,
				}),
			};

			const card = notificationsSettingsCard(document, webPush, {
				secondaryButtonClass: "clm-territory-secondary",
				onMessage: (text, kind, focus) => messages.push({ text, kind, focus }),
				onEnabled,
			});
			document.body.replaceChildren(card);
			await flushMicrotasks();

			expect(card.querySelector("[data-clm-push-reports-off='1']")).not.toBeNull();
			const msgBox = card.querySelector("[data-clm-push-messages='1']");
			const asgBox = card.querySelector("[data-clm-push-assignments='1']");
			const inboxBox = card.querySelector("[data-clm-push-inbox='1']");
			const reportsBox = card.querySelector("[data-clm-push-reports='1']");
			expect(msgBox.checked).toBe(true);
			expect(asgBox.checked).toBe(true);
			expect(inboxBox.checked).toBe(true);
			expect(reportsBox.checked).toBe(false);

			// Toggle twice while first save is in flight: second save is queued and sent after first resolves.
			msgBox.checked = false;
			msgBox.dispatchEvent(new Event("change"));
			asgBox.checked = false;
			asgBox.dispatchEvent(new Event("change"));
			expect(savedPayloads).toHaveLength(1);
			expect(savedPayloads[0]).toEqual({ notifyMessages: false, notifyAssignments: true, notifyInbox: true, notifyReports: false });

			resolveFirstSave({ subscribed: true, notifyMessages: false, notifyAssignments: true, notifyInbox: true, notifyReports: false });
			await flushMicrotasks();
			expect(savedPayloads).toHaveLength(2);
			expect(savedPayloads[1]).toEqual({ notifyMessages: false, notifyAssignments: false, notifyInbox: true, notifyReports: false });

			resolveSecondSave({ subscribed: true, notifyMessages: false, notifyAssignments: false, notifyInbox: true, notifyReports: false });
			await flushMicrotasks();
			expect(messages.at(-1)).toEqual({ text: "Notification preferences saved.", kind: "success", focus: undefined });

			// A failed save rolls checkboxes back to last saved state.
			inboxBox.checked = false;
			inboxBox.dispatchEvent(new Event("change"));
			await flushMicrotasks();
			expect(inboxBox.checked).toBe(true);
			expect(messages.at(-1)).toEqual({ text: "Save failed", kind: "error", focus: true });

			// Disable moves focus to Enable notifications button.
			const disableBtn = card.querySelector("[data-clm-push-disable='1']");
			expect(disableBtn.className).toBe("clm-territory-secondary");
			disableBtn.click();
			await flushMicrotasks();
			const enableBtn = card.querySelector("[data-clm-push-enable='1']");
			expect(enableBtn).not.toBeNull();
			expect(document.activeElement).toBe(enableBtn);

			// Enable moves focus back to first checkbox and invokes onEnabled.
			enableBtn.click();
			await flushMicrotasks();
			expect(onEnabled).toHaveBeenCalledTimes(1);
			expect(document.activeElement).toBe(card.querySelector("[data-clm-push-messages='1']"));
		});

		it("hides publisher-only checkboxes when linkedToPublisher is false", async () => {
			const webPush = {
				isSupported: () => true,
				permission: () => "granted",
				getStatus: vi.fn().mockResolvedValue({
					subscribed: true,
					notifyMessages: true,
					notifyAssignments: true,
					notifyInbox: true,
					notifyReports: true,
				}),
				updatePreferences: vi.fn(),
				sendTest: vi.fn(),
				disable: vi.fn(),
			};
			const card = notificationsSettingsCard(document, webPush, { linkedToPublisher: false });
			document.body.replaceChildren(card);
			await flushMicrotasks();

			expect(card.querySelector("[data-clm-push-unlinked='1']")).not.toBeNull();
			expect(card.querySelector("[data-clm-push-messages='1']")).not.toBeNull();
			expect(card.querySelector("[data-clm-push-assignments='1']")).toBeNull();
			expect(card.querySelector("[data-clm-push-inbox='1']")).toBeNull();
			expect(card.querySelector("[data-clm-push-reports='1']")).toBeNull();
		});
	});

	describe("formFieldset, shepherdingHouseholdPicker, and shepherdingVisitorPicker", () => {
		it("builds a native fieldset with legend as first child and optional inlineReset", () => {
			const plain = formFieldset(document, "Group label");
			expect(plain.tagName).toBe("FIELDSET");
			expect(plain.className).toBe("clm-app-fieldset");
			expect(plain.firstElementChild.tagName).toBe("LEGEND");
			expect(plain.firstElementChild.textContent).toBe("Group label");
			expect(plain.style.border).toBe("");

			const reset = formFieldset(document, "Reset group", {
				legendClassName: "clm-ops-dialog-sub",
				inlineReset: true,
			});
			expect(reset.firstElementChild.className).toBe("clm-ops-dialog-sub");
			expect(reset.style.minWidth).toMatch(/^0(px)?$/);
			expect(reset.firstElementChild.style.padding).toMatch(/^0(px)?$/);
		});

		it("supports NFD diacritic search, tri-state family checkboxes, and inlineReset", () => {
			const changes = [];
			const sections = [
				{
					kind: "group",
					label: "García family",
					members: [
						{ id: "p-1", displayName: "José García", groupName: "Group 1", familyName: "García", lastName: "García" },
						{ id: "p-2", displayName: "María García", groupName: "Group 1", familyName: "García", lastName: "García" },
					],
				},
				{
					kind: "single",
					entry: { id: "p-3", displayName: "Alice Brown", groupName: "Group 2", lastName: "Brown" },
				},
			];
			const picker = shepherdingHouseholdPicker(document, {
				sections,
				selectedIds: ["p-1"],
				inlineReset: true,
				onChange: (ids) => changes.push(ids),
			});
			expect(picker.style.minWidth).toMatch(/^0(px)?$/);
			expect(changes.at(-1)).toEqual(["p-1"]);

			const groupCb = picker.querySelector(".clm-household-group-toggle input");
			expect(groupCb.checked).toBe(false);
			expect(groupCb.indeterminate).toBe(true);

			// Diacritic-stripped search for "jose" matches José García and hides Alice Brown.
			const search = picker.querySelector("input[type='search']");
			search.value = "jose";
			search.dispatchEvent(new Event("input"));
			const memberRows = [...picker.querySelectorAll(".clm-household-list label")];
			const aliceRow = memberRows.find((r) => r.textContent.includes("Alice Brown"));
			const joseRow = memberRows.find((r) => r.textContent.includes("José García"));
			expect(aliceRow.hidden).toBe(true);
			expect(joseRow.hidden).toBe(false);

			// Toggling group checkbox checks all members and clears indeterminate.
			groupCb.checked = true;
			groupCb.dispatchEvent(new Event("change"));
			expect(groupCb.checked).toBe(true);
			expect(groupCb.indeterminate).toBe(false);
			expect(changes.at(-1)).toEqual(["p-1", "p-2"]);
		});

		it("prepends stored ineligible visitors and updates selected visitor IDs", () => {
			expect(shepherdingVisitorText("Alan Elder", "elder", true)).toBe("Alan Elder (elder)");
			expect(shepherdingVisitorText("Former MS", "ministerial_servant", false)).toBe("Former MS (ministerial servant), not eligible now");

			const changes = [];
			const picker = shepherdingVisitorPicker(document, {
				visitors: [
					{ id: "v-1", displayName: "Alan Elder", appointment: "elder" },
					{ id: "v-2", displayName: "Ben Servant", appointment: "ministerial_servant" },
				],
				storedVisitors: [
					{ participantId: "v-old", name: "Old Brother", appointment: "elder" },
				],
				selectedIds: ["v-old", "v-1"],
				inlineReset: true,
				onChange: (ids) => changes.push(ids),
			});

			expect(picker.tagName).toBe("FIELDSET");
			expect(picker.className).toBe("clm-app-fieldset");
			expect(picker.firstElementChild.tagName).toBe("LEGEND");
			expect(picker.firstElementChild.textContent).toBe("Visiting brothers (2, at least one elder)");
			expect(picker.style.minWidth).toMatch(/^0(px)?$/);

			const checkboxes = [...picker.querySelectorAll("input[type='checkbox']")];
			expect(checkboxes.map((cb) => cb.value)).toEqual(["v-old", "v-1", "v-2"]);
			expect(checkboxes.map((cb) => cb.checked)).toEqual([true, true, false]);
			expect(checkboxes[0].parentElement.textContent).toContain("not eligible now");

			checkboxes[0].checked = false;
			checkboxes[0].dispatchEvent(new Event("change"));
			expect(changes.at(-1)).toEqual(["v-1"]);

			checkboxes[2].checked = true;
			checkboxes[2].dispatchEvent(new Event("change"));
			expect(changes.at(-1)).toEqual(["v-1", "v-2"]);
		});
	});

	describe("createNotificationOfferController", () => {
		it("guards against stale responses when the card at start was dismissed during recheck", async () => {
			let resolveRecheck;
			let step = "check";
			const host = document.createElement("div");
			document.body.replaceChildren(host);

			const webPush = {
				offerStepNow: () => step,
				startupOffer: vi.fn(({ recheck }) => {
					if (!recheck) return Promise.resolve("offer");
					return new Promise((resolve) => { resolveRecheck = resolve; });
				}),
				enable: vi.fn(),
				dismissOffer: vi.fn(),
			};

			const controller = createNotificationOfferController(document, webPush, {
				onMount: (card) => host.prepend(card),
				onHide: (card) => card.remove(),
			});

			controller.offer("dev-1");
			await flushMicrotasks();
			const firstCard = controller.currentCard();
			expect(firstCard).not.toBeNull();
			expect(firstCard.dataset.clmNotificationOfferKind).toBe("offer");

			// Start a recheck while the card is on screen, then dismiss the card before recheck resolves.
			controller.recheck();
			controller.hide();
			expect(controller.currentCard()).toBeNull();

			resolveRecheck("offer");
			await flushMicrotasks();
			// Stale response must be dropped so the dismissed card does not reappear.
			expect(controller.currentCard()).toBeNull();
			expect(host.children).toHaveLength(0);

			// Changing step and rechecking mounts the blocked card.
			step = "blocked";
			webPush.startupOffer.mockResolvedValueOnce("blocked");
			controller.recheck();
			await flushMicrotasks();
			expect(controller.currentCard()?.dataset.clmNotificationOfferKind).toBe("blocked");
		});
	});

	describe("away dates helpers", () => {
		it("labels meeting days, renders period list with Remove and Recorded in WordPress, and handles add form", () => {
			expect(awayDaysLabel("midweek")).toBe("Midweek meeting only");
			expect(awayDaysLabel("weekend")).toBe("Weekend meeting only");
			expect(awayDaysLabel("both")).toBe("Both meetings");

			const empty = awayDatesPeriodList(document, []);
			expect(empty.textContent).toContain("No upcoming away dates are recorded.");

			const removed = [];
			const list = awayDatesPeriodList(
				document,
				[
					{ key: "k-1", start: "2030-05-01", end: "2030-05-01", days: "midweek", note: "Holiday", addedInApp: true },
					{ key: "", start: "2030-06-01", end: "2030-06-05", days: "both", note: "", addedInApp: false },
				],
				{
					formatDate: (iso) => iso,
					onRemove: (period, range) => removed.push({ key: period.key, range }),
				}
			);
			const cards = list.querySelectorAll("article");
			expect(cards).toHaveLength(2);
			expect(cards[0].textContent).toContain("2030-05-01");
			expect(cards[0].textContent).toContain("Midweek meeting only");
			expect(cards[0].textContent).toContain("Holiday");
			cards[0].querySelector("button").click();
			expect(removed).toEqual([{ key: "k-1", range: "2030-05-01" }]);
			expect(cards[1].textContent).toContain("2030-06-01 – 2030-06-05");
			expect(cards[1].textContent).toContain("Recorded in WordPress.");

			expect(awayDatesAddForm(document, { canAdd: false })).toBeNull();
			const cannotAdd = awayDatesAddForm(document, { canAdd: false }, { cannotAddMessage: "Not allowed." });
			expect(cannotAdd?.textContent).toBe("Not allowed.");

			const submitted = [];
			const form = awayDatesAddForm(
				document,
				{ canAdd: true, today: "2030-05-01", latestStart: "2031-05-01", noteMaxLength: 200 },
				{ onSubmit: (payload) => submitted.push(payload) }
			);
			const inputs = form.querySelectorAll("input[type='date']");
			inputs[0].value = "2030-05-10";
			inputs[1].value = "2030-05-12";
			form.querySelector("select").value = "weekend";
			form.querySelector("textarea").value = "  Away for trip  ";
			form.dispatchEvent(new Event("submit", { cancelable: true }));
			expect(submitted).toEqual([{ start: "2030-05-10", end: "2030-05-12", days: "weekend", note: "Away for trip" }]);
		});

		it("parses optional clashes on parseAwayDates and defaults to empty when absent", () => {
			const withoutClashes = parseAwayDates({
				today: "2030-01-07",
				periods: [],
				canAdd: true,
				maxLengthDays: 366,
				latestStart: "2032-01-07",
				noteMaxLength: 200,
			});
			expect(withoutClashes.clashes).toEqual([]);

			const withClashes = parseAwayDates({
				today: "2030-01-07",
				periods: [],
				canAdd: true,
				maxLengthDays: 366,
				latestStart: "2032-01-07",
				noteMaxLength: 200,
				clashes: [
					{
						date: "2030-01-10",
						label: "Starting a conversation",
						noticeTarget: "meeting:a-1",
						canNotify: true,
						alreadyNotified: false,
						isHospitalityHost: false,
					},
					{
						date: "2030-01-13",
						label: "Hospitality host",
						noticeTarget: null,
						canNotify: false,
						alreadyNotified: false,
						isHospitalityHost: true,
					},
				],
			});
			expect(withClashes.clashes).toEqual([
				{
					date: "2030-01-10",
					label: "Starting a conversation",
					noticeTarget: "meeting:a-1",
					canNotify: true,
					alreadyNotified: false,
					isHospitalityHost: false,
				},
				{
					date: "2030-01-13",
					label: "Hospitality host",
					noticeTarget: null,
					canNotify: false,
					alreadyNotified: false,
					isHospitalityHost: true,
				},
			]);
		});

		it("renders non-blocking clash warning rows for eligible, notified, too-soon, and hospitality clashes", () => {
			expect(awayDatesClashWarning(document, [])).toBeNull();
			const clicked = [];
			const warning = awayDatesClashWarning(
				document,
				[
					{
						date: "2030-01-10",
						label: "Starting a conversation",
						noticeTarget: "meeting:a-1",
						canNotify: true,
						alreadyNotified: false,
						isHospitalityHost: false,
					},
					{
						date: "2030-01-13",
						label: "Chairman",
						noticeTarget: "talk:t-1:chairman",
						canNotify: false,
						alreadyNotified: true,
						isHospitalityHost: false,
					},
					{
						date: "2030-01-09",
						label: "Weekday group lead",
						noticeTarget: "service:v-1",
						canNotify: false,
						alreadyNotified: false,
						isHospitalityHost: false,
					},
					{
						date: "2030-01-13",
						label: "Hospitality host",
						noticeTarget: null,
						canNotify: false,
						alreadyNotified: false,
						isHospitalityHost: true,
					},
				],
				{
					formatDate: (iso) => iso,
					onCantDo: (clash) => clicked.push(clash.noticeTarget),
				}
			);
			expect(warning.textContent).toContain("Parts already assigned on these dates");
			expect(warning.textContent).toContain("You still have these parts on your away dates until a planner replaces you. Saving your dates does not tell the planner. For each part you can’t do, tap “Can’t do this part?”.");
			expect(warning.textContent).toContain("Notice already sent.");
			expect(warning.textContent).toContain("This part is too soon to tell them in the app. Tell whoever schedules it directly.");
			expect(warning.textContent).toContain("If you can’t host the visiting speaker, withdraw your hospitality on that talk.");
			const buttons = [...warning.querySelectorAll("button")];
			expect(buttons).toHaveLength(1);
			expect(buttons[0].textContent).toBe("Can’t do this part?");
			buttons[0].click();
			expect(clicked).toEqual(["meeting:a-1"]);

			// Without a part to tap the button for, it is not mentioned.
			const host = { date: "2030-01-13", label: "Hospitality host", noticeTarget: null, canNotify: false, alreadyNotified: false, isHospitalityHost: true };
			expect(awayDatesClashWarning(document, [host], { onCantDo: () => {} }).textContent).not.toContain("tap “Can’t do this part?”");
		});

		it("never makes a save look failed over a clash that cannot be read", () => {
			const answer = (clashes) => parseAwayDates({
				today: "2030-01-07",
				periods: [],
				canAdd: true,
				maxLengthDays: 366,
				latestStart: "2032-01-07",
				noteMaxLength: 200,
				clashes,
			}).clashes;
			const long = "x".repeat(450);
			expect(answer([
				{ date: "2030-01-10", label: long, noticeTarget: "meeting:a-1", canNotify: true },
				{ date: "2030-01-11", label: "y".repeat(600), noticeTarget: "no target", canNotify: true },
				{ date: "2030-02-30", label: "No such day" },
				{ date: "2030-01-10", label: 7 },
				{ date: "2030-01-10", label: "  " },
				"nothing",
				null,
			])).toEqual([
				{ date: "2030-01-10", label: long, noticeTarget: "meeting:a-1", canNotify: true, alreadyNotified: false, isHospitalityHost: false },
				{ date: "2030-01-11", label: "y".repeat(500), noticeTarget: null, canNotify: false, alreadyNotified: false, isHospitalityHost: false },
			]);
			expect(answer("nothing")).toEqual([]);
			expect(answer(null)).toEqual([]);
		});

		it("keeps the clashing parts in step with what became of a notice", () => {
			const part = (noticeTarget, label) => ({ date: "2030-01-13", label, noticeTarget, canNotify: noticeTarget !== null, alreadyNotified: false, isHospitalityHost: noticeTarget === null });
			const reading = part("meeting:a-1", "Bible Reading");
			const chairman = part("talk:t-1:chairman", "Chairman");
			const host = part(null, "Hospitality host");
			const clashes = [reading, chairman, host];
			const told = { ...chairman, canNotify: false, alreadyNotified: true };
			const target = "talk:t-1:chairman";
			expect(awayClashesAfterNotice(clashes)).toEqual(clashes);
			expect(awayClashesAfterNotice(clashes, { notices: [{ target }] })).toEqual([reading, told, host]);
			expect(awayClashesAfterNotice(clashes, { target, refusal: "clm_notice_exists" })).toEqual([reading, told, host]);
			expect(awayClashesAfterNotice(clashes, { target, refusal: "notice_too_late" })).toEqual([reading, { ...chairman, canNotify: false }, host]);
			for (const refusal of ["notice_part_not_found", "clm_notice_part_cancelled"]) {
				expect(awayClashesAfterNotice(clashes, { target, refusal })).toEqual([reading, host]);
			}
			expect(awayClashesAfterNotice(clashes, { target, refusal: "unavailable" })).toEqual(clashes);
		});

		it("keeps the clashing parts until dates no longer cover them", () => {
			const part = (date, label, noticeTarget) => ({ date, label, noticeTarget, canNotify: noticeTarget !== null, alreadyNotified: false, isHospitalityHost: noticeTarget === null });
			const reading = part("2030-01-10", "Bible Reading", "meeting:a-1");
			const chairman = part("2030-01-13", "Chairman", "talk:t-1:chairman");
			const host = part("2030-01-13", "Hospitality host", null);
			const prayer = part("2030-02-03", "Closing prayer", "talk:t-4:closing_prayer");
			const january = { start: "2030-01-08", end: "2030-01-13" };
			const february = { start: "2030-02-01", end: "2030-02-05" };
			const earlier = [reading, chairman, host];

			// More dates: their parts come with the ones from before, soonest first.
			const periods = [january, february];
			expect(awayClashesAfterChange(earlier, { periods, clashes: [prayer] })).toEqual([reading, chairman, host, prayer]);
			expect(awayClashesAfterChange([prayer], { periods, clashes: [reading] })).toEqual([reading, prayer]);
			expect(awayClashesAfterChange(earlier, { periods, clashes: [] })).toEqual(earlier);

			// A part in both is as WordPress has it now, and is there once.
			const told = { ...chairman, canNotify: false, alreadyNotified: true };
			expect(awayClashesAfterChange(earlier, { periods, clashes: [told, host] })).toEqual([reading, told, host]);

			// Dates removed: only what other dates still cover.
			expect(awayClashesAfterChange([...earlier, prayer], { periods: [february] })).toEqual([prayer]);
			expect(awayClashesAfterChange(earlier, { periods: [{ start: "2030-01-13", end: "2030-01-13" }] })).toEqual([chairman, host]);
			expect(awayClashesAfterChange(earlier, { periods: [] })).toEqual([]);

			// A notice that was sent stays sent, and a part that went after a refusal stays away.
			const left = awayClashesAfterNotice(earlier, {
				notices: [{ target: chairman.noticeTarget }],
				target: reading.noticeTarget,
				refusal: "clm_notice_part_not_found",
			});
			expect(awayClashesAfterChange(left, { periods, clashes: [prayer] })).toEqual([told, host, prayer]);
		});

		it("labels Remove buttons with date ranges when confirmInline is false", () => {
			const list = awayDatesPeriodList(
				document,
				[
					{ key: "k-1", start: "2030-05-01", end: "2030-05-01", days: "midweek", note: "", addedInApp: true },
					{ key: "k-2", start: "2030-06-01", end: "2030-06-05", days: "both", note: "", addedInApp: true },
				],
				{
					confirmInline: false,
					formatDate: (iso) => iso,
				}
			);
			const buttons = [...list.querySelectorAll("button")];
			expect(buttons).toHaveLength(2);
			expect(buttons[0].textContent).toBe("Remove");
			expect(buttons[0].getAttribute("aria-label")).toBe("Remove: 2030-05-01");
			expect(buttons[1].textContent).toBe("Remove");
			expect(buttons[1].getAttribute("aria-label")).toBe("Remove: 2030-06-01 – 2030-06-05");
		});

		it("labels inline confirmation buttons, links prompt IDs uniquely, and restores focus on Cancel", () => {
			const periods = [
				{ key: "k-1", start: "2030-05-01", end: "2030-05-01", days: "midweek", note: "", addedInApp: true },
				{ key: "k-2", start: "2030-06-01", end: "2030-06-05", days: "both", note: "", addedInApp: true },
			];
			const removed = [];
			const list = awayDatesPeriodList(document, periods, {
				confirmInline: true,
				formatDate: (iso) => iso,
				onRemove: (period, range) => removed.push({ key: period.key, range }),
			});
			const secondList = awayDatesPeriodList(document, [periods[0]], {
				confirmInline: true,
				formatDate: (iso) => iso,
			});
			document.body.replaceChildren(list, secondList);

			const cards = [...list.querySelectorAll("article")];
			expect(cards).toHaveLength(2);

			const expectedRanges = ["2030-05-01", "2030-06-01 – 2030-06-05"];
			const promptIds = new Set();

			cards.forEach((card, index) => {
				const range = expectedRanges[index];
				const removeBtn = card.querySelector(":scope > button");
				const confirmBox = card.querySelector(".clm-away-confirm");
				const confirmPrompt = confirmBox.querySelector("p");
				const [confirmBtn, cancelBtn] = [...confirmBox.querySelectorAll("button")];

				expect(removeBtn.textContent).toBe("Remove");
				expect(removeBtn.getAttribute("aria-label")).toBe(`Remove: ${range}`);
				expect(confirmBox.hidden).toBe(true);
				expect(confirmBox.getAttribute("role")).toBe("group");
				expect(confirmPrompt.id).toMatch(/^clm-away-confirm-prompt-\d+$/);
				expect(confirmBox.getAttribute("aria-labelledby")).toBe(confirmPrompt.id);
				expect(confirmPrompt.textContent).toBe(`Remove away dates ${range}?`);
				expect(confirmBtn.textContent).toBe("Remove away dates");
				expect(confirmBtn.getAttribute("aria-label")).toBe(`Remove away dates: ${range}`);
				expect(confirmBtn.hasAttribute("aria-describedby")).toBe(false);
				expect(cancelBtn.textContent).toBe("Cancel");
				expect(cancelBtn.hasAttribute("aria-describedby")).toBe(false);
				promptIds.add(confirmPrompt.id);
			});

			const secondRenderPromptId = secondList.querySelector(".clm-away-confirm p").id;
			expect(secondRenderPromptId).toMatch(/^clm-away-confirm-prompt-\d+$/);
			promptIds.add(secondRenderPromptId);
			expect(promptIds.size).toBe(3);

			const firstRemove = cards[0].querySelector(":scope > button");
			const firstBox = cards[0].querySelector(".clm-away-confirm");
			const [firstConfirm, firstCancel] = [...firstBox.querySelectorAll("button")];
			const secondRemove = cards[1].querySelector(":scope > button");
			const secondBox = cards[1].querySelector(".clm-away-confirm");
			const [secondConfirm] = [...secondBox.querySelectorAll("button")];

			firstRemove.click();
			expect(firstRemove.hidden).toBe(true);
			expect(firstBox.hidden).toBe(false);
			expect(document.activeElement).toBe(firstConfirm);

			firstCancel.click();
			expect(firstBox.hidden).toBe(true);
			expect(firstRemove.hidden).toBe(false);
			expect(document.activeElement).toBe(firstRemove);

			firstRemove.click();
			secondRemove.click();
			expect(firstBox.hidden).toBe(true);
			expect(firstRemove.hidden).toBe(false);
			expect(secondBox.hidden).toBe(false);
			expect(document.activeElement).toBe(secondConfirm);

			secondConfirm.click();
			expect(removed).toEqual([{ key: "k-2", range: "2030-06-01 – 2030-06-05" }]);
		});
	});

	describe("personal territory helpers", () => {
		const sampleCard = {
			territoryId: "terr-14",
			number: 14,
			locality: "Oakridge North",
			groupLabel: "Group 2",
			dateAssigned: "2026-10-12",
			dueDate: "2027-02-12",
			isDueSoon: true,
			isOverdue: false,
		};

		it("computes card title, due badge tones, and open-request suppression state", () => {
			expect(personalTerritoryCardTitle(sampleCard)).toBe("Territory 14 · Oakridge North");
			expect(personalTerritoryCardTitle({ number: 7, locality: null })).toBe("Territory 7");

			expect(personalTerritoryDueBadge(sampleCard)).toEqual({
				text: "Due soon · due 12 Feb 2027",
				tone: "due_soon",
				className: "clm-badge clm-badge--review",
			});
			expect(personalTerritoryDueBadge({ ...sampleCard, isOverdue: true })).toEqual({
				text: "Overdue · due 12 Feb 2027",
				tone: "overdue",
				className: "clm-badge clm-badge--cancelled",
			});
			expect(personalTerritoryDueBadge({ ...sampleCard, isDueSoon: false })).toEqual({
				text: "Due 12 Feb 2027",
				tone: "normal",
				className: "clm-badge",
			});

			const withOpen = personalTerritoryViewState({
				today: "2026-12-20",
				cards: [sampleCard],
				requests: [
					{ id: "r1", status: "open", note: "Near Oakridge station" },
					{ id: "r2", status: "approved", note: null },
				],
			});
			expect(withOpen.hasOpenRequest).toBe(true);
			expect(withOpen.canRequest).toBe(false);
			expect(withOpen.openRequests).toHaveLength(1);
			expect(withOpen.decidedRequests).toHaveLength(1);

			const withoutOpen = personalTerritoryViewState({
				today: "2026-12-20",
				cards: [],
				requests: [{ id: "r2", status: "declined", note: null }],
			});
			expect(withoutOpen.hasOpenRequest).toBe(false);
			expect(withoutOpen.canRequest).toBe(true);
		});

		it("renders the pending-request status card, two-step return flow, and S-12 map + roads", () => {
			const statusCard = personalTerritoryRequestStatusCard(document, [{ note: "Near Oakridge station" }]);
			expect(statusCard.textContent).toContain("Your request for a personal territory is waiting for an answer.");
			expect(statusCard.textContent).toContain("Pending — Near Oakridge station");

			const confirmed = [];
			const errors = [];
			const flow = personalTerritoryReturnFlow(document, {
				card: sampleCard,
				today: "2026-12-20",
				onConfirm: (value) => confirmed.push(value),
				onValidationError: (msg) => errors.push(msg),
			});
			// Step 1 shows only Return card and never confirms on first click.
			const step1Btn = flow.querySelector("button");
			expect(step1Btn.textContent).toBe("Return card");
			step1Btn.click();
			expect(confirmed).toEqual([]);

			// Step 2 reveals Date completed (min/max), Confirm return, and Cancel.
			const dateInput = flow.querySelector('input[type="date"]');
			expect(dateInput.min).toBe("2026-10-12");
			expect(dateInput.max).toBe("2026-12-20");
			expect(dateInput.value).toBe("2026-12-20");
			const buttons = [...flow.querySelectorAll("button")];
			expect(buttons.map((b) => b.textContent)).toEqual(["Confirm return", "Cancel"]);

			// Invalid date before assigned reports validation error without calling onConfirm.
			dateInput.value = "2026-10-01";
			buttons[0].click();
			expect(errors).toEqual(["This card was assigned on 12 Oct 2026. Choose that day or later."]);
			expect(confirmed).toEqual([]);

			// Cancel restores Step 1.
			buttons[1].click();
			expect(flow.querySelectorAll("button")).toHaveLength(1);
			expect(flow.querySelector("button").textContent).toBe("Return card");

			// Valid confirm submits.
			flow.querySelector("button").click();
			flow.querySelectorAll("button")[0].click();
			expect(confirmed).toEqual(["2026-12-20"]);

			const detail = personalTerritoryDetailSection(document, { card: sampleCard, today: "2026-12-20" });
			expect(detail.textContent).toContain("Territory 14 · Oakridge North");
			expect(detail.textContent).toContain("Assigned 12 Oct 2026");
			expect(detail.textContent).toContain("Due soon · due 12 Feb 2027");
			expect(detail.textContent).toContain("Group: Group 2");

			const mapNodes = personalTerritoryMapNodes(
				document,
				{ mapUrl: "blob:s12", info: { highlightedRoads: ["Oakridge Ave", "Maple Ln", "Cedar Ct"] } },
				14
			);
			const wrap = document.createElement("div");
			wrap.append(...mapNodes);
			expect(wrap.querySelector("img.clm-territory-map")?.getAttribute("alt")).toBe("Map of territory 14");
			expect([...wrap.querySelectorAll(".clm-territory-roads li")].map((li) => li.textContent)).toEqual([
				"Oakridge Ave",
				"Maple Ln",
				"Cedar Ct",
			]);
		});
	});

	describe("focus handoff helpers", () => {
		it("focuses section headings with tabindex=-1 and preserves contained focus across container rebuilds", () => {
			document.body.innerHTML = "";
			const heading = document.createElement("h1");
			heading.textContent = "Schedule";
			const outside = document.createElement("button");
			outside.type = "button";
			outside.textContent = "Outside";
			const nav = document.createElement("nav");
			const first = document.createElement("button");
			first.type = "button";
			first.dataset.slot = "overview";
			const second = document.createElement("button");
			second.type = "button";
			second.dataset.slot = "schedule";
			nav.append(first, second);
			document.body.append(heading, outside, nav);

			focusSectionHeading(heading);
			expect(heading.getAttribute("tabindex")).toBe("-1");
			expect(document.activeElement).toBe(heading);

			// Preserves focus on matching rebuilt button when focus started inside nav.
			focusElement(second);
			expect(document.activeElement).toBe(second);
			const restoreMatch = preserveContainedFocus(
				nav,
				(el) => el.dataset?.slot ?? null,
				(key, host) => [...host.querySelectorAll("button")].find((b) => b.dataset.slot === key) || null,
				heading
			);
			const rebuiltFirst = document.createElement("button");
			rebuiltFirst.type = "button";
			rebuiltFirst.dataset.slot = "overview";
			const rebuiltSecond = document.createElement("button");
			rebuiltSecond.type = "button";
			rebuiltSecond.dataset.slot = "schedule";
			nav.replaceChildren(rebuiltFirst, rebuiltSecond);
			expect(restoreMatch()).toBe(true);
			expect(document.activeElement).toBe(rebuiltSecond);

			// Falls back to heading when the previously focused slot disappears.
			const restoreFallback = preserveContainedFocus(
				nav,
				(el) => el.dataset?.slot ?? null,
				(key, host) => [...host.querySelectorAll("button")].find((b) => b.dataset.slot === key) || null,
				heading
			);
			nav.replaceChildren(rebuiltFirst);
			expect(restoreFallback()).toBe(true);
			expect(document.activeElement).toBe(heading);

			// Background rebuild does not steal focus when activeElement is outside container.
			outside.focus();
			const restoreOutside = preserveContainedFocus(
				nav,
				(el) => el.dataset?.slot ?? null,
				() => rebuiltFirst,
				heading
			);
			nav.replaceChildren(rebuiltFirst);
			expect(restoreOutside()).toBe(false);
			expect(document.activeElement).toBe(outside);
		});

		it("runWithBusyButtonFocus restores focus when disabling blurs to body, and does not steal focus moved elsewhere", async () => {
			document.body.innerHTML = "";
			const openButton = document.createElement("button");
			openButton.type = "button";
			openButton.textContent = "Open";
			const otherButton = document.createElement("button");
			otherButton.type = "button";
			otherButton.textContent = "Close";
			document.body.append(openButton, otherButton);

			// Simulates browser blurring a focused button to document.body when disabled.
			openButton.focus();
			expect(document.activeElement).toBe(openButton);
			let labelWhileBusy = "";
			let disabledWhileBusy = false;
			await runWithBusyButtonFocus(openButton, async () => {
				disabledWhileBusy = openButton.disabled;
				labelWhileBusy = openButton.textContent;
				openButton.blur();
				expect(document.activeElement).toBe(document.body);
			}, { busyLabel: "Opening…", idleLabel: "Open" });
			expect(disabledWhileBusy).toBe(true);
			expect(labelWhileBusy).toBe("Opening…");
			expect(openButton.disabled).toBe(false);
			expect(openButton.textContent).toBe("Open");
			expect(document.activeElement).toBe(openButton);

			// Restores focus on failure as well.
			openButton.focus();
			await expect(runWithBusyButtonFocus(openButton, async () => {
				openButton.blur();
				throw new Error("Network down");
			}, { busyLabel: "Opening…", idleLabel: "Open" })).rejects.toThrow("Network down");
			expect(openButton.disabled).toBe(false);
			expect(openButton.textContent).toBe("Open");
			expect(document.activeElement).toBe(openButton);

			// Does not steal focus if the user moved focus to another control while busy.
			openButton.focus();
			await runWithBusyButtonFocus(openButton, async () => {
				otherButton.focus();
			}, { busyLabel: "Opening…", idleLabel: "Open" });
			expect(document.activeElement).toBe(otherButton);

			// Does not restore focus when shouldRestore returns false or button is disconnected/hidden.
			openButton.focus();
			await runWithBusyButtonFocus(openButton, async () => {
				openButton.blur();
			}, { busyLabel: "Opening…", idleLabel: "Open", shouldRestore: () => false });
			expect(document.activeElement).toBe(document.body);

			openButton.focus();
			await runWithBusyButtonFocus(openButton, async () => {
				openButton.blur();
				openButton.remove();
			}, { busyLabel: "Opening…", idleLabel: "Open" });
			expect(document.activeElement).toBe(document.body);
		});
	});

	describe("renderLoadErrorState and notificationsSettingsCard retry", () => {
		it("renders a persistent empty status live region, keeps retryButton focusable with aria-disabled while in flight, and prevents duplicate requests", async () => {
			const host = document.createElement("div");
			document.body.replaceChildren(host);
			let resolveRetry;
			const onRetry = vi.fn(() => new Promise((resolve) => { resolveRetry = resolve; }));

			const { card, alert, retryButton, statusLine } = renderLoadErrorState(
				host,
				"Could not load this view.",
				onRetry,
				{
					doc: document,
					title: "View unavailable",
					loadingText: "Reloading view…",
				}
			);

			expect(host.children).toHaveLength(1);
			expect(card.className).toBe("clm-settings-card clm-load-error-card");
			expect(alert.getAttribute("role")).toBe("alert");
			expect(alert.textContent).toBe("Could not load this view.");
			expect(retryButton.className).toContain("clm-load-error-retry");
			expect(retryButton.dataset.clmRetry).toBe("1");
			expect(retryButton.textContent).toBe("Try again");
			expect(retryButton.disabled).toBe(false);
			expect(retryButton.getAttribute("aria-disabled")).toBe("false");
			expect(document.activeElement).toBe(card.querySelector("h2"));

			// Persistent polite live region is mounted empty before any click.
			expect(statusLine).toBe(card.querySelector('[role="status"]'));
			expect(statusLine.getAttribute("aria-live")).toBe("polite");
			expect(statusLine.getAttribute("aria-atomic")).toBe("true");
			expect(statusLine.textContent).toBe("");

			retryButton.focus();
			expect(document.activeElement).toBe(retryButton);

			retryButton.click();
			expect(onRetry).toHaveBeenCalledTimes(1);
			expect(retryButton.disabled).toBe(false);
			expect(retryButton.getAttribute("aria-disabled")).toBe("true");
			expect(retryButton.getAttribute("aria-busy")).toBe("true");
			expect(retryButton.textContent).toBe("Trying again…");
			expect(document.activeElement).toBe(retryButton);
			expect(statusLine.textContent).toBe("Reloading view…");

			// Duplicate tap while in flight is ignored.
			retryButton.dispatchEvent(new Event("click"));
			expect(onRetry).toHaveBeenCalledTimes(1);

			resolveRetry();
			await flushMicrotasks();
			expect(retryButton.disabled).toBe(false);
			expect(retryButton.getAttribute("aria-disabled")).toBe("false");
			expect(retryButton.getAttribute("aria-busy")).toBe("false");
			expect(retryButton.textContent).toBe("Try again");
			expect(statusLine.isConnected).toBe(true);
			expect(statusLine.textContent).toBe("");
			expect(document.activeElement).toBe(retryButton);

			// Without its own loading words, the button alone says that it is trying again.
			const plain = renderLoadErrorState(host, "Could not load this view.", () => new Promise(() => {}), { doc: document });
			plain.retryButton.click();
			expect(plain.retryButton.textContent).toBe("Trying again…");
			expect(plain.statusLine.textContent).toBe("");
		});

		it("restores focus via focusTarget or container fallback when the error card detaches, and respects user focus movement", async () => {
			const host = document.createElement("div");
			const outside = document.createElement("button");
			outside.type = "button";
			outside.textContent = "Outside";
			document.body.replaceChildren(host, outside);

			// 1. Card detaches -> focuses explicit heading focusTarget with tabindex=-1.
			const headingTarget = document.createElement("h2");
			headingTarget.textContent = "Loaded view";
			const { retryButton: btn1 } = renderLoadErrorState(
				host,
				"Offline",
				() => {
					host.replaceChildren(headingTarget);
				},
				{ doc: document, focusTarget: () => headingTarget }
			);
			btn1.focus();
			btn1.click();
			await flushMicrotasks();
			expect(headingTarget.getAttribute("tabindex")).toBe("-1");
			expect(document.activeElement).toBe(headingTarget);

			// 2. Card detaches without focusTarget -> falls back to first heading inside container.
			const { retryButton: btn2 } = renderLoadErrorState(
				host,
				"Offline",
				() => {
					const loadedHeading = document.createElement("h3");
					loadedHeading.textContent = "Recovered section";
					const loadedBtn = document.createElement("button");
					loadedBtn.type = "button";
					loadedBtn.textContent = "Action";
					host.replaceChildren(loadedHeading, loadedBtn);
				},
				{ doc: document }
			);
			btn2.focus();
			btn2.click();
			await flushMicrotasks();
			const recoveredHeading = host.querySelector("h3");
			expect(recoveredHeading?.getAttribute("tabindex")).toBe("-1");
			expect(document.activeElement).toBe(recoveredHeading);

			// 3. Card detaches and focusTarget returns null -> does not steal focus.
			const { retryButton: btn3 } = renderLoadErrorState(
				host,
				"Offline",
				() => {
					const p = document.createElement("p");
					p.textContent = "Loaded";
					host.replaceChildren(p);
				},
				{ doc: document, focusTarget: () => null }
			);
			btn3.focus();
			btn3.click();
			await flushMicrotasks();
			expect(document.activeElement).toBe(document.body);

			// 4. User moves focus elsewhere while retry is in flight -> does not steal focus on settle.
			let resolvePending;
			const { retryButton: btn4 } = renderLoadErrorState(
				host,
				"Offline",
				() => new Promise((resolve) => { resolvePending = resolve; }),
				{ doc: document }
			);
			btn4.focus();
			btn4.click();
			outside.focus();
			expect(document.activeElement).toBe(outside);
			resolvePending();
			await flushMicrotasks();
			expect(document.activeElement).toBe(outside);
		});

		it("renders inline Try again inside notificationsSettingsCard when getStatus rejects and recovers on tap", async () => {
			let fail = true;
			let mounted = true;
			let resolveRetry;
			const webPush = {
				isSupported: () => true,
				isStandalone: () => true,
				permission: () => "default",
				getStatus: vi.fn(() => {
					if (fail) return Promise.reject(new Error("offline"));
					return new Promise((resolve) => { resolveRetry = resolve; });
				}),
				enable: vi.fn(),
			};

			const card = notificationsSettingsCard(document, webPush, {
				isMounted: () => mounted,
			});
			document.body.replaceChildren(card);
			await flushMicrotasks();

			const alert = card.querySelector('[role="alert"]');
			const retryBtn = card.querySelector('button[data-clm-retry="1"]');
			expect(alert?.textContent).toContain("Notification settings are unavailable right now");
			expect(retryBtn?.textContent).toBe("Try again");
			expect(webPush.getStatus).toHaveBeenCalledTimes(1);

			fail = false;
			retryBtn.click();
			expect(retryBtn.disabled).toBe(false);
			expect(retryBtn.getAttribute("aria-disabled")).toBe("true");
			expect(retryBtn.getAttribute("aria-busy")).toBe("true");
			expect(webPush.getStatus).toHaveBeenCalledTimes(2);

			resolveRetry({ subscribed: false, workerReady: true });
			await flushMicrotasks();
			expect(card.querySelector('[role="alert"]')).toBeNull();
			const enableBtn = card.querySelector('button[data-clm-push-enable="1"]');
			expect(enableBtn?.textContent).toBe("Enable notifications");
			expect(document.activeElement).toBe(enableBtn);

			// Unmounted guard prevents stale updates.
			mounted = false;
			const unmountedCard = notificationsSettingsCard(document, {
				...webPush,
				getStatus: () => Promise.reject(new Error("late failure")),
			}, { isMounted: () => mounted });
			await flushMicrotasks();
			expect(unmountedCard.querySelector('[role="alert"]')).toBeNull();
		});
	});
});

describe("request to look at the family's emergency information (since plugin 0.1.336)", () => {
	const contract = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-emergency-info-request-v1.json"), "utf8"));
	const { emergencyInfoRequest: request } = contract.me;
	const participantProfile = (more = {}) => ({
		deviceId: "device-1",
		mode: "participant",
		scopes: ["session:self", "assignments:self"],
		participant: { participantId: "participant-1", displayName: "Alex Example" },
		...more,
	});
	const administratorProfile = (more = {}) => ({
		deviceId: "device-1",
		mode: "admin",
		scopes: ["schedule:read", "assignments:self"],
		wpRole: "clm_secretary",
		wpRoleLabel: "Secretary",
		isAdministrator: false,
		participant: { participantId: "participant-1", displayName: "Alex Example" },
		...more,
	});

	it("is on the profile of a publisher and of an administrator", () => {
		expect(validateProfile(participantProfile(contract.me), "device-1").emergencyInfoRequest).toEqual(request);
		expect(validateAdminProfile(administratorProfile(contract.me), "device-1").emergencyInfoRequest).toEqual(request);
		expect(validateProfile(participantProfile(), "device-1").emergencyInfoRequest).toBeNull();
		expect(validateAdminProfile(administratorProfile(), "device-1").emergencyInfoRequest).toBeNull();
	});

	it("counts as none when it is not the contract's, and never keeps the profile from being read", () => {
		for (const raw of [
			null,
			true,
			[],
			{},
			{ ...request, revision: 0 },
			{ ...request, revision: "2" },
			{ ...request, message: " " },
			{ ...request, message: "x".repeat(601) },
			{ ...request, requestedAt: "2030-01-07T08:00:00Z" },
			{ ...request, familyId: "" },
			{ ...request, familyName: undefined },
			{ ...request, familyName: "Example\nfamily" },
			{ ...request, hasRecord: 1 },
		]) {
			expect(parseEmergencyInfoRequest(raw), JSON.stringify(raw)).toBeNull();
			expect(validateProfile(participantProfile({ emergencyInfoRequest: raw }), "device-1").emergencyInfoRequest).toBeNull();
		}
		// A message over several lines keeps them, and a long name brought in from elsewhere is a name.
		expect(parseEmergencyInfoRequest({ ...request, message: "Please look.\r\nThank you." })?.message).toBe("Please look.\nThank you.");
		expect(parseEmergencyInfoRequest({ ...request, familyName: "E".repeat(190) })?.familyName).toHaveLength(190);
	});

	it("reads the record's new version from the answer to a confirmation, and nothing else", () => {
		expect(parseEmergencyInfoConfirmation(contract.confirmResponse)).toEqual({ updatedAt: contract.confirmResponse.updatedAt });
		for (const raw of [null, {}, { ...contract.confirmResponse, confirmed: false }, { ...contract.confirmResponse, updatedAt: null }, { ...contract.confirmResponse, updatedAt: "now" }]) {
			expect(() => parseEmergencyInfoConfirmation(raw)).toThrow("Invalid emergency info confirmation.");
		}
	});

	it("is answered by a record saved or confirmed at or after the request", () => {
		expect(emergencyInfoRequestAnswered(request, contract.confirmRequest.expectedUpdatedAt)).toBe(false);
		expect(emergencyInfoRequestAnswered(request, request.requestedAt)).toBe(true);
		expect(emergencyInfoRequestAnswered(request, contract.confirmResponse.updatedAt)).toBe(true);
		expect(emergencyInfoRequestAnswered(request, null)).toBe(false);
		expect(emergencyInfoRequestAnswered(null, contract.confirmResponse.updatedAt)).toBe(false);
	});

	describe("a record whose version is new", () => {
		const { response } = JSON.parse(readFileSync(resolve(process.cwd(), "contracts/fixtures/mobile-self-emergency-info-v1.json"), "utf8"));
		const opened = parseSelfEmergencyInfo(response);
		const savedNow = (changes = {}) => parseSelfEmergencyInfo({ ...response, updatedAt: "2030-01-07 09:12:44", ...changes });
		const backwards = (value) => value && typeof value === "object"
			? Object.fromEntries(Object.entries(value).reverse().map(([key, inner]) => [key, backwards(inner)]))
			: value ?? "";

		it("holds the same details when it was only confirmed, in any order and with \"\" for null", () => {
			expect(sameSelfEmergencyRecord(opened, savedNow())).toBe(true);
			const written = backwards(response.payload);
			expect(written.emergencyAddress.line2).toBe("");
			expect(Object.keys(written)[0]).toBe("additionalNotes");
			expect(sameSelfEmergencyRecord(opened, { ...savedNow(), payload: written })).toBe(true);
			expect(sameSelfEmergencyRecord({ ...opened, payload: written }, savedNow())).toBe(true);
		});

		it("holds the details a form sent, though WordPress keeps them in its own way", () => {
			const typed = { ...opened.payload, contactName: "Sam  Example", contactEmail: "Sam@Example.com" };
			const kept = { ...opened.payload, contactName: "Sam Example", contactEmail: "sam@example.com" };
			expect(sameSelfEmergencyRecord({ ...opened, payload: typed }, savedNow({ payload: kept }))).toBe(true);
			expect(sameSelfEmergencyRecord({ ...opened, payload: typed }, savedNow({ payload: { ...kept, contactName: "sam example" } }))).toBe(false);
		});

		it("holds other details when any one of them was changed", () => {
			for (const [key, value] of Object.entries(opened.payload)) {
				const changes = value && typeof value === "object"
					? Object.keys(value).map((part) => ({ [key]: { ...value, [part]: part.endsWith("itude") ? 1 : "Other" } }))
					: [{ [key]: "Other" }];
				for (const change of changes) {
					expect(sameSelfEmergencyRecord(opened, { ...savedNow(), payload: { ...opened.payload, ...change } }), JSON.stringify(change)).toBe(false);
				}
			}
		});

		it("is another record when it was deleted, entered since, no longer this person's to change, or another family's", () => {
			const none = { hasRecord: false, payload: null, updatedAt: null };
			expect(sameSelfEmergencyRecord(opened, savedNow(none))).toBe(false);
			expect(sameSelfEmergencyRecord(savedNow(none), savedNow())).toBe(false);
			expect(sameSelfEmergencyRecord(opened, savedNow({ canEdit: false, payload: null, updatedAt: null }))).toBe(false);
			expect(sameSelfEmergencyRecord(opened, savedNow({ familyId: "family-2" }))).toBe(false);
		});

		it("is told apart from a deleted one, and what is still in the form from what is gone", () => {
			expect(selfEmergencyNotSavedText(savedNow())).toMatch(/changed meanwhile, so what you typed was not saved\./);
			expect(selfEmergencyNotSavedText(savedNow({ hasRecord: false, payload: null, updatedAt: null }))).toMatch(/deleted meanwhile, so what you typed was not saved\./);
			expect(selfEmergencyNotSavedText(savedNow({ canEdit: false, payload: null }))).toBe("What you typed was not saved.");
			expect(selfEmergencyNotSavedText(null)).toMatch(/What you typed is still here\./);
		});
	});

	it("draws one card with the message as text, whose button hands itself over", () => {
		const onOpen = vi.fn();
		const card = emergencyInfoRequestCard(document, { ...request, message: "<b>Please</b>" }, { onOpen });
		const button = card.querySelector("button");
		expect(card.querySelector("b")).toBeNull();
		expect(card.querySelector(".clm-message-body").textContent).toBe("<b>Please</b>");
		expect(card.getAttribute("aria-labelledby")).toBe(card.querySelector("h2").id);
		expect(button.type).toBe("button");
		button.click();
		expect(onOpen).toHaveBeenCalledWith(button);
	});

	it("has a notice in the Inbox under Emergency", () => {
		const raw = {
			items: [{ id: "notif-1", occurrenceDate: null, previousDate: null, month: null, year: null, createdAt: "2030-01-07T08:00:00Z", readAt: null, ...contract.inboxItem }],
			unreadCount: 1,
			version: "a".repeat(64),
		};
		const [item] = parseInbox(raw).items;
		expect(item.kind).toBe("emergency_info_request");
		expect(inboxCategoryLabel(item.category)).toBe("Emergency");
	});
});
