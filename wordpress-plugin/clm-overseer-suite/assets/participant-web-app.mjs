import {
	accessibleLabel,
	buildShepherdingCallSavePayload,
	bytesToHex,
	canonicalJson,
	CIRCUIT_OVERSEER_NAME_LIMIT,
	clockDisagreesWithSite,
	createFilterStatusRegion,
	createPdfShareController,
	decodeQrFromImageData,
	deliverPdf,
	deviceIsoDate,
	enrollmentClaimDecision,
	emergencyInfoRequestAnswered,
	emergencyInfoRequestCard,
	encodeBase64,
	fieldServiceMeetingNoticeItem,
	fieldServiceMeetingsSection,
	filterShepherdingCalls,
	focusElement,
	focusSectionHeading,
	runWithBusyButtonFocus,
	groupReportsTitle,
	groupShepherdingHouseholds,
	HALL_DUTIES,
	hallDutyChoice,
	hallDutyOptions,
	hallDutyRequestValue,
	hallFillRequest,
	HALL_PATTERN_MAX,
	encodeBase64url,
	isDefinitivePairingRejection,
	isJpegBytes,
	isNoticeOpened,
	isPdfBytes,
	issuableCardsForRequest,
	isValidIsoDate,
	matchesConnectionRecoveryCandidate,
	matchBrowserBar,
	monthlyReportRow,
	moreMenuGroups,
	mountAccessibleModal,
	MAX_GROUP_REPORT_PDF_BYTES,
	MAX_TERRITORY_MAP_CARD_BYTES,
	MAX_TERRITORY_RECORD_PDF_BYTES,
	normalizePairingCode,
	overviewComingUp,
	overviewDateLine,
	overviewFirstRows,
	overviewHeaderWithoutPart,
	overviewHero,
	overviewIcon,
	overviewNextPart,
	overviewOwnPart,
	overviewPartDetails,
	overviewPartFlags,
	overviewRow,
	overviewRowList,
	overviewRowText,
	overviewSavedCopyNote,
	overviewSection,
	overviewTopNotices,
	ownHallDutySentence,
	ownHallDutyWeeks,
	ownsConnectedRecord,
	ownsEnrollmentJournal,
	ownsRefreshJournal,
	parseAssignmentOverview,
	parseAssignmentSelfService,
	parseAwayDates,
	parseEmergencyInfoConfirmation,
	messagesForSavedCopy,
	messagesStillShowing,
	NOTICE_CATEGORY_LABELS,
	createNoticePreviews,
	noticeFileRoute,
	pinnedNoticeFiles,
	noticeFileLabels,
	noticeFileOpener,
	noticeFilesText,
	noticeFileView,
	noticeFingerprint,
	openedNoticesNow,
	parseCongregationMessages,
	parseConnectLinkUrl,
	parseHallDuties,
	parseNextPublicTalk,
	parseOwnNotices,
	openPrivacyNoticeStep,
	pendingPrivacyNotice,
	PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE,
	parseSelfEmergencyInfo,
	buildSelfEmergencyInfoPayload,
	sameSelfEmergencyRecord,
	selfEmergencyNotSavedText,
	formatWordPressUtcTime,
	SELF_EMERGENCY_ADDRESS_FIELDS,
	SELF_EMERGENCY_FIELDS,
	groupVisitsSection,
	parseOverviewFieldServiceMeetings,
	parseOverviewWitnessingShifts,
	parseOverviewGroupVisits,
	parseOverviewShepherdingVisits,
	parseOverviewSpecialEvents,
	parsePublicTalkHospitality,
	parseShepherdingBundle,
	hospitalityGroupsText,
	NO_OFFER_AFTER_WITHDRAW_TEXT,
	OWN_GROUP_HOSPITALITY_TEXT,
	parsePersonalTerritories,
	parsePersonalTerritoryReturn,
	parseTerritoryAssignmentResponse,
	parseTerritoryCard,
	parseTerritoryRequestResponse,
	parseTerritoryServantState,
	personalTerritoryRequestBody,
	pioneerMonthText,
	participantPairRequestBody,
	participantWebErrorMessage,
	rawP256SignatureToDer,
	readOpenedNotices,
	s13FileName,
	settleRefreshFailure,
	parseShepherdingOverview,
	shepherdingOverviewView,
	shepherdingStatusLabel,
	shepherdingVisitorsLine,
	shepherdingVisitsSection,
	specialEventsSection,
	specialEventsWeekBanners,
	witnessingShiftsSection,
	witnessingShiftsStatus,
	createNoticeProposalsView,
	createPublicWitnessingView,
	createMaintenanceView,
	shiftIsoDate,
	shortSiteDate,
	siteDateFromUtc,
	OFFLINE_COPY_PREF_KEY,
	OFFLINE_SNAPSHOT_REWRITE_MS,
	OFFLINE_MAP_BATCH_CONCURRENCY,
	OFFLINE_MAP_BATCH_LIMIT,
	OFFLINE_READ_TIMEOUT_MS,
	runBoundedWorkerPool,
	fetchWithTimeout,
	isOfflineSnapshotFresh,
	offlineAssignmentsCopy,
	offlineScheduleCopy,
	parseParticipantSchedule,
	rebaseScheduleToday,
	scheduleAssignmentIsMine,
	scheduleRoleLabel,
	scheduleSectionLabel,
	scheduleSectionsForWeek,
	conductorAnchor,
	NOT_PUBLISHED_YET,
	scheduleNotPublished,
	scheduleNotPublishedMonthText,
	scheduleOwnerMonth,
	unpublishedScheduleKinds,
	unpublishedScheduleMonths,
	TITLE_TO_BE_ANNOUNCED,
	visitWeekendWords,
	weekendsByTalk,
	scheduleShowsPartSection,
	scheduleWeekBounds,
	scheduleWeekRangeLabel,
	scheduleWeekStart,
	rebaseAssignmentOverview,
	shouldFallbackToOffline,
	formatOfflineBytes,
	formatSavedCopyTime,
	TEXT_SCALE_STORAGE_KEY,
	TEXT_SCALES,
	normalizeTextScale,
	validateWebPushStatus,
	NOTIFICATION_OFFER_DISMISSED_KEY,
	NOTIFICATION_OFFER_KINDS,
	AWAY_DATES_INTRO_TEXT,
	AWAY_DATES_SAVED_TEXT,
	awayClashesAfterChange,
	awayClashesAfterNotice,
	awayDatesAddForm,
	awayDatesClashWarning,
	awayDatesPeriodList,
	showAwayClashWarning,
	createNotificationOfferController,
	notificationOfferAfterStatus,
	notificationOfferPause,
	notificationOfferStep,
	notificationsSettingsCard,
	renderLoadErrorState,
	shepherdingHouseholdPicker,
	shepherdingVisitorPicker,
	parseInbox,
	pioneerLogReportBlock,
	formatInboxBadge,
	inboxButtonLabel,
	inboxCategoryLabel,
	territoryApproveBlocker,
	territoryApproveBody,
	territoryHolderText,
	territoryIssueBody,
	territoryRecordQuery,
	territoryReturnBody,
	validEnrollmentJournal,
	validateDisconnectConfirmation,
	validateProfile,
	validateRotatedSession,
	validateSession as validateParticipantSession,
	withoutInvisibleMarks,
	withoutRefreshJournal,
} from "./core";
import * as coreNamespace from "./core";

function newerCoreFunction(name) {
	const value = coreNamespace[name];
	return typeof value === "function" ? value : null;
}

function createDialogValidationState(alertEl, prefix) {
	const factory = newerCoreFunction("createValidationState");
	if (factory) return factory(alertEl, { prefix });
	return { mark() {}, clear() {}, sync() {}, getAlertId: () => alertEl?.id || "" };
}

// Inbox notices that a request waits for an answer, and what opening one can say.
const REQUEST_NOTICE_KINDS = new Set(["publisher_request", "territory_request", "emergency_info_request", "maintenance_helper_request"]);
// Inbox notices about a notice that waited for approval: they open the Notice board.
const NOTICE_BOARD_KINDS = new Set(["notice_proposal", "notice_approved", "notice_declined"]);
const CARD_REQUESTS_HEADING_ID = "clm-territory-requests-title";
const CARD_HEADING_CONTROL = "card-heading";
const CARD_REQUESTS_NOT_LOADED = "The card requests could not be loaded. Check your connection and try again.";
const TASK_CARDS_NOT_LOADED = "The task cards could not be loaded. Check your connection and try again.";
const PERSONAL_TERRITORIES_NOT_LOADED = "Your territory cards could not be loaded. Tap Refresh assignments to try again.";
const TERRITORIES_HELD_BACK = "There is a newer list. Cancel or send the open form to see it.";
const REQUEST_NOT_ANSWERED_HERE = "This request cannot be answered on this connection. Answer it in WordPress, or in the app connected as an administrator.";
const DRAFT_NOT_PUBLISHED_HERE = "A schedule cannot be published on this connection. Publish it in WordPress, or in the app connected as an administrator.";

// The words of ADMIN_UNREACHABLE_MESSAGE in ./admin-app, which this page does not load.
const UNREACHABLE_MESSAGE = "This device is offline or could not reach WordPress. Check the connection, then try again.";

// 409 answers from the territory servant routes whose message says what is in the way.
const TERRITORY_CONFLICT_CODES = new Set(["slot_conflict", "request_group_mismatch", "request_not_open", "territory_not_issued"]);

/**
 * A refusal's code as the contracts name it. The plugin's REST routes send its codes with a
 * clm_ prefix (clm_slot_conflict); the contracts leave it out, so codes are compared without it.
 */
function serverErrorCode(error) {
	const code = error && typeof error === "object" ? error.code : undefined;
	return typeof code === "string" ? code.replace(/^clm_/, "") : "";
}

/** WordPress's "not a territory servant" refusal, with or without the clm_ prefix. */
function isNotTerritoryServant(error) {
	return error?.status === 403 && serverErrorCode(error) === "territory_servant_required";
}

/** WordPress's "leads no group" refusal on the group reports, with or without the clm_ prefix. */
function isNotGroupLeader(error) {
	return error?.status === 403 && serverErrorCode(error) === "group_leader_required";
}

// The only requests the group reports may send (contracts/fixtures/mobile-group-leader-v1.json routes).
const GROUP_REPORT_ROUTES = new Set(["GET field-service", "PUT field-service", "POST field-service/remind", "GET field-service/report"]);

// The only requests the Attendance section may send (contracts/fixtures/mobile-attendance-entry-v1.json,
// mobile-attendance-graphs-v1.json and mobile-memorial-attendance-v1.json).
const ATTENDANCE_ROUTES = new Set([
	"GET attendance", "PUT attendance", "GET attendance/service-year", "GET attendance/recent", "GET attendance/memorial", "PUT attendance/memorial",
]);
const ATTENDANCE_ENDED_MESSAGE = "This device can no longer record meeting attendance.";

// The only requests a person's own Pioneer hours and auxiliary pioneer application may send,
// each its own (contracts/fixtures/mobile-pioneer-hours-v1.json and mobile-auxiliary-pioneer-v1.json routes).
const OWN_SECTION_ROUTES = {
	"pioneer-hours": [
		["GET", /^pioneer-hours$/],
		["PUT", /^pioneer-hours\/\d{4}-\d{2}-\d{2}$/],
		["DELETE", /^pioneer-hours\/\d{4}-\d{2}-\d{2}$/],
		["PUT", /^pioneer-hours\/goal\/\d{4}-\d{2}$/],
	],
	"auxiliary-pioneer": [
		["GET", /^auxiliary-pioneer$/],
		["POST", /^auxiliary-pioneer$/],
		["POST", /^auxiliary-pioneer\/[A-Za-z0-9_-]{1,64}\/withdraw$/],
	],
};
const OWN_SECTION_TITLES = {
	"pioneer-hours": "Pioneer hours",
	"auxiliary-pioneer": "Auxiliary pioneer",
};

/**
 * The only query a person's own section may send: GET pioneer-hours takes serviceYear (four
 * digits) and, only from a section opened for an auxiliary pioneer (GET me's
 * pioneerHoursAuxiliary), auxiliary with exactly "1", or only from one opened for a special
 * pioneer or field missionary (pioneerHoursTotals), totals with exactly "1". Every other
 * request takes none.
 */
export function ownSectionQueryAllowed(name, method, route, query, auxiliary = false, totals = false) {
	if (!query || typeof query !== "object" || Array.isArray(query)) return false;
	const keys = Object.keys(query);
	if (keys.length === 0) return true;
	if (name !== "pioneer-hours" || method !== "GET" || route !== "pioneer-hours") return false;
	return keys.every((key) => (key === "serviceYear" && typeof query[key] === "string" && /^\d{4}$/.test(query[key]))
		|| (key === "auxiliary" && auxiliary === true && query[key] === "1")
		|| (key === "totals" && totals === true && query[key] === "1"));
}

export function validateAdminSessionShape(raw, expectedDeviceId = null) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid connection response.");
	}
	if (typeof raw.deviceId !== "string" || raw.deviceId === "") {
		throw new Error("Invalid connection device.");
	}
	if (expectedDeviceId && raw.deviceId !== expectedDeviceId) {
		throw new Error("Invalid connection device.");
	}
	if (raw.mode !== "admin" || !Array.isArray(raw.scopes) || raw.scopes.length < 1) {
		throw new Error("Invalid administrator connection.");
	}
	return raw;
}

const IOS_NON_SAFARI_PATTERN = /\b(?:CriOS|FxiOS|EdgiOS|OPiOS|OPT|DuckDuckGo|Ddg|GSA|FBAN|FBAV|FBIOS|Instagram|Line|WhatsApp|Snapchat|MicroMessenger|Twitter|LinkedInApp|BytedanceWebview|musical_ly|TikTok|Slack|Discord|Telegram|Pinterest|YahooMobile|Focus|Klar|Brave)\b/i;
const CHROMIUM_UA_PATTERN = /\b(?:Chrome|Chromium|Edg|OPR|Vivaldi|Brave)\//i;
const CHROMIUM_BRAND_PATTERN = /\b(?:Chromium|Google Chrome|Microsoft Edge|Opera|Brave|Vivaldi)\b/i;

/**
 * Whether this browser runs on Android. Mirrors assets/connect-link.js: Chrome on
 * a tablet asks for the desktop site by default and reports Linux with touch.
 */
export function isAndroidPlatform(userAgent, platform, maxTouchPoints) {
	const agent = String(userAgent || "");
	if (/\bAndroid\b/i.test(agent) || String(platform || "") === "Android") return true;
	return /\bLinux\b/.test(agent) && !/\bCrOS\b/.test(agent) && Number(maxTouchPoints) > 0;
}

/** Whether this browser runs on iPhone, iPad (including desktop-mode iPadOS), or iPod. */
export function isIosPlatform(userAgent, platform, maxTouchPoints) {
	const agent = String(userAgent || "");
	const plat = String(platform || "");
	if (/\b(?:iPhone|iPad|iPod)\b/i.test(agent) || plat === "iOS") return true;
	return (/\bMacintosh\b/i.test(agent) || plat === "macOS" || plat === "MacIntel") && Number(maxTouchPoints) > 1;
}

/** Classify the visitor's OS family as 'android', 'ios', or 'desktop'. */
export function detectInstallPlatform(userAgent, platform, maxTouchPoints) {
	return isAndroidPlatform(userAgent, platform, maxTouchPoints)
		? "android"
		: isIosPlatform(userAgent, platform, maxTouchPoints)
			? "ios"
			: "desktop";
}

/**
 * Classify the visitor into one of five install states:
 * 'ios-safari', 'ios-other', 'android', 'desktop-chromium', or 'desktop-other'.
 */
export function classifyInstallPlatform(userAgent, platform, maxTouchPoints, brands = null) {
	const agent = String(userAgent || "");
	const family = detectInstallPlatform(agent, platform, maxTouchPoints);
	if (family === "android") return "android";
	if (family === "ios") {
		const isSafari = /\bSafari\//i.test(agent)
			&& /\bVersion\//i.test(agent)
			&& !IOS_NON_SAFARI_PATTERN.test(agent);
		return isSafari ? "ios-safari" : "ios-other";
	}
	const hasChromiumBrand = Array.isArray(brands) && brands.some(
		(entry) => entry && typeof entry.brand === "string" && CHROMIUM_BRAND_PATTERN.test(entry.brand)
	);
	if ((hasChromiumBrand || CHROMIUM_UA_PATTERN.test(agent)) && !/\bFirefox\//i.test(agent)) {
		return "desktop-chromium";
	}
	return "desktop-other";
}

const root = document.querySelector(".clm-participant-shell");

if (root) {
	function validateSession(raw, expectedDeviceId = null) {
		// Participant sessions keep the strict core validation. Administrator
		// web-app sessions (mode=admin, Android-identical role scopes) use the
		// permissive shape check above; the admin shell re-validates strictly.
		if (raw && typeof raw === "object" && !Array.isArray(raw) && raw.mode === "admin") {
			return validateAdminSessionShape(raw, expectedDeviceId);
		}
		return validateParticipantSession(raw, expectedDeviceId);
	}

	const encoder = new TextEncoder();
	const decoder = new TextDecoder("utf-8", { fatal: true });
	const databaseName = "clm-participant-web-v1";
	const storeName = "state";
	const connectionKey = "connection";
	const connectionSchema = 1;
	// "ended": WordPress answered a refresh with its authentication refusal, most
	// often because the device was disconnected there or the person's access
	// changed. Its device may still be listed (a refusal can also come from a
	// clock far off), so the warning still says to disconnect it there.
	const recoveryReasons = new Set(["pairing", "refresh", "disconnect", "ended"]);
	const edgeRefusalResends = 3;
	const enrollmentLeaseMilliseconds = 60_000;
	const enrollmentRequestTimeoutMilliseconds = 20_000;
	const enrollmentCleanupTimeoutMilliseconds = 10_000;
	const refreshLeaseMilliseconds = 30_000;
	const refreshRequestTimeoutMilliseconds = 20_000;
	const refreshWaitAttempts = 140;
	const skipLink = document.querySelector(".clm-app-skip-link");
	const appHeader = document.querySelector(".clm-app-header");
	const message = document.querySelector("#clm-app-message");
	const installPanel = document.querySelector("#clm-install-panel");
	const installTitle = document.querySelector("#clm-install-title");
	const installPromptActions = document.querySelector("#clm-install-prompt-actions");
	const installPromptButton = document.querySelector("#clm-install-prompt-btn");
	const installPromptStatus = document.querySelector("#clm-install-prompt-status");
	const installCopyActions = document.querySelector("#clm-install-copy-actions");
	const installCopyButton = document.querySelector("#clm-install-copy-btn");
	const installCopyStatus = document.querySelector("#clm-install-copy-status");
	const installCopyFallback = document.querySelector("#clm-install-copy-fallback");
	const installUrlInput = document.querySelector("#clm-install-url-input");
	const installCompletePanel = document.querySelector("#clm-install-complete-panel");
	const installCompleteMessage = document.querySelector("#clm-install-complete-message");
	const installAndroidStoreLink = document.querySelector("#clm-install-android-store");
	const installDesktopPromptFallback = document.querySelector("#clm-install-desktop-prompt-fallback");
	const installDesktopManualSteps = document.querySelector("#clm-install-desktop-manual-steps");
	const installIntroElements = Array.from(document.querySelectorAll("[data-clm-install-intro]"));
	const installDetailElements = Array.from(document.querySelectorAll("[data-clm-install-details]"));
	const pairingPanel = document.querySelector("#clm-pairing-panel");
	const connectedPanel = document.querySelector("#clm-connected-panel");
	const qrScanActions = document.querySelector("#clm-qr-scan-actions");
	const scanQrButton = document.querySelector("#clm-scan-qr-btn");
	const qrScannerPanel = document.querySelector("#clm-qr-scanner");
	const qrVideo = document.querySelector("#clm-qr-video");
	const qrStatus = document.querySelector("#clm-qr-status");
	const qrCancelButton = document.querySelector("#clm-qr-cancel");
	const pairingConfirmPanel = document.querySelector("#clm-pairing-confirm");
	const pairingConfirmHost = document.querySelector("#clm-pairing-confirm-host");
	const pairingConfirmButton = document.querySelector("#clm-pairing-confirm-btn");
	const pairingConfirmCancelButton = document.querySelector("#clm-pairing-confirm-cancel");
	const pairingForm = document.querySelector("#clm-pairing-form");
	const recoveryPanel = document.querySelector("#clm-connection-recovery");
	const overviewContent = document.querySelector("#clm-overview-content");
	const inboxContent = document.querySelector("#clm-inbox-content");
	const inboxBadge = document.querySelector("#clm-inbox-badge");
	const noticesContent = document.querySelector("#clm-notices-content");
	const hallCleaningContent = document.querySelector("#clm-hall-cleaning-content");
	const outlinesContent = document.querySelector("#clm-outlines-content");
	const scheduleContent = document.querySelector("#clm-schedule-content");
	const scheduleNav = document.querySelector("#clm-schedule-nav");
	const scheduleAnnouncer = document.querySelector("#clm-schedule-announcer");
	const settingsContent = document.querySelector("#clm-settings-content");
	const settingsActions = document.querySelector("#clm-settings-actions");
	const reportContent = document.querySelector("#clm-report-content");
	const shepherdingContent = document.querySelector("#clm-shepherding-content");
	const territoriesContent = document.querySelector("#clm-territories-content");
	const territoriesNav = document.querySelector("#clm-territories-nav");
	const attendanceContent = document.querySelector("#clm-attendance-content");
	const publicWitnessingContent = document.querySelector("#clm-public-witnessing-content");
	const maintenanceContent = document.querySelector("#clm-maintenance-content");
	const moreContent = document.querySelector("#clm-more-content");
	const participantBackButton = document.querySelector("#clm-participant-back");
	const participantTitle = document.querySelector("#clm-participant-title");
	const participantSubtitle = document.querySelector("#clm-participant-subtitle");
	const refreshButton = document.querySelector("#clm-refresh");
	const disconnectButton = document.querySelector("#clm-disconnect");
	const resetConnectionButton = document.querySelector("#clm-reset-unusable-connection");
	const viewButtons = Array.from(document.querySelectorAll("[data-clm-view]"));
	// The pages that open from More: it stays the one marked in the bottom bar while they show.
	const MORE_VIEWS = Object.freeze(["notices", "attendance", "hall-cleaning", "outlines", "shepherding", "public-witnessing", "maintenance", "settings"]);
	// The page the one shown was opened from ("more", or "overview" for its "See all notices" and
	// "See all shifts"), where the way back at the top then goes; null without one. From More it can
	// also be the Inbox (its bell) or the Report view (a pioneer's hours), and both open from
	// elsewhere too.
	let openedFrom = null;
	let currentTextScale = "default";

	function readTextScale() {
		try {
			const stored = window.localStorage?.getItem(TEXT_SCALE_STORAGE_KEY);
			return normalizeTextScale(stored);
		} catch {
			return currentTextScale;
		}
	}

	function applyTextScale(scale) {
		const normalized = normalizeTextScale(scale);
		currentTextScale = normalized;
		if (typeof document !== "undefined" && document.documentElement?.setAttribute) {
			document.documentElement.setAttribute("data-text-scale", normalized);
		}
		try {
			window.localStorage?.setItem(TEXT_SCALE_STORAGE_KEY, normalized);
		} catch {
			// Preference still applies for this session.
		}
		return normalized;
	}

	applyTextScale(readTextScale());
	let currentOverview = null;
	// Counts the GET /assignments sent, so a late answer never replaces a newer one's.
	let assignmentReads = 0;
	let currentInbox = null;
	let inboxLoadError = "";
	// The one GET /inbox in flight, which later callers join instead of sending another.
	let inboxFetch = null;
	// When the inbox last arrived, so opening the tab right after a refresh sends nothing more.
	let inboxLoadedAt = 0;
	const INBOX_FRESH_MS = 5_000;
	// Bumped when the views are cleared, so an answer for the old connection is dropped.
	let inboxGeneration = 0;
	// Set while the administrator sections run in this page; cleared when a participant connection loads.
	let adminHandedOver = false;
	let currentMessages = [];
	// Whether currentMessages is WordPress's own answer (not the saved copy, which has no elders'
	// notices), and whether the last try to get one failed.
	let messagesKnown = false;
	let messagesFailed = false;
	// GET messages, counted as each is sent: the one currentMessages came from (with its answer, for
	// the saved copy), and the last one that failed (see takeMessages).
	let messageReads = 0;
	let messagesRead = 0;
	let messagesAnswer = null;
	let messagesFailedRead = 0;
	// What GET reports last said (null when that is not known), for the report row in To do. The
	// count drops the answer of a read that another one has overtaken.
	let currentReports = null;
	let reportReads = 0;
	// The one GET /reports in flight, which later callers join instead of sending another.
	let reportsFetch = null;
	const overviewMarksKey = "overview-marks";
	let overviewMarks = emptyOverviewMarks(null);
	// The notices at the top of the Overview, each opening where it stands.
	const topNoticeCards = overviewTopNotices(document, {
		opened: () => overviewMarks.openedNotices,
		markOpened: (message) => markNoticeOpened(message),
		details: (message, isOpen) => noticeDetails(message, sayOfFile, { isOpen: () => activeView === "overview" && isOpen() }),
		redraw: () => redrawOverviewKeepingFocus(),
		seeAll: () => {
			showView("notices", { from: "overview" });
			focusViewTitle();
		},
	});
	// What open notices show of their files.
	const noticePreviews = createNoticePreviews({
		fetchBytes: (route, file) => readWithPinnedFiles(noticeProposalsDeviceId, route, file, () => readNoticeFileBytes(route, file)),
	});
	// Notices an elder sends for approval, above the others on the Notice board. In memory only,
	// and for the connection they were written on (see holdNoticeProposalsFor).
	const noticeProposals = createNoticeProposalsView({
		doc: document,
		request: requestForView,
		readPreview: (route, file) => noticePreviews.read(route, file),
		fileButton: (route, file, isOpen, say = sayOfFile) => noticeFileButton(route, file, say, { isOpen: () => activeView === "notices" && isOpen() }),
		// Not over another page: what was typed is in the form the next time it is opened.
		openDialog: (build, opener) => {
			if (activeView === "notices") openParticipantDialog((overlay, say, dialog) => build(overlay, { say, ...dialog }), opener);
		},
		closeDialog: () => closeParticipantDialog(),
		confirm: confirmForView,
		say: setMessage,
		failed: (error) => endViewsIfConnectionEnded(error, "The notices waiting for approval could not be loaded."),
		readBoard: async () => {
			// The saved copy came on the page meanwhile, and says so itself.
			if (offlineSnapshotSavedAt !== null || !await readNoticesAgain()) return null;
			if (!messagesFailed) return currentMessages;
			// The board says so at its top, which may be far from the "Change" that was pressed.
			if (activeView === "notices" && !dialogOpen()) {
				setMessage("The notices could not be refreshed. Check your connection and try again.", "error", true);
			}
			return null;
		},
	});
	let noticeProposalsDeviceId = null;
	let currentNextTalk = null;
	// The person's own group's meetings for field service, and the shepherding
	// visits they go on, both from GET assignments (since plugin 0.1.204).
	let currentFieldServiceMeetings = [];
	let currentWitnessingShifts = [];
	let currentShepherdingVisits = [];
	let currentGroupVisits = [];
	let currentSpecialEvents = [];
	let outlineSuggestionFlags = { enabled: false, approved: false };
	// The ticks on the Talk outlines page, each with what WordPress has, and the read they came from.
	let outlineBoxes = [];
	let outlinesRead = 0;
	let currentSelfService = null;
	// Bumped when the views are cleared, so a self-service answer for them is dropped.
	let selfServiceGeneration = 0;
	let participantDialogBackdrop = null;
	let participantDialogHost = null;
	let participantDialogController = null;
	let participantDialogOpener = null;
	let currentHallDuties = null;
	// GET hall-duties, counted as each is sent, and the one currentHallDuties came from: a change
	// saved here is newer than any sent before it.
	let hallDutyReads = 0;
	let hallDutiesRead = 0;
	// The lists on the Hall cleaning page, each with the choice it was drawn with ({ name, select,
	// initial, clash }, and for a duty its week), and the plan they were drawn from.
	let hallControls = [];
	let hallPlanDrawn = "";
	// Whether Coming up shows all its rows: a UI preference only (no names or assignments), kept
	// on this device like Text size, under the name it had as "Later". Anything but "1", or
	// storage that cannot be read, means the first few.
	const OVERVIEW_COMING_UP_OPEN_KEY = "clm-app-overview-later-open";
	let comingUpOpen = readComingUpOpen();
	const hallRotaShare = createPdfShareController({
		defaultLabel: "Share rota (PDF)",
		preparingText: "Preparing the rota…",
	});
	// Territory servant tools: the state from GET territory-servant, the open
	// card (with its map as a blob URL), and an S-13 waiting for a fresh tap.
	let currentTerritoryServant = null;
	let currentPersonalTerritories = null;
	// Whether the last answers say which cards this phone may still keep a map of.
	let territoryServantKnown = false;
	let personalTerritoriesKnown = false;
	// Count each time a list is asked for or changed, so an answer asked for in the background
	// before the latest one is not used.
	let territoryServantAsks = 0;
	let personalTerritoriesAsks = 0;
	// How the latest read of the own cards stands: "loading" until it answers, "failed" when that
	// did not work, "" otherwise. Territories says so while it has no list of them.
	let personalTerritoriesRead = "";
	// When the saved copy that Territories shows downloaded maps from was saved. Kept after a
	// refresh works, until WordPress has answered which cards there are.
	let offlineTerritoriesSavedAt = null;
	// What Territories was last drawn from; see territoryLists.
	const NO_TERRITORY_LISTS = [null, null, null, "", ""];
	let territoriesDrawn = NO_TERRITORY_LISTS;
	let territoryDetail = null;
	// Incremented on every refresh and every disconnect/clearPrivateViews, so background
	// snapshot and territory tasks from an older refresh cannot mutate state.
	let assignmentsRefreshGeneration = 0;
	// Card requests, opened from an Inbox notice about one: "loading" while they are read again,
	// "failed" when that did not work, "" otherwise.
	let cardRequestsRead = "";
	let s13Year = null;
	const s13Share = createPdfShareController({
		defaultLabel: "Share S-13 PDF",
		preparingText: "Preparing the S-13 territory record…",
	});
	// A group overseer's or assistant overseer's group reports (GET me's groupLeader, since
	// plugin 0.1.226), shown in the Report view by the administrator Field service section.
	// WordPress checks his leadership on every request. Only the parsed flag and the card as
	// drawn are kept, in memory: nothing about the group is saved on this device, and both
	// go with the other private views. The generation drops answers for a card taken down.
	let currentGroupLeader = null;
	let groupReportsCard = null;
	let groupReportsGeneration = 0;
	// Set while a refresh that failed (WordPress or the network did not answer, GET me
	// included) keeps the group's card and what he typed in it, in memory only: hidden and
	// closed until a refresh succeeds. Only WordPress's 403 group_leader_required, a GET me
	// that answers without groupLeader, or the connection ending takes them away.
	let groupReportsHeld = false;
	// Counts WordPress's 403 group_leader_required refusals, as Android's groupLeaderRefusals
	// does: a GET me sent before the latest one does not put back the group it still names.
	let groupLeaderRefusals = 0;
	// Counts the answers this device sent to the request for the family's emergency information: a
	// GET me sent before the latest one does not bring the answered request back.
	let emergencyRequestAnswers = 0;
	// The card's reload of the month it shows, handed over by the Field service section.
	let groupReportsReload = null;
	// Set when an Inbox report alert opened the Report view, so the group's card is shown;
	// cleared when the Report view is left before it was.
	let groupReportsFocusPending = false;
	// The month ({year, month}) a report alert is about, for a group card not drawn yet: it
	// opens on that month.
	let groupReportsPeriod = null;
	// The person's own report cards as last drawn, so the group's card can be added or
	// taken away without loading them again, the publishers they are for, and each month
	// shown in them (by reportMonthKey), so one month can be drawn again on its own.
	let reportViewNodes = [];
	let reportViewPeople = [];
	let reportViewMonths = new Map();
	let reportLoadError = "";
	let reportLoading = false;
	let reportRetryButton = null;
	// The person's own pioneer service as the last GET reports said it (null until it has).
	let reportSelfPioneerStatus = null;
	// A pioneer's hours this month for their row on More ("32 of 50", or "" when they are not
	// known), and the read of them on its way.
	let pioneerHoursStatus = "";
	let pioneerHoursRead = null;
	// Whether reminders come to this device, as WordPress and the browser last said. Null: not known.
	let remindersOn = null;
	let remindersRead = null;
	// Pioneer hours or the auxiliary pioneer application, opened over the Report view
	// ({name, node}; drawn by ./admin-ops), or null. The count drops the answers of one
	// that was closed, and of a connection that has ended.
	let reportOwnSection = null;
	// The Attendance section once opened: {access, deviceId, reload, guard}, or null.
	let attendanceSection = null;
	let ownSectionGeneration = 0;
	let currentProfile = null;
	// The read-only congregation schedule (GET schedule, since plugin 0.1.221):
	// the parsed answer, when it was saved if it is the saved copy, the week
	// shown (a Monday; null for the site's current week), whether every loaded
	// date shows, and whether this site has no schedule for the web app.
	let currentSchedule = null;
	let scheduleSavedAt = null;
	let scheduleSavedParticipantId = null;
	let scheduleWeek = null;
	let scheduleAllDates = false;
	let scheduleUnavailable = false;
	let scheduleLoading = null;
	// Counts the times the Schedule was opened at an assignment or another week was chosen, so only
	// the latest one moves it; and the row marked at the moment (see showInSchedule).
	const SCHEDULE_HIGHLIGHT_CLASS = "clm-schedule-highlight";
	const SCHEDULE_HIGHLIGHT_MS = 3000;
	let scheduleJumps = 0;
	let scheduleHighlight = null;
	let offlineSnapshotSavedAt = null;
	let offlineTerritoryMaps = [];
	let offlineTerritorySaving = false;
	let offlineTerritoryProgress = "";
	let currentShepherdingBundle = null;
	let shepherdingFilter = "upcoming";
	// The last visits (GET shepherding-calls/overview), read when that view is opened and kept in
	// memory only.
	let shepherdingSection = "calls";
	let currentShepherdingOverview = null;
	// The list as last drawn: a newer answer is shown in it, so a name being typed is not lost.
	let shepherdingOverviewList = null;
	let shepherdingOverviewFailed = false;
	let shepherdingOverviewFilters = { view: "due", group: null, query: "" };
	let shepherdingSkipSending = false;
	let shepherdingGeneration = 0;
	let pendingShepherdingDoneFocus = null;
	// The Save maps button and its progress line as last drawn, updated in place while maps save.
	let offlineMapsBar = null;
	let activeView = "overview";
	// Shared notification offer lifecycle controller (instantiated once webPushController is ready).
	let notificationOfferController = null;
	let refreshInThisPage = null;
	let unusableConnectionCandidate = null;
	// The privacy notice step while it is up (see showPrivacyNotice): nothing else shows then.
	let privacyNoticeStep = null;
	let shellConnected = false;
	let lastSyncedText = "";
	let toastRegion = null;
	let toastTextNode = null;
	let toastDismissButton = null;
	let toastTimer = null;
	let currentToastKind = "info";
	// A note that only Dismiss or a newer note takes away: a refresh or another section does not.
	let toastKept = false;
	// What the toast said in this same task: an action's page message and its own note are one.
	let toastJustSaid = null;
	// Where the focus was before the toast took it, so dismissing the toast gives it back.
	let toastReturnFocus = null;
	let announcerNode = null;

	// Says [text] to VoiceOver without showing it: a refresh's own progress and result.
	// A note left from before is out of date then, except the confirmation of a change.
	function announceQuietly(text) {
		if (!text) return;
		if (currentToastKind !== "success" && !toastKept) hideConnectedToast();
		ensureAnnouncer();
		announcerNode.textContent = "";
		announcerNode.textContent = text;
	}

	// Both live regions are on the page before anything is written to them, or VoiceOver
	// does not read the first message (a page cached from before has neither).
	function ensureAnnouncer() {
		if (announcerNode) return;
		announcerNode = document.querySelector("#clm-app-announcer");
		if (announcerNode) return;
		announcerNode = document.createElement("p");
		announcerNode.id = "clm-app-announcer";
		announcerNode.className = "clm-sr-only";
		announcerNode.setAttribute("role", "status");
		announcerNode.setAttribute("aria-live", "polite");
		announcerNode.setAttribute("aria-atomic", "true");
		root.append(announcerNode);
	}

	function toastHasFocus() {
		// The expiry timer can outlive the page (a test's, say).
		const active = typeof document === "undefined" ? null : document.activeElement;
		return Boolean(active) && (active === toastRegion || active === toastDismissButton);
	}

	// Dismissed by the person: the focus it had goes back, not to the top of the page.
	function dismissConnectedToast() {
		const hadFocus = toastHasFocus();
		const back = toastReturnFocus;
		hideConnectedToast();
		if (!hadFocus) return;
		if (back?.isConnected && !back.disabled) back.focus?.({ preventScroll: true });
		else if (adminHandedOver) {
			const title = document.querySelector("#clm-admin-title");
			title?.setAttribute("tabindex", "-1");
			title?.focus?.({ preventScroll: true });
		} else focusViewTitle();
	}

	// A note that holds the focus stays until the focus moves or the person closes it.
	function expireConnectedToast() {
		toastTimer = null;
		if (toastHasFocus()) {
			scheduleToastExpiry();
			return;
		}
		hideConnectedToast();
	}

	function scheduleToastExpiry() {
		toastTimer = window.setTimeout(expireConnectedToast, 5000);
		if (toastTimer && typeof toastTimer === "object" && typeof toastTimer.unref === "function") {
			toastTimer.unref();
		}
	}

	function ensureToastElements() {
		if (toastRegion && toastTextNode && toastDismissButton) return true;
		const existing = document.querySelector("#clm-app-toast");
		if (existing instanceof HTMLElement) {
			toastRegion = existing;
			toastTextNode = document.querySelector("#clm-app-toast-text");
			toastDismissButton = document.querySelector("#clm-app-toast-dismiss");
			if (!(toastTextNode instanceof HTMLElement)) {
				toastTextNode = document.createElement("p");
				toastTextNode.id = "clm-app-toast-text";
				toastTextNode.className = "clm-app-toast-text";
				toastRegion.append(toastTextNode);
			}
			if (!(toastDismissButton instanceof HTMLElement)) {
				toastDismissButton = document.createElement("button");
				toastDismissButton.id = "clm-app-toast-dismiss";
				toastDismissButton.className = "clm-app-toast-dismiss";
				toastDismissButton.type = "button";
				toastDismissButton.textContent = "Dismiss";
				toastDismissButton.hidden = true;
				toastRegion.append(toastDismissButton);
			}
		} else {
			toastRegion = document.createElement("div");
			toastRegion.id = "clm-app-toast";
			toastRegion.className = "clm-app-toast clm-admin-toast";
			toastRegion.dataset.clmAdminToast = "1";
			toastRegion.setAttribute("role", "status");
			toastRegion.setAttribute("aria-live", "polite");
			toastRegion.setAttribute("aria-atomic", "true");
			toastRegion.setAttribute("tabindex", "-1");
			toastRegion.hidden = true;
			toastTextNode = document.createElement("p");
			toastTextNode.id = "clm-app-toast-text";
			toastTextNode.className = "clm-app-toast-text";
			toastDismissButton = document.createElement("button");
			toastDismissButton.id = "clm-app-toast-dismiss";
			toastDismissButton.className = "clm-app-toast-dismiss";
			toastDismissButton.type = "button";
			toastDismissButton.textContent = "Dismiss";
			toastDismissButton.hidden = true;
			toastRegion.append(toastTextNode, toastDismissButton);
			root.append(toastRegion);
		}
		toastDismissButton.addEventListener("click", (event) => {
			event?.stopPropagation?.();
			dismissConnectedToast();
		});
		toastRegion.addEventListener("click", () => {
			if (currentToastKind === "info" || currentToastKind === "success") {
				dismissConnectedToast();
			}
		});
		return true;
	}

	function hideConnectedToast() {
		toastJustSaid = null;
		toastKept = false;
		if (toastTimer !== null) {
			const clearTimer = typeof window !== "undefined" && typeof window.clearTimeout === "function"
				? window.clearTimeout.bind(window)
				: clearTimeout;
			clearTimer(toastTimer);
			toastTimer = null;
		}
		if (toastRegion) toastRegion.hidden = true;
		if (toastTextNode) toastTextNode.textContent = "";
		if (toastDismissButton) {
			toastDismissButton.hidden = true;
			toastDismissButton.textContent = "";
		}
	}

	// [quiet]: the words are already announced where they happened (a section's own error line).
	function showConnectedToast(text, kind = "info", focus = false, { quiet = false } = {}) {
		const normalizedKind = kind === "success" || kind === "warning" || kind === "error" ? kind : "info";
		const said = `${normalizedKind}:${text}`;
		if (text && toastJustSaid === said) {
			if (focus) focusToast();
			return;
		}
		hideConnectedToast();
		if (!text) return;
		ensureToastElements();
		toastJustSaid = said;
		Promise.resolve().then(() => { toastJustSaid = null; });
		const persistent = normalizedKind === "error" || normalizedKind === "warning";
		currentToastKind = normalizedKind;
		toastRegion.className = `clm-app-toast clm-admin-toast clm-app-notice--${normalizedKind}`;
		if (quiet) {
			toastRegion.removeAttribute("role");
			toastRegion.setAttribute("aria-live", "off");
		} else {
			toastRegion.setAttribute("role", normalizedKind === "error" ? "alert" : "status");
			toastRegion.setAttribute("aria-live", normalizedKind === "error" ? "assertive" : "polite");
		}
		toastRegion.setAttribute("aria-atomic", "true");
		toastTextNode.textContent = text;
		toastDismissButton.textContent = persistent ? "Dismiss" : "";
		toastDismissButton.hidden = !persistent;
		toastRegion.hidden = false;
		if (focus) focusToast();
		if (!persistent) scheduleToastExpiry();
	}

	// Takes down the error note a section raised, once that section says the error is over:
	// only while the note still says it.
	function withdrawConnectedToast(text) {
		if (!text || !toastRegion || toastRegion.hidden) return;
		if (currentToastKind === "error" && toastTextNode?.textContent === text) hideConnectedToast();
	}

	function focusToast() {
		if (typeof toastRegion?.focus !== "function") return;
		const active = document.activeElement;
		if (active && active !== document.body && !toastHasFocus()) toastReturnFocus = active;
		toastRegion.focus({ preventScroll: true });
	}

	function renderParticipantSubtitle(isConnected) {
		if (!(participantSubtitle instanceof HTMLElement)) return;
		if (!isConnected) {
			participantSubtitle.textContent = "";
			participantSubtitle.hidden = true;
			return;
		}
		const name = currentProfile?.participant?.displayName || "";
		// The time is left out whole where the bar has no room for it beside the name.
		if (name && lastSyncedText) {
			participantSubtitle.replaceChildren(element("span", "", name), element("span", "clm-topbar-sub-extra", ` · ${lastSyncedText}`));
		} else participantSubtitle.textContent = name || lastSyncedText;
		participantSubtitle.hidden = !name && !lastSyncedText;
	}

	function setMessage(text, kind = "info", focus = false, options = {}) {
		if (shellConnected) {
			if (message instanceof HTMLElement) {
				message.hidden = true;
				message.textContent = "";
			}
			showConnectedToast(text, kind, focus, options);
			return;
		}
		hideConnectedToast();
		if (!(message instanceof HTMLElement)) return;
		message.textContent = text;
		message.className = `clm-app-notice clm-app-notice--${kind}`;
		message.setAttribute("role", kind === "error" ? "alert" : "status");
		message.setAttribute("aria-live", kind === "error" ? "assertive" : "polite");
		message.hidden = text === "";
		if (focus && text) message.focus({ preventScroll: true });
	}

	let busyFocusedControl = null;
	// The buttons beside the code form that connect, or stop connecting: off while busy, like the form.
	const pairingButtons = [scanQrButton, pairingConfirmButton, pairingConfirmCancelButton]
		.filter((control) => control instanceof HTMLButtonElement);

	function isBusyManagedControl(control) {
		if (!control || control.disabled) return false;
		if (
			(refreshButton instanceof HTMLButtonElement && control === refreshButton)
			|| (disconnectButton instanceof HTMLButtonElement && control === disconnectButton)
			|| (resetConnectionButton instanceof HTMLButtonElement && control === resetConnectionButton)
		) {
			return true;
		}
		if (pairingButtons.includes(control)) return true;
		if (pairingForm instanceof HTMLFormElement) {
			for (const entry of pairingForm.elements) {
				if (entry === control && "disabled" in entry) return true;
			}
		}
		return false;
	}

	function setBusy(busy) {
		const nextBusy = Boolean(busy);
		if (nextBusy) {
			const active = document.activeElement;
			if (isBusyManagedControl(active)) {
				busyFocusedControl = active;
			}
		}
		root.setAttribute("aria-busy", nextBusy ? "true" : "false");
		if (refreshButton instanceof HTMLButtonElement) refreshButton.disabled = nextBusy;
		if (disconnectButton instanceof HTMLButtonElement) disconnectButton.disabled = nextBusy;
		if (resetConnectionButton instanceof HTMLButtonElement) resetConnectionButton.disabled = nextBusy;
		for (const control of pairingButtons) control.disabled = nextBusy;
		if (pairingForm instanceof HTMLFormElement) {
			for (const control of pairingForm.elements) {
				if ("disabled" in control) control.disabled = nextBusy;
			}
		}
		if (!nextBusy && busyFocusedControl) {
			const target = busyFocusedControl;
			busyFocusedControl = null;
			const active = document.activeElement;
			const focusLost = !active || active === document.body || active === document.documentElement;
			if (
				focusLost
				&& !dialogOpen()
				&& target.isConnected !== false
				&& !target.disabled
				&& !target.hidden
				&& !target.closest?.("[hidden]")
			) {
				focusElement(target);
			}
		}
	}

	function isStandalone() {
		return window.matchMedia("(display-mode: standalone)").matches || window.navigator.standalone === true;
	}

	let deferredInstallPrompt = null;
	let appInstalled = false;
	const installPlatform = classifyInstallPlatform(
		navigator.userAgent,
		navigator.userAgentData?.platform || navigator.platform,
		navigator.maxTouchPoints,
		navigator.userAgentData?.brands
	);
	// A touch-screen Linux laptop looks like an Android tablet that asks for the
	// desktop site, so it gets the steps for a computer as well.
	const installAlsoPlatform = installPlatform === "android"
		&& !/\bAndroid\b/i.test(String(navigator.userAgent || ""))
		&& (navigator.userAgentData?.platform || navigator.platform) !== "Android"
		? classifyInstallPlatform(navigator.userAgent, navigator.platform, 0, navigator.userAgentData?.brands)
		: "";
	// An Android phone's code works only in the Android app, so the page never
	// offers to install the web app there.
	const offersInstallPrompt = installPlatform !== "android" || installAlsoPlatform !== "";

	const installStatusTokens = new WeakMap();
	let restoreInstallFocusFromPrompt = false;

	function installText(key, fallback) {
		const value = installPanel?.dataset?.[key];
		return typeof value === "string" && value !== "" ? value : fallback;
	}

	function focusInstallTitle() {
		if (!(installTitle instanceof HTMLElement)) return;
		focusSectionHeading(installTitle);
	}

	function elementContainsFocus(container, knownChildren = []) {
		const active = document.activeElement;
		if (!container || !active) return false;
		if (active === container) return true;
		if (typeof container.contains === "function" && container.contains(active)) return true;
		return knownChildren.some((child) => child && active === child);
	}

	function shouldRestorePromptFocus() {
		if (!restoreInstallFocusFromPrompt) return false;
		const active = document.activeElement;
		return !active
			|| active === document.body
			|| active === document.documentElement
			|| elementContainsFocus(installPromptActions, [installPromptButton]);
	}

	function setInstallStatus(el, text) {
		if (!(el instanceof HTMLElement)) return;
		const nextToken = (installStatusTokens.get(el) || 0) + 1;
		installStatusTokens.set(el, nextToken);
		if (text === "") {
			el.textContent = "";
			el.hidden = true;
			return;
		}
		el.hidden = false;
		if (el.textContent === text) {
			el.textContent = "";
			Promise.resolve().then(() => {
				if (installStatusTokens.get(el) !== nextToken) return;
				el.textContent = text;
			});
			return;
		}
		el.textContent = text;
	}

	function syncInstallPromptUi({ restoreFocus = true } = {}) {
		const hasPrompt = offersInstallPrompt && deferredInstallPrompt !== null && !appInstalled;
		const hidingPromptActions = installPromptActions instanceof HTMLElement
			&& !installPromptActions.hidden
			&& !hasPrompt;
		const shouldRestoreFocus = restoreFocus && hidingPromptActions && (
			shouldRestorePromptFocus()
			|| elementContainsFocus(installPromptActions, [installPromptButton])
		);
		if (installPromptActions instanceof HTMLElement) {
			installPromptActions.hidden = !hasPrompt;
		}
		if (installDesktopPromptFallback instanceof HTMLElement) {
			installDesktopPromptFallback.hidden = appInstalled || !hasPrompt;
		}
		if (installDesktopManualSteps instanceof HTMLElement) {
			installDesktopManualSteps.hidden = appInstalled || hasPrompt;
		}
		if (shouldRestoreFocus) {
			restoreInstallFocusFromPrompt = false;
			focusInstallTitle();
		}
	}

	function markAppInstalled() {
		const shouldRestoreFocus = shouldRestorePromptFocus()
			|| (installPromptActions instanceof HTMLElement && !installPromptActions.hidden && elementContainsFocus(installPromptActions, [installPromptButton]))
			|| (installCopyActions instanceof HTMLElement && !installCopyActions.hidden && elementContainsFocus(installCopyActions, [installCopyButton, installUrlInput]));
		appInstalled = true;
		deferredInstallPrompt = null;
		syncInstallPromptUi({ restoreFocus: false });
		setInstallStatus(installPromptStatus, "");
		setInstallStatus(installCopyStatus, "");
		if (installCopyActions instanceof HTMLElement) installCopyActions.hidden = true;
		for (const detail of installDetailElements) {
			if (detail instanceof HTMLElement) detail.hidden = true;
		}
		if (installCompleteMessage instanceof HTMLElement) {
			installCompleteMessage.textContent = installText(
				"installComplete",
				"App installed. Open the new Cong. Assistant icon to connect securely."
			);
		}
		if (installCompletePanel instanceof HTMLElement) {
			installCompletePanel.hidden = false;
		}
		if (shouldRestoreFocus) {
			restoreInstallFocusFromPrompt = false;
			focusInstallTitle();
		}
	}

	function applyInstallPlatform() {
		const shown = [installPlatform, installAlsoPlatform];
		if (installPanel instanceof HTMLElement && installPanel.dataset) {
			installPanel.dataset.installPlatform = installPlatform;
		}
		for (const intro of installIntroElements) {
			if (intro instanceof HTMLElement) {
				intro.hidden = !shown.includes(String(intro.dataset?.clmInstallIntro || "-"));
			}
		}
		for (const detail of installDetailElements) {
			if (detail instanceof HTMLElement) {
				detail.hidden = !shown.includes(String(detail.dataset?.clmInstallDetails || "-"));
			}
		}
		const showCopy = shown.includes("ios-other") || shown.includes("desktop-other");
		if (installCopyActions instanceof HTMLElement) {
			installCopyActions.hidden = !showCopy;
		}
		if (installCopyButton instanceof HTMLElement && installCopyButton.classList) {
			installCopyButton.classList.toggle("clm-install-btn--primary", installPlatform === "ios-other");
			installCopyButton.classList.toggle("clm-install-btn--secondary", installPlatform !== "ios-other");
		}
		if (installAndroidStoreLink instanceof HTMLElement && root.dataset?.androidStoreUrl) {
			installAndroidStoreLink.setAttribute("href", String(root.dataset.androidStoreUrl));
		}
		syncInstallPromptUi();
	}

	function selectInstallUrlInput(value) {
		if (!(installUrlInput instanceof HTMLElement)) return;
		if ("value" in installUrlInput) installUrlInput.value = value;
		if (typeof installUrlInput.focus === "function") installUrlInput.focus();
		if (typeof installUrlInput.select === "function") installUrlInput.select();
		if (typeof installUrlInput.setSelectionRange === "function") {
			try {
				installUrlInput.setSelectionRange(0, value.length);
			} catch {
				// Ignore selection range errors on unsupported inputs.
			}
		}
	}

	function showInstallCopyFallback(canonicalUrl) {
		if (installCopyFallback instanceof HTMLElement) {
			installCopyFallback.hidden = false;
		}
		selectInstallUrlInput(canonicalUrl);
		setInstallStatus(
			installCopyStatus,
			installText("copyFallback", "Select and copy the app address below.")
		);
	}

	applyInstallPlatform();

	function secureApiRoot() {
		const endpoint = new URL(String(root.dataset.restRoot || ""), window.location.href);
		if (
			window.location.protocol !== "https:" ||
			endpoint.protocol !== "https:" ||
			endpoint.origin !== window.location.origin ||
			endpoint.username ||
			endpoint.password ||
			endpoint.search ||
			endpoint.hash ||
			!endpoint.pathname.endsWith("/clm-mobile/v1/")
		) {
			throw new Error("The secure participant connection is unavailable on this site.");
		}
		return endpoint;
	}

	function apiUrl(route, query = {}) {
		const endpoint = new URL(route.replace(/^\/+/, ""), secureApiRoot());
		for (const [key, value] of Object.entries(query).sort(([left], [right]) => left.localeCompare(right))) {
			endpoint.searchParams.set(key, String(value));
		}
		return endpoint;
	}

	function openDatabase() {
		return new Promise((resolve, reject) => {
			const request = indexedDB.open(databaseName, 1);
			request.onupgradeneeded = () => {
				const database = request.result;
				if (!database.objectStoreNames.contains(storeName)) database.createObjectStore(storeName);
			};
			request.onsuccess = () => resolve(request.result);
			request.onerror = () => reject(new Error("This browser could not open secure app storage."));
			request.onblocked = () => reject(new Error("Close other copies of this web app, then try again."));
		});
	}

	async function readStoreValue(key, errorMessage) {
		const database = await openDatabase();
		try {
			return await new Promise((resolve, reject) => {
				const transaction = database.transaction(storeName, "readonly");
				const request = transaction.objectStore(storeName).get(key);
				request.onsuccess = () => resolve(request.result || null);
				request.onerror = () => reject(new Error(errorMessage));
			});
		} finally {
			database.close();
		}
	}

	async function runStoreWrite(errorMessage, work, options = { durability: "strict" }) {
		const database = await openDatabase();
		try {
			return await new Promise((resolve, reject) => {
				const transaction = options
					? database.transaction(storeName, "readwrite", options)
					: database.transaction(storeName, "readwrite");
				const store = transaction.objectStore(storeName);
				let result;
				work(store, (value) => {
					result = value;
				});
				transaction.oncomplete = () => resolve(result);
				transaction.onerror = () => reject(new Error(errorMessage));
				transaction.onabort = () => reject(new Error(errorMessage));
			});
		} finally {
			database.close();
		}
	}

	async function readConnection() {
		return readStoreValue(connectionKey, "The saved connection could not be read.");
	}

	function recoveryRecord(reason) {
		if (!recoveryReasons.has(reason)) {
			throw new Error("The connection recovery reason is invalid.");
		}
		return Object.freeze({
			schema: connectionSchema,
			state: "recovery-required",
			origin: window.location.origin,
			recoveryReason: reason,
			recoveryCreatedAt: new Date().toISOString(),
			recoveryId: encodeBase64url(crypto.getRandomValues(new Uint8Array(18))),
		});
	}

	function validRecoveryRecord(record) {
		if (!record || typeof record !== "object" || Array.isArray(record)) return false;
		const keys = Object.keys(record).sort();
		const expectedKeys = [
			"origin",
			"recoveryCreatedAt",
			"recoveryId",
			"recoveryReason",
			"schema",
			"state",
		];
		const createdAt = typeof record.recoveryCreatedAt === "string"
			? Date.parse(record.recoveryCreatedAt)
			: Number.NaN;
		return (
			keys.length === expectedKeys.length &&
			keys.every((key, index) => key === expectedKeys[index]) &&
			record.schema === connectionSchema &&
			record.state === "recovery-required" &&
			record.origin === window.location.origin &&
			recoveryReasons.has(record.recoveryReason) &&
			typeof record.recoveryId === "string" &&
			/^[A-Za-z0-9_-]{24}$/.test(record.recoveryId) &&
			Number.isFinite(createdAt) &&
			new Date(createdAt).toISOString() === record.recoveryCreatedAt
		);
	}

	async function replaceOwnedPairingWithRecovery(owner, deviceId, replacement) {
		return runStoreWrite("The pairing recovery warning could not be saved.", (store, setResult) => {
			setResult(false);
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				const current = request.result;
				const ownsProvisional = ownsEnrollmentJournal(
					current,
					connectionSchema,
					owner,
					window.location.origin
				);
				const ownsConnected = Boolean(
					deviceId &&
					ownsConnectedRecord(
						current,
						connectionSchema,
						owner,
						window.location.origin,
						deviceId
					)
				);
				if (!ownsProvisional && !ownsConnected) return;
				store.put(replacement, connectionKey);
				setResult(true);
			};
		});
	}

	async function replaceConnectedWithRecovery(record, replacement) {
		return runStoreWrite("The connection recovery warning could not be saved.", (store, setResult) => {
			setResult(false);
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				const current = request.result;
				if (
					!ownsConnectedRecord(
						current,
						connectionSchema,
						record.connectionOwner,
						window.location.origin,
						record.deviceId
					) ||
					current.sessionVersion !== record.sessionVersion
				) return;
				store.put(replacement, connectionKey);
				setResult(true);
			};
		});
	}

	async function createRecoveryIfMissing(replacement) {
		return runStoreWrite("The connection recovery warning could not be saved.", (store, setResult) => {
			setResult(false);
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				if (request.result != null) return;
				store.put(replacement, connectionKey);
				setResult(true);
			};
		});
	}

	async function deleteConnectionRecoveryCandidate(candidate) {
		return runStoreWrite("The unusable saved connection could not be erased.", (store, setResult) => {
			setResult(false);
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				if (!matchesConnectionRecoveryCandidate(request.result, candidate)) return;
				store.delete(connectionKey);
				setResult(true);
			};
		});
	}

	function sessionAad(deviceId) {
		return encoder.encode(`clm-participant-web-session-v1\u0000${window.location.origin}\u0000${deviceId}`);
	}

	async function encryptSession(storageKey, session) {
		const iv = crypto.getRandomValues(new Uint8Array(12));
		const plaintext = encoder.encode(JSON.stringify(session));
		try {
			const ciphertext = await crypto.subtle.encrypt(
				{ name: "AES-GCM", iv, additionalData: sessionAad(session.deviceId), tagLength: 128 },
				storageKey,
				plaintext
			);
			return Object.freeze({
				iv: encodeBase64url(iv),
				ciphertext: encodeBase64url(new Uint8Array(ciphertext)),
			});
		} finally {
			plaintext.fill(0);
		}
	}

	function decodeBase64url(value) {
		if (typeof value !== "string" || !/^[A-Za-z0-9_-]+$/.test(value)) {
			throw new Error("The saved connection is damaged.");
		}
		const padded = value.replace(/-/g, "+").replace(/_/g, "/").padEnd(Math.ceil(value.length / 4) * 4, "=");
		const binary = atob(padded);
		return Uint8Array.from(binary, (character) => character.charCodeAt(0));
	}

	async function decryptSession(record) {
		if (
			!record ||
			record.schema !== connectionSchema ||
			record.origin !== window.location.origin ||
			!(record.privateKey instanceof CryptoKey) ||
			!(record.storageKey instanceof CryptoKey) ||
			typeof record.deviceId !== "string" ||
			!record.sessionEnvelope
		) {
			throw new Error("The saved connection is incomplete.");
		}
		const iv = decodeBase64url(record.sessionEnvelope.iv);
		const ciphertext = decodeBase64url(record.sessionEnvelope.ciphertext);
		try {
			const plaintext = await crypto.subtle.decrypt(
				{ name: "AES-GCM", iv, additionalData: sessionAad(record.deviceId), tagLength: 128 },
				record.storageKey,
				ciphertext
			);
			return validateSession(JSON.parse(decoder.decode(plaintext)), record.deviceId);
		} catch {
			throw new Error("The saved connection could not be authenticated.");
		} finally {
			iv.fill(0);
			ciphertext.fill(0);
		}
	}

	/* ---------------- Encrypted offline snapshot & map store -------- */
	const offlineDbName = "clm-participant-offline-v1";
	const offlineSnapshotStore = "snapshots";
	const offlineMapStore = "maps";
	const offlineSnapshotKinds = new Set(["assignments", "schedule", "participant", "messages"]);
	const snapshotDigestCache = new Map();

	function readKeepOfflineCopy() {
		try {
			const stored = window.localStorage?.getItem(OFFLINE_COPY_PREF_KEY);
			if (stored === "0" || stored === "false") return false;
			return true;
		} catch {
			return true;
		}
	}

	function readComingUpOpen() {
		try {
			return window.localStorage?.getItem(OVERVIEW_COMING_UP_OPEN_KEY) === "1";
		} catch {
			return false;
		}
	}

	function writeComingUpOpen(open) {
		comingUpOpen = open === true;
		try {
			window.localStorage?.setItem(OVERVIEW_COMING_UP_OPEN_KEY, comingUpOpen ? "1" : "0");
		} catch {
			// Still applies for this session.
		}
	}

	function writeKeepOfflineCopy(enabled) {
		const keep = enabled === true;
		try {
			window.localStorage?.setItem(OFFLINE_COPY_PREF_KEY, keep ? "1" : "0");
		} catch {
			// Still applies for this session.
		}
		return keep;
	}

	function openOfflineDatabase() {
		return new Promise((resolve, reject) => {
			if (typeof indexedDB === "undefined") {
				reject(new Error("Offline storage is unavailable."));
				return;
			}
			const request = indexedDB.open(offlineDbName, 1);
			request.onupgradeneeded = () => {
				const database = request.result;
				if (!database.objectStoreNames.contains(offlineSnapshotStore)) {
					database.createObjectStore(offlineSnapshotStore);
				}
				if (!database.objectStoreNames.contains(offlineMapStore)) {
					database.createObjectStore(offlineMapStore);
				}
			};
			request.onsuccess = () => resolve(request.result);
			request.onerror = () => reject(new Error("Offline storage could not be opened."));
			request.onblocked = () => reject(new Error("Offline storage is busy."));
		});
	}

	function offlineSnapshotAad(deviceId, kind) {
		return encoder.encode(`clm-participant-web-offline-snapshot-v1\u0000${window.location.origin}\u0000${deviceId}\u0000${kind}`);
	}

	function offlineMapAad(deviceId, key) {
		return encoder.encode(`clm-participant-web-offline-map-v1\u0000${window.location.origin}\u0000${deviceId}\u0000${key}`);
	}

	async function encryptOfflineBytes(storageKey, aad, plainBytes) {
		const iv = crypto.getRandomValues(new Uint8Array(12));
		const ciphertext = await crypto.subtle.encrypt(
			{ name: "AES-GCM", iv, additionalData: aad, tagLength: 128 },
			storageKey,
			plainBytes
		);
		return {
			iv: encodeBase64url(iv),
			ciphertext: encodeBase64url(new Uint8Array(ciphertext)),
		};
	}

	async function decryptOfflineBytes(storageKey, aad, envelope) {
		if (!envelope || typeof envelope.iv !== "string" || typeof envelope.ciphertext !== "string") {
			throw new Error("Damaged offline envelope.");
		}
		const iv = decodeBase64url(envelope.iv);
		const ciphertext = decodeBase64url(envelope.ciphertext);
		try {
			const plain = await crypto.subtle.decrypt(
				{ name: "AES-GCM", iv, additionalData: aad, tagLength: 128 },
				storageKey,
				ciphertext
			);
			return new Uint8Array(plain);
		} finally {
			iv.fill(0);
			ciphertext.fill(0);
		}
	}

	async function readOfflineRecord(store, key) {
		const database = await openOfflineDatabase();
		try {
			return await new Promise((resolve, reject) => {
				const transaction = database.transaction(store, "readonly");
				const request = transaction.objectStore(store).get(key);
				request.onsuccess = () => resolve(request.result || null);
				request.onerror = () => reject(new Error("Offline entry could not be read."));
			});
		} finally {
			database.close();
		}
	}

	async function writeOfflineRecord(store, key, value) {
		const database = await openOfflineDatabase();
		try {
			await new Promise((resolve, reject) => {
				const transaction = database.transaction(store, "readwrite", { durability: "strict" });
				transaction.objectStore(store).put(value, key);
				transaction.oncomplete = () => resolve();
				transaction.onerror = () => reject(new Error("Offline entry could not be saved."));
				transaction.onabort = () => reject(new Error("Offline entry could not be saved."));
			});
		} finally {
			database.close();
		}
	}

	async function deleteOfflineRecord(store, key) {
		const database = await openOfflineDatabase();
		try {
			await new Promise((resolve, reject) => {
				const transaction = database.transaction(store, "readwrite", { durability: "strict" });
				transaction.objectStore(store).delete(key);
				transaction.oncomplete = () => resolve();
				transaction.onerror = () => reject(new Error("Offline entry could not be deleted."));
				transaction.onabort = () => reject(new Error("Offline entry could not be deleted."));
			});
		} finally {
			database.close();
		}
	}

	async function clearOfflineStore(store) {
		const database = await openOfflineDatabase();
		try {
			await new Promise((resolve, reject) => {
				const transaction = database.transaction(store, "readwrite", { durability: "strict" });
				const objectStore = transaction.objectStore(store);
				if (typeof objectStore.clear === "function") {
					objectStore.clear();
				} else {
					for (const key of ["assignments", "schedule", "participant", "index"]) {
						objectStore.delete(key);
					}
				}
				transaction.oncomplete = () => resolve();
				transaction.onerror = () => reject(new Error("Offline storage could not be cleared."));
				transaction.onabort = () => reject(new Error("Offline storage could not be cleared."));
			});
		} finally {
			database.close();
		}
	}

	async function listOfflineStoreKeys(store) {
		const database = await openOfflineDatabase();
		try {
			return await new Promise((resolve) => {
				const transaction = database.transaction(store, "readonly");
				const objectStore = transaction.objectStore(store);
				if (typeof objectStore.getAllKeys !== "function") {
					resolve([]);
					return;
				}
				const request = objectStore.getAllKeys();
				request.onsuccess = () => resolve(Array.isArray(request.result) ? request.result : []);
				request.onerror = () => resolve([]);
			});
		} finally {
			database.close();
		}
	}

	let offlineSnapshotsErased = 0;

	async function isRefreshCurrent(generation, expectedDeviceId) {
		if (generation !== assignmentsRefreshGeneration) return false;
		const current = await usableConnection().catch(() => null);
		return generation === assignmentsRefreshGeneration && Boolean(current && current.deviceId === expectedDeviceId);
	}

	async function saveOfflineSnapshot(connection, kind, raw, { isStillCurrent = null } = {}) {
		if (!readKeepOfflineCopy() || !offlineSnapshotKinds.has(kind)) return false;
		if (!connection || !(connection.storageKey instanceof CryptoKey) || !connection.deviceId) return false;
		const erasedAtStart = offlineSnapshotsErased;
		const stillCurrent = async () => (
			(typeof isStillCurrent !== "function" || Boolean(await isStillCurrent()))
			// Last, so that an erase made while that was asked is seen.
			&& readKeepOfflineCopy()
			&& offlineSnapshotsErased === erasedAtStart
		);
		try {
			// Of GET /assignments only the allow-listed part is saved; see offlineAssignmentsCopy.
			const payload = kind === "assignments" ? offlineAssignmentsCopy(raw) : raw;
			const encodedPayload = encoder.encode(JSON.stringify(payload));
			const digest = await sha256Hex(encodedPayload);
			if (!(await stillCurrent())) {
				encodedPayload.fill(0);
				return false;
			}
			const now = Date.now();
			const prev = snapshotDigestCache.get(kind);
			if (prev && prev.deviceId === connection.deviceId && prev.digest === digest && (now - prev.savedAt) < OFFLINE_SNAPSHOT_REWRITE_MS) {
				const existing = await readOfflineRecord(offlineSnapshotStore, kind).catch(() => null);
				if (existing) {
					encodedPayload.fill(0);
					return false;
				}
			}
			const wrapper = encoder.encode(JSON.stringify({
				schema: 1,
				origin: window.location.origin,
				deviceId: connection.deviceId,
				kind,
				savedAt: now,
				// The schedule was asked for with the auxiliary classrooms' slots.
				...(kind === "schedule" ? { classrooms: true } : {}),
				payload,
			}));
			try {
				const envelope = await encryptOfflineBytes(
					connection.storageKey,
					offlineSnapshotAad(connection.deviceId, kind),
					wrapper
				);
				if (!(await stillCurrent())) return false;
				const byteSize = envelope.ciphertext.length + envelope.iv.length;
				await writeOfflineRecord(offlineSnapshotStore, kind, {
					schema: 1,
					deviceId: connection.deviceId,
					kind,
					savedAt: now,
					byteSize,
					envelope,
				});
				if (offlineSnapshotsErased !== erasedAtStart) {
					// The saved copy was erased while this was being written.
					await deleteOfflineRecord(offlineSnapshotStore, kind).catch(() => {});
					return false;
				}
				snapshotDigestCache.set(kind, { deviceId: connection.deviceId, digest, savedAt: now });
				return true;
			} finally {
				wrapper.fill(0);
				encodedPayload.fill(0);
			}
		} catch {
			return false;
		}
	}

	/**
	 * Whether a saved schedule has more classrooms than the main hall, or still a name in one.
	 * A page from before auxiliary classrooms saved it without their empty slots, and with each
	 * room beside the name; with one classroom both answers are the same.
	 */
	function usesAuxiliaryClassrooms(schedule) {
		return schedule?.classroomCount > 1 || (JSON.stringify(schedule) ?? "").includes('"classroom":"aux_');
	}

	async function loadOfflineSnapshot(connection, kind) {
		if (!readKeepOfflineCopy() || !offlineSnapshotKinds.has(kind)) return null;
		if (!connection || !(connection.storageKey instanceof CryptoKey) || !connection.deviceId) return null;
		try {
			const record = await readOfflineRecord(offlineSnapshotStore, kind);
			if (!record) return null;
			if (
				record.schema !== 1 ||
				record.deviceId !== connection.deviceId ||
				record.kind !== kind ||
				!isOfflineSnapshotFresh(record.savedAt)
			) {
				await deleteOfflineRecord(offlineSnapshotStore, kind).catch(() => {});
				snapshotDigestCache.delete(kind);
				return null;
			}
			const plain = await decryptOfflineBytes(
				connection.storageKey,
				offlineSnapshotAad(connection.deviceId, kind),
				record.envelope
			);
			try {
				const parsed = JSON.parse(decoder.decode(plain));
				if (
					!parsed ||
					parsed.schema !== 1 ||
					parsed.origin !== window.location.origin ||
					parsed.deviceId !== connection.deviceId ||
					parsed.kind !== kind ||
					!isOfflineSnapshotFresh(parsed.savedAt) ||
					(kind === "schedule" && parsed.classrooms !== true && usesAuxiliaryClassrooms(parsed.payload))
				) {
					await deleteOfflineRecord(offlineSnapshotStore, kind).catch(() => {});
					snapshotDigestCache.delete(kind);
					return null;
				}
				return { raw: parsed.payload, savedAt: parsed.savedAt };
			} finally {
				plain.fill(0);
			}
		} catch {
			await deleteOfflineRecord(offlineSnapshotStore, kind).catch(() => {});
			snapshotDigestCache.delete(kind);
			return null;
		}
	}

	/* The files of the pinned notice: saved with the copy and under its key, so that they are there when the app opens. */
	const pinnedFilePrefix = "pinned-file:";
	// Their routes in the newest answer with the notices; no other file is saved.
	let pinnedFileRoutes = new Set();
	// Those of them that were here when the saved copy was last shown.
	let pinnedFilesHere = new Set();

	/** Whether [record] is a file saved for this connection that is still fresh enough to show. */
	function isPinnedFileUsable(record, deviceId) {
		return record?.schema === 1 && record.deviceId === deviceId && isOfflineSnapshotFresh(record.savedAt);
	}

	/**
	 * The newest notices are these: what is saved of another pinned one goes (it was unpinned, changed
	 * or taken down, or it ended), and so does what is too old or of another connection. WordPress never
	 * changes the content of a file, so the id in its route says whether the saved one is still the right
	 * one. Answers the routes of those that are here.
	 */
	async function keepOnlyPinnedFiles(deviceId, messages) {
		pinnedFileRoutes = new Set(pinnedNoticeFiles(messages).map(({ route }) => route));
		const keys = await listOfflineStoreKeys(offlineSnapshotStore).catch(() => []);
		const here = new Set();
		for (const key of keys) {
			if (!String(key).startsWith(pinnedFilePrefix)) continue;
			const route = key.slice(pinnedFilePrefix.length);
			const usable = pinnedFileRoutes.has(route)
				&& isPinnedFileUsable(await readOfflineRecord(offlineSnapshotStore, key).catch(() => null), deviceId);
			if (usable) here.add(route);
			else await deleteOfflineRecord(offlineSnapshotStore, key).catch(() => {});
		}
		return here;
	}

	async function loadPinnedFile(connection, route, file) {
		if (!readKeepOfflineCopy() || !(connection?.storageKey instanceof CryptoKey)) return null;
		const key = pinnedFilePrefix + route;
		const record = await readOfflineRecord(offlineSnapshotStore, key).catch(() => null);
		if (!record) return null;
		try {
			if (!isPinnedFileUsable(record, connection.deviceId)) throw new Error("Not of this connection, or too old.");
			const bytes = await decryptOfflineBytes(connection.storageKey, offlineSnapshotAad(connection.deviceId, key), record.envelope);
			if (bytes.length !== file.byteSize) throw new Error("Damaged offline file.");
			return bytes;
		} catch {
			await deleteOfflineRecord(offlineSnapshotStore, key).catch(() => {});
			return null;
		}
	}

	/** Saves a file of the pinned notice, or gives the saved one a new date. [erasedAtStart]: offlineSnapshotsErased from before it was read. */
	async function savePinnedFile(deviceId, route, blob, erasedAtStart) {
		const key = pinnedFilePrefix + route;
		// The connection is asked for first, so that an erase made meanwhile is seen.
		const wanted = async () => {
			const connection = await usableConnection().catch(() => null);
			const may = connection?.deviceId === deviceId && connection.storageKey instanceof CryptoKey
				&& readKeepOfflineCopy() && offlineSnapshotsErased === erasedAtStart && pinnedFileRoutes.has(route);
			return may ? connection : null;
		};
		let bytes = null;
		try {
			const saved = await readOfflineRecord(offlineSnapshotStore, key).catch(() => null);
			if (isPinnedFileUsable(saved, deviceId) && Date.now() - saved.savedAt < OFFLINE_SNAPSHOT_REWRITE_MS) return;
			bytes = new Uint8Array(await blob.arrayBuffer());
			const connection = await wanted();
			if (!connection) return;
			const envelope = await encryptOfflineBytes(connection.storageKey, offlineSnapshotAad(deviceId, key), bytes);
			if (!(await wanted())) return;
			await writeOfflineRecord(offlineSnapshotStore, key, {
				schema: 1,
				deviceId,
				savedAt: Date.now(),
				byteSize: envelope.ciphertext.length + envelope.iv.length,
				envelope,
			});
			// Erased, disconnected or not pinned any more, while this was being written.
			if (!(await wanted())) await deleteOfflineRecord(offlineSnapshotStore, key).catch(() => {});
		} catch {
			// It is read from WordPress again the next time.
		} finally {
			bytes?.fill(0);
		}
	}

	/**
	 * These notices came from WordPress: reads the files of the pinned one at once, with [read], and
	 * saves those that are not saved yet, also one that was in memory already. Answers the routes of
	 * those that are saved.
	 */
	async function readAndSavePinnedFiles(deviceId, messages, read) {
		const erasedAtStart = offlineSnapshotsErased;
		const keeping = keepOnlyPinnedFiles(deviceId, messages);
		const reading = pinnedNoticeFiles(messages).map(({ route, file }) => ({ route, blob: read(route, file).catch(() => null) }));
		await keeping;
		for (const { route, blob } of reading) {
			const shown = await blob;
			if (shown) await savePinnedFile(deviceId, route, shown, erasedAtStart);
		}
		const keys = new Set(await listOfflineStoreKeys(offlineSnapshotStore).catch(() => []));
		return new Set(reading.map(({ route }) => route).filter((route) => keys.has(pinnedFilePrefix + route)));
	}

	/** The bytes of a file of a notice: of the pinned one from this device when it is saved here. */
	async function readWithPinnedFiles(deviceId, route, file, fetchBytes) {
		if (!pinnedFileRoutes.has(route)) return fetchBytes();
		const connection = await usableConnection().catch(() => null);
		const saved = await loadPinnedFile(connection?.deviceId === deviceId ? connection : null, route, file);
		return saved ?? fetchBytes();
	}

	async function clearOfflineSnapshots() {
		offlineSnapshotsErased += 1;
		snapshotDigestCache.clear();
		await clearOfflineStore(offlineSnapshotStore).catch(() => {});
	}

	function isValidOfflineByteSize(value) {
		return typeof value === "number" && Number.isFinite(value) && value >= 0;
	}

	async function readOfflineStatsRecords() {
		const database = await openOfflineDatabase();
		try {
			return await new Promise((resolve, reject) => {
				const transaction = database.transaction([offlineSnapshotStore, offlineMapStore], "readonly");
				const snapshotsStore = transaction.objectStore(offlineSnapshotStore);
				const mapsStore = transaction.objectStore(offlineMapStore);
				const snapshotRecords = [];
				let indexRecord = null;
				let settled = false;
				const finishError = () => {
					if (settled) return;
					settled = true;
					reject(new Error("Offline storage stats could not be read."));
				};
				const kinds = [...offlineSnapshotKinds, ...[...pinnedFileRoutes].map((route) => pinnedFilePrefix + route)];
				let remaining = kinds.length + 1;
				const doneOne = () => {
					remaining -= 1;
					if (remaining === 0 && !settled) {
						settled = true;
						resolve({ snapshotRecords, indexRecord });
					}
				};
				for (const kind of kinds) {
					const request = snapshotsStore.get(kind);
					request.onsuccess = () => {
						snapshotRecords.push(request.result || null);
						doneOne();
					};
					request.onerror = () => {
						snapshotRecords.push(null);
						doneOne();
					};
				}
				const indexRequest = mapsStore.get("index");
				indexRequest.onsuccess = () => {
					indexRecord = indexRequest.result || null;
					doneOne();
				};
				indexRequest.onerror = () => {
					indexRecord = null;
					doneOne();
				};
				transaction.onerror = finishError;
				transaction.onabort = finishError;
			});
		} finally {
			database.close();
		}
	}

	/** The sizes of saved maps whose list does not have them yet. One map in memory at a time: each can be megabytes. */
	async function readOfflineMapByteSizes(territoryIds) {
		if (!Array.isArray(territoryIds) || territoryIds.length === 0) return new Map();
		const database = await openOfflineDatabase();
		try {
			return await new Promise((resolve, reject) => {
				const transaction = database.transaction(offlineMapStore, "readonly");
				const mapsStore = transaction.objectStore(offlineMapStore);
				const results = new Map();
				let settled = false;
				const finishError = () => {
					if (settled) return;
					settled = true;
					reject(new Error("Offline map records could not be read."));
				};
				const readFrom = (position) => {
					if (settled) return;
					if (position === territoryIds.length) {
						settled = true;
						resolve(results);
						return;
					}
					const territoryId = territoryIds[position];
					const request = mapsStore.get(`map:${territoryId}`);
					request.onsuccess = () => {
						if (isValidOfflineByteSize(request.result?.byteSize)) results.set(territoryId, request.result.byteSize);
						readFrom(position + 1);
					};
					// One that cannot be read does not end the rest.
					request.onerror = (event) => {
						event?.preventDefault?.();
						event?.stopPropagation?.();
						readFrom(position + 1);
					};
				};
				readFrom(0);
				transaction.onerror = finishError;
				transaction.onabort = finishError;
			});
		} finally {
			database.close();
		}
	}

	async function parseOfflineMapIndexRecord(connection, record) {
		if (!record || record.schema !== 1 || record.deviceId !== connection.deviceId) {
			return null;
		}
		const plain = await decryptOfflineBytes(
			connection.storageKey,
			offlineMapAad(connection.deviceId, "index"),
			record.envelope
		);
		try {
			const parsed = JSON.parse(decoder.decode(plain));
			if (!parsed || parsed.schema !== 1 || parsed.deviceId !== connection.deviceId || !Array.isArray(parsed.cards)) {
				return null;
			}
			const cards = parsed.cards.filter((entry) => entry && entry.detail && typeof entry.detail.territoryId === "string");
			const fresh = cards.filter((entry) => isOfflineSnapshotFresh(entry.savedAt));
			return { cards, fresh };
		} finally {
			plain.fill(0);
		}
	}

	/**
	 * The downloaded maps' list. None while Keep a saved copy is off; a map
	 * saved more than 30 days ago is deleted here and left out, as a saved
	 * copy is.
	 */
	async function readOfflineMapIndex(connection) {
		if (!readKeepOfflineCopy()) return [];
		if (!connection || !(connection.storageKey instanceof CryptoKey) || !connection.deviceId) return [];
		const erasedAtStart = offlineMapsErased;
		try {
			const record = await readOfflineRecord(offlineMapStore, "index");
			if (!record) return [];
			const parsed = await parseOfflineMapIndexRecord(connection, record);
			if (!parsed) {
				await clearOfflineStore(offlineMapStore).catch(() => {});
				return [];
			}
			const { cards, fresh } = parsed;
			if (fresh.length !== cards.length) {
				for (const entry of cards) {
					if (!fresh.includes(entry)) {
						await deleteOfflineRecord(offlineMapStore, `map:${entry.detail.territoryId}`).catch(() => {});
					}
				}
				if (fresh.length === 0) await clearOfflineStore(offlineMapStore).catch(() => {});
				else await writeOfflineMapIndex(connection, fresh, erasedAtStart).catch(() => {});
			}
			return fresh;
		} catch {
			await clearOfflineStore(offlineMapStore).catch(() => {});
			return [];
		}
	}

	/** Writes the list, unless the maps were erased since erasedAtStart: it would bring them back. */
	async function writeOfflineMapIndex(connection, cards, erasedAtStart = offlineMapsErased) {
		const sorted = [...cards].sort((left, right) => Number(left.detail.number) - Number(right.detail.number));
		const plain = encoder.encode(JSON.stringify({
			schema: 1,
			deviceId: connection.deviceId,
			cards: sorted,
		}));
		try {
			const envelope = await encryptOfflineBytes(
				connection.storageKey,
				offlineMapAad(connection.deviceId, "index"),
				plain
			);
			if (offlineMapsErased !== erasedAtStart) return;
			await writeOfflineRecord(offlineMapStore, "index", {
				schema: 1,
				deviceId: connection.deviceId,
				byteSize: envelope.ciphertext.length + envelope.iv.length,
				envelope,
			});
			if (offlineMapsErased !== erasedAtStart) await clearOfflineStore(offlineMapStore).catch(() => {});
		} finally {
			plain.fill(0);
		}
	}

	// Maps are saved several at a time, and each save reads the list, adds its
	// card and writes the list back. Everything that reads or changes the list
	// takes its turn here, so no save can write over another's card and no
	// reader sees a map without its list entry.
	let offlineMapTurn = Promise.resolve();
	// Counts each erase of the saved maps, so a save that was waiting does not
	// put a map back afterwards.
	let offlineMapsErased = 0;
	const OFFLINE_MAPS_ERASED_TEXT = "Saving stopped: the downloaded maps were deleted.";

	function inOfflineMapTurn(task) {
		const run = offlineMapTurn.then(task, task);
		offlineMapTurn = run.catch(() => {});
		return run;
	}

	/**
	 * Saves one map and lists it straight away, so each finished map survives
	 * the page being closed part-way through a batch. A batch passes the erase
	 * count it read when it began, so none of its maps is saved after an erase.
	 */
	async function saveOfflineMap(connection, detail, jpegBytes, erasedAtBatchStart = undefined) {
		if (!readKeepOfflineCopy()) return false;
		if (!connection || !(connection.storageKey instanceof CryptoKey) || !connection.deviceId) return false;
		if (!detail?.mapCard || !isJpegBytes(jpegBytes) || jpegBytes.byteLength !== detail.mapCard.byteSize) {
			throw new Error("The territory map is invalid and was not saved.");
		}
		const mapKey = `map:${detail.territoryId}`;
		const erasedAtStart = Number.isInteger(erasedAtBatchStart) ? erasedAtBatchStart : offlineMapsErased;
		if (offlineMapsErased !== erasedAtStart) return false;
		// Encrypted before its turn: the caller zeroes jpegBytes once this settles.
		const envelope = await encryptOfflineBytes(
			connection.storageKey,
			offlineMapAad(connection.deviceId, mapKey),
			jpegBytes
		);
		return inOfflineMapTurn(async () => {
			if (!readKeepOfflineCopy() || offlineMapsErased !== erasedAtStart) return false;
			const existing = await readOfflineMapIndex(connection);
			const byteSize = envelope.ciphertext.length + envelope.iv.length;
			await writeOfflineRecord(offlineMapStore, mapKey, {
				schema: 1,
				deviceId: connection.deviceId,
				territoryId: detail.territoryId,
				revision: detail.mapCard.revision,
				byteSize,
				envelope,
			});
			const updated = existing.filter((entry) => entry.detail.territoryId !== detail.territoryId);
			updated.push({ detail, savedAt: Date.now(), byteSize });
			await writeOfflineMapIndex(connection, updated);
			if (!readKeepOfflineCopy() || offlineMapsErased !== erasedAtStart) {
				// The maps were erased while this one was being written.
				await clearOfflineStore(offlineMapStore).catch(() => {});
				return false;
			}
			return true;
		});
	}

	/**
	 * Renews a saved map's details and its 30 days when the map itself has not
	 * changed, so it need not be downloaded again. False when there is no
	 * usable saved copy of this revision.
	 */
	async function refreshOfflineMapDetail(connection, detail, erasedAtBatchStart = undefined) {
		if (!readKeepOfflineCopy()) return false;
		if (!connection || !(connection.storageKey instanceof CryptoKey) || !connection.deviceId) return false;
		if (!detail?.mapCard) return false;
		const erasedAtStart = Number.isInteger(erasedAtBatchStart) ? erasedAtBatchStart : offlineMapsErased;
		return inOfflineMapTurn(async () => {
			if (!readKeepOfflineCopy() || offlineMapsErased !== erasedAtStart) return false;
			const existing = await readOfflineMapIndex(connection);
			const saved = existing.find((entry) => entry.detail.territoryId === detail.territoryId);
			if (!saved || saved.detail?.mapCard?.revision !== detail.mapCard.revision) return false;
			const record = await readOfflineRecord(offlineMapStore, `map:${detail.territoryId}`).catch(() => null);
			if (!record || record.schema !== 1 || record.deviceId !== connection.deviceId || record.revision !== detail.mapCard.revision) return false;
			if (offlineMapsErased !== erasedAtStart) return false;
			const byteSize = isValidOfflineByteSize(record.byteSize)
				? record.byteSize
				: (isValidOfflineByteSize(saved.byteSize) ? saved.byteSize : undefined);
			const renewed = typeof byteSize === "number"
				? { detail, savedAt: Date.now(), byteSize }
				: { detail, savedAt: Date.now() };
			await writeOfflineMapIndex(
				connection,
				existing.map((entry) => (entry === saved ? renewed : entry))
			);
			if (!readKeepOfflineCopy() || offlineMapsErased !== erasedAtStart) {
				await clearOfflineStore(offlineMapStore).catch(() => {});
				return false;
			}
			return true;
		});
	}

	function loadOfflineMap(connection, territoryId) {
		return inOfflineMapTurn(() => loadOfflineMapNow(connection, territoryId));
	}

	async function loadOfflineMapNow(connection, territoryId) {
		if (!connection || !(connection.storageKey instanceof CryptoKey) || !connection.deviceId) return null;
		const cards = await readOfflineMapIndex(connection);
		const entry = cards.find((item) => item.detail.territoryId === territoryId);
		if (!entry || !entry.detail?.mapCard) return null;
		const mapKey = `map:${territoryId}`;
		try {
			const record = await readOfflineRecord(offlineMapStore, mapKey);
			if (!record || record.schema !== 1 || record.deviceId !== connection.deviceId) {
				await deleteOfflineRecord(offlineMapStore, mapKey).catch(() => {});
				return null;
			}
			const jpegBytes = await decryptOfflineBytes(
				connection.storageKey,
				offlineMapAad(connection.deviceId, mapKey),
				record.envelope
			);
			if (jpegBytes.byteLength !== entry.detail.mapCard.byteSize || !isJpegBytes(jpegBytes)) {
				jpegBytes.fill(0);
				await deleteOfflineRecord(offlineMapStore, mapKey).catch(() => {});
				return null;
			}
			return { detail: entry.detail, savedAt: entry.savedAt, jpegBytes };
		} catch {
			await deleteOfflineRecord(offlineMapStore, mapKey).catch(() => {});
			return null;
		}
	}

	function listOfflineMaps(connection) {
		return inOfflineMapTurn(() => readOfflineMapIndex(connection));
	}

	function retainOfflineMaps(connection, allowedIds, options) {
		return inOfflineMapTurn(() => retainOfflineMapsNow(connection, allowedIds, options));
	}

	async function retainOfflineMapsNow(connection, allowedIds, { isStillCurrent = null } = {}) {
		const stillCurrent = async () => (typeof isStillCurrent !== "function" ? true : Boolean(await isStillCurrent()));
		if (!(await stillCurrent())) return [];
		const erasedAtStart = offlineMapsErased;
		const allowed = new Set(Array.isArray(allowedIds) ? allowedIds : []);
		const current = await readOfflineMapIndex(connection);
		if (!(await stillCurrent())) return [];
		const kept = current.filter((entry) => allowed.has(entry.detail.territoryId));
		const removed = current.filter((entry) => !allowed.has(entry.detail.territoryId));
		for (const entry of removed) {
			if (!(await stillCurrent())) return [];
			await deleteOfflineRecord(offlineMapStore, `map:${entry.detail.territoryId}`).catch(() => {});
		}
		if (removed.length > 0) {
			if (!(await stillCurrent())) return [];
			if (kept.length === 0) await clearOfflineStore(offlineMapStore).catch(() => {});
			else await writeOfflineMapIndex(connection, kept, erasedAtStart).catch(() => {});
		}
		if (!(await stillCurrent())) return [];
		// A map with no list entry (the page closed between the two writes) can
		// never be shown or expire, so it goes too once the list could be read.
		const listed = current.length > 0 ? new Set(kept.map((entry) => entry.detail.territoryId)) : null;
		const keys = await listOfflineStoreKeys(offlineMapStore).catch(() => []);
		for (const key of keys) {
			if (!(await stillCurrent())) return [];
			if (typeof key !== "string" || !key.startsWith("map:")) continue;
			const territoryId = key.slice(4);
			if (!allowed.has(territoryId) || (listed && !listed.has(territoryId))) {
				await deleteOfflineRecord(offlineMapStore, key).catch(() => {});
			}
		}
		return kept;
	}

	async function clearOfflineMaps() {
		// Not in a turn: an erase never waits behind a save.
		offlineMapsErased += 1;
		offlineTerritoryMaps = [];
		await clearOfflineStore(offlineMapStore).catch(() => {});
	}

	async function clearAllOfflineData() {
		offlineSnapshotSavedAt = null;
		offlineTerritoriesSavedAt = null;
		offlineTerritoryMaps = [];
		await clearOfflineSnapshots();
		await clearOfflineMaps();
	}

	async function pruneOfflineForScopes(scopes, isTerritoryServant) {
		const list = Array.isArray(scopes) ? scopes : [];
		if (!list.includes("schedule:read")) {
			snapshotDigestCache.delete("schedule");
			await deleteOfflineRecord(offlineSnapshotStore, "schedule").catch(() => {});
		}
		if (!list.includes("assignments:self")) {
			snapshotDigestCache.delete("assignments");
			await deleteOfflineRecord(offlineSnapshotStore, "assignments").catch(() => {});
		}
		if (!list.includes("territories:cards:read") && isTerritoryServant !== true) {
			await clearOfflineMaps();
		}
	}

	function backfillOfflineMapByteSizes(connection, discoveredSizes, erasedAtStart) {
		if (!discoveredSizes || discoveredSizes.size === 0) return;
		inOfflineMapTurn(async () => {
			if (!readKeepOfflineCopy() || offlineMapsErased !== erasedAtStart) return;
			const current = await readOfflineMapIndex(connection);
			let changed = false;
			const updated = current.map((entry) => {
				if (isValidOfflineByteSize(entry.byteSize)) return entry;
				const size = discoveredSizes.get(entry.detail.territoryId);
				if (!isValidOfflineByteSize(size)) return entry;
				changed = true;
				return { ...entry, byteSize: size };
			});
			if (changed) {
				await writeOfflineMapIndex(connection, updated, erasedAtStart).catch(() => {});
			}
		}).catch(() => {});
	}

	async function offlineStorageStats(connection = null) {
		const raw = await readOfflineStatsRecords().catch(() => null);
		if (!raw) return { snapshotBytes: 0, mapBytes: 0, mapCount: 0 };
		let snapshotBytes = 0;
		for (const record of raw.snapshotRecords) {
			if (record && typeof record.byteSize === "number") snapshotBytes += record.byteSize;
		}
		const indexRecord = raw.indexRecord;
		if (!indexRecord) return { snapshotBytes, mapBytes: 0, mapCount: 0 };
		let indexBytes = typeof indexRecord.byteSize === "number" ? indexRecord.byteSize : 0;
		if (!readKeepOfflineCopy()) return { snapshotBytes, mapBytes: indexBytes, mapCount: 0 };
		const activeConn = connection || await usableConnection().catch(() => null);
		if (!activeConn || !(activeConn.storageKey instanceof CryptoKey) || !activeConn.deviceId) {
			return { snapshotBytes, mapBytes: indexBytes, mapCount: 0 };
		}
		const erasedAtStart = offlineMapsErased;
		let parsed = null;
		try {
			parsed = await parseOfflineMapIndexRecord(activeConn, indexRecord);
		} catch {
			parsed = null;
		}
		let fresh = parsed ? parsed.fresh : [];
		if (!parsed || fresh.length !== parsed.cards.length) {
			// Read again in its turn, which deletes what is too old or cannot be read. The list above was
			// read before the connection: after a new pairing it can be the old one's, and the maps saved
			// since then must stay.
			const cleaned = await inOfflineMapTurn(async () => {
				const currentFresh = await readOfflineMapIndex(activeConn);
				const refreshedIndex = currentFresh.length > 0
					? await readOfflineRecord(offlineMapStore, "index").catch(() => null)
					: null;
				return {
					cards: currentFresh,
					indexBytes: refreshedIndex && typeof refreshedIndex.byteSize === "number" ? refreshedIndex.byteSize : 0,
				};
			}).catch(() => ({ cards: [], indexBytes: 0 }));
			fresh = cleaned.cards;
			indexBytes = cleaned.indexBytes;
		}
		let mapBytes = indexBytes;
		const mapCount = fresh.length;
		const missingIds = [];
		for (const entry of fresh) {
			if (isValidOfflineByteSize(entry.byteSize)) {
				mapBytes += entry.byteSize;
			} else {
				missingIds.push(entry.detail.territoryId);
			}
		}
		if (missingIds.length > 0) {
			const discoveredSizes = await readOfflineMapByteSizes(missingIds).catch(() => new Map());
			for (const byteSize of discoveredSizes.values()) mapBytes += byteSize;
			backfillOfflineMapByteSizes(activeConn, discoveredSizes, erasedAtStart);
		}
		return { snapshotBytes, mapBytes, mapCount };
	}

	function validStoredEnrollmentJournal(record, now) {
		return (
			validEnrollmentJournal(
				record,
				connectionSchema,
				window.location.origin,
				now,
				enrollmentLeaseMilliseconds
			) &&
			record.privateKey instanceof CryptoKey &&
			record.storageKey instanceof CryptoKey
		);
	}

	async function claimEnrollment(owner, provisional) {
		return runStoreWrite("The secure enrollment journal could not be saved.", (store, setResult) => {
			setResult({ kind: "blocked" });
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				const current = request.result;
				const now = Date.now();
				const decision = enrollmentClaimDecision(
					current,
					now,
					connectionSchema,
					window.location.origin,
					enrollmentLeaseMilliseconds
				);
				if (
					decision === "busy" &&
					!validStoredEnrollmentJournal(current, now)
				) {
					setResult({ kind: "blocked" });
					return;
				}
				if (decision !== "claim") {
					setResult({ kind: decision });
					return;
				}
				if (current != null) {
					// An expired enrollment may already have reached
					// WordPress. Replace its key-bearing journal with a
					// key-free barrier; never overwrite it with a new code.
					store.put(recoveryRecord("pairing"), connectionKey);
					setResult({ kind: "recovery" });
					return;
				}
				store.put(provisional, connectionKey);
				setResult({ kind: "claimed" });
			};
		});
	}

	async function settleEnrollmentClaim(owner, replacement = null) {
		return runStoreWrite("The secure enrollment journal could not be updated.", (store, setResult) => {
			setResult(false);
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				const current = request.result;
				if (!ownsEnrollmentJournal(current, connectionSchema, owner, window.location.origin)) return;
				if (replacement) {
					store.put(replacement, connectionKey);
				} else {
					store.delete(connectionKey);
				}
				setResult(true);
			};
		});
	}

	async function createVerifiedKeyMaterial(owner) {
		if (!window.crypto?.subtle || !window.indexedDB) {
			throw new Error("This browser cannot protect a participant connection.");
		}
		const signingKeys = await crypto.subtle.generateKey(
			{ name: "ECDSA", namedCurve: "P-256" },
			false,
			["sign", "verify"]
		);
		const storageKey = await crypto.subtle.generateKey(
			{ name: "AES-GCM", length: 256 },
			false,
			["encrypt", "decrypt"]
		);
		const publicKey = new Uint8Array(await crypto.subtle.exportKey("spki", signingKeys.publicKey));
		const probe = encoder.encode("clm-participant-web-key-probe-v1");
		const iv = crypto.getRandomValues(new Uint8Array(12));
		let claimed = false;
		try {
			const enrollmentStartedAtMillis = Date.now();
			const provisional = {
				schema: connectionSchema,
				state: "provisional",
				origin: window.location.origin,
				deviceId: "",
				privateKey: signingKeys.privateKey,
				storageKey,
				publicKeySpki: encodeBase64(publicKey),
				sessionEnvelope: null,
				sessionVersion: 0,
				refreshStartedAt: null,
				refreshOwner: null,
				refreshLeaseUntil: 0,
				connectionOwner: null,
				enrollmentStartedAt: new Date(enrollmentStartedAtMillis).toISOString(),
				enrollmentOwner: owner,
				enrollmentLeaseUntil:
					enrollmentStartedAtMillis + enrollmentLeaseMilliseconds,
			};
			const claim = await claimEnrollment(owner, provisional);
			if (claim.kind === "connected") {
				throw new Error("This web app is already connected. Refresh it or disconnect it before pairing again.");
			}
			if (claim.kind === "busy") {
				throw new Error("Another copy of this web app is connecting. Close it and try again.");
			}
			if (claim.kind !== "claimed") {
				throw new Error("The saved connection is damaged. Remove this web app from the Home Screen, then install it again.");
			}
			claimed = true;
			const reloaded = await readConnection();
			if (
				!ownsEnrollmentJournal(reloaded, connectionSchema, owner, window.location.origin) ||
				!(reloaded.privateKey instanceof CryptoKey) ||
				!(reloaded.storageKey instanceof CryptoKey)
			) {
				throw new Error("This Home Screen app could not preserve its security keys.");
			}
			const signature = await crypto.subtle.sign(
				{ name: "ECDSA", hash: "SHA-256" },
				reloaded.privateKey,
				probe
			);
			if (new Uint8Array(signature).length !== 64) {
				throw new Error("The browser returned an unsupported signature format.");
			}
			const encrypted = await crypto.subtle.encrypt({ name: "AES-GCM", iv }, reloaded.storageKey, probe);
			const decrypted = await crypto.subtle.decrypt({ name: "AES-GCM", iv }, reloaded.storageKey, encrypted);
			if (decoder.decode(decrypted) !== decoder.decode(probe)) {
				throw new Error("The secure-storage check failed.");
			}
			return reloaded;
		} catch (error) {
			if (claimed) await settleEnrollmentClaim(owner).catch(() => {});
			throw error;
		} finally {
			probe.fill(0);
			iv.fill(0);
			publicKey.fill(0);
		}
	}

	async function responseJson(response, expectedStatus = null) {
		const payload = await response.json().catch(() => ({}));
		if (!response.ok) {
			const serverMessage = typeof payload.message === "string" ? payload.message : "";
			const error = new Error(participantWebErrorMessage(response.status, serverMessage));
			error.status = response.status;
			error.code = typeof payload.code === "string" ? payload.code : "";
			error.serverMessage = serverMessage;
			throw error;
		}
		if (expectedStatus !== null && response.status !== expectedStatus) {
			const error = new Error(
				`WordPress returned HTTP ${response.status} instead of HTTP ${expectedStatus}.`
			);
			error.status = response.status;
			error.code = "local_unexpected_success_status";
			throw error;
		}
		return withoutInvisibleMarks(payload);
	}

	async function pair(pairingCode) {
		const owner = encodeBase64url(crypto.getRandomValues(new Uint8Array(18)));
		const keys = await createVerifiedKeyMaterial(owner);
		let session = null;
		let pairingRequestDispatched = false;
		let pairingResponseStatus = null;
		let remoteCleanupConfirmed = false;
		const controller = new AbortController();
		const timeout = window.setTimeout(
			() => controller.abort(),
			enrollmentRequestTimeoutMilliseconds
		);
		try {
			const pairUrl = apiUrl("pair");
			const baseOptions = {
				method: "POST",
				headers: { "Content-Type": "application/json" },
				credentials: "omit",
				cache: "no-store",
				redirect: "error",
				referrerPolicy: "no-referrer",
				signal: controller.signal,
			};
			const pairBodies = [
				participantPairRequestBody(
					pairingCode,
					keys.publicKeySpki,
					root.dataset.appVersion
				),
				{
					pairingCode,
					pairingVersion: 2,
					mode: "admin",
					publicKey: keys.publicKeySpki,
					deviceName: "Administrator web app",
					platform: "web",
					appVersion: String(root.dataset.appVersion || "unknown").slice(0, 40),
				},
			];
			let retriedAsAdmin = false;
			for (const pairBody of pairBodies) {
				try {
					pairingRequestDispatched = true;
					const response = await fetchResendingEdgeRefusals(pairUrl, {
						...baseOptions,
						body: JSON.stringify(pairBody),
					});
					pairingResponseStatus = response.status;
					session = validateSession(await responseJson(response, 201));
					break;
				} catch (error) {
					// An administrator code is rejected for the participant
					// mode without consuming the grant, so retry once as admin
					// before treating the code as invalid.
					if (retriedAsAdmin || error?.status !== 401 || error?.code !== "clm_invalid_pairing") {
						throw error;
					}
					retriedAsAdmin = true;
				}
			}
			const stored = {
				...keys,
				state: "connected",
				deviceId: session.deviceId,
				sessionEnvelope: await encryptSession(keys.storageKey, session),
				sessionVersion: 1,
				refreshStartedAt: null,
				refreshOwner: null,
				refreshLeaseUntil: 0,
				connectionOwner: owner,
				enrollmentStartedAt: null,
				enrollmentOwner: null,
				enrollmentLeaseUntil: 0,
			};
			if (!await settleEnrollmentClaim(owner, stored)) {
				throw new Error("The connection changed while this device was pairing.");
			}
			const verified = await readConnection();
			if (
				!ownsConnectedRecord(
					verified,
					connectionSchema,
					owner,
					window.location.origin,
					session.deviceId
				)
			) {
				throw new Error("The paired connection could not be verified after saving.");
			}
			validateSession(await decryptSession(verified), session.deviceId);
			return verified;
		} catch (error) {
			const definiteClientRejection = isDefinitivePairingRejection(
				pairingResponseStatus,
				error?.code
			);
			if (!pairingRequestDispatched || definiteClientRejection) {
				await settleEnrollmentClaim(owner).catch(() => {});
				throw error;
			}

			const recovery = recoveryRecord("pairing");
			let recoverySaved = false;
			try {
				recoverySaved = await replaceOwnedPairingWithRecovery(
					owner,
					session?.deviceId || "",
					recovery
				);
			} catch {
				recoverySaved = false;
			}
			if (!recoverySaved) {
				throw new Error("The pairing result is uncertain and its recovery warning could not be saved. Close this web app without trying another code, then ask an administrator to check or revoke connected devices in WordPress.");
			}

			if (session) {
				const cleanupController = new AbortController();
				const cleanupTimeout = window.setTimeout(
					() => cleanupController.abort(),
					enrollmentCleanupTimeoutMilliseconds
				);
				try {
					const cleanupResponse = await signedFetch(
						"POST",
						"disconnect",
						{},
						null,
						keys,
						session,
						false,
						cleanupController.signal
					);
					validateDisconnectConfirmation(await responseJson(cleanupResponse, 200));
					remoteCleanupConfirmed = true;
				} catch {
					// The administrator can revoke a server record after a
					// connection result becomes uncertain.
				} finally {
					window.clearTimeout(cleanupTimeout);
				}
			}
			if (remoteCleanupConfirmed) {
				const recoveryCleared = await deleteConnectionRecoveryCandidate(recovery)
					.catch(() => false);
				if (!recoveryCleared) {
					throw new Error("WordPress disconnected the attempted device, but the local recovery warning could not be cleared. Use Reset below before pairing again.");
				}
				throw error;
			}
			if (error?.name === "AbortError") {
				throw new Error("The secure connection timed out, so WordPress may still have an active device from this attempt. Ask the administrator to check or revoke connected devices before creating a new code.");
			}
			if (pairingRequestDispatched) {
				throw new Error("The server may still have an active device from this connection attempt. Ask the administrator to check or revoke connected devices before creating a new code.");
			}
			throw error;
		} finally {
			window.clearTimeout(timeout);
		}
	}

	async function sha256Hex(bytes) {
		return bytesToHex(new Uint8Array(await crypto.subtle.digest("SHA-256", bytes)));
	}

	async function signedFetch(method, route, query, body, record, session, refreshCredential = false, signal = undefined, timeoutMs = 0) {
		const bodyText = body === null ? "" : canonicalJson(body);
		const bodyBytes = encoder.encode(bodyText);
		const timestamp = String(Math.floor(Date.now() / 1000));
		const nonce = encodeBase64url(crypto.getRandomValues(new Uint8Array(18)));
		const token = refreshCredential ? session.refreshToken : session.accessToken;
		const canonical = [
			"CLM-MOBILE-V1",
			method.toUpperCase(),
			`/clm-mobile/v1/${route.replace(/^\/+/, "")}`,
			canonicalJson(query),
			await sha256Hex(bodyBytes),
			timestamp,
			nonce,
			await sha256Hex(encoder.encode(token)),
		].join("\n");
		const rawSignature = new Uint8Array(
			await crypto.subtle.sign(
				{ name: "ECDSA", hash: "SHA-256" },
				record.privateKey,
				encoder.encode(canonical)
			)
		);
		const signature = rawP256SignatureToDer(rawSignature);
		rawSignature.fill(0);
		const headers = {
			"Authorization": `Bearer ${token}`,
			"X-CLM-Device-ID": session.deviceId,
			"X-CLM-Timestamp": timestamp,
			"X-CLM-Nonce": nonce,
			"X-CLM-Signature": encodeBase64url(signature),
		};
		const appVersion = String(root.dataset?.appVersion || "").trim();
		if (appVersion) headers["X-CLM-App-Version"] = appVersion;
		if (body !== null) headers["Content-Type"] = "application/json";
		try {
			return await fetchResendingEdgeRefusals(apiUrl(route, query), {
				method,
				headers,
				body: body === null ? undefined : bodyText,
				credentials: "omit",
				cache: "no-store",
				redirect: "error",
				referrerPolicy: "no-referrer",
				signal,
			}, timeoutMs);
		} finally {
			bodyBytes.fill(0);
			signature.fill(0);
		}
	}

	/**
	 * Fetch, and send again a request the hosting provider refused.
	 *
	 * WordPress.com answers 429 itself (an HTML page) when one network address
	 * has about ten requests in progress, which happens when many phones share
	 * the Kingdom Hall Wi-Fi. That refusal comes before WordPress runs, so the
	 * signed request was never seen and can be sent again as it is. The plugin's
	 * own 429 is JSON and is final.
	 */
	async function fetchResendingEdgeRefusals(url, options, timeoutMs = 0) {
		for (let attempt = 0; ; attempt += 1) {
			let response;
			try {
				// A read with a saved copy behind it gives up on a silent network (timeoutMs).
				response = timeoutMs > 0 ? await fetchWithTimeout(url, options, timeoutMs) : await fetch(url, options);
			} catch (error) {
				// fetch() fails with a TypeError when nothing answered ("Failed to fetch", Safari's
				// "Load failed"). Say what that means, in the words of the administrator app; it
				// stays a TypeError, so that every check for a missing connection still sees one.
				if (!(error instanceof TypeError)) throw error;
				throw Object.assign(new TypeError(UNREACHABLE_MESSAGE), { code: "local_network_unavailable", cause: error });
			}
			const json = (response.headers.get("content-type") || "").includes("json");
			if (response.status !== 429 || json || attempt >= edgeRefusalResends) return response;
			try {
				await response.body?.cancel();
			} catch {
				// The refusal page is not needed.
			}
			// A random pause, so phones that collided do not collide again.
			await sleep(500 + Math.floor(Math.random() * 2000));
		}
	}

	function sleep(milliseconds) {
		return new Promise((resolve) => window.setTimeout(resolve, milliseconds));
	}

	function validRefreshJournal(record) {
		const parsedStartedAt = typeof record.refreshStartedAt === "string"
			? Date.parse(record.refreshStartedAt)
			: Number.NaN;
		return Boolean(
			Number.isFinite(parsedStartedAt) &&
			new Date(parsedStartedAt).toISOString() === record.refreshStartedAt &&
			typeof record.refreshOwner === "string" &&
			/^[A-Za-z0-9_-]{24}$/.test(record.refreshOwner) &&
			Number.isFinite(record.refreshLeaseUntil) &&
			record.refreshLeaseUntil > 0 &&
			record.refreshLeaseUntil >= parsedStartedAt &&
			record.refreshLeaseUntil <= parsedStartedAt + refreshLeaseMilliseconds
		);
	}

	/**
	 * Whether that refresh may still be under way. One that ends later than any refresh begun now
	 * would was begun before this device's clock was put back: it is tried again, as one that was
	 * left behind.
	 */
	function refreshMayBeUnderWay(record, now) {
		return record.refreshLeaseUntil > now && record.refreshLeaseUntil <= now + refreshLeaseMilliseconds;
	}

	async function claimRefresh(expectedVersion, owner, expectedDeviceId) {
		return runStoreWrite("The refresh safety journal could not be saved.", (store, setResult) => {
			setResult({ kind: "missing" });
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				const record = request.result;
				const now = Date.now();
				if (!record) return;
				if (validRecoveryRecord(record)) {
					// Another tab, or a request this shell did not make, ended the connection.
					setResult({ kind: "ended", record });
					return;
				}
				if (record.deviceId !== expectedDeviceId) {
					setResult({ kind: "changed" });
					return;
				}
				if (record.sessionVersion !== expectedVersion) {
					setResult({ kind: "updated", record });
					return;
				}
				if (record.refreshStartedAt) {
					if (!validRefreshJournal(record)) {
						setResult({ kind: "uncertain", record });
						return;
					}
					setResult(refreshMayBeUnderWay(record, now)
						? { kind: "busy" }
						: { kind: "stale", record });
					return;
				}
				const updated = {
					...record,
					refreshStartedAt: new Date(now).toISOString(),
					refreshOwner: owner,
					refreshLeaseUntil: now + refreshLeaseMilliseconds,
				};
				store.put(updated, connectionKey);
				setResult({ kind: "claimed", record: updated });
			};
		});
	}

	async function settleRefreshClaim(expectedVersion, owner, deviceId, replacement = null) {
		return runStoreWrite("The refresh safety journal could not be updated.", (store, setResult) => {
			setResult(false);
			const request = store.get(connectionKey);
			request.onsuccess = () => {
				const current = request.result;
				if (!ownsRefreshJournal(current, expectedVersion, owner, deviceId)) return;
				if (replacement) {
					store.put(replacement, connectionKey);
				} else {
					store.delete(connectionKey);
				}
				setResult(true);
			};
		});
	}

	// A refresh whose page closed, or whose answer never arrived, never stored
	// the new credentials, so this copy still holds the refresh credential it
	// was made with. WordPress accepts that credential once more while the
	// login it issued is unused, so clear the journal and try again with it.
	async function releaseStaleRefreshJournal(record) {
		return settleRefreshClaim(
			record.sessionVersion,
			record.refreshOwner,
			record.deviceId,
			withoutRefreshJournal(record)
		);
	}

	const connectionEndedMessage = "WordPress no longer accepts this device: it was probably disconnected in WordPress, or your access changed. Use Reset below, then use a new one-time code. An administrator makes one under Mobile App in WordPress, and can disconnect this device there if it is still listed.";

	/** What each recovery warning says, with Reset shown below it. */
	const recoveryMessages = Object.freeze({
		pairing: "A connection attempt may have reached WordPress. Ask an administrator to check or revoke connected devices, then use Reset below before entering a new code.",
		refresh: "A secure connection refresh was interrupted. Ask an administrator to revoke the old device in WordPress, then use Reset below before requesting a new code.",
		ended: connectionEndedMessage,
		disconnect: "This device erased its local connection, but WordPress may still list it. Ask an administrator to revoke this device in WordPress, then use Reset below.",
	});

	/**
	 * The saved connection was replaced by a recovery warning: nothing on this
	 * device can use it any more. Status 401 makes every screen treat it as a
	 * lost connection (clear what is saved) and never as being offline.
	 */
	function connectionEndedError(text) {
		const error = new Error(text);
		error.status = 401;
		error.code = "local_connection_ended";
		error.connectionEnded = true;
		return error;
	}

	/** No saved connection at all (it was reset or disconnected, perhaps in another tab). */
	function notPairedError() {
		const error = new Error("This web app needs to be paired.");
		error.code = "local_not_paired";
		return error;
	}

	function retainedRefreshMessage(error, unanswered, clockWrong) {
		if (clockWrong) {
			return "The date and time of this device look wrong, so WordPress refused the request. Switch on automatic date and time in the settings of this device, then try again.";
		}
		if (error?.code === "clm_mobile_refresh_not_rotated") {
			return "The congregation server could not refresh this device's secure connection right now. Wait a moment, then try again.";
		}
		if (error?.status === 429) {
			return "Too many secure requests were made. Wait a few minutes, then try again.";
		}
		if (unanswered) {
			return "The secure connection could not be refreshed because the congregation server did not answer. Check your internet connection, then try again.";
		}
		// WordPress failed, or something in front of it answered. "Did not answer" also makes
		// shouldFallbackToOffline() show the saved copy, as when nothing answers at all.
		return "The congregation server did not answer as expected, so this device could not refresh the secure connection right now. Wait a moment, then try again.";
	}

	async function refreshWithJournal(expectedVersion, expectedDeviceId) {
		const owner = encodeBase64url(crypto.getRandomValues(new Uint8Array(18)));
		for (let attempt = 0; attempt < refreshWaitAttempts; attempt += 1) {
			const claim = await claimRefresh(expectedVersion, owner, expectedDeviceId);
			if (claim.kind === "updated") return claim.record;
			if (claim.kind === "ended") {
				throw connectionEndedError(recoveryMessages[claim.record.recoveryReason] || connectionEndedMessage);
			}
			if (claim.kind === "changed") {
				throw new Error("The connection changed while it was refreshing.");
			}
			if (claim.kind === "busy") {
				await sleep(250);
				continue;
			}
			if (claim.kind === "stale") {
				await releaseStaleRefreshJournal(claim.record);
				continue;
			}
			if (claim.kind === "uncertain") {
				const recovery = recoveryRecord("refresh");
				const recoverySaved = await settleRefreshClaim(
					claim.record.sessionVersion,
					claim.record.refreshOwner,
					claim.record.deviceId,
					recovery
				);
				if (!recoverySaved) {
					throw new Error("The interrupted refresh warning could not be saved. Close this web app without reconnecting; the original refresh journal was kept.");
				}
				throw connectionEndedError("A connection refresh was interrupted. Ask an administrator to revoke the old device in WordPress before requesting a new pairing code.");
			}
			if (claim.kind === "missing") {
				const recoverySaved = await createRecoveryIfMissing(
					recoveryRecord("refresh")
				);
				if (!recoverySaved) {
					throw new Error("The connection changed while it was refreshing.");
				}
				throw connectionEndedError("A connection refresh was interrupted. Ask an administrator to revoke the old device in WordPress before requesting a new pairing code.");
			}
			const record = claim.record;
			const session = await decryptSession(record);
			const controller = new AbortController();
			const timeout = window.setTimeout(
				() => controller.abort(),
				refreshRequestTimeoutMilliseconds
			);
			let answered = false;
			let answerDate = null;
			const signedAt = Date.now();
			try {
				const response = await signedFetch(
					"POST",
					"token/refresh",
					{},
					null,
					record,
					session,
					true,
					controller.signal
				);
				answered = true;
				answerDate = response.headers.get("date");
				const refreshed = validateRotatedSession(
					session,
					validateSession(await responseJson(response, 200), session.deviceId)
				);
				const updated = {
					...record,
					sessionEnvelope: await encryptSession(record.storageKey, refreshed),
					sessionVersion: expectedVersion + 1,
					refreshStartedAt: null,
					refreshOwner: null,
					refreshLeaseUntil: 0,
				};
				const committed = await settleRefreshClaim(
					expectedVersion,
					owner,
					session.deviceId,
					updated
				);
				if (!committed) {
					throw new Error("The connection changed while it was refreshing.");
				}
				return updated;
			} catch (error) {
				// WordPress's own refusal (not a 401 from something in front of it): the
				// credential was not rotated, and the device was most likely disconnected.
				const refused = answered && error?.status === 401 && error?.code === "clm_mobile_auth_failed";
				// Unless its clock is wrong, or was when this was signed: a device that starts with a
				// wrong clock corrects it as it goes online.
				const clockWrong = refused && clockDisagreesWithSite(answerDate, [signedAt, Date.now()]);
				const settlement = await settleRefreshFailure({
					record,
					status: error?.status,
					code: error?.code,
					unanswered: !answered,
					clockWrong,
					expectedVersion,
					owner,
					deviceId: session.deviceId,
					settleClaim: settleRefreshClaim,
					uncertainReplacement: recoveryRecord("ended"),
				});
				if (settlement.retainConnection) {
					if (!settlement.settled) {
						throw new Error("The connection changed while it was refreshing.");
					}
					throw new Error(retainedRefreshMessage(error, !answered, clockWrong));
				}
				if (!settlement.settled) {
					throw new Error("WordPress refused this device, but the warning about it could not be saved. Close this web app and open it again.");
				}
				throw connectionEndedError(connectionEndedMessage);
			} finally {
				window.clearTimeout(timeout);
			}
		}
		throw new Error("Another copy of this web app is still refreshing. Close it and try again.");
	}

	async function refreshSession(expectedVersion, expectedDeviceId) {
		if (refreshInThisPage) return refreshInThisPage;
		const operation = () => refreshWithJournal(expectedVersion, expectedDeviceId);
		refreshInThisPage = navigator.locks?.request
			? navigator.locks.request("clm-participant-web-refresh-v1", { mode: "exclusive" }, operation)
			: operation();
		try {
			return await refreshInThisPage;
		} finally {
			refreshInThisPage = null;
		}
	}

	async function usableConnection() {
		for (let attempt = 0; attempt < refreshWaitAttempts; attempt += 1) {
			const record = await readConnection();
			if (!record || record.state !== "connected") return null;
			if (!record.refreshStartedAt) {
				await decryptSession(record);
				return record;
			}
			if (!validRefreshJournal(record)) {
				const recovery = recoveryRecord("refresh");
				if (!await replaceConnectedWithRecovery(record, recovery)) {
					throw new Error("The saved connection changed while its damaged refresh journal was being quarantined.");
				}
				throw connectionEndedError("A connection refresh was interrupted. Ask an administrator to revoke the old device in WordPress before requesting a new pairing code.");
			}
			if (!refreshMayBeUnderWay(record, Date.now())) {
				await releaseStaleRefreshJournal(record);
				continue;
			}
			await sleep(250);
		}
		throw new Error("Another copy of this web app is still refreshing. Close it and try again.");
	}

	async function readUnusableConnectionRecord() {
		const record = await readConnection();
		if (!record) return null;
		if (typeof record !== "object" || Array.isArray(record)) return record;
		if (validRecoveryRecord(record)) return record;
		const now = Date.now();
		if (record.state === "provisional") {
			if (
				validStoredEnrollmentJournal(record, now) &&
				record.enrollmentLeaseUntil > now
			) return null;
			const recovery = recoveryRecord("pairing");
			const replaced = await replaceOwnedPairingWithRecovery(
				record.enrollmentOwner,
				"",
				recovery
			).catch(() => false);
			return replaced ? recovery : record;
		}
		if (record.state !== "connected") return record;
		const activeRefresh = (
			record.refreshStartedAt &&
			validRefreshJournal(record) &&
			refreshMayBeUnderWay(record, now)
		);
		if (activeRefresh) return null;
		if (record.refreshStartedAt && validRefreshJournal(record)) {
			// An expired refresh is tried again with the same credential.
			await releaseStaleRefreshJournal(record).catch(() => false);
		} else if (record.refreshStartedAt) {
			const recovery = recoveryRecord("refresh");
			const replaced = await replaceConnectedWithRecovery(record, recovery)
				.catch(() => false);
			return replaced ? recovery : record;
		}
		try {
			await decryptSession(record);
			return null;
		} catch {
			return record;
		}
	}

	async function authenticatedResponse(method, route, query = {}, body = null, expectedDeviceId = null, timeoutMs = 0) {
		let record = await usableConnection();
		if (!record) throw notPairedError();
		const intendedDeviceId = expectedDeviceId || record.deviceId;
		if (record.deviceId !== intendedDeviceId) {
			throw new Error("The connection changed before the request could be sent.");
		}
		let session = await decryptSession(record);
		let response = await signedFetch(method, route, query, body, record, session, false, undefined, timeoutMs);
		if (response.status === 401) {
			record = await refreshSession(record.sessionVersion, intendedDeviceId);
			if (record.deviceId !== intendedDeviceId) {
				throw new Error("The connection changed while it was refreshing.");
			}
			session = await decryptSession(record);
			response = await signedFetch(method, route, query, body, record, session, false, undefined, timeoutMs);
		}
		return response;
	}

	async function authenticatedJson(method, route, query = {}, body = null, expectedDeviceId = null, timeoutMs = 0) {
		return responseJson(await authenticatedResponse(method, route, query, body, expectedDeviceId, timeoutMs));
	}

	/** A signed GET of a file (the S-12 map or the S-13 PDF), kept in memory only. */
	async function authenticatedFile(route, query, mediaType, maximum, expectedDeviceId, timeoutMs = 0) {
		const response = await authenticatedResponse("GET", route, query, null, expectedDeviceId, timeoutMs);
		// An error answer is JSON with the server's reason; responseJson throws it.
		if (!response.ok) await responseJson(response);
		const type = (response.headers.get("content-type") || "").split(";")[0].trim().toLowerCase();
		if (type !== mediaType) throw new Error("WordPress sent a different kind of file.");
		const bytes = new Uint8Array(await response.arrayBuffer());
		if (bytes.length > maximum) {
			bytes.fill(0);
			throw new Error("The file from WordPress is too large.");
		}
		return { bytes, disposition: response.headers.get("content-disposition") || "" };
	}

	function element(tag, className = "", text = "") {
		const node = document.createElement(tag);
		if (className) node.className = className;
		if (text) node.textContent = text;
		return node;
	}

	function labeledControl(labelText, control) {
		const wrap = element("label", "clm-app-field");
		wrap.append(element("span", "", labelText), control);
		return wrap;
	}

	// Everything on screen came from the signed-in participant; remove it all
	// (including other people's reports) whenever the connection ends or fails.
	// keepGroupReports (a refresh that failed while the connection lasts) keeps the
	// group's card and what he typed in memory, hidden until a refresh succeeds.
	function clearPrivateViews({ keepGroupReports = false } = {}) {
		assignmentsRefreshGeneration += 1;
		lastSyncedText = "";
		currentOverview = null;
		notificationOfferController?.reset();
		currentInbox = null;
		inboxLoadError = "";
		inboxFetch = null;
		inboxLoadedAt = 0;
		inboxGeneration += 1;
		updateInboxBadge();
		currentMessages = [];
		messagesKnown = false;
		messagesFailed = false;
		messagesAnswer = null;
		// As with the group's reports: what an elder typed outlives a refresh that failed, unseen.
		if (keepGroupReports) noticeProposals.take(null);
		else {
			noticeProposals.clear();
			noticePreviews.clear();
		}
		currentReports = null;
		reportReads += 1;
		reportsFetch = null;
		// The saved ones stay for the connection they belong to (see forgetOverviewMarks).
		overviewMarks = emptyOverviewMarks(null);
		topNoticeCards.leave();
		currentNextTalk = null;
		currentFieldServiceMeetings = [];
		currentWitnessingShifts = [];
		currentShepherdingVisits = [];
		currentGroupVisits = [];
		currentSpecialEvents = [];
		currentSelfService = null;
		selfServiceGeneration += 1;
		outlineSuggestionFlags = { enabled: false, approved: false };
		outlineBoxes = [];
		outlinesRead += 1;
		pioneerHoursStatus = "";
		pioneerHoursRead = null;
		remindersOn = null;
		remindersRead = null;
		closeParticipantDialog({ restoreFocus: false });
		currentHallDuties = null;
		hallControls = [];
		hallRotaShare.reset();
		currentProfile = null;
		currentSchedule = null;
		scheduleSavedAt = null;
		scheduleSavedParticipantId = null;
		scheduleWeek = null;
		scheduleAllDates = false;
		offlineSnapshotSavedAt = null;
		offlineTerritoriesSavedAt = null;
		offlineTerritoryMaps = [];
		offlineTerritorySaving = false;
		offlineTerritoryProgress = "";
		forgetTerritoryLists();
		territoriesDrawn = NO_TERRITORY_LISTS;
		closeTerritoryCard();
		cardRequestsRead = "";
		currentShepherdingBundle = null;
		shepherdingFilter = "upcoming";
		forgetShepherdingOverview();
		shepherdingGeneration += 1;
		s13Share.reset();
		if (keepGroupReports) holdGroupReports();
		else {
			forgetGroupReports();
			forgetAttendance();
		}
		closeOwnSection();
		reportViewNodes = [];
		reportViewPeople = [];
		reportViewMonths = new Map();
		reportLoadError = "";
		reportLoading = false;
		reportRetryButton = null;
		reportSelfPioneerStatus = null;
		if (keepGroupReports) holdMaintenanceView();
		else endMaintenanceView();
		syncParticipantNav();
		refreshShownSettings = () => {};
		for (const content of [overviewContent, scheduleContent, scheduleAnnouncer, settingsContent, reportContent, territoriesContent]) {
			if (content instanceof HTMLElement) content.replaceChildren();
		}
		if (inboxContent instanceof HTMLElement) inboxContent.replaceChildren();
		if (noticesContent instanceof HTMLElement) noticesContent.replaceChildren();
		if (hallCleaningContent instanceof HTMLElement) hallCleaningContent.replaceChildren();
		if (outlinesContent instanceof HTMLElement) outlinesContent.replaceChildren();
		if (shepherdingContent instanceof HTMLElement) shepherdingContent.replaceChildren();
		if (moreContent instanceof HTMLElement) moreContent.replaceChildren();
		showView("overview");
	}

	function formatInboxTimestamp(iso) {
		try {
			return new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(new Date(iso));
		} catch {
			return iso;
		}
	}

	function updateInboxBadge() {
		const count = currentInbox?.unreadCount ?? 0;
		// The badge is hidden from VoiceOver: the button's label says what its number means.
		const inboxNav = viewButtons.find((button) => button.dataset?.clmView === "inbox");
		inboxNav?.setAttribute("aria-label", inboxButtonLabel(count));
		if (!(inboxBadge instanceof HTMLElement)) return;
		const text = formatInboxBadge(count);
		inboxBadge.textContent = text;
		inboxBadge.hidden = text === "";
	}

	/**
	 * A request whose connection has ended (another tab or WordPress ended it,
	 * or it was never there): as the Overview does, show why with Reset, and
	 * remove every private view and the saved copy. Answers whether it did, so
	 * the caller stops there. The Inbox's requests and the Schedule tab use it.
	 */
	async function endViewsIfConnectionEnded(error, fallbackMessage) {
		if (await offerConnectionRecovery()) {
			clearPrivateViews();
			return true;
		}
		if (error?.status !== 401 && error?.code !== "local_not_paired") return false;
		// The views first: that also stops a refresh still running from saving a copy again.
		clearPrivateViews();
		await clearAllOfflineData().catch(() => {});
		await forgetOverviewMarks();
		const stillConnected = Boolean(await usableConnection().catch(() => null));
		showConnectionRecovery();
		showConnectionState(stillConnected);
		setMessage(error instanceof Error ? error.message : fallbackMessage, "error", true);
		return true;
	}

	/**
	 * One GET /inbox at a time: a second caller while it is in flight waits for
	 * the same answer. Never part of the Overview's parallel reads.
	 */
	function fetchInbox(expectedDeviceId) {
		if (inboxFetch) return inboxFetch;
		const generation = inboxGeneration;
		const request = authenticatedJson("GET", "inbox", {}, null, expectedDeviceId, OFFLINE_READ_TIMEOUT_MS)
			.then((raw) => {
				const parsed = parseInbox(raw);
				// The connection ended while it loaded: nothing from it is shown.
				if (generation !== inboxGeneration) return null;
				currentInbox = parsed;
				inboxLoadError = "";
				inboxLoadedAt = Date.now();
				updateInboxBadge();
				if (activeView === "inbox") renderInbox();
				return currentInbox;
			})
			.finally(() => {
				if (inboxFetch === request) inboxFetch = null;
			});
		inboxFetch = request;
		return request;
	}

	/**
	 * Load the inbox. With maxAgeMs, a copy that arrived that recently is used
	 * as it is, so opening the tab just after a refresh sends no second GET.
	 */
	async function loadInbox({ quiet = false, maxAgeMs = 0, expectedDeviceId = null } = {}) {
		if (maxAgeMs > 0 && currentInbox && !inboxFetch && Date.now() - inboxLoadedAt < maxAgeMs) {
			return currentInbox;
		}
		const generation = inboxGeneration;
		try {
			return await fetchInbox(expectedDeviceId);
		} catch (error) {
			if (generation !== inboxGeneration) return null;
			// Also when quiet, or opened from a tab, an alert or a link: nothing of it may stay.
			if (await endViewsIfConnectionEnded(error, "Your inbox could not be loaded.")) return null;
			if (quiet) return null;
			inboxLoadError = error instanceof Error ? error.message : "Could not load your inbox.";
			if (activeView === "inbox") renderInbox();
			throw error;
		}
	}

	/**
	 * After a change that may have answered a request: WordPress then takes the notices about it
	 * that were not read out of every Inbox, this person's too. So the Inbox is read again, after
	 * any read already under way (which may be older), or its badge would go on counting them.
	 */
	async function rereadInboxWithRequests() {
		await inboxFetch?.catch(() => {});
		if (currentInbox?.items.some((item) => item.readAt === null && REQUEST_NOTICE_KINDS.has(item.kind))) {
			await loadInbox({ quiet: true });
		}
	}

	/** Null when the connection ended on the way (see endViewsIfConnectionEnded). */
	async function markInboxItemRead(id) {
		const generation = inboxGeneration;
		let updated;
		try {
			updated = parseInbox(await authenticatedJson("POST", `inbox/${encodeURIComponent(id)}/read`, {}, {}));
		} catch (error) {
			if (generation === inboxGeneration && await endViewsIfConnectionEnded(error, "The update could not be marked as read.")) return null;
			throw error;
		}
		if (generation !== inboxGeneration) return null;
		currentInbox = updated;
		inboxLoadedAt = Date.now();
		updateInboxBadge();
		if (activeView === "inbox") renderInbox();
		return updated;
	}

	/** Null when the connection ended on the way (see endViewsIfConnectionEnded). */
	async function markAllInboxItemsRead() {
		const generation = inboxGeneration;
		let updated;
		try {
			updated = parseInbox(await authenticatedJson("POST", "inbox/read-all", {}, {}));
		} catch (error) {
			if (generation === inboxGeneration && await endViewsIfConnectionEnded(error, "Inbox updates could not be marked as read.")) return null;
			throw error;
		}
		if (generation !== inboxGeneration) return null;
		currentInbox = updated;
		inboxLoadedAt = Date.now();
		updateInboxBadge();
		if (activeView === "inbox") renderInbox();
		return updated;
	}

	/**
	 * What in the Inbox has the focus before it is drawn again: a row (by its
	 * notification id), "Mark all read", or something else in it. Null when the
	 * focus is elsewhere.
	 */
	function inboxFocusBefore(container) {
		const active = typeof document !== "undefined" ? document.activeElement : null;
		if (!active || !descendantsOf(container).includes(active)) return null;
		if (active.dataset?.clmInboxId) return { id: active.dataset.clmInboxId };
		if (active.dataset?.clmInboxMarkAll) return { markAll: true };
		return { summary: true };
	}

	/**
	 * Put the focus back after the Inbox was drawn again, so VoiceOver keeps its
	 * place: the same row, or "Mark all read", or else the summary line.
	 */
	function restoreInboxFocus(container, before) {
		if (!before) return;
		const nodes = descendantsOf(container);
		const target = (before.id && nodes.find((node) => node.dataset?.clmInboxId === before.id))
			|| (before.markAll && nodes.find((node) => node.dataset?.clmInboxMarkAll && !node.disabled))
			|| nodes.find((node) => node.dataset?.clmInboxSummary);
		target?.focus({ preventScroll: true });
	}

	/** After a row or hidden-view control is activated, the new section's title takes focus. */
	function focusViewTitle() {
		if (!(participantTitle instanceof HTMLElement)) return;
		focusSectionHeading(participantTitle);
	}

	/** "Try again" on an Inbox that could not be loaded. The card it was on is gone either way. */
	async function retryInbox() {
		await loadInbox().catch(() => {});
		if (activeView !== "inbox") return;
		const again = descendantsOf(inboxContent).find((node) => node.dataset?.clmRetry);
		if (again) again.focus({ preventScroll: true });
		else focusViewTitle();
	}

	function renderInbox() {
		if (!(inboxContent instanceof HTMLElement)) return;
		const focusBefore = inboxFocusBefore(inboxContent);
		if (inboxLoadError && !currentInbox) {
			const { retryButton } = renderLoadErrorState(inboxContent, inboxLoadError, retryInbox, {
				doc: document,
				title: "Your inbox could not be loaded",
				focusAlert: false,
			});
			// Drawn again by a load that was not started from here: somebody may be on the old button.
			if (focusBefore) retryButton.focus({ preventScroll: true });
			return;
		}
		if (!currentInbox) {
			inboxContent.replaceChildren(element("p", "clm-empty-state", "Loading inbox\u2026"));
			return;
		}
		const toolbar = element("div", "clm-inbox-toolbar");
		const unreadCount = currentInbox.unreadCount || 0;
		const summaryText = unreadCount === 0
			? "All caught up"
			: unreadCount === 1
				? "1 unread update"
				: `${unreadCount} unread updates`;
		const summary = element("p", "clm-inbox-summary", summaryText);
		// Takes the focus when the row or button that had it is gone.
		summary.setAttribute("tabindex", "-1");
		summary.dataset.clmInboxSummary = "1";
		toolbar.append(summary);
		if (unreadCount > 0) {
			const markAllBtn = actionButton("Mark all read", () => {
				setBusy(true);
				markAllInboxItemsRead()
					.then((updated) => {
						if (updated) setMessage("All inbox updates marked as read.", "success");
					})
					.catch((error) => setMessage(error.message, "error", true))
					.finally(() => setBusy(false));
			}, "clm-button");
			markAllBtn.dataset.clmInboxMarkAll = "1";
			toolbar.append(markAllBtn);
		}
		if (currentInbox.items.length === 0) {
			inboxContent.replaceChildren(toolbar, element("p", "clm-empty-state", "No notifications yet."));
			restoreInboxFocus(inboxContent, focusBefore);
			return;
		}
		const list = element("div", "clm-inbox-list");
		for (const item of currentInbox.items) {
			const unread = item.readAt === null;
			const rowBtn = element("button", unread ? "clm-inbox-item clm-inbox-item--unread" : "clm-inbox-item");
			rowBtn.type = "button";
			rowBtn.dataset.clmInboxId = item.id;
			const top = element("div", "clm-inbox-item-top");
			top.append(
				element("span", "clm-inbox-category", inboxCategoryLabel(item.category)),
				element("span", "clm-inbox-time", formatInboxTimestamp(item.createdAt))
			);
			rowBtn.append(
				top,
				element("p", "clm-inbox-title", item.title),
				element("p", "clm-inbox-body", item.body)
			);
			rowBtn.addEventListener("click", () => {
				const markRead = () => {
					if (!unread) return;
					// Answered or withdrawn since the Inbox was read, so it is gone: read the Inbox again.
					markInboxItemRead(item.id).catch((error) => {
						if (error?.status === 404) loadInbox({ quiet: true }).catch(() => {});
					});
				};
				if (item.kind === "territory_request") {
					openCardRequests(markRead).catch((error) => setMessage(errorText(error, CARD_REQUESTS_NOT_LOADED), "error", true));
					return;
				}
				markRead();
				// WordPress sends a report alert to a group's overseers: for one who leads
				// a group here, the Report view then shows his group's card. An alert about an
				// auxiliary pioneer application also opens the Report view and names a month, but
				// the month applied for, not a report's: the group's card keeps its month (as on Android).
				const auxiliaryAlert = typeof item.kind === "string" && item.kind.startsWith("auxiliary_pioneer_");
				// A reminder asks for his own report, which stands above the group's card.
				const ownReportAlert = item.kind === "report_reminder_nudge";
				groupReportsFocusPending = item.targetTab === "field_service" && !auxiliaryAlert && !ownReportAlert && item.category !== "public_witnessing" && groupLeaderState() !== null;
				// The alert is about a report sent since the card was drawn: read its month.
				if (groupReportsFocusPending) {
					reloadGroupReports(item.month !== null && item.year !== null ? { year: item.year, month: item.month } : null);
				}
				const territoryAlert = ["territory_due_soon", "territory_overdue", "territory_holder_left"].includes(item.kind);
				// A place somebody gave up is for the overseers to fill in WordPress; the rest is about the person's own shifts.
				const witnessingAlert = item.category === "public_witnessing";
				if (NOTICE_BOARD_KINDS.has(item.kind)) {
					openNoticesFromAlert()
						.then(() => {
							// Nor can a publisher connection approve one (the Coordinator's own phone, say).
							if (item.kind === "notice_proposal" && activeView === "notices") setMessage(REQUEST_NOT_ANSWERED_HERE);
						})
						.catch(() => {});
					return;
				}
				if (item.kind === "schedule_draft" && !scheduleUnavailable && scheduleContent instanceof HTMLElement) {
					openScheduleWeek(item.occurrenceDate);
					return;
				}
				if (item.kind === "emergency_info_request") {
					openEmergencyFromAlert();
					return;
				}
				if (item.category === "maintenance" && !maintenanceAvailable()) {
					openMaintenanceFromAlert(item).catch(() => {});
					return;
				}
				if (territoryAlert && territoriesAvailable()) {
					showView("territories");
				} else if (witnessingAlert) {
					showView(item.kind !== "public_witnessing_late_cancel" && publicWitnessingAvailable() ? "public-witnessing" : "overview");
				} else if (item.category === "maintenance") {
					showTaskCard(item);
				} else {
					showView(item.targetTab === "field_service" ? "report" : "overview");
				}
				// The answer to the person's own application: the Report view opens on it, also
				// for someone the Report view no longer offers the button (a pioneer since).
				if (item.kind === "auxiliary_pioneer_approved" || item.kind === "auxiliary_pioneer_declined") {
					openOwnSection("auxiliary-pioneer", { fromInbox: true });
				}
				focusViewTitle();
				// A publisher connection cannot answer it (an overseer's second device, say).
				if (item.kind === "publisher_request") setMessage(REQUEST_NOT_ANSWERED_HERE);
			});
			list.append(rowBtn);
		}
		inboxContent.replaceChildren(toolbar, list);
		restoreInboxFocus(inboxContent, focusBefore);
	}

	function formatSiteDate(value, timezone, includeWeekday = true) {
		void timezone;
		const date = new Date(`${value}T12:00:00Z`);
		try {
			return new Intl.DateTimeFormat(undefined, {
				weekday: includeWeekday ? "long" : undefined,
				day: "numeric",
				month: "long",
				// The value is already a site-calendar date rather than an
				// instant. UTC preserves it in every device timezone.
				timeZone: "UTC",
			}).format(date);
		} catch {
			return value;
		}
	}

	function isAwayTalkOverviewItem(item) {
		return item.role === "away_speaker" || (typeof item.id === "string" && item.id.startsWith("away-talk:"));
	}

	function assignmentTypeLabel(type, item = null) {
		if (type === "public_talk" && item && isAwayTalkOverviewItem(item)) {
			return "Away public talk";
		}
		return {
			meeting_part: "Meeting assignment",
			support: "Meeting support",
			service: "Field service",
			public_talk: "Weekend meeting",
		}[type] || "Assignment";
	}

	/** restoreFocus: back to the button that opened it, if still there. */
	function closeParticipantDialog({ restoreFocus = true } = {}) {
		const controller = participantDialogController;
		if (controller) {
			controller.close({ restoreFocus });
			return;
		}
		const opener = participantDialogOpener;
		participantDialogOpener = null;
		if (participantDialogBackdrop) {
			if (typeof participantDialogBackdrop.remove === "function") {
				participantDialogBackdrop.remove();
			} else if (participantDialogHost && Array.isArray(participantDialogHost.children) && typeof participantDialogHost.replaceChildren === "function") {
				participantDialogHost.replaceChildren(...participantDialogHost.children.filter((node) => node !== participantDialogBackdrop));
			}
		}
		participantDialogBackdrop = null;
		participantDialogHost = null;
		if (typeof document !== "undefined" && document.documentElement?.classList?.toggle) {
			document.documentElement.classList.toggle("clm-dialog-open", document.querySelector(".clm-ops-dialog-overlay") !== null);
		}
		if (restoreFocus && opener?.isConnected) opener.focus?.({ preventScroll: true });
	}

	/**
	 * The row or button a dialog was opened from may have been drawn again while it was open (a
	 * status came in, a refresh ended): the focus then goes to the one that took its place, or to
	 * the page's title when none did (a notice that was opened has left To do). Only the page shown
	 * is looked at: a hidden one may hold a button for the same notice.
	 */
	function focusOpenerDrawnAgain(opener) {
		if (!opener || opener.isConnected !== false) return;
		const active = document.activeElement;
		if (active && active !== document.body && active !== document.documentElement) return;
		const same = (content, key) => (content instanceof HTMLElement && !content.hidden && opener.dataset?.[key]
			? descendantsOf(content).find((node) => node.dataset?.[key] === opener.dataset[key])
			: null);
		const target = same(overviewContent, "clmOverviewControl") || same(noticesContent, "clmOverviewControl") || same(moreContent, "clmMoreTarget");
		if (target) target.focus({ preventScroll: true });
		else focusViewTitle();
	}

	/**
	 * build gets say(text, kind): what went wrong, or how a change went, inside the dialog (the
	 * page's message is behind it); isOpen(); and saving(on), which keeps it open meanwhile. It
	 * counts the changes on their way (two Away dates removed at once), so the first answer does
	 * not let it close while another is still being saved. options.onCancel runs only after the
	 * person closed it themselves, by Close, Escape or the backdrop: back to the dialog it came from.
	 */
	function openParticipantDialog(build, opener = null, options = {}) {
		if (participantDialogBackdrop?.clmSaving && !options.force) return false;
		// The opener the caller names; else, for a dialog opened from inside another, the first one's.
		// Otherwise the controller takes the button or link focused now, and nothing else (see ./core).
		const active = typeof document !== "undefined" ? document.activeElement : null;
		const fromOpenDialog = Boolean(participantDialogController && active && participantDialogBackdrop?.contains?.(active));
		const resolvedOpener = opener || (fromOpenDialog ? participantDialogOpener : undefined);
		closeParticipantDialog({ restoreFocus: false });
		const host = connectedPanel instanceof HTMLElement && !connectedPanel.hidden ? connectedPanel : root;
		const backdrop = element("div", "clm-ops-dialog-overlay");
		const overlay = element("div", "clm-app-card clm-admin-dialog");
		overlay.setAttribute("role", "dialog");
		overlay.setAttribute("aria-modal", "true");
		const problem = element("p", "clm-app-notice clm-app-notice--error");
		problem.setAttribute("role", "alert");
		problem.setAttribute("tabindex", "-1");
		problem.hidden = true;
		const validation = createDialogValidationState(problem, "clm-participant-dialog-alert");
		const say = (text, kind = "error", control = null, related = []) => {
			problem.textContent = text || "";
			problem.className = `clm-app-notice clm-app-notice--${kind}`;
			problem.setAttribute("role", kind === "error" ? "alert" : "status");
			problem.hidden = !text;
			validation.sync(text, kind, control, related);
			if (text) problem.focus?.();
		};
		const afterNotice = element("div", "clm-dialog-after-notice");
		afterNotice.hidden = true;
		const cancel = element("button", "clm-button", "Close");
		cancel.type = "button";
		const close = () => {
			if (cancel.disabled || backdrop.clmSaving) return;
			closeParticipantDialog({ restoreFocus: true });
			options.onCancel?.();
		};
		cancel.addEventListener("click", close);
		build(overlay, say, {
			isOpen: () => participantDialogBackdrop === backdrop,
			saving: (on) => {
				backdrop.clmSaving = Math.max(0, (backdrop.clmSaving || 0) + (on ? 1 : -1));
				cancel.disabled = backdrop.clmSaving > 0;
			},
			afterNotice,
		});
		overlay.append(problem, afterNotice, cancel);
		backdrop.append(overlay);
		host.append(backdrop);
		participantDialogBackdrop = backdrop;
		participantDialogHost = host;
		participantDialogOpener = resolvedOpener || null;
		// VoiceOver and the keyboard start at its heading, as in the administrator dialogs.
		const heading = overlay.querySelector?.("h2");
		heading?.setAttribute("tabindex", "-1");
		participantDialogController = mountAccessibleModal({
			overlay: backdrop,
			dialog: overlay,
			host,
			opener: resolvedOpener,
			initialFocus: heading || null,
			canDismiss: () => !cancel.disabled && !backdrop.clmSaving && participantDialogBackdrop === backdrop,
			onDismiss: () => options.onCancel?.(),
			onClose: ({ restoreFocus } = {}) => {
				validation.clear();
				if (participantDialogBackdrop === backdrop) {
					participantDialogController = null;
					participantDialogBackdrop = null;
					participantDialogHost = null;
					participantDialogOpener = null;
				}
				if (restoreFocus) focusOpenerDrawnAgain(resolvedOpener);
				options.onClose?.();
			},
		});
		if (participantDialogBackdrop === backdrop) participantDialogOpener = participantDialogController.opener || null;
		// The administrator shell takes open dialogs down this way (an alert opens the Inbox, a privacy
		// notice arrives): without closing it here too, the page behind it would stay out of reach.
		backdrop.addEventListener("clm-ops-dialog-dismiss", () => {
			if (participantDialogBackdrop === backdrop) closeParticipantDialog({ restoreFocus: false });
		});
		return true;
	}

	/**
	 * Shared in-app confirmation modal built on openParticipantDialog.
	 * Resolves false when cancelled/dismissed, or the result of onConfirm (defaulting to true).
	 */
	function openParticipantConfirmDialog({
		title,
		body,
		confirmLabel,
		danger = false,
		force = false,
		opener = null,
		onConfirm = null,
	}) {
		return new Promise((resolve) => {
			let settled = false;
			let confirming = false;
			const finish = (value) => {
				if (settled) return;
				settled = true;
				resolve(value);
			};
			const opened = openParticipantDialog((overlay, say, dialog) => {
				overlay.append(element("h2", "clm-section-title", title));
				for (const paragraph of String(body || "").split("\n\n").filter(Boolean)) {
					overlay.append(element("p", "clm-help", paragraph));
				}
				const confirmBtn = element(
					"button",
					danger ? "clm-app-button--danger" : "clm-button clm-button--primary",
					confirmLabel
				);
				confirmBtn.type = "button";
				confirmBtn.addEventListener("click", async () => {
					if (confirmBtn.disabled) return;
					if (typeof onConfirm !== "function") {
						confirming = true;
						finish(true);
						if (dialog.isOpen()) closeParticipantDialog();
						return;
					}
					confirming = true;
					confirmBtn.disabled = true;
					dialog.saving(true);
					say("");
					try {
						const result = await onConfirm({
							say,
							dialog,
							close: () => {
								if (dialog.isOpen()) closeParticipantDialog();
							},
						});
						if (dialog.isOpen()) closeParticipantDialog();
						finish(result === undefined ? true : result);
					} catch (error) {
						confirming = false;
						if (dialog.isOpen()) {
							say(error instanceof Error ? error.message : "Could not complete this action.", "error");
						} else {
							finish(false);
						}
					} finally {
						confirmBtn.disabled = false;
						if (dialog.isOpen()) dialog.saving(false);
					}
				});
				overlay.append(confirmBtn);
			}, opener, {
				force,
				onClose: () => {
					if (!confirming) finish(false);
				},
			});
			if (!opened) finish(false);
		});
	}

	/**
	 * Signed by the connection shown. Null when the views were cleared on its way, or the
	 * connection has ended (every view goes, with Reset).
	 */
	async function selfServiceRequest(method, route, body, fallback) {
		const generation = selfServiceGeneration;
		try {
			const response = await authenticatedJson(method, route, {}, body, currentProfile?.deviceId ?? null);
			return generation === selfServiceGeneration ? response : null;
		} catch (error) {
			if (generation !== selfServiceGeneration || await endViewsIfConnectionEnded(error, fallback)) return null;
			throw error;
		}
	}

	/**
	 * [shown], when given, is the list as it was ({ data, clashes, said }), drawn at once instead of
	 * loaded: back from "Can’t do this part?" on one of the parts the new dates cover. WordPress
	 * names those parts only in its answer to the save.
	 */
	function openParticipantAwayDatesDialog(opener, shown = null) {
		let shownAgain = null;
		openParticipantDialog((overlay, setDialogError, dialog) => {
			overlay.append(element("h2", "clm-section-title", "Away dates"));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading your away dates…"));
			overlay.append(body);
			// One change at a time, as on Android: each answer redraws the whole list, so a second
			// change on its way could leave an older list, or a Remove for dates already going.
			let saving = false;
			const setSaving = (on) => {
				saving = on;
				dialog.saving(on);
				for (const button of body.querySelectorAll("button")) button.disabled = on;
				for (const button of dialog.afterNotice.querySelectorAll("button")) button.disabled = on;
			};

			let shownClashes = [];
			const setClashes = (clashes, data) => {
				shownClashes = clashes;
				dialog.afterNotice.replaceChildren();
				const warning = awayDatesClashWarning(document, clashes, {
					formatDate: (iso) => formatSiteDate(iso, currentOverview?.timezone || "UTC", false),
					onCantDo: (clash) => {
						if (!clash.noticeTarget || !currentSelfService) return;
						const overviewItem = currentOverview?.items?.find((item) => item.id === clash.noticeTarget) || {
							id: clash.noticeTarget,
							title: clash.label,
							roleLabel: clash.label,
							occurrenceDate: clash.date,
							askLabel: "Can\u2019t do this part?",
						};
						const until = currentSelfService.noticeTargets?.[clash.noticeTarget]?.until
							|| shiftIsoDate(clash.date, -(currentSelfService.noticeMinDays || 3));
						openParticipantNoticeDialog(overviewItem, until, null, ({ said = "", refusal = "" }) => {
							openParticipantAwayDatesDialog(opener, {
								data,
								clashes: awayClashesAfterNotice(clashes, { notices: currentSelfService?.notices, target: clash.noticeTarget, refusal }),
								said,
							});
						});
					},
				});
				if (warning) dialog.afterNotice.append(warning);
				dialog.afterNotice.hidden = !warning;
				return warning;
			};

			const drawAway = (data) => {
				body.replaceChildren();
				body.append(
					element("p", "clm-help", AWAY_DATES_INTRO_TEXT),
					awayDatesPeriodList(document, data.periods, {
						confirmInline: true,
						formatDate: (iso) => formatSiteDate(iso, currentOverview?.timezone || "UTC", false),
						onRemove: async (period) => {
							if (saving) return;
							setSaving(true);
							setDialogError("");
							try {
								const raw = await selfServiceRequest("POST", "away-dates/remove", { key: period.key }, "Away dates could not be removed.");
								if (raw === null) return;
								const parsed = parseAwayDates(raw);
								drawAway(parsed);
								setClashes(awayClashesAfterChange(shownClashes, parsed), parsed);
								setDialogError("Away dates removed.", "success");
							} catch (error) {
								setDialogError(errorText(error, "Away dates could not be removed."));
							} finally {
								setSaving(false);
							}
						},
					})
				);

				const form = awayDatesAddForm(document, data, {
					onSubmit: async (payload) => {
						if (saving) return;
						setSaving(true);
						setDialogError("");
						try {
							const raw = await selfServiceRequest("POST", "away-dates", payload, "Away dates could not be saved.");
							if (raw === null) return;
							const parsed = parseAwayDates(raw);
							drawAway(parsed);
							const warning = setClashes(awayClashesAfterChange(shownClashes, parsed), parsed);
							setDialogError(AWAY_DATES_SAVED_TEXT, "success");
							showAwayClashWarning(warning);
						} catch (error) {
							setDialogError(errorText(error, "Away dates could not be saved."));
						} finally {
							setSaving(false);
						}
					},
				});
				if (form) body.append(form);
			};

			let loadGen = 0;
			const loadAway = (isRetry = false) => {
				const gen = ++loadGen;
				return selfServiceRequest("GET", "away-dates", null, "Away dates could not be loaded.")
					.then((raw) => {
						if (!dialog.isOpen() || gen !== loadGen || raw === null) return;
						drawAway(parseAwayDates(raw));
						if (isRetry) overlay.querySelector?.("h2")?.focus?.({ preventScroll: true });
					})
					.catch((error) => {
						if (!dialog.isOpen() || gen !== loadGen) return;
						setDialogError("");
						renderLoadErrorState(
							body,
							errorText(error, "Away dates could not be loaded."),
							() => loadAway(true),
							{ doc: document, embedded: true, loadingText: "Loading your away dates…" }
						);
					});
			};
			if (shown === null) {
				loadAway(false);
				return;
			}
			drawAway(shown.data);
			const warning = setClashes(shown.clashes, shown.data);
			// Once the dialog is on the page: it starts at its heading.
			shownAgain = () => {
				if (shown.said) setDialogError(shown.said, "success");
				else showAwayClashWarning(warning);
			};
		}, opener);
		shownAgain?.();
	}

	const NOTICE_SENT_TEXT = "Notice sent to the scheduler.";

	/** "Bible Reading (Student)"; a part whose title is its role is named once. */
	function partInSentence(item) {
		return titleIsRole(item) ? item.title : `${item.title} (${item.roleLabel})`;
	}

	function titleIsRole(item) {
		return item.roleLabel.trim().toLowerCase() === item.title.trim().toLowerCase();
	}

	/** [goBack], from the Away dates dialog, opens that again once the notice is sent ({ said }) or this is closed ({ refusal }). */
	function openParticipantNoticeDialog(item, until, opener, goBack = null) {
		const selfService = currentSelfService;
		if (!selfService) return;
		// What WordPress refused the notice with, if it did.
		let refusal = "";
		openParticipantDialog((overlay, setDialogError, dialog) => {
			overlay.append(element("h2", "clm-section-title", item.askLabel || "Can\u2019t do this part?"));
			overlay.append(element("p", "", `${partInSentence(item)} on ${formatSiteDate(item.occurrenceDate, currentOverview?.timezone || "UTC")}.`));
			if (selfService.today && selfService.today > until) {
				overlay.append(element(
					"p",
					"clm-app-notice clm-app-notice--warning",
					`This part is less than ${selfService.noticeMinDays} days away. Tell whoever schedules this meeting directly.`
				));
				return;
			}
			const form = element("form", "clm-app-form");
			const reasonInput = document.createElement("textarea");
			reasonInput.rows = 3;
			reasonInput.maxLength = selfService.reasonMaxLength;
			reasonInput.placeholder = "Optional reason (for example: away, work, or family)";
			reasonInput.value = "";
			const wrap = element("label", "clm-app-field");
			wrap.append(element("span", "", `Reason (optional, up to ${selfService.reasonMaxLength} characters)`), reasonInput);
			const sendBtn = element("button", "clm-button clm-button--primary", "Tell the scheduler");
			sendBtn.type = "submit";
			form.append(
				element("p", "clm-help", `This tells whoever schedules this part without removing you right away. Last day to send: ${formatSiteDate(until, currentOverview?.timezone || "UTC", false)}.`),
				wrap,
				sendBtn
			);
			form.addEventListener("submit", async (event) => {
				event.preventDefault();
				sendBtn.disabled = true;
				dialog.saving(true);
				setDialogError("");
				try {
					const response = await selfServiceRequest("POST", "assignment-notices", {
						target: item.id,
						reason: (reasonInput.value || "").trim(),
					}, "The notice could not be sent.");
					if (response === null) return;
					const notices = parseOwnNotices(response);
					if (currentSelfService) currentSelfService = Object.freeze({ ...currentSelfService, notices });
					const back = dialog.isOpen() ? goBack : null;
					if (dialog.isOpen()) closeParticipantDialog();
					if (currentOverview) redrawOverviewKeepingFocus();
					if (back) back({ said: NOTICE_SENT_TEXT });
					else setMessage(NOTICE_SENT_TEXT, "success", true);
				} catch (error) {
					refusal = serverErrorCode(error);
					setDialogError(errorText(error, "The notice could not be sent."));
				} finally {
					sendBtn.disabled = false;
					dialog.saving(false);
				}
			});
			overlay.append(form);
		}, opener, goBack ? { onCancel: () => goBack({ refusal }) } : {});
	}

	async function withdrawParticipantNotice(item, notice, opener = null) {
		const dateText = formatSiteDate(item.occurrenceDate, currentOverview?.timezone || "UTC", false);
		await openParticipantConfirmDialog({
			title: "Withdraw this notice?",
			body: `Tell the scheduler you can do ${partInSentence(item)} on ${dateText} after all?`,
			confirmLabel: "Withdraw notice",
			opener,
			onConfirm: async ({ close }) => {
				setBusy(true);
				try {
					const response = await selfServiceRequest("POST", `assignment-notices/${encodeURIComponent(notice.id)}/withdraw`, {}, "The notice could not be withdrawn.");
					if (response === null) return;
					if (currentSelfService) {
						currentSelfService = Object.freeze({
							...currentSelfService,
							notices: parseOwnNotices(response),
						});
					}
					close();
					if (currentOverview) redrawOverviewKeepingFocus();
					setMessage("Notice withdrawn.", "success", true);
				} catch (error) {
					close();
					setMessage(errorText(error, "The notice could not be withdrawn."), "error", true);
				} finally {
					setBusy(false);
				}
			},
		});
	}

	/* The Overview: a navy header with the person's next part, what is still to be done, and
	 * everything coming up in one list (see overviewComingUp in ./core). A row opens a dialog
	 * with the rest of it: who, where, and what the person can do about it. */

	/** What the scheduler was told about a part, and what can still be done about it (nothing over the saved copy). */
	function partNotice(item) {
		const selfService = offlineSnapshotSavedAt === null ? currentSelfService : null;
		const sent = selfService?.notices?.find((notice) => notice.target === item.id) || null;
		const canTakeBack = sent !== null && sent.status === "sent"
			&& (!selfService.today || !sent.withdrawUntil || selfService.today <= sent.withdrawUntil);
		const target = selfService?.noticeTargets?.[item.id] || null;
		return {
			text: sent === null ? "" : sent.seen ? "Notice seen by scheduler." : "Notice sent to scheduler.",
			takeBack: canTakeBack ? sent : null,
			until: sent === null && target && item.status !== "cancelled" ? target.until : null,
		};
	}

	/** "Can’t do this part?" ("Can’t make it?" on a meeting) or "I can do it after all"; null when WordPress offers neither. */
	function partNoticeButton(item, className, { context = "", opener = null } = {}) {
		const notice = partNotice(item);
		if (notice.takeBack === null && notice.until === null) return null;
		const button = element("button", className, notice.takeBack ? "I can do it after all" : item.askLabel || "Can\u2019t do this part?");
		button.type = "button";
		button.dataset.clmOverviewControl = `notice:${item.id}`;
		if (context) button.setAttribute("aria-label", accessibleLabel(button.textContent, context));
		button.addEventListener("click", () => {
			if (notice.takeBack) withdrawParticipantNotice(item, notice.takeBack, opener ?? button).catch(() => {});
			else openParticipantNoticeDialog(item, notice.until, opener ?? button);
		});
		return button;
	}

	/**
	 * The id of the Schedule row an assignment comes from (see showInSchedule). The Schedule has no
	 * row for hospitality, so its host sees the talk, and none for a talk in another congregation.
	 */
	function scheduleAnchorOf(item) {
		if (isAwayTalkOverviewItem(item)) return null;
		const host = /^(?:public_)?talk:(.+):hospitality_host$/.exec(item.id);
		return host ? `talk:${host[1]}:speaker` : item.id;
	}

	function seeScheduleButton(anchor, date, context, className) {
		if (scheduleUnavailable || anchor === null) return null;
		const button = element("button", className, "See schedule");
		button.type = "button";
		button.dataset.clmOverviewControl = "see-schedule";
		button.setAttribute("aria-label", accessibleLabel("See schedule", context));
		button.addEventListener("click", () => {
			closeParticipantDialog({ restoreFocus: false });
			showInSchedule(anchor, date).catch((error) => setMessage(errorText(error, "The schedule could not be opened."), "error", true));
		});
		return button;
	}

	function overviewHeader(nextPart, overview, comingUp) {
		if (nextPart === null) {
			const { eyebrow, title, line } = overviewHeaderWithoutPart(comingUp);
			return overviewHero(document, { eyebrow, title, lines: [line].filter(Boolean) });
		}
		const part = overviewOwnPart(nextPart);
		const date = overviewDateLine(overview.today, part.occurrenceDate);
		return overviewHero(document, {
			eyebrow: "Your next part",
			title: part.title,
			lines: [
				date,
				overviewPartDetails(part).join(", "),
				overviewPartFlags(part).join(", "),
				partNotice(part).text,
			].filter(Boolean),
			actions: [
				seeScheduleButton(scheduleAnchorOf(part), part.occurrenceDate, `${part.title}, ${date}`, "clm-hero-button clm-hero-button--filled"),
				partNoticeButton(part, "clm-hero-button"),
			].filter(Boolean),
		});
	}

	/** The notices as the board shows them: the pinned ones first. */
	function noticesInOrder(messages) {
		return [...messages].sort((a, b) => Number(b.isPinned === true) - Number(a.isPinned === true));
	}

	/** This month ("2030-01"), for which the report row can be hidden. */
	function overviewMonth(overview) {
		return overview.today.slice(0, 7);
	}

	/**
	 * What the report row says, or null: as GET reports answered or, while that is not known, about
	 * the month this device remembers as still due. Only while it is last month: WordPress asks for
	 * no older one. Whose report it was is not remembered, so the row does not say.
	 */
	function reportRowWords(overview) {
		if (currentReports !== null) return monthlyReportRow(currentReports);
		const lastMonth = shiftIsoDate(`${overviewMonth(overview)}-01`, -1).slice(0, 7);
		if (overviewMarks.reportDueFor !== lastMonth) return null;
		const [year, month] = lastMonth.split("-").map(Number);
		const { title, line } = monthlyReportRow({ people: [{ isSelf: true, reports: [{ year, month, due: true, report: null }] }] });
		return { title, line };
	}

	/** The report row, or null when nothing is to be sent, it is not known, or it is hidden this month. */
	function reportToDo(overview) {
		if (offlineSnapshotSavedAt !== null || overviewMarks.reportHiddenFor === overviewMonth(overview)) return null;
		const words = reportRowWords(overview);
		if (words === null) return null;
		const row = overviewRow(document, {
			...words,
			tile: { icon: "report" },
			tone: "amber",
			onClick: () => {
				showView("report");
				focusViewTitle();
			},
		});
		row.dataset.clmOverviewControl = "report";
		const hide = element("button", "clm-row-aside", "Hide until next month");
		hide.type = "button";
		hide.dataset.clmOverviewControl = "report-hide";
		hide.setAttribute("aria-label", accessibleLabel("Hide until next month", words.title));
		hide.addEventListener("click", () => {
			overviewMarks.reportHiddenFor = overviewMonth(currentOverview ?? overview);
			saveOverviewMarks();
			redrawOverviewKeepingFocus();
		});
		return [row, hide];
	}

	/** What waits for this person: a report not sent yet. */
	function toDoSection(overview) {
		const report = reportToDo(overview);
		if (report === null) return null;
		return overviewSection(document, { id: "clm-to-do-title", title: "To do", children: [overviewRowList(document, [report])] });
	}

	/** Everything else from today on; see overviewComingUp in ./core. */
	function comingUpEntries(nextPart, overview) {
		return overviewComingUp({
			overview,
			nextPart,
			nextPublicTalk: currentNextTalk,
			fieldServiceMeetings: currentFieldServiceMeetings,
			groupVisits: currentGroupVisits,
			specialEvents: currentSpecialEvents,
			shepherdingVisits: currentShepherdingVisits,
			// Only when the person's own group cleans or gardens this week or next week.
			hallDutyWeeks: ownHallDutyWeeks(currentHallDuties, overview.today),
			witnessingShifts: currentWitnessingShifts,
		});
	}

	/** The first few rows, and the person's own of this week, until "See all" is tapped. */
	function comingUpSection(entries, overview) {
		if (entries.length === 0) return null;
		const { rows: firstRows, leftOut } = overviewFirstRows(entries, overview);
		const showsAll = comingUpOpen || !leftOut;
		let toggle = null;
		if (leftOut) {
			toggle = element("button", "clm-overview-link", comingUpOpen ? "Show less" : "See all");
			toggle.type = "button";
			toggle.dataset.clmOverviewControl = "coming-up-all";
			toggle.setAttribute("aria-label", accessibleLabel(toggle.textContent, "coming up"));
			toggle.addEventListener("click", () => {
				writeComingUpOpen(!comingUpOpen);
				redrawOverviewKeepingFocus();
			});
		}
		const rows = (showsAll ? entries : firstRows).map((entry) => {
			const words = overviewRowText(entry, { today: overview.today, offline: offlineSnapshotSavedAt !== null });
			const row = overviewRow(document, {
				...words,
				tone: words.own ? "own" : "",
				onClick: (button) => openComingUpDialog(entry, words, overview, button),
			});
			row.dataset.clmOverviewControl = `row-${entry.key}`;
			return row;
		});
		const children = [overviewRowList(document, rows)];
		if (showsAll && !scheduleUnavailable) children.push(fullScheduleLink());
		return overviewSection(document, { id: "clm-coming-up-title", title: "Coming up", beside: toggle, children });
	}

	function fullScheduleLink() {
		const link = element("button", "clm-overview-link clm-overview-link--below", "See the full schedule");
		link.type = "button";
		link.dataset.clmOverviewControl = "full-schedule";
		link.addEventListener("click", () => {
			showView("schedule");
			focusViewTitle();
		});
		return link;
	}

	/** What is different about a part, in sentences, and what the scheduler was told about it. */
	function partStatusLines(item, overview) {
		const lines = [];
		if (item.rescheduled) {
			lines.push(element("p", "clm-assignment-status", item.previousDate
				? `Moved from ${formatSiteDate(item.previousDate, overview.timezone, false)}.`
				: "This meeting was moved."));
		}
		if (item.circuitVisit) lines.push(element("p", "clm-assignment-status", "Circuit overseer visit."));
		if (item.status === "cancelled") {
			lines.push(element("p", "clm-assignment-status clm-assignment-status--cancelled", "Cancelled — no action is needed."));
		}
		if (item.status === "needs_review") {
			lines.push(element("p", "clm-assignment-status clm-assignment-status--review", "An administrator needs to review this assignment."));
		}
		const notice = partNotice(item).text;
		if (notice) lines.push(element("p", "clm-assignment-status", notice));
		return lines;
	}

	/** One of the person's own parts, in full. */
	function partDialogNodes(item, overview, opener) {
		const nodes = [
			element("p", "clm-assignment-date", overviewDateLine(overview.today, item.occurrenceDate)),
			element("p", "clm-assignment-category", assignmentTypeLabel(item.type, item)),
		];
		if (!titleIsRole(item)) nodes.push(element("p", "clm-assignment-role", item.roleLabel));
		if (item.contextLabel) nodes.push(element("p", "clm-assignment-context", item.contextLabel));
		if (item.studyPoint) nodes.push(element("p", "clm-assignment-context", `Study point: ${item.studyPoint}`));
		nodes.push(
			...partStatusLines(item, overview),
			seeScheduleButton(scheduleAnchorOf(item), item.occurrenceDate, item.title, "clm-button clm-button--primary"),
			partNoticeButton(item, "clm-button", { opener })
		);
		return nodes.filter(Boolean);
	}

	/** The congregation's next public talk: who speaks, the person's own part in it, and hospitality. A livestream has neither speaker nor hospitality. */
	function talkDialogNodes(talk, ownParts, overview, opener) {
		const nodes = [
			element("p", "clm-assignment-date", overviewDateLine(overview.today, talk.date)),
			element("p", "clm-public-talk-title", publicTalkTitleText(talk)),
			publicTalkSpeakerLine(talk),
		].filter(Boolean);
		for (const item of ownParts) {
			nodes.push(element("p", "clm-assignment-role", `Your part: ${item.roleLabel}`), ...partStatusLines(item, overview));
		}
		nodes.push(
			...(talk.livestream ? [] : hospitalityNodes(talk, formatSiteDate(talk.date, overview.timezone), opener)),
			seeScheduleButton(
				ownParts.length > 0 ? scheduleAnchorOf(ownParts[0]) : `talk:${talk.id}:${talk.livestream ? "opening_prayer" : "speaker"}`,
				talk.date,
				talk.livestream ? "Branch programme" : "Public talk",
				"clm-button"
			),
			...ownParts.map((item) => partNoticeButton(overviewOwnPart(item), "clm-button", { context: ownParts.length > 1 ? item.roleLabel : "", opener }))
		);
		return nodes.filter(Boolean);
	}

	/** A meeting, visit or event as its card in ./core has it, without the title the dialog already has. */
	function cardDialogNodes(kind, source, title) {
		const section = {
			meeting: fieldServiceMeetingsSection,
			groupVisit: groupVisitsSection,
			event: specialEventsSection,
			visit: shepherdingVisitsSection,
			witnessing: witnessingShiftsSection,
		}[kind](document, [source]);
		const card = descendantsOf(section).find((node) => String(node.className).includes("clm-assignment-card"));
		return Array.from(card?.children ?? []).filter((node) => node.textContent !== title);
	}

	/** A field service meeting, and the way for the brother who conducts it to say that he can't make it. */
	function meetingDialogNodes(meeting, title, opener) {
		const nodes = cardDialogNodes("meeting", meeting, title);
		const item = fieldServiceMeetingNoticeItem(meeting);
		if (item === null) return nodes;
		const { text } = partNotice(item);
		return [
			...nodes,
			text ? element("p", "clm-assignment-status", text) : null,
			partNoticeButton(item, "clm-button", { opener }),
		].filter(Boolean);
	}

	/** From one booked shift to the page where shifts are booked and cancelled; not over the saved copy. */
	function seeShiftsButton() {
		if (offlineSnapshotSavedAt !== null || !publicWitnessingAvailable()) return null;
		const button = element("button", "clm-button clm-button--primary", "See all shifts");
		button.type = "button";
		button.addEventListener("click", () => {
			closeParticipantDialog({ restoreFocus: false });
			showView("public-witnessing", { from: "overview" });
			focusViewTitle();
		});
		return button;
	}

	function openComingUpDialog(entry, words, overview, opener) {
		openParticipantDialog((overlay) => {
			const { kind, source } = entry;
			const title = kind === "groupVisit" ? `Service Overseer visit · ${source.groupName}` : words.title;
			const nodes = kind === "part"
				? partDialogNodes(source, overview, opener)
				: kind === "talk"
					? talkDialogNodes(source, entry.ownParts, overview, opener)
					: kind === "hallDuty"
						? [
							element("p", "clm-assignment-date", scheduleWeekRangeLabel(source.weekStart)),
							element("p", "clm-assignment-role", ownHallDutySentence(source)),
						]
						: kind === "meeting"
							? meetingDialogNodes(source, title, opener)
							: [...cardDialogNodes(kind, source, title), kind === "witnessing" ? seeShiftsButton() : null].filter(Boolean);
			const facts = element("div", "clm-coming-up-facts");
			facts.append(...nodes.filter((node) => node.type !== "button"));
			overlay.append(element("h2", "clm-section-title", title), facts, ...nodes.filter((node) => node.type === "button"));
		}, opener);
	}

	function formatMessageTime(value) {
		try {
			return new Intl.DateTimeFormat(undefined, {
				weekday: "short",
				day: "numeric",
				month: "short",
				hour: "numeric",
				minute: "2-digit",
			}).format(new Date(`${value.replace(" ", "T")}Z`));
		} catch {
			return value;
		}
	}

	let selectedBoardCategory = "all";

	/** What a file that is opened outside a dialog has to say. */
	function sayOfFile(text, kind = "error") {
		if (text) setMessage(text, kind);
		else hideConnectedToast();
	}

	/** One file of a notice, at this route. */
	async function readNoticeFileBytes(route, file) {
		const deviceId = currentProfile?.deviceId ?? null;
		try {
			return (await authenticatedFile(route, {}, file.mimeType, 8 * 1024 * 1024, deviceId)).bytes;
		} catch (error) {
			// Also of a file that is only read to show it: nobody tapped, and what is on the page must still go.
			if ((currentProfile?.deviceId ?? null) === deviceId) await endViewsIfConnectionEnded(error, "The file could not be opened.");
			throw error;
		}
	}

	/** A button that hands one file of a notice, at this route, to the share sheet, or downloads it where there is none. */
	function noticeFileButton(route, file, say, dialog, onResetReady = null) {
		const name = file.label ?? file.fileName;
		const button = element("button", "clm-notice-attachment-btn", "Open");
		button.type = "button";
		let readyForTap = false;
		const resetButton = () => {
			readyForTap = false;
			button.disabled = false;
			button.textContent = "Open";
			button.setAttribute("aria-label", `Open ${name}`);
			button.className = "clm-notice-attachment-btn";
		};
		const markReady = () => {
			readyForTap = true;
			button.disabled = false;
			button.textContent = "Tap to open";
			button.setAttribute("aria-label", `Tap to open ${name}`);
			button.className = "clm-notice-attachment-btn clm-button clm-button--primary";
		};
		resetButton();
		if (typeof onResetReady === "function") onResetReady(resetButton);
		const open = noticeFileOpener({
			fetchBytes: () => noticePreviews.bytes(route, file),
			fileName: file.fileName,
			mimeType: file.mimeType,
			isCurrent: dialog.isOpen,
		});
		button.addEventListener("click", () => runWithBusyButtonFocus(button, async () => {
			readyForTap = false;
			button.textContent = "Opening…";
			button.setAttribute("aria-label", `Opening… ${name}`);
			say("");
			try {
				const outcome = await open();
				if (outcome === "needs-tap" && dialog.isOpen()) {
					markReady();
					say("The file is ready. Tap to open.", "success");
					return;
				}
				if (outcome === "downloaded") say("The file was downloaded. Open it from your Files or Downloads.", "success");
			} catch (error) {
				if (await endViewsIfConnectionEnded(error, "The file could not be opened.")) return;
				if (dialog.isOpen()) say(error instanceof Error ? error.message : "The file could not be opened.");
			} finally {
				if (!readyForTap) resetButton();
			}
		}, { shouldRestore: () => dialog.isOpen() }));
		return button;
	}

	/** Before the text of an open notice: who it is from, and its files. [dialog] is whatever holds it; see noticeFileButton. */
	function noticeDetails(message, say, dialog, onResetReady = null) {
		const facts = [
			`From ${message.authorName}`,
			`Sent ${formatMessageTime(message.createdAt)}`,
			message.isStanding || message.expiresAt === null ? "Standing notice" : `Shown until ${formatMessageTime(message.expiresAt)}`,
		];
		if (message.audienceType !== "all" && message.audienceLabel) facts.push(`For: ${message.audienceLabel}`);
		const nodes = [element("p", "clm-message-time", facts.join(" · "))];
		if (message.attachments.length === 0) return nodes;
		const files = element("div", "clm-notice-attachments");
		const offline = offlineSnapshotSavedAt !== null;
		const routes = message.attachments.map((file) => noticeFileRoute(message.id, file.id));
		const here = routes.map((route) => !offline || pinnedFilesHere.has(route));
		if (!here.every(Boolean)) {
			files.append(element("p", "clm-help", here.some(Boolean)
				? "Some files are not saved on this device. Reconnect to open them."
				: "Files are not saved on this device. Reconnect to open them."));
		}
		const labels = noticeFileLabels(message.attachments);
		message.attachments.forEach((file, index) => {
			const label = labels[index];
			const route = routes[index];
			files.append(noticeFileView(document, {
				file,
				label,
				button: !here[index] ? null : noticeFileButton(route, { ...file, label }, say, dialog, onResetReady),
				readPreview: () => noticePreviews.read(route, file),
			}));
		});
		return [...nodes, files];
	}

	function openNoticeDialog(message, opener) {
		markNoticeOpened(message);
		const resetReadyButtons = [];
		openParticipantDialog((overlay, say, dialog) => {
			overlay.append(
				element("h2", "clm-section-title", message.title || "Congregation notice"),
				noticeBadges(message),
				...noticeDetails(message, say, dialog, (reset) => resetReadyButtons.push(reset))
			);
			if (message.body) overlay.append(element("p", "clm-notice-detail-body", message.body));
		}, opener, {
			// Opened, so it is not new on the Overview any more; it stays on the Notice board.
			onClose: () => {
				for (const reset of resetReadyButtons) reset();
				if (currentOverview) redrawOverviewKeepingFocus();
			},
		});
	}

	function noticeBadges(message, { files = false } = {}) {
		const badges = element("div", "clm-board-badges");
		if (message.isPinned) badges.append(element("span", "clm-board-badge clm-board-badge-pinned", "Pinned"));
		badges.append(element("span", "clm-board-badge", NOTICE_CATEGORY_LABELS[message.category] || "General"));
		if (files && message.attachments.length > 0) {
			badges.append(element("span", "clm-board-badge", message.attachments.length === 1 ? "1 file" : `${message.attachments.length} files`));
		}
		return badges;
	}

	/** "Read", on a notice opened on this device or marked as read. */
	function noticeReadMark() {
		return element("p", "clm-board-read", "Read");
	}

	/** "Mark as read", on a notice with nothing more to open: it is not new any more, as an opened one. */
	function noticeReadButton(message, heading, card) {
		const read = element("button", "clm-board-read-btn", "Mark as read");
		read.type = "button";
		read.setAttribute("aria-label", `Mark as read: ${message.title || `Notice from ${message.authorName}`}`);
		read.dataset.clmOverviewControl = `notice-read-${message.id}`;
		read.addEventListener("click", () => {
			markNoticeOpened(message);
			read.remove();
			card.append(noticeReadMark());
			// The button that was tapped is gone: its own card takes the focus.
			focusSectionHeading(heading);
			announceQuietly("Marked as read");
			if (currentOverview) redrawOverviewKeepingFocus();
		});
		return read;
	}

	// The notices that are up, on their own page: its title names them. An elder can send a change to each.
	function messagesSection(messages) {
		const section = element("section", "clm-messages clm-info-board");
		section.setAttribute("aria-label", "Notices");

		const categoriesPresent = new Set(messages.map((m) => m.category || "general"));
		if (selectedBoardCategory !== "all" && !categoriesPresent.has(selectedBoardCategory)) {
			selectedBoardCategory = "all";
		}

		if (messages.length > 1 && categoriesPresent.size > 1) {
			const chipBar = element("div", "clm-board-chips");
			chipBar.setAttribute("role", "group");
			chipBar.setAttribute("aria-label", "Filter notices by category");
			const chips = [["all", "All"], ...Object.entries(NOTICE_CATEGORY_LABELS).filter(([key]) => categoriesPresent.has(key))];
			for (const [key, label] of chips) {
				const chip = element("button", `clm-board-chip${selectedBoardCategory === key ? " is-active" : ""}`, label);
				chip.type = "button";
				chip.setAttribute("aria-pressed", selectedBoardCategory === key ? "true" : "false");
				chip.dataset.clmOverviewControl = `notices-${key}`;
				chip.addEventListener("click", () => {
					if (selectedBoardCategory === key) return;
					selectedBoardCategory = key;
					redrawKeepingFocus(noticesContent, renderNotices);
					const shown = key === "all"
						? currentMessages.length
						: currentMessages.filter((m) => (m.category || "general") === key).length;
					announceQuietly(key === "all"
						? (shown === 1 ? "1 notice shown." : `${shown} notices shown.`)
						: (shown === 1 ? `1 ${label} notice shown.` : `${shown} ${label} notices shown.`));
				});
				chipBar.append(chip);
			}
			section.append(chipBar);
		}

		const filtered = selectedBoardCategory === "all"
			? messages
			: messages.filter((m) => (m.category || "general") === selectedBoardCategory);

		for (const message of noticesInOrder(filtered)) {
			const article = element("article", `clm-message-card${message.isPinned ? " is-pinned" : ""}`);
			article.append(noticeBadges(message, { files: true }));
			const heading = message.title ? element("h2", "clm-message-title", message.title) : null;
			if (heading) article.append(heading);
			const characters = Array.from(message.body);
			const isLong = characters.length > 280;
			const words = isLong ? `${characters.slice(0, 280).join("").trimEnd()}…` : message.body || noticeFilesText(message.attachments);
			if (words) article.append(element("p", "clm-message-body", words));
			article.append(
				element("p", "clm-message-from", `From ${message.authorName}`),
				element("p", "clm-message-time", `Sent ${formatMessageTime(message.createdAt)}${message.isStanding ? " · Standing notice" : ""}`)
			);
			const change = noticeProposals.changeButton(message);
			// A short notice without files is all here already.
			if (isLong || message.attachments.length > 0) {
				const open = element("button", "clm-board-open-btn", message.attachments.length === 0 ? "Read the whole notice" : "Open notice and files");
				open.type = "button";
				if (message.title) open.setAttribute("aria-label", `${open.textContent}: ${message.title}`);
				open.dataset.clmOverviewControl = `notice-${message.id}`;
				let read = isNoticeOpened(overviewMarks.openedNotices, message);
				open.addEventListener("click", () => {
					openNoticeDialog(message, open);
					if (!read) article.append(noticeReadMark());
					read = true;
				});
				if (change) {
					const actions = element("div", "clm-notice-actions");
					actions.append(open, change);
					article.append(actions);
				} else article.append(open);
				if (read) article.append(noticeReadMark());
			} else {
				if (change) article.append(change);
				// The person's own is never new, so there is nothing to mark.
				if (!message.mine) {
					article.append(isNoticeOpened(overviewMarks.openedNotices, message)
						? noticeReadMark()
						: noticeReadButton(message, heading ?? article, article));
				}
			}
			section.append(article);
		}
		return section;
	}

	function publicTalkTitleText(talk) {
		const title = talk.title.trim() || "Title to be announced";
		return talk.talkNumber === null ? title : `No. ${talk.talkNumber} · ${title}`;
	}

	/** What the dialog's title, "Public talk: Carl Speaker", does not say about the speaker; null for nothing. */
	function publicTalkSpeakerLine(talk) {
		if (talk.livestream) return null;
		const words = talk.speakerName.trim() === "" ? "Speaker to be announced" : talk.isLocal ? "" : "Visiting speaker";
		return words === "" ? null : element("p", "clm-public-talk-speaker", words);
	}

	/** Hospitality for the speaker: the first offer wins, and everyone else sees that it is arranged. */
	function hospitalityNodes(talk, dateLabel, opener) {
		const hospitality = talk.hospitality;
		const online = offlineSnapshotSavedAt === null;
		const text = (words) => element("p", "clm-public-talk-hospitality", words);
		if (hospitality.mine) {
			return [
				text("You are providing hospitality. Thank you!"),
				online ? hospitalityButton(talk, false, "Withdraw hospitality", dateLabel, opener) : null,
			];
		}
		if (hospitality.arranged) return [text("Hospitality is arranged.")];
		if (hospitality.canOffer) {
			return [
				// Only some groups may offer (since plugin 0.1.192), this person's among them.
				hospitality.groups.length ? text(OWN_GROUP_HOSPITALITY_TEXT) : null,
				text("Would you like to take the speaker for coffee or a meal?"),
				online ? hospitalityButton(talk, true, "Provide hospitality", dateLabel, opener) : null,
			];
		}
		return hospitality.groups.length ? [text(hospitalityGroupsText(hospitality.groups))] : [];
	}

	/** opener: what the focus goes back to when the button itself goes with the dialog it is in. */
	function hospitalityButton(talk, offer, label, dateLabel = "", opener = null) {
		const button = element("button", "clm-button", label);
		button.type = "button";
		button.dataset.clmOverviewControl = "hospitality";
		button.dataset.clmScheduleControl = `hospitality:${talk.id}`;
		const speaker = String(talk.speakerName ?? "").trim();
		const dateText = String(dateLabel ?? "").trim();
		const context = speaker && dateText
			? `${speaker}, ${dateText}`
			: speaker || dateText;
		if (context) button.setAttribute("aria-label", accessibleLabel(label, context));
		button.addEventListener("click", () => {
			changeHospitality(talk, offer, opener ?? button).catch(() => {});
		});
		return button;
	}

	/** A host outside the named groups (who offered before they were named) couldn't offer again. */
	function withdrawPrompt(hospitality) {
		if (!hospitality.canOffer && hospitality.groups.length) {
			return `Withdraw from providing hospitality? ${hospitalityGroupsText(hospitality.groups)} ${NO_OFFER_AFTER_WITHDRAW_TEXT}`;
		}
		return "Withdraw from providing hospitality? Someone else will then be able to offer.";
	}

	async function changeHospitality(talk, offer, opener = null) {
		const prompt = offer
			? "Offer to provide hospitality for the visiting speaker? The coordinator will see your name."
			: withdrawPrompt(talk.hospitality);
		await openParticipantConfirmDialog({
			title: offer ? "Provide hospitality?" : "Withdraw hospitality offer?",
			body: prompt,
			confirmLabel: offer ? "Offer hospitality" : "Withdraw offer",
			danger: !offer,
			opener,
			onConfirm: async ({ close }) => {
				setBusy(true);
				let reload = false;
				let failure = "";
				try {
					const connection = await usableConnection();
					if (!connection) throw new Error("This web app needs to be paired.");
					const response = await authenticatedJson(
						"POST",
						`public-talks/${talk.id}/hospitality`,
						{},
						{ offer },
						connection.deviceId
					);
					const hospitality = parsePublicTalkHospitality(response?.hospitality);
					if (currentNextTalk?.id === talk.id) currentNextTalk = Object.freeze({ ...currentNextTalk, hospitality });
					close();
					if (currentOverview) redrawOverviewKeepingFocus();
					// The same talk on the Schedule tab.
					if (currentSchedule?.publicTalks.some((scheduled) => scheduled.id === talk.id)) {
						currentSchedule = Object.freeze({
							...currentSchedule,
							publicTalks: Object.freeze(currentSchedule.publicTalks.map((scheduled) => (
								scheduled.id === talk.id ? Object.freeze({ ...scheduled, hospitality }) : scheduled
							))),
						});
						redrawScheduleKeepingFocus();
					}
					setMessage(
						offer
							? "Thank you. The coordinator can see that you'll provide hospitality."
							: "You are no longer providing hospitality.",
						"success"
					);
					refreshOwnAssignments(connection).catch(() => {});
				} catch (error) {
					close();
					failure = error instanceof Error ? error.message : "The hospitality offer could not be saved.";
					setMessage(failure, "error", true);
					// Someone may have offered first, or the groups who may offer changed: show what is current.
					reload = error?.status === 409 || (error?.status === 403 && error?.code === "clm_hospitality_group_only");
				} finally {
					setBusy(false);
				}
				if (reload) {
					if (activeView === "schedule") {
						await loadSchedule();
						if (currentSchedule) setMessage(failure, "error", true);
						return;
					}
					await loadAssignments();
					// Keep the reason on screen rather than the reload's "Updated" note.
					if (currentOverview) setMessage(failure, "error", true);
				}
			},
		});
	}

	const hallDutyLabels = Object.freeze({ cleaning: "Hall cleaning", gardening: "Gardening" });

	function hallWeekText(weekStart, timezone) {
		return `${formatSiteDate(weekStart, timezone, false)} to ${formatSiteDate(shiftIsoDate(weekStart, 6), timezone, false)}`;
	}

	/**
	 * A list of the Hall cleaning page. When the page is drawn again, what was chosen in the one
	 * before it (see hallChoices) stays chosen, also what this plan no longer offers: WordPress then
	 * says why it cannot be saved. A first week of the pattern that is over is not kept. clash: a duty
	 * that was changed elsewhere too, and not to the same.
	 */
	function keepHallChoice(control, chosen) {
		const { name, select } = control;
		select.dataset.clmOverviewControl = `hall-${name}`;
		hallControls.push(control);
		const before = chosen.get(name);
		if (!before) return;
		control.clash = Boolean(control.weekStart) && (before.clash || control.initial !== before.initial);
		if (!Array.from(select.children).some((option) => option.value === before.choice)) {
			if (name === "from") return;
			const option = document.createElement("option");
			option.value = before.choice;
			option.textContent = before.text;
			select.append(option);
		}
		select.value = before.choice;
	}

	/** The plan, for the Coordinator and cleaning coordinators to change. chosen: see hallChoices. */
	function hallDutyEditorSection(plan, overview, chosen) {
		const section = element("section", "clm-hall-plan");
		section.setAttribute("aria-labelledby", "clm-hall-plan-title");
		const heading = element("h2", "clm-section-title", "Plan hall cleaning and gardening");
		heading.id = "clm-hall-plan-title";
		section.append(heading);
		const help = element(
			"p",
			"clm-hall-plan-help",
			plan.congregations === null
				? `Choose a group for each week, or ${plan.sharedCongregation} when they do it and we are not assigned.`
				: plan.congregations.length === 0
					? "Choose a group for each week. To give weeks to another congregation at the hall, ask the Coordinator to list it in WordPress under Settings & Privacy."
					: "Choose one of our groups for each week, or the congregation at the hall that does it when we are not assigned."
		);
		section.append(help);
		const list = element("div", "clm-hall-plan-weeks");
		for (const week of plan.weeks) {
			const row = element("fieldset", "clm-hall-plan-week");
			const legend = element("legend", "", hallWeekText(week.weekStart, overview.timezone));
			if (week.weekStart === plan.thisWeek) legend.textContent += " (this week)";
			row.append(legend);
			for (const duty of HALL_DUTIES) {
				const saved = week[duty];
				const choice = hallDutyChoice(saved);
				const label = element("label", "clm-hall-plan-choice");
				const select = document.createElement("select");
				select.className = "clm-hall-plan-select";
				for (const [value, text] of hallDutyOptions(plan, saved)) {
					const option = document.createElement("option");
					option.value = value;
					option.textContent = text;
					option.selected = value === choice;
					select.append(option);
				}
				select.value = choice;
				keepHallChoice({ name: `${week.weekStart}-${duty}`, weekStart: week.weekStart, duty, select, initial: choice }, chosen);
				label.append(element("span", "", hallDutyLabels[duty]), select);
				row.append(label);
			}
			list.append(row);
		}
		const save = element("button", "clm-button clm-button--primary", "Save hall cleaning plan");
		save.type = "button";
		save.dataset.clmOverviewControl = "hall-save";
		save.addEventListener("click", () => {
			saveHallDuties().catch(() => {});
		});
		section.append(list, save);
		// The rotation helper and the rota PDF need a server that knows the hall's congregations.
		if (plan.congregations !== null) section.append(hallFillSection(plan, overview, chosen), hallRotaShareSection(plan));
		return section;
	}

	function hallSelect(options, value) {
		const select = document.createElement("select");
		select.className = "clm-hall-fill-select";
		for (const [optionValue, text] of options) {
			const option = document.createElement("option");
			option.value = optionValue;
			option.textContent = text;
			select.append(option);
		}
		select.value = value;
		return select;
	}

	/** Fill unplanned weeks with groups and congregations taking turns. */
	function hallFillSection(plan, overview, chosen) {
		const section = element("fieldset", "clm-hall-plan-week clm-hall-fill");
		section.append(element("legend", "", "Fill weeks with a pattern"));
		section.append(element("p", "clm-hall-plan-help", "Choose who takes turns, in order. Each week takes the next turn, starting again at the top. Only duties that are not planned yet are filled."));
		const firstOpen = plan.weeks.find((week) => week.cleaning === null || week.gardening === null);
		const from = hallSelect(plan.weeks.map((week) => [week.weekStart, hallWeekText(week.weekStart, overview.timezone)]), (firstOpen || plan.weeks[0] || { weekStart: plan.from }).weekStart);
		const weeks = hallSelect([4, 8, 13, 26, 52].map((count) => [String(count), `${count} weeks`]), "8");
		const duties = hallSelect([["both", "Cleaning and gardening"], ["cleaning", "Hall cleaning only"], ["gardening", "Gardening only"]], "both");
		for (const [name, select] of Object.entries({ from, weeks, duties })) keepHallChoice({ name, select, initial: select.value }, chosen);
		const turnOptions = hallDutyOptions(plan, null, "—").filter(([value]) => value !== "shared");
		const turns = element("div", "clm-hall-fill-turns");
		const turnSelects = [];
		const addTurn = element("button", "clm-button", "Add a turn");
		addTurn.type = "button";
		addTurn.dataset.clmOverviewControl = "hall-add-turn";
		const appendTurn = () => {
			if (turnSelects.length >= HALL_PATTERN_MAX) return;
			const turn = element("label", "clm-hall-plan-choice");
			const select = hallSelect(turnOptions, "");
			// Two are there from the start; one more is a change of its own, so its choice starts as none.
			keepHallChoice({ name: `turn-${turnSelects.length}`, select, initial: turnSelects.length < 2 ? "" : null }, chosen);
			turnSelects.push(select);
			turn.append(element("span", "", `Turn ${turnSelects.length}`), select);
			turns.append(turn);
			addTurn.disabled = turnSelects.length >= HALL_PATTERN_MAX;
		};
		appendTurn();
		appendTurn();
		while (chosen.has(`turn-${turnSelects.length}`)) appendTurn();
		addTurn.addEventListener("click", appendTurn);
		const fill = element("button", "clm-button", "Fill unplanned weeks");
		fill.type = "button";
		fill.dataset.clmOverviewControl = "hall-fill";
		fill.addEventListener("click", () => {
			let body;
			try {
				body = hallFillRequest(from.value, weeks.value, duties.value, turnSelects.map((select) => select.value));
			} catch (error) {
				setMessage(errorText(error, "Check the pattern."), "error", true);
				return;
			}
			fillHallDuties(body).catch(() => {});
		});
		const label = (text, control) => {
			const wrapper = element("label", "clm-hall-plan-choice");
			wrapper.append(element("span", "", text), control);
			return wrapper;
		};
		section.append(label("First week", from), label("How many weeks", weeks), label("Duties", duties), turns, addTurn, fill);
		return section;
	}

	async function fillHallDuties(body) {
		setBusy(true);
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			const response = await authenticatedJson("POST", "hall-duties/fill", {}, body, connection.deviceId);
			const filled = Number.isInteger(response?.filled) ? response.filled : 0;
			takeChangedHallDuties(await authenticatedJson("GET", "hall-duties", {}, null, connection.deviceId));
			redrawHallPlan();
			setMessage(filled === 0
				? "Nothing was filled: those weeks were already planned."
				: `Filled ${filled === 1 ? "1 duty" : `${filled} duties`}. Weeks already planned kept their choice.`, "success", true);
		} catch (error) {
			setMessage(errorText(error, "The weeks could not be filled."), "error", true);
		} finally {
			setBusy(false);
		}
	}

	/** Share the rota as a PDF with congregation names only, for the other congregations. */
	function hallRotaShareSection(plan) {
		const section = element("div", "clm-hall-rota-share");
		const share = element("button", "clm-button", hallRotaShare.buttonLabel());
		share.type = "button";
		share.dataset.clmOverviewControl = "hall-rota";
		const status = element("p", "clm-hall-plan-help");
		status.setAttribute("role", "status");
		status.setAttribute("aria-live", "polite");
		share.addEventListener("click", () => {
			shareHallRota(plan, share, status).catch(() => {});
		});
		section.append(element("p", "clm-hall-plan-help", "The PDF lists the next 26 weeks with congregation names only, never our groups, so it can go to the other congregations at the hall."), share, status);
		return section;
	}

	async function shareHallRota(plan, button, status) {
		await hallRotaShare.share({
			button,
			status,
			fetchPdf: async () => {
				const connection = await usableConnection();
				if (!connection) throw new Error("This web app needs to be paired.");
				return authenticatedFile(
					"hall-duties/rota-pdf",
					{ weeks: "26" },
					"application/pdf",
					MAX_TERRITORY_RECORD_PDF_BYTES,
					connection.deviceId
				);
			},
			validateBytes: (bytes) => {
				if (!isPdfBytes(bytes)) throw new Error("The rota is not a valid PDF.");
			},
			resolveFilename: ({ disposition }) => {
				const named = /filename="(clm-hall-rota-[0-9-]{10}-[0-9]{1,2}-weeks?\.pdf)"/.exec(disposition);
				return named ? named[1] : `clm-hall-rota-${plan.thisWeek}-26-weeks.pdf`;
			},
			onError: (error, { stale }) => {
				if (stale) return;
				setMessage(errorText(error, "The rota could not be prepared."), "error", true);
			},
		});
	}

	async function saveHallDuties() {
		const choices = hallControls.filter((item) => item.weekStart && item.select.value !== item.initial);
		const changed = [...new Set(choices.map((item) => item.weekStart))];
		if (changed.length === 0) {
			setMessage("Nothing has changed in the hall cleaning plan.", "info", true);
			return;
		}
		const weeks = changed.map((weekStart) => {
			// WordPress takes both duties of a week: one not touched goes as the newest plan has it.
			const planned = currentHallDuties.weeks.find((entry) => entry.weekStart === weekStart);
			const week = { weekStart };
			for (const duty of HALL_DUTIES) {
				const choice = choices.find((item) => item.weekStart === weekStart && item.duty === duty);
				week[duty] = hallDutyRequestValue(choice ? choice.select.value : hallDutyChoice(planned[duty]));
			}
			return week;
		});
		setBusy(true);
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			takeChangedHallDuties(await authenticatedJson("PUT", "hall-duties", {}, { weeks }, connection.deviceId));
			redrawHallPlan();
			setMessage(changed.length === 1 ? "Saved 1 week of the hall cleaning plan." : `Saved ${changed.length} weeks of the hall cleaning plan.`, "success", true);
		} catch (error) {
			setMessage(error instanceof Error ? error.message : "The hall cleaning plan could not be saved.", "error", true);
		} finally {
			setBusy(false);
		}
	}

	/* The public talk outlines a person can give, for a brother who may suggest them. */

	function outlinesOffered() {
		return offlineSnapshotSavedAt === null && outlineSuggestionFlags.enabled && outlineSuggestionFlags.approved;
	}

	async function loadOutlines() {
		if (!(outlinesContent instanceof HTMLElement)) return;
		outlinesRead += 1;
		const read = outlinesRead;
		outlineBoxes = [];
		outlinesContent.replaceChildren(element("p", "clm-empty-state", "Loading talk outlines…"));
		try {
			const data = await selfServiceRequest("GET", "my-public-talk-outlines", null, "Outlines could not be loaded.");
			if (data === null || read !== outlinesRead) return;
			outlinesContent.replaceChildren(outlineChooser(data));
		} catch (error) {
			if (read !== outlinesRead) return;
			renderLoadErrorState(
				outlinesContent,
				errorText(error, "Outlines could not be loaded."),
				() => loadOutlines().then(() => {
					if (activeView === "outlines") focusViewTitle();
				}),
				{ doc: document, title: "Outlines could not be loaded" }
			);
		}
	}

	/** Ticks changed and not sent: a refresh leaves them as they are. */
	function outlinesChanged() {
		return outlineBoxes.some(({ box, sent }) => box.checked !== sent);
	}

	let clearOutlineFilterStatus = () => {};

	function outlineChooser(data) {
		clearOutlineFilterStatus();
		const section = element("section", "clm-outlines");
		section.setAttribute("aria-label", "Your public talk outlines");
		const outlines = Array.isArray(data?.outlines) ? data.outlines : [];
		const selected = new Set(Array.isArray(data?.selected) ? data.selected : []);
		const pending = Array.isArray(data?.pending) ? data.pending : null;
		const boxes = outlines.filter((outline) => outline && outline.active !== false).map((outline) => {
			const box = document.createElement("input");
			box.type = "checkbox";
			box.checked = selected.has(outline.id);
			box.dataset.outlineId = String(outline.id);
			const label = element("label", "clm-outlines-choice", ` ${outline.number}. ${outline.title}`);
			label.prepend(box);
			return { box, label, sent: box.checked };
		});
		outlineBoxes = boxes;
		const filterStatus = createFilterStatusRegion(document);
		clearOutlineFilterStatus = filterStatus.clear;
		const filter = document.createElement("input");
		filter.type = "search";
		// The label above says what the box is for; this says what can be typed.
		filter.placeholder = "Number or title";
		filter.addEventListener("input", () => {
			const query = filter.value.trim().toLowerCase();
			let visibleCount = 0;
			for (const item of boxes) {
				const hide = query !== "" && !item.label.textContent.toLowerCase().includes(query);
				item.label.hidden = hide;
				if (!hide) visibleCount += 1;
			}
			filterStatus.announceCount(visibleCount, "outline", "outlines", "No outlines match.", query !== "");
		});
		const save = element("button", "clm-button clm-button--primary", pending ? "Replace pending suggestion" : "Send to the overseer");
		save.type = "button";
		save.addEventListener("click", () => {
			save.disabled = true;
			submitOutlineSuggestion(boxes.map((item) => item.box).filter((box) => box.checked).map((box) => box.dataset.outlineId))
				.then(() => {
					for (const item of boxes) item.sent = item.box.checked;
					setMessage("Sent. The overseer will accept or reject it.", "success", true);
				})
				.catch((error) => {
					save.disabled = false;
					setMessage(error instanceof Error ? error.message : "The suggestion could not be sent.", "error", true);
				});
		});
		section.append(
			element("p", "", "Choose the outlines you can give. Nothing changes until the public talk overseer accepts the list."),
			labeledControl("Search outlines", filter),
			filterStatus.node,
			...boxes.map((item) => item.label),
			save
		);
		if (pending) section.append(element("p", "", "A suggestion is already waiting. Sending replaces it."));
		return section;
	}

	async function submitOutlineSuggestion(outlineIds) {
		const connection = await usableConnection();
		if (!connection) throw new Error("This web app needs to be paired.");
		await authenticatedJson("POST", "my-public-talk-outlines", {}, { outlineIds }, connection.deviceId);
	}

	function offlineBanner(savedAtMs, detailText) {
		const banner = element("aside", "clm-offline-banner");
		banner.setAttribute("role", "status");
		const when = formatSavedCopyTime(savedAtMs);
		banner.append(
			element("strong", "clm-offline-banner-title", when ? `Saved copy (${when})` : "Saved copy"),
			element("p", "clm-offline-banner-text", detailText)
		);
		return banner;
	}

	/** The card that asks for the family's emergency information, or null when nobody asks. */
	function emergencyRequestCard() {
		const request = currentProfile?.emergencyInfoRequest ?? null;
		return request && emergencyInfoRequestCard(document, request, { onOpen: openParticipantEmergencyDialog });
	}

	/**
	 * The family has answered: saved or confirmed here, or by somebody else in it. The card goes
	 * now and not at the next refresh, and WordPress has taken the notice about it out of the
	 * unread ones, so the Inbox is read again.
	 */
	function endEmergencyRequest() {
		emergencyRequestAnswers += 1;
		if (currentProfile?.emergencyInfoRequest) {
			currentProfile = { ...currentProfile, emergencyInfoRequest: null };
			if (currentOverview) redrawOverviewKeepingFocus();
		}
		rereadInboxWithRequests().catch(() => {});
	}

	/** Reads GET me for a request the Inbox knows of and the profile read last does not. */
	async function readEmergencyRequest() {
		const deviceId = currentProfile?.deviceId ?? null;
		if (!deviceId || currentProfile.emergencyInfoRequest) return;
		const generation = selfServiceGeneration;
		const answers = emergencyRequestAnswers;
		const raw = await authenticatedJson("GET", "me", {}, null, deviceId, OFFLINE_READ_TIMEOUT_MS);
		const { emergencyInfoRequest } = validateProfile(raw, deviceId);
		if (generation !== selfServiceGeneration || answers !== emergencyRequestAnswers || !currentProfile || !emergencyInfoRequest) return;
		currentProfile = { ...currentProfile, emergencyInfoRequest };
		if (currentOverview) redrawOverviewKeepingFocus();
	}

	/** An alert that asks for the family's emergency information: the Overview, and the form over it. */
	function openEmergencyFromAlert() {
		showView("overview");
		focusViewTitle();
		const cardButton = descendantsOf(overviewContent).find((node) => node.dataset?.clmOverviewControl === "emergency-info-request");
		openParticipantEmergencyDialog(cardButton ?? participantTitle, { checkRequest: true });
	}

	function renderOverview(overview) {
		if (!(overviewContent instanceof HTMLElement)) return;
		const offline = offlineSnapshotSavedAt !== null;
		const nextPart = overviewNextPart(overview);
		const offer = notificationOfferController?.currentCard() ?? null;
		const entries = comingUpEntries(nextPart, overview);
		const comingUp = comingUpSection(entries, overview);
		const header = overviewHeader(nextPart, overview, entries);
		if (offline) header.prepend(overviewSavedCopyNote(document, formatSavedCopyTime(offlineSnapshotSavedAt)));
		overviewContent.replaceChildren(...[
			// First, and directly in the page's content: the top bar is navy only then.
			header,
			topNoticeCards.draw(currentMessages, offline ? "saved" : "", activeView === "overview"),
			// Never over the saved copy: turning them on needs WordPress.
			offline ? null : offer,
			offline ? null : emergencyRequestCard(),
			toDoSection(overview),
			comingUp ?? (scheduleUnavailable ? null : fullScheduleLink()),
		].filter(Boolean));
		syncBrowserBar();
	}

	/** Puts the card that offers notifications under the header and the notices, where a redraw has it too. */
	function placeNotificationOffer(card) {
		if (!(overviewContent instanceof HTMLElement)) return;
		const shown = Array.from(overviewContent.children).filter((node) => node !== card);
		const above = shown.slice(0, String(shown[1]?.className).includes("clm-top-notices") ? 2 : 1);
		const last = above.at(-1);
		if (!last) overviewContent.append(card);
		else if (typeof last.after === "function") last.after(card);
		else overviewContent.replaceChildren(...above, card, ...shown.slice(above.length));
	}

	/** Draws a part of the page again, keeping the focus on the control it was on (or on what took its place). */
	function redrawKeepingFocus(content, draw) {
		if (!(content instanceof HTMLElement)) return;
		const active = typeof document !== "undefined" ? document.activeElement : null;
		const inside = Boolean(active) && descendantsOf(content).includes(active);
		const name = inside ? active.dataset?.clmOverviewControl : "";
		draw();
		if (!inside) return;
		const after = descendantsOf(content);
		const same = after.includes(active) ? active : name && after.find((node) => node.dataset?.clmOverviewControl === name);
		if (same) same.focus({ preventScroll: true });
		else focusViewTitle();
	}

	function redrawOverviewKeepingFocus() {
		redrawKeepingFocus(overviewContent, () => renderOverview(currentOverview));
	}

	/**
	 * The page came back on a later day: what is next, and "in 2 days", move on with it. WordPress's
	 * own answers (the notices a part takes, a report that is due) wait for the next refresh.
	 */
	function moveOverviewToToday() {
		if (!currentOverview || adminHandedOver) return;
		const moved = rebaseAssignmentOverview(currentOverview);
		if (moved.today === currentOverview.today) return;
		currentOverview = moved;
		redrawOverviewKeepingFocus();
		if (activeView === "more") renderMoreMenu();
	}

	/** The phone's own bar in the colour of the page's top bar: navy over the Overview's header. */
	function syncBrowserBar() {
		const navy = activeView === "overview" && currentOverview !== null;
		matchBrowserBar(document, shellConnected ? (navy ? "navy" : "bar") : "");
	}

	/* What this device remembers for the Overview: the notices opened on it, each with a short code
	 * for what it said (see noticeFingerprint in ./core), which are not new any more; the month the
	 * report row is hidden for, and for an administrator "Reports missing"; and the month a report was
	 * still due for, so that the row is there at once at the next start. Kept beside the connection and
	 * for its device only, so a new connection starts without them; never a word of a notice or a
	 * report, and no name. */

	function emptyOverviewMarks(deviceId) {
		return { deviceId, openedNotices: new Map(), reportHiddenFor: "", missingReportsHiddenFor: "", reportDueFor: "" };
	}

	/** Before the first drawing. When they cannot be read, every notice counts as not opened yet. */
	async function loadOverviewMarks(deviceId) {
		if (overviewMarks.deviceId === deviceId) return;
		const marks = emptyOverviewMarks(deviceId);
		try {
			const saved = await readStoreValue(overviewMarksKey, "The Overview's marks could not be read.");
			if (saved?.deviceId === deviceId) {
				marks.openedNotices = readOpenedNotices(saved.openedNotices);
				if (typeof saved.reportHiddenFor === "string") marks.reportHiddenFor = saved.reportHiddenFor;
				if (typeof saved.missingReportsHiddenFor === "string") marks.missingReportsHiddenFor = saved.missingReportsHiddenFor;
				if (typeof saved.reportDueFor === "string") marks.reportDueFor = saved.reportDueFor;
			}
		} catch {
			// Nothing is remembered.
		}
		// Read twice at once (a refresh, and "Try again" on the Notice board): what was marked since stays.
		if (overviewMarks.deviceId !== deviceId) overviewMarks = marks;
	}

	/** Written only while the connection they belong to is still the saved one; best effort. */
	async function saveOverviewMarks() {
		const { deviceId, openedNotices } = overviewMarks;
		if (deviceId === null) return;
		const marks = { ...overviewMarks, openedNotices: [...openedNotices] };
		try {
			await runStoreWrite("The Overview's marks could not be saved.", (store) => {
				const request = store.get(connectionKey);
				request.onsuccess = () => {
					if (request.result?.deviceId === deviceId) store.put(marks, overviewMarksKey);
				};
			}, null);
		} catch {
			// They still hold until the app is closed.
		}
	}

	/** With the connection they belong to. */
	async function forgetOverviewMarks() {
		overviewMarks = emptyOverviewMarks(null);
		try {
			await runStoreWrite("The Overview's marks could not be erased.", (store) => {
				store.delete(overviewMarksKey);
			});
		} catch {
			// Another connection does not use them: they are for one device only.
		}
	}

	/** GET messages, for takeMessages: { read, raw }, with raw null and the error when it did not answer. */
	function askMessages(deviceId) {
		messageReads += 1;
		const read = messageReads;
		return authenticatedJson("GET", "messages", { board: "1" }, null, deviceId, OFFLINE_READ_TIMEOUT_MS)
			.then((raw) => {
				if (read > messagesRead) readPinnedFiles(deviceId, raw);
				return { read, raw };
			}, (error) => ({ read, raw: null, error }));
	}

	/** The pinned notice's files, as soon as its notice is known: the page is drawn only once the other answers are there too. */
	function readPinnedFiles(deviceId, raw) {
		let notices;
		try {
			notices = parseCongregationMessages(raw);
		} catch {
			return;
		}
		readAndSavePinnedFiles(deviceId, notices, noticePreviews.read).catch(() => {});
	}

	/**
	 * Takes in an answer of askMessages. Without one the notices already there stay, and the board
	 * says that they may be old. One asked for before the answer that is here (a refresh that ends
	 * after a tapped alert has read them again) changes nothing. What was opened is remembered only
	 * for the notices still showing.
	 */
	function takeMessages({ read, raw }) {
		if (read < messagesRead) return;
		if (raw === null) {
			messagesFailed = true;
			messagesFailedRead = read;
			return;
		}
		messagesRead = read;
		messagesAnswer = raw;
		// Whether this person sends notices for approval.
		noticeProposals.take(raw);
		try {
			currentMessages = parseCongregationMessages(raw);
			messagesKnown = true;
		} catch {
			currentMessages = [];
			messagesKnown = false;
		}
		// A later look failed, so a notice may be missing here too.
		messagesFailed = !messagesKnown || read < messagesFailedRead;
		if (!messagesKnown) return;
		const opened = openedNoticesNow(overviewMarks.openedNotices, currentMessages);
		if (opened === overviewMarks.openedNotices) return;
		overviewMarks.openedNotices = opened;
		saveOverviewMarks();
	}

	/** Opened, or marked as read: it is not new any more, until it says something else. */
	function markNoticeOpened(message) {
		const fingerprint = noticeFingerprint(message);
		if (overviewMarks.openedNotices.get(message.id) === fingerprint) return;
		overviewMarks.openedNotices.set(message.id, fingerprint);
		saveOverviewMarks();
	}

	/**
	 * One GET /reports at a time: opening the Report view while the Overview's own read of them is on
	 * its way waits for the same answer. afterSend never does, since an answer already on its way may
	 * be older than what was just sent: who waits for that one gets the newer answer. Null when an
	 * answer to a report sent meanwhile was newer, or the views were cleared: nothing is left to do.
	 */
	function fetchReports({ afterSend = false } = {}) {
		if (reportsFetch && !afterSend) return reportsFetch;
		reportReads += 1;
		const read = reportReads;
		const newer = () => (reportsFetch === request ? null : reportsFetch);
		const request = authenticatedJson("GET", "reports", {}, null, currentProfile?.deviceId ?? null, OFFLINE_READ_TIMEOUT_MS)
			.then(
				(raw) => (read === reportReads ? validReportOverview(raw) : newer()),
				(error) => {
					if (read !== reportReads) return newer();
					throw error;
				}
			)
			.finally(() => {
				if (reportsFetch === request) reportsFetch = null;
			});
		reportsFetch = request;
		return request;
	}

	/** Takes in what GET reports said, for the report row in To do. */
	function takeReports(reports) {
		reportReads += 1;
		const rowNow = () => JSON.stringify(currentOverview && reportRowWords(currentOverview));
		const before = rowNow();
		currentReports = reports;
		rememberReportDue(reports);
		if (currentOverview && rowNow() !== before) redrawOverviewKeepingFocus();
	}

	/** The month a report is still to be sent for, so the next start shows the row at once. */
	function rememberReportDue(reports) {
		const due = reports.people.flatMap((person) => person.reports).find((entry) => entry.due && entry.report === null);
		const month = due ? `${due.year}-${String(due.month).padStart(2, "0")}` : "";
		if (overviewMarks.reportDueFor === month) return;
		overviewMarks.reportDueFor = month;
		saveOverviewMarks();
	}

	/**
	 * After a refresh, on its own and without a word: whether a report is still to be sent. The
	 * Report view reads them itself, so not while it shows them. Without an answer the row stays as
	 * it was.
	 */
	async function readReportsQuietly(generation) {
		if (generation !== assignmentsRefreshGeneration || (activeView === "report" && reportOwnSection === null)) return;
		try {
			const reports = await fetchReports();
			// Null: read, sent or cleared meanwhile, so what is known is newer.
			if (reports !== null && generation === assignmentsRefreshGeneration) takeReports(reports);
		} catch (error) {
			if (generation === assignmentsRefreshGeneration) await endViewsIfConnectionEnded(error, "Your reports could not be loaded.");
		}
	}

	/* The Notice board: every notice for this person, opened or not. */

	const NOTICES_LOADING = "Loading notices…";
	const TASK_CARDS_LOADING = "Loading task cards…";

	function renderNotices() {
		if (!(noticesContent instanceof HTMLElement)) return;
		const offline = offlineSnapshotSavedAt !== null;
		if (messagesFailed && currentMessages.length === 0 && !offline) {
			renderLoadErrorState(
				noticesContent,
				"The notices could not be loaded. Check your connection and try again.",
				() => reloadNotices(),
				{ doc: document, title: "Notices could not be loaded", focusAlert: false }
			);
			noticesContent.append(noticeProposals.node);
			return;
		}
		const nodes = offline
			? [offlineBanner(offlineSnapshotSavedAt, "You are offline. Reconnect and refresh for the latest notices.")]
			: [];
		// The notices from before (perhaps the saved ones) stay, and the page says that they may be old.
		if (messagesFailed && !offline) {
			const failed = element("div");
			renderLoadErrorState(
				failed,
				"The notices could not be refreshed, so a new one may be missing. Check your connection and try again.",
				() => reloadNotices(),
				{ doc: document, title: "Notices could not be refreshed", focusAlert: false }
			);
			nodes.push(failed);
		}
		// Hidden while there is nothing in it, as for everybody who is not an elder.
		nodes.push(noticeProposals.node);
		if (currentMessages.length > 0) nodes.push(messagesSection(currentMessages));
		// Not every notice is kept on this device, so an empty saved copy does not say there are none.
		else if (offline) nodes.push(element("p", "clm-empty-state", "No notices are saved on this device."));
		else nodes.push(element("p", "clm-empty-state", messagesKnown ? "No notices are showing." : NOTICES_LOADING));
		noticesContent.replaceChildren(...nodes);
	}

	/**
	 * Reads the notices alone, and draws them. Answers false when the views they were for are gone;
	 * a refresh under way since then brings them itself.
	 */
	async function readNoticesAgain() {
		const generation = assignmentsRefreshGeneration;
		// After a refresh that failed there is no profile, and what was opened is not known either.
		const deviceId = currentProfile?.deviceId ?? (await usableConnection().catch(() => null))?.deviceId ?? null;
		const answer = await askMessages(deviceId);
		if (generation !== assignmentsRefreshGeneration) return false;
		if (answer.error && await endViewsIfConnectionEnded(answer.error, "The notices could not be loaded.")) return false;
		if (deviceId !== null) {
			holdNoticeProposalsFor(deviceId);
			await loadOverviewMarks(deviceId);
		}
		if (generation !== assignmentsRefreshGeneration) return false;
		takeMessages(answer);
		if (currentOverview) redrawOverviewKeepingFocus();
		if (activeView === "notices") renderNotices();
		return true;
	}

	/** "Try again" on the Notice board. */
	async function reloadNotices() {
		if (!await readNoticesAgain() || activeView !== "notices") return;
		// The button that was tapped is gone.
		focusViewTitle();
		readNoticeProposals();
	}

	/** Reads what waits for approval, once the board has said that this person sends notices for approval. */
	function readNoticeProposals() {
		noticeProposals.load().catch(() => {});
	}

	/**
	 * What an elder wrote belongs to the connection it was written on. Another one (paired in
	 * another tab meanwhile) starts without it, and without a form that is still open.
	 */
	function holdNoticeProposalsFor(deviceId) {
		if (noticeProposalsDeviceId === deviceId) return;
		if (noticeProposalsDeviceId !== null) {
			noticeProposals.clear();
			noticePreviews.clear();
			if (activeView === "notices") closeParticipantDialog({ restoreFocus: false });
		}
		noticeProposalsDeviceId = deviceId;
	}

	/**
	 * A tapped alert about a notice: the Notice board, its notices read again first, since a tap does
	 * not refresh the page and the new one would be missing. An open dialog, and what is typed or
	 * chosen and not sent, stay as they are.
	 */
	async function openNoticesFromAlert({ readAgain = true } = {}) {
		if (dialogOpen() || pageHoldsUnsent()) return;
		if (readAgain) {
			const deviceId = currentProfile?.deviceId;
			const viewAtTap = activeView;
			setMessage(NOTICES_LOADING);
			// Over the saved copy everything is read again: one page alone would be newer than the rest.
			await (offlineSnapshotSavedAt === null ? readNoticesAgain() : loadAssignments());
			if (toastTextNode?.textContent === NOTICES_LOADING) hideConnectedToast();
			// Disconnected, or gone on to something else meanwhile.
			if (!currentProfile || currentProfile.deviceId !== deviceId || privacyNoticeStep || adminHandedOver) return;
			if (activeView !== viewAtTap || dialogOpen() || pageHoldsUnsent()) return;
		}
		showView("notices");
		focusViewTitle();
	}

	/**
	 * Something typed or chosen on the page shown, and not sent, that leaving it would lose. What a
	 * group overseer types on his group's card is not, nor a count on Attendance: both stay in memory.
	 */
	function pageHoldsUnsent() {
		if (activeView === "report") {
			// The application form starts with nothing ticked or chosen.
			if (reportOwnSection !== null) return descendantsOf(reportOwnSection.node).some((node) => node.checked === true);
			return [...reportViewMonths.values()].some((section) => reportFormStates.get(section)?.unsent());
		}
		if (activeView === "hall-cleaning") return hallPlanChanged();
		if (activeView === "outlines") return outlinesChanged();
		return activeView === "territories" && territoryFormOpen();
	}

	/* The hall cleaning plan, for the Coordinator and cleaning coordinators. */

	function hallPlanEditable() {
		return offlineSnapshotSavedAt === null && currentHallDuties?.canEdit === true;
	}

	/** chosen: what was chosen on the page before and is not saved, to stay chosen (see hallChoices). */
	function renderHallCleaning(chosen = new Map()) {
		if (!(hallCleaningContent instanceof HTMLElement)) return;
		hallControls = [];
		hallPlanDrawn = JSON.stringify(currentHallDuties);
		hallCleaningContent.replaceChildren(...(hallPlanEditable() && currentOverview
			? [hallDutyEditorSection(currentHallDuties, currentOverview, chosen)]
			: []));
	}

	/** What is chosen on the page and not saved, a duty of a week or the pattern to fill weeks with, by the list's name. */
	function hallChoices() {
		return new Map(hallControls.filter(({ select, initial }) => select.value !== initial).map(({ name, select, initial, clash }) => [name, {
			choice: select.value,
			initial,
			clash,
			text: Array.from(select.children).find((option) => option.value === select.value)?.textContent ?? "",
		}]));
	}

	/** Choices not saved yet: a refresh leaves them as they are. */
	function hallPlanChanged() {
		return hallChoices().size > 0;
	}

	/**
	 * After a refresh: the page as WordPress has the plan now, with what was chosen here and is not
	 * saved. Answers whether a duty changed here was changed elsewhere too, so that saving puts the
	 * choice made here in place of the other one.
	 */
	function refreshHallCleaning() {
		const chosen = hallChoices();
		// Nothing new, so a list that is open stays open.
		if (chosen.size === 0 || JSON.stringify(currentHallDuties) !== hallPlanDrawn) {
			redrawKeepingFocus(hallCleaningContent, () => renderHallCleaning(chosen));
		}
		return [...hallChoices().values()].some(({ clash }) => clash);
	}

	/** GET hall-duties, for takeHallDuties: { read, raw }, or { read, error } when it did not answer. */
	function askHallDuties(deviceId) {
		hallDutyReads += 1;
		const read = hallDutyReads;
		return authenticatedJson("GET", "hall-duties", {}, null, deviceId, OFFLINE_READ_TIMEOUT_MS)
			.then((raw) => ({ read, raw }), (error) => ({ read, error }));
	}

	/**
	 * Takes in an answer of askHallDuties. Refused, or not known to an older WordPress, there is no
	 * plan. Any other failure (a slow network, WordPress busy) says nothing about it, so the one from
	 * before stays. Answers whether it did. One asked for before a change that is saved by now is
	 * older than the plan that is here, and changes nothing.
	 */
	function takeHallDuties({ read, raw = null, error = null }) {
		if (read < hallDutiesRead) return false;
		if (error?.status === 403 || error?.status === 404) {
			currentHallDuties = null;
			return false;
		}
		try {
			if (error) throw error;
			currentHallDuties = parseHallDuties(raw);
			hallDutiesRead = read;
			return false;
		} catch {
			return currentHallDuties !== null;
		}
	}

	/** The plan as WordPress has it after a change made here. */
	function takeChangedHallDuties(raw) {
		currentHallDuties = parseHallDuties(raw);
		hallDutyReads += 1;
		hallDutiesRead = hallDutyReads;
	}

	/** The plan changed: its page, and the person's own group's weeks on the Overview. */
	function redrawHallPlan() {
		renderHallCleaning();
		if (currentOverview) redrawOverviewKeepingFocus();
	}

	/** The Overview's notifications card goes (turned on, Not now, or turned on in Settings). */
	function hideNotificationOffer() {
		notificationOfferController?.hide();
	}

	function offerNotifications(deviceId) {
		notificationOfferController?.offer(deviceId);
	}

	function recheckNotificationOffer() {
		notificationOfferController?.recheck();
	}

	/* Territories: for a territory servant (a tick on their publisher record),
	 * every card and who has it, card requests, Give out and Mark returned, and
	 * the S-13 territory record. WordPress checks the tick on every request, so
	 * these tools go away as soon as it is removed. */

	function servantState() {
		return currentTerritoryServant?.isTerritoryServant === true ? currentTerritoryServant : null;
	}

	/** Without the lists, what WordPress last said about them is not known either. */
	function forgetTerritoryLists() {
		currentTerritoryServant = null;
		currentPersonalTerritories = null;
		territoryServantKnown = false;
		personalTerritoriesKnown = false;
		personalTerritoriesRead = "";
	}

	/** A request time (UTC) as the site's date, "2 Nov 2029". */
	function requestDateText(state, timestamp) {
		return shortSiteDate(siteDateFromUtc(timestamp, state.timeZone) ?? timestamp.slice(0, 10));
	}

	function errorText(error, fallback) {
		return error instanceof Error && error.message ? error.message : fallback;
	}

	function closeTerritoryCard() {
		if (territoryDetail?.mapUrl) {
			try {
				URL.revokeObjectURL(territoryDetail.mapUrl);
			} catch {
				// Already revoked.
			}
		}
		territoryDetail = null;
	}

	/**
	 * Someone who stops being the territory servant keeps none of those maps, but the maps of the
	 * personal cards they still hold stay (as far as the last list of them says).
	 */
	async function dropServantOfflineMaps() {
		const personal = personalTerritoriesState();
		const ownIds = personal ? personal.cards.map((card) => card.territoryId) : [];
		if (ownIds.length === 0) {
			await clearOfflineMaps();
			return;
		}
		const connection = await usableConnection().catch(() => null);
		if (!connection) {
			await clearOfflineMaps();
			return;
		}
		const erasedBefore = offlineMapsErased;
		const kept = await retainOfflineMaps(connection, ownIds);
		if (offlineMapsErased === erasedBefore) offlineTerritoryMaps = kept;
	}

	/** Remove the tools when WordPress says this person is no longer a territory servant. */
	function endTerritoryAccess(error) {
		if (!isNotTerritoryServant(error)) return false;
		territoryServantAsks += 1;
		currentTerritoryServant = null;
		territoryServantKnown = true;
		dropServantOfflineMaps().catch(() => {});
		renderTerritories();
		setMessage("This device can no longer manage territories.", "error", true);
		return true;
	}

	/**
	 * Use the GET territory-servant answer from a refresh. Only a "not a
	 * servant" answer, a refused servant request or a missing route (older
	 * plugins) removes the tools; any other failure keeps the last list.
	 * True when the last list was kept.
	 */
	function applyTerritoryServantAnswer({ raw, error }) {
		territoryServantKnown = false;
		if (error) {
			const routeMissing = error.status === 404;
			if (routeMissing || isNotTerritoryServant(error)) {
				// Someone who stops being the territory servant keeps none of those maps.
				if (servantState()) dropServantOfflineMaps().catch(() => {});
				currentTerritoryServant = null;
				territoryServantKnown = true;
				return false;
			}
			return servantState() !== null;
		}
		try {
			currentTerritoryServant = parseTerritoryServantState(raw);
			territoryServantKnown = true;
			cardRequestsRead = "";
			return false;
		} catch {
			return servantState() !== null;
		}
	}

	function personalTerritoriesState() {
		return currentPersonalTerritories;
	}

	async function syncAllowedOfflineMaps(connection, { isStillCurrent = null } = {}) {
		// A list that could not be loaded says nothing: keep what is saved.
		if (!territoryServantKnown || !personalTerritoriesKnown) return;
		if (typeof isStillCurrent === "function" && !(await isStillCurrent())) return;
		const allowedIds = new Set();
		const servant = servantState();
		if (servant) {
			for (const card of servant.portfolio.cards) allowedIds.add(card.territoryId);
		}
		const personal = personalTerritoriesState();
		if (personal) {
			for (const card of personal.cards) allowedIds.add(card.territoryId);
		}
		if (allowedIds.size === 0) {
			clearOfflineMaps().catch(() => {});
			offlineTerritoryMaps = [];
			return;
		}
		const erasedBefore = offlineMapsErased;
		const kept = await retainOfflineMaps(connection, Array.from(allowedIds), {
			isStillCurrent: async () => (
				offlineMapsErased === erasedBefore
				&& (typeof isStillCurrent !== "function" || Boolean(await isStillCurrent()))
			),
		}).catch(() => []);
		if (offlineMapsErased !== erasedBefore) return;
		if (typeof isStillCurrent === "function" && !(await isStillCurrent())) return;
		offlineTerritoryMaps = Array.isArray(kept) ? kept : [];
	}

	function applyPersonalTerritoriesAnswer({ raw, error }) {
		if (error) {
			if (error?.status === 403 || error?.status === 404) {
				currentPersonalTerritories = null;
				personalTerritoriesKnown = true;
			} else {
				personalTerritoriesKnown = false;
			}
			return;
		}
		try {
			currentPersonalTerritories = parsePersonalTerritories(raw);
			personalTerritoriesKnown = true;
		} catch {
			personalTerritoriesKnown = false;
		}
	}

	async function loadPersonalTerritories(connection) {
		const answer = await authenticatedJson("GET", "my-territories", {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS).then(
			(raw) => ({ raw }),
			(error) => ({ error })
		);
		applyPersonalTerritoriesAnswer(answer);
	}

	async function reloadPersonalTerritories({ draw = redrawTerritoriesKeepingFocus } = {}) {
		const ask = ++personalTerritoriesAsks;
		personalTerritoriesRead = "loading";
		let connection = null;
		try {
			connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			await loadPersonalTerritories(connection);
			if (!personalTerritoriesKnown) throw new Error(PERSONAL_TERRITORIES_NOT_LOADED);
		} finally {
			// Asked for again since: that read says how it went.
			if (ask === personalTerritoriesAsks) personalTerritoriesRead = personalTerritoriesKnown ? "" : "failed";
		}
		await syncAllowedOfflineMaps(connection);
		draw();
	}

	async function reloadTerritories() {
		territoryServantAsks += 1;
		const connection = await usableConnection();
		if (!connection) throw new Error("This web app needs to be paired.");
		currentTerritoryServant = parseTerritoryServantState(
			await authenticatedJson("GET", "territory-servant", {}, null, connection.deviceId)
		);
		territoryServantKnown = true;
		cardRequestsRead = "";
		if (!servantState()) {
			endTerritoryAccess({ status: 403, code: "territory_servant_required" });
			return;
		}
		redrawTerritoriesKeepingFocus();
	}

	/**
	 * Ask WordPress whether this person is a territory servant, when the page does not say so.
	 * True with the tools loaded; false only when WordPress answered that they are not one.
	 */
	async function askTerritoryServant() {
		territoryServantAsks += 1;
		const connection = await usableConnection();
		if (!connection) throw new Error("This web app needs to be paired.");
		const answer = await authenticatedJson("GET", "territory-servant", {}, null, connection.deviceId).then(
			(raw) => ({ raw }),
			(error) => ({ error })
		);
		applyTerritoryServantAnswer(answer);
		if (!territoryServantKnown) throw answer.error || new Error(CARD_REQUESTS_NOT_LOADED);
		return servantState() !== null;
	}

	/** The Card requests heading takes the focus; `scroll` also brings it under the top bar. */
	function focusCardRequests({ scroll = false } = {}) {
		const heading = descendantsOf(territoriesContent).find((node) => node.id === CARD_REQUESTS_HEADING_ID);
		if (!heading) return false;
		heading.setAttribute("tabindex", "-1");
		heading.focus({ preventScroll: true });
		if (scroll && typeof heading.scrollIntoView === "function") heading.scrollIntoView({ block: "start" });
		return true;
	}

	/** Territories on its Card requests, with no card open over them and below any cards of the person's own. */
	function showCardRequests() {
		closeTerritoryCard();
		renderTerritories();
		showView("territories");
		if (!focusCardRequests({ scroll: true })) focusViewTitle();
	}

	/**
	 * From an Inbox notice that a territory card was asked for: Card requests, read again, as the
	 * list here is from before the request arrived. WordPress sends the notice only to people who
	 * can answer it, but this page may not know that yet (ticked as territory servant since it
	 * loaded, or that read failed): then it asks first, and says the request cannot be answered
	 * here only when WordPress says so. The notice stays unread when that could not be asked.
	 */
	async function openCardRequests(markRead) {
		if (servantState()) {
			markRead();
			cardRequestsRead = "loading";
			showCardRequests();
			try {
				await reloadTerritories();
			} catch (error) {
				cardRequestsRead = "failed";
				if (await endViewsIfConnectionEnded(error, CARD_REQUESTS_NOT_LOADED) || endTerritoryAccess(error)) return;
				redrawTerritoriesKeepingFocus();
				setMessage(CARD_REQUESTS_NOT_LOADED, "error");
			}
			return;
		}
		setMessage("Loading the card requests…");
		let servant;
		try {
			servant = await askTerritoryServant();
		} catch (error) {
			if (await endViewsIfConnectionEnded(error, CARD_REQUESTS_NOT_LOADED)) return;
			setMessage(CARD_REQUESTS_NOT_LOADED, "error", true);
			return;
		}
		markRead();
		// Gone to another section meanwhile: it stays there, and Territories has the list.
		if (activeView !== "inbox") {
			setMessage("");
			if (servant) redrawTerritoriesKeepingFocus();
			return;
		}
		if (servant) {
			setMessage("");
			showCardRequests();
			return;
		}
		showView("overview");
		focusViewTitle();
		setMessage(REQUEST_NOT_ANSWERED_HERE);
	}

	function territoryCardTitle(card) {
		return card.locality ? `Territory ${card.number} · ${card.locality}` : `Territory ${card.number}`;
	}

	/** A row with the type of a card that is not house-to-house; nothing for an ordinary card. */
	function territoryTypeRow(card) {
		const badge = newerCoreFunction("territoryTypeBadge")?.(document, card);
		if (!badge) return [];
		const row = element("p", "clm-territory-badge-row");
		row.append(badge);
		return [row];
	}

	function territoryTypeSuffix(card) {
		const label = newerCoreFunction("specialTerritoryTypeLabel")?.(card);
		return label ? ` · ${label}` : "";
	}

	function territoryRequestTitle(request) {
		if (request.territoryId === null) return "Any free card";
		const number = request.territoryNumber === null ? "" : ` ${request.territoryNumber}`;
		const base = request.territoryLocality ? `Territory${number} · ${request.territoryLocality}` : `Territory${number}`;
		return base + territoryTypeSuffix(request);
	}

	function territoryGroupLabel(state, groupId) {
		return state.portfolio.groups.find((group) => group.id === groupId)?.label || "the group";
	}

	function territoryOutText(assignment) {
		const who = assignment.assigneeType === "circuit_overseer"
			? `circuit overseer ${assignment.overseerName}`.trim()
			: assignment.overseerName || "the group";
		return `Territory ${assignment.territoryNumber} is out to ${who}.`;
	}

	function actionButton(text, onClick, className = "") {
		const button = element("button", className, text);
		button.type = "button";
		button.addEventListener("click", onClick);
		return button;
	}

	/** A control in Territories with the name redrawTerritoriesKeepingFocus finds it by. */
	function territoryControl(name, control) {
		control.dataset.clmTerritoryControl = name;
		return control;
	}

	/** The title of an open card, first in its [section], named so that redrawTerritoriesKeepingFocus finds it like a control. */
	function markTerritoryCardHeading(section) {
		const heading = section.children[0];
		heading.setAttribute("tabindex", "-1");
		territoryControl(CARD_HEADING_CONTROL, heading);
	}

	function shownTerritoryControl(name) {
		return descendantsOf(territoriesContent).find((node) => node.dataset?.clmTerritoryControl === name && !node.disabled && !node.closest?.("[hidden]")) ?? null;
	}

	/** After "Open card", which is gone with the list: the card's title takes the focus. */
	function focusTerritoryCardHeading() {
		if (dialogOpen() || activeView !== "territories" || !(territoriesContent instanceof HTMLElement)) return;
		const heading = shownTerritoryControl(CARD_HEADING_CONTROL);
		if (!heading) return;
		focusSectionHeading(heading);
		heading.scrollIntoView?.({ block: "center" });
	}

	/** Back from a card: to the button that opened it, or to the page's title when that card is not listed any more. */
	function leaveTerritoryCard() {
		// A card of the person's own can also be on the servant's list, and the saved copy lists every card the same way.
		const names = [`card-${territoryDetail?.territoryId}`];
		if (territoryDetail?.mode === "personal") names.unshift(`own-${names[0]}`);
		closeTerritoryCard();
		renderTerritories();
		if (dialogOpen()) return;
		const control = territoriesContent instanceof HTMLElement && activeView === "territories"
			? names.map(shownTerritoryControl).find(Boolean)
			: null;
		if (!control) {
			focusViewTitle();
			return;
		}
		focusElement(control);
		control.scrollIntoView?.({ block: "center" });
	}

	function labelledControl(text, control) {
		const label = element("label", "clm-territory-field");
		label.append(element("span", "", text), control);
		return label;
	}

	function territoryDateInput(today, earliest = null) {
		const input = document.createElement("input");
		input.type = "date";
		input.value = today;
		input.max = today;
		if (earliest) input.min = earliest;
		input.required = true;
		return input;
	}

	function checkedDate(value, today) {
		if (!isValidIsoDate(value)) throw new Error("Choose a date.");
		if (value > today) throw new Error("The date cannot be after today.");
		return value;
	}

	/** Give to the group, an active publisher, or the circuit overseer, and the date given out. */
	function assigneeFields(state, groupLabel, request = null) {
		// A publisher's own request can only be answered to that publisher.
		if (request?.participantId) {
			const date = territoryDateInput(state.today);
			return {
				nodes: [
					element("p", "clm-help", `The card goes to ${request.requesterName || "the publisher who asked"}.`),
					labelledControl("Date given out", date),
				],
				focus: date,
				choice: () => ({ assigneeType: "group", dateAssigned: checkedDate(date.value, state.today) }),
			};
		}
		const publishers = Array.isArray(state.publishers) ? state.publishers : [];
		const giveTo = document.createElement("select");
		const choices = [["group", groupLabel]];
		if (publishers.length > 0) choices.push(["publisher", "Publisher"]);
		choices.push(["circuit_overseer", "Circuit overseer"]);
		for (const [value, text] of choices) {
			const option = document.createElement("option");
			option.value = value;
			option.textContent = text;
			giveTo.append(option);
		}
		giveTo.value = "group";
		const publisherSelect = document.createElement("select");
		const choose = document.createElement("option");
		choose.value = "";
		choose.textContent = "Choose a publisher";
		publisherSelect.append(choose);
		for (const pub of publishers) {
			const option = document.createElement("option");
			option.value = pub.id;
			option.textContent = pub.name;
			publisherSelect.append(option);
		}
		const publisherField = labelledControl("Publisher", publisherSelect);
		publisherField.hidden = true;
		const name = document.createElement("input");
		name.type = "text";
		name.maxLength = CIRCUIT_OVERSEER_NAME_LIMIT;
		name.autocomplete = "off";
		const nameField = labelledControl("Circuit overseer's name", name);
		nameField.hidden = true;
		giveTo.addEventListener("change", () => {
			publisherField.hidden = giveTo.value !== "publisher";
			nameField.hidden = giveTo.value !== "circuit_overseer";
		});
		const date = territoryDateInput(state.today);
		return {
			nodes: [labelledControl("Give to", giveTo), publisherField, nameField, labelledControl("Date given out", date)],
			focus: giveTo,
			choice: () => ({
				assigneeType: giveTo.value,
				participantId: giveTo.value === "publisher" ? publisherSelect.value : null,
				circuitOverseerName: giveTo.value === "circuit_overseer" ? name.value : null,
				dateAssigned: checkedDate(date.value, state.today),
			}),
		};
	}

	/** An inline form in place of a card's or request's buttons; Cancel puts them back. */
	function inlineForm(container, restore, { title, fields = [], focus = null, submitLabel, onSubmit }) {
		const form = element("div", "clm-app-form clm-territory-form");
		form.setAttribute("role", "group");
		form.setAttribute("aria-label", title);
		const confirm = actionButton(submitLabel, () => {
			confirm.disabled = true;
			let sent;
			try {
				sent = Promise.resolve(onSubmit());
			} catch (error) {
				// A mistake in the form (no date, ...) is said, and the button works again.
				setMessage(errorText(error, "Check the form and try again."), "error", true);
				sent = Promise.resolve();
			}
			sent.finally(() => {
				confirm.disabled = false;
			});
		});
		const cancel = actionButton("Cancel", () => {
			restore();
			// The lists that came in while the form was open.
			showTerritoriesUpdate();
		}, "clm-territory-secondary");
		form.append(element("p", "clm-territory-form-title", title), ...fields, confirm, cancel);
		container.replaceChildren(form);
		(focus || confirm).focus({ preventScroll: true });
	}

	/** Send one change, then load the list again; WordPress's answer is the truth. */
	async function territoryWrite(path, buildBody, describe) {
		let body;
		try {
			body = buildBody();
		} catch (error) {
			setMessage(errorText(error, "Check the form and try again."), "error", true);
			return;
		}
		setBusy(true);
		territoryServantAsks += 1;
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			const response = await authenticatedJson("POST", path, {}, body, connection.deviceId);
			let note = "Saved.";
			try {
				note = describe(response);
			} catch {
				// The refreshed list shows what happened.
			}
			await refreshTerritoriesThenSay(note, "success");
			rereadInboxWithRequests().catch(() => {});
		} catch (error) {
			if (endTerritoryAccess(error)) return;
			if (error?.status === 409) {
				// WordPress says what is in the way (the card is out, the request
				// was answered, ...); the list is loaded again either way.
				const reason = TERRITORY_CONFLICT_CODES.has(serverErrorCode(error)) && error.serverMessage
					? `${error.serverMessage} The list was refreshed.`
					: "Something changed, so the list was refreshed.";
				await refreshTerritoriesThenSay(reason, "error");
				rereadInboxWithRequests().catch(() => {});
				return;
			}
			setMessage(errorText(error, "The change could not be saved."), "error", true);
		} finally {
			setBusy(false);
		}
	}

	async function refreshTerritoriesThenSay(note, kind) {
		try {
			await reloadTerritories();
		} catch (error) {
			if (endTerritoryAccess(error)) return;
			// The form was sent, so a list that came in while it was open can show now.
			if (territoriesOutdated()) renderTerritories();
			setMessage(`${note} The list could not be loaded again. Tap Refresh assignments.`, kind, true);
			return;
		}
		if (servantState()) setMessage(note, kind, true);
	}

	function territoryRequestArticle(state, request) {
		const article = element("article", "clm-territory-item");
		article.append(
			element("h3", "clm-territory-title", territoryRequestTitle(request)),
			element("p", "", request.requesterName
				? `For ${request.requesterName}, ${territoryGroupLabel(state, request.groupId)}`
				: `For ${territoryGroupLabel(state, request.groupId)}`)
		);
		if (request.note) article.append(element("p", "clm-territory-note", `Note: ${request.note}`));
		article.append(element("p", "clm-help", `Asked on ${requestDateText(state, request.createdAt)}`));
		const actions = element("div", "clm-territory-actions");
		const path = (action) => `territory-servant/requests/${encodeURIComponent(request.id)}/${action}`;
		const showButtons = () => {
			const free = request.territoryId === null ? issuableCardsForRequest(state, request) : null;
			const blocker = territoryApproveBlocker(state, request);
			const buttons = [];
			if (blocker !== null) {
				buttons.push(element("p", "clm-help", blocker));
			} else {
				buttons.push(territoryControl(`approve-${request.id}`, actionButton("Approve", () => {
					const assignee = assigneeFields(state, territoryGroupLabel(state, request.groupId), request);
					const fields = [];
					let cardPicker = null;
					if (free !== null) {
						cardPicker = document.createElement("select");
						for (const card of free) {
							const option = document.createElement("option");
							option.value = card.territoryId;
							option.textContent = territoryCardTitle(card) + territoryTypeSuffix(card);
							cardPicker.append(option);
						}
						cardPicker.value = free[0].territoryId;
						fields.push(labelledControl("Card", cardPicker));
					}
					inlineForm(actions, showButtons, {
						title: "Approve this request",
						fields: [...fields, ...assignee.nodes],
						focus: cardPicker || assignee.focus,
						submitLabel: "Approve",
						onSubmit: () => territoryWrite(
							path("approve"),
							() => territoryApproveBody(request, { ...assignee.choice(), territoryId: cardPicker ? cardPicker.value : null }),
							(response) => `Request approved. ${territoryOutText(parseTerritoryAssignmentResponse(response))}`
						),
					});
				})));
			}
			buttons.push(territoryControl(`decline-${request.id}`, actionButton("Decline", () => {
				inlineForm(actions, showButtons, {
					title: request.participantId
						? "Decline this request? The publisher can ask again."
						: "Decline this request? The group can ask again.",
					submitLabel: "Decline",
					onSubmit: () => territoryWrite(path("decline"), () => null, (response) => {
						parseTerritoryRequestResponse(response);
						return "Request declined.";
					}),
				});
			})));
			actions.replaceChildren(...buttons);
		};
		showButtons();
		article.append(actions);
		return article;
	}

	function territoryDecidedText(state, request) {
		const word = request.status === "approved" ? "Approved" : "Declined";
		const when = request.resolvedAt ? ` on ${requestDateText(state, request.resolvedAt)}` : "";
		return `${territoryRequestTitle(request)} for ${territoryGroupLabel(state, request.groupId)}: ${word}${when}`;
	}

	// The year only: WordPress sets the month a service year starts.
	function serviceYearText(year) {
		return `Service year ${year}`;
	}

	function s13Section(state) {
		const section = element("section", "clm-territory-section");
		section.setAttribute("aria-labelledby", "clm-s13-title");
		const heading = element("h2", "clm-section-title", "S-13 territory record");
		heading.id = "clm-s13-title";
		const year = territoryControl("s13-year", document.createElement("select"));
		for (const value of state.recordServiceYears) {
			const option = document.createElement("option");
			option.value = String(value);
			option.textContent = serviceYearText(value);
			year.append(option);
		}
		if (!state.recordServiceYears.includes(s13Year)) s13Year = state.recordServiceYears[0];
		year.value = String(s13Year);
		const share = territoryControl("s13-share", actionButton(s13Share.buttonLabel(), () => {
			shareS13(share, status).catch(() => {});
		}));
		const status = element("p", "clm-help");
		status.setAttribute("role", "status");
		year.addEventListener("change", () => {
			s13Year = Number(year.value);
			s13Share.reset({ button: share, status });
		});
		section.append(
			heading,
			element("p", "clm-help", "Who had each card and when, for one service year. It has names in it, so share it only with those who look after territories."),
			labelledControl("Service year", year),
			share,
			status
		);
		return section;
	}

	async function shareS13(button, status) {
		const serviceYear = s13Year;
		await s13Share.share({
			button,
			status,
			canShare: () => Boolean(servantState()),
			fetchPdf: async () => {
				const connection = await usableConnection();
				if (!connection) throw new Error("This web app needs to be paired.");
				return authenticatedFile(
					"territory-servant/record",
					territoryRecordQuery(serviceYear),
					"application/pdf",
					MAX_TERRITORY_RECORD_PDF_BYTES,
					connection.deviceId
				);
			},
			validateBytes: (bytes) => {
				if (!isPdfBytes(bytes)) throw new Error("The S-13 territory record is not a valid PDF.");
			},
			resolveFilename: ({ disposition }) => {
				const named = /filename="([A-Za-z0-9._-]{1,120}\.pdf)"/.exec(disposition);
				return s13FileName(serviceYear, named ? named[1] : null);
			},
			onError: (error, { stale }) => {
				if (stale || endTerritoryAccess(error)) return;
				setMessage(errorText(error, "The S-13 territory record could not be prepared."), "error", true);
			},
		});
	}

	// The type of card All cards shows: "" is every card. Kept until the page is loaded again.
	let territoryTypeShown = "";

	function territoryListView(state) {
		const requests = element("section", "clm-territory-section");
		requests.setAttribute("aria-labelledby", "clm-territory-requests-title");
		const requestsHeading = element("h2", "clm-section-title", "Card requests");
		requestsHeading.id = CARD_REQUESTS_HEADING_ID;
		requests.append(requestsHeading);
		const open = state.requests.filter((request) => request.status === "open");
		if (cardRequestsRead === "loading") requests.append(element("p", "clm-empty-state", "Loading the card requests…"));
		else if (cardRequestsRead === "failed") requests.append(element("p", "clm-app-notice clm-app-notice--error", CARD_REQUESTS_NOT_LOADED));
		else if (open.length === 0) requests.append(element("p", "clm-empty-state", "No open requests."));
		for (const request of open) requests.append(territoryRequestArticle(state, request));
		const decided = state.requests.filter((request) => request.status !== "open");
		if (decided.length > 0) {
			const details = element("details", "clm-territory-decided");
			details.append(territoryControl("decided", element("summary", "", `Decided recently (${decided.length})`)));
			for (const request of decided) details.append(element("p", "", territoryDecidedText(state, request)));
			requests.append(details);
		}

		const cards = element("section", "clm-territory-section");
		cards.setAttribute("aria-labelledby", "clm-territory-cards-title");
		const cardsHeading = element("h2", "clm-section-title", "All cards");
		cardsHeading.id = "clm-territory-cards-title";
		cards.append(cardsHeading);
		const previewCards = state.portfolio.cards.filter((card) => card.hasPreview);
		offlineMapsBar = null;
		// Maps are saved only while Keep a saved copy is on (Settings).
		if (previewCards.length > 0 && offlineSnapshotSavedAt === null && readKeepOfflineCopy()) {
			const bar = element("div", "clm-offline-maps-bar");
			const saveButton = territoryControl("save-maps", actionButton("", () => {
				const hadFocus = typeof document !== "undefined" && document.activeElement === saveButton;
				runWithBusyButtonFocus(
					saveButton,
					() => saveParticipantTerritoryMapsBatch(state, { triggerButton: saveButton, hadFocus }),
					{ shouldRestore: () => activeView === "territories" }
				).catch(() => {});
			}, "clm-territory-secondary"));
			const progress = element("p", "clm-help clm-offline-maps-progress");
			progress.setAttribute("role", "status");
			progress.setAttribute("aria-live", "polite");
			progress.setAttribute("aria-atomic", "true");
			bar.append(saveButton, progress);
			offlineMapsBar = { button: saveButton, progress };
			showOfflineMapsProgress();
			cards.append(bar);
		}
		if (state.portfolio.cards.length === 0) {
			cards.append(element("p", "clm-empty-state", "There are no territory cards in WordPress yet."));
		}
		const drawn = [];
		state.portfolio.cards.forEach((card, index) => {
			const cardState = state.cardStates[index];
			const article = element("article", `clm-territory-item${cardState.holder ? " clm-territory-item--out" : ""}`);
			article.append(
				element("h3", "clm-territory-title", territoryCardTitle(card)),
				...territoryTypeRow(card),
				element("p", "clm-territory-holder", territoryHolderText(cardState)),
				territoryControl(`card-${card.territoryId}`, actionButton("Open card", () => openTerritoryCard(card.territoryId)))
			);
			drawn.push({ card, node: article });
		});
		const typeFilter = newerCoreFunction("territoryTypeFilterBar")?.(document, drawn, territoryTypeShown, (type) => { territoryTypeShown = type; });
		if (typeFilter) cards.append(typeFilter);
		cards.append(...drawn.map(({ node }) => node));
		return [requests, cards, s13Section(state)];
	}

	/**
	 * Show where saving maps stands on the Save maps button and the line under
	 * it, as they are on screen. Nothing else in Territories is redrawn, so a
	 * Give out, Mark returned or request form that is open keeps what was typed.
	 */
	function showOfflineMapsProgress() {
		if (!offlineMapsBar) return;
		offlineMapsBar.button.textContent = offlineTerritorySaving ? "Saving maps…" : "Save maps for offline use";
		offlineMapsBar.button.disabled = offlineTerritorySaving;
		// Written only when it changes: a screen reader would read the last run's result again when a new one starts.
		const { progress } = offlineMapsBar;
		if (progress.textContent !== offlineTerritoryProgress) progress.textContent = offlineTerritoryProgress;
	}

	async function saveParticipantTerritoryMapsBatch(state, { triggerButton = null, hadFocus = false } = {}) {
		if (offlineTerritorySaving) return;
		// Marked before anything waits, so a second press can't start another run.
		offlineTerritorySaving = true;
		showOfflineMapsProgress();
		// Read once for the whole run: "Delete downloaded maps" (or anything else
		// that erases them) stops the run, and no map of it is saved afterwards.
		const erasedAtStart = offlineMapsErased;
		const mapsErased = () => offlineMapsErased !== erasedAtStart;
		let connection = null;
		let savedCount = 0;
		try {
			connection = await usableConnection();
			if (!connection) return;
			const existing = await listOfflineMaps(connection);
			const savedIds = new Set(existing.map((entry) => entry.detail.territoryId));
			const previewCards = state.portfolio.cards.filter((card) => card.hasPreview);
			const pending = previewCards.filter((card) => !savedIds.has(card.territoryId));
			const targets = (pending.length > 0 ? pending : previewCards).slice(0, OFFLINE_MAP_BATCH_LIMIT);
			if (targets.length === 0) {
				offlineTerritoryProgress = "No territory maps are available to save yet.";
				return;
			}
			offlineTerritoryProgress = `Saving 0 of ${targets.length} maps…`;
			showOfflineMapsProgress();
			// A few maps at a time. Each map is saved and listed as it arrives,
			// so the ones already done are kept if the rest are interrupted.
			const outcome = await runBoundedWorkerPool(
				targets,
				async (card) => {
					const route = `territory-servant/cards/${encodeURIComponent(card.territoryId)}`;
					const info = parseTerritoryCard(await authenticatedJson("GET", route, {}, null, connection.deviceId));
					if (!info.mapCard) return false;
					// An unchanged map needs only its details renewed: one request, not two.
					if (await refreshOfflineMapDetail(connection, info, erasedAtStart)) return true;
					if (mapsErased()) return false;
					const { bytes } = await authenticatedFile(`${route}/preview`, {}, "image/jpeg", MAX_TERRITORY_MAP_CARD_BYTES, connection.deviceId);
					try {
						if (bytes.length === info.mapCard.byteSize && isJpegBytes(bytes) && await sha256Hex(bytes) === info.mapCard.revision) {
							return await saveOfflineMap(connection, info, bytes, erasedAtStart);
						}
						return false;
					} finally {
						bytes.fill(0);
					}
				},
				{
					concurrency: OFFLINE_MAP_BATCH_CONCURRENCY,
					shouldStop: () => !readKeepOfflineCopy() || mapsErased(),
					onItemDone: ({ completed, total, result }) => {
						if (mapsErased()) return;
						if (result) savedCount += 1;
						offlineTerritoryProgress = `Saving ${completed} of ${total} maps…`;
						showOfflineMapsProgress();
					},
				}
			);
			// The pool has waited for every map in flight, so nothing is saved after this.
			if (outcome.error) throw outcome.error;
			offlineTerritoryMaps = await listOfflineMaps(connection);
			offlineTerritoryProgress = mapsErased()
				? OFFLINE_MAPS_ERASED_TEXT
				: `Saved ${savedCount} ${savedCount === 1 ? "map" : "maps"} for offline use.`;
		} catch (error) {
			if (endTerritoryAccess(error)) return;
			// What was saved before the stop is on the phone: list it.
			if (connection) offlineTerritoryMaps = await listOfflineMaps(connection).catch(() => offlineTerritoryMaps);
			offlineTerritoryProgress = errorText(error, "Some maps could not be saved.");
		} finally {
			offlineTerritorySaving = false;
			showOfflineMapsProgress();
			if (hadFocus && activeView === "territories" && offlineMapsBar?.button && offlineMapsBar.button !== triggerButton) {
				const doc = offlineMapsBar.button.ownerDocument || (typeof document !== "undefined" ? document : null);
				const active = doc?.activeElement || null;
				const activeConnected = !active || !("isConnected" in active) || Boolean(active.isConnected);
				const focusLost = !active
					|| active === doc?.body
					|| active === doc?.documentElement
					|| !activeConnected;
				const replacement = offlineMapsBar.button;
				const replacementConnected = !("isConnected" in replacement) || Boolean(replacement.isConnected);
				if (focusLost && replacementConnected && !replacement.disabled && !replacement.hidden) {
					focusElement(replacement);
				}
			}
		}
	}

	function offlineTerritoryListView() {
		const banner = offlineBanner(
			offlineTerritoriesSavedAt ?? Date.now(),
			"You are offline. Showing territory maps saved on this device."
		);
		const cards = element("section", "clm-territory-section");
		cards.append(element("h2", "clm-section-title", "Downloaded cards"));
		for (const entry of offlineTerritoryMaps) {
			const card = entry.detail;
			const article = element("article", "clm-territory-item");
			article.append(
				element("h3", "clm-territory-title", territoryCardTitle(card)),
				...territoryTypeRow(card),
				element("p", "clm-help", `Saved ${formatSavedCopyTime(entry.savedAt)}`),
				territoryControl(`card-${card.territoryId}`, actionButton("Open saved map", () => openTerritoryCard(card.territoryId)))
			);
			cards.append(article);
		}
		return [banner, cards];
	}

	function offlineTerritoryDetailView(entry) {
		const card = entry.detail;
		const back = territoryControl("back", actionButton("Back to downloaded cards", leaveTerritoryCard, "clm-territory-secondary"));
		const section = element("section", "clm-territory-section");
		section.append(
			element("h2", "clm-section-title", territoryCardTitle(card)),
			...territoryTypeRow(card),
			element("p", "clm-help", `Group: ${card.responsibleLabel}`),
			element("p", "clm-help", `Saved copy (${formatSavedCopyTime(entry.savedAt)}). Reconnect to record changes.`)
		);
		markTerritoryCardHeading(section);
		const map = element("section", "clm-territory-section");
		if (territoryDetail) {
			territoryDetail.mapSection = map;
			territoryDetail.cardNumber = card.number;
		}
		map.replaceChildren(...territoryMapNodes(territoryDetail, card.number));
		return [back, section, map];
	}

	function territoryDetailView(state, index) {
		const card = state.portfolio.cards[index];
		const cardState = state.cardStates[index];
		const back = territoryControl("back", actionButton("Back to all cards", leaveTerritoryCard, "clm-territory-secondary"));
		const section = element("section", "clm-territory-section");
		section.setAttribute("aria-labelledby", "clm-territory-card-title");
		const heading = element("h2", "clm-section-title", territoryCardTitle(card));
		heading.id = "clm-territory-card-title";
		section.append(
			heading,
			...territoryTypeRow(card),
			element("p", "clm-territory-holder", territoryHolderText(cardState)),
			element("p", "clm-help", `Group: ${card.responsibleLabel}`)
		);
		markTerritoryCardHeading(section);
		const actions = element("div", "clm-territory-actions");
		const cardPath = (action) => `territory-servant/cards/${encodeURIComponent(card.territoryId)}/${action}`;
		const showButtons = () => {
			if (cardState.holder) {
				actions.replaceChildren(territoryControl("mark-returned", actionButton("Mark returned", () => {
					const since = cardState.holder.since;
					const date = territoryDateInput(state.today, since);
					inlineForm(actions, showButtons, {
						title: "Mark this card returned",
						fields: [labelledControl("Date returned", date)],
						focus: date,
						submitLabel: "Mark returned",
						onSubmit: () => territoryWrite(cardPath("return"), () => {
							const value = checkedDate(date.value, state.today);
							if (since && value < since) {
								throw new Error(`The card was given out on ${shortSiteDate(since)}. Choose that day or later.`);
							}
							return territoryReturnBody({ dateCompleted: value, today: state.today });
						}, (response) => `Territory ${parseTerritoryAssignmentResponse(response).territoryNumber} is marked returned.`),
					});
				})));
			} else if (cardState.issuable) {
				actions.replaceChildren(territoryControl("give-out", actionButton("Give out", () => {
					const assignee = assigneeFields(state, territoryGroupLabel(state, cardState.groupId));
					inlineForm(actions, showButtons, {
						title: "Give out this card",
						fields: assignee.nodes,
						focus: assignee.focus,
						submitLabel: "Give out",
						onSubmit: () => territoryWrite(
							cardPath("issue"),
							() => territoryIssueBody(assignee.choice()),
							(response) => territoryOutText(parseTerritoryAssignmentResponse(response))
						),
					});
				})));
			} else {
				actions.replaceChildren(element("p", "clm-help", "This card is not given out by a group. Change that in WordPress."));
			}
		};
		showButtons();
		section.append(actions);

		const map = element("section", "clm-territory-section");
		if (territoryDetail) {
			// The card and its map arrive later and fill only this section, so
			// an open Give out or Mark returned form is left as it is.
			territoryDetail.mapSection = map;
			territoryDetail.cardNumber = card.number;
		}
		map.replaceChildren(...territoryMapNodes(territoryDetail, card.number));
		return [back, section, map];
	}

	function territoryMapNodes(detail, cardNumber) {
		const nodes = [element("h3", "clm-territory-title", "Map (S-12)")];
		const info = detail?.info ?? null;
		if (detail?.mapUrl) {
			const image = document.createElement("img");
			image.className = "clm-territory-map";
			image.src = detail.mapUrl;
			image.alt = `Map of territory ${cardNumber}`;
			nodes.push(image);
		} else if (detail?.error) {
			nodes.push(element("p", "clm-app-notice clm-app-notice--error", detail.error));
		} else if (detail?.loading) {
			nodes.push(element("p", "clm-help", "Loading the card…"));
		} else {
			nodes.push(element("p", "clm-empty-state", detail?.mode === "personal"
				? "This card has no map yet. Ask the territory servant."
				: "This card has no saved map yet. Save one in WordPress."));
		}
		if (info && info.highlightedRoads.length > 0) {
			nodes.push(element("h3", "clm-territory-title", "Roads on this card"));
			const roads = element("ul", "clm-territory-roads");
			for (const road of info.highlightedRoads) roads.append(element("li", "", road));
			nodes.push(roads);
		}
		return nodes;
	}

	/** Show what has arrived for the open card, in its map section only. */
	function showTerritoryMap(detail) {
		if (territoryDetail !== detail || !detail.mapSection) return;
		const buildMapNodes = detail.mode === "personal" ? newerCoreFunction("personalTerritoryMapNodes") : null;
		detail.mapSection.replaceChildren(
			...(buildMapNodes
				? buildMapNodes(document, detail, detail.cardNumber)
				: territoryMapNodes(detail, detail.cardNumber))
		);
	}

	/**
	 * Offline, with a saved copy showing: the maps downloaded to this device can still be opened.
	 * So they can once a refresh works, until WordPress has answered which cards there are.
	 */
	function hasOfflineTerritoryMaps() {
		return servantState() === null && personalTerritoriesState() === null && offlineTerritoriesSavedAt !== null && offlineTerritoryMaps.length > 0;
	}

	/** Whether Territories has anything to show: personal cards/requests, servant tools, or downloaded maps while offline. */
	function territoriesAvailable() {
		return servantState() !== null
			|| personalTerritoriesState() !== null
			|| (currentProfile?.personalTerritories === true && !personalTerritoriesRefused())
			|| hasOfflineTerritoryMaps();
	}

	/**
	 * WordPress answered that this person has no personal cards page (no longer an active
	 * publisher in a group, ...): the tab is left out until a refresh says otherwise.
	 */
	function personalTerritoriesRefused() {
		return personalTerritoriesKnown && currentPersonalTerritories === null;
	}

	/** This person has a personal cards page, but WordPress has not said yet what is on it. */
	function personalTerritoriesUnknown() {
		return currentProfile?.personalTerritories === true && currentPersonalTerritories === null && !personalTerritoriesKnown;
	}

	/** What stands in for the own cards while they are not known: "loading" or "failed"; "" with nothing to say. */
	function personalTerritoriesNote() {
		if (!personalTerritoriesUnknown() || hasOfflineTerritoryMaps()) return "";
		return personalTerritoriesRead === "failed" ? "failed" : "loading";
	}

	/** Without a connection the browser's own words ("Load failed") say nothing: use ours. */
	function personalTerritoryErrorText(error, offlineText, fallback) {
		if (error instanceof TypeError && typeof error.status !== "number") return offlineText;
		return errorText(error, fallback);
	}

	/**
	 * A refused return or request: the list on screen is out of date (the card is already
	 * returned, a request is already waiting, ...), so it is loaded again before anything is said.
	 * True when the refusal was handled here.
	 */
	async function personalTerritoryRefused(error, staleText) {
		if (error?.status !== 403 && error?.status !== 404 && error?.status !== 409) return false;
		let reloaded = true;
		await reloadPersonalTerritories().catch(() => {
			reloaded = false;
		});
		const said = staleText(error);
		setMessage(reloaded ? `${said} The list was refreshed.` : `${said} Tap Refresh assignments.`, "error", true);
		return true;
	}

	function personalDueBadgeText(card) {
		if (card.isOverdue) return `Overdue · due ${shortSiteDate(card.dueDate)}`;
		if (card.isDueSoon) return `Due soon · due ${shortSiteDate(card.dueDate)}`;
		return `Due ${shortSiteDate(card.dueDate)}`;
	}

	function openPersonalTerritoryCard(territoryId) {
		closeTerritoryCard();
		const detail = { mode: "personal", territoryId, info: null, mapUrl: null, loading: true, error: "" };
		territoryDetail = detail;
		renderTerritories();
		if (territoryDetail === detail) focusTerritoryCardHeading();
		loadTerritoryCard(detail, {
			route: `my-territories/${encodeURIComponent(detail.territoryId)}`,
			onVerified: async (connection, info, bytes) => {
				if (readKeepOfflineCopy()) {
					await saveOfflineMap(connection, info, bytes).catch(() => {});
					offlineTerritoryMaps = await listOfflineMaps(connection).catch(() => offlineTerritoryMaps);
				}
			},
			onError: async (error, activeConnection) => {
				if (error?.status !== 401 && error?.status !== 403 && error?.status !== 404) return false;
				if (activeConnection) {
					await reloadPersonalTerritories().catch(() => {});
				}
				detail.error = error?.status === 404
					? "This territory card is no longer checked out to you."
					: errorText(error, "This territory card is no longer assigned to you.");
				return true;
			},
			formatError: (error) => personalTerritoryErrorText(
				error,
				"You are offline, and this card is not saved on this device. Try again when you are connected.",
				"The card could not be loaded."
			),
		}).catch(() => {});
	}

	async function returnPersonalTerritoryCard(territoryId, dateCompleted, today) {
		let body;
		try {
			body = territoryReturnBody({ dateCompleted, today });
		} catch (error) {
			setMessage(errorText(error, "Choose a valid return date."), "error", true);
			return;
		}
		setBusy(true);
		personalTerritoriesAsks += 1;
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			const response = await authenticatedJson(
				"POST",
				`my-territories/${encodeURIComponent(territoryId)}/return`,
				{},
				body,
				connection.deviceId
			);
			const returned = parsePersonalTerritoryReturn(response);
			closeTerritoryCard();
			// The card is already returned: a list that cannot be loaded again is not a failed return.
			await reloadPersonalTerritories().catch(() => {
				currentPersonalTerritories = null;
				renderTerritories();
			});
			setMessage(`Territory ${returned.territoryNumber} returned. Thank you.`, "success", true);
		} catch (error) {
			if (await personalTerritoryRefused(error, (refusal) => (refusal.status === 404
				? "This card is no longer checked out to you."
				: errorText(refusal, "The card could not be returned.")))) return;
			setMessage(personalTerritoryErrorText(
				error,
				"You are offline. The card may not have been returned; try again when you are connected.",
				"The card could not be returned."
			), "error", true);
		} finally {
			setBusy(false);
		}
	}

	async function requestPersonalTerritory(note) {
		let body;
		try {
			body = personalTerritoryRequestBody({ note });
		} catch (error) {
			setMessage(errorText(error, "Check your note and try again."), "error", true);
			return;
		}
		setBusy(true);
		personalTerritoriesAsks += 1;
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			await authenticatedJson("POST", "my-territories/requests", {}, body, connection.deviceId);
			await reloadPersonalTerritories().catch(() => {
				// The form was sent, so a list that came in while it was open can show now.
				if (territoriesOutdated()) renderTerritories();
			});
			setMessage("Your personal territory request was sent.", "success", true);
		} catch (error) {
			if (await personalTerritoryRefused(error, (refusal) => (serverErrorCode(refusal) === "request_exists"
				? "A request from you is already waiting for an answer."
				: errorText(refusal, "Your request could not be sent.")))) return;
			setMessage(personalTerritoryErrorText(
				error,
				"You are offline. Your request may not have been sent; try again when you are connected.",
				"Your request could not be sent."
			), "error", true);
		} finally {
			setBusy(false);
		}
	}

	function personalTerritoryCardsSection() {
		const section = element("section", "clm-territory-section");
		section.setAttribute("aria-labelledby", "clm-personal-territories-title");
		const heading = element("h2", "clm-section-title", "My territories");
		heading.id = "clm-personal-territories-title";
		section.append(heading);
		return section;
	}

	/** In place of the own cards while they are not known; see personalTerritoriesNote. */
	function personalTerritoriesNoteNode(note) {
		const section = personalTerritoryCardsSection();
		section.append(note === "failed"
			? element("p", "clm-app-notice clm-app-notice--error", PERSONAL_TERRITORIES_NOT_LOADED)
			: element("p", "clm-empty-state", "Loading your territory cards…"));
		return section;
	}

	function personalTerritoryListNodes(personal) {
		const buildViewState = newerCoreFunction("personalTerritoryViewState");
		const viewState = buildViewState
			? buildViewState(personal)
			: {
				today: personal.today,
				cards: personal.cards,
				requests: personal.requests,
				openRequests: personal.requests.filter((request) => request.status === "open"),
				decidedRequests: personal.requests.filter((request) => request.status !== "open"),
				hasOpenRequest: personal.requests.some((request) => request.status === "open"),
				canRequest: !personal.requests.some((request) => request.status === "open"),
			};
		const cardTitle = newerCoreFunction("personalTerritoryCardTitle") || territoryCardTitle;
		const dueBadge = newerCoreFunction("personalTerritoryDueBadge");
		const buildPendingCard = newerCoreFunction("personalTerritoryRequestStatusCard");

		const cardsSection = personalTerritoryCardsSection();
		if (viewState.cards.length === 0) {
			cardsSection.append(element("p", "clm-empty-state", "You do not have any personal territory cards checked out right now."));
		} else {
			for (const card of viewState.cards) {
				const article = element("article", `clm-territory-item${card.isOverdue ? " clm-territory-item--out" : ""}`);
				// Not the same button as the territory servant's for this card, further down.
				const open = territoryControl(`own-card-${card.territoryId}`, actionButton("Open card", () => openPersonalTerritoryCard(card.territoryId)));
				open.setAttribute("aria-label", accessibleLabel("Open card", cardTitle(card)));
				const badge = dueBadge
					? dueBadge(card, shortSiteDate)
					: {
						text: personalDueBadgeText(card),
						className: card.isOverdue ? "clm-badge clm-badge--cancelled" : (card.isDueSoon ? "clm-badge clm-badge--review" : "clm-badge"),
					};
				const meta = element("div", "clm-territory-meta");
				meta.append(element("p", "clm-territory-holder", `Assigned ${shortSiteDate(card.dateAssigned)}`));
				const [badgeRow = element("p", "clm-territory-badge-row")] = territoryTypeRow(card);
				badgeRow.append(element("span", badge.className, badge.text));
				meta.append(badgeRow);
				article.append(
					element("h3", "clm-territory-title", cardTitle(card)),
					meta,
					open
				);
				cardsSection.append(article);
			}
		}

		const requestSection = element("section", "clm-territory-section");
		requestSection.setAttribute("aria-labelledby", "clm-personal-territory-requests-title");
		const reqHeading = element("h2", "clm-section-title", "Personal territory requests");
		reqHeading.id = "clm-personal-territory-requests-title";
		requestSection.append(reqHeading);
		if (viewState.hasOpenRequest) {
			if (buildPendingCard) {
				requestSection.append(buildPendingCard(document, viewState.openRequests));
			} else {
				const box = element("div", "clm-app-notice clm-app-notice--info clm-territory-pending-card");
				box.setAttribute("role", "status");
				box.append(element("p", "clm-territory-pending-title", "Your request for a personal territory is waiting for an answer."));
				for (const req of viewState.openRequests) {
					const note = req.note ? `Pending — ${req.note}` : "Pending";
					box.append(element("p", "clm-help clm-territory-pending-detail", note));
				}
				requestSection.append(box);
			}
		} else {
			const reqActions = element("div", "clm-territory-actions");
			const showRequestButton = () => {
				reqActions.replaceChildren(territoryControl("own-request", actionButton("Request a personal territory", () => {
					const noteInput = document.createElement("input");
					noteInput.type = "text";
					noteInput.maxLength = 240;
					noteInput.placeholder = "Optional note (e.g. near home)";
					inlineForm(reqActions, showRequestButton, {
						title: "Request a personal territory card",
						fields: [labelledControl("Note (optional)", noteInput)],
						focus: noteInput,
						submitLabel: "Send request",
						onSubmit: () => requestPersonalTerritory(noteInput.value),
					});
				})));
			};
			showRequestButton();
			requestSection.append(reqActions);
		}

		if (viewState.decidedRequests.length > 0) {
			const reqList = element("ul", "clm-territory-decided");
			for (const req of viewState.decidedRequests) {
				const statusWord = req.status === "approved" ? "Approved" : "Declined";
				const notePart = req.note ? ` — ${req.note}` : "";
				reqList.append(element("li", "", `${territoryRequestTitle(req)}: ${statusWord}${notePart}`));
			}
			requestSection.append(reqList);
		}
		return [cardsSection, requestSection];
	}

	function personalTerritoryDetailView(personal, card) {
		const back = territoryControl("back", actionButton("Back to my territories", leaveTerritoryCard, "clm-territory-secondary"));
		const buildDetailSection = newerCoreFunction("personalTerritoryDetailSection");
		const buildMapNodes = newerCoreFunction("personalTerritoryMapNodes");
		let section;
		if (buildDetailSection) {
			section = buildDetailSection(document, {
				card,
				today: personal.today,
				formatDate: shortSiteDate,
				onConfirmReturn: (value) => returnPersonalTerritoryCard(card.territoryId, value, personal.today),
				onValidationError: (text) => setMessage(text, "error", true),
				// The lists that came in while the form was open.
				onCancel: () => showTerritoriesUpdate(),
				headingTag: "h2",
				headingId: "clm-territory-card-title",
				sectionClass: "clm-territory-section",
				buttonClass: "",
				primaryButtonClass: "",
				secondaryButtonClass: "clm-territory-secondary",
				returnControlName: "return-card",
			});
		} else {
			section = element("section", "clm-territory-section");
			section.setAttribute("aria-labelledby", "clm-territory-card-title");
			const heading = element("h2", "clm-section-title", territoryCardTitle(card));
			heading.id = "clm-territory-card-title";
			section.append(
				heading,
				element("p", "clm-territory-holder", `Assigned ${shortSiteDate(card.dateAssigned)} · ${personalDueBadgeText(card)}`),
				element("p", "clm-help", `Group: ${card.groupLabel}`)
			);
			const actions = element("div", "clm-territory-actions");
			const showButtons = () => {
				actions.replaceChildren(territoryControl("return-card", actionButton("Return card", () => {
					const date = territoryDateInput(personal.today, card.dateAssigned);
					inlineForm(actions, showButtons, {
						title: "Return this territory card",
						fields: [labelledControl("Date completed", date)],
						focus: date,
						submitLabel: "Confirm return",
						onSubmit: () => {
							const value = checkedDate(date.value, personal.today);
							if (value < card.dateAssigned) {
								setMessage(`This card was assigned on ${shortSiteDate(card.dateAssigned)}. Choose that day or later.`, "error", true);
								return Promise.resolve();
							}
							return returnPersonalTerritoryCard(card.territoryId, value, personal.today);
						},
					});
				})));
			};
			showButtons();
			section.append(actions);
		}
		markTerritoryCardHeading(section);

		const map = element("section", "clm-territory-section");
		if (territoryDetail) {
			territoryDetail.mapSection = map;
			territoryDetail.cardNumber = card.number;
		}
		map.replaceChildren(
			...(buildMapNodes
				? buildMapNodes(document, territoryDetail, card.number)
				: territoryMapNodes(territoryDetail, card.number))
		);
		return [back, section, map];
	}

	/**
	 * What Territories is drawn from: the lists, the maps saved on this device, how Card requests
	 * stand and, last, what stands in for own cards that are not known.
	 */
	function territoryLists() {
		return [servantState(), personalTerritoriesState(), hasOfflineTerritoryMaps() ? offlineTerritoryMaps : null, cardRequestsRead, personalTerritoriesNote()];
	}

	function territoriesOutdated() {
		return JSON.stringify(territoryLists()) !== JSON.stringify(territoriesDrawn);
	}

	function territoryFormOpen() {
		return territoriesContent instanceof HTMLElement
			&& descendantsOf(territoriesContent).some((node) => String(node.className).includes("clm-territory-form"));
	}

	/**
	 * Draw Territories after answers nobody was waiting for. It is left as it is when they changed
	 * nothing, and while a form there is being filled in: the new lists show once that is closed or
	 * sent, and until then a note says so. Tools this person no longer has go at once, form and all.
	 */
	function showTerritoriesUpdate() {
		const available = territoriesAvailable();
		const [servantDrawn] = territoriesDrawn;
		const formKept = territoryFormOpen() && (servantDrawn === null || servantState() !== null);
		if (!available || (territoriesOutdated() && !formKept)) {
			redrawTerritoriesKeepingFocus();
			return;
		}
		// Own cards that are only being read again are no newer list.
		const newerList = JSON.stringify(territoryLists().slice(0, -1)) !== JSON.stringify(territoriesDrawn.slice(0, -1));
		if (newerList && activeView === "territories") setMessage(TERRITORIES_HELD_BACK, "warning");
		else withdrawTerritoriesHeldBack();
	}

	/** Whether the note on screen says that an open form keeps a newer list back. */
	function territoriesHeldBackSaid() {
		return Boolean(toastTextNode?.textContent.endsWith(TERRITORIES_HELD_BACK));
	}

	function withdrawTerritoriesHeldBack() {
		if (territoriesHeldBackSaid()) hideConnectedToast();
	}

	/**
	 * Draws Territories again after a list came in, keeping the focus on the control it was on. When
	 * that is gone (the card was returned, the request answered, ...), the page's title takes it.
	 */
	function redrawTerritoriesKeepingFocus() {
		const active = typeof document !== "undefined" ? document.activeElement : null;
		const inside = Boolean(active) && territoriesContent instanceof HTMLElement && descendantsOf(territoriesContent).includes(active);
		renderTerritories();
		if (!inside) return;
		// Opened from an Inbox notice, the focus is on the heading it led to.
		if (active.id === CARD_REQUESTS_HEADING_ID && focusCardRequests()) return;
		const name = active.dataset?.clmTerritoryControl;
		const same = name && descendantsOf(territoriesContent).find((node) => node.dataset?.clmTerritoryControl === name && !node.disabled);
		if (same) same.focus({ preventScroll: true });
		else focusViewTitle();
	}

	function renderTerritories() {
		const state = servantState();
		const personal = personalTerritoriesState();
		const hasOfflineMaps = hasOfflineTerritoryMaps();
		const personalNote = personalTerritoriesNote();
		territoriesDrawn = territoryLists();
		withdrawTerritoriesHeldBack();
		syncParticipantNav();
		if (!state && !personal && !hasOfflineMaps && !personalNote) {
			closeTerritoryCard();
			s13Share.reset();
			if (territoriesContent instanceof HTMLElement) territoriesContent.replaceChildren();
			if (activeView === "territories") showView("overview");
			return;
		}
		if (!(territoriesContent instanceof HTMLElement)) return;
		if (hasOfflineMaps) {
			const offlineEntry = territoryDetail
				? offlineTerritoryMaps.find((entry) => entry.detail.territoryId === territoryDetail.territoryId) || null
				: null;
			if (!offlineEntry) closeTerritoryCard();
			territoriesContent.replaceChildren(
				...(offlineEntry ? offlineTerritoryDetailView(offlineEntry) : offlineTerritoryListView())
			);
			return;
		}
		if (territoryDetail?.mode === "personal" && personal) {
			const personalCard = personal.cards.find((card) => card.territoryId === territoryDetail.territoryId) || null;
			if (personalCard) {
				territoriesContent.replaceChildren(...personalTerritoryDetailView(personal, personalCard));
				return;
			}
			closeTerritoryCard();
		}
		if (state) {
			const index = territoryDetail
				? state.portfolio.cards.findIndex((card) => card.territoryId === territoryDetail.territoryId)
				: -1;
			if (index >= 0) {
				territoriesContent.replaceChildren(...territoryDetailView(state, index));
				return;
			}
			if (territoryDetail) closeTerritoryCard();
		}
		const nodes = [];
		if (personal) nodes.push(...personalTerritoryListNodes(personal));
		else if (personalNote) nodes.push(personalTerritoriesNoteNode(personalNote));
		if (state) nodes.push(...territoryListView(state));
		territoriesContent.replaceChildren(...nodes);
	}

	function openTerritoryCard(territoryId) {
		closeTerritoryCard();
		const detail = { territoryId, info: null, mapUrl: null, loading: true, error: "" };
		territoryDetail = detail;
		renderTerritories();
		if (territoryDetail === detail) focusTerritoryCardHeading();
		loadTerritoryCard(detail, {
			route: `territory-servant/cards/${encodeURIComponent(detail.territoryId)}`,
			beforeFetch: async (connection) => {
				if (servantState() || offlineTerritoriesSavedAt === null) return false;
				const offlineEntry = await loadOfflineMap(connection, detail.territoryId);
				if (territoryDetail !== detail) return true;
				if (!offlineEntry) throw new Error("This saved map is no longer available.");
				detail.info = offlineEntry.detail;
				detail.mapUrl = URL.createObjectURL(new Blob([offlineEntry.jpegBytes], { type: "image/jpeg" }));
				offlineEntry.jpegBytes.fill(0);
				return true;
			},
			onError: (error) => endTerritoryAccess(error),
			formatError: (error) => errorText(error, "The card could not be loaded."),
		}).catch(() => {});
	}

	/** The card's saved S-12 map and roads; the map is checked against its saved size and revision. */
	async function loadTerritoryCard(detail, { route, beforeFetch = null, onVerified = null, onError = null, formatError }) {
		let activeConnection = null;
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			activeConnection = connection;
			if (beforeFetch && await beforeFetch(connection)) return;
			// A downloaded copy of this card can stand in, so these reads do not wait out a silent network.
			const info = parseTerritoryCard(await authenticatedJson("GET", route, {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS));
			if (territoryDetail !== detail) return;
			detail.info = info;
			if (!info.mapCard) return;
			showTerritoryMap(detail);
			const { bytes } = await authenticatedFile(`${route}/preview`, {}, "image/jpeg", MAX_TERRITORY_MAP_CARD_BYTES, connection.deviceId, OFFLINE_READ_TIMEOUT_MS);
			try {
				if (bytes.length !== info.mapCard.byteSize || !isJpegBytes(bytes) || await sha256Hex(bytes) !== info.mapCard.revision) {
					throw new Error("The map does not match the one saved in WordPress.");
				}
				if (onVerified) await onVerified(connection, info, bytes);
				if (territoryDetail !== detail) return;
				detail.mapUrl = URL.createObjectURL(new Blob([bytes], { type: "image/jpeg" }));
			} finally {
				bytes.fill(0);
			}
		} catch (error) {
			if (onError && await onError(error, activeConnection)) return;
			if (activeConnection && shouldFallbackToOffline(error)) {
				const offlineEntry = await loadOfflineMap(activeConnection, detail.territoryId).catch(() => null);
				if (territoryDetail === detail && offlineEntry) {
					detail.info = offlineEntry.detail;
					detail.mapUrl = URL.createObjectURL(new Blob([offlineEntry.jpegBytes], { type: "image/jpeg" }));
					offlineEntry.jpegBytes.fill(0);
					detail.error = "";
					return;
				}
			}
			detail.error = formatError(error);
		} finally {
			detail.loading = false;
			showTerritoryMap(detail);
		}
	}

	const serviceWorkerReadyTimeoutMs = 5000;
	const serviceWorkerNotReadyMessage = "Notifications are not ready on this device yet. Close this app completely (swipe it away in the app switcher), open it again from the Home Screen icon, then try again.";

	/**
	 * The active service worker registration, or null when none is ready in time.
	 * navigator.serviceWorker.ready never settles while a worker is stuck installing
	 * (or none was registered), so nothing may wait on it without a limit.
	 */
	async function readyServiceWorker(timeoutMs = serviceWorkerReadyTimeoutMs) {
		if (!navigator?.serviceWorker) return null;
		let timer = null;
		try {
			return await Promise.race([
				Promise.resolve(navigator.serviceWorker.ready).catch(() => null),
				new Promise((resolve) => {
					timer = window.setTimeout(() => resolve(null), timeoutMs);
				}),
			]);
		} finally {
			if (timer !== null) window.clearTimeout(timer);
		}
	}

	/** Alerts still on the screen name this person's parts: whoever gets the device next must not read them. */
	async function closeShownAlerts(reg) {
		try {
			for (const shown of (await reg?.getNotifications?.()) ?? []) shown.close();
		} catch {
			// Best effort: not every browser tells which alerts still show.
		}
	}

	/** Ends the browser's subscription; `alertsToo` when the connection ends with it. */
	async function unsubscribeBrowserPush(alertsToo = false) {
		try {
			const reg = await readyServiceWorker();
			if (alertsToo) await closeShownAlerts(reg);
			const sub = reg?.pushManager ? await reg.pushManager.getSubscription() : null;
			if (sub && typeof sub.unsubscribe === "function") {
				await sub.unsubscribe();
			}
		} catch {
			// Best-effort browser unsubscribe.
		}
	}

	function subscriptionPayload(sub, notifyMessages, notifyAssignments, notifyInbox = true, notifyReports = true) {
		const raw = typeof sub.toJSON === "function" ? sub.toJSON() : {};
		const endpoint = typeof raw.endpoint === "string" && raw.endpoint
			? raw.endpoint
			: String(sub.endpoint || "");
		let p256dh = raw?.keys?.p256dh;
		let auth = raw?.keys?.auth;
		if ((!p256dh || !auth) && typeof sub.getKey === "function") {
			const pKey = sub.getKey("p256dh");
			const aKey = sub.getKey("auth");
			if (pKey) p256dh = encodeBase64url(new Uint8Array(pKey));
			if (aKey) auth = encodeBase64url(new Uint8Array(aKey));
		}
		if (!endpoint || !p256dh || !auth) {
			throw new Error("This browser did not return a complete push subscription.");
		}
		return {
			endpoint,
			keys: { p256dh, auth },
			notifyMessages: notifyMessages !== false,
			notifyAssignments: notifyAssignments !== false,
			notifyInbox: notifyInbox !== false,
			notifyReports: notifyReports !== false,
		};
	}

	const webPushController = {
		isSupported() {
			return (
				typeof window !== "undefined" &&
				typeof window.Notification !== "undefined" &&
				typeof window.PushManager !== "undefined" &&
				Boolean(navigator?.serviceWorker)
			);
		},
		isStandalone,
		/**
		 * An iPhone or iPad (its Safari, and the app on its Home Screen, have navigator.standalone):
		 * there only the Settings app can allow notifications again. Elsewhere it is the
		 * browser's settings for this site.
		 */
		isAppleDevice() {
			return typeof window.navigator?.standalone === "boolean";
		},
		/** Where to allow notifications again once this device blocks them. */
		blockedMessage() {
			return this.isAppleDevice()
				? "Notifications are blocked for this app. Re-enable them in your device Settings app under Notifications."
				: "Notifications are blocked for this app. Allow them for this site in your browser’s settings.";
		},
		permission() {
			if (typeof window === "undefined" || typeof window.Notification === "undefined") {
				return "unsupported";
			}
			return String(window.Notification.permission || "default");
		},
		async getStatus() {
			const generation = selfServiceGeneration;
			const status = validateWebPushStatus(await authenticatedJson("GET", "web-push/subscription"));
			let browserSubscribed = false;
			let workerReady = true;
			if (this.isSupported()) {
				try {
					const reg = await readyServiceWorker();
					workerReady = reg !== null;
					const sub = reg?.pushManager ? await reg.pushManager.getSubscription() : null;
					browserSubscribed = Boolean(sub);
				} catch {
					browserSubscribed = false;
				}
			}
			// Without the service worker's answer it is not known whether this browser still has it.
			// An answer for a connection that has ended since says nothing about the next one.
			if (generation === selfServiceGeneration) {
				rememberReminders(status.subscribed && !workerReady ? null : status.subscribed && browserSubscribed);
			}
			return {
				...status,
				subscribed: status.subscribed && browserSubscribed,
				workerReady,
			};
		},
		async enable({ notifyMessages = true, notifyAssignments = true, notifyInbox = true, notifyReports = true } = {}) {
			if (!this.isStandalone()) {
				throw new Error("Open this app from your Home Screen icon first to turn on notifications.");
			}
			if (!this.isSupported()) {
				throw new Error("Push notifications are not supported in this browser.");
			}
			// Asked only when not allowed yet: the question needs a tap, and an allowed device
			// is subscribed without one (see startupOffer).
			const perm = window.Notification.permission === "granted"
				? "granted"
				: await window.Notification.requestPermission();
			if (perm === "denied") {
				throw Object.assign(
					new Error(this.blockedMessage()),
					{ code: "notifications_blocked" }
				);
			}
			if (perm !== "granted") {
				// The question was closed without an answer, so it can be asked again.
				throw Object.assign(
					new Error("Notifications were not allowed. Tap Enable notifications to try again."),
					{ code: "notifications_not_allowed" }
				);
			}
			const serverStatus = validateWebPushStatus(await authenticatedJson("GET", "web-push/subscription"));
			const reg = await readyServiceWorker();
			if (reg === null) throw new Error(serviceWorkerNotReadyMessage);
			if (!reg?.pushManager) {
				throw new Error("Push manager is unavailable in this browser.");
			}
			let sub = await reg.pushManager.getSubscription();
			if (sub) {
				// A subscription only works with the server key it was made for. One made for another key
				// (or one whose key the browser will not show) is replaced, or every notice would be refused.
				// So is one WordPress does not have: it may be one WordPress dropped because the push service
				// said it was gone or kept refusing it, and sending it again would only fail again.
				const madeFor = sub.options?.applicationServerKey;
				if (!madeFor || !serverStatus.subscribed || encodeBase64url(new Uint8Array(madeFor)) !== serverStatus.vapidPublicKey) {
					await sub.unsubscribe();
					sub = null;
				}
			}
			if (!sub) {
				sub = await reg.pushManager.subscribe({
					userVisibleOnly: true,
					applicationServerKey: decodeBase64url(serverStatus.vapidPublicKey),
				});
			}
			const body = subscriptionPayload(sub, notifyMessages, notifyAssignments, notifyInbox, notifyReports);
			let saved;
			try {
				saved = validateWebPushStatus(await authenticatedJson("PUT", "web-push/subscription", {}, body));
			} catch (error) {
				// WordPress did not take it, so the browser does not keep a subscription nobody sends to.
				await unsubscribeBrowserPush();
				throw error;
			}
			// The person wants them: a device that loses them later is offered them again.
			this.forgetOfferDismissal();
			rememberReminders(saved.subscribed);
			return saved;
		},
		async updatePreferences({ notifyMessages, notifyAssignments, notifyInbox = true, notifyReports = true }) {
			if (!this.isSupported()) {
				throw new Error("Push notifications are not supported in this browser.");
			}
			const reg = await readyServiceWorker();
			if (reg === null) throw new Error(serviceWorkerNotReadyMessage);
			const sub = reg?.pushManager ? await reg.pushManager.getSubscription() : null;
			if (!sub) {
				return this.enable({ notifyMessages, notifyAssignments, notifyInbox, notifyReports });
			}
			const body = subscriptionPayload(sub, notifyMessages, notifyAssignments, notifyInbox, notifyReports);
			return validateWebPushStatus(await authenticatedJson("PUT", "web-push/subscription", {}, body));
		},
		async disable() {
			// WordPress first: if it cannot be reached, nothing has changed and Turn off can be tapped again.
			await authenticatedJson("DELETE", "web-push/subscription");
			await unsubscribeBrowserPush();
			// Turned off on purpose: the card rests for 7 days, and no later start turns them on unasked.
			this.dismissOffer();
			rememberReminders(false);
			return { vapidPublicKey: "", subscribed: false, notifyMessages: true, notifyAssignments: true, notifyInbox: true, notifyReports: true };
		},
		async sendTest() {
			return authenticatedJson("POST", "web-push/test", {}, {});
		},
		// The "Turn on notifications" card (see notificationOfferCard in ./core).
		// Set when this page made the connection: the next startupOffer may subscribe
		// a device that already allows notifications without asking.
		freshConnection: false,
		// True while Not now (or Turn off) was tapped less than 7 days ago. Any other value
		// counts as tapped when it is read, and is kept as that time from then on.
		offerDismissed() {
			let stored = null;
			try {
				stored = window.localStorage?.getItem(NOTIFICATION_OFFER_DISMISSED_KEY) ?? null;
			} catch {
				return false;
			}
			const pause = notificationOfferPause(stored, Date.now());
			if (pause.store !== null) {
				try {
					window.localStorage?.setItem(NOTIFICATION_OFFER_DISMISSED_KEY, pause.store);
				} catch {
					// Read the same way next time.
				}
			}
			return pause.dismissed;
		},
		// Rests the card for 7 days from now.
		dismissOffer() {
			try {
				window.localStorage?.setItem(NOTIFICATION_OFFER_DISMISSED_KEY, String(Date.now()));
			} catch {
				// Asked again on the next start.
			}
		},
		forgetOfferDismissal() {
			try {
				window.localStorage?.removeItem(NOTIFICATION_OFFER_DISMISSED_KEY);
			} catch {
				// Nothing was kept.
			}
		},
		/** What this device says now, without asking WordPress (see notificationOfferStep). */
		offerStepNow() {
			return notificationOfferStep({
				supported: this.isSupported(),
				standalone: this.isStandalone(),
				permission: this.permission(),
				dismissed: this.offerDismissed(),
			});
		},
		/**
		 * Once a connection has loaded: "offer" (show the card), "blocked" (show how to allow
		 * them), "enabled" (subscribed just now with every kind on, without a card or a question,
		 * as the device allows notifications and this page made the connection) or "none". Never
		 * asks the device itself: only a tap on the card does. A subscription the browser refuses
		 * without a tap gets the card instead. A `recheck` (the app back in front) never
		 * subscribes: an allowed device that is not subscribed gets the card.
		 */
		async startupOffer({ recheck = false } = {}) {
			const freshConnection = recheck ? false : this.freshConnection;
			if (!recheck) this.freshConnection = false;
			const step = this.offerStepNow();
			if (step !== "check") return step;
			const status = await this.getStatus();
			// Not now (or a refusal) while WordPress was asked rests the card: that answer wins.
			const stepAfter = this.offerStepNow();
			if (stepAfter !== "check") return stepAfter;
			const next = notificationOfferAfterStatus({ ...status, freshConnection });
			if (next !== "subscribe") return next;
			try {
				await this.enable({ ...NOTIFICATION_OFFER_KINDS });
				return "enabled";
			} catch (error) {
				if (error?.connectionEnded === true) throw error;
				return "offer";
			}
		},
	};

	notificationOfferController = createNotificationOfferController(document, webPushController, {
		canRecheck: () => !adminHandedOver && Boolean(currentOverview) && offlineSnapshotSavedAt === null,
		canShow: () => Boolean(currentOverview) && offlineSnapshotSavedAt === null && !adminHandedOver,
		// The card that was answered has gone: the page's title takes the focus, because a note that
		// has it would stay over the page. Only what went wrong stays until it is dismissed.
		onMessage: (text, kind) => {
			if (kind !== "error") focusViewTitle();
			setMessage(text, kind, kind === "error");
		},
		onMount: (card) => placeNotificationOffer(card),
		onHide: (card) => {
			card.hidden = true;
		},
	});

	let settingsGeneration = 0;
	// Brings the Settings on the page up to date with what a refresh reads after it has drawn them.
	let refreshShownSettings = () => {};

	function renderSettings({ focusLoadError = true } = {}) {
		if (!(settingsContent instanceof HTMLElement)) return;
		const appVersion = String(root.dataset?.appVersion || "").trim();
		const connection = element("section", "clm-settings-card");
		connection.append(
			element("h2", "clm-section-title", "Secure connection"),
			element(
				"p",
				"",
				currentProfile?.participant?.displayName
					? `Connected for ${currentProfile.participant.displayName}.`
					: "Connected to your participant assignments."
			),
			element("p", "clm-help", "This web app shows your own assignments and the congregation’s schedule (read-only), and sends your monthly field service report. It cannot change the schedule or view participant directories.")
		);
		if (appVersion) {
			connection.append(element("p", "clm-help", `App version ${appVersion}`));
		}
		const servantHelp = element("p", "clm-help", "You are a territory servant, so Maps also lets you answer card requests, give out cards, mark them returned and share the S-13 territory record.");
		servantHelp.hidden = !servantState();
		connection.append(servantHelp);
		const textScaleCard = element("section", "clm-settings-card");
		textScaleCard.dataset.clmSettingsCard = "text-size";
		textScaleCard.append(
			element("h2", "clm-section-title", "Text size"),
			element("p", "clm-help", "Adjust how large text appears across the app on this device.")
		);
		const switcher = element("div", "clm-text-scale-switcher");
		switcher.setAttribute("role", "group");
		switcher.setAttribute("aria-label", "Text size");
		const activeScale = readTextScale();
		for (const option of TEXT_SCALES) {
			const button = element("button", "", option.label);
			button.type = "button";
			button.dataset.clmTextScale = option.id;
			button.setAttribute("aria-pressed", option.id === activeScale ? "true" : "false");
			button.addEventListener("click", () => {
				// Mark the choice in place, so the tapped button keeps the focus.
				const chosen = applyTextScale(option.id);
				for (const other of switcher.children) {
					other.setAttribute("aria-pressed", other.dataset.clmTextScale === chosen ? "true" : "false");
				}
			});
			switcher.append(button);
		}
		textScaleCard.append(switcher);

		const storageCard = element("section", "clm-settings-card");
		storageCard.append(
			element("h2", "clm-section-title", "Storage and offline copy"),
			element("p", "clm-help", "With Keep a saved copy on, your last loaded Overview (your assignments, the next public talk, your group\u2019s meetings for field service, group visits, and the text of notices on the notice board, with the files of the pinned one) and the last loaded congregation schedule are kept encrypted on this device so they open offline. Notices for the elders, other files, shepherding visits and reports are never saved. Turning it off erases the saved copy and any downloaded maps. Changes still need a connection.")
		);
		const keepRow = element("label", "clm-storage-toggle");
		const keepCheckbox = document.createElement("input");
		keepCheckbox.type = "checkbox";
		keepCheckbox.dataset.clmKeepOfflineCopy = "1";
		keepCheckbox.checked = readKeepOfflineCopy();
		keepRow.append(keepCheckbox, document.createTextNode(" Keep a saved copy for offline use"));
		const storageSummary = element("p", "clm-help", "Checking saved storage…");
		storageSummary.dataset.clmStorageSummary = "1";
		const storageActions = element("div", "clm-storage-actions");
		const deleteMapsButton = actionButton("Delete downloaded maps", async () => {
			await openParticipantConfirmDialog({
				title: "Delete downloaded maps?",
				body: "Delete downloaded territory maps on this device?",
				confirmLabel: "Delete maps",
				danger: true,
				opener: deleteMapsButton,
				onConfirm: async ({ close }) => {
					await clearOfflineMaps();
					close();
					setMessage("Downloaded maps deleted.", "success");
					renderTerritories();
					showStorageSummary();
				},
			});
		}, "clm-button");
		deleteMapsButton.dataset.clmDeleteOfflineMaps = "1";
		deleteMapsButton.hidden = !servantState() && !personalTerritoriesState();
		const settingsGen = ++settingsGeneration;
		// The card is brought up to date where it stands, so the control just used keeps the focus.
		const showStorageSummary = () => offlineStorageStats().then((stats) => {
			if (settingsGen !== settingsGeneration) return;
			const copyLine = stats.snapshotBytes > 0
				? `Saved copy: ${formatOfflineBytes(stats.snapshotBytes)}`
				: "No saved copy yet";
			const hasMaps = stats.mapCount > 0 || stats.mapBytes > 0;
			const mapsLine = hasMaps
				? ` · Downloaded maps (${stats.mapCount}): ${formatOfflineBytes(stats.mapBytes)}`
				: "";
			storageSummary.textContent = `${copyLine}${mapsLine}`;
			deleteMapsButton.hidden = !hasMaps && !servantState() && !personalTerritoriesState();
		}).catch(() => {
			if (settingsGen !== settingsGeneration) return;
			storageSummary.textContent = "No saved copy yet";
		});
		refreshShownSettings = () => {
			if (activeView !== "settings") return;
			servantHelp.hidden = !servantState();
			showStorageSummary();
		};
		const disableOfflineCopyBody = (stats) => {
			if (!stats) {
				return "Turning off offline copy erases your saved copy and any downloaded territory maps from this device. Getting them back needs a network connection.";
			}
			const hasCopy = stats.snapshotBytes > 0;
			const hasMaps = stats.mapCount > 0 || stats.mapBytes > 0;
			const copyPart = hasCopy ? `your saved copy (${formatOfflineBytes(stats.snapshotBytes)})` : "";
			const mapsPart = hasMaps
				? (stats.mapCount > 0
					? `${stats.mapCount === 1 ? "1 downloaded territory map" : `${stats.mapCount} downloaded territory maps`} (${formatOfflineBytes(stats.mapBytes)})`
					: `downloaded territory maps (${formatOfflineBytes(stats.mapBytes)})`)
				: "";
			if (hasCopy && hasMaps) {
				return `Turning off offline copy erases ${copyPart} and ${mapsPart} from this device. Getting them back needs a network connection.`;
			}
			if (hasCopy) {
				return `Turning off offline copy erases ${copyPart} from this device. Getting it back needs a network connection.`;
			}
			return `Turning off offline copy erases ${mapsPart} from this device. Getting them back needs a network connection.`;
		};
		let checkingDisableOffline = false;
		keepCheckbox.addEventListener("change", async () => {
			if (keepCheckbox.checked) {
				const keep = writeKeepOfflineCopy(true);
				keepCheckbox.checked = keep;
				if (keep && currentOverview) {
					setMessage("Offline copy will update on next refresh.", "success");
				} else if (!keep) {
					setMessage("Could not update offline copy setting.", "error", true);
				}
				renderTerritories();
				showStorageSummary();
				return;
			}
			// Keep checked until storage stats confirm nothing is stored or the user confirms erasure.
			keepCheckbox.checked = true;
			if (checkingDisableOffline) return;
			checkingDisableOffline = true;
			let stats = null;
			try {
				stats = await offlineStorageStats();
			} catch {
				stats = null;
			} finally {
				checkingDisableOffline = false;
			}
			if (settingsGen !== settingsGeneration) return;
			const hasStoredData = stats === null || stats.snapshotBytes > 0 || stats.mapCount > 0 || stats.mapBytes > 0;
			if (!hasStoredData) {
				const keep = writeKeepOfflineCopy(false);
				keepCheckbox.checked = keep;
				if (!keep) {
					try {
						await clearAllOfflineData();
						setMessage("Offline copy turned off.", "success");
					} catch {
						keepCheckbox.checked = readKeepOfflineCopy();
						setMessage("Could not update offline copy setting.", "error", true);
					}
				} else {
					setMessage("Could not update offline copy setting.", "error", true);
				}
				renderTerritories();
				showStorageSummary();
				return;
			}
			await openParticipantConfirmDialog({
				title: "Turn off offline copy?",
				body: disableOfflineCopyBody(stats),
				confirmLabel: "Turn off and erase",
				danger: true,
				opener: keepCheckbox,
				onConfirm: async ({ close }) => {
					const keep = writeKeepOfflineCopy(false);
					keepCheckbox.checked = keep;
					if (keep) {
						throw new Error("Could not update offline copy setting.");
					}
					try {
						await clearAllOfflineData();
					} finally {
						keepCheckbox.checked = readKeepOfflineCopy();
					}
					close();
					setMessage("Offline copy turned off. Saved copy and downloaded maps erased.", "success");
					renderTerritories();
					showStorageSummary();
				},
			});
		});
		const clearCopyButton = actionButton("Clear saved copy", async () => {
			await openParticipantConfirmDialog({
				title: "Clear saved copy?",
				body: "Erase the saved offline copy on this device?",
				confirmLabel: "Clear saved copy",
				danger: true,
				opener: clearCopyButton,
				onConfirm: async ({ close }) => {
					await clearOfflineSnapshots();
					close();
					setMessage("Saved copy erased.", "success");
					showStorageSummary();
				},
			});
		}, "clm-button");
		clearCopyButton.dataset.clmClearSavedCopy = "1";
		storageActions.append(clearCopyButton, deleteMapsButton);
		storageCard.append(keepRow, storageSummary, storageActions);
		showStorageSummary();

		const reminders = notificationsSettingsCard(document, webPushController, {
			secondaryButtonClass: "clm-button",
			serviceWorkerNotReadyMessage,
			isMounted: () => settingsGen === settingsGeneration && activeView === "settings",
			onMessage: (text, kind, focus) => setMessage(text, kind, focus),
			onRerender: () => renderSettings(),
			// Turned on here, or refused here (which rests the card): the Overview no longer offers them.
			onEnabled: () => hideNotificationOffer(),
			onBlocked: () => hideNotificationOffer(),
			focusLoadError,
		});
		reminders.dataset.clmSettingsCard = "notifications";
		const privacy = element("section", "clm-settings-card");
		privacy.append(
			element("h2", "clm-section-title", "Privacy on this device"),
			element("p", "", "When enabled, an encrypted copy of your Overview, your notices with the files of the pinned one, the congregation schedule and downloaded territory maps is saved on this device."),
			element("p", "", "Either way, this device remembers which notices you opened, and whether your report was still due or its reminder is hidden, until you disconnect. Everything else stays in memory."),
			element("p", "clm-help", "Your connection tokens and offline snapshots are encrypted with non-exportable browser keys and erased when you disconnect. Browser storage is not the same as Android hardware-backed Keystore, so this participant web app has no administrator controls.")
		);
		settingsContent.replaceChildren(connection, textScaleCard, storageCard, reminders, privacy);
	}

	/**
	 * The person's own family emergency information. With checkRequest (opened from an alert) a
	 * request the profile does not know of yet is looked up too, before the form is drawn.
	 */
	function openParticipantEmergencyDialog(opener, { checkRequest = false } = {}) {
		openParticipantDialog((overlay, setDialogError, dialog) => {
			overlay.append(element("h2", "clm-section-title", "Family emergency info"));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading family emergency info…"));
			overlay.append(body);
			const fallback = "Family emergency info could not be saved.";
			const confirmFallback = "Family emergency info could not be confirmed.";
			// WordPress refuses a form whose version of the record is not the saved one.
			const isStale = (error) => error?.status === 409 || ["stale_row", "conflict"].includes(String(error?.code || "").replace(/^clm_/, ""));
			// The saved record after such a refusal: undefined for another error or when it could not be
			// read, null when the connection ended on the way.
			const readSaved = async (error) => {
				if (!isStale(error)) return undefined;
				try {
					const raw = await selfServiceRequest("GET", "self-emergency-info", null, fallback);
					return raw === null ? null : parseSelfEmergencyInfo(raw);
				} catch {
					return undefined;
				}
			};
			// Somebody else in the family may have been first.
			const endIfAnswered = (info) => {
				if (info.canEdit && emergencyInfoRequestAnswered(currentProfile?.emergencyInfoRequest, info.updatedAt)) endEmergencyRequest();
			};

			const drawInfo = (loaded) => {
				let info = loaded;
				body.replaceChildren();
				endIfAnswered(info);
				if (!info.hasFamily) {
					body.append(element("p", "clm-help", "Your publisher record is not linked to a family yet. Ask your group overseer to add your family first."));
					return;
				}
				const header = element("p", "clm-help");
				const showHeader = () => {
					// UTC from WordPress; info.updatedAt itself goes back as expectedUpdatedAt.
					header.textContent = [info.familyName, info.updatedAt && `Updated ${formatWordPressUtcTime(info.updatedAt)}`].filter(Boolean).join(" · ");
					header.hidden = header.textContent === "";
				};
				showHeader();
				body.append(header);

				if (!info.canEdit) {
					// WordPress sends anyone else only whether a record exists, as Android shows.
					body.append(element("p", "clm-app-notice", `Only your family\u2019s primary contact can see and change this. Your family has ${info.hasRecord ? "a record on file" : "no record on file yet"}.`));
					return;
				}

				const payload = info.payload || {};
				const form = element("form", "clm-app-form");
				const field = (labelText, control) => {
					const wrap = element("label", "clm-app-field");
					wrap.append(element("span", "", labelText), control);
					return wrap;
				};
				// WordPress's limits, and the boxes it requires, as in its own form.
				const inputBox = (val, rule, type = "text") => {
					const el = document.createElement("input");
					el.type = type;
					el.value = val || "";
					el.maxLength = rule.max;
					if (rule.required) el.required = true;
					return el;
				};
				const rules = SELF_EMERGENCY_FIELDS;
				const box = (key, type) => inputBox(payload[key], rules[key], type);
				const contactName = box("contactName");
				const contactPhone = box("contactPhone", "tel");
				const contactEmail = box("contactEmail", "email");

				const makeAddressFields = (legendText, addr) => {
					const fs = element("fieldset", "clm-emergency-fieldset");
					fs.append(element("legend", "", legendText));
					const inputs = SELF_EMERGENCY_ADDRESS_FIELDS.map((rule) => {
						const input = inputBox(addr?.[rule.key], rule);
						fs.append(field(rule.label, input));
						return [rule.key, input];
					});
					return { fs, inputs: Object.fromEntries(inputs), read: () => Object.fromEntries(inputs.map(([key, input]) => [key, input.value])) };
				};

				const curAddr = makeAddressFields("Current address", payload.currentAddress);
				const emergencyContactName = box("emergencyContactName");
				const emergencyContactRelationship = box("emergencyContactRelationship");
				const emergencyContactPhone = box("emergencyContactPhone", "tel");
				const emergencyContactEmail = box("emergencyContactEmail", "email");
				const emAddr = makeAddressFields("Emergency contact address", payload.emergencyAddress);
				const notesInput = document.createElement("textarea");
				notesInput.rows = 3;
				notesInput.maxLength = rules.additionalNotes.max;
				notesInput.value = payload.additionalNotes || "";

				const saveBtn = element("button", "clm-button clm-button--primary", "Save emergency info");
				saveBtn.type = "submit";
				const readDraft = () => ({
					contactName: contactName.value,
					contactPhone: contactPhone.value,
					contactEmail: contactEmail.value,
					currentAddress: curAddr.read(),
					emergencyContactName: emergencyContactName.value,
					emergencyContactRelationship: emergencyContactRelationship.value,
					emergencyContactPhone: emergencyContactPhone.value,
					emergencyContactEmail: emergencyContactEmail.value,
					emergencyAddress: emAddr.read(),
					additionalNotes: notesInput.value,
				});
				// "Still up to date" answers for the record as it is, so only while the elders ask, there
				// is one, and nothing in the form was changed: a change is saved instead.
				const asSaved = JSON.stringify(readDraft());
				const confirmBox = info.hasRecord && info.updatedAt && currentProfile?.emergencyInfoRequest
					? element("div", "clm-dialog-stack")
					: null;
				const confirmBtn = element("button", "clm-button", "Still up to date");
				confirmBtn.type = "button";
				confirmBtn.dataset.clmEmergencyConfirm = "1";
				confirmBox?.append(element("p", "clm-help", "Is everything still right? Then there is nothing to change."), confirmBtn);
				const setSaving = (on) => {
					saveBtn.disabled = on;
					confirmBtn.disabled = on;
					dialog.saving(on);
				};
				// The saved record, read after a refusal. When only its version is new (somebody confirmed it,
				// or this device did and the answer was lost), the form stays with all that was typed and takes
				// that version. Any other record is drawn in its place, and the caller says so. True when it stayed.
				// "sent" is what this form sent itself: that is no change by somebody else either.
				const takeSaved = (saved, sent = []) => {
					if (![info, ...sent].some((known) => sameSelfEmergencyRecord(known, saved))) {
						drawInfo(saved);
						return false;
					}
					info = saved;
					showHeader();
					endIfAnswered(info);
					if (!currentProfile?.emergencyInfoRequest) confirmBox?.remove();
					return true;
				};
				confirmBtn.addEventListener("click", async () => {
					setDialogError("");
					setSaving(true);
					try {
						const raw = await selfServiceRequest("POST", "self-emergency-info/confirm", { expectedUpdatedAt: info.updatedAt }, confirmFallback);
						if (raw === null) return;
						// The form stays as it is: a later save names this version, or WordPress would refuse it.
						info = { ...info, updatedAt: parseEmergencyInfoConfirmation(raw).updatedAt };
						showHeader();
						confirmBox.remove();
						endEmergencyRequest();
						setDialogError("Thank you. Your family emergency info is confirmed as up to date.", "success");
					} catch (error) {
						const saved = await readSaved(error);
						if (saved === null) return;
						if (saved) takeSaved(saved);
						// Confirmed by somebody else in the family, or by this device when only the answer was lost.
						if (saved && !currentProfile?.emergencyInfoRequest) setDialogError("Your family has answered already. This is what is saved now.", "success");
						else setDialogError(errorText(error, confirmFallback));
					} finally {
						setSaving(false);
					}
				});

				form.append(
					field(rules.contactName.label, contactName),
					field(rules.contactPhone.label, contactPhone),
					field(rules.contactEmail.label, contactEmail),
					curAddr.fs,
					field(rules.emergencyContactName.label, emergencyContactName),
					field(rules.emergencyContactRelationship.label, emergencyContactRelationship),
					field(rules.emergencyContactPhone.label, emergencyContactPhone),
					field(rules.emergencyContactEmail.label, emergencyContactEmail),
					emAddr.fs,
					field(rules.additionalNotes.label, notesInput),
					saveBtn,
					...(confirmBox ? [confirmBox] : [])
				);
				const syncConfirm = () => {
					if (confirmBox) confirmBox.hidden = JSON.stringify(readDraft()) !== asSaved;
				};
				form.addEventListener("input", syncConfirm);
				form.addEventListener("change", syncConfirm);

				const emergencyControls = {
					contactName,
					contactPhone,
					contactEmail,
					emergencyContactName,
					emergencyContactRelationship,
					emergencyContactPhone,
					emergencyContactEmail,
					additionalNotes: notesInput,
					...Object.fromEntries(Object.entries(curAddr.inputs).map(([key, el]) => [`currentAddress.${key}`, el])),
					...Object.fromEntries(Object.entries(emAddr.inputs).map(([key, el]) => [`emergencyAddress.${key}`, el])),
				};
				// Each save this form sent: its answer can be lost, and then WordPress has it all the same.
				const sent = [];
				form.addEventListener("submit", async (event) => {
					event.preventDefault();
					setDialogError("");
					const built = buildSelfEmergencyInfoPayload(readDraft(), info);
					if (built.error) {
						setDialogError(built.error, "error", built.field ? emergencyControls[built.field] || null : null);
						return;
					}
					const send = () => selfServiceRequest("PUT", "self-emergency-info", { ...built.payload, expectedUpdatedAt: info.updatedAt }, fallback);
					sent.push({ ...info, hasRecord: true, payload: built.payload });
					setSaving(true);
					try {
						let raw;
						try {
							raw = await send();
						} catch (error) {
							const saved = await readSaved(error);
							if (saved === null) return;
							if (!saved) throw error;
							if (!takeSaved(saved, sent)) {
								setDialogError(selfEmergencyNotSavedText(saved));
								return;
							}
							// Nobody else changed the details, so the save goes once more, under the new version.
							raw = await send();
						}
						if (raw === null) return;
						// Before the form is drawn again, so that it no longer offers to confirm.
						endEmergencyRequest();
						drawInfo(parseSelfEmergencyInfo(raw));
						setDialogError("Family emergency info saved.", "success");
					} catch (error) {
						setDialogError(isStale(error) ? selfEmergencyNotSavedText(null) : errorText(error, fallback));
					} finally {
						setSaving(false);
					}
				});

				body.append(form);
			};

			let loadGen = 0;
			const loadEmergency = (isRetry = false) => {
				const gen = ++loadGen;
				return Promise.all([
					selfServiceRequest("GET", "self-emergency-info", null, "Family emergency info could not be loaded."),
					// Extra: the form opens without it too.
					checkRequest ? readEmergencyRequest().catch(() => {}) : null,
				])
					.then(([raw]) => {
						if (!dialog.isOpen() || gen !== loadGen || raw === null) return;
						drawInfo(parseSelfEmergencyInfo(raw));
						if (isRetry) overlay.querySelector?.("h2")?.focus?.({ preventScroll: true });
					})
					.catch((error) => {
						if (!dialog.isOpen() || gen !== loadGen) return;
						setDialogError("");
						renderLoadErrorState(
							body,
							errorText(error, "Family emergency info could not be loaded."),
							() => loadEmergency(true),
							{ doc: document, embedded: true, loadingText: "Loading family emergency info…" }
						);
					});
			};
			loadEmergency(false);
		}, opener);
	}

	const reportMonthNames = ["", "January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
	const reportDatePattern = /^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/;

	/** "1 December 2026" from WordPress's "2026-12-01". */
	function reportDayLabel(date) {
		const [year, month, day] = date.split("-").map(Number);
		return `${day} ${reportMonthNames[month]} ${year}`;
	}

	function reportSentLabel(report, person) {
		if (!report) return "Not sent yet.";
		if (report.sentBy === "congregation") return "Recorded by the secretary. Ask the secretary if it needs to change.";
		if (report.sentBy === "you") return "Sent by you. You can still correct it.";
		if (report.sentBy === "publisher") return `Sent by ${person.displayName}. You can still correct it.`;
		return "Sent by someone else who reports for this publisher. You can still correct it.";
	}

	function validReportOverview(raw) {
		const fail = () => {
			throw new Error("The report form could not be read. Refresh to try again.");
		};
		if (!raw || typeof raw !== "object" || !Array.isArray(raw.people) || raw.people.length < 1 || raw.people.length > 51) fail();
		for (const person of raw.people) {
			if (!person || typeof person.participantId !== "string" || typeof person.displayName !== "string" || typeof person.isSelf !== "boolean" || !Array.isArray(person.reports) || person.reports.length > 2) fail();
			for (const entry of person.reports) {
				if (!entry || !Number.isInteger(entry.month) || entry.month < 1 || entry.month > 12 || !Number.isInteger(entry.year)) fail();
				// WordPress decides whether a month is asked for: from the 1st of the next month, in the congregation's time zone.
				if (typeof entry.due !== "boolean" || (entry.dueFrom !== null && !reportDatePattern.test(String(entry.dueFrom))) || (entry.due && entry.dueFrom === null)) fail();
				const report = entry.report;
				if (report !== null && (typeof report !== "object" || typeof report.sharedInMinistry !== "boolean" || !Number.isInteger(report.bibleStudies) || typeof report.locked !== "boolean" || typeof report.sentBy !== "string"
					|| (report.creditHours !== undefined && report.creditHours !== null && typeof report.creditHours !== "number"))) fail();
			}
		}
		return raw;
	}

	function reportSummary(report) {
		const parts = [report.sharedInMinistry ? "Shared in the ministry" : "Did not share in the ministry"];
		if (report.bibleStudies > 0) parts.push(`${report.bibleStudies} Bible ${report.bibleStudies === 1 ? "study" : "studies"}`);
		if (report.auxiliaryPioneer) parts.push("Auxiliary pioneer");
		if (report.hours !== null && report.hours !== undefined) parts.push(`${report.hours} hours`);
		// Beside the hours, never part of them.
		if (Number(report.creditHours) > 0) parts.push(`${report.creditHours} credit hours`);
		return parts.join(" · ");
	}

	/**
	 * What each month's section on the Report cards was drawn from, and whether the person has
	 * typed in it without sending: a Refresh keeps such a section as it is while WordPress
	 * still says the same about that month (see renderReports). Never saved on this device.
	 */
	const reportFormStates = new WeakMap();

	/**
	 * Everything a month's form is drawn from, except whether the month has become due
	 * meanwhile: a report sent or corrected from another device, a month the secretary closed
	 * and a changed pioneer service all give a different answer.
	 */
	function reportFormSignature(person, entry) {
		const who = { ...person, reports: null };
		const month = { ...entry, due: null, dueFrom: entry.dueFrom === null };
		return JSON.stringify([who, month, pioneerHoursAvailable(), pioneerHoursAuxiliary(), pioneerHoursTotals()]);
	}

	function reportForm(person, entry) {
		const label = `${reportMonthNames[entry.month] || ""} ${entry.year}`;
		const report = entry.report;
		const section = element("div", "clm-report-month");
		section.append(element("h3", "", label));
		if (report?.locked) {
			section.append(element("p", "", reportSummary(report)), element("p", "clm-help", reportSentLabel(report, person)));
			return section;
		}
		if (!report && entry.dueFrom === null) {
			// WordPress expects no report for a month before the publisher joined the congregation.
			section.append(element("p", "clm-help", "No report is needed for this month: it was before joining the congregation."));
			return section;
		}
		const form = element("form", "clm-app-form clm-report-form");
		// What is wrong is said in the form, beside the box it is about, and not by the browser.
		form.noValidate = true;
		const id = (name) => `clm-report-${person.participantId}-${entry.year}-${entry.month}-${name}`;
		const checkboxRow = (control, text) => {
			const row = element("label", "clm-report-check");
			row.append(control, document.createTextNode(` ${text}`));
			return row;
		};
		const labelled = (control, text) => {
			const wrapper = element("div", "clm-report-field");
			const caption = element("label", "", text);
			caption.setAttribute("for", control.id);
			wrapper.append(caption, control);
			return wrapper;
		};
		// Regular and special pioneers and field missionaries all report hours and never an auxiliary month.
		const ongoingPioneer = typeof person.pioneerStatus === "string" && person.pioneerStatus !== "none";
		const shared = document.createElement("input");
		shared.type = "checkbox";
		shared.checked = Boolean(report?.sharedInMinistry);
		const studies = document.createElement("input");
		studies.type = "number";
		studies.id = id("studies");
		studies.min = "0";
		studies.max = "999";
		studies.inputMode = "numeric";
		studies.value = report ? String(report.bibleStudies ?? 0) : "";
		const auxiliary = document.createElement("input");
		auxiliary.type = "checkbox";
		// Ticked already for a continuous auxiliary pioneer, and for a month whose application was approved.
		auxiliary.checked = Boolean(report?.auxiliaryPioneer)
			|| (!report && (person.isContinuousAuxiliary === true || entry.auxiliaryApproved === true));
		const hours = document.createElement("input");
		hours.type = "number";
		hours.id = id("hours");
		hours.min = "0";
		hours.max = "744";
		// Hundredths, as WordPress and Android take (0.25 refused a saved 12.3).
		hours.step = "0.01";
		hours.inputMode = "decimal";
		hours.value = report?.hours === null || report?.hours === undefined ? "" : String(report.hours);
		const hoursField = labelled(hours, "Hours");
		// Credit hours have a box of their own, only when WordPress says this person reports them. An
		// older plugin never does; then, and for everyone else, the report is sent without them and
		// WordPress leaves the credit hours it holds as they are.
		const reportsCredit = person.reportsCredit === true;
		const credit = document.createElement("input");
		credit.type = "number";
		credit.id = id("credit");
		credit.min = "0";
		credit.max = "744";
		credit.step = "0.01";
		credit.inputMode = "decimal";
		credit.value = Number(report?.creditHours) > 0 ? String(report.creditHours) : "";
		const creditField = labelled(credit, "Credit hours (optional)");
		const creditHelp = element("p", "clm-help", "Not part of the hours above.");
		creditHelp.id = id("credit-help");
		credit.setAttribute("aria-describedby", creditHelp.id);
		creditField.append(creditHelp);
		// For whoever keeps a log of their own (see ./core).
		const logBlock = ownSectionsAvailable() ? pioneerLogReportBlock(document, {
			profile: currentProfile,
			person,
			entry,
			label,
			hours,
			credit,
			onFilled: () => {
				sync();
				// Filled in by the log, and not typed: the boxes tell nobody that they changed.
				if ([hours, credit].some((box) => box.getAttribute("aria-invalid") === "true")) setReportError("");
			},
			request: (method, path, { query = {}, body = null }) => authenticatedJson(method, path, query, body, currentProfile.deviceId),
			onError: async (error, fallback, block) => {
				if (await endViewsIfConnectionEnded(error, fallback)) return;
				if (serverErrorCode(error) === "pioneer_hours_forbidden") {
					if (currentProfile) currentProfile = { ...currentProfile, pioneerHours: false, pioneerHoursAuxiliary: false, pioneerHoursTotals: false };
					block.hidden = true;
				}
				setMessage(error instanceof Error ? error.message : fallback, "error", true);
			},
		}) : null;
		if (logBlock) hoursField.append(logBlock);
		const remarks = document.createElement("textarea");
		remarks.id = id("remarks");
		remarks.maxLength = 1000;
		remarks.rows = 2;
		remarks.value = report?.remarks || "";
		const sync = () => {
			hoursField.hidden = !(ongoingPioneer || auxiliary.checked);
			if (hoursField.hidden) hours.value = "";
			// Studies, hours, or auxiliary pioneering all mean the publisher shared in the ministry.
			if (Number(studies.value) > 0 || Number(hours.value) > 0 || (!ongoingPioneer && auxiliary.checked)) shared.checked = true;
		};
		for (const control of [auxiliary, studies, hours]) control.addEventListener("input", sync);
		auxiliary.addEventListener("change", sync);
		const reportError = element("p", "clm-app-notice clm-app-notice--error");
		reportError.id = id("error");
		reportError.setAttribute("role", "alert");
		reportError.setAttribute("tabindex", "-1");
		reportError.hidden = true;
		const reportValidation = createDialogValidationState(reportError, "clm-report-alert");
		const setReportError = (text, control = null, related = []) => {
			reportError.textContent = text || "";
			reportError.hidden = !text;
			reportValidation.sync(text, "error", control, related);
			if (text) reportError.focus?.();
		};
		// An empty box is fine, except when the browser emptied it because what was typed is no number.
		const wrongNumber = (box, most, decimals) => {
			if (box.validity?.badInput) return true;
			const value = Number(box.value);
			const inUnits = value * 10 ** decimals;
			return !(value >= 0 && value <= most) || Math.abs(inUnits - Math.round(inUnits)) > 1e-6;
		};
		const submit = element("button", "", report ? "Update report" : "Send report");
		submit.type = "submit";
		form.append(checkboxRow(shared, "Shared in the ministry this month"), labelled(studies, "Bible studies conducted"));
		if (!ongoingPioneer) form.append(checkboxRow(auxiliary, "Auxiliary pioneer this month"));
		form.append(hoursField);
		if (reportsCredit) form.append(creditField);
		form.append(labelled(remarks, "Comments for the secretary (optional)"), reportError, submit);
		sync();
		const typed = () => JSON.stringify([shared.checked, studies.value, auxiliary.checked, hours.value, credit.value, remarks.value]);
		const drawn = typed();
		let openedEarly = false;
		reportFormStates.set(section, {
			signature: reportFormSignature(person, entry),
			unsent: () => openedEarly || typed() !== drawn,
		});
		form.addEventListener("submit", (event) => {
			event.preventDefault();
			setReportError("");
			if (wrongNumber(studies, 999, 0)) {
				setReportError("Enter a whole number of Bible studies from 0 to 999.", studies);
				return;
			}
			if (!hoursField.hidden && wrongNumber(hours, 744, 2)) {
				setReportError("Enter hours between 0 and 744 (up to two decimal places).", hours, [auxiliary]);
				return;
			}
			if (reportsCredit && wrongNumber(credit, 744, 2)) {
				setReportError("Enter credit hours between 0 and 744 (up to two decimal places).", credit);
				return;
			}
			if (Array.from(remarks.value.trim()).length > 1000) {
				setReportError("Comments can be up to 1,000 characters.", remarks);
				return;
			}
			const body = {
				participantId: person.participantId,
				month: entry.month,
				year: entry.year,
				sharedInMinistry: shared.checked,
				bibleStudies: studies.value === "" ? 0 : Number(studies.value),
				auxiliaryPioneer: !ongoingPioneer && auxiliary.checked,
				hours: hoursField.hidden || hours.value === "" ? null : Number(hours.value),
				remarks: remarks.value.trim(),
			};
			if (reportsCredit) body.creditHours = credit.value === "" ? null : Number(credit.value);
			setBusy(true);
			submit.disabled = true;
			setMessage(`Sending ${person.isSelf ? "your" : `${person.displayName}’s`} report for ${label}…`);
			authenticatedJson("PUT", "reports", {}, body)
				.then((updated) => {
					const overview = validReportOverview(updated);
					// What is typed in the other forms, and not sent, stays.
					renderReports(overview, { keepUnsent: true, sent: reportMonthKey(person.participantId, entry) });
					setMessage(`${reportSentSubject(person, overview.people)} for ${label} sent.`, "success", true);
					// A group overseer's own report (or one he sent for his family) is in his
					// group's month too: read it again so the card shows it as sent.
					reloadGroupReports();
				})
				.catch(async (error) => {
					// A connection that has ended takes every private view away, the group's card too.
					if (await endViewsIfConnectionEnded(error, "The report could not be sent.")) return;
					submit.disabled = false;
					// Said once, in the page's message: no box of the form is to blame for it.
					setMessage(error instanceof Error ? error.message : "The report could not be sent.", "error", true);
				})
				.finally(() => setBusy(false));
		});
		if (!report && !entry.due) {
			// The month is still running, so WordPress does not ask for it yet.
			// It can still be sent early, once the person opens the form.
			const early = element("button", "clm-report-early", "Send early");
			early.type = "button";
			early.setAttribute("aria-label", accessibleLabel("Send early", `report for ${label}`));
			form.hidden = true;
			early.addEventListener("click", () => {
				form.hidden = false;
				early.hidden = true;
				openedEarly = true;
				shared.focus();
			});
			section.append(element("p", "clm-help", `Due from ${reportDayLabel(entry.dueFrom)}. You can send it early.`), early, form);
			return section;
		}
		section.append(form, element("p", "clm-help", reportSentLabel(report, person)));
		return section;
	}

	/** Whose report was sent: said by name once there is more than one person to send for. */
	function reportSentSubject(person, people) {
		if (people.length < 2) return "Report";
		return person.isSelf ? "Your report" : `${person.displayName}’s report`;
	}

	/** Which person and month one section of the report cards is for. */
	function reportMonthKey(participantId, entry) {
		return `${participantId}|${entry.year}|${entry.month}`;
	}

	/**
	 * keepUnsent (a Refresh): a month the person has typed in but not sent stays exactly as it
	 * is, as long as WordPress says the same about it as when its form was drawn. A month that
	 * has since been sent or corrected from another device, or closed by the secretary, is
	 * drawn from what WordPress says now, and what was typed for it is dropped. So is the month
	 * just sent from here (sent, a reportMonthKey).
	 */
	function renderReports(overview, { keepUnsent = false, sent = null } = {}) {
		if (!(reportContent instanceof HTMLElement)) return;
		const months = new Map();
		const cards = overview.people.map((person) => {
			const card = element("section", "clm-settings-card clm-report-card");
			card.append(element("h2", "clm-section-title", person.isSelf ? "My field service report" : `Report for ${person.displayName}`));
			for (const entry of person.reports) {
				const key = reportMonthKey(person.participantId, entry);
				const shown = keepUnsent && key !== sent ? reportViewMonths.get(key) : undefined;
				const state = shown ? reportFormStates.get(shown) : undefined;
				const section = state && state.unsent() && state.signature === reportFormSignature(person, entry)
					? shown
					: reportForm(person, entry);
				months.set(key, section);
				card.append(section);
			}
			return card;
		});
		const help = element("p", "clm-help", "Each month’s report is due from the 1st of the next month. Ask the secretary to change an older month.");
		reportViewNodes = [help, ...cards];
		reportViewPeople = overview.people.map((person) => person.participantId);
		reportViewMonths = months;
		reportLoadError = "";
		reportRetryButton = null;
		const self = overview.people.find((person) => person.isSelf === true);
		reportSelfPioneerStatus = self && typeof self.pioneerStatus === "string" ? self.pioneerStatus : null;
		drawReportView();
		takeReports(overview);
	}

	/**
	 * Draw again only the months just sent from the group's card (period, or every month of
	 * those publishers when it is not known), so what was typed in the other forms, and a form
	 * opened with "Send early", stay as they are. Answers false, drawing nothing, when the
	 * answer no longer lists the same people and months as the cards on screen.
	 */
	function redrawSentReports(overview, participantIds, period) {
		const keys = overview.people.flatMap((person) => person.reports.map((entry) => reportMonthKey(person.participantId, entry)));
		if (keys.length !== reportViewMonths.size || !keys.every((key) => reportViewMonths.has(key))) return false;
		for (const person of overview.people) {
			if (!participantIds.includes(person.participantId)) continue;
			for (const entry of person.reports) {
				if (period && (entry.year !== period.year || entry.month !== period.month)) continue;
				const shown = reportViewMonths.get(reportMonthKey(person.participantId, entry));
				const fresh = reportForm(person, entry);
				shown.replaceChildren(...Array.from(fresh.children));
				// The section on screen now holds the new form: its state goes with it.
				const state = reportFormStates.get(fresh);
				if (state) reportFormStates.set(shown, state);
				else reportFormStates.delete(shown);
			}
		}
		return true;
	}

	/** quiet: after a Refresh, which has already said what it did; a failure keeps the forms shown. */
	async function loadReports({ quiet = false } = {}) {
		if (!(reportContent instanceof HTMLElement) || reportLoading) return;
		reportLoading = true;
		reportLoadError = "";
		if (reportRetryButton) {
			reportRetryButton.setAttribute("aria-disabled", "true");
			reportRetryButton.setAttribute("aria-busy", "true");
		}
		setBusy(true);
		if (!quiet) setMessage("Loading your report…");
		// Not out of a dialog, or a page opened over the reports, whatever is being typed there.
		const sayProblem = (text) => setMessage(text, "error", reportOwnSection === null && !dialogOpen());
		try {
			// Null when a newer answer came in meanwhile: that one is drawn already, unless nothing was yet.
			const reports = await fetchReports() ?? (reportViewNodes.length === 0 ? currentReports : null);
			if (reports === null) return;
			// A Refresh keeps figures typed but not sent (see renderReports).
			renderReports(reports, { keepUnsent: quiet });
			if (!quiet) setMessage("Report form ready.", "success");
		} catch (error) {
			// A connection that has ended takes every private view away, the group's card too.
			if (await endViewsIfConnectionEnded(error, "The report form could not be loaded.")) return;
			const reason = error instanceof Error && error.message ? error.message : "The report form could not be loaded.";
			// A Refresh that cannot read the reports leaves the forms, and what was typed, as they are.
			if (quiet && reportViewNodes.length > 0) {
				sayProblem(reason);
				return;
			}
			reportLoadError = reason;
			reportViewNodes = [];
			reportViewPeople = [];
			reportViewMonths = new Map();
			reportSelfPioneerStatus = null;
			reportLoading = false;
			drawReportView();
			sayProblem(reason);
		} finally {
			reportLoading = false;
			if (reportRetryButton) {
				reportRetryButton.setAttribute("aria-disabled", "false");
				reportRetryButton.setAttribute("aria-busy", "false");
			}
			setBusy(false);
		}
	}

	/**
	 * The group's card sent reports for a month (period): when one is his own, or a family
	 * member's he sends for, read GET /reports again without a word, so that month (see
	 * redrawSentReports) and the report row in To do say it was sent, the row also when his
	 * own cards could not be loaded. A failure leaves them as they are (the Report tab reads
	 * them again).
	 */
	function refreshOwnReports(participantIds, period) {
		const own = [
			currentProfile?.participant?.participantId,
			...reportViewPeople,
			...(currentReports?.people ?? []).map((person) => person.participantId),
		];
		if (!(reportContent instanceof HTMLElement) || !participantIds.some((id) => own.includes(id))) return;
		fetchReports({ afterSend: true })
			.then((fresh) => {
				if (fresh === null) return;
				if (reportViewNodes.length === 0 || redrawSentReports(fresh, participantIds, period)) takeReports(fresh);
				else renderReports(fresh);
			})
			.catch((error) => endViewsIfConnectionEnded(error, "The report form could not be loaded."))
			.catch(() => {});
	}

	/* Group reports: for a group overseer or assistant overseer on his ordinary
	 * publisher connection (since plugin 0.1.226). GET me says which groups he
	 * leads; WordPress checks that again on every request, serves only those
	 * groups, and lets him fill in a report only for a publisher with none saved
	 * for the month. The card reuses the administrator Field service section
	 * (./admin-ops) through the requests below. It is never saved offline. */

	/** The groups he leads, while this page shows a live publisher connection; otherwise null. */
	function groupLeaderState() {
		if (adminHandedOver || groupReportsHeld || offlineSnapshotSavedAt !== null) return null;
		return currentGroupLeader?.canReadReports === true ? currentGroupLeader : null;
	}

	/** Forget the group's card and everything in it; an answer still on its way is dropped. */
	function forgetGroupReports() {
		currentGroupLeader = null;
		groupReportsHeld = false;
		groupReportsCard = null;
		groupReportsReload = null;
		groupReportsGeneration += 1;
		groupReportsFocusPending = false;
		groupReportsPeriod = null;
	}

	/**
	 * Read the group's month again when something outside the card changed it: the month
	 * shown, or `period` (a report alert's month). The card keeps its month while it holds
	 * reports he typed and has not sent (see the Field service section). A card not drawn
	 * yet opens on `period`; one whose section is not ready yet is still loading (or failed
	 * to load): it is made again the next time the Report view is drawn.
	 */
	function reloadGroupReports(period = null) {
		if (!groupLeaderState()) return;
		if (!groupReportsCard) {
			if (period) groupReportsPeriod = period;
			return;
		}
		if (typeof groupReportsReload === "function") {
			Promise.resolve(groupReportsReload(period)).catch(() => {});
			return;
		}
		groupReportsCard = null;
		groupReportsGeneration += 1;
		if (period) groupReportsPeriod = period;
		drawReportView();
	}

	/**
	 * Keep the group's card and what he typed while a refresh failed: hidden and closed (its
	 * requests check groupLeaderState) until resumeGroupReports, never saved on this device.
	 */
	function holdGroupReports() {
		if (currentGroupLeader !== null) groupReportsHeld = true;
	}

	/**
	 * A refresh succeeded after one that failed: the card kept meanwhile shows again as it was.
	 * One whose section had not finished loading (it found itself closed) is made again.
	 */
	function resumeGroupReports() {
		if (!groupReportsHeld) return;
		groupReportsHeld = false;
		if (groupReportsCard && typeof groupReportsReload !== "function") {
			groupReportsCard = null;
			groupReportsGeneration += 1;
		}
		drawReportView();
	}

	/** Take in GET me's groupLeader. A change (or its end) takes the card down; it is drawn again when the Report view shows. */
	function applyGroupLeader(next) {
		if (JSON.stringify(next ?? null) === JSON.stringify(currentGroupLeader)) {
			resumeGroupReports();
			return;
		}
		forgetGroupReports();
		currentGroupLeader = next ?? null;
		drawReportView();
	}

	/** Remove the group's card when WordPress says he no longer leads a group. */
	function endGroupReports(error) {
		if (!isNotGroupLeader(error)) return false;
		groupLeaderRefusals += 1;
		forgetGroupReports();
		drawReportView();
		setMessage("This device can no longer show your group's reports.", "error", true);
		return true;
	}

	/**
	 * The Report view: the person's own report cards, then the group's card for a group
	 * overseer. The group's card is made (and its section loaded) only while the Report
	 * view shows, and then kept, so switching tabs sends nothing again.
	 */
	function drawReportView() {
		if (!(reportContent instanceof HTMLElement)) return;
		// Pioneer hours or the application form, opened from the buttons below, covers the rest.
		if (reportOwnSection) {
			reportRetryButton = null;
			// Already there: putting it in again would take the focus out of it.
			if (reportContent.children.length !== 1 || reportContent.children[0] !== reportOwnSection.node) {
				reportContent.replaceChildren(reportOwnSection.node);
			}
			return;
		}
		if (!groupReportsCard && activeView === "report" && groupLeaderState()) {
			groupReportsCard = groupReportsSection(groupLeaderState());
		}
		// A card kept while a refresh failed (or over the saved offline copy) is not shown.
		const card = groupReportsCard && groupLeaderState() ? groupReportsCard : null;
		const actions = ownSectionActions();
		let errorCard = null;
		reportRetryButton = null;
		if (reportViewNodes.length === 0 && reportLoadError) {
			const rendered = renderLoadErrorState(
				reportContent,
				"Your field service report could not be loaded right now. Check your connection and try again.",
				() => loadReports().catch((error) => setMessage(error.message, "error", true)),
				{
					doc: document,
					// No loadingText: loadReports() says "Loading your report…" itself.
					title: "Report could not be loaded",
					disabled: reportLoading,
					focusAlert: false,
					replace: false,
					focusTarget: () => {
						if (activeView !== "report") return null;
						if (reportLoadError && reportRetryButton) return reportRetryButton;
						return reportContent.querySelector?.("h2, h3") || participantTitle;
					},
				}
			);
			errorCard = rendered.card;
			reportRetryButton = rendered.retryButton;
		}
		// "Back to my report" leaves the focus on a button of actions, and the reports come in after it.
		const focusedAction = typeof document !== "undefined" ? document.activeElement?.dataset?.clmOwnSection : undefined;
		reportContent.replaceChildren(
			...(actions ? [actions] : []),
			...reportViewNodes,
			...(errorCard ? [errorCard] : []),
			...(card ? [card] : [])
		);
		if (focusedAction && !focusOwnSectionAction(focusedAction)) focusViewTitle();
		if (groupReportsFocusPending && card && activeView === "report") {
			groupReportsFocusPending = false;
			groupReportsCard.setAttribute("tabindex", "-1");
			groupReportsCard.focus({ preventScroll: true });
			if (typeof groupReportsCard.scrollIntoView === "function") groupReportsCard.scrollIntoView({ block: "start" });
		}
	}

	/* A person's own Pioneer hours (a current regular pioneer: GET me's pioneerHours; since
	 * plugin 0.1.269 also an approved auxiliary pioneer: GET me's pioneerHoursAuxiliary; and a
	 * special pioneer or field missionary, without a goal: GET me's pioneerHoursTotals) and
	 * application for auxiliary pioneer service (a publisher who is not a pioneer, an approved
	 * auxiliary pioneer included, who then has both buttons), since plugin 0.1.240. Each opens from a button at the top of the Report view, over the report
	 * cards, and is drawn by ./admin-ops through the requests below, as the administrator app
	 * draws it. WordPress checks who may use them on every request. Never saved offline. */

	/** While this page shows a live publisher connection (not the saved copy, not an administrator). */
	function ownSectionsAvailable() {
		return !adminHandedOver && offlineSnapshotSavedAt === null && currentProfile !== null;
	}

	function pioneerHoursAvailable() {
		return ownSectionsAvailable() && (currentProfile.pioneerHours === true || pioneerHoursAuxiliary() || pioneerHoursTotals());
	}

	/** GET me said the person is an approved auxiliary pioneer: only then is auxiliary=1 sent. */
	function pioneerHoursAuxiliary() {
		return currentProfile?.pioneerHoursAuxiliary === true && currentProfile.pioneerHours !== true;
	}

	/** GET me said the person has totals and no goal (a special pioneer or field missionary): only then is totals=1 sent. */
	function pioneerHoursTotals() {
		return currentProfile?.pioneerHoursTotals === true && currentProfile.pioneerHours !== true && !pioneerHoursAuxiliary();
	}

	/** What a read of GET pioneer-hours says about the answer this page can show. */
	function pioneerHoursModeQuery() {
		if (pioneerHoursAuxiliary()) return { auxiliary: "1" };
		return pioneerHoursTotals() ? { totals: "1" } : {};
	}

	/** Offered once GET reports has said the person is not a pioneer; WordPress says whether they may apply. */
	function auxiliaryPioneerAvailable() {
		return ownSectionsAvailable() && reportSelfPioneerStatus === "none";
	}

	/** The buttons at the top of the Report view, or null when neither is offered. */
	function ownSectionActions() {
		const names = [
			...(pioneerHoursAvailable() ? ["pioneer-hours"] : []),
			...(auxiliaryPioneerAvailable() ? ["auxiliary-pioneer"] : []),
		];
		if (names.length === 0) return null;
		const row = element("div", "clm-overview-actions clm-report-actions");
		for (const name of names) {
			const button = element("button", "clm-button", OWN_SECTION_TITLES[name]);
			button.type = "button";
			button.dataset.clmOwnSection = name;
			button.addEventListener("click", () => openOwnSection(name));
			row.append(button);
		}
		return row;
	}

	/** A dialog is open: one of this page's, or of a section drawn by ./admin-ops. */
	function dialogOpen() {
		return participantDialogBackdrop !== null || document.querySelector(".clm-ops-dialog-overlay") !== null;
	}

	/** A section's dialog is still saving a change: it stays, to say how that went. */
	function ownSectionSaving() {
		return reportOwnSection !== null
			&& typeof document.querySelector === "function"
			&& document.querySelector(".clm-ops-dialog-overlay[data-clm-saving]") !== null;
	}

	/**
	 * Close the open section and its dialog (the section mounts it on the page itself, see
	 * admin-web-ops.mjs mountOverlayModal); an answer still on its way is dropped. Answers
	 * whether one was open.
	 */
	function closeOwnSection() {
		ownSectionGeneration += 1;
		if (reportOwnSection === null) return false;
		reportOwnSection = null;
		dismissSectionDialogs();
		return true;
	}

	/** Take away the dialogs of a section drawn by ./admin-ops. */
	function dismissSectionDialogs() {
		if (typeof document.querySelectorAll !== "function") return;
		for (const overlay of document.querySelectorAll(".clm-ops-dialog-overlay")) {
			if (overlay === participantDialogBackdrop) continue;
			overlay.dispatchEvent(new CustomEvent("clm-ops-dialog-dismiss"));
			overlay.remove();
		}
		document.documentElement?.classList?.toggle("clm-dialog-open", document.querySelector(".clm-ops-dialog-overlay") !== null);
	}

	/** Puts the focus on the Report view's button for one of them. Answers whether it is there. */
	function focusOwnSectionAction(name) {
		const button = Array.from(reportContent.querySelectorAll?.("[data-clm-own-section]") ?? [])
			.find((action) => action.dataset.clmOwnSection === name);
		button?.focus({ preventScroll: true });
		return button !== undefined;
	}

	/** Open Pioneer hours or the application form over the Report view. */
	function openOwnSection(name, { fromInbox = false } = {}) {
		if (!(reportContent instanceof HTMLElement) || !ownSectionsAvailable()) return;
		if (name === "pioneer-hours" && !pioneerHoursAvailable()) return;
		closeOwnSection();
		const generation = ownSectionGeneration;
		const deviceId = currentProfile?.deviceId ?? null;
		const node = element("section", "clm-settings-card clm-report-card clm-own-section");
		node.dataset.clmOwnSectionOpen = name;
		node.setAttribute("aria-label", OWN_SECTION_TITLES[name]);
		const back = element("button", "clm-button clm-own-section-back", "Back to my report");
		back.type = "button";
		back.addEventListener("click", () => {
			closeOwnSection();
			drawReportView();
			if (!focusOwnSectionAction(name)) focusViewTitle();
			// Opened from More, so the reports were not read yet (see showView).
			if (reportViewNodes.length === 0 && reportLoadError === "") {
				loadReports().catch((error) => setMessage(error.message, "error", true));
			}
		});
		const body = element("div", "clm-own-section-body");
		body.append(element("p", "clm-empty-state", `Loading ${OWN_SECTION_TITLES[name]}…`));
		node.append(back, body);
		reportOwnSection = { name, node };
		drawReportView();
		if (!fromInbox && typeof window.scrollTo === "function") window.scrollTo(0, 0);
		mountOwnSection(name, body, generation, deviceId).catch(() => {});
	}

	/**
	 * Load `./admin-ops`, mount one embedded section into `container`, and show an inline retry
	 * card if loading or rendering fails while `isCurrent()` still holds.
	 */
	async function mountEmbeddedOpsSection({
		section,
		container,
		isCurrent,
		unavailableMessage,
		loadErrorMessage,
		loadingText,
		onRetry,
		focusTarget,
		extraHelpers = {},
		options = {},
	}) {
		try {
			const ops = await import("./admin-ops");
			if (!isCurrent()) return;
			if (!ops || typeof ops.renderOpsSection !== "function") {
				throw new Error(unavailableMessage);
			}
			await ops.renderOpsSection(section, container, {
				...options,
				helpers: {
					element,
					showMessage: (text, kind, focus, messageOptions) => {
						if (isCurrent()) setMessage(text, kind === "success" || kind === "error" ? kind : "info", false, messageOptions);
					},
					withdrawMessage: (text) => {
						if (isCurrent()) withdrawConnectedToast(text);
					},
					mountAccessibleModal,
					createValidationState: (alertEl) => createDialogValidationState(alertEl, "clm-ops-dialog-alert"),
					...extraHelpers,
				},
			});
		} catch (error) {
			if (!isCurrent()) return;
			renderLoadErrorState(
				container,
				errorText(error, loadErrorMessage),
				() => {
					if (!isCurrent()) return;
					return onRetry();
				},
				{
					doc: document,
					embedded: true,
					loadingText,
					...(focusTarget ? { focusTarget } : {}),
				}
			);
		}
	}

	async function mountOwnSection(name, container, generation, deviceId) {
		const current = () => generation === ownSectionGeneration && ownSectionsAvailable() && currentProfile.deviceId === deviceId;
		// As GET me said when the section was opened; it is opened again after a change.
		const auxiliary = name === "pioneer-hours" && pioneerHoursAuxiliary();
		const totals = name === "pioneer-hours" && pioneerHoursTotals();
		return mountEmbeddedOpsSection({
			section: name,
			container,
			isCurrent: current,
			unavailableMessage: "This section is unavailable in this web app.",
			loadErrorMessage: "This section could not be loaded.",
			loadingText: `Loading ${OWN_SECTION_TITLES[name] || "section"}…`,
			onRetry: () => mountOwnSection(name, container, generation, deviceId),
			focusTarget: () => (current() ? (container.querySelector?.("h1, h2, h3, h4, h5, h6") || container) : null),
			extraHelpers: { deliverPdf, createPdfShareController },
			options: {
				// A person's own: WordPress decides by the linked publisher, not by a scope.
				scopes: [],
				profile: null,
				isCurrent: current,
				onNotEligible: () => {
					// No longer someone who keeps Pioneer hours: the button goes when the Report view is drawn again.
					if (current() && name === "pioneer-hours") {
						currentProfile = { ...currentProfile, pioneerHours: false, pioneerHoursAuxiliary: false, pioneerHoursTotals: false };
					}
				},
				// The section asks for the auxiliary answer (auxiliary=1) only then.
				pioneerHoursAuxiliary: auxiliary,
				// The same for the answer without a goal (totals=1).
				pioneerHoursTotals: totals,
				request: (method, path, options) => ownSectionRequest(name, generation, deviceId, method, path, options || {}, auxiliary, totals),
			},
		});
	}

	function closedOwnSectionError() {
		const error = new Error("This section was closed.");
		error.code = "local_own_section_closed";
		return error;
	}

	async function ownSectionRequest(name, generation, deviceId, method, path, { query = {}, body = null } = {}, auxiliary = false, totals = false) {
		const route = String(path || "").replace(/^\/+/, "");
		if (!(OWN_SECTION_ROUTES[name] ?? []).some(([allowed, pattern]) => allowed === method && pattern.test(route))
			|| !ownSectionQueryAllowed(name, method, route, query, auxiliary, totals)) {
			throw new Error("This request is not part of this section.");
		}
		if (generation !== ownSectionGeneration || !deviceId) throw closedOwnSectionError();
		let answer;
		try {
			answer = await authenticatedJson(method, route, query, method === "GET" || method === "DELETE" ? null : body, deviceId);
		} catch (error) {
			// A connection that has ended takes every private view away, this section too.
			if (generation === ownSectionGeneration) await endViewsIfConnectionEnded(error, "This section could not be loaded.");
			throw error;
		}
		if (generation !== ownSectionGeneration) throw closedOwnSectionError();
		return answer;
	}

	/* Meeting attendance on a publisher connection (since plugin 0.1.307): an active elder sees
	 * and edits it as on the Android app, and a hall attendant or sound operator enters this
	 * week's and last week's counts (GET me's canViewAttendance, canEditAttendance and
	 * attendanceEntry). WordPress checks who may on every request. Drawn by ./admin-ops, once
	 * opened from More, and kept with what was typed until the access or the connection ends.
	 * Never saved offline. */

	/** What GET me allows, as a name: a change of it makes the section anew. Null for nothing. */
	function attendanceAccess() {
		if (!ownSectionsAvailable() || !(attendanceContent instanceof HTMLElement)) return null;
		if (currentProfile.canViewAttendance === true) return currentProfile.canEditAttendance === true ? "edit" : "view";
		return currentProfile.attendanceEntry ? "entry" : null;
	}

	function attendanceAvailable() {
		return attendanceAccess() !== null;
	}

	/** Forget the section and everything in it; an answer still on its way is dropped. */
	function forgetAttendance() {
		if (attendanceSection === null) return;
		attendanceSection.guard?.cleanup?.();
		attendanceSection = null;
		dismissSectionDialogs();
		attendanceContent.replaceChildren();
	}

	/**
	 * The section was made for other access than WordPress allows now: an elder's months and
	 * graphs do not stay for an attendant. It is made anew, after the usual question when counts
	 * were typed and not saved; with another view on the page, that waits until it is opened.
	 */
	function renewAttendance() {
		const section = attendanceSection;
		const renew = () => {
			if (section !== attendanceSection) return;
			forgetAttendance();
			if (activeView === "attendance" && attendanceAvailable()) openAttendance();
		};
		const guard = attendanceAvailable() ? section.guard : null;
		if (guard?.isSaving()) {
			// Its answer first: a count that WordPress refused is still there to be asked about.
			Promise.resolve(guard.save()).catch(() => {}).then(() => {
				if (section === attendanceSection && section.access !== attendanceAccess()) renewAttendance();
			});
		} else if (!guard || guard.getDirtyCount() === 0) {
			renew();
		} else if (activeView === "attendance") {
			guard.sync();
			guard.ask(renew);
		}
	}

	/** The Attendance view shows: a section already made is read again, unless it holds changes. */
	function openAttendance() {
		const access = attendanceAccess();
		const deviceId = currentProfile?.deviceId ?? null;
		if (attendanceSection && attendanceSection.deviceId !== deviceId) forgetAttendance();
		if (attendanceSection && attendanceSection.access !== access) {
			renewAttendance();
			return;
		}
		if (attendanceSection?.reload) {
			attendanceSection.guard?.sync?.();
			Promise.resolve(attendanceSection.reload({ preserveOnNetworkError: true })).catch(() => {});
			return;
		}
		// Still being made: it draws itself.
		if (attendanceSection) return;
		attendanceSection = { access, deviceId, reload: null, guard: null };
		mountAttendance(attendanceSection).catch(() => {});
	}

	/** GET me's word on attendance and public witnessing; the other views read the whole profile on their Refresh. */
	async function readAttendanceAccess(section) {
		const raw = await authenticatedJson("GET", "me", {}, null, section.deviceId, OFFLINE_READ_TIMEOUT_MS);
		const { canViewAttendance, canEditAttendance, attendanceEntry, publicWitnessing } = validateProfile(raw, section.deviceId);
		if (section !== attendanceSection || !currentProfile) return;
		currentProfile = { ...currentProfile, canViewAttendance, canEditAttendance, attendanceEntry, publicWitnessing };
		if (!publicWitnessingAvailable()) endOwnShifts();
		syncParticipantNav();
		if (!attendanceAvailable()) setMessage(ATTENDANCE_ENDED_MESSAGE, "error", true);
	}

	/** The top bar's Refresh: asks first when counts were typed and not saved. */
	function refreshAttendance() {
		const section = attendanceSection;
		if (!section?.reload) {
			forgetAttendance();
			openAttendance();
			return;
		}
		const run = async () => {
			setBusy(true);
			// What this person may do now comes first: a changed access makes the section anew.
			await readAttendanceAccess(section).catch(() => {}).finally(() => setBusy(false));
			if (section !== attendanceSection) return;
			if (section.access !== attendanceAccess()) renewAttendance();
			else await Promise.resolve(section.reload()).catch(() => {});
		};
		// The graph is read again without touching what was typed in the Record view.
		if (section.guard && !section.guard.reloadKeepsChanges()) section.guard.ask(run);
		else run();
	}

	/** WordPress no longer lets this person see attendance, or enter counts. */
	function endAttendance(error) {
		if (error?.status !== 403 || serverErrorCode(error) !== "forbidden") return false;
		currentProfile = { ...currentProfile, canViewAttendance: false, canEditAttendance: false, attendanceEntry: null };
		forgetAttendance();
		syncParticipantNav();
		setMessage(ATTENDANCE_ENDED_MESSAGE, "error", true);
		return true;
	}

	async function mountAttendance(section) {
		const current = () => section === attendanceSection && attendanceAvailable();
		const container = element("div", "");
		attendanceContent.replaceChildren(container);
		container.append(element("p", "clm-empty-state", "Loading attendance…"));
		return mountEmbeddedOpsSection({
			section: "attendance",
			container,
			isCurrent: current,
			unavailableMessage: "Attendance is unavailable in this web app.",
			loadErrorMessage: "Attendance could not be loaded.",
			loadingText: "Loading attendance…",
			onRetry: () => mountAttendance(section),
			options: {
				// A publisher connection holds no attendance scope: WordPress decides by the person.
				scopes: [],
				currentProfile: () => (current() ? currentProfile : null),
				topbarRefresh: true,
				isShown: () => activeView === "attendance",
				registerReload: (reload) => {
					section.reload = reload;
				},
				registerDirtyGuard: (guard) => {
					section.guard = guard;
				},
				request: (method, path, options) => attendanceRequest(section, method, path, options || {}),
			},
		});
	}

	async function attendanceRequest(section, method, path, { query = {}, body = null } = {}) {
		const route = String(path || "").replace(/^\/+/, "");
		if (!ATTENDANCE_ROUTES.has(`${method} ${route}`)) throw new Error("This request is not part of Attendance.");
		const closed = () => Object.assign(new Error("Attendance was closed."), { code: "local_attendance_closed" });
		if (section !== attendanceSection || !section.deviceId) throw closed();
		let answer;
		try {
			answer = await authenticatedJson(method, route, query, method === "GET" ? null : body, section.deviceId);
		} catch (error) {
			if (section === attendanceSection && !endAttendance(error)) {
				await endViewsIfConnectionEnded(error, "Attendance could not be loaded.");
			}
			throw error;
		}
		if (section !== attendanceSection) throw closed();
		return answer;
	}

	function groupReportsSection(leader) {
		const title = groupReportsTitle(leader);
		const card = element("section", "clm-settings-card clm-report-card clm-group-reports");
		card.setAttribute("aria-label", title);
		card.dataset.clmGroupReports = "1";
		const body = element("div", "clm-group-reports-body");
		body.append(element("p", "clm-empty-state", `Loading ${title}…`));
		card.append(body);
		const period = groupReportsPeriod;
		groupReportsPeriod = null;
		mountGroupReports(body, leader, title, period).catch(() => {});
		return card;
	}

	async function mountGroupReports(container, leader, title, period) {
		const generation = groupReportsGeneration;
		const deviceId = currentProfile?.deviceId ?? null;
		const current = () => generation === groupReportsGeneration && groupLeaderState() !== null;
		return mountEmbeddedOpsSection({
			section: "field-service",
			container,
			isCurrent: current,
			unavailableMessage: "The group reports are unavailable in this web app.",
			loadErrorMessage: "The group reports could not be loaded.",
			loadingText: `Loading ${title}…`,
			onRetry: () => mountGroupReports(container, leader, title, period),
			focusTarget: () => (current() ? (container.querySelector?.("h1, h2, h3, h4, h5, h6") || container) : null),
			extraHelpers: { deliverPdf, createPdfShareController },
			options: {
				// A publisher connection holds no field-service scope: WordPress decides by his
				// leadership, and canRead and canWrite answer from the last GET me.
				scopes: [],
				profile: null,
				groupLeader: true,
				title,
				initialPeriod: period,
				canRead: () => current() && groupLeaderState()?.canReadReports === true,
				canWrite: () => current() && groupLeaderState()?.canEnterMissingReports === true,
				registerReload: (reload) => {
					if (current()) groupReportsReload = reload;
				},
				onReportsSent: (participantIds, sentPeriod) => {
					if (!current() || !Array.isArray(participantIds)) return;
					// The month they were sent for; without it, every month of theirs is read again.
					const known = Number.isInteger(sentPeriod?.year) && Number.isInteger(sentPeriod?.month);
					refreshOwnReports(participantIds, known ? { year: sentPeriod.year, month: sentPeriod.month } : null);
				},
				request: (method, path, options) => groupReportsRequest(generation, deviceId, method, path, options || {}),
				requestPdf: (path, options) => groupReportsPdf(generation, deviceId, path, options || {}),
			},
		});
	}

	/** The route a group reports request names, or an error when it is not one of the contract's. */
	function groupReportRoute(method, path) {
		const route = String(path || "").replace(/^\/+/, "");
		if (!GROUP_REPORT_ROUTES.has(`${method} ${route}`)) {
			throw new Error("This request is not part of the group reports.");
		}
		return route;
	}

	function closedGroupReportsError() {
		const error = new Error("The group reports were closed.");
		error.code = "local_group_reports_closed";
		return error;
	}

	/** A refused group reports request: no longer a group overseer, or the connection has ended. */
	async function groupReportsRefused(generation, error) {
		if (generation !== groupReportsGeneration) return;
		if (endGroupReports(error)) return;
		await endViewsIfConnectionEnded(error, "The group reports could not be loaded.");
	}

	async function groupReportsRequest(generation, deviceId, method, path, { query = {}, body = null } = {}) {
		const route = groupReportRoute(method, path);
		if (generation !== groupReportsGeneration || !deviceId) throw closedGroupReportsError();
		let answer;
		try {
			answer = await authenticatedJson(method, route, query, method === "GET" ? null : body, deviceId);
		} catch (error) {
			await groupReportsRefused(generation, error);
			throw error;
		}
		if (generation !== groupReportsGeneration) throw closedGroupReportsError();
		// A month's list is shown only when WordPress answered it as for a group overseer.
		if (method === "GET" && answer?.groupLeaderAccess !== true) {
			throw new Error("WordPress did not answer as for a group overseer. Refresh to try again.");
		}
		return answer;
	}

	async function groupReportsPdf(generation, deviceId, path, { query = {} } = {}) {
		const route = groupReportRoute("GET", path);
		if (route !== "field-service/report" || generation !== groupReportsGeneration || !deviceId) throw closedGroupReportsError();
		let file;
		try {
			file = await authenticatedFile(route, query, "application/pdf", MAX_GROUP_REPORT_PDF_BYTES, deviceId);
		} catch (error) {
			await groupReportsRefused(generation, error);
			throw error;
		}
		if (generation !== groupReportsGeneration) {
			file.bytes.fill(0);
			throw closedGroupReportsError();
		}
		if (!isPdfBytes(file.bytes, MAX_GROUP_REPORT_PDF_BYTES)) {
			file.bytes.fill(0);
			throw new Error("The group report is not a valid PDF.");
		}
		const named = /filename="([A-Za-z0-9._-]{1,120}\.pdf)"/.exec(file.disposition);
		return { bytes: file.bytes, filename: named ? named[1] : "field-service-report.pdf" };
	}

	/* Schedule: the congregation's schedule, read-only, as an Android
	 * participant phone shows it (since plugin 0.1.221). One week at a time,
	 * from Monday; the person's own rows are marked by their linked publisher,
	 * never by name. Nothing here changes an assignment, whatever the answer's
	 * policies say; only a visiting speaker's hospitality can be offered. */

	/** The linked publisher this device acts for; offline, the one in the saved copy. */
	function scheduleOwnParticipantId() {
		const id = currentProfile?.participant?.participantId;
		return typeof id === "string" && id !== "" ? id : scheduleSavedParticipantId;
	}

	/**
	 * A labelled row of the schedule: a role and who holds it. The person's
	 * own row is tinted and starts with a "You" chip that VoiceOver reads as
	 * "Your assignment".
	 */
	function scheduleRow(label, value, holderParticipantId, anchor = null, note = null) {
		const mine = scheduleAssignmentIsMine(scheduleOwnParticipantId(), holderParticipantId);
		const row = element("div", mine ? "clm-schedule-row clm-schedule-own" : "clm-schedule-row");
		if (anchor) row.dataset.clmScheduleAnchor = anchor;
		if (mine) row.append(scheduleYouChip());
		if (label) row.append(element("p", "clm-assignment-category", label));
		row.append(element("p", "clm-schedule-name", value));
		if (note) row.append(element("p", "clm-help", note));
		return row;
	}

	function scheduleYouChip() {
		const chip = element("span", "clm-schedule-you-chip");
		const shown = element("span", "", "You");
		shown.setAttribute("aria-hidden", "true");
		chip.append(shown, element("span", "clm-sr-only", "Your assignment"));
		return chip;
	}

	/** A card's kind, its date (with "Today" on the site's today) and its date as a heading. */
	function scheduleCardHeader(card, eyebrow, date, dateText, today) {
		card.append(element("p", "clm-assignment-category", eyebrow), element("h3", "clm-schedule-date", dateText));
		if (date === today) card.append(element("p", "clm-schedule-today", "Today"));
	}

	/**
	 * What is unusual about a week's meetings: one or both cancelled (cancelledLabel says which, or
	 * is null), the midweek meeting moved, or a circuit overseer's visit.
	 */
	function scheduleWeekBadges(card, week, cancelledLabel, timezone) {
		if (cancelledLabel) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", cancelledLabel));
		}
		if (!week.midweekCancelled && week.rescheduled && week.nominalMeetingDate !== week.meetingDate) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--review", `Meeting moved from ${formatSiteDate(week.nominalMeetingDate, timezone)}.`));
		}
		if (week.circuitVisit) {
			card.append(element("p", "clm-assignment-status", "Circuit overseer visit this week."));
		}
	}

	/** What stands where a name would be: in a month that is not published it may still wait. */
	function scheduleEmptyPlace(schedule, kind, month) {
		return scheduleNotPublished(schedule, kind, month) ? NOT_PUBLISHED_YET : "Not assigned";
	}

	/** Said once for names or a whole section that wait to be published, instead of in every row. */
	function scheduleNotPublishedLine(text = NOT_PUBLISHED_YET) {
		return element("p", "clm-schedule-unpublished", text);
	}

	/** A month of a schedule with nothing published yet, shown inline in All dates mode. */
	function scheduleNotPublishedMonthCard(kind, month) {
		const card = element("article", "clm-app-card clm-schedule-card clm-schedule-unpublished-card");
		card.dataset.clmNotPublished = `${kind}:${month}`;
		card.append(
			element("h3", "clm-schedule-unpublished-title", NOT_PUBLISHED_YET),
			element("p", "clm-schedule-unpublished-body", scheduleNotPublishedMonthText(kind, month))
		);
		return card;
	}

	/** Interleaves `[month, card]` notices chronologically into `[month, card]` entries. */
	function interleaveMonthNotices(entries, notices) {
		const pending = [...notices].sort(([left], [right]) => left.localeCompare(right));
		const cards = [];
		for (const [month, card] of entries) {
			while (pending.length > 0 && month && pending[0][0] <= month) {
				cards.push(pending.shift()[1]);
			}
			cards.push(card);
		}
		for (const [, card] of pending) cards.push(card);
		return cards;
	}

	function scheduleMeetingCard(week, schedule, today) {
		const card = element("article", "clm-app-card clm-schedule-card");
		scheduleCardHeader(card, schedule.terminology.midweekMeetingLabel, week.meetingDate, formatSiteDate(week.meetingDate, schedule.timezone), today);
		scheduleWeekBadges(card, week, week.midweekCancelled ? "Meeting cancelled" : null, schedule.timezone);
		// A cancelled meeting's programme only matters while somebody is still assigned in it.
		const anyName = week.parts.some((part) => part.slots.some((slot) => slot.assignment));
		if (week.midweekCancelled && !anyName) return card;
		const emptyPlace = scheduleEmptyPlace(schedule, "midweek", week.scheduleMonth);
		// With no name in it at all, that is said here and the programme follows without its rows of roles.
		const namesToCome = emptyPlace === NOT_PUBLISHED_YET && !anyName && week.parts.length > 0;
		if (namesToCome) card.append(scheduleNotPublishedLine("Names not published yet"));
		if (week.bibleReading.trim()) card.append(element("p", "", `Bible reading: ${week.bibleReading}`));
		if (week.parts.length === 0) {
			card.append(element("p", "clm-empty-state", "The programme has not been added yet."));
		}
		week.parts.forEach((part, index) => {
			const block = element("div", "clm-schedule-part");
			if (scheduleShowsPartSection(week.parts, index)) {
				block.append(element("p", "clm-schedule-section-chip", scheduleSectionLabel(part.section)));
			}
			const serviceTalk = part.circuitVisitRole === "serviceTalk";
			const slots = serviceTalk || namesToCome ? [] : part.slots;
			// "Chairman" over a single Chairman row says it twice.
			const titleRepeatsRole = slots.length === 1 && part.title.trim().toLowerCase() === scheduleRoleLabel(slots[0].role).toLowerCase();
			if (!titleRepeatsRole && part.title.trim()) block.append(element("h4", "clm-assignment-title", part.title));
			const details = [];
			if (part.duration !== null) details.push(`${part.duration} min`);
			if (part.songNumber !== null) details.push(`Song ${part.songNumber}`);
			if (part.startTimeOverride) details.push(`Starts at ${part.startTimeOverride}`);
			if (details.length > 0) block.append(element("p", "clm-help", details.join(" • ")));
			if (serviceTalk) {
				const panel = element("div", "clm-schedule-panel");
				panel.append(
					element("p", "clm-assignment-category", "Circuit overseer"),
					element("p", "clm-schedule-name", part.externalSpeakerName?.trim() || "Name TBD")
				);
				block.append(panel);
			}
			const showClassroom = slots.some((slot) => slot.classroom && slot.classroom !== "main");
			for (const slot of slots) {
				const baseRole = scheduleRoleLabel(slot.role);
				const roomLabel = slot.classroom === "aux_1"
					? "Auxiliary classroom 1"
					: slot.classroom === "aux_2"
						? "Auxiliary classroom 2"
						: "Main hall";
				block.append(scheduleRow(
					showClassroom ? `${baseRole} (${roomLabel})` : baseRole,
					slot.assignment?.displayName.trim() || emptyPlace,
					slot.assignment?.participantId ?? null,
					slot.assignment ? `meeting:${slot.assignment.id}` : null
				));
			}
			card.append(block);
		});
		return card;
	}

	function scheduleMeetingLabel(meeting, terminology) {
		return meeting === "weekend" ? terminology.weekendMeetingLabel : terminology.midweekMeetingLabel;
	}

	function scheduleSupportCard(team, schedule, today) {
		const week = team.week;
		const card = element("article", "clm-app-card clm-schedule-card");
		// In a week with one cancelled meeting the team serves only at the other.
		const oneHeld = week.midweekCancelled !== week.weekendCancelled;
		const firstHeld = oneHeld && week.midweekCancelled ? week.weekendDate : week.meetingDate;
		const dates = (oneHeld ? [firstHeld] : [...new Set([week.meetingDate, week.weekendDate])].sort())
			.map((date) => formatSiteDate(date, schedule.timezone));
		scheduleCardHeader(card, "Support team", firstHeld, dates.join(" and "), today);
		const cancelledLabel = oneHeld
			? (week.midweekCancelled ? "Midweek meeting cancelled" : "Weekend meeting cancelled")
			: (week.midweekCancelled ? "Meetings cancelled" : null);
		scheduleWeekBadges(card, week, cancelledLabel, schedule.timezone);
		const emptyPlace = scheduleEmptyPlace(schedule, "support", week.scheduleMonth);
		for (const slot of team.slots) {
			// A role at one meeting says which; the team serves at both otherwise.
			const meetings = slot.meetingScope === "both" ? ["midweek", "weekend"] : [slot.meetingScope];
			card.append(scheduleRow(
				slot.roleLabel,
				slot.displayName.trim() || emptyPlace,
				slot.participantId,
				meetings.map((meeting) => `support:${slot.id}:${meeting}`).join(" "),
				meetings.length === 1 ? `${scheduleMeetingLabel(meetings[0], schedule.terminology)} only` : null
			));
		}
		// WordPress sends the names that are published, and no place for the others.
		if (emptyPlace === NOT_PUBLISHED_YET && !(week.midweekCancelled && week.weekendCancelled)) card.append(scheduleNotPublishedLine("The rest is not published yet"));
		return card;
	}

	/** A weekend meeting that an event cancels, in the place of its talk. */
	function scheduleWeekendCancelledCard(week, schedule, today) {
		const card = element("article", "clm-app-card clm-schedule-card");
		card.dataset.clmScheduleCancelledWeekend = week.weekendDate;
		scheduleCardHeader(card, schedule.terminology.weekendMeetingLabel, week.weekendDate, formatSiteDate(week.weekendDate, schedule.timezone), today);
		card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", "Meeting cancelled"));
		return card;
	}

	/** The weekend's talks, the weekends that are cancelled, and those with no talk but something else to show, by date. */
	function scheduleWeekendCardEntries(sections, schedule, today) {
		const { byTalk, alone } = weekendsByTalk(sections.weekends, sections.publicTalks);
		return [
			...sections.meetingWeeks.filter((week) => week.weekendCancelled)
				.map((week) => [week.weekendDate, scheduleWeekendCancelledCard(week, schedule, today)]),
			...sections.publicTalks.map((talk) => [talk.date, schedulePublicTalkCard(talk, schedule, today, byTalk.get(talk.id) ?? null)]),
			...alone.map((weekend) => [weekend.date, scheduleWeekendCard(weekend, schedule, today)])
		].sort(([left], [right]) => left.localeCompare(right))
			.map(([date, card]) => [scheduleOwnerMonth(date), card]);
	}

	function scheduleWeekendCards(sections, schedule, today) {
		return scheduleWeekendCardEntries(sections, schedule, today).map(([, card]) => card);
	}

	/** Who conducts the Watchtower study; nothing when the congregation has no conductor for it. */
	function scheduleConductorRows(weekend) {
		const conductor = weekend?.conductor;
		return conductor?.name
			? [scheduleRow("Watchtower conductor", conductor.name, conductor.participantId, conductorAnchor(weekend.date))]
			: [];
	}

	/** What follows the public talk on the weekend of a circuit overseer's visit. */
	function scheduleVisitRows(weekend) {
		if (!weekend?.circuitVisit) return [];
		const words = visitWeekendWords(weekend.circuitVisit);
		return [
			scheduleRow("Concluding talk", words.concludingTalk, null),
			scheduleRow("Closing song", words.closingSong, null),
		];
	}

	/** A weekend without a talk of its own on the schedule: the circuit overseer's programme, or only the conductor. */
	function scheduleWeekendCard(weekend, schedule, today) {
		const card = element("article", "clm-app-card clm-schedule-card");
		scheduleCardHeader(card, schedule.terminology.weekendMeetingLabel, weekend.date, formatSiteDate(weekend.date, schedule.timezone), today);
		if (weekend.circuitVisit) {
			const words = visitWeekendWords(weekend.circuitVisit);
			card.append(
				element("p", "clm-assignment-status", "Circuit overseer visit this week."),
				element("h4", "clm-assignment-title", words.publicTalk),
				scheduleRow("Speaker", words.speaker, null),
				scheduleRow("Watchtower study", words.study, null)
			);
		} else if (unpublishedScheduleKinds(schedule, weekend.date).includes("publicTalks")) {
			card.append(scheduleRow(schedule.terminology.publicTalkLabel, NOT_PUBLISHED_YET, null));
		}
		card.append(...scheduleConductorRows(weekend), ...scheduleVisitRows(weekend));
		return card;
	}

	/** A public talk with everything of that weekend, or a livestream from the branch office with its two prayers and nothing else. */
	function schedulePublicTalkCard(talk, schedule, today, weekend = null) {
		const { livestream } = talk;
		const label = livestream ? "Branch programme" : schedule.terminology.publicTalkLabel;
		const dateLabel = formatSiteDate(talk.date, schedule.timezone);
		const card = element("article", "clm-app-card clm-schedule-card");
		scheduleCardHeader(card, label, talk.date, dateLabel, today);
		if (talk.cancelled) card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", `${label} cancelled`));
		const visit = weekend?.circuitVisit ?? null;
		if (visit) card.append(element("p", "clm-assignment-status", "Circuit overseer visit this week."));
		// The talk itself waits: its number, title and song are not sent either.
		const talkWaits = talk.draftRoles.includes("speaker");
		const emptyPlace = scheduleEmptyPlace(schedule, "publicTalks", scheduleOwnerMonth(talk.date));
		const emptyRole = (role) => talk.draftRoles.includes(role) ? NOT_PUBLISHED_YET : emptyPlace;
		const title = talk.title.trim() || TITLE_TO_BE_ANNOUNCED;
		if (!talkWaits) card.append(element("h4", "clm-assignment-title", talk.talkNumber === null ? title : `Talk ${talk.talkNumber} — ${title}`));
		if (livestream) {
			card.append(
				scheduleRow("Opening prayer", livestream.openingPrayerName?.trim() || emptyRole("openingPrayer"), livestream.openingPrayerParticipantId, `talk:${talk.id}:opening_prayer`),
				scheduleRow("Closing prayer", livestream.closingPrayerName?.trim() || emptyRole("closingPrayer"), livestream.closingPrayerParticipantId, `talk:${talk.id}:closing_prayer`)
			);
			return card;
		}
		if (talk.songNumber !== null) card.append(element("p", "clm-help", `Song ${talk.songNumber}`));
		const speaker = talk.speakerName.trim();
		card.append(
			scheduleRow("Speaker", speaker ? (talk.isLocal ? speaker : `${speaker} (visiting)`) : emptyRole("speaker"), talk.speakerParticipantId, `talk:${talk.id}:speaker`),
			scheduleRow("Chairman", talk.chairmanName?.trim() || emptyRole("chairman"), talk.chairmanParticipantId, `talk:${talk.id}:chairman`),
			...(visit ? [scheduleRow("Watchtower study", visitWeekendWords(visit).study, null)] : []),
			...scheduleConductorRows(weekend)
		);
		// The study of a visit week is usually held without a reader.
		if (!visit || talk.watchtowerReaderParticipantId || talk.watchtowerReaderName?.trim()) card.append(
			scheduleRow("Watchtower reader", talk.watchtowerReaderName?.trim() || emptyRole("watchtowerReader"), talk.watchtowerReaderParticipantId, `talk:${talk.id}:watchtower_reader`)
		);
		card.append(...scheduleVisitRows(weekend));
		const hospitality = talk.hospitality;
		// Nobody offers to host a speaker they are not told of; who did can still withdraw.
		if (hospitality && !talk.isLocal && !talk.cancelled && (hospitality.mine || !talkWaits)) {
			// Offers are made only online, and only for a talk still to come.
			const canAct = scheduleSavedAt === null && talk.date >= today;
			if (hospitality.mine) {
				card.append(element("p", "clm-public-talk-hospitality", "You are providing hospitality. Thank you!"));
				if (canAct) card.append(hospitalityButton(talk, false, "Withdraw hospitality", dateLabel));
			} else if (hospitality.arranged) {
				card.append(element("p", "clm-public-talk-hospitality", "Hospitality is arranged."));
			} else if (hospitality.canOffer && canAct) {
				if (hospitality.groups.length) card.append(element("p", "clm-public-talk-hospitality", OWN_GROUP_HOSPITALITY_TEXT));
				card.append(
					element("p", "clm-public-talk-hospitality", "Would you like to take the speaker for coffee or a meal?"),
					hospitalityButton(talk, true, "Provide hospitality", dateLabel)
				);
			} else if (hospitality.groups.length && talk.date >= today) {
				card.append(element("p", "clm-public-talk-hospitality", hospitalityGroupsText(hospitality.groups)));
			}
		}
		return card;
	}

	function scheduleServiceCard(assignment, schedule, today) {
		const card = element("article", "clm-app-card clm-schedule-card");
		scheduleCardHeader(card, "Service schedule", assignment.date, formatSiteDate(assignment.date, schedule.timezone), today);
		card.append(element("h4", "clm-assignment-title", assignment.kindLabel));
		const cartGroup = assignment.kind === "cart_group";
		const emptyPlace = scheduleEmptyPlace(schedule, "service", scheduleOwnerMonth(assignment.date, assignment.kind));
		const line = cartGroup
			? `Group: ${assignment.groupLabel.trim() || emptyPlace}`
			: `Assigned to: ${assignment.participantName?.trim() || emptyPlace}`;
		card.append(scheduleRow("", line, cartGroup ? null : assignment.participantId, `service:${assignment.id}`));
		if (assignment.needsReview) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--review", "This assignment needs review in WordPress."));
		}
		return card;
	}

	function scheduleSection(title, cards) {
		const section = element("section", "clm-assignment-section clm-schedule-section");
		section.append(element("h2", "clm-section-title", title), ...cards);
		return section;
	}

	function scheduleWeekButton(text, ariaLabel, focusName, onClick) {
		const button = element("button", "clm-schedule-week-button", text);
		button.type = "button";
		if (ariaLabel) button.setAttribute("aria-label", ariaLabel);
		button.dataset.clmScheduleWeek = focusName;
		button.addEventListener("click", () => {
			if (button.disabled) return;
			scheduleJumps += 1;
			onClick();
			renderSchedule(focusName);
		});
		return button;
	}

	/**
	 * The week row: ‹ "5–11 October 2026 · This week" › and the ways back to
	 * this week or out to every loaded date. Redrawn on each tap, with the
	 * focus put back on the control just used.
	 */
	function scheduleWeekBar(selected, currentWeek, bounds) {
		const bar = element("section", "clm-schedule-week-bar");
		bar.setAttribute("aria-label", "Week");
		const currentLabel = scheduleWeekRangeLabel(currentWeek);
		// Not a live region: the row is redrawn on each tap, and a region that
		// arrives holding its text is never read. announceScheduleWeek is.
		const status = element("div", "clm-schedule-week-label");
		if (scheduleAllDates) {
			status.append(element("p", "clm-schedule-week-range", "All loaded dates"));
			bar.append(status, scheduleWeekButton("This week", `Show this week: ${currentLabel}`, "this-week", () => {
				scheduleAllDates = false;
				scheduleWeek = null;
			}));
			return bar;
		}
		const previousWeek = shiftIsoDate(selected, -7);
		const nextWeek = shiftIsoDate(selected, 7);
		const previous = scheduleWeekButton("‹", `Previous week, ${scheduleWeekRangeLabel(previousWeek)}`, "previous", () => {
			scheduleWeek = previousWeek;
		});
		previous.disabled = !bounds || selected <= bounds.first;
		const next = scheduleWeekButton("›", `Next week, ${scheduleWeekRangeLabel(nextWeek)}`, "next", () => {
			scheduleWeek = nextWeek;
		});
		next.disabled = !bounds || selected >= bounds.last;
		status.append(
			element("p", "clm-schedule-week-range", scheduleWeekRangeLabel(selected)),
			element("p", "clm-help", selected === currentWeek ? "This week" : "Not this week")
		);
		const actions = element("div", "clm-schedule-week-actions");
		if (selected !== currentWeek) {
			actions.append(scheduleWeekButton("Back to this week", `Back to this week: ${currentLabel}`, "back", () => {
				scheduleWeek = null;
			}));
		}
		actions.append(scheduleWeekButton("Show all dates", "", "all", () => {
			scheduleAllDates = true;
		}));
		bar.append(previous, status, next, actions);
		return bar;
	}

	/**
	 * Draws the schedule again after a load or hospitality update without announcing a week change,
	 * keeping the focus on the week button or schedule control it was on (or the view title if that
	 * control is no longer rendered).
	 */
	function redrawScheduleKeepingFocus() {
		const active = typeof document !== "undefined" ? document.activeElement : null;
		const inside = Boolean(active) && scheduleContent instanceof HTMLElement && (
			typeof scheduleContent.contains === "function"
				? scheduleContent.contains(active)
				: descendantsOf(scheduleContent).includes(active)
		);
		const focusWeek = inside ? active.dataset?.clmScheduleWeek || null : null;
		const focusControl = inside && !focusWeek ? active.dataset?.clmScheduleControl || null : null;
		renderSchedule(focusWeek, false, focusControl);
	}

	function renderSchedule(focusName = null, announce = true, focusControl = null) {
		if (!(scheduleContent instanceof HTMLElement)) return;
		const schedule = currentSchedule;
		if (!schedule) {
			scheduleContent.replaceChildren();
			return;
		}
		const today = schedule.today ?? deviceIsoDate();
		const currentWeek = scheduleWeekStart(today);
		const bounds = scheduleWeekBounds(schedule);
		let selected = scheduleWeek ?? currentWeek;
		if (bounds && selected < bounds.first) selected = bounds.first;
		if (bounds && selected > bounds.last) selected = bounds.last;
		const sections = scheduleSectionsForWeek(schedule, scheduleAllDates ? null : selected);
		const bar = scheduleWeekBar(selected, currentWeek, bounds);
		const nodes = scheduleSavedAt === null
			? []
			: [offlineBanner(scheduleSavedAt, "You are offline. Reconnect and refresh for the latest schedule.")];
		nodes.push(bar);
		const { terminology } = schedule;
		const eventBanners = specialEventsWeekBanners(document, sections.specialEvents);
		nodes.push(...eventBanners);
		const onlyLivestreams = sections.publicTalks.length > 0 && sections.publicTalks.every((talk) => talk.livestream);
		let groups;
		if (scheduleAllDates) {
			const unpublished = unpublishedScheduleMonths(schedule, null);
			const serviceHidden = new Set(unpublished.service);
			// Rows without a name in an unpublished service month are replaced by the month's notice card.
			const serviceRows = sections.serviceAssignments.filter(
				(assignment) => !serviceHidden.has(scheduleOwnerMonth(assignment.date, assignment.kind))
			);
			groups = [
				["midweek", terminology.midweekMeetingLabel, sections.meetingWeeks.map((week) => [week.scheduleMonth, scheduleMeetingCard(week, schedule, today)])],
				["support", "Support team", sections.supportTeams.map((team) => [team.week.scheduleMonth, scheduleSupportCard(team, schedule, today)])],
				["publicTalks", `${terminology.weekendMeetingLabel} — ${onlyLivestreams ? "Branch programme" : terminology.publicTalkLabel}`, scheduleWeekendCardEntries(sections, schedule, today)],
				["service", "Service schedule", serviceRows.map((assignment) => [scheduleOwnerMonth(assignment.date, assignment.kind), scheduleServiceCard(assignment, schedule, today)])],
			]
				.map(([kind, title, entries]) => [
					title,
					interleaveMonthNotices(entries, unpublished[kind].map((month) => [month, scheduleNotPublishedMonthCard(kind, month)])),
				])
				.filter(([, cards]) => cards.length > 0);
		} else {
			// A section the week has nothing of yet, because it is not published, says so under its heading.
			const notPublished = unpublishedScheduleKinds(schedule, selected);
			groups = [
				["midweek", terminology.midweekMeetingLabel, sections.meetingWeeks.map((week) => scheduleMeetingCard(week, schedule, today))],
				["support", "Support team", sections.supportTeams.map((team) => scheduleSupportCard(team, schedule, today))],
				["publicTalks", `${terminology.weekendMeetingLabel} — ${onlyLivestreams ? "Branch programme" : terminology.publicTalkLabel}`, scheduleWeekendCards(sections, schedule, today)],
				["service", "Service schedule", sections.serviceAssignments.map((assignment) => scheduleServiceCard(assignment, schedule, today))],
			]
				.map(([kind, title, cards]) => [title, cards.length === 0 && notPublished.includes(kind) ? [scheduleNotPublishedLine()] : cards])
				.filter(([, cards]) => cards.length > 0);
		}
		// Banners do not count: a week with only a special event still says it has no schedule items.
		if (groups.length === 0) {
			nodes.push(element("p", "clm-empty-state", scheduleAllDates
				? "No schedules have been added for these dates."
				: "No schedule items for this week."));
		}
		for (const [title, cards] of groups) nodes.push(scheduleSection(title, cards));
		scheduleContent.replaceChildren(...nodes);
		if (focusName) {
			if (announce) announceScheduleWeek(scheduleAllDates
				? "Showing all loaded dates"
				: `Showing ${scheduleWeekRangeLabel(selected)}, ${selected === currentWeek ? "this week" : "not this week"}`);
			const target = descendantsOf(bar).find((node) => node.dataset?.clmScheduleWeek === focusName && !node.disabled)
				|| descendantsOf(bar).find((node) => node.dataset?.clmScheduleWeek && !node.disabled);
			target?.focus({ preventScroll: true });
		} else if (focusControl) {
			const target = descendantsOf(scheduleContent).find(
				(node) => node.dataset?.clmScheduleControl === focusControl && !node.disabled
			);
			if (target) target.focus({ preventScroll: true });
			else focusViewTitle();
		}
	}

	/**
	 * Tells VoiceOver which week now shows, through the one live region that
	 * stays on the page. Emptied first, so the same week said twice is read
	 * twice.
	 */
	function announceScheduleWeek(text) {
		if (!(scheduleAnnouncer instanceof HTMLElement)) return;
		scheduleAnnouncer.textContent = "";
		window.setTimeout(() => {
			// Not after the views were cleared in the meantime.
			if (currentSchedule) scheduleAnnouncer.textContent = text;
		}, 50);
	}

	function descendantsOf(node) {
		return Array.from(node.children ?? []).flatMap((child) => [child, ...descendantsOf(child)]);
	}

	/** An older (or downgraded) WordPress with no schedule for the web app answers 404, or 403 for its scope. */
	function scheduleNotOffered(error) {
		return error?.status === 404 || (error?.status === 403 && serverErrorCode(error) === "mobile_scope_forbidden");
	}

	async function forgetSavedSchedule() {
		snapshotDigestCache.delete("schedule");
		await deleteOfflineRecord(offlineSnapshotStore, "schedule").catch(() => {});
	}

	/**
	 * One signed GET schedule, for the same dates as the Overview (two days
	 * back for the site's time zone, about 15 weeks on). A connection that
	 * fails shows the saved copy; WordPress saying no never does.
	 */
	function loadSchedule() {
		if (!scheduleLoading) {
			scheduleLoading = loadScheduleOnce().finally(() => {
				scheduleLoading = null;
			});
		}
		return scheduleLoading;
	}

	async function loadScheduleOnce() {
		if (!(scheduleContent instanceof HTMLElement)) return;
		setBusy(true);
		setMessage("Loading the schedule…");
		let activeConnection = null;
		try {
			const connection = await usableConnection();
			if (!connection) throw notPairedError();
			activeConnection = connection;
			const today = deviceIsoDate();
			// classrooms: this page shows the auxiliary classrooms' slots; an older plugin ignores it.
			// meetings: it knows a week in which only one meeting is cancelled.
			// drafts: it says itself where names are not published yet.
			const query = { from: shiftIsoDate(today, -2), to: shiftIsoDate(today, 106), classrooms: "1", meetings: "1", drafts: "1" };
			const response = await authenticatedJson("GET", "schedule", query, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS);
			const schedule = parseParticipantSchedule(response);
			const verifiedConnection = await usableConnection();
			if (!verifiedConnection || verifiedConnection.deviceId !== connection.deviceId) {
				throw new Error("The connection changed while the schedule was loading. Refresh to try again.");
			}
			currentSchedule = schedule;
			scheduleSavedAt = null;
			if (readKeepOfflineCopy()) {
				// Only the schedule itself; see offlineScheduleCopy.
				await saveOfflineSnapshot(verifiedConnection, "schedule", offlineScheduleCopy(response));
			}
			renderSchedule();
			setMessage("Schedule updated.", "success");
		} catch (error) {
			// As the Overview does: the connection is gone, and so is everything saved.
			if (await endViewsIfConnectionEnded(error, "The schedule could not be loaded.")) return;
			if (scheduleNotOffered(error)) {
				// The Overview and its saved copy stay; only the schedule goes.
				await forgetSavedSchedule();
				currentSchedule = null;
				scheduleSavedAt = null;
				scheduleUnavailable = true;
				if (scheduleNav instanceof HTMLElement) scheduleNav.hidden = true;
				scheduleContent.replaceChildren();
				syncParticipantNav();
				// Only off the tab that went; a person who moved on stays where they are.
				if (activeView === "schedule") showView("overview");
				setMessage("Schedule isn’t available on this site yet.", "info", true);
				return;
			}
			if (activeConnection && shouldFallbackToOffline(error)) {
				const saved = await loadOfflineSnapshot(activeConnection, "schedule");
				if (saved) {
					try {
						// Its date moves on to today's, as the saved Overview's does.
						currentSchedule = rebaseScheduleToday(parseParticipantSchedule(saved.raw), Date.now());
						scheduleSavedAt = saved.savedAt;
						if (!currentProfile?.participant?.participantId) {
							const savedParticipant = await loadOfflineSnapshot(activeConnection, "participant");
							const savedId = savedParticipant?.raw?.participantId;
							scheduleSavedParticipantId = typeof savedId === "string" && savedId !== "" ? savedId : null;
						}
						renderSchedule();
						setMessage("Offline — showing the saved schedule.", "warning");
						return;
					} catch {
						await forgetSavedSchedule();
					}
				}
			} else if (error?.status === 403) {
				// Any other refusal of this device: the saved schedule is not shown again.
				await forgetSavedSchedule();
			}
			currentSchedule = null;
			scheduleSavedAt = null;
			renderLoadErrorState(
				scheduleContent,
				"The schedule isn’t available right now. Check your connection and try again.",
				() => loadSchedule().then(() => {
					if (activeView === "schedule" && currentSchedule) focusViewTitle();
				}),
				{ doc: document, title: "Schedule could not be loaded" }
			);
			setMessage(error instanceof Error ? error.message : "The schedule could not be loaded.", "error", true);
		} finally {
			setBusy(false);
		}
	}

	/*
	 * An Overview item's id names the Schedule row it comes from (WordPress builds both from the
	 * same schedule), and each row carries its id in data-clm-schedule-anchor (see scheduleRow):
	 * meeting:{assignmentId}, support:{id}:midweek and support:{id}:weekend (one row can carry
	 * both), talk:{talkId}:{role} (a livestream's roles are opening_prayer and closing_prayer),
	 * talk:{date}:watchtower_conductor and service:{id}.
	 */

	/** The day an anchor's row is on in the schedule as it is now, or null when it has none. */
	function scheduleAnchorDate(schedule, anchor) {
		for (const week of schedule.weeks) {
			if (week.parts.some((part) => part.slots.some((slot) => slot.assignment && `meeting:${slot.assignment.id}` === anchor))) {
				return week.meetingDate;
			}
			for (const support of week.supportAssignments) {
				if (anchor === `support:${support.id}:midweek`) return week.meetingDate;
				if (anchor === `support:${support.id}:weekend`) return week.weekendDate;
			}
		}
		const talk = schedule.publicTalks.find((entry) => anchor.startsWith(`talk:${entry.id}:`));
		if (talk) return talk.date;
		const weekend = schedule.weekends.find((entry) => anchor === conductorAnchor(entry.date));
		if (weekend) return weekend.date;
		return schedule.serviceAssignments.find((entry) => `service:${entry.id}` === anchor)?.date ?? null;
	}

	/** The row an anchor names; for a part of a talk whose weekend meeting is cancelled, the card that says so. */
	function scheduleAnchorRow(anchor, date) {
		const nodes = descendantsOf(scheduleContent);
		return nodes.find((node) => (node.dataset?.clmScheduleAnchor ?? "").split(" ").includes(anchor))
			?? (anchor.startsWith("talk:") ? nodes.find((node) => node.dataset?.clmScheduleCancelledWeekend === date) : null)
			?? null;
	}

	/** The reminder of a month that is not published yet, for somebody whose other device publishes it: the week it names. */
	async function openScheduleWeek(date) {
		scheduleJumps += 1;
		const jump = scheduleJumps;
		scheduleAllDates = false;
		scheduleWeek = isValidIsoDate(date) ? scheduleWeekStart(date) : null;
		if (currentSchedule) renderSchedule();
		showView("schedule");
		focusViewTitle();
		await loadSchedule();
		// What could not be read says so itself.
		if (jump === scheduleJumps && activeView === "schedule" && currentSchedule !== null && scheduleSavedAt === null) setMessage(DRAFT_NOT_PUBLISHED_HERE);
	}

	/**
	 * Open the Schedule, which loads it again, at the row an assignment comes from: scrolled to the
	 * middle of the screen, focused so VoiceOver reads it, and highlighted for a few seconds. When
	 * no row carries the id any more, a note says so and takes the focus. Choosing another week
	 * while it loads wins.
	 */
	async function showInSchedule(anchor, date) {
		if (scheduleUnavailable || !(scheduleContent instanceof HTMLElement)) return;
		scheduleJumps += 1;
		const jump = scheduleJumps;
		scheduleAllDates = false;
		scheduleWeek = scheduleWeekStart(date);
		// The week of the assignment at once, when the schedule was read before.
		if (currentSchedule) renderSchedule();
		showView("schedule");
		// Joins the read that opening the Schedule has just started.
		await loadSchedule();
		if (jump !== scheduleJumps || activeView !== "schedule" || currentSchedule === null) return;
		const dateNow = scheduleAnchorDate(currentSchedule, anchor);
		if (isValidIsoDate(dateNow) && scheduleWeekStart(dateNow) !== scheduleWeek) {
			scheduleWeek = scheduleWeekStart(dateNow);
			renderSchedule();
		}
		clearScheduleHighlight();
		const behavior = window.matchMedia?.("(prefers-reduced-motion: reduce)").matches ? "auto" : "smooth";
		const row = scheduleAnchorRow(anchor, date);
		if (row === null) {
			const missing = element(
				"p",
				"clm-app-notice clm-schedule-missing",
				"That assignment is no longer on the schedule. It may have changed since the Overview loaded."
			);
			missing.setAttribute("tabindex", "-1");
			scheduleContent.prepend(missing);
			if (typeof window.scrollTo === "function") window.scrollTo({ top: 0, behavior });
			missing.focus({ preventScroll: true });
			return;
		}
		row.scrollIntoView?.({ block: "center", behavior });
		row.setAttribute("tabindex", "-1");
		row.focus({ preventScroll: true });
		row.classList?.add(SCHEDULE_HIGHLIGHT_CLASS);
		scheduleHighlight = { row, timer: window.setTimeout(clearScheduleHighlight, SCHEDULE_HIGHLIGHT_MS) };
	}

	function clearScheduleHighlight() {
		if (scheduleHighlight === null) return;
		window.clearTimeout(scheduleHighlight.timer);
		scheduleHighlight.row.classList?.remove(SCHEDULE_HIGHLIGHT_CLASS);
		scheduleHighlight = null;
	}

	function shepherdingAvailable() {
		return currentProfile?.canManageShepherding === true;
	}

	function publicWitnessingAvailable() {
		return currentProfile?.publicWitnessing === true;
	}

	/** How a view of ./core that draws itself (public witnessing, notices for approval) sends a request. */
	function requestForView(method, route, body, query = {}) {
		return authenticatedJson(
			method, route, query, body, currentProfile?.deviceId ?? null, method === "GET" ? OFFLINE_READ_TIMEOUT_MS : 0
		);
	}

	/** How such a view asks first. */
	function confirmForView(question, proceed) {
		openParticipantConfirmDialog(question).then((yes) => {
			if (yes) proceed();
		});
	}

	// Made when it is first opened, and let go with everything else private.
	let publicWitnessingView = null;

	function publicWitnessing() {
		if (publicWitnessingView === null) {
			publicWitnessingView = createPublicWitnessingView({
				doc: document,
				container: publicWitnessingContent,
				request: requestForView,
				confirm: confirmForView,
				say: setMessage,
				failed: (error) => endViewsIfConnectionEnded(error, "The public witnessing shifts could not be loaded."),
				notApproved: (text) => {
					if (currentProfile) currentProfile = { ...currentProfile, publicWitnessing: false };
					endOwnShifts();
					syncParticipantNav();
					setMessage(text, "error", true);
				},
				ownShifts: takeOwnShifts,
			});
		}
		return publicWitnessingView;
	}

	/**
	 * The person's own shifts as the page has them now. The Overview and More show the same ones:
	 * they are drawn again at once, and the assignments are read again in the background only after
	 * a change, so the saved copy has that too.
	 */
	function takeOwnShifts(shifts) {
		const which = (list) => list.map((shift) => `${shift.shiftId} ${shift.date} ${shift.startTime}-${shift.endTime} ${shift.locationName}`).join();
		const changed = which(shifts) !== which(currentWitnessingShifts);
		currentWitnessingShifts = shifts;
		if (!currentOverview || offlineSnapshotSavedAt !== null) return;
		redrawOverviewKeepingFocus();
		if (activeView === "more") renderMoreMenu();
		if (changed) {
			usableConnection()
				.then((connection) => (connection ? refreshOwnAssignments(connection) : null))
				.catch(() => {});
		}
	}

	/** WordPress says the approval ended, and the bookings end with it. */
	function endOwnShifts() {
		if (currentWitnessingShifts.length === 0) return;
		takeOwnShifts([]);
		// A saved copy on the page loses them too.
		if (currentOverview && offlineSnapshotSavedAt !== null) redrawOverviewKeepingFocus();
	}

	/** The shifts leave the page: no longer approved, or the private views are cleared. */
	function endPublicWitnessingView() {
		publicWitnessingView?.clear();
		publicWitnessingView = null;
		if (activeView === "public-witnessing") showView("overview");
	}

	function maintenanceAvailable() {
		return currentProfile?.maintenance === true;
	}

	let maintenanceView = null;
	let maintenanceDeviceId = null;

	function maintenance() {
		const deviceId = currentProfile?.deviceId ?? null;
		// What was typed is for the connection it was typed on.
		if (maintenanceView !== null && maintenanceDeviceId !== deviceId) {
			maintenanceView.clear();
			maintenanceView = null;
		}
		if (maintenanceView === null) {
			maintenanceDeviceId = deviceId;
			maintenanceView = createMaintenanceView({
				doc: document,
				container: maintenanceContent,
				request: requestForView,
				confirm: confirmForView,
				fetchPdf: async (route, fallbackName) => {
					const file = await authenticatedFile(route, {}, "application/pdf", 8 * 1024 * 1024, currentProfile?.deviceId ?? null);
					const match = String(file.disposition || "").match(/filename="([^"]+)"/i);
					return { bytes: file.bytes, filename: match ? match[1] : fallbackName };
				},
				say: setMessage,
				shown: () => activeView === "maintenance",
				requestsAnswered: () => {
					rereadInboxWithRequests().catch(() => {});
				},
				failed: (error) => endViewsIfConnectionEnded(error, "The task cards could not be loaded."),
			});
		}
		return maintenanceView;
	}

	function endMaintenanceView() {
		maintenanceView?.clear();
		maintenanceView = null;
		if (activeView === "maintenance") showView("overview");
	}

	/** Only a refresh failed: what was typed on a task card stays in memory, hidden, until one succeeds. */
	function holdMaintenanceView() {
		maintenanceView?.hold();
		if (activeView === "maintenance") showView("overview");
	}

	/** The task card a message is about, or the list for a message without one (also over an older ./core). */
	function showTaskCard(item) {
		if (item.assignmentId) maintenance().openNext?.(item.assignmentId);
		showView("maintenance");
	}

	/** A task card's message, for somebody who had none when the page was read: GET me says what is true now. */
	async function openMaintenanceFromAlert(item) {
		const deviceId = currentProfile?.deviceId ?? null;
		const viewAtTap = activeView;
		setMessage(TASK_CARDS_LOADING);
		try {
			// Over the saved copy everything is read again: one page alone would be newer than the rest.
			if (offlineSnapshotSavedAt !== null) await loadAssignments();
			else {
				const { maintenance: open } = validateProfile(await authenticatedJson("GET", "me", {}, null, deviceId, OFFLINE_READ_TIMEOUT_MS), deviceId);
				if (!currentProfile || currentProfile.deviceId !== deviceId) return;
				currentProfile = { ...currentProfile, maintenance: open };
				syncParticipantNav();
			}
		} catch (error) {
			if (await endViewsIfConnectionEnded(error, TASK_CARDS_NOT_LOADED)) return;
			setMessage(errorText(error, TASK_CARDS_NOT_LOADED), "error", true);
			return;
		}
		if (toastTextNode?.textContent === TASK_CARDS_LOADING) hideConnectedToast();
		// Disconnected, or gone on to something else meanwhile.
		if (!currentProfile || currentProfile.deviceId !== deviceId || privacyNoticeStep || adminHandedOver) return;
		if (activeView !== viewAtTap || dialogOpen()) return;
		if (maintenanceAvailable()) {
			showTaskCard(item);
			focusViewTitle();
		} else if (offlineSnapshotSavedAt === null) {
			setMessage("You have no task cards right now.");
		}
	}

	/** Whether one of More's pages is this person's to open now. */
	function moreViewAvailable(view) {
		if (view === "shepherding") return shepherdingAvailable();
		if (view === "hall-cleaning") return hallPlanEditable();
		if (view === "outlines") return outlinesOffered();
		if (view === "attendance") return attendanceAvailable();
		if (view === "public-witnessing") return publicWitnessingAvailable();
		if (view === "maintenance") return maintenanceAvailable();
		return true;
	}

	function syncParticipantBackButton() {
		if (!(participantBackButton instanceof HTMLElement)) return;
		const hadFocus = typeof document !== "undefined" && document.activeElement === participantBackButton;
		participantBackButton.hidden = openedFrom === null;
		if (openedFrom !== null) {
			const page = viewTitles[openedFrom];
			participantBackButton.setAttribute("aria-label", `Back to ${page}`);
			const words = descendantsOf(participantBackButton).find((node) => String(node.tagName).toLowerCase() === "span");
			if (words) words.textContent = page;
		}
		// It goes as it is used: the title of the page it led to takes its focus.
		if (hadFocus && participantBackButton.hidden) focusViewTitle();
	}

	function syncParticipantNav() {
		if (territoriesNav instanceof HTMLElement) territoriesNav.hidden = !territoriesAvailable();
		if (!shepherdingAvailable()) endShepherdingView();
		if (!publicWitnessingAvailable()) endPublicWitnessingView();
		// Neither a failed refresh nor the saved copy says that they ended.
		if (currentProfile?.maintenance === false) endMaintenanceView();
		else if (!maintenanceAvailable()) holdMaintenanceView();
		// WordPress says they may no longer, or may see more or less of it than before. While only
		// a refresh failed (no live connection), what was typed stays in memory, hidden (see
		// clearPrivateViews).
		if (ownSectionsAvailable() && attendanceSection !== null && attendanceSection.access !== attendanceAccess()) {
			renewAttendance();
		}
		if (activeView === "attendance" && !attendanceAvailable()) {
			showView("overview");
			return;
		}
		// Empties the page of a plan this person can no longer change.
		if (!hallPlanEditable()) renderHallCleaning();
		// The hall cleaning plan or the outlines are no longer this person's, or the saved copy is shown.
		if (MORE_VIEWS.includes(activeView) && !moreViewAvailable(activeView)) {
			showView("more");
			return;
		}
		if (activeView === "more") renderMoreMenu();
		markCurrentNavView();
		syncParticipantBackButton();
	}

	/**
	 * Shepherding is no longer this device's (no longer an elder, or the saved copy is shown):
	 * the calls and their notes leave the page, a load still on its way is not drawn, and the
	 * page goes back to the Overview from Shepherding.
	 */
	function endShepherdingView() {
		currentShepherdingBundle = null;
		forgetShepherdingOverview();
		shepherdingGeneration += 1;
		if (shepherdingContent instanceof HTMLElement) shepherdingContent.replaceChildren();
		if (activeView === "shepherding") showView("overview");
	}

	/** The last visits leave with the calls, with the names and dates typed or chosen there. */
	function forgetShepherdingOverview() {
		shepherdingSection = "calls";
		currentShepherdingOverview = null;
		shepherdingOverviewList = null;
		shepherdingOverviewFailed = false;
		shepherdingOverviewFilters = { view: "due", group: null, query: "" };
		pendingShepherdingDoneFocus = null;
	}

	/** Marks the button for the view shown: the bell for the Inbox, More for the pages it holds. */
	function markCurrentNavView() {
		const navView = MORE_VIEWS.includes(activeView) ? "more" : activeView;
		for (const button of viewButtons) {
			const selected = button.dataset.clmView === navView;
			button.setAttribute("aria-current", selected ? "page" : "false");
			button.classList?.toggle?.("is-active", selected);
		}
	}

	function shepherdingDateText(value) {
		return value ? shortSiteDate(value) : "Date TBD";
	}

	/** A call's status as a badge above its title, styled as in the administrator shell. */
	function shepherdingStatusBadges(status) {
		const badgeClass = status === "completed"
			? "clm-badge clm-badge--info"
			: (status === "postponed"
				? "clm-badge clm-badge--review"
				: (status === "cancelled" ? "clm-badge clm-badge--cancelled" : "clm-badge"));
		const row = element("div", "clm-assignment-badges");
		row.append(element("span", badgeClass, shepherdingStatusLabel(status)));
		return row;
	}

	/** WordPress refused a change because someone else changed or deleted the call first. */
	function shepherdingChangedMeanwhile(error) {
		const code = serverErrorCode(error);
		return (error?.status === 409 && code === "stale_row") || (error?.status === 404 && code === "not_found");
	}

	/** After such a refusal: the list is loaded again, so the next try uses the latest call. */
	async function reloadShepherdingChangedMeanwhile() {
		const reloaded = await loadShepherdingCalls({ quiet: true });
		setMessage(
			reloaded
				? "Someone else changed this call first. The list now shows the latest."
				: "Someone else changed this call first. Select Refresh to see the latest.",
			"error",
			true
		);
	}

	/**
	 * WordPress refused a call that visits this elder himself (409 shepherding_own_call, plugin
	 * 0.1.235): another elder arranges it. He keeps Shepherding; WordPress's words are said and
	 * the list is loaded again, which leaves out the calls that visit him.
	 */
	function shepherdingOwnCall(error) {
		return serverErrorCode(error) === "shepherding_own_call";
	}

	async function reloadShepherdingOwnCall(error) {
		const said = typeof error?.serverMessage === "string" ? error.serverMessage.trim() : "";
		await loadShepherdingCalls({ quiet: true });
		if (!shepherdingAvailable()) return;
		setMessage(said || "Another elder must arrange a call that visits you or your family.", "error", true);
	}

	function handleShepherdingForbidden(error) {
		if (error?.status !== 403 || serverErrorCode(error) !== "shepherding_forbidden") return false;
		currentShepherdingBundle = null;
		forgetShepherdingOverview();
		if (currentProfile && typeof currentProfile === "object") {
			currentProfile = { ...currentProfile, canManageShepherding: false };
		}
		// Shepherding goes from the page and from More.
		syncParticipantNav();
		setMessage("Only active elders can manage shepherding calls.", "error", true);
		return true;
	}

	const PARTICIPANT_MORE_ICON_PATHS = {
		shepherding: "M12 21s-7-4.5-9-9.5A5.4 5.4 0 0 1 12 6a5.4 5.4 0 0 1 9 5.5C19 16.5 12 21 12 21Z",
		"away-dates": "M12 2.5c-.9 0-1.5.9-1.5 2v5L3 14v2l7.5-2.2V18L8 19.8v1.7l4-1 4 1v-1.7L13.5 18v-4.2L21 16v-2l-7.5-4.5v-5c0-1.1-.6-2-1.5-2Z",
		"pioneer-hours": "M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM12 7v5l3.5 2",
		"emergency-info": "M12 4 2.5 20h19L12 4ZM12 10v4.5M12 17.3v.2",
		outlines: "M6 3h9l4 4v14H6V3ZM9.5 11h6M9.5 15h6",
		reminders: "M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9m-4.27 13a2 2 0 0 1-3.46 0",
		"text-size": "M3 8V6h11v2M8.5 6v13M6.5 19h4M14.5 12.5V11H21v1.5M17.8 11v8M16.3 19h3",
		attendance: "M18 20V10M12 20V4M6 20v-6",
		"public-witnessing": "M5 4h14l-1 10H6L5 4Zm2 10v5m10-5v5M7 19a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Zm10 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Z",
		settings: "M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z",
	};

	// The two that the Overview's rows have too.
	const PARTICIPANT_MORE_SHARED_ICONS = { notices: "notice", "hall-cleaning": "cleaning" };

	function createParticipantNavIcon(view) {
		if (typeof document.createElementNS !== "function") return null;
		if (PARTICIPANT_MORE_SHARED_ICONS[view]) return overviewIcon(document, PARTICIPANT_MORE_SHARED_ICONS[view], "clm-more-icon");
		const pathData = PARTICIPANT_MORE_ICON_PATHS[view];
		if (!pathData) return null;
		const ns = "http://www.w3.org/2000/svg";
		const svg = document.createElementNS(ns, "svg");
		svg.setAttribute("class", "clm-more-icon");
		svg.setAttribute("viewBox", "0 0 24 24");
		svg.setAttribute("aria-hidden", "true");
		const path = document.createElementNS(ns, "path");
		path.setAttribute("fill", "none");
		path.setAttribute("stroke", "currentColor");
		path.setAttribute("stroke-width", "2");
		path.setAttribute("stroke-linecap", "round");
		path.setAttribute("stroke-linejoin", "round");
		path.setAttribute("d", pathData);
		svg.appendChild(path);
		return svg;
	}

	function renderMoreMenu() {
		if (!(moreContent instanceof HTMLElement)) return;
		// Drawn again while it is open (a refresh, a status that came in): the row in use keeps the focus.
		const active = typeof document !== "undefined" ? document.activeElement : null;
		const focusedTarget = active && descendantsOf(moreContent).includes(active) ? active.dataset?.clmMoreTarget : null;
		moreContent.replaceChildren(
			...(offlineSnapshotSavedAt === null
				? []
				: [offlineBanner(offlineSnapshotSavedAt, "You are offline. What needs a connection is not shown. Reconnect and refresh to see everything.")]),
			moreMenuGroups(document, moreGroups())
		);
		if (!focusedTarget) return;
		const same = descendantsOf(moreContent).find((node) => node.dataset?.clmMoreTarget === focusedTarget);
		if (same) same.focus({ preventScroll: true });
		else focusViewTitle();
	}

	/**
	 * More's rows, under the same headings in the same order for everyone, as in the administrators'
	 * web app and on Android (contracts/fixtures/more-order-v1.json). A row that needs WordPress is
	 * not there over the saved copy, and a status only where it is known (never 0 or "None" for
	 * something not read). No names of people.
	 */
	function moreGroups() {
		const live = offlineSnapshotSavedAt === null && currentProfile !== null;
		const row = (target, label, status = "", onClick = () => showView(target, { from: "more" })) => ({
			target,
			label,
			status,
			icon: createParticipantNavIcon(target),
			onClick,
		});
		return [
			{
				title: "Meetings",
				rows: [
					...(attendanceAvailable() ? [row("attendance", "Attendance")] : []),
				],
			},
			{
				title: "Field service",
				rows: [
					...(publicWitnessingAvailable()
						? [row("public-witnessing", "Public witnessing", currentOverview ? witnessingShiftsStatus(currentWitnessingShifts, currentOverview.today) : "")]
						: []),
				],
			},
			{
				title: "Congregation",
				rows: [
					row("notices", "Notice board", noticeBoardStatus()),
					...(hallPlanEditable() ? [row("hall-cleaning", "Hall cleaning", hallCleaningStatus())] : []),
					...(maintenanceAvailable() ? [row("maintenance", "Maintenance")] : []),
					...(shepherdingAvailable() ? [row("shepherding", "Shepherding")] : []),
				],
			},
			{
				title: "For you",
				rows: [
					...(currentSelfService?.awayDates ? [row("away-dates", "Away dates", "", openParticipantAwayDatesDialog)] : []),
					...(outlinesOffered() ? [row("outlines", "Talk outlines")] : []),
					...(pioneerHoursAvailable() ? [row("pioneer-hours", "Pioneer hours", pioneerHoursStatus, openPioneerHoursFromMore)] : []),
					...(live ? [row("emergency-info", "Emergency info", "Your family", (button) => openParticipantEmergencyDialog(button))] : []),
				],
			},
			{
				title: "This app",
				rows: [
					row("reminders", "Reminders", remindersStatus(), () => openSettingsAt("notifications")),
					row("text-size", "Text size", TEXT_SCALES.find(({ id }) => id === readTextScale())?.label ?? "", () => openSettingsAt("text-size")),
					row("settings", "Settings"),
				],
			},
		];
	}

	/** Not over the saved copy, which leaves out the elders' notices. */
	function noticeBoardStatus() {
		if (!messagesKnown || offlineSnapshotSavedAt !== null) return "";
		return currentMessages.length === 0 ? "None up now" : `${currentMessages.length} up now`;
	}

	/** Whose turn the hall cleaning is this week, as WordPress names the group or congregation. */
	function hallCleaningStatus() {
		const plan = currentHallDuties;
		const today = currentOverview?.today ?? plan.thisWeek;
		// The plan may have been read in an earlier week.
		const thisWeek = [plan.thisWeek, scheduleWeekStart(today)].sort()[1];
		return plan.weeks.find((week) => week.weekStart === thisWeek)?.cleaning?.label ?? "";
	}

	/** "Off" is certain without the permission; with it, only WordPress and the browser know. */
	function remindersStatus() {
		if (!webPushController.isSupported() || webPushController.permission() !== "granted") return "Off";
		if (remindersOn === null) return "";
		return remindersOn ? "On" : "Off";
	}

	function rememberReminders(on) {
		if (remindersOn === on) return;
		remindersOn = on;
		if (activeView === "more" && !adminHandedOver) renderMoreMenu();
	}

	/**
	 * Whether the reminders are on, read each time More opens. Only where this browser allows them:
	 * anywhere else "Off" is certain. What was known stays while it is asked, and when there is no answer.
	 */
	function readRemindersStatus() {
		if (remindersRead !== null || offlineSnapshotSavedAt !== null || currentProfile === null) return;
		if (!webPushController.isSupported() || webPushController.permission() !== "granted") return;
		const generation = selfServiceGeneration;
		const read = webPushController.getStatus()
			.catch(async (error) => {
				if (generation === selfServiceGeneration) await endViewsIfConnectionEnded(error, "The reminders could not be checked.");
			})
			.then(() => {
				if (remindersRead === read) remindersRead = null;
			});
		remindersRead = read;
	}

	function openPioneerHoursFromMore() {
		showView("report", { from: "more", ownSection: "pioneer-hours" });
		focusViewTitle();
	}

	/** Settings, at the card a row on More names. */
	function openSettingsAt(name) {
		showView("settings", { from: "more" });
		const card = descendantsOf(settingsContent).find((node) => node.dataset?.clmSettingsCard === name);
		if (!card) return;
		card.scrollIntoView?.({ block: "start" });
		focusSectionHeading(card.children[0]);
	}

	/**
	 * This month's hours for a pioneer's row, read each time More opens. Not known until WordPress
	 * has answered, and not known again when it does not.
	 */
	function readPioneerHoursStatus() {
		if (!pioneerHoursAvailable() || pioneerHoursRead !== null) return;
		const generation = selfServiceGeneration;
		const read = authenticatedJson("GET", "pioneer-hours", pioneerHoursModeQuery(), null, currentProfile.deviceId, OFFLINE_READ_TIMEOUT_MS)
			.then(pioneerMonthText)
			.catch(async (error) => {
				if (generation !== selfServiceGeneration || await endViewsIfConnectionEnded(error, "Your pioneer hours could not be loaded.")) return "";
				if (serverErrorCode(error) === "pioneer_hours_forbidden" && currentProfile) {
					currentProfile = { ...currentProfile, pioneerHours: false, pioneerHoursAuxiliary: false, pioneerHoursTotals: false };
				}
				return "";
			})
			.then((status) => {
				if (generation !== selfServiceGeneration) return;
				pioneerHoursStatus = status;
				if (activeView === "more") renderMoreMenu();
			})
			.finally(() => {
				if (pioneerHoursRead === read) pioneerHoursRead = null;
			});
		pioneerHoursRead = read;
	}

	async function deleteParticipantShepherdingCall(call, opener = null) {
		openParticipantDialog((overlay, say, dialog) => {
			overlay.append(
				element("h2", "clm-section-title", "Delete this shepherding call?"),
				element(
					"p",
					"clm-help",
					call.visitDate
						? `Delete the shepherding call to ${call.householdName} on ${shepherdingDateText(call.visitDate)}?`
						: `Delete the shepherding call to ${call.householdName} (Date TBD)?`
				)
			);
			const confirmBtn = element("button", "clm-app-button--danger", "Delete call");
			confirmBtn.type = "button";
			confirmBtn.addEventListener("click", () => {
				if (confirmBtn.disabled) return;
				confirmBtn.disabled = true;
				dialog.saving(true);
				authenticatedJson("POST", `shepherding-calls/${encodeURIComponent(call.id)}/delete`, {}, { rowVersion: call.rowVersion }, currentProfile?.deviceId ?? null)
					.then(() => {
						closeParticipantDialog();
						setMessage("Shepherding call deleted.", "success");
						return loadShepherdingCalls({ quiet: true });
					})
					.catch(async (error) => {
						if (await endViewsIfConnectionEnded(error, "The shepherding call could not be deleted.")) return;
						if (handleShepherdingForbidden(error)) {
							closeParticipantDialog();
							return;
						}
						if (shepherdingOwnCall(error)) {
							closeParticipantDialog();
							await reloadShepherdingOwnCall(error);
							return;
						}
						if (shepherdingChangedMeanwhile(error)) {
							closeParticipantDialog();
							await reloadShepherdingChangedMeanwhile();
							return;
						}
						say(error instanceof Error ? error.message : "The shepherding call could not be deleted.", "error");
					})
					.finally(() => {
						confirmBtn.disabled = false;
						if (dialog.isOpen()) dialog.saving(false);
					});
			});
			overlay.append(confirmBtn);
		}, opener);
	}

	/** person: whom a new call is for, when it is started from the last visits. */
	function openShepherdingCallDialog(original = null, opener = null, person = null) {
		const bundle = currentShepherdingBundle;
		if (!bundle) return;
		const householdsInit = original
			? (Array.isArray(original.households) && original.households.length > 0
				? original.households.map((h) => h.participantId)
				: (original.householdParticipantId ? [original.householdParticipantId] : []))
			: (person !== null ? [person.id] : []);
		const draft = {
			dateTbd: Boolean(original && !original.visitDate),
			visitDate: original ? (original.visitDate || "") : bundle.today,
			householdIds: householdsInit,
			householdParticipantId: householdsInit[0] ?? null,
			status: original ? original.status : "planned",
			visitorIds: original ? original.visitors.map((v) => v.participantId) : [],
			notes: original ? (original.notes || "") : "",
		};
		let activeHouseholdField = null;
		openParticipantDialog((overlay, say, dialog) => {
			overlay.append(element("h2", "clm-section-title", original ? "Edit shepherding call" : "Add shepherding call"));
			// Ticked in the list below, which may be too long to show it.
			if (person !== null) overlay.append(element("p", "clm-help", `Visiting ${person.displayName}. Tick anyone else visited too.`));
			const form = element("div", "clm-dialog-stack");

			// The date has its own label and "Date TBD" is its sibling: a label inside a
			// label gave the tick box two names.
			const dateField = element("div", "clm-app-field");
			const dateInput = document.createElement("input");
			dateInput.type = "date";
			dateInput.min = bundle.from;
			dateInput.max = bundle.to;
			dateInput.value = draft.dateTbd ? "" : draft.visitDate;
			dateInput.disabled = draft.dateTbd;
			dateInput.addEventListener("input", () => { draft.visitDate = dateInput.value; });
			const tbdRow = element("label", "clm-checkbox-row");
			const tbdCb = document.createElement("input");
			tbdCb.type = "checkbox";
			tbdCb.checked = draft.dateTbd;
			tbdCb.addEventListener("change", () => {
				draft.dateTbd = tbdCb.checked;
				dateInput.disabled = tbdCb.checked;
				if (tbdCb.checked) {
					draft.visitDate = "";
					dateInput.value = "";
				} else {
					draft.visitDate = original?.visitDate || bundle.today;
					dateInput.value = draft.visitDate;
				}
			});
			tbdRow.append(tbdCb, element("span", "", "Date TBD (set a date later)"));
			dateField.append(labeledControl("Visit date", dateInput), tbdRow);

			const storedHouseholds = original?.households?.length
				? original.households
				: (original?.householdParticipantId ? [{ participantId: original.householdParticipantId, name: original.householdName }] : []);
			const householdSections = groupShepherdingHouseholds(bundle.households, storedHouseholds);
			const householdField = shepherdingHouseholdPicker(document, {
				sections: householdSections,
				selectedIds: draft.householdIds,
				onChange: (ids) => {
					draft.householdIds = ids;
					draft.householdParticipantId = ids[0] ?? null;
				},
			});
			activeHouseholdField = householdField;

			const statusField = element("label", "clm-app-field");
			statusField.append(element("span", "", "Status"));
			const statusSelect = document.createElement("select");
			for (const opt of [
				{ value: "planned", label: "Planned" },
				{ value: "completed", label: "Completed" },
				{ value: "postponed", label: "Postponed" },
				{ value: "cancelled", label: "Cancelled" },
			]) {
				const option = document.createElement("option");
				option.value = opt.value;
				option.textContent = opt.label;
				if (opt.value === draft.status) option.selected = true;
				statusSelect.append(option);
			}
			statusSelect.addEventListener("change", () => { draft.status = statusSelect.value; });
			statusField.append(statusSelect);

			const visitorsField = shepherdingVisitorPicker(document, {
				visitors: bundle.visitors,
				storedVisitors: original?.visitors || [],
				selectedIds: draft.visitorIds,
				onChange: (ids) => { draft.visitorIds = ids; },
			});

			const notesField = element("label", "clm-app-field");
			notesField.append(element("span", "", "Notes (optional, encrypted)"));
			const notesInput = document.createElement("textarea");
			notesInput.rows = 3;
			notesInput.maxLength = 4000;
			notesInput.value = draft.notes;
			notesInput.addEventListener("input", () => { draft.notes = notesInput.value; });
			notesField.append(notesInput);

			const shepherdingControls = {
				visitDate: () => (dateInput.disabled ? tbdCb : dateInput),
				householdIds: () => householdField,
				visitorIds: () => visitorsField,
				status: () => statusSelect,
				notes: () => notesInput,
			};
			const saveBtn = element("button", "clm-button clm-button--primary", "Save call");
			saveBtn.type = "button";
			saveBtn.addEventListener("click", () => {
				// One save at a time: a second tap on a new call would add it twice.
				if (saveBtn.disabled) return;
				const check = buildShepherdingCallSavePayload(draft, original, bundle);
				if (check.error) {
					say(check.error, "error", shepherdingControls[check.field]?.() ?? null, [
						...(check.field === "visitDate" ? [dateField] : []),
						...(check.related || []).map((key) => shepherdingControls[key]()),
					]);
					return;
				}
				if (!check.payload) {
					closeParticipantDialog();
					return;
				}
				saveBtn.disabled = true;
				dialog.saving(true);
				authenticatedJson("PUT", "shepherding-calls", {}, check.payload, currentProfile?.deviceId ?? null)
					.then(() => {
						closeParticipantDialog();
						setMessage("Shepherding call saved.", "success");
						return loadShepherdingCalls({ quiet: true });
					})
					.catch(async (error) => {
						if (await endViewsIfConnectionEnded(error, "The shepherding call could not be saved.")) return;
						if (handleShepherdingForbidden(error)) {
							closeParticipantDialog();
							return;
						}
						if (shepherdingOwnCall(error)) {
							closeParticipantDialog();
							await reloadShepherdingOwnCall(error);
							return;
						}
						if (original && shepherdingChangedMeanwhile(error)) {
							closeParticipantDialog();
							await reloadShepherdingChangedMeanwhile();
							return;
						}
						say(error instanceof Error ? error.message : "The shepherding call could not be saved.", "error");
					})
					.finally(() => {
						saveBtn.disabled = false;
						if (dialog.isOpen()) dialog.saving(false);
					});
			});

			form.append(dateField, householdField, statusField, visitorsField, notesField, saveBtn);
			overlay.append(form);
		}, opener, {
			onClose: () => {
				activeHouseholdField?.clmClearFilterStatus();
				activeHouseholdField = null;
			},
		});
	}

	function captureShepherdingControlFocus(active, activeInShepherding) {
		if (!active || !activeInShepherding) return null;
		if (active.dataset?.clmShepherdingDone) {
			return { kind: "done", callId: active.dataset.clmShepherdingDone };
		}
		if (active.dataset?.clmShepherdingCall && active.dataset?.clmShepherdingAction) {
			return {
				kind: "card-action",
				callId: active.dataset.clmShepherdingCall,
				action: active.dataset.clmShepherdingAction,
			};
		}
		if (active.dataset?.clmShepherdingAction === "add") {
			return { kind: "add" };
		}
		return null;
	}

	function restoreShepherdingFocus({ focusTarget, activeFilterChip, addBtn, doneButtons, focusedControl, doneAnchor }) {
		if (focusTarget && typeof focusTarget.focus === "function") {
			focusTarget.focus({ preventScroll: true });
			return;
		}
		const fallbackFocus = () => {
			if (activeFilterChip && typeof activeFilterChip.focus === "function") {
				activeFilterChip.focus({ preventScroll: true });
			} else {
				focusViewTitle();
			}
		};
		if (focusedControl) {
			if (focusedControl.kind === "add") {
				addBtn?.focus?.({ preventScroll: true });
				return;
			}
			if (focusedControl.kind === "card-action") {
				const match = [...shepherdingContent.querySelectorAll("button[data-clm-shepherding-call]")]
					.find((btn) => btn.dataset?.clmShepherdingCall === focusedControl.callId
						&& btn.dataset?.clmShepherdingAction === focusedControl.action);
				if (match && typeof match.focus === "function") {
					match.focus({ preventScroll: true });
				} else {
					fallbackFocus();
				}
				return;
			}
			if (focusedControl.kind === "done") {
				const exact = doneButtons.find((btn) => btn.dataset?.clmShepherdingDone === focusedControl.callId);
				// Never another call's "Mark done": it saves at once, so a held Enter would mark that one too.
				if (exact && typeof exact.focus === "function") exact.focus({ preventScroll: true });
				else fallbackFocus();
				return;
			}
		}
		if (doneAnchor) fallbackFocus();
	}

	const shepherdingCallsFilterStatus = createFilterStatusRegion(document);

	function renderShepherdingCalls({ announceFilter = false } = {}) {
		if (!(shepherdingContent instanceof HTMLElement)) return;
		if (
			shepherdingSection === "last-visits"
			&& currentShepherdingBundle
			&& currentShepherdingOverview
			&& shepherdingOverviewList
			&& shepherdingContent.contains(shepherdingOverviewList)
		) {
			shepherdingOverviewList.clmShowOverview(currentShepherdingOverview);
			return;
		}
		const active = typeof document !== "undefined" ? document.activeElement : null;
		const activeInShepherding = Boolean(
			active && typeof shepherdingContent.contains === "function" && shepherdingContent.contains(active)
		);
		const focusedFilterId = activeInShepherding
			? (active.dataset?.clmShepherdingFilter || null)
			: null;
		const focusedControl = focusedFilterId ? null : captureShepherdingControlFocus(active, activeInShepherding);
		const activeDroppedToBody = !active || active === document.body || active === document.documentElement;
		const pendingAnchor = pendingShepherdingDoneFocus;
		let doneAnchor = null;
		if (pendingAnchor && shepherdingSection === "calls" && currentShepherdingBundle) {
			pendingShepherdingDoneFocus = null;
			if (
				pendingAnchor.section === shepherdingSection
				&& pendingAnchor.filter === shepherdingFilter
				&& pendingAnchor.generation === shepherdingGeneration
				&& activeView === "shepherding"
				&& !dialogOpen()
				&& !focusedFilterId
				&& !focusedControl
				&& (activeDroppedToBody || activeInShepherding)
			) {
				doneAnchor = pendingAnchor;
			}
		}
		shepherdingCallsFilterStatus.replaceContent(shepherdingContent);
		if (!announceFilter) shepherdingCallsFilterStatus.clear();
		const bundle = currentShepherdingBundle;
		if (!bundle) {
			shepherdingContent.append(element("p", "clm-empty-state", "Loading shepherding calls…"));
			return;
		}
		let focusTarget = null;
		const sectionBar = element("div", "clm-ops-segmented clm-people-switcher");
		sectionBar.setAttribute("role", "group");
		sectionBar.setAttribute("aria-label", "Shepherding sections");
		for (const option of [{ id: "calls", label: "Calls" }, { id: "last-visits", label: "Last visits" }]) {
			const button = element("button", "", option.label);
			button.type = "button";
			button.dataset.clmShepherdingFilter = `section-${option.id}`;
			button.setAttribute("aria-pressed", shepherdingSection === option.id ? "true" : "false");
			button.addEventListener("click", () => {
				if (shepherdingSection === option.id) return;
				pendingShepherdingDoneFocus = null;
				shepherdingSection = option.id;
				if (option.id === "last-visits") shepherdingOverviewFailed = false;
				renderShepherdingCalls();
				if (option.id === "last-visits") loadShepherdingOverview();
			});
			if (focusedFilterId === button.dataset.clmShepherdingFilter) focusTarget = button;
			sectionBar.append(button);
		}
		shepherdingContent.append(sectionBar);
		if (shepherdingSection === "last-visits") {
			shepherdingContent.append(shepherdingOverviewPanel());
			focusTarget?.focus?.({ preventScroll: true });
			return;
		}
		const actions = element("div", "clm-overview-actions");
		const addBtn = element("button", "clm-button clm-button--primary", "Add shepherding call");
		addBtn.type = "button";
		addBtn.dataset.clmShepherdingAction = "add";
		addBtn.addEventListener("click", () => openShepherdingCallDialog(null, addBtn));
		actions.append(addBtn);
		shepherdingContent.append(actions);

		const filterBar = element("div", "clm-ops-segmented clm-ops-segmented--secondary clm-ops-segmented--fit");
		filterBar.setAttribute("role", "group");
		filterBar.setAttribute("aria-label", "Shepherding calls to show");
		let activeFilterChip = null;
		for (const option of [
			{ id: "upcoming", label: "Upcoming" },
			{ id: "completed", label: "Completed" },
			{ id: "past", label: "Past" },
			{ id: "all", label: "All" },
		]) {
			const chip = element("button", "", option.label);
			chip.type = "button";
			chip.dataset.clmShepherdingFilter = option.id;
			chip.setAttribute("aria-pressed", shepherdingFilter === option.id ? "true" : "false");
			chip.addEventListener("click", () => {
				pendingShepherdingDoneFocus = null;
				shepherdingFilter = option.id;
				renderShepherdingCalls({ announceFilter: true });
			});
			if (shepherdingFilter === option.id) activeFilterChip = chip;
			if (focusedFilterId && option.id === focusedFilterId) focusTarget = chip;
			filterBar.append(chip);
		}
		shepherdingContent.append(filterBar);

		const shown = filterShepherdingCalls(bundle.calls, bundle.today, shepherdingFilter);
		const doneButtons = [];
		if (shown.length === 0) {
			const emptyText = shepherdingFilter === "completed"
				? "No completed calls in this period."
				: (shepherdingFilter === "past"
					? "No calls in the last year."
					: (shepherdingFilter === "all" ? "No calls are arranged." : "No calls are arranged from today."));
			shepherdingContent.append(element("p", "clm-empty-state", emptyText));
			if (announceFilter) shepherdingCallsFilterStatus.announceCount(0, "", "", emptyText);
			restoreShepherdingFocus({ focusTarget, activeFilterChip, addBtn, doneButtons, focusedControl, doneAnchor });
			return;
		}
		if (announceFilter) {
			shepherdingCallsFilterStatus.announceCount(shown.length, "shepherding call", "shepherding calls", "");
		}

		for (const call of shown) {
			const card = element("article", "clm-app-card");
			card.append(
				shepherdingStatusBadges(call.status),
				element("h2", "clm-assignment-title", call.householdName),
				element("p", "", shepherdingDateText(call.visitDate)),
				element("p", "", shepherdingVisitorsLine(call.visitors))
			);
			if (call.notes) card.append(element("p", "clm-help", call.notes));
			const rowBtns = element("div", "clm-overview-actions");
			if (call.visitDate && (call.status === "planned" || call.status === "postponed")) {
				const doneBtn = element("button", "clm-button clm-button--primary", "Mark done");
				doneBtn.type = "button";
				doneBtn.setAttribute("aria-label", accessibleLabel("Mark done", call.householdName));
				doneBtn.dataset.clmShepherdingDone = String(call.id);
				doneBtn.dataset.clmShepherdingCall = String(call.id);
				doneBtn.dataset.clmShepherdingAction = "done";
				doneBtn.addEventListener("click", () => {
					if (doneBtn.disabled) return;
					const doneFocusAnchor = {
						section: shepherdingSection,
						filter: shepherdingFilter,
						callId: String(call.id),
						generation: shepherdingGeneration,
					};
					// A tap on an iPhone gives the button no focus, so there is none to keep.
					pendingShepherdingDoneFocus = document.activeElement === doneBtn ? doneFocusAnchor : null;
					doneBtn.disabled = true;
					setBusy(true);
					authenticatedJson("PUT", "shepherding-calls", {}, { id: call.id, rowVersion: call.rowVersion, status: "completed" }, currentProfile?.deviceId ?? null)
						.then(() => {
							setMessage("Shepherding call marked done.", "success");
							return loadShepherdingCalls({ quiet: true });
						})
						.catch(async (error) => {
							if (await endViewsIfConnectionEnded(error, "The shepherding call could not be updated.")) return;
							if (handleShepherdingForbidden(error)) return;
							if (shepherdingOwnCall(error)) {
								await reloadShepherdingOwnCall(error);
								return;
							}
							if (shepherdingChangedMeanwhile(error)) {
								await reloadShepherdingChangedMeanwhile();
								return;
							}
							setMessage(error instanceof Error ? error.message : "The shepherding call could not be updated.", "error", true);
						})
						.finally(() => {
							if (pendingShepherdingDoneFocus === doneFocusAnchor) {
								pendingShepherdingDoneFocus = null;
							}
							doneBtn.disabled = false;
							setBusy(false);
							if (doneBtn.isConnected && activeView === "shepherding" && !dialogOpen()) {
								const activeAfter = typeof document !== "undefined" ? document.activeElement : null;
								if (!activeAfter || activeAfter === document.body || activeAfter === document.documentElement) {
									doneBtn.focus({ preventScroll: true });
								} else if (toastHasFocus() && !toastReturnFocus) {
									toastReturnFocus = doneBtn;
								}
							}
						});
				});
				doneButtons.push(doneBtn);
				rowBtns.append(doneBtn);
			}
			const editBtn = element("button", "clm-button", "Edit");
			editBtn.type = "button";
			editBtn.setAttribute("aria-label", accessibleLabel("Edit", call.householdName));
			editBtn.dataset.clmShepherdingCall = String(call.id);
			editBtn.dataset.clmShepherdingAction = "edit";
			editBtn.addEventListener("click", () => openShepherdingCallDialog(call, editBtn));
			rowBtns.append(editBtn);
			if (bundle.canDelete === true) {
				const deleteBtn = element("button", "clm-app-button--danger", "Delete");
				deleteBtn.type = "button";
				deleteBtn.setAttribute("aria-label", accessibleLabel("Delete", call.householdName));
				deleteBtn.dataset.clmShepherdingCall = String(call.id);
				deleteBtn.dataset.clmShepherdingAction = "delete";
				deleteBtn.addEventListener("click", () => deleteParticipantShepherdingCall(call, deleteBtn));
				rowBtns.append(deleteBtn);
			}
			card.append(rowBtns);
			shepherdingContent.append(card);
		}
		restoreShepherdingFocus({ focusTarget, activeFilterChip, addBtn, doneButtons, focusedControl, doneAnchor });
	}

	/**
	 * A new call for a publisher in the last visits. The form's lists came with the calls, which
	 * are read again first when they are from another day or do not know this publisher yet.
	 */
	async function addCallFromLastVisits(person, button) {
		const bundle = currentShepherdingBundle;
		if (bundle?.today !== currentShepherdingOverview?.today || !bundle?.households.some((household) => household.id === person.id)) {
			if (!await loadShepherdingCalls({ quiet: true })) return;
			if (activeView !== "shepherding" || shepherdingSection !== "last-visits" || dialogOpen()) return;
		}
		openShepherdingCallDialog(null, button, person);
	}

	/** Skip a publisher in the last visits, after a question, or undo that at once. */
	function changeShepherdingSkip(change, button) {
		if (shepherdingSkipSending) return;
		if (!change.question) {
			saveShepherdingSkip(change).catch((error) => {
				setMessage(error instanceof Error ? error.message : change.failure, "error", true);
			});
			return;
		}
		openParticipantConfirmDialog({
			title: change.title,
			body: change.question,
			confirmLabel: change.label,
			opener: button,
			onConfirm: ({ close }) => saveShepherdingSkip(change, close),
		}).catch(() => {});
	}

	/**
	 * Sends it and shows the list that comes back. It throws only what the person can try again;
	 * when someone else was first, the list is read again instead.
	 */
	async function saveShepherdingSkip(change, close = () => {}) {
		if (shepherdingSkipSending) return;
		shepherdingSkipSending = true;
		const generation = shepherdingGeneration;
		setBusy(true);
		try {
			const raw = await authenticatedJson("PUT", change.route, {}, change.body, currentProfile?.deviceId ?? null);
			close();
			if (generation !== shepherdingGeneration) return;
			currentShepherdingOverview = parseShepherdingOverview(raw);
			if (shepherdingSection === "last-visits") {
				renderShepherdingCalls();
				if (activeView === "shepherding") shepherdingOverviewList?.clmFocusAfterSkip();
			}
			setMessage(change.saved, "success");
		} catch (error) {
			if (generation !== shepherdingGeneration) {
				close();
				return;
			}
			if (await endViewsIfConnectionEnded(error, change.failure)) return;
			if (handleShepherdingForbidden(error)) {
				close();
				return;
			}
			if (!shepherdingChangedMeanwhile(error)) throw error;
			close();
			setMessage(
				await loadShepherdingOverview({ quiet: true })
					? "Someone else changed this first. The list now shows the latest."
					: "Someone else changed this first. Select Refresh to see the latest.",
				"error",
				true
			);
		} finally {
			shepherdingSkipSending = false;
			setBusy(false);
		}
	}

	/** The last visits, or why they are not shown yet. */
	function shepherdingOverviewPanel() {
		if (currentShepherdingOverview) {
			shepherdingOverviewList = shepherdingOverviewView(document, {
				overview: currentShepherdingOverview,
				filters: shepherdingOverviewFilters,
				onAddCall: (person, button) => { addCallFromLastVisits(person, button).catch(() => {}); },
				onSkip: changeShepherdingSkip,
			});
			return shepherdingOverviewList;
		}
		const panel = element("div", "");
		if (!shepherdingOverviewFailed) {
			panel.append(element("p", "clm-empty-state", "Loading last visits…"));
			return panel;
		}
		renderLoadErrorState(
			panel,
			"The last visits could not be loaded. Check your connection and try again.",
			() => loadShepherdingOverview().then((loaded) => {
				if (loaded && activeView === "shepherding") focusViewTitle();
			}),
			{ doc: document, title: "The last visits could not be loaded" }
		);
		return panel;
	}

	/** Loads when each publisher was last visited and draws it; true when it loaded. */
	async function loadShepherdingOverview({ quiet = false } = {}) {
		if (!shepherdingAvailable()) return false;
		const generation = shepherdingGeneration;
		setBusy(true);
		if (!quiet) setMessage("Loading last visits…");
		try {
			const raw = await authenticatedJson("GET", "shepherding-calls/overview", {}, null, currentProfile?.deviceId ?? null);
			if (generation !== shepherdingGeneration) return false;
			currentShepherdingOverview = parseShepherdingOverview(raw);
			shepherdingOverviewFailed = false;
			if (shepherdingSection === "last-visits") renderShepherdingCalls();
			if (!quiet) setMessage("Last visits updated.", "success");
			return true;
		} catch (error) {
			if (generation !== shepherdingGeneration) return false;
			if (await endViewsIfConnectionEnded(error, "The last visits could not be loaded.")) return false;
			if (handleShepherdingForbidden(error)) return false;
			// A list already shown stays; the error card stays too while Try again is used on it.
			if (!currentShepherdingOverview && !shepherdingOverviewFailed) {
				shepherdingOverviewFailed = true;
				if (shepherdingSection === "last-visits") renderShepherdingCalls();
			}
			setMessage(error instanceof Error ? error.message : "The last visits could not be loaded.", "error", true);
			return false;
		} finally {
			setBusy(false);
		}
	}

	/** Loads the calls (Date TBD ones too) and draws them; true when they loaded. */
	async function loadShepherdingCalls({ quiet = false } = {}) {
		if (!shepherdingAvailable()) return false;
		const generation = shepherdingGeneration;
		const deviceId = currentProfile?.deviceId ?? null;
		setBusy(true);
		if (!quiet) setMessage("Loading shepherding calls…");
		try {
			// Calls with no date yet (Date TBD) are sent only when asked for.
			const raw = await authenticatedJson("GET", "shepherding-calls", { undated: "1" }, null, deviceId);
			if (generation !== shepherdingGeneration) return false;
			currentShepherdingBundle = parseShepherdingBundle(raw);
			renderShepherdingCalls();
			// A call just added or marked done changes the last visits too.
			if (shepherdingSection === "last-visits") return loadShepherdingOverview({ quiet });
			if (!quiet) setMessage("Shepherding calls updated.", "success");
			return true;
		} catch (error) {
			if (generation !== shepherdingGeneration) return false;
			if (await endViewsIfConnectionEnded(error, "Shepherding calls could not be loaded.")) return false;
			if (handleShepherdingForbidden(error)) return false;
			if (!currentShepherdingBundle && shepherdingContent instanceof HTMLElement) {
				renderLoadErrorState(
					shepherdingContent,
					"Shepherding calls could not be loaded. Check your connection and try again.",
					() => loadShepherdingCalls().then((loaded) => {
						if (loaded && activeView === "shepherding") focusViewTitle();
					}),
					{ doc: document, title: "Shepherding calls could not be loaded" }
				);
			}
			setMessage(error instanceof Error ? error.message : "Shepherding calls could not be loaded.", "error", true);
			return false;
		} finally {
			setBusy(false);
		}
	}

	const viewTitles = {
		overview: "Overview",
		schedule: "Schedule",
		inbox: "Inbox",
		notices: "Notice board",
		"hall-cleaning": "Hall cleaning",
		outlines: "Talk outlines",
		report: "Field service",
		shepherding: "Shepherding",
		attendance: "Attendance",
		territories: "Maps",
		more: "More",
		"public-witnessing": "Public witnessing",
		maintenance: "Maintenance",
		settings: "Settings",
	};

	/**
	 * from: the page it is opened from, when there is a way back to it (see openedFrom).
	 * ownSection: Pioneer hours, opened over the Report view whose own reports nobody asked for.
	 */
	function showView(view, { from = null, ownSection = null } = {}) {
		const allowed = [
			...(scheduleUnavailable ? [] : ["schedule"]),
			"inbox",
			"report",
			"more",
			...MORE_VIEWS.filter(moreViewAvailable),
			...(territoriesAvailable() ? ["territories"] : []),
		];
		// One still saving a change stays open, to say how it went (a notification tapped meanwhile).
		if (!participantDialogBackdrop?.clmSaving) closeParticipantDialog({ restoreFocus: false });
		// Pioneer hours or the application form closes with the Report view it was opened over.
		const ownSectionClosed = !ownSectionSaving() && closeOwnSection();
		const previous = activeView;
		activeView = allowed.includes(view) ? view : "overview";
		openedFrom = activeView === view ? from : null;
		// What it showed leaves the page with it.
		if (ownSectionClosed) drawReportView();
		// An alert's jump to the group's card (and its month) applies only to the visit it opened.
		if (activeView !== "report") {
			groupReportsFocusPending = false;
			groupReportsPeriod = null;
		}
		if (activeView !== "shepherding") {
			pendingShepherdingDoneFocus = null;
			shepherdingCallsFilterStatus.clear();
		}
		if (activeView !== "outlines") clearOutlineFilterStatus();
		const panels = [
			[overviewContent, activeView !== "overview"],
			[scheduleContent, activeView !== "schedule"],
			[inboxContent, activeView !== "inbox"],
			[noticesContent, activeView !== "notices"],
			[hallCleaningContent, activeView !== "hall-cleaning"],
			[outlinesContent, activeView !== "outlines"],
			[settingsContent, activeView !== "settings"],
			[settingsActions, activeView !== "settings"],
			[reportContent, activeView !== "report"],
			[shepherdingContent, activeView !== "shepherding"],
			[attendanceContent, activeView !== "attendance"],
			[territoriesContent, activeView !== "territories"],
			[publicWitnessingContent, activeView !== "public-witnessing"],
			[maintenanceContent, activeView !== "maintenance"],
			[moreContent, activeView !== "more"],
		];
		const activeEl = typeof document !== "undefined" ? document.activeElement : null;
		const hidingFocusedPanel = Boolean(
			activeEl && panels.some(([panel, nextHidden]) => (
				panel instanceof HTMLElement
				&& !panel.hidden
				&& nextHidden
				&& (panel === activeEl || (typeof panel.contains === "function" ? panel.contains(activeEl) : descendantsOf(panel).includes(activeEl)))
			))
		);
		for (const [panel, nextHidden] of panels) {
			if (panel instanceof HTMLElement) panel.hidden = nextHidden;
		}
		if (participantTitle instanceof HTMLElement) {
			participantTitle.textContent = viewTitles[activeView] || "Overview";
		}
		if (hidingFocusedPanel) {
			focusViewTitle();
		}
		// The week line read out on the Schedule tab must not be met again while reading another tab.
		if (previous === "schedule" && activeView !== "schedule" && scheduleAnnouncer instanceof HTMLElement) {
			scheduleAnnouncer.textContent = "";
		}
		if (activeView !== "schedule") clearScheduleHighlight();
		if (previous === "overview" && activeView !== "overview") {
			topNoticeCards.leave();
			if (currentOverview) renderOverview(currentOverview);
		}
		if (previous !== "overview" && activeView === "overview") topNoticeCards.seen();
		markCurrentNavView();
		syncParticipantBackButton();
		syncBrowserBar();
		if (previous !== activeView && typeof window.scrollTo === "function") {
			window.scrollTo(0, 0);
		}
		if (activeView === "inbox") {
			renderInbox();
			// Joins a load in flight, and reuses one that has just arrived.
			loadInbox({ maxAgeMs: INBOX_FRESH_MS }).catch(() => {});
		}
		if (activeView === "notices") {
			// Every visit, a tapped alert's too, starts with all: a new one may be of another category.
			selectedBoardCategory = "all";
			renderNotices();
			readNoticeProposals();
		}
		if (activeView === "hall-cleaning") renderHallCleaning();
		if (activeView === "outlines") loadOutlines().catch((error) => setMessage(error.message, "error", true));
		if (activeView === "more") {
			renderMoreMenu();
			readPioneerHoursStatus();
			readRemindersStatus();
		}
		if (activeView === "shepherding") {
			renderShepherdingCalls();
			loadShepherdingCalls().catch((error) => setMessage(error.message, "error", true));
		}
		if (activeView === "attendance") openAttendance();
		else if (previous === "attendance") {
			// Its question about unsaved counts and its bar to save them belong to that view only.
			if (document.querySelector(".clm-ops-dialog-overlay[data-clm-saving]") === null) dismissSectionDialogs();
			attendanceSection?.guard?.sync?.();
		}
		if (activeView === "settings") renderSettings();
		if (activeView === "report") {
			if (ownSection) openOwnSection(ownSection);
			// Not under a page opened over them: they are read when "Back to my report" shows them.
			if (!ownSection || reportOwnSection === null) loadReports().catch((error) => setMessage(error.message, "error", true));
		}
		if (activeView === "territories") {
			// A read still under way, such as a refresh's, brings the own cards: no second one is sent.
			if (personalTerritoriesUnknown() && personalTerritoriesRead !== "loading") {
				// The territory servant tools may be in use by the time these arrive.
				reloadPersonalTerritories({ draw: showTerritoriesUpdate }).catch((error) => {
					// They came in meanwhile, or a refresh is reading them now.
					if (!personalTerritoriesUnknown() || personalTerritoriesRead === "loading") return;
					showTerritoriesUpdate();
					setMessage(error.message, "error", true);
				});
			}
			// Says that they are loading, or again that an open form keeps a newer list back.
			showTerritoriesUpdate();
		} else withdrawTerritoriesHeldBack();
		if (activeView === "public-witnessing") publicWitnessing().load();
		if (activeView === "maintenance") maintenance().load();
		// Loaded when the tab opens, on its own: never with the Overview's reads,
		// so a refresh keeps few requests in flight at the hosting provider's edge.
		if (activeView === "schedule") loadSchedule().catch((error) => setMessage(error.message, "error", true));
	}

	function showConnectionState(connected, { launching = false } = {}) {
		// Whatever is shown next replaces the privacy notice step (a disconnect, a reset, a
		// connection that ended, the administrator sections).
		privacyNoticeStep?.close();
		const isConnected = isStandalone() && connected;
		shellConnected = isConnected;
		root.classList?.toggle?.("clm-app-shell--connected", isConnected);
		if (skipLink instanceof HTMLElement) {
			skipLink.setAttribute("href", isConnected ? "#clm-participant-main" : "#clm-participant-content");
		}
		if (appHeader instanceof HTMLElement) appHeader.hidden = isConnected;
		if (isConnected && message instanceof HTMLElement) {
			message.hidden = true;
			message.textContent = "";
		}
		if (!isConnected) hideConnectedToast();
		if (installPanel instanceof HTMLElement) installPanel.hidden = isStandalone();
		if (pairingPanel instanceof HTMLElement) pairingPanel.hidden = !isStandalone() || connected || launching;
		if (connectedPanel instanceof HTMLElement) connectedPanel.hidden = !isConnected;
		if (isConnected || !isStandalone() || launching) {
			stopQrScanner();
			clearConnectLinkConfirmation();
		}
		renderParticipantSubtitle(isConnected);
		syncBrowserBar();
	}

	/**
	 * The privacy notice WordPress asks this person to read (GET me's privacyNotice), as the
	 * only thing on the page: every private view goes and the tabs stay hidden until its
	 * button's request succeeds, and then the app loads as usual. Disconnect stays in reach.
	 * A saved copy opened without a connection never comes here (it has no GET me).
	 * keepGroupReports keeps what a group overseer typed and has not sent, hidden and in
	 * memory only, as a failed refresh does: the connection is the same one.
	 */
	function showPrivacyNotice(notice, deviceId, { keepGroupReports = false } = {}) {
		clearPrivateViews({ keepGroupReports });
		showConnectionState(false, { launching: true });
		setMessage("");
		// The connection ending meanwhile takes the step away with everything else.
		const guarded = async (send) => {
			try {
				return await send();
			} catch (error) {
				if (await endViewsIfConnectionEnded(error, "The privacy notice could not be loaded.")) return null;
				throw error;
			}
		};
		const step = openPrivacyNoticeStep({
			element,
			host: root,
			notice,
			acknowledge: (revision) => guarded(() => authenticatedJson("POST", PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE, {}, { revision }, deviceId)),
			reload: () => guarded(async () => pendingPrivacyNotice(await authenticatedJson("GET", "me", {}, null, deviceId))),
			disconnect,
		});
		privacyNoticeStep = step;
		step.done.then(async (outcome) => {
			if (privacyNoticeStep === step) privacyNoticeStep = null;
			if (outcome !== "acknowledged" && outcome !== "cleared") return;
			showConnectionState(true);
			const loaded = await loadAssignments();
			if (loaded === true && window.location?.hash === "#inbox") showView("inbox");
			else if (loaded === true && window.location?.hash === "#report") showView("report");
			else if (loaded === true && window.location?.hash === "#messages") showView("notices");
			// The button that had the focus went with the step: put it on the page that replaced it.
			if (loaded === true) focusViewTitle();
		}).catch((error) => setMessage(error instanceof Error ? error.message : "Assignments could not be loaded.", "error", true));
	}

	function showConnectionRecovery(candidate = null) {
		unusableConnectionCandidate = candidate;
		const active = Boolean(candidate);
		if (active) {
			stopQrScanner();
			clearConnectLinkConfirmation();
		}
		syncPairingSteps();
		if (recoveryPanel instanceof HTMLElement) recoveryPanel.hidden = !active;
	}

	async function offerConnectionRecovery() {
		let candidate = null;
		try {
			candidate = await readUnusableConnectionRecord();
		} catch {
			candidate = null;
		}
		if (!candidate) return false;
		await clearAllOfflineData().catch(() => {});
		await forgetOverviewMarks();
		showConnectionState(false);
		showConnectionRecovery(candidate);
		const recoveryMessage = candidate.state === "recovery-required"
			? recoveryMessages[candidate.recoveryReason]
			: null;
		setMessage(
			recoveryMessage || (candidate.state === "provisional"
				? "The saved connection setup on this device could not be finished safely. Reset the saved connection below, then ask an administrator to check connected devices in WordPress and give you a new connection code."
				: "The saved secure connection cannot be opened. Reset the saved copy below, then ask an administrator to revoke the old device in WordPress before pairing again."),
			"error",
			true
		);
		return true;
	}

	/**
	 * Take in a GET /assignments answer. A saved copy (savedCopyReadAt, the time
	 * it is opened) is sorted again for today's date, so its "today" is today.
	 */
	function applyAssignmentPayload(response, savedCopyReadAt = null) {
		const verifiedOverview = parseAssignmentOverview(response);
		const shownOverview = savedCopyReadAt === null
			? verifiedOverview
			: rebaseAssignmentOverview(verifiedOverview, savedCopyReadAt);
		currentOverview = shownOverview;
		try {
			currentNextTalk = parseNextPublicTalk(response?.nextPublicTalk);
		} catch {
			currentNextTalk = null;
		}
		// A saved "next talk" that has since been given is no longer the next one.
		if (savedCopyReadAt !== null && currentNextTalk && currentNextTalk.date < shownOverview.today) {
			currentNextTalk = null;
		}
		currentFieldServiceMeetings = parseOverviewFieldServiceMeetings(response, shownOverview.today, shownOverview.to);
		currentWitnessingShifts = parseOverviewWitnessingShifts(response, shownOverview.today);
		currentGroupVisits = parseOverviewGroupVisits(response, shownOverview.today);
		currentShepherdingVisits = parseOverviewShepherdingVisits(response, shownOverview.today, shownOverview.to);
		currentSpecialEvents = parseOverviewSpecialEvents(response, shownOverview.today);
		const outlineFlags = response?.selfService?.publicTalkOutlines;
		outlineSuggestionFlags = outlineFlags && typeof outlineFlags === "object"
			? { enabled: outlineFlags.enabled === true, approved: outlineFlags.approved === true }
			: { enabled: false, approved: false };
		currentSelfService = savedCopyReadAt === null ? parseAssignmentSelfService(response) : null;
		return shownOverview;
	}

	async function persistOfflineSnapshots(connection, response, participant, messages, generation) {
		if (!readKeepOfflineCopy()) return;
		if (!(await isRefreshCurrent(generation, connection.deviceId))) return;
		const isStillCurrent = () => isRefreshCurrent(generation, connection.deviceId);
		const saves = [
			saveOfflineSnapshot(connection, "assignments", response, { isStillCurrent }),
			saveOfflineSnapshot(connection, "participant", participant, { isStillCurrent }),
		];
		if (messages !== null) {
			saves.push(saveOfflineSnapshot(connection, "messages", messagesForSavedCopy(messages), { isStillCurrent }));
		}
		await Promise.all(saves);
		if (await isStillCurrent()) {
			refreshShownSettings();
		}
	}

	async function refreshTerritoriesInBackground(connection, verifiedProfile, generation, updated) {
		const servantAsk = ++territoryServantAsks;
		const personalAsk = ++personalTerritoriesAsks;
		personalTerritoriesRead = verifiedProfile.personalTerritories ? "loading" : "";
		const territoryServantPromise = authenticatedJson("GET", "territory-servant", {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS).then(
			(raw) => ({ raw }),
			(error) => ({ error })
		);
		const personalTerritoriesPromise = verifiedProfile.personalTerritories
			? authenticatedJson("GET", "my-territories", {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS).then(
				(raw) => ({ raw }),
				(error) => ({ error })
			)
			: Promise.resolve(null);
		if (activeView === "territories" && personalTerritoriesNote() !== "") showTerritoriesUpdate();
		const isStillCurrent = () => isRefreshCurrent(generation, connection.deviceId);
		const personalAnswer = await personalTerritoriesPromise;
		if (!(await isStillCurrent())) {
			// Not used, so opening Territories asks for them itself.
			if (personalAsk === personalTerritoriesAsks) personalTerritoriesRead = "";
			return;
		}
		const usePersonalAnswer = () => {
			// A list changed or asked for again since is newer than the answer here.
			if (personalAsk !== personalTerritoriesAsks) return;
			if (verifiedProfile.personalTerritories) {
				applyPersonalTerritoriesAnswer(personalAnswer);
			} else {
				currentPersonalTerritories = null;
				personalTerritoriesKnown = true;
			}
			personalTerritoriesRead = personalTerritoriesKnown ? "" : "failed";
		};
		// Own cards that are not known yet do not wait for the other list, but these do: a refusal, as
		// whether Territories stays depends on both, and a list that would take away the saved maps
		// showing there before it is known which of them stay.
		const refused = [403, 404].includes(personalAnswer?.error?.status);
		const useNow = personalTerritoriesUnknown() && !refused && Boolean(personalAnswer.error || !hasOfflineTerritoryMaps());
		if (useNow) {
			usePersonalAnswer();
			if (activeView === "territories") {
				showTerritoriesUpdate();
				if (personalTerritoriesNote() === "failed") setMessage(PERSONAL_TERRITORIES_NOT_LOADED, "error");
			}
		}
		const territoryServant = await territoryServantPromise;
		if (!(await isStillCurrent())) return;
		if (!useNow) usePersonalAnswer();
		const territoriesKept = servantAsk === territoryServantAsks && applyTerritoryServantAnswer(territoryServant);
		// Until WordPress has said which cards there are, the maps saved on this device stay.
		if (servantState() || personalTerritoriesState() || (territoryServantKnown && personalTerritoriesKnown)) {
			offlineTerritoriesSavedAt = null;
		}
		await syncAllowedOfflineMaps(connection, { isStillCurrent });
		if (!(await isStillCurrent())) return;
		showTerritoriesUpdate();
		syncParticipantNav();
		if (activeView === "more") renderMoreMenu();
		refreshShownSettings();
		if (territoriesKept) {
			const kept = `${updated} The territory tools could not be refreshed, so they show the last list.`;
			setMessage(territoriesHeldBackSaid() ? `${kept} ${TERRITORIES_HELD_BACK}` : kept, "warning");
		}
	}

	function assignmentsQuery() {
		const today = deviceIsoDate();
		// Device and congregation timezones can be almost two calendar days
		// apart. A two-day look-back guarantees the site's "today" remains
		// inside the bounded request without retaining those past items.
		// undated=1 adds the shepherding visits with no date yet (Date TBD, since plugin
		// 0.1.232), which WordPress leaves out for older apps. compact=1 omits the 5
		// legacy raw arrays already replaced by overview. This script and ./core are
		// always loaded, and saved for offline use, as one set, so the core reads them.
		return { from: shiftIsoDate(today, -2), to: shiftIsoDate(today, 106), undated: "1", compact: "1" };
	}

	/**
	 * The person's own assignments again after they changed one, with no message: what is on
	 * screen stays, and stays as it was when this fails. A saved copy waits for a full refresh.
	 */
	async function refreshOwnAssignments(connection) {
		if (!currentOverview || offlineSnapshotSavedAt !== null) return;
		assignmentReads += 1;
		const read = assignmentReads;
		const response = await authenticatedJson("GET", "assignments", assignmentsQuery(), null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS);
		const verifiedConnection = await usableConnection();
		// Only the newest answer counts, and only while its Overview is still on this page.
		if (read !== assignmentReads || verifiedConnection?.deviceId !== connection.deviceId) return;
		if (!currentOverview || offlineSnapshotSavedAt !== null) return;
		applyAssignmentPayload(response);
		redrawOverviewKeepingFocus();
		if (readKeepOfflineCopy()) await saveOfflineSnapshot(verifiedConnection, "assignments", response);
	}

	async function loadAssignments() {
		const refreshGeneration = ++assignmentsRefreshGeneration;
		setBusy(true);
		if (shellConnected) announceQuietly("Refreshing your assignments…");
		else setMessage("Refreshing your assignments…");
		let activeConnection = null;
		let answeredProfile = null;
		let profileRead = null;
		try {
			const connection = await usableConnection();
			if (!connection) throw new Error("This web app needs to be paired.");
			activeConnection = connection;
			holdNoticeProposalsFor(connection.deviceId);
			const probeSession = await decryptSession(connection);
			if (probeSession && probeSession.mode === "admin") {
				await handOverToAdmin(connection, probeSession);
				return;
			}
			const query = assignmentsQuery();
			// From this device, so it is there before the first answer.
			const marksRead = loadOverviewMarks(connection.deviceId);
			assignmentReads += 1;
			const assignmentRead = assignmentReads;
			// A 403 group_leader_required that comes in after this GET me was sent is newer than
			// its answer, so the group that answer may still name is not put back (as Android's
			// profileAfterParticipantLoad does); the next refresh reads GET me again.
			const refusalsAtMeStart = groupLeaderRefusals;
			// The same for the request for the family's emergency information, answered meanwhile.
			const answersAtMeStart = emergencyRequestAnswers;
			// The saved copy stands in when these do not answer, so none waits out a silent network.
			profileRead = authenticatedJson("GET", "me", {}, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS).then((raw) => {
				// Kept for when another read fails: a notice WordPress asked for is still shown.
				answeredProfile = raw;
				return raw;
			});
			const [profile, answer, messages, hallDuties] = await Promise.all([
				profileRead,
				authenticatedJson("GET", "assignments", query, null, connection.deviceId, OFFLINE_READ_TIMEOUT_MS),
				// Messages are extra: the overview still shows if they cannot load.
				askMessages(connection.deviceId),
				// So is the hall cleaning plan, which older servers do not have.
				askHallDuties(connection.deviceId),
			]);
			await marksRead;
			const verifiedConnection = await usableConnection();
			if (!verifiedConnection || verifiedConnection.deviceId !== connection.deviceId) {
				throw new Error("The connection changed while assignments were loading. Refresh to try again.");
			}
			if (refreshGeneration !== assignmentsRefreshGeneration) return false;
			const verifiedProfile = validateProfile(profile, connection.deviceId);
			// A privacy notice not yet read comes before everything else; nothing loaded is shown.
			const privacyNotice = pendingPrivacyNotice(profile);
			if (privacyNotice) {
				showPrivacyNotice(privacyNotice, connection.deviceId, { keepGroupReports: true });
				return false;
			}
			// A shift booked or cancelled while this was on its way is newer than its answer: it stays, and
			// the assignments are read once more below.
			const changedMeanwhile = assignmentRead !== assignmentReads && currentOverview !== null;
			// The bookings end with the approval, so without it WordPress's answer counts.
			const response = changedMeanwhile && verifiedProfile.publicWitnessing
				? { ...answer, witnessingShifts: currentWitnessingShifts }
				: answer;
			applyAssignmentPayload(response);
			currentProfile = emergencyRequestAnswers === answersAtMeStart
				? verifiedProfile
				: { ...verifiedProfile, emergencyInfoRequest: null };
			offlineSnapshotSavedAt = null;
			// Memory only: the saved copy below keeps the participant's name, never the groups he leads.
			applyGroupLeader(groupLeaderRefusals === refusalsAtMeStart ? verifiedProfile.groupLeader : null);
			takeMessages(messages);
			const hallPlanKept = takeHallDuties(hallDuties);
			adminHandedOver = false;
			redrawOverviewKeepingFocus();
			updateInboxBadge();
			// Territories stays as it is until its own answers come in (refreshTerritoriesInBackground).
			syncParticipantNav();
			if (activeView === "notices") {
				redrawKeepingFocus(noticesContent, renderNotices);
				readNoticeProposals();
			}
			const hallPlanClash = activeView === "hall-cleaning" && refreshHallCleaning();
			if (activeView === "more") {
				readPioneerHoursStatus();
				readRemindersStatus();
			}
			// Refresh on Settings ends here: its cards, the notification check included, are read again.
			if (activeView === "settings") renderSettings({ focusLoadError: false });
			// A schedule that arrived before the profile gets its "You" marks now.
			if (currentSchedule) redrawScheduleKeepingFocus();
			showConnectionState(true);
			const updated = `Updated ${new Intl.DateTimeFormat(undefined, { hour: "numeric", minute: "2-digit" }).format(new Date())}.`;
			lastSyncedText = updated;
			renderParticipantSubtitle(isStandalone());
			setMessage("");
			announceQuietly(updated);
			if (hallPlanKept && activeView === "hall-cleaning") setMessage("The hall cleaning plan could not be refreshed.", "warning");
			else if (hallPlanClash) setMessage("The plan was also changed elsewhere, and saving will keep what you chose.", "warning");
			// Secondary work starts only once the core Overview reads have all answered and painted,
			// so Overview never waits for territory fetches, IndexedDB writes, or inbox reads, and
			// fewer requests are in flight at the edge at once.
			// The newest notices there are; none when the look for them failed.
			const savedMessages = messagesRead < messages.read ? null : messagesAnswer;
			persistOfflineSnapshots(verifiedConnection, response, verifiedProfile.participant, savedMessages, refreshGeneration)
				.then(() => (changedMeanwhile ? refreshOwnAssignments(verifiedConnection) : null))
				.catch(() => {});
			refreshTerritoriesInBackground(verifiedConnection, verifiedProfile, refreshGeneration, updated).catch(() => {});
			// The reports after the Inbox has answered, for the same reason.
			loadInbox({ quiet: true, expectedDeviceId: connection.deviceId })
				.catch(() => {})
				.then(() => readReportsQuietly(refreshGeneration))
				.catch(() => {});
			offerNotifications(connection.deviceId);
			return true;
		} catch (error) {
			// Another read can fail before GET me has answered. What GET me says (a privacy notice, or that
			// the connection ended) comes before the saved copy, so it gets a moment more.
			if (profileRead && !answeredProfile && error?.status !== 401 && error?.status !== 403 && error?.code !== "local_not_paired") {
				await Promise.race([profileRead.catch(() => null), sleep(3000)]);
				if (refreshGeneration !== assignmentsRefreshGeneration) return false;
			}
			const recoveryOffered = await offerConnectionRecovery();
			// A failed refresh (GET me included: WordPress answers 500 when it cannot read his
			// leadership) keeps the group's card and what he typed while the same connection
			// lasts; it shows again when a refresh succeeds. The connection ending takes them.
			const keepGroupReports = !recoveryOffered
				&& error?.status !== 401
				&& error?.status !== 403
				&& error?.code !== "local_not_paired"
				&& activeConnection !== null
				&& (await usableConnection().catch(() => null))?.deviceId === activeConnection.deviceId;
			// GET me answered and asks for the privacy notice, but another read failed (a slow
			// GET assignments, say): WordPress was reached, so the notice comes before the saved
			// copy, exactly as after a refresh that succeeded.
			if (!recoveryOffered && keepGroupReports && answeredProfile !== null) {
				let privacyNotice = null;
				try {
					validateProfile(answeredProfile, activeConnection.deviceId);
					privacyNotice = pendingPrivacyNotice(answeredProfile);
				} catch {
					privacyNotice = null;
				}
				if (privacyNotice) {
					showPrivacyNotice(privacyNotice, activeConnection.deviceId, { keepGroupReports: true });
					return false;
				}
			}
			if (!recoveryOffered) {
				if (error?.status === 401 || error?.status === 403) {
					await clearAllOfflineData().catch(() => {});
				} else if (activeConnection && shouldFallbackToOffline(error)) {
					const savedAssignments = await loadOfflineSnapshot(activeConnection, "assignments");
					if (savedAssignments) {
						await loadOverviewMarks(activeConnection.deviceId);
						try {
							const verifiedOverview = applyAssignmentPayload(savedAssignments.raw, Date.now());
							const savedParticipant = await loadOfflineSnapshot(activeConnection, "participant");
							if (savedParticipant?.raw && typeof savedParticipant.raw === "object") {
								currentProfile = {
									deviceId: activeConnection.deviceId,
									mode: "participant",
									scopes: ["session:self", "assignments:self"],
									participant: savedParticipant.raw,
									canManageShepherding: false,
								};
							}
							const savedMessages = await loadOfflineSnapshot(activeConnection, "messages");
							try {
								currentMessages = savedMessages?.raw ? messagesStillShowing(parseCongregationMessages(savedMessages.raw)) : [];
							} catch {
								currentMessages = [];
							}
							pinnedFilesHere = readKeepOfflineCopy() ? await keepOnlyPinnedFiles(activeConnection.deviceId, currentMessages) : new Set();
							messagesKnown = false;
							messagesFailed = false;
							noticeProposals.take(null);
							currentHallDuties = null;
							forgetTerritoryLists();
							currentShepherdingBundle = null;
							forgetShepherdingOverview();
							// Nothing about the group is saved offline: its card is hidden over the
							// saved copy, kept in memory only for when a refresh succeeds.
							if (keepGroupReports) holdGroupReports();
							else {
								forgetGroupReports();
								forgetAttendance();
							}
							offlineTerritoryMaps = await listOfflineMaps(activeConnection).catch(() => []);
							offlineSnapshotSavedAt = savedAssignments.savedAt;
							offlineTerritoriesSavedAt = savedAssignments.savedAt;
							adminHandedOver = false;
							// Only now that the saved copy is what shows: More's rows and pages that need WordPress
							// go, and what was typed on Attendance stays (the saved profile does not have it).
							syncParticipantNav();
							if (activeView === "notices") redrawKeepingFocus(noticesContent, renderNotices);
							// Pioneer hours and the application form are never shown over the saved copy:
							// left open, nothing they sent or were told would show any more.
							const ownSectionClosed = closeOwnSection();
							// Opened from More, with no reports read under it: back to the list, as from
							// the other pages there that need WordPress.
							if (ownSectionClosed && activeView === "report" && openedFrom === "more" && reportViewNodes.length === 0) showView("more");
							else drawReportView();
							renderOverview(verifiedOverview);
							redrawTerritoriesKeepingFocus();
							if (activeView === "settings") renderSettings({ focusLoadError: false });
							if (currentSchedule) redrawScheduleKeepingFocus();
							lastSyncedText = "";
							showConnectionRecovery();
							showConnectionState(true);
							setMessage("Offline — showing saved copy.", "warning");
							return;
						} catch {
							await clearOfflineSnapshots();
						}
					}
				}
			}
			// Before the header is drawn again, so it does not keep the name over the emptied views.
			clearPrivateViews({ keepGroupReports });
			// Nothing is on its way any more: the Notice board says so, with "Try again".
			messagesFailed = true;
			if (!recoveryOffered) {
				const stillConnected = Boolean(await usableConnection().catch(() => null));
				const connectionEnded = error?.status === 401 || error?.code === "local_not_paired";
				showConnectionRecovery();
				showConnectionState(stillConnected);
				if (stillConnected && !connectionEnded && overviewContent instanceof HTMLElement) {
					const { retryButton } = renderLoadErrorState(
						overviewContent,
						errorText(error, "Your assignments could not be loaded. Check your connection and try again."),
						() => loadAssignments(),
						{
							doc: document,
							title: "Assignments could not be loaded",
							loadingText: "Refreshing your assignments…",
							focusAlert: false,
						}
					);
					retryButton.dataset.clmOverviewControl = "overview-retry";
				}
				setMessage(error instanceof Error ? error.message : "Assignments could not be loaded.", "error", true);
			}
		} finally {
			setBusy(false);
		}
	}

	/**
	 * Disconnect this device after asking. Answers whether the saved connection
	 * is gone: false when the person cancels or it fails before anything is
	 * erased, so the administrator sections know to stay.
	 */
	/** erased is called as soon as the saved connection is gone, before WordPress is told. */
	async function disconnect({ erased = () => {} } = {}) {
		const disconnected = await openParticipantConfirmDialog({
			title: "Disconnect this device?",
			body: "Remove the saved connection from this device. You will need a new one-time pairing code to reconnect.",
			confirmLabel: "Disconnect",
			danger: true,
			force: true,
			onConfirm: async ({ close }) => {
				setBusy(true);
				try {
					const original = await usableConnection();
					if (!original) {
						close();
						showConnectionState(false);
						setMessage("This web app is already disconnected.", "success", true);
						return true;
					}
					const session = await decryptSession(original);
					const recovery = recoveryRecord("disconnect");
					if (!await replaceConnectedWithRecovery(original, recovery)) {
						throw new Error("The connection changed before disconnect could be journaled. Refresh and try again.");
					}
					clearPrivateViews();
					erased();
					await clearAllOfflineData();
					await forgetOverviewMarks();
					await unsubscribeBrowserPush(true);
					// A new connection offers notifications again.
					webPushController.forgetOfferDismissal();

					let remoteFailure = null;
					try {
						const response = await signedFetch(
							"POST",
							"disconnect",
							{},
							null,
							original,
							session
						);
						validateDisconnectConfirmation(await responseJson(response, 200));
					} catch (error) {
						remoteFailure = error;
					}
					if (remoteFailure == null) {
						if (!await deleteConnectionRecoveryCandidate(recovery)) {
							throw new Error("WordPress disconnected this device, but the local recovery warning changed. Use Reset before pairing again.");
						}
						close();
						showConnectionRecovery();
						showConnectionState(false);
						setMessage("This web app has been disconnected.", "success", true);
						return true;
					}
					close();
					showConnectionState(false);
					await offerConnectionRecovery();
					setMessage(
						"The local connection was erased, but WordPress could not confirm disconnection. Ask an administrator to revoke this device in WordPress, then use Reset below.",
						"error",
						true
					);
					return true;
				} catch (error) {
					close();
					// A recovery warning means the saved connection was already erased.
					if (await offerConnectionRecovery()) return true;
					setMessage(
						error instanceof Error
							? error.message
							: "The disconnect could not be completed safely.",
						"error",
						true
					);
					return false;
				} finally {
					setBusy(false);
				}
			},
		});
		return disconnected === true;
	}

	// The one thing this app keeps in sessionStorage: that this tab already reloaded to
	// load the administrator shell (never any of the connection or what it shows).
	const adminShellReloadKey = "clm-admin-shell-reloaded";

	/**
	 * Reload the page to fetch a ./core that matches the administrator shell, once per tab.
	 * False, and nothing is done, when this tab already did or cannot remember that it did
	 * (so a shell that never links cannot make the page reload over and over).
	 */
	function reloadOnceForAdminShell() {
		try {
			const storage = window.sessionStorage;
			if (storage.getItem(adminShellReloadKey) !== null) return false;
			storage.setItem(adminShellReloadKey, "1");
		} catch {
			return false;
		}
		window.location.reload();
		return true;
	}

	function forgetAdminShellReload() {
		try {
			window.sessionStorage.removeItem(adminShellReloadKey);
		} catch {
			// Nothing was kept.
		}
	}

	/**
	 * The administrator shell, or null while the page reloads to load it. The shell is
	 * loaded only once the connection turns out to be an administrator one, but the browser
	 * keeps the ./core this page loaded at the start for as long as the page is open. After
	 * an update, a page opened before it links the newer shell against that older core,
	 * which fails (a SyntaxError) when the shell imports something the older core lacks. The
	 * page then reloads once to load both from the update. A failed download (a TypeError,
	 * as when offline) never reloads the page.
	 */
	async function importAdminShell() {
		try {
			const admin = await import("./admin");
			forgetAdminShellReload();
			return admin;
		} catch (error) {
			if (!(error instanceof SyntaxError)) throw error;
			if (reloadOnceForAdminShell()) return null;
			throw new Error("The administrator sections could not be loaded. Close this web app completely and open it again.");
		}
	}

	async function handOverToAdmin(connection, session) {
		adminHandedOver = true;
		clearPrivateViews();
		showConnectionState(false, { launching: true });
		showConnectionRecovery();
		setMessage("Loading administrator sections\u2026");
		const admin = await importAdminShell();
		if (admin === null) {
			setMessage("Updating the web app\u2026");
			return;
		}
		if (!admin || typeof admin.mountAdminShell !== "function") {
			throw new Error("The administrator shell is unavailable in this web app.");
		}
		let liveRecord = connection;
		let liveSession = session;
		await admin.mountAdminShell({
			root,
			deviceId: connection.deviceId,
			session: liveSession,
			privateKey: connection.privateKey,
			restRoot: secureApiRoot().href,
			appVersion: String(root.dataset.appVersion || "unknown"),
			helpers: {
				element,
				showMessage: (text, kind, focus) => setMessage(text, kind, focus),
				showToast: (text, kind, focus, options) => showConnectedToast(text, kind, focus, options),
				announce: (text) => announceQuietly(text),
				hideToast: () => { if (!toastKept) hideConnectedToast(); },
				keepToast: () => { toastKept = Boolean(toastRegion) && !toastRegion.hidden; },
				withdrawToast: (text) => withdrawConnectedToast(text),
				setConnected: (connected) => {
					shellConnected = Boolean(connected);
					if (shellConnected && message instanceof HTMLElement) {
						message.hidden = true;
						message.textContent = "";
					}
					if (!shellConnected) hideConnectedToast();
				},
				getTextScale: readTextScale,
				setTextScale: applyTextScale,
				textScales: TEXT_SCALES,
				offline: {
					isEnabled: readKeepOfflineCopy,
					setEnabled: async (enabled) => {
						const keep = writeKeepOfflineCopy(enabled);
						// Turning it off removes everything saved: the copy and the downloaded maps.
						if (!keep) await clearAllOfflineData();
						return keep;
					},
					saveSnapshot: (kind, raw) => saveOfflineSnapshot(liveRecord, kind, raw),
					loadSnapshot: (kind) => loadOfflineSnapshot(liveRecord, kind),
					clearSnapshots: () => clearOfflineSnapshots(),
					readAndSavePinnedFiles: (notices, read) => readAndSavePinnedFiles(liveRecord.deviceId, notices, read),
					readWithPinnedFiles: (route, file, fetchBytes) => readWithPinnedFiles(liveRecord.deviceId, route, file, fetchBytes),
					// erasedAt is mapsErasedCount() as the caller read it when its run of saves began.
					saveMap: (detail, jpegBytes, erasedAt) => saveOfflineMap(liveRecord, detail, jpegBytes, erasedAt),
					refreshMapDetail: (detail, erasedAt) => refreshOfflineMapDetail(liveRecord, detail, erasedAt),
					mapsErasedCount: () => offlineMapsErased,
					loadMap: (territoryId) => loadOfflineMap(liveRecord, territoryId),
					listMaps: () => listOfflineMaps(liveRecord),
					retainMaps: (allowedIds) => retainOfflineMaps(liveRecord, allowedIds),
					clearMaps: () => clearOfflineMaps(),
					stats: () => offlineStorageStats(liveRecord),
					pruneForScopes: (scopes, isServant) => pruneOfflineForScopes(scopes, isServant),
					clearAll: () => clearAllOfflineData(),
					formatBytes: formatOfflineBytes,
					formatSavedCopyTime,
					shouldFallbackToOffline,
				},
				// What this device remembers for the Overview (see emptyOverviewMarks).
				overviewMarks: {
					load: async (id) => {
						await loadOverviewMarks(id);
						return { ...overviewMarks, openedNotices: [...overviewMarks.openedNotices] };
					},
					save: async (marks) => {
						if (!marks || marks.deviceId !== liveRecord.deviceId) return;
						overviewMarks = {
							deviceId: marks.deviceId,
							openedNotices: readOpenedNotices(marks.openedNotices),
							reportHiddenFor: typeof marks.reportHiddenFor === "string" ? marks.reportHiddenFor : "",
							missingReportsHiddenFor: typeof marks.missingReportsHiddenFor === "string" ? marks.missingReportsHiddenFor : "",
							reportDueFor: typeof marks.reportDueFor === "string" ? marks.reportDueFor : "",
						};
						await saveOverviewMarks();
					},
					forget: () => forgetOverviewMarks(),
				},
				webPush: webPushController,
			},
			setBusy,
			getSession: () => liveSession,
			setSession: (next) => { liveSession = next; },
			refreshConnection: async () => {
				const updated = await refreshSession(liveRecord.sessionVersion, liveRecord.deviceId);
				liveRecord = updated;
				liveSession = await decryptSession(updated);
				return liveSession;
			},
			disconnect: () => disconnect(),
			connectionEnded: (error) => endAdminConnection(error),
		});
	}

	/**
	 * The administrator shell found its connection gone (WordPress refused the
	 * refresh, or the saved connection was replaced by a recovery warning). The
	 * shell has already taken its sections down; this erases the saved copy and
	 * shows the warning with Reset, as a participant page does, at once.
	 */
	async function endAdminConnection(error) {
		clearPrivateViews();
		showConnectionState(false);
		// Shows the warning and Reset, and erases the saved copy and maps.
		if (!await offerConnectionRecovery()) {
			await clearAllOfflineData().catch(() => {});
			showConnectionRecovery();
			setMessage(
				error instanceof Error && error.message ? error.message : connectionEndedMessage,
				"error",
				true
			);
		}
		// Last, as it can wait some seconds for the service worker.
		await unsubscribeBrowserPush(true).catch(() => {});
	}

	async function resetUnusableConnection() {
		const candidate = unusableConnectionCandidate;
		if (!candidate) return false;
		const reset = await openParticipantConfirmDialog({
			title: "Reset saved connection?",
			body: "Reset the unusable saved connection on this device? The server device may still exist, so ask an administrator to revoke it in WordPress before pairing again.",
			confirmLabel: "Reset saved connection",
			danger: true,
			opener: resetConnectionButton instanceof HTMLElement ? resetConnectionButton : null,
			onConfirm: async ({ close }) => {
				setBusy(true);
				try {
					const erased = await deleteConnectionRecoveryCandidate(candidate);
					if (!erased) {
						close();
						showConnectionRecovery();
						const current = await readConnection();
						if (await offerConnectionRecovery()) {
							setMessage(
								"The saved connection changed and was not reset. Review the warning, then try again if this connection is still unusable.",
								"error",
								true
							);
							return false;
						}
						const connected = Boolean(await usableConnection().catch(() => null));
						showConnectionState(connected);
						setMessage(
							connected
								? "A newer working connection was kept. Refresh assignments to continue."
								: (
									current?.state === "provisional"
										? "Another copy of this web app is connecting now. The in-progress connection was kept."
										: "The saved connection changed and was not reset."
								),
							connected ? "success" : "error",
							true
						);
						return false;
					}
					clearPrivateViews();
					await clearAllOfflineData();
					await forgetOverviewMarks();
					await unsubscribeBrowserPush(true);
					webPushController.forgetOfferDismissal();
					close();
					showConnectionRecovery();
					showConnectionState(false);
					setMessage(
						"The unusable saved connection was removed from this device. Ask an administrator to revoke the old device in WordPress, then request a new connection code.",
						"success",
						true
					);
					return true;
				} catch {
					close();
					setMessage(
						"The unusable saved connection could not be erased. Ask an administrator to revoke the old device in WordPress, then remove this web app from the Home Screen before reinstalling it.",
						"error",
						true
					);
					return false;
				} finally {
					setBusy(false);
				}
			},
		});
		return reset === true;
	}

	async function registerServiceWorker() {
		if (!("serviceWorker" in navigator) || !isStandalone()) return;
		const endpoint = new URL(String(root.dataset.serviceWorkerUrl || ""), window.location.href);
		const appUrl = new URL(String(root.dataset.appUrl || ""), window.location.href);
		if (
			endpoint.origin !== window.location.origin ||
			appUrl.origin !== window.location.origin ||
			!endpoint.pathname.startsWith(appUrl.pathname)
		) {
			throw new Error("The web app service worker is not configured safely.");
		}
		await navigator.serviceWorker.register(endpoint.href, {
			scope: appUrl.pathname,
			updateViaCache: "none",
		});
	}

	/**
	 * Under the reason why the app did not start, for a device that is still connected: WordPress did
	 * not answer an administrator's start, or the device's clock is wrong. The form for a code would
	 * look as if the connection were lost, and takes no code before this one is ended.
	 */
	function offerStartAgain() {
		const card = element("section", "clm-app-card clm-start-again");
		const again = element("button", "clm-button clm-button--primary", "Try again");
		again.type = "button";
		again.addEventListener("click", () => window.location.reload());
		const leave = element("button", "clm-button", "Disconnect this device");
		leave.type = "button";
		leave.addEventListener("click", () => {
			const erased = () => {
				card.remove();
				setMessage("Disconnecting…");
			};
			disconnect({ erased })
				.then((disconnected) => { if (disconnected) card.remove(); })
				.catch((error) => setMessage(error.message, "error", true));
		});
		card.append(element("h2", "", "This device is still connected"), again, leave);
		if (pairingPanel instanceof HTMLElement) pairingPanel.before(card);
	}

	async function start() {
		ensureToastElements();
		ensureAnnouncer();
		if (!isStandalone()) {
			showConnectionState(false);
			setMessage("");
			return;
		}
		showConnectionState(false, { launching: true });
		await registerServiceWorker();
		const record = await usableConnection();
		if (!record && await offerConnectionRecovery()) return;
		showConnectionRecovery();
		if (record) {
			const probe = await decryptSession(record).catch(() => null);
			if (probe && probe.mode === "admin") {
				showConnectionState(false, { launching: true });
				await handOverToAdmin(record, probe);
				return;
			}
		}
		showConnectionState(Boolean(record));
		if (record) {
			// Opened from an inbox alert: show the inbox the refresh is loading,
			// with no GET of its own, and nothing when the refresh failed.
			const loaded = await loadAssignments();
			if (loaded === true && window.location?.hash === "#inbox") {
				showView("inbox");
			} else if (loaded === true && window.location?.hash === "#report") {
				showView("report");
			} else if (loaded === true && window.location?.hash === "#messages") {
				await openNoticesFromAlert({ readAgain: false });
			}
		} else {
			setMessage("Enter the connection code from your administrator.");
		}
	}

	// A publisher's connect link for this site, waiting for Confirm and connect.
	let pendingConnectLink = null;
	let pairingAttemptRunning = false;
	let qrMediaStream = null;
	let qrScanTimer = null;
	let qrScanGeneration = 0;

	/** This site's origin and mobile REST path, which a connect link must name. */
	function expectedConnectOriginAndPath() {
		try {
			const endpoint = secureApiRoot();
			return {
				origin: endpoint.origin,
				restPath: endpoint.pathname.replace(/\/+$/, ""),
			};
		} catch {
			return {
				origin: String(window.location?.origin || ""),
				restPath: "",
			};
		}
	}

	function connectLinkIn(text) {
		const { origin, restPath } = expectedConnectOriginAndPath();
		return parseConnectLinkUrl(text, origin, restPath);
	}

	/**
	 * Why this web app can't use a connect link ("connect link" or "QR code" in [what]), or null
	 * when it can. WordPress refuses an administrator's link here too: it is made for an Android
	 * phone with a screen lock. Its code is not sent.
	 */
	function connectLinkRefusal(link, what) {
		if (link.status === "wrong-site") return `This ${what} is for a different website and cannot be used here.`;
		return link.admin
			? `This ${what} is for an administrator’s Android phone. For an iPhone or iPad, ask for a connection code.`
			: null;
	}

	/** One step at a time: the code box with the scan button, the camera, or the website to confirm. */
	function syncPairingSteps() {
		const recovering = Boolean(unusableConnectionCandidate);
		const scanning = qrScannerPanel instanceof HTMLElement && !qrScannerPanel.hidden;
		const confirming = pairingConfirmPanel instanceof HTMLElement && !pairingConfirmPanel.hidden;
		const hidden = recovering || scanning || confirming;
		if (pairingForm instanceof HTMLFormElement) pairingForm.hidden = hidden;
		if (qrScanActions instanceof HTMLElement) qrScanActions.hidden = hidden;
	}

	function stopMediaStream(stream) {
		const tracks = typeof stream?.getTracks === "function" ? stream.getTracks() : [];
		for (const track of tracks) {
			try {
				track.stop();
			} catch {
				// Already stopped.
			}
		}
	}

	function stopQrScanner() {
		qrScanGeneration += 1;
		if (qrScanTimer !== null) {
			window.clearTimeout(qrScanTimer);
			qrScanTimer = null;
		}
		stopMediaStream(qrMediaStream);
		qrMediaStream = null;
		if (qrVideo && "srcObject" in qrVideo) qrVideo.srcObject = null;
		if (qrScannerPanel instanceof HTMLElement) qrScannerPanel.hidden = true;
		syncPairingSteps();
	}

	function clearConnectLinkConfirmation() {
		pendingConnectLink = null;
		if (pairingConfirmPanel instanceof HTMLElement) pairingConfirmPanel.hidden = true;
		if (pairingConfirmHost instanceof HTMLElement) pairingConfirmHost.textContent = "";
		syncPairingSteps();
	}

	function showConnectLinkConfirmation(link) {
		stopQrScanner();
		pendingConnectLink = link;
		if (pairingConfirmHost instanceof HTMLElement) {
			pairingConfirmHost.textContent = `Connects to ${link.host}`;
		}
		if (pairingConfirmPanel instanceof HTMLElement) {
			pairingConfirmPanel.hidden = false;
		}
		syncPairingSteps();
		if (pairingConfirmButton instanceof HTMLElement) {
			focusElement(pairingConfirmButton);
		}
	}

	// One attempt at a time: a second one would find the first one's enrollment claim and say
	// that another copy of the app is connecting.
	function runPairingAttempt(code) {
		if (pairingAttemptRunning) return;
		pairingAttemptRunning = true;
		setBusy(true);
		setMessage("Connecting securely…");
		Promise.resolve()
			.then(() => pair(code))
			.then(() => {
				clearConnectLinkConfirmation();
				if (pairingCodeBox instanceof HTMLInputElement) pairingCodeBox.value = "";
				// A new connection: offered notifications again, and turned on without
				// asking if this device already allows them.
				webPushController.forgetOfferDismissal();
				webPushController.freshConnection = true;
				return loadAssignments();
			})
			.catch(async (error) => {
				if (await offerConnectionRecovery()) return;
				// A used or expired link won't work on a second try: back to the code box.
				if (error?.status === 401) clearConnectLinkConfirmation();
				setMessage(error instanceof Error ? error.message : "The web app could not connect.", "error", true);
			})
			.finally(() => {
				pairingAttemptRunning = false;
				setBusy(false);
			});
	}

	async function createNativeQrDetector() {
		const Detector = globalThis.BarcodeDetector;
		if (typeof Detector !== "function") return null;
		try {
			if (typeof Detector.getSupportedFormats === "function") {
				const formats = await Detector.getSupportedFormats();
				if (!Array.isArray(formats) || !formats.includes("qr_code")) return null;
			}
			return new Detector({ formats: ["qr_code"] });
		} catch {
			return null;
		}
	}

	/**
	 * The QR code WordPress shows with a one-time code for an Android phone: the pairing payload as
	 * JSON, not a link. It can't connect a web app. Returns its server's origin, or null.
	 */
	function androidPairingQrOrigin(text) {
		try {
			const payload = JSON.parse(text);
			if (payload?.version !== 2 || payload.clientType !== "android" || typeof payload.pairingCode !== "string") return null;
			return new URL(payload.server).origin;
		} catch {
			return null;
		}
	}

	/** Act on a scanned QR code. False when it isn't one of ours, and the camera stays on. */
	function handleScannedQrText(rawText) {
		const link = connectLinkIn(rawText);
		const androidOrigin = androidPairingQrOrigin(rawText);
		let refusal = link === null ? null : connectLinkRefusal(link, "QR code");
		if (androidOrigin !== null) {
			refusal = androidOrigin === expectedConnectOriginAndPath().origin
				? "This QR code works only in the Android app. For an iPhone or iPad, ask for a connection code."
				: connectLinkRefusal({ status: "wrong-site" }, "QR code");
		}
		if (refusal !== null) {
			stopQrScanner();
			setMessage(refusal, "error", true);
			return true;
		}
		if (link !== null) {
			showConnectLinkConfirmation(link);
			setMessage("QR code scanned. Confirm the website below to connect.");
			return true;
		}
		if (qrStatus instanceof HTMLElement) {
			qrStatus.textContent = "That is not a pairing QR code. Open your connect link on a computer and point the camera at the QR code there.";
		}
		return false;
	}

	async function startQrScanner() {
		clearConnectLinkConfirmation();
		setMessage("");
		const getUserMedia = navigator?.mediaDevices?.getUserMedia;
		if (typeof getUserMedia !== "function") {
			setMessage("The camera can’t be used here. Paste your connect link or enter your code below.", "error", true);
			if (pairingCodeBox instanceof HTMLInputElement) focusElement(pairingCodeBox);
			return;
		}
		const generation = qrScanGeneration + 1;
		stopQrScanner();
		qrScanGeneration = generation;
		if (qrScannerPanel instanceof HTMLElement) qrScannerPanel.hidden = false;
		syncPairingSteps();
		if (qrStatus instanceof HTMLElement) {
			qrStatus.textContent = "Starting camera…";
		}
		// The button that was tapped is hidden now.
		if (qrCancelButton instanceof HTMLElement) focusElement(qrCancelButton);
		let stream;
		try {
			stream = await getUserMedia.call(navigator.mediaDevices, {
				video: { facingMode: { ideal: "environment" } },
				audio: false,
			});
		} catch (error) {
			// Cancelled while the phone asked about the camera: nothing more to say.
			if (qrScanGeneration !== generation) return;
			stopQrScanner();
			const name = String(error?.name || "");
			if (name === "NotAllowedError" || name === "PermissionDeniedError" || name === "SecurityError") {
				setMessage("The camera isn’t allowed. Allow it for this app, or paste your connect link or enter your code below.", "error", true);
			} else if (name === "NotFoundError" || name === "DevicesNotFoundError") {
				setMessage("No camera was found. Paste your connect link or enter your code below.", "error", true);
			} else {
				setMessage("The camera could not be started. Paste your connect link or enter your code below.", "error", true);
			}
			if (pairingCodeBox instanceof HTMLInputElement) focusElement(pairingCodeBox);
			return;
		}
		if (qrScanGeneration !== generation) {
			stopMediaStream(stream);
			return;
		}
		qrMediaStream = stream;
		if (qrVideo) {
			qrVideo.srcObject = stream;
			if (typeof qrVideo.play === "function") {
				try {
					await qrVideo.play();
				} catch {
					// Some WebViews start playback automatically once srcObject is attached.
				}
			}
		}
		if (qrStatus instanceof HTMLElement) {
			qrStatus.textContent = "Point the camera at the pairing QR code.";
		}
		const detector = await createNativeQrDetector();
		let canvas = null;
		let context = null;

		const scanFrame = async () => {
			if (qrScanGeneration !== generation || !qrMediaStream) return;
			try {
				let decoded = null;
				if (detector && qrVideo && (qrVideo.readyState ?? 2) >= 2) {
					try {
						const hits = await detector.detect(qrVideo);
						if (Array.isArray(hits)) {
							for (const hit of hits) {
								if (typeof hit?.rawValue === "string" && hit.rawValue.trim()) {
									decoded = hit.rawValue;
									break;
								}
							}
						}
					} catch {
						// Fall through to local JS decoder if native detection fails on a frame.
					}
				}
				if (decoded === null && qrVideo && (qrVideo.videoWidth ?? 0) > 0 && (qrVideo.videoHeight ?? 0) > 0) {
					if (!canvas) {
						canvas = document.createElement("canvas");
						context = typeof canvas.getContext === "function"
							? canvas.getContext("2d", { willReadFrequently: true })
							: null;
					}
					if (canvas && context) {
						const maxDim = 640;
						const scale = Math.min(1, maxDim / Math.max(qrVideo.videoWidth, qrVideo.videoHeight));
						const w = Math.max(21, Math.round(qrVideo.videoWidth * scale));
						const h = Math.max(21, Math.round(qrVideo.videoHeight * scale));
						if (canvas.width !== w) canvas.width = w;
						if (canvas.height !== h) canvas.height = h;
						context.drawImage(qrVideo, 0, 0, w, h);
						const imageData = context.getImageData(0, 0, w, h);
						decoded = decodeQrFromImageData(imageData.data, w, h);
					}
				}
				if (qrScanGeneration !== generation) return;
				if (decoded !== null && handleScannedQrText(decoded)) {
					return;
				}
			} catch {
				// Ignore transient frame read errors while camera warms up.
			}
			if (qrScanGeneration === generation && qrMediaStream) {
				qrScanTimer = window.setTimeout(scanFrame, 250);
			}
		};
		qrScanTimer = window.setTimeout(scanFrame, 150);
	}

	// The code in what was typed or pasted, in its canonical form: the code
	// alone, or the whole message WordPress's "Copy address and code" or the
	// Coordinator's phone makes, whose "Connection code:" line (or, in Android's
	// and older messages, "One-time code:" line) is read. Invisible marks a
	// messaging app may add are dropped first, also for a cached core that does
	// not drop them itself.
	// A message pasted into the box loses its line breaks there, so a code after
	// "Connection code:" or "One-time code:" is read up to its own length:
	// XXXX-XXXX-XXXX with its dashes, 12 characters standing alone, or an older
	// 43-character code standing alone. Every match is tried, so wording added
	// above the message is passed over, and the rest of the line, as read before
	// plugin 0.1.231, comes last. Null when the text holds no code (for example
	// the address).
	function pairingCodeIn(text) {
		const visible = String(text ?? "").replace(/\p{Cf}/gu, "").trim();
		const marked = [...visible.matchAll(/(?:connection|one-time) code:\s*([0-9A-Za-z]{4}\s*[\p{Pd}\u2212]\s*[0-9A-Za-z]{4}\s*[\p{Pd}\u2212]\s*[0-9A-Za-z]{4}|[0-9A-Za-z]{12}(?![0-9A-Za-z])|[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-]))/giu)]
			.map((match) => match[1]);
		const restOfLine = /(?:connection|one-time) code:\s*([^\r\n]+)/i.exec(visible)?.[1] ?? "";
		for (const candidate of [visible, ...marked, restOfLine]) {
			try {
				return normalizePairingCode(candidate);
			} catch {
				// Not a code; try the next reading.
			}
		}
		return null;
	}

	// The code as pasting fills it in: short codes as XXXX-XXXX-XXXX, as
	// WordPress shows them. Null when the copied text holds no code.
	function pastedPairingCode(text) {
		const code = pairingCodeIn(text);
		if (code === null) return null;
		return code.length === 12 ? code.match(/.{4}/g).join("-") : code;
	}

	if (scanQrButton instanceof HTMLElement) {
		scanQrButton.addEventListener("click", () => {
			startQrScanner();
		});
	}
	if (qrCancelButton instanceof HTMLElement) {
		qrCancelButton.addEventListener("click", () => {
			stopQrScanner();
			if (scanQrButton instanceof HTMLElement) focusElement(scanQrButton);
		});
	}
	if (pairingConfirmButton instanceof HTMLElement) {
		pairingConfirmButton.addEventListener("click", () => {
			if (pendingConnectLink) runPairingAttempt(pendingConnectLink.code);
		});
	}
	if (pairingConfirmCancelButton instanceof HTMLElement) {
		pairingConfirmCancelButton.addEventListener("click", () => {
			// The link may be used up already: an attempt under way is not called cancelled.
			if (pairingAttemptRunning) return;
			clearConnectLinkConfirmation();
			if (pairingCodeBox instanceof HTMLInputElement) pairingCodeBox.value = "";
			setMessage("Connection cancelled.");
			if (pairingCodeBox instanceof HTMLInputElement) focusElement(pairingCodeBox);
		});
	}
	window.addEventListener("pagehide", () => {
		stopQrScanner();
	});
	document.addEventListener("visibilitychange", () => {
		if (document.visibilityState === "hidden") stopQrScanner();
	});

	// Pasting into the box (press and hold, then Paste) fills in the code alone,
	// also from a whole message or connect link. There is no Paste button here:
	// when a page reads text copied in another app, iOS first shows a Paste
	// button of its own, so ours needed two taps (removed in plugin 0.1.327).
	// Text without a code is pasted as usual, and Connect says what is wrong.
	const pairingCodeBox = pairingForm instanceof HTMLFormElement ? pairingForm.elements.namedItem("pairingCode") : null;
	if (pairingCodeBox instanceof HTMLInputElement) {
		pairingCodeBox.addEventListener("paste", (event) => {
			const raw = event.clipboardData?.getData("text/plain");
			const link = connectLinkIn(raw);
			if (link !== null) {
				event.preventDefault();
				const refusal = connectLinkRefusal(link, "connect link");
				if (refusal !== null) {
					setMessage(refusal, "error", true);
				} else if (pairingConfirmPanel instanceof HTMLElement) {
					showConnectLinkConfirmation(link);
					setMessage("Connect link pasted. Confirm the website below to connect.");
				} else {
					// An older saved page without the confirmation: Connect takes the code.
					pairingCodeBox.value = link.code;
					setMessage("Code pasted.");
				}
				return;
			}
			const code = pastedPairingCode(raw);
			if (code === null) return;
			event.preventDefault();
			pairingCodeBox.value = code;
			// A polite status, so VoiceOver confirms it while focus stays in the box.
			setMessage("Code pasted.");
		});
	}

	if (pairingForm instanceof HTMLFormElement) {
		pairingForm.addEventListener("submit", (event) => {
			event.preventDefault();
			const input = pairingForm.elements.namedItem("pairingCode");
			const rawCode = input instanceof HTMLInputElement ? input.value : "";
			const link = connectLinkIn(rawCode);
			if (link !== null) {
				const refusal = connectLinkRefusal(link, "connect link");
				if (refusal !== null) {
					setMessage(refusal, "error", true);
				} else if (pairingConfirmPanel instanceof HTMLElement) {
					showConnectLinkConfirmation(link);
					setMessage("Confirm the website below to connect.");
				} else {
					runPairingAttempt(link.code);
				}
				return;
			}
			const code = pairingCodeIn(rawCode);
			if (code === null) {
				// A whole message pasted into the box (pressed and held, then
				// Paste) that holds no code says so; a mistyped code is asked again.
				setMessage(
					/one-time code|https?:\/\//i.test(rawCode)
						? "No one-time code was found in what was pasted. Copy the whole message and paste it again, or type the 12 characters."
						: "Enter the 12-character code from your administrator.",
					"error",
					true
				);
				return;
			}
			runPairingAttempt(code);
		});
	}

	refreshButton?.addEventListener("click", () => {
		if (activeView === "inbox") {
			setBusy(true);
			loadInbox()
				.then((inbox) => {
					// None when the connection ended, which has said so already.
					if (inbox) setMessage("Inbox updated.", "success");
				})
				.catch((error) => {
					// With no Inbox to show, the page itself says why.
					if (currentInbox) setMessage(error.message, "error", true);
				})
				.finally(() => setBusy(false));
			return;
		}
		if (activeView === "shepherding" && shepherdingAvailable()) {
			loadShepherdingCalls().catch((error) => setMessage(error.message, "error", true));
			return;
		}
		if (activeView === "attendance" && attendanceAvailable()) {
			refreshAttendance();
			return;
		}
		if (activeView === "public-witnessing" && publicWitnessingAvailable()) {
			setBusy(true);
			publicWitnessing().load()
				.then((loaded) => {
					if (loaded) setMessage("Public witnessing shifts updated.", "success");
				})
				.finally(() => setBusy(false));
			return;
		}
		if (activeView === "maintenance" && maintenanceAvailable()) {
			setBusy(true);
			maintenance().load()
				.then((loaded) => {
					if (loaded) setMessage("Task cards updated.", "success");
				})
				.finally(() => setBusy(false));
			return;
		}
		// Pioneer hours or the application form, open over the Report view (and not saving a change).
		const ownSectionName = activeView === "report" && reportOwnSection !== null && !ownSectionSaving()
			? reportOwnSection.name
			: null;
		// On the Schedule tab, Refresh reloads the schedule.
		(activeView === "schedule" ? loadSchedule() : loadAssignments())
			.then((refreshed) => {
				// The Report view's own cards are not part of loadAssignments, so after GET me
				// and the rest answered, its reports and the group's card are read too.
				if (refreshed === true && activeView === "report" && reportOwnSection === null) {
					reloadGroupReports();
					return loadReports({ quiet: true });
				}
				// Ticks not sent yet stay as they are.
				if (refreshed === true && activeView === "outlines" && !outlinesChanged()) return loadOutlines();
				// Still open once WordPress answered: it is read again in place, as the administrator
				// app does, so it holds today's date and what was saved from another device.
				if (ownSectionName === null || activeView !== "report" || reportOwnSection?.name !== ownSectionName) return;
				closeOwnSection();
				drawReportView();
				openOwnSection(ownSectionName);
			})
			.catch((error) => setMessage(error.message, "error", true));
	});
	participantBackButton?.addEventListener("click", () => {
		showView(openedFrom ?? "more");
	});
	disconnectButton?.addEventListener("click", () => {
		disconnect().catch((error) => setMessage(error.message, "error", true));
	});
	resetConnectionButton?.addEventListener("click", () => {
		resetUnusableConnection().catch((error) => setMessage(error.message, "error", true));
	});
	for (const button of viewButtons) {
		button.addEventListener("click", () => {
			const { clmView: view } = button.dataset;
			// The bell on More, or on a page with a way back: the Inbox has it too.
			const from = activeView === "more" ? "more" : openedFrom;
			showView(view, { from: view === "inbox" ? from : null });
		});
	}
	window.addEventListener("beforeinstallprompt", (event) => {
		if (isStandalone() || appInstalled) return;
		if (typeof event?.preventDefault === "function") event.preventDefault();
		deferredInstallPrompt = event;
		setInstallStatus(installPromptStatus, "");
		syncInstallPromptUi();
	});
	window.addEventListener("appinstalled", () => {
		markAppInstalled();
	});
	if (!isStandalone()) {
		// Chrome and Edge on a computer move this very page into the new app
		// window, where the install card is hidden: start again there, so the
		// connection code can be entered.
		window.matchMedia("(display-mode: standalone)").addEventListener?.("change", (event) => {
			if (event.matches) window.location.reload();
		});
	}
	installPromptButton?.addEventListener("click", async () => {
		const promptButtonHadFocus = elementContainsFocus(installPromptActions, [installPromptButton]);
		const promptEvent = deferredInstallPrompt;
		if (!promptEvent || typeof promptEvent.prompt !== "function") {
			restoreInstallFocusFromPrompt = promptButtonHadFocus;
			syncInstallPromptUi();
			restoreInstallFocusFromPrompt = false;
			return;
		}
		deferredInstallPrompt = null;
		restoreInstallFocusFromPrompt = promptButtonHadFocus;
		if (installPromptButton instanceof HTMLButtonElement) installPromptButton.disabled = true;
		try {
			await promptEvent.prompt();
			const choice = await promptEvent.userChoice;
			if (appInstalled) return;
			syncInstallPromptUi();
			if (choice?.outcome === "accepted") {
				// Accepted is not installed yet: "appinstalled" says when it is, and
				// the steps stay for an installation that is slow or fails.
				setInstallStatus(
					installPromptStatus,
					installText("installAccepted", "Installing… Open the new Cong. Assistant icon when it appears.")
				);
				return;
			}
			setInstallStatus(
				installPromptStatus,
				installText(
					"installDismissed",
					"Installation was dismissed. You can still install the app from your browser menu below."
				)
			);
		} catch {
			syncInstallPromptUi();
		} finally {
			restoreInstallFocusFromPrompt = false;
			if (installPromptButton instanceof HTMLButtonElement) installPromptButton.disabled = false;
		}
	});
	installCopyButton?.addEventListener("click", async () => {
		const canonicalUrl = String(root.dataset?.appUrl || window.location?.href || "").trim();
		if (!canonicalUrl) return;
		if (!navigator.clipboard || typeof navigator.clipboard.writeText !== "function") {
			showInstallCopyFallback(canonicalUrl);
			return;
		}
		try {
			await navigator.clipboard.writeText(canonicalUrl);
			if (installCopyFallback instanceof HTMLElement) installCopyFallback.hidden = true;
			const okMessage = installPlatform === "ios-other"
				? installText("copySuccessIos", "App address copied. Open Safari and paste it in the address bar.")
				: installText("copySuccess", "App address copied.");
			setInstallStatus(installCopyStatus, okMessage);
		} catch {
			showInstallCopyFallback(canonicalUrl);
		}
	});
	installUrlInput?.addEventListener("click", () => {
		const canonicalUrl = String(root.dataset?.appUrl || window.location?.href || "").trim();
		selectInstallUrlInput(canonicalUrl);
	});
	skipLink?.addEventListener("click", () => {
		const href = skipLink.getAttribute("href") || "";
		if (!/^#[A-Za-z][A-Za-z0-9_-]*$/.test(href)) return;
		const target = document.querySelector(href);
		if (target instanceof HTMLElement && !target.hidden) {
			// Focusable only while it has the focus. With a lasting tabindex, Safari would move the
			// focus to this wrapper on every tap inside it.
			const release = () => {
				// Another window took the focus, not another part of this page.
				if (document.activeElement === target) return;
				target.removeAttribute("tabindex");
				target.removeEventListener("blur", release);
			};
			target.setAttribute("tabindex", "-1");
			target.addEventListener("blur", release);
			target.focus();
		}
	});
	window.addEventListener("hashchange", () => {
		if (!adminHandedOver && !privacyNoticeStep && currentProfile) {
			if (window.location?.hash === "#inbox") showView("inbox");
			else if (window.location?.hash === "#report") showView("report");
			else if (window.location?.hash === "#messages") openNoticesFromAlert().catch(() => {});
		}
	});
	if (typeof navigator !== "undefined" && navigator.serviceWorker && typeof navigator.serviceWorker.addEventListener === "function") {
		navigator.serviceWorker.addEventListener("message", (event) => {
			if (!adminHandedOver && !privacyNoticeStep && currentProfile) {
				if (event?.data?.type === "clm-open-inbox") showView("inbox");
				else if (event?.data?.type === "clm-open-report") showView("report");
				else if (event?.data?.type === "clm-open-messages") openNoticesFromAlert().catch(() => {});
			}
		});
	}
	document.addEventListener("visibilitychange", () => {
		const visible = document.visibilityState === "visible";
		root.classList.toggle("clm-participant-shell--obscured", !visible);
		const newVisit = topNoticeCards.newVisit(visible);
		if (!visible) return;
		// Back from the Settings app, perhaps with notifications allowed now.
		recheckNotificationOffer();
		moveOverviewToToday();
		if (newVisit && activeView === "overview" && currentOverview && !adminHandedOver) {
			topNoticeCards.leave();
			redrawOverviewKeepingFocus();
		}
	});
	window.addEventListener("pagehide", () => root.classList.add("clm-participant-shell--obscured"));
	window.addEventListener("pageshow", () => root.classList.remove("clm-participant-shell--obscured"));

	showView("overview");
	start().catch(async (error) => {
		if (await offerConnectionRecovery()) return;
		showConnectionRecovery();
		const stillConnected = isStandalone() && (await readConnection().catch(() => null))?.state === "connected";
		showConnectionState(false, { launching: stillConnected });
		if (stillConnected) offerStartAgain();
		setMessage(error instanceof Error ? error.message : "The participant web app could not start.", "error", true);
	});
}
