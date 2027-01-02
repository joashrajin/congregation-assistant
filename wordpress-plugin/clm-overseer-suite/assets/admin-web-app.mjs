/**
 * Administrator shell for the iPhone/iPad web app.
 *
 * Session/profile validation is imported from ./core so both shells enforce
 * one contract; request signing and rendering patterns are copied locally so
 * this module stays importable and testable without DOM or PHP routes.
 * The sibling ops module is loaded lazily for Field service / Directory /
 * Emergency / Roster tabs and may be absent: those tabs simply stay hidden.
 *
 * Security properties (mirroring the participant app and Android):
 * - same-origin HTTPS only; every request carries the P-256 canonical-request
 *   signature with the exact header/body rules the participant app uses;
 * - assignment and territory content lives only in memory, never in
 *   localStorage, IndexedDB, Cache Storage, or the service worker (the only
 *   thing this shell keeps in localStorage is whether "Your own week" on the
 *   Overview shows all its rows, a UI preference shared with the participant
 *   shell; the page's Notifications helpers also keep when the person last
 *   tapped Not now on the notifications card);
 * - every mutation has a confirm step, surfaces the exact server error, and
 *   re-validates /me scopes on 401/403 so lost authority hides tabs;
 * - schedule mutations additionally require contractVersion >= 2 and the
 *   server-projected action policy, exactly like Android.
 */

// Only what ./core exported in plugin 0.1.202 is imported by name; anything newer is read
// through coreNamespace (see newerCoreFunction below), so this shell still links when a page
// opened before an update holds the older core.
import {
	bytesToHex,
	canonicalJson,
	deliverPdf,
	deviceIsoDate,
	encodeBase64url,
	hallDutyChoice,
	hallDutyOptions,
	hallDutyRequestValue,
	hallFillRequest,
	HALL_PATTERN_MAX,
	hospitalityGroupsText,
	isPdfBytes,
	issuableCardsForGroup,
	isValidIsoDate,
	MAX_TERRITORY_MAP_CARD_BYTES,
	parseHallDuties,
	parseSupportCopy,
	parseTerritoryAssignmentResponse,
	parseTerritoryCard,
	parseTerritoryPortfolio,
	parseTerritoryRequestResponse,
	parseTerritoryRequests,
	parseTerritoryServantState,
	rawP256SignatureToDer,
	s13FileName,
	shiftIsoDate,
	shortSiteDate,
	siteDateFromUtc,
	territoryApproveBlocker,
	territoryApproveBody,
	territoryHolderText,
	territoryIssueBody,
	territoryRecordQuery,
	territoryReturnBody,
	validateAdminProfile as validateCoreAdminProfile,
	validateAdminSession as validateCoreAdminSession,
	withoutInvisibleMarks,
} from "./core";
import * as coreNamespace from "./core";

export {
	bytesToHex,
	canonicalJson,
	encodeBase64url,
	hospitalityGroupsText,
	rawP256SignatureToDer,
};

const DEVICE_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
const CREDENTIAL_PATTERN = /^[A-Za-z0-9_-]{43}$/;
const ISO_DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
// Cards are recorded for service years from 2000 on (Territories::service_year()).
const TERRITORY_EARLIEST_DATE = "2000-01-01";
const HEX64_PATTERN = /^[0-9a-f]{64}$/;
const ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
const CONTROL_PATTERN = /[\u0000-\u001f\u007f-\u009f\u061c\u200e\u200f\u2028-\u202e\u2066-\u2069]/;
const MAX_OVERVIEW_ITEMS = 1000;
// One month of group report sheets, or a service year's S-13, as a PDF.
const MAX_REPORT_PDF_BYTES = 8000000;
const SCHEDULE_RANGE_DAYS_BACK = 2;
const SCHEDULE_RANGE_DAYS_FORWARD = 106;
// How long the schedule row an Overview card opened at stays highlighted, as on Android.
export const SCHEDULE_HIGHLIGHT_MS = 3000;
// How many maps one press of Save maps downloads, and how long a read that has a saved
// copy behind it waits for WordPress. Read from ./core (see newerCoreFunction below).
const OFFLINE_MAP_BATCH_SIZE = Number.isInteger(coreNamespace.OFFLINE_MAP_BATCH_LIMIT)
	? coreNamespace.OFFLINE_MAP_BATCH_LIMIT
	: 20;
const OFFLINE_MAP_BATCH_CONCURRENCY = Number.isInteger(coreNamespace.OFFLINE_MAP_BATCH_CONCURRENCY)
	? coreNamespace.OFFLINE_MAP_BATCH_CONCURRENCY
	: 3;
export const ADMIN_UNREACHABLE_MESSAGE = "This device is offline or could not reach WordPress. Check the connection, then try again.";

const READ_TIMEOUT_MS = Number.isInteger(coreNamespace.OFFLINE_READ_TIMEOUT_MS)
	? coreNamespace.OFFLINE_READ_TIMEOUT_MS
	: 0;
const SCHEDULE_HIGHLIGHT_CLASS = "clm-schedule-highlight";
// Opening the Inbox this soon after it last arrived shows that copy without asking again.
const INBOX_FRESH_MS = 5_000;
/** The screens a tapped alert opens, by the address the service worker opens the app at, and by its note to an open app. */
const ALERT_KINDS_BY_HASH = Object.freeze({ "#inbox": "inbox", "#report": "report", "#messages": "messages", "#assignments": "assignments" });
const ALERT_KINDS_BY_MESSAGE = Object.freeze({
	"clm-open-inbox": "inbox",
	"clm-open-report": "report",
	"clm-open-messages": "messages",
	"clm-open-assignments": "assignments",
});
// How many open parts a meeting's card names, as on Android.
const MEETING_CARD_ROWS = 3;
/** Said where somebody is chosen for a duty that is open at both of the week's meetings. */
const FILLS_BOTH_MEETINGS = "Fills both meetings";
// Where the marks of the Overview are kept on a page that has nowhere else for them: the notices
// opened here (ids and short codes) and the months whose rows are hidden or due. Never the text of a
// notice, a report or a name.
const OVERVIEW_MARKS_STORAGE_KEY = "clm-app-overview-marks";
// Whether "Your own week" shows all its rows, under the participant shell's key for Coming up
// (named after the "Later" section it once was), so the choice holds across both shells and
// reloads. Anything but "1", or storage that cannot be read, means the first few; storage that
// cannot be written keeps it for the session.
const OVERVIEW_COMING_UP_OPEN_KEY = "clm-app-overview-later-open";

function readOwnWeekOpen() {
	try {
		return window.localStorage?.getItem(OVERVIEW_COMING_UP_OPEN_KEY) === "1";
	} catch {
		return false;
	}
}

function writeOwnWeekOpen(open) {
	try {
		window.localStorage?.setItem(OVERVIEW_COMING_UP_OPEN_KEY, open ? "1" : "0");
	} catch {
		// Still applies for this session.
	}
}

/** As WordPress checks a PDF before it keeps it: %PDF- at the start and %%EOF anywhere. */
function hasPdfMarks(bytes) {
	const mark = (text, at) => Array.from(text).every((letter, index) => bytes[at + index] === letter.charCodeAt(0));
	if (!mark("%PDF-", 0)) return false;
	for (let at = bytes.lastIndexOf(0x25); at > 0; at = bytes.lastIndexOf(0x25, at - 1)) {
		if (mark("%%EOF", at)) return true;
	}
	return false;
}

/**
 * A function ./core gained after plugin 0.1.202, or null while this page still holds an older
 * core. The browser keeps the first ./core a page loads for as long as the page stays open, and
 * this shell is loaded later, only once the connection turns out to be an administrator one, so
 * a page opened before an update links this newer shell against the older core. A named import
 * that core lacks would fail to link and stop the hand-over to administrator mode; reading the
 * namespace cannot. Each caller does without until the web app is opened again.
 *
 * @param {string} name The export's name.
 * @returns {Function|null}
 */
function newerCoreFunction(name) {
	const value = coreNamespace[name];
	return typeof value === "function" ? value : null;
}

function createDialogValidationState(alertEl, prefix) {
	const factory = newerCoreFunction("createValidationState");
	if (factory) return factory(alertEl, { prefix });
	return { mark() {}, clear() {}, sync() {}, getAlertId: () => alertEl?.id || "" };
}

/*
 * Schedules that stay a draft until they are published (since plugin 0.1.329; the rules and words are
 * in ./core). On a page that still holds an older ./core nothing of it is asked for or shown: WordPress
 * then says it in the names themselves.
 */
const KNOWS_DRAFTS = newerCoreFunction("parseScheduleDrafts") !== null;
const { DRAFT_BADGE, NOT_PUBLISHED_YET, SCHEDULE_DRAFT_KINDS, SCHEDULE_DRAFT_NAMES } = coreNamespace;
const DRAFT_ARCHIVED_TEXT = typeof coreNamespace.SCHEDULE_DRAFT_ARCHIVED_TEXT === "string"
	? coreNamespace.SCHEDULE_DRAFT_ARCHIVED_TEXT
	: "This month is archived. Restore it in WordPress before you publish it.";
const PUBLISH_UNCERTAIN_TEXT = typeof coreNamespace.SCHEDULE_PUBLISH_UNCERTAIN_TEXT === "string"
	? coreNamespace.SCHEDULE_PUBLISH_UNCERTAIN_TEXT
	: "WordPress did not answer, so it is not certain that this was published. Check your connection and try again.";
const DRAFT_PUBLISH_PATH = "schedule-drafts/publish";
/** Why nothing changes in a month that is in WordPress's archive, for each schedule that has one. */
const ARCHIVED_MONTH_CODES = new Set([
	"schedule_month_archived",
	"service_schedule_month_archived",
	"support_month_archived",
	"owner_month_archived",
]);
/** What each schedule is published with: the scope of its other changes. */
const DRAFT_PUBLISH_SCOPES = Object.freeze({
	midweek: "schedule:swap",
	support: "support-roster:swap",
	service: "service-schedule:swap",
	publicTalks: "public-talks:swap",
});
/** A talk's roles as this page names them, and as its draftRoles do. */
const TALK_DRAFT_ROLES = Object.freeze({
	speaker: "speaker",
	chairman: "chairman",
	watchtower_reader: "watchtowerReader",
	hospitality_host: "host",
	opening_prayer: "openingPrayer",
	closing_prayer: "closingPrayer",
});

/*
 * Groups that take turns on a Cart Witnessing meeting (since plugin 0.1.334; the rules and words are in
 * ./core). A page that still holds an older ./core doesn't ask for those meetings, so WordPress leaves
 * them out: that core would show one as an ordinary meeting, with buttons that move everyone's turn.
 */
const KNOWS_GROUP_TURNS = newerCoreFunction("fieldServiceGroupTurnsText") !== null;

/*
 * What ./core draws the Overview and More with, for both shells. On a page that still holds an
 * older ./core (see newerCoreFunction) these are undefined; coreDrawsOverview says so, and the
 * two are then plain lists.
 */
const {
	daysAwayText,
	isNoticeOpened,
	monthlyReportRow,
	moreMenuGroups,
	noticeFingerprint,
	openedNoticesNow,
	overviewComingUp,
	overviewDateLine,
	overviewFirstRows,
	overviewHero,
	overviewIcon,
	overviewRow,
	overviewRowList,
	overviewRowText,
	overviewSection,
	ownHallDutySentence,
	ownHallDutyWeeks,
	readOpenedNotices,
} = coreNamespace;
const coreDrawsOverview = typeof overviewHero === "function";

function adminFocusElement(target) {
	const coreFocus = newerCoreFunction("focusElement");
	if (coreFocus) {
		coreFocus(target);
		return;
	}
	if (!target || typeof target.focus !== "function") return;
	try {
		target.focus({ preventScroll: true });
	} catch {
		target.focus();
	}
}

function adminFocusSectionHeading(heading) {
	const coreFocusHeading = newerCoreFunction("focusSectionHeading");
	if (coreFocusHeading) {
		coreFocusHeading(heading);
		return;
	}
	if (!heading || typeof heading.focus !== "function") return;
	if (typeof heading.setAttribute === "function") {
		heading.setAttribute("tabindex", "-1");
	}
	adminFocusElement(heading);
}

function adminPreserveContainedFocus(container, getKey, findReplacement, fallback = null) {
	const corePreserve = newerCoreFunction("preserveContainedFocus");
	if (corePreserve) {
		return corePreserve(container, getKey, findReplacement, fallback);
	}
	const doc = container?.ownerDocument || (typeof document !== "undefined" ? document : null);
	const active = doc?.activeElement || null;
	const inside = Boolean(
		container
		&& active
		&& (container === active || (typeof container.contains === "function" && container.contains(active)))
	);
	if (!inside) return () => false;
	const key = typeof getKey === "function" ? getKey(active) : null;
	return () => {
		const replacement = key !== null && key !== undefined && typeof findReplacement === "function"
			? findReplacement(key, container)
			: null;
		if (replacement && typeof replacement.focus === "function") {
			adminFocusElement(replacement);
			return true;
		}
		if (typeof fallback === "function") {
			fallback();
			return true;
		}
		if (fallback && typeof fallback.focus === "function") {
			adminFocusSectionHeading(fallback);
			return true;
		}
		return false;
	};
}

async function adminRunWithBusyButtonFocus(button, task, options = {}) {
	const coreHelper = newerCoreFunction("runWithBusyButtonFocus");
	if (coreHelper) {
		return coreHelper(button, task, options);
	}
	if (!button || button.disabled) return undefined;
	const { busyLabel = null, idleLabel = null, shouldRestore = null } = options;
	const doc = button.ownerDocument || (typeof document !== "undefined" ? document : null);
	const hadFocus = Boolean(doc && doc.activeElement === button);
	button.disabled = true;
	if (typeof busyLabel === "string") {
		button.textContent = busyLabel;
	}
	try {
		return await task();
	} finally {
		button.disabled = false;
		if (typeof idleLabel === "string") {
			button.textContent = idleLabel;
		}
		if (hadFocus) {
			const active = doc?.activeElement || null;
			const focusLost = !active
				|| active === doc?.body
				|| active === doc?.documentElement
				|| (active && "isConnected" in active && !active.isConnected);
			const canRestore = typeof shouldRestore !== "function" || shouldRestore();
			if (
				focusLost
				&& canRestore
				&& (!("isConnected" in button) || button.isConnected)
				&& !button.disabled
				&& !button.hidden
				&& !button.closest?.('[hidden],[inert],[aria-hidden="true"]')
			) {
				adminFocusElement(button);
			}
		}
	}
}

/**
 * Shared Label-in-Name formatter read through coreNamespace so a page opened before an update
 * still works when an older ./core lacks accessibleLabel.
 *
 * @param {string} visibleText
 * @param {string} [context]
 * @returns {string}
 */
function adminAccessibleLabel(visibleText, context = "") {
	const coreAccessibleLabel = newerCoreFunction("accessibleLabel");
	if (coreAccessibleLabel) return coreAccessibleLabel(visibleText, context);
	const visible = String(visibleText ?? "").trim().replace(/\s+/g, " ");
	const detail = String(context ?? "").trim().replace(/\s+/g, " ");
	if (!visible) return detail;
	if (!detail) return visible;
	return `${visible}: ${detail}`;
}

/**
 * Shared PDF share controller read through coreNamespace so a page opened before an update
 * still works when an older ./core lacks createPdfShareController.
 *
 * @param {object} [options]
 */
function createAdminPdfShareController(options = {}) {
	const coreCreate = newerCoreFunction("createPdfShareController");
	if (coreCreate) return coreCreate(options);
	const defaultLabel = options.defaultLabel ?? "Share PDF";
	const accessibleContext = options.accessibleContext ?? "";
	const preparingText = options.preparingText ?? "Preparing PDF…";
	const needsTapText = options.needsTapText ?? "The PDF is ready. Tap again to choose where to send it.";
	const sharedText = options.sharedText ?? "The PDF was handed to the share sheet.";
	const cancelledText = options.cancelledText ?? "Sharing was cancelled.";
	const downloadedText = options.downloadedText ?? "The PDF was downloaded. Open it from your Files or Downloads.";
	const deliver = typeof options.deliver === "function" ? options.deliver : deliverPdf;
	const env = options.env ?? null;
	const resetOnSettle = Boolean(options.resetOnSettle);
	const initialAriaLabels = new WeakMap();
	let pending = null;
	let generation = 0;
	function setButtonLabel(btn, visibleText, context = accessibleContext, isRetry = false) {
		if (!btn) return;
		btn.textContent = visibleText;
		if (typeof btn.setAttribute !== "function") return;
		const trimmedContext = String(context ?? "").trim();
		if (trimmedContext) {
			btn.setAttribute("aria-label", adminAccessibleLabel(visibleText, trimmedContext));
			return;
		}
		if (!initialAriaLabels.has(btn)) {
			const existing = typeof btn.getAttribute === "function" ? btn.getAttribute("aria-label") : null;
			initialAriaLabels.set(btn, existing);
		}
		const savedAriaLabel = initialAriaLabels.get(btn);
		if (typeof savedAriaLabel === "string" && savedAriaLabel.trim()) {
			btn.setAttribute("aria-label", isRetry ? visibleText : savedAriaLabel);
		}
	}
	function reset(resetOptions = {}) {
		generation += 1;
		pending = null;
		const btn = resetOptions.button ?? options.button ?? null;
		const statusEl = resetOptions.status ?? options.status ?? null;
		const resetContext = resetOptions.accessibleContext ?? accessibleContext;
		setButtonLabel(btn, defaultLabel, resetContext, false);
		if (statusEl && resetOptions.clearStatus !== false) statusEl.textContent = "";
	}
	async function share(callOptions = {}) {
		const btn = callOptions.button ?? options.button ?? null;
		const statusEl = callOptions.status ?? options.status ?? null;
		const canShare = callOptions.canShare ?? options.canShare;
		if (typeof canShare === "function" && canShare() === false) return null;
		if (btn && btn.disabled) return null;
		const fetchPdf = callOptions.fetchPdf ?? options.fetchPdf;
		const validateBytes = callOptions.validateBytes ?? options.validateBytes;
		const resolveFilename = callOptions.resolveFilename ?? options.resolveFilename;
		const getGeneration = callOptions.getGeneration ?? options.getGeneration;
		const isCurrent = callOptions.isCurrent ?? options.isCurrent;
		const onStale = callOptions.onStale ?? options.onStale;
		const onError = callOptions.onError ?? options.onError;
		const callDeliver = typeof callOptions.deliver === "function" ? callOptions.deliver : deliver;
		const callEnv = callOptions.env !== undefined ? callOptions.env : env;
		const callContext = callOptions.accessibleContext ?? accessibleContext;
		const internalGen = generation;
		const externalGen = typeof getGeneration === "function" ? getGeneration() : null;
		const isStillCurrent = () => internalGen === generation
			&& (typeof getGeneration !== "function" || getGeneration() === externalGen)
			&& (typeof isCurrent !== "function" || Boolean(isCurrent()));
		const runShare = async () => {
			try {
				let file = pending;
				let outcome;
				if (file) {
					outcome = await callDeliver(file, callEnv, false);
				} else {
					if (statusEl) statusEl.textContent = callOptions.preparingText ?? preparingText;
					const result = await fetchPdf();
					if (result && result.bytes) {
						try {
							if (typeof validateBytes === "function") validateBytes(result.bytes, result);
							if (!isStillCurrent()) {
								if (typeof onStale === "function") onStale({ button: btn, status: statusEl });
								return "stale";
							}
							const filename = typeof resolveFilename === "function" ? resolveFilename(result) : result.filename;
							file = new File([result.bytes], filename, { type: "application/pdf" });
						} finally {
							if (typeof result.bytes.fill === "function") result.bytes.fill(0);
						}
					} else {
						if (!isStillCurrent()) {
							if (typeof onStale === "function") onStale({ button: btn, status: statusEl });
							return "stale";
						}
						file = result;
					}
					outcome = await callDeliver(file, callEnv, true);
				}
				if (!isStillCurrent()) {
					if (typeof onStale === "function") onStale({ button: btn, status: statusEl });
					return "stale";
				}
				if (outcome === "needs-tap") {
					pending = file;
					setButtonLabel(btn, `Tap to share ${file.name}`, callContext, true);
					if (statusEl) statusEl.textContent = needsTapText;
					return "needs-tap";
				}
				if (resetOnSettle) generation += 1;
				pending = null;
				setButtonLabel(btn, defaultLabel, callContext, false);
				if (statusEl) {
					statusEl.textContent = outcome === "downloaded"
						? downloadedText
						: (outcome === "cancelled" ? cancelledText : sharedText);
				}
				return outcome;
			} catch (error) {
				const stale = !isStillCurrent();
				if (!stale) {
					pending = null;
					setButtonLabel(btn, defaultLabel, callContext, false);
					if (statusEl) statusEl.textContent = "";
				}
				if (typeof onError === "function") {
					await onError(error, { stale, reset: (opts = {}) => reset({ button: btn, status: statusEl, accessibleContext: callContext, ...opts }), button: btn, status: statusEl });
				}
				return "error";
			}
		};
		return btn ? adminRunWithBusyButtonFocus(btn, runShare) : runShare();
	}
	return {
		pending: () => pending,
		generation: () => generation,
		buttonLabel: () => (pending ? `Tap to share ${pending.name}` : defaultLabel),
		reset,
		share,
	};
}

const LEGACY_RETRY_FOCUSABLE_SELECTOR = 'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
const LEGACY_RETRY_HEADING_SELECTOR = "h1, h2, h3, h4, h5, h6";

function isLegacyNaturallyFocusable(el) {
	if (!el || typeof el !== "object") return false;
	const tag = String(el.tagName || "").toUpperCase();
	if (tag === "BUTTON" || tag === "INPUT" || tag === "SELECT" || tag === "TEXTAREA" || tag === "SUMMARY") {
		return !el.disabled;
	}
	if (tag === "A" || tag === "AREA") {
		return typeof el.hasAttribute === "function" ? el.hasAttribute("href") : Boolean(el.href);
	}
	if (typeof el.hasAttribute === "function" && el.hasAttribute("tabindex")) {
		return true;
	}
	return false;
}

function focusLegacyRetryTarget(target) {
	if (!target || typeof target.focus !== "function" || target.isConnected === false) return false;
	if (isLegacyNaturallyFocusable(target)) {
		adminFocusElement(target);
	} else {
		adminFocusSectionHeading(target);
	}
	return true;
}

function hasLegacyFocusDropped(doc) {
	const active = doc?.activeElement ?? null;
	if (!active) return true;
	if (active === doc?.body || active === doc?.documentElement) return true;
	if (active.isConnected === false) return true;
	return false;
}

function isLegacyErrorCardDetached(card, container) {
	if (typeof card?.isConnected === "boolean") return !card.isConnected;
	if (container && Array.isArray(container.children)) return !container.children.includes(card);
	return false;
}

/**
 * Local fallback for ./core's renderLoadErrorState when a page opened before an update
 * still holds an older core module (see newerCoreFunction above).
 */
function legacyRenderLoadErrorState(
	container,
	errMsg,
	onRetry,
	{
		doc = null,
		title = "",
		buttonLabel = "Try again",
		retryingLabel = "Trying again…",
		loadingText = "",
		embedded = false,
		disabled = false,
		focusAlert = true,
		replace = true,
		focusTarget = null,
	} = {}
) {
	const d = doc || container?.ownerDocument || (typeof document !== "undefined" ? document : null);
	const make = (tag, className = "", text = "") => {
		const node = d.createElement(tag);
		if (className) node.className = className;
		if (text) node.textContent = text;
		return node;
	};
	const card = make(
		embedded ? "div" : "section",
		embedded ? "clm-load-error-card clm-load-error-card--embedded" : "clm-settings-card clm-load-error-card"
	);
	let heading = null;
	if (title) {
		heading = make("h2", "clm-section-title", title);
		heading.setAttribute("tabindex", "-1");
		card.append(heading);
	}
	const alert = make("p", "clm-load-error-alert", String(errMsg || "Could not load this content. Check your connection and try again."));
	alert.setAttribute("role", "alert");
	alert.setAttribute("tabindex", "-1");
	const retryButton = make(
		"button",
		"clm-button clm-button--primary clm-load-error-retry",
		disabled ? retryingLabel : buttonLabel
	);
	retryButton.type = "button";
	retryButton.dataset.clmRetry = "1";
	retryButton.setAttribute("aria-disabled", disabled ? "true" : "false");
	retryButton.setAttribute("aria-busy", disabled ? "true" : "false");

	const statusLine = make("p", "clm-help clm-load-error-loading", "");
	statusLine.setAttribute("role", "status");
	statusLine.setAttribute("aria-live", "polite");
	statusLine.setAttribute("aria-atomic", "true");

	let inFlight = false;
	retryButton.addEventListener("click", () => {
		if (inFlight || retryButton.getAttribute("aria-disabled") === "true" || retryButton.disabled) return;
		inFlight = true;
		retryButton.setAttribute("aria-disabled", "true");
		retryButton.setAttribute("aria-busy", "true");
		retryButton.textContent = retryingLabel;
		// The button itself already says "Trying again…".
		statusLine.textContent = loadingText;
		let result;
		try {
			result = typeof onRetry === "function" ? onRetry() : undefined;
		} catch (err) {
			result = Promise.reject(err);
		}
		Promise.resolve(result).catch(() => {}).finally(() => {
			inFlight = false;
			retryButton.setAttribute("aria-disabled", "false");
			retryButton.setAttribute("aria-busy", "false");
			retryButton.textContent = buttonLabel;
			statusLine.textContent = "";

			if (isLegacyErrorCardDetached(card, container)) {
				if (hasLegacyFocusDropped(d)) {
					if (focusTarget !== null && focusTarget !== undefined) {
						const resolved = typeof focusTarget === "function" ? focusTarget() : focusTarget;
						focusLegacyRetryTarget(resolved);
					} else if (container && container.isConnected !== false) {
						const fallback = container.querySelector?.(LEGACY_RETRY_HEADING_SELECTOR)
							|| container.querySelector?.(LEGACY_RETRY_FOCUSABLE_SELECTOR)
							|| container;
						focusLegacyRetryTarget(fallback);
					}
				}
			} else if (hasLegacyFocusDropped(d)) {
				adminFocusElement(retryButton);
			}
		});
	});

	card.append(alert, retryButton, statusLine);
	if (container && replace !== false) {
		container.replaceChildren(card);
	}
	if (focusAlert) {
		(heading || alert).focus?.({ preventScroll: true });
	}
	return { card, alert, retryButton, statusLine };
}

function renderAdminLoadErrorState(container, errMsg, onRetry, options = {}) {
	const coreRender = newerCoreFunction("renderLoadErrorState");
	const fn = coreRender || legacyRenderLoadErrorState;
	return fn(container, errMsg, onRetry, options);
}

let fallbackAdminModalTitleCounter = 0;

/**
 * Shared accessible modal controller read through coreNamespace so a page opened before an update
 * still works when an older ./core lacks mountAccessibleModal.
 *
 * @param {object} options
 */
function mountAdminAccessibleModal(options) {
	const coreMount = newerCoreFunction("mountAccessibleModal");
	if (coreMount) return coreMount(options);
	const overlay = options.overlay;
	const dialog = options.dialog || overlay?.querySelector?.('[role="dialog"]') || overlay;
	// Only a button or link can have opened it, never a text field that merely still had the focus.
	const activeNow = document.activeElement;
	const opener = options.opener !== undefined
		? options.opener
		: (activeNow instanceof HTMLElement && /^(BUTTON|A|SUMMARY)$/.test(activeNow.tagName) ? activeNow : null);
	if (dialog instanceof HTMLElement) {
		dialog.setAttribute("role", "dialog");
		dialog.setAttribute("aria-modal", "true");
		if (!dialog.getAttribute("aria-labelledby") && !dialog.getAttribute("aria-label")) {
			const heading = dialog.querySelector("h2, h3, .clm-ops-dialog-title");
			if (heading instanceof HTMLElement && heading.textContent?.trim()) {
				if (!heading.id) {
					fallbackAdminModalTitleCounter += 1;
					heading.id = `clm-dialog-title-fallback-${fallbackAdminModalTitleCounter}`;
				}
				dialog.setAttribute("aria-labelledby", heading.id);
			} else {
				dialog.setAttribute("aria-label", options.fallbackLabel || "Dialog");
			}
		}
		if (dialog.getAttribute("tabindex") === null) dialog.setAttribute("tabindex", "-1");
	}
	const host = options.host || overlay?.parentNode || document.body;
	if (overlay && !overlay.parentNode && host) host.append(overlay);
	let closed = false;
	let edited = false;
	const canDismiss = typeof options.canDismiss === "function" ? options.canDismiss : () => true;
	const markEdited = () => { edited = true; };
	const onClick = (event) => {
		if (!closed && event.target === overlay && canDismiss()) {
			if (typeof options.onBeforeDismiss === "function") {
				if (options.onBeforeDismiss("backdrop", { edited }) === false) return;
			} else if (edited) {
				return;
			}
			close({ restoreFocus: options.restoreFocusOnDismiss !== false, reason: "backdrop" });
			if (typeof options.onDismiss === "function") options.onDismiss("backdrop");
		}
	};
	const onKeyDown = (event) => {
		if (closed) return;
		if (event.key === "Escape" && canDismiss()) {
			event.preventDefault();
			if (typeof options.onBeforeDismiss === "function" && options.onBeforeDismiss("escape", { edited }) === false) {
				return;
			}
			close({ restoreFocus: options.restoreFocusOnDismiss !== false, reason: "escape" });
			if (typeof options.onDismiss === "function") options.onDismiss("escape");
		}
	};
	overlay?.addEventListener("input", markEdited);
	overlay?.addEventListener("change", markEdited);
	overlay?.addEventListener("click", onClick);
	document.addEventListener("keydown", onKeyDown);
	document.documentElement.classList.toggle("clm-dialog-open", document.querySelector(".clm-ops-dialog-overlay") !== null);
	const preferred = options.initialFocus;
	if (preferred instanceof HTMLElement) {
		preferred.focus({ preventScroll: true });
	} else {
		const heading = dialog?.querySelector?.("h2, h3, .clm-ops-dialog-title");
		if (heading instanceof HTMLElement) {
			heading.setAttribute("tabindex", "-1");
			heading.focus({ preventScroll: true });
		} else if (dialog instanceof HTMLElement) {
			dialog.focus({ preventScroll: true });
		}
	}
	function close({ restoreFocus = true, reason = "programmatic" } = {}) {
		if (closed) return;
		closed = true;
		document.removeEventListener("keydown", onKeyDown);
		overlay?.removeEventListener("input", markEdited);
		overlay?.removeEventListener("change", markEdited);
		overlay?.removeEventListener("click", onClick);
		const activeAtClose = document.activeElement;
		const focusIsElsewhere = activeAtClose instanceof HTMLElement && activeAtClose !== document.body
			&& activeAtClose !== document.documentElement && !overlay?.contains(activeAtClose);
		overlay?.remove();
		document.documentElement.classList.toggle("clm-dialog-open", document.querySelector(".clm-ops-dialog-overlay") !== null);
		if (restoreFocus && !focusIsElsewhere && opener instanceof HTMLElement && opener.isConnected) {
			opener.focus({ preventScroll: true });
		}
		if (typeof options.onClose === "function") options.onClose({ reason, restoreFocus: Boolean(restoreFocus) });
	}
	return { close, isOpen: () => !closed, markEdited, opener };
}

/**
 * What GET /assignments says besides the person's own parts, for "Your own week": the
 * congregation's next public talk, the person's group's meetings for field service, group
 * visits, special events and the shepherding visits they go on. Each is extra, so one this
 * page's ./core cannot read is left out on its own.
 *
 * @param {unknown} payload GET /assignments.
 * @param {string} today The congregation's date (YYYY-MM-DD).
 * @param {string} to The end of the Overview's range (YYYY-MM-DD).
 */
function overviewExtras(payload, today, to) {
	const list = (parserName) => newerCoreFunction(parserName)?.(payload, today, to) ?? [];
	let nextPublicTalk = null;
	try {
		nextPublicTalk = newerCoreFunction("parseNextPublicTalk")?.(payload?.nextPublicTalk) ?? null;
	} catch {
		nextPublicTalk = null;
	}
	return {
		nextPublicTalk,
		fieldServiceMeetings: list("parseOverviewFieldServiceMeetings"),
		groupVisits: list("parseOverviewGroupVisits"),
		specialEvents: list("parseOverviewSpecialEvents"),
		shepherdingVisits: list("parseOverviewShepherdingVisits"),
		witnessingShifts: list("parseOverviewWitnessingShifts"),
	};
}

const OVERVIEW_TYPES = new Set(["meeting_part", "support", "service", "public_talk"]);
const OVERVIEW_STATUSES = new Set(["active", "cancelled", "needs_review"]);
const OVERVIEW_BUCKETS = new Set(["past", "today", "thisWeek", "upcoming"]);

export const MOBILE_ADMIN_UPDATE_MESSAGE =
	"This schedule needs a newer WordPress plugin before changes can be saved. Ask an administrator to update the plugin, then refresh.";

/* ------------------------------------------------------------------ */
/* Small helpers copied from the participant web-app patterns.         */
/* ------------------------------------------------------------------ */

function subtleCrypto() {
	const subtle = globalThis.crypto?.subtle;
	if (!subtle) throw new Error("This browser cannot sign secure administrator requests.");
	return subtle;
}

/**
 * The dates the Overview and the Schedule ask WordPress for, which it applies
 * exactly: from two days back (so today and yesterday are in it, as in the
 * participant web app) to 106 days ahead.
 */
function scheduleRangeQuery() {
	const today = deviceIsoDate();
	return {
		from: shiftIsoDate(today, -SCHEDULE_RANGE_DAYS_BACK),
		to: shiftIsoDate(today, SCHEDULE_RANGE_DAYS_FORWARD),
	};
}

/**
 * GET /assignments's query: the Overview's dates, compact=1 to omit the 5 legacy raw arrays
 * replaced by overview, and undated=1 for the shepherding visits with no date yet (Date TBD,
 * plugin 0.1.232) only when this page's ./core reads them. A page opened before that update
 * keeps its older core, which drops a visit with no date, so it asks for the dated visits alone,
 * as older apps do, and the Date TBD ones never take their places.
 */
function assignmentsQuery() {
	return newerCoreFunction("groupShepherdingHouseholds") === null
		? { ...scheduleRangeQuery(), compact: "1" }
		: { ...scheduleRangeQuery(), undated: "1", compact: "1" };
}

function boundedText(value, field, maximum) {
	if (
		typeof value !== "string" ||
		value.length === 0 ||
		value.length > maximum ||
		CONTROL_PATTERN.test(value)
	) {
		throw new Error(`Invalid administrator response ${field}.`);
	}
	return value;
}

export function wireLabel(value) {
	return String(value ?? "")
		.replace(/_/g, " ")
		.replace(/-/g, " ")
		.trim()
		.split(/\s+/)
		.filter(Boolean)
		.map((word) => word.charAt(0).toUpperCase() + word.slice(1))
		.join(" ");
}

/** The room of a meeting slot, as WordPress names it. */
function classroomLabel(classroom) {
	if (classroom === "aux_1") return "Auxiliary classroom 1";
	return classroom === "aux_2" ? "Auxiliary classroom 2" : "Main hall";
}

/** What a slot's assignment is called: a counselor sits on the chairman's part, but is not the chairman. */
function meetingPartTitle(part, slot) {
	return slot.role === "counselor" ? "Auxiliary Classroom Counselor" : part.title;
}

/** A meeting slot's role, with its room when the part is also given in an auxiliary classroom. */
export function meetingSlotLabel(part, slot) {
	const role = wireLabel(slot.role);
	return part.assignmentSlots.some((other) => other.classroom !== "main")
		? `${role} (${classroomLabel(slot.classroom)})`
		: role;
}

// Built once, on first use: a schedule formats several dates per week.
let friendlyDateFormat = null;

/** "Thursday", for a date. */
function weekdayName(value) {
	return siteDateText(value, { weekday: "long" });
}

/** "14 January", for a date. */
function dayAndMonth(value) {
	return siteDateText(value, { day: "numeric", month: "long" });
}

/** "December 2030", for a month (YYYY-MM). */
function monthAndYear(month) {
	return siteDateText(`${month}-01`, { month: "long", year: "numeric" });
}

function siteDateText(value, format) {
	try {
		return new Intl.DateTimeFormat(undefined, { ...format, timeZone: "UTC" }).format(new Date(`${value}T12:00:00Z`));
	} catch {
		return value;
	}
}

/** When a notice was posted or ends, in this device's time. */
const noticeTime = (at) => newerCoreFunction("formatWordPressUtcTime")?.(at) ?? friendlyDate(at.slice(0, 10));

function friendlyDate(value) {
	if (!value) return "Date TBD";
	try {
		if (friendlyDateFormat === null) {
			friendlyDateFormat = new Intl.DateTimeFormat(undefined, {
				weekday: "long",
				day: "numeric",
				month: "long",
				timeZone: "UTC",
			});
		}
		return friendlyDateFormat.format(new Date(`${value}T12:00:00Z`));
	} catch {
		return value;
	}
}

/* ------------------------------------------------------------------ */
/* Session and profile validation (fail closed).                       */
/*                                                                     */
/* Scope-set, profile-shape, and expiry rules live in ./core so the    */
/* participant and administrator shells cannot drift apart. This module */
/* only adds the short-lived signing credentials core never stores.    */
/* ------------------------------------------------------------------ */

export function validateAdminSession(raw, expectedDeviceId = null) {
	const session = validateCoreAdminSession(raw, expectedDeviceId);
	const accessToken = boundedText(raw.accessToken, "access credential", 43);
	const refreshToken = boundedText(raw.refreshToken, "refresh credential", 43);
	if (
		!CREDENTIAL_PATTERN.test(accessToken) ||
		!CREDENTIAL_PATTERN.test(refreshToken) ||
		accessToken === refreshToken
	) {
		throw new Error("Invalid administrator connection credentials.");
	}
	return Object.freeze({
		...session,
		accessToken,
		refreshToken,
	});
}

export function validateAdminProfile(raw, expectedDeviceId, allowedScopes) {
	const profile = validateCoreAdminProfile(raw, expectedDeviceId);
	const allowed = new Set(allowedScopes || []);
	if (!profile.scopes.every((scope) => allowed.has(scope))) {
		throw new Error("The administrator profile expanded the device scopes.");
	}
	return profile;
}

/* ------------------------------------------------------------------ */
/* Error mapping: exact server text first, Android wording as fallback.*/
/* ------------------------------------------------------------------ */

/** After a refusal, or a Refresh that finds that this person's access to a section changed. */
const SECTIONS_CHANGED_MESSAGE = "Your responsibilities changed in WordPress. The available sections were updated.";

/** An elder saving a call that visits him or his family (409 shepherding_own_call), when WordPress gave no words. */
const SHEPHERDING_OWN_CALL_MESSAGE = "Another elder must arrange a call that visits you or your family.";

function mappedAdminErrorMessage(status, code) {
	switch (code) {
		case "clm_stale_assignment":
		case "clm_expected_state_required":
		case "expected_state_required":
		case "clm_version_conflict":
		case "version_conflict":
			return "The schedule changed. Reload it before trying again.";
		case "clm_same_week_conflict_changed":
		case "same_week_conflict_changed":
			return "That person\u2019s assignments for this week changed. Reload and review the exception again.";
		case "clm_participant_away":
		case "participant_away":
			return "That person became unavailable. Choose someone else.";
		case "clm_participant_inactive":
			return "That person is no longer active. Choose someone else.";
		case "clm_schedule_month_archived":
		case "schedule_month_archived":
			return "This meeting schedule month is archived. Restore it in WordPress before making changes.";
		case "clm_service_schedule_month_archived":
		case "service_schedule_month_archived":
			return "This service schedule month is archived. Restore it in WordPress before making changes.";
		case "clm_schedule_week_cancelled":
		case "schedule_week_cancelled":
			return "This meeting was cancelled. You can clear an existing assignment, but you cannot add or replace one.";
		case "clm_kind_disabled":
		case "kind_disabled":
			return "This type of service assignment is disabled in congregation settings.";
		case "clm_talk_cancelled":
		case "talk_cancelled":
			return "This public talk was cancelled. Reload the schedule before trying again.";
		case "clm_visiting_speaker":
		case "visiting_speaker":
			return "Visiting speaker details can only be changed in WordPress.";
		case "clm_mobile_scope_forbidden":
			return "This device is not allowed to perform that action.";
		case "clm_shepherding_own_call":
		case "shepherding_own_call":
			return SHEPHERDING_OWN_CALL_MESSAGE;
		case "clm_rate_limited":
		case "rate_limited":
			return "Too many connection attempts were made. Wait a few minutes, then try again.";
		case "clm_mobile_client_update_required":
			return "This web app is out of date. Close it completely and reopen it, then try again.";
		default:
			break;
	}
	if (status === 401) {
		return "The secure connection for this device expired or was revoked. Ask an administrator to revoke the old device in WordPress before requesting a new pairing code.";
	}
	if (status === 403) return "This device is not allowed to perform that action.";
	if (status === 409) return "The schedule changed. Reload it before trying again.";
	if (status === 426) return "This web app is out of date. Close it completely and reopen it, then try again.";
	if (status === 429) return "Too many connection attempts were made. Wait a few minutes, then try again.";
	if (status >= 500) return "The congregation server could not complete the request. Try again.";
	return "The secure request could not be completed.";
}

export function adminRequestError(status, payload) {
	const serverMessage = payload && typeof payload.message === "string" ? payload.message : "";
	const code = payload && typeof payload.code === "string" ? payload.code : "";
	const error = new Error(serverMessage || mappedAdminErrorMessage(status, code));
	error.status = status;
	error.code = code;
	error.serverMessage = serverMessage;
	return error;
}

/** How many times a request the hosting provider refused is sent again, as in ./app. */
const EDGE_REFUSAL_RESENDS = 3;
// Requests this shell has in progress together, and how long one waits for its turn at most.
const REQUESTS_AT_ONCE = 4;
const LONGEST_WAIT_FOR_A_TURN_MS = 10000;

/* ------------------------------------------------------------------ */
/* Signed request client (same P-256 canonical-request rules).         */
/* ------------------------------------------------------------------ */

function secureAdminApiRoot(restRootHref, origin) {
	const endpoint = new URL(String(restRootHref || ""));
	if (
		endpoint.protocol !== "https:" ||
		endpoint.username ||
		endpoint.password ||
		endpoint.search ||
		endpoint.hash ||
		!endpoint.pathname.endsWith("/clm-mobile/v1/")
	) {
		throw new Error("The secure administrator connection is unavailable on this site.");
	}
	if (typeof origin === "string" && origin !== "" && endpoint.origin !== origin) {
		throw new Error("The secure administrator connection is unavailable on this site.");
	}
	return endpoint;
}

function adminApiUrl(root, route, query = {}) {
	const endpoint = new URL(String(route || "").replace(/^\/+/, ""), root);
	for (const [key, value] of Object.entries(query).sort(([left], [right]) => (left < right ? -1 : left > right ? 1 : 0))) {
		endpoint.searchParams.set(key, String(value));
	}
	return endpoint;
}

async function sha256Hex(bytes) {
	return bytesToHex(new Uint8Array(await subtleCrypto().digest("SHA-256", bytes)));
}

export function createAdminClient({ restRoot, origin, deviceId, privateKey, getSession, setSession, refreshConnection, appVersion }) {
	if (typeof deviceId !== "string" || !DEVICE_ID_PATTERN.test(deviceId)) {
		throw new Error("The administrator connection device is invalid.");
	}
	if (!(privateKey instanceof CryptoKey)) {
		throw new Error("The administrator signing key is unavailable.");
	}
	const root = secureAdminApiRoot(restRoot, origin);
	const clientAppVersion = typeof appVersion === "string" ? appVersion.trim() : "";
	const encoder = new TextEncoder();

	// WordPress.com refuses a network address with about ten requests in progress, and two phones
	// at home share one. So no more than four go out together, as in the Android app; one that has
	// waited long for a silent network goes anyway.
	let requestsUnderWay = 0;
	const requestsWaiting = [];

	async function signedFetch(...request) {
		if (requestsUnderWay < REQUESTS_AT_ONCE) {
			requestsUnderWay += 1;
		} else {
			await new Promise((resolve) => {
				const go = () => {
					clearTimeout(timer);
					requestsWaiting.splice(requestsWaiting.indexOf(go), 1);
					requestsUnderWay += 1;
					resolve();
				};
				const timer = setTimeout(go, LONGEST_WAIT_FOR_A_TURN_MS);
				requestsWaiting.push(go);
			});
		}
		try {
			// Signed only now: its time of sending must not be old when it arrives.
			return await sendSigned(...request);
		} finally {
			requestsUnderWay -= 1;
			if (requestsUnderWay < REQUESTS_AT_ONCE) requestsWaiting[0]?.();
		}
	}

	async function sendSigned(method, route, query, body, session, signal, timeoutMs = 0) {
		const cleanRoute = String(route || "").replace(/^\/+/, "");
		const bodyText = body === null || body === undefined ? "" : canonicalJson(body);
		const bodyBytes = encoder.encode(bodyText);
		const timestamp = String(Math.floor(Date.now() / 1000));
		if (!globalThis.crypto?.getRandomValues) {
			throw new Error("Secure random numbers are unavailable.");
		}
		const nonce = encodeBase64url(globalThis.crypto.getRandomValues(new Uint8Array(18)));
		const token = session.accessToken;
		const canonical = [
			"CLM-MOBILE-V1",
			String(method).toUpperCase(),
			`/clm-mobile/v1/${cleanRoute}`,
			canonicalJson(query || {}),
			await sha256Hex(bodyBytes),
			timestamp,
			nonce,
			await sha256Hex(encoder.encode(token)),
		].join("\n");
		const rawSignature = new Uint8Array(
			await subtleCrypto().sign({ name: "ECDSA", hash: "SHA-256" }, privateKey, encoder.encode(canonical))
		);
		const signature = rawP256SignatureToDer(rawSignature);
		rawSignature.fill(0);
		const headers = {
			Authorization: `Bearer ${token}`,
			"X-CLM-Device-ID": session.deviceId,
			"X-CLM-Timestamp": timestamp,
			"X-CLM-Nonce": nonce,
			"X-CLM-Signature": encodeBase64url(signature),
		};
		if (clientAppVersion) headers["X-CLM-App-Version"] = clientAppVersion;
		if (body !== null && body !== undefined) headers["Content-Type"] = "application/json";
		// A read with a saved copy behind it gives up on a silent network (timeoutMs).
		const fetchWithTimeout = timeoutMs > 0 ? newerCoreFunction("fetchWithTimeout") : null;
		const url = adminApiUrl(root, cleanRoute, query || {});
		const options = {
			method,
			headers,
			body: body === null || body === undefined ? undefined : bodyText,
			credentials: "omit",
			cache: "no-store",
			redirect: "error",
			referrerPolicy: "no-referrer",
			signal,
		};
		try {
			// WordPress.com answers 429 itself (an HTML page, not the plugin's JSON) when one
			// network address has about ten requests in progress. WordPress never saw the
			// signed request, so it is sent again as it is, as ./app does for a publisher.
			for (let attempt = 0; ; attempt += 1) {
				const response = fetchWithTimeout ? await fetchWithTimeout(url, options, timeoutMs) : await fetch(url, options);
				const json = String(response.headers?.get("content-type") || "").includes("json");
				if (response.status !== 429 || json || attempt >= EDGE_REFUSAL_RESENDS) return response;
				await response.body?.cancel().catch(() => {});
				// A random pause, so phones that collided do not collide again.
				await new Promise((resolve) => setTimeout(resolve, 500 + Math.floor(Math.random() * 2000)));
			}
		} catch (error) {
			// fetch() fails with a TypeError when nothing answered ("Failed to fetch",
			// Safari's "Load failed"). Say what that means; it stays a TypeError, so
			// the sections still treat it as being offline.
			if (error instanceof TypeError) {
				throw Object.assign(new TypeError(ADMIN_UNREACHABLE_MESSAGE), {
					code: "local_network_unavailable",
					cause: error,
				});
			}
			throw error;
		} finally {
			bodyBytes.fill(0);
			signature.fill(0);
		}
	}

	/**
	 * The session to send a refused request with again. Requests sent together are
	 * refused together: one that hears late, after another has already refreshed, takes
	 * that session instead of refreshing (and so ending the new token) a second time.
	 * One that hears while a refresh is still under way joins it. That refresh is over
	 * only when its session has been set here: the page publishes the new session a
	 * moment after its own refresh ends (it decrypts it first), and a refusal heard in
	 * that moment would otherwise still see the old token and refresh again.
	 */
	let refreshUnderWay = null;
	function sessionAfterRefusal(used) {
		const current = getSession();
		if (current && current.accessToken !== used.accessToken) return Promise.resolve(current);
		if (!refreshUnderWay) {
			refreshUnderWay = (async () => {
				try {
					const next = await refreshConnection();
					// The callers validate it again; this only keeps a wrong answer from being set.
					validateAdminSession(next, deviceId);
					if (next && next.deviceId === deviceId) setSession(next);
					return next;
				} finally {
					// In the same turn as setSession, so nothing can hear a refusal in between.
					refreshUnderWay = null;
				}
			})();
		}
		return refreshUnderWay;
	}

	async function parseJsonResponse(response, expectedStatus = null) {
		const payload = await response.json().catch(() => ({}));
		if (!response.ok) throw adminRequestError(response.status, payload);
		if (expectedStatus !== null && response.status !== expectedStatus) {
			const error = new Error(`WordPress returned HTTP ${response.status} instead of HTTP ${expectedStatus}.`);
			error.status = response.status;
			error.code = "local_unexpected_success_status";
			throw error;
		}
		return withoutInvisibleMarks(payload);
	}

	async function request(method, path, { query = {}, body = null, timeoutMs = 0 } = {}, signal = undefined) {
		let session = getSession();
		if (!session || session.deviceId !== deviceId) {
			throw new Error("The administrator connection changed before the request could be sent.");
		}
		let response = await signedFetch(method, path, query, body, session, signal, timeoutMs);
		if (response.status === 401 && typeof refreshConnection === "function") {
			const next = await sessionAfterRefusal(session);
			// The refreshed session carries the same device-bound scopes, so
			// strict validation cannot fail for a legitimate rotation. Validate
			// before trusting it for the profile scope-expansion check.
			validateAdminSession(next, deviceId);
			if (!next || next.deviceId !== deviceId) {
				throw new Error("The administrator connection changed while it was refreshing.");
			}
			setSession(next);
			session = next;
			response = await signedFetch(method, path, query, body, session, signal, timeoutMs);
		}
		return parseJsonResponse(response);
	}

	async function requestBytes(path, { expectedRevision = null, expectedSize = null, timeoutMs = 0 } = {}) {
		const session = getSession();
		if (!session || session.deviceId !== deviceId) {
			throw new Error("The administrator connection changed before the request could be sent.");
		}
		const cleanRoute = String(path || "").replace(/^\/+/, "");
		let response = await signedFetch("GET", cleanRoute, {}, null, session, undefined, timeoutMs);
		if (response.status === 401 && typeof refreshConnection === "function") {
			const next = await sessionAfterRefusal(session);
			// See request(): strict validation cannot fail for a legitimate
			// rotation, and the result feeds the scope-expansion check.
			validateAdminSession(next, deviceId);
			if (!next || next.deviceId !== deviceId) {
				throw new Error("The administrator connection changed while it was refreshing.");
			}
			setSession(next);
			response = await signedFetch("GET", cleanRoute, {}, null, next, undefined, timeoutMs);
		}
		if (!response.ok) {
			const payload = await response.json().catch(() => ({}));
			throw adminRequestError(response.status, payload);
		}
		const mediaType = (response.headers.get("content-type") || "").split(";")[0].trim().toLowerCase();
		if (mediaType !== "image/jpeg") {
			throw new Error("The territory preview was not a JPEG image.");
		}
		const buffer = new Uint8Array(await response.arrayBuffer());
		try {
			if (buffer.length < 4 || buffer.length > MAX_TERRITORY_MAP_CARD_BYTES) {
				throw new Error("The territory preview size is invalid.");
			}
			if (expectedSize !== null && buffer.length !== expectedSize) {
				throw new Error("The territory preview does not match its saved size.");
			}
			if (
				buffer[0] !== 0xff || buffer[1] !== 0xd8 ||
				buffer[buffer.length - 2] !== 0xff || buffer[buffer.length - 1] !== 0xd9
			) {
				throw new Error("The territory preview is not a valid JPEG image.");
			}
			if (expectedRevision !== null) {
				const revision = await sha256Hex(buffer);
				if (revision !== expectedRevision) {
					throw new Error("The territory preview does not match its saved revision.");
				}
			}
			return buffer.slice();
		} finally {
			buffer.fill(0);
		}
	}

	/**
	 * Signed GET of a PDF (the month's report sheets). Returns the bytes and a safe file name,
	 * [fallbackName] when WordPress gave none. A task card keeps the name of the file it came from,
	 * also with spaces in it. [asStored] takes a congregation's own file as WordPress stored it, with
	 * any number of bytes after its end.
	 * The server serves the bytes only on the exact route, once, with no-store headers.
	 */
	async function requestPdf(path, { query = {}, fallbackName = "field-service-report.pdf", asStored = false } = {}) {
		const response = await signedDownload(path, query);
		const mediaType = (response.headers.get("content-type") || "").split(";")[0].trim().toLowerCase();
		if (mediaType !== "application/pdf") {
			throw new Error("The report was not a PDF document.");
		}
		const bytes = new Uint8Array(await response.arrayBuffer());
		const valid = asStored
			? bytes.length <= MAX_REPORT_PDF_BYTES && hasPdfMarks(bytes)
			: isPdfBytes(bytes, MAX_REPORT_PDF_BYTES);
		if (!valid) {
			bytes.fill(0);
			throw new Error(asStored ? "The file is not a valid PDF document." : "The report is not a valid PDF document.");
		}
		const disposition = response.headers.get("content-disposition") || "";
		const named = /filename="([A-Za-z0-9._ ,&'()+-]{1,180}\.pdf)"/i.exec(disposition);
		return { bytes, filename: named ? named[1] : fallbackName };
	}

	/** Signed GET of a notice's file, of the type and at most the size its notice says. */
	async function requestFile(path, { mimeType, byteSize }) {
		const response = await signedDownload(path);
		const mediaType = (response.headers.get("content-type") || "").split(";")[0].trim().toLowerCase();
		if (mediaType !== mimeType) throw new Error("WordPress sent a different kind of file.");
		const bytes = new Uint8Array(await response.arrayBuffer());
		if (bytes.length !== byteSize) {
			bytes.fill(0);
			throw new Error("The file did not arrive whole. Try again.");
		}
		return bytes;
	}

	async function signedDownload(path, query = {}) {
		const session = getSession();
		if (!session || session.deviceId !== deviceId) {
			throw new Error("The administrator connection changed before the request could be sent.");
		}
		const cleanRoute = String(path || "").replace(/^\/+/, "");
		let response = await signedFetch("GET", cleanRoute, query, null, session);
		if (response.status === 401 && typeof refreshConnection === "function") {
			const next = await sessionAfterRefusal(session);
			validateAdminSession(next, deviceId);
			if (!next || next.deviceId !== deviceId) {
				throw new Error("The administrator connection changed while it was refreshing.");
			}
			setSession(next);
			response = await signedFetch("GET", cleanRoute, query, null, next);
		}
		if (!response.ok) {
			const payload = await response.json().catch(() => ({}));
			throw adminRequestError(response.status, payload);
		}
		return response;
	}

	return Object.freeze({ request, requestBytes, requestFile, requestPdf });
}

/* ------------------------------------------------------------------ */
/* Tab derivation from validated scopes.                               */
/* ------------------------------------------------------------------ */

const OPS_TAB_LABELS = Object.freeze({ "field-service": "Field service", "talk-details": "Public talks" });

export function opsTabLabel(name) {
	return OPS_TAB_LABELS[name] ?? wireLabel(name).replace(/^Ops /, "");
}

export const MAX_DIRECT_NAV_TABS = 5;

/**
 * The tabs a device's scopes allow. A territory servant (WordPress says so in
 * GET territory-servant, which needs no territory scope) also gets Maps. The Overview is there
 * for every administrator device that reads the schedule, linked to a publisher or not.
 */
export function tabsForScopes(scopes, opsSections = [], {
	territoryServant = false,
	publisherRequests = false,
	fieldServiceMeetings = false,
	shepherding = false,
	shepherdingLabel = "Shepherding",
	specialEvents = false,
	connectPhones = false,
	publicWitnessing = false,
	maintenance = false,
} = {}) {
	const list = Array.isArray(scopes) ? scopes : [];
	const tabs = [];
	if (list.includes("assignments:self") || list.includes("schedule:read")) tabs.push({ id: "overview", label: "Overview" });
	if (list.includes("schedule:read")) tabs.push({ id: "schedule", label: "Schedule" });
	if (list.includes("territories:cards:read") || territoryServant === true) tabs.push({ id: "territory", label: "Maps" });
	if (publisherRequests === true && list.includes("schedule:read")) tabs.push({ id: "requests", label: "Requests" });
	if (list.includes("schedule:read") || list.includes("session:self")) {
		tabs.push({ id: "messages", label: "Notice board" });
		tabs.push({ id: "hall", label: "Hall cleaning" });
	}
	for (const name of opsSections || []) {
		if (typeof name !== "string" || name === "") continue;
		tabs.push({ id: `ops:${name}`, label: opsTabLabel(name), ops: name });
	}
	if (fieldServiceMeetings === true && list.includes("field-service:read") && list.includes("field-service:write")) {
		tabs.push({ id: "field-service-meetings", label: "Field service meetings" });
	}
	if (shepherding === true && (list.includes("schedule:read") || list.includes("session:self"))) {
		tabs.push({ id: "shepherding", label: shepherdingLabel || "Shepherding" });
	}
	// The person's own shifts, like their Overview: only for a device linked to a publisher.
	if (publicWitnessing === true && list.includes("assignments:self")) {
		tabs.push({ id: "public-witnessing", label: "Public witnessing" });
	}
	if (maintenance === true && (list.includes("assignments:self") || list.includes("schedule:read"))) {
		tabs.push({ id: "maintenance", label: "Maintenance" });
	}
	if (specialEvents === true && list.includes("schedule:read")) {
		tabs.push({ id: "special-events", label: "Special events" });
	}
	if (connectPhones === true && (list.includes("schedule:read") || list.includes("session:self"))) {
		tabs.push({ id: "connect", label: "Connect phones" });
	}
	if (tabs.length > 0) tabs.push({ id: "settings", label: "Settings" });
	return tabs;
}

/**
 * The bottom bar, at most five slots, the same as on Android: Overview, Schedule, Service,
 * Maps, People and More. More is always there and holds every section without a slot of its
 * own. When that would make six, Service gives way and Field service becomes a row in More.
 */
export function groupedAdminNavSlots(tabs) {
	const list = Array.isArray(tabs) ? tabs : [];
	if (list.length === 0) return [];
	const take = (...ids) => ids.map((id) => list.find((tab) => tab.id === id)).filter(Boolean);
	const slots = [
		{ id: "slot:overview", label: "Overview", icon: "overview", tabs: take("overview") },
		{ id: "slot:schedule", label: "Schedule", icon: "schedule", tabs: take("schedule") },
		{ id: "slot:service", label: "Service", icon: "ops:field-service", tabs: take("ops:field-service") },
		{ id: "slot:territory", label: "Maps", icon: "territory", tabs: take("territory") },
	].filter((slot) => slot.tabs.length > 0);
	const people = take("ops:directory", "ops:families", "ops:emergency");
	if (people.length === 1) {
		const name = people[0].id === "ops:emergency" ? "emergency" : (people[0].id === "ops:families" ? "families" : "directory");
		slots.push({ id: `slot:${name}`, label: people[0].label, icon: name, tabs: people });
	} else if (people.length > 1) {
		slots.push({ id: "slot:people", label: "People", icon: "people", tabs: people });
	}
	const direct = slots.length < MAX_DIRECT_NAV_TABS ? slots : slots.filter((slot) => slot.id !== "slot:service");
	const placed = new Set(direct.flatMap((slot) => slot.tabs));
	return [...direct, { id: "slot:more", label: "More", icon: "more", tabs: list.filter((tab) => !placed.has(tab)) }];
}

/**
 * Push a screen transition onto the ordered screen trail. Keeps prior steps when opening
 * from the screen the trail currently leads to; starts anew from More (from = null) or
 * from a screen reached directly.
 *
 * @param {Array<{ screen: string, from: string | null, controlKey: string | null }>} trail
 * @param {string} screen
 * @param {string | null} [from]
 * @param {string | null} [controlKey]
 * @returns {Array<{ screen: string, from: string | null, controlKey: string | null }>}
 */
export function pushScreenTrail(trail, screen, from = null, controlKey = null) {
	if (!screen || (from !== null && from === screen)) return [];
	const steps = Array.isArray(trail) ? trail : [];
	const leadsToFrom = from !== null && steps.length > 0 && steps[steps.length - 1]?.screen === from;
	const before = leadsToFrom ? steps : [];
	return [...before, { screen, from, controlKey: controlKey ?? null }];
}

/**
 * Remove the latest step from the ordered screen trail.
 *
 * @param {Array<{ screen: string, from: string | null, controlKey: string | null }>} trail
 * @returns {Array<{ screen: string, from: string | null, controlKey: string | null }>}
 */
export function popScreenTrail(trail) {
	return Array.isArray(trail) && trail.length > 0 ? trail.slice(0, -1) : [];
}

/**
 * The trail step whose screen opened [screen], if that opener tab is still available.
 *
 * @param {Array<{ screen: string, from: string | null, controlKey: string | null }>} trail
 * @param {string | null} screen
 * @param {Array<{ id: string }>} tabs
 * @returns {{ screen: string, from: string, controlKey: string | null } | null}
 */
export function screenTrailOpenerStep(trail, screen, tabs) {
	if (!Array.isArray(trail) || trail.length === 0 || !screen) return null;
	const last = trail[trail.length - 1];
	if (!last || last.screen !== screen || last.from === null || last.from === screen) return null;
	const list = Array.isArray(tabs) ? tabs : [];
	return list.some((tab) => tab.id === last.from) ? last : null;
}

/**
 * Whether More opened [screen] and still hosts it (a scope refresh can promote a tab into the bar).
 *
 * @param {Array<{ screen: string, from: string | null, controlKey: string | null }>} trail
 * @param {string | null} screen
 * @param {Array<{ id: string }>} tabs
 * @returns {boolean}
 */
export function screenTrailFromMore(trail, screen, tabs) {
	if (!Array.isArray(trail) || trail.length === 0 || !screen) return false;
	const last = trail[trail.length - 1];
	if (!last || last.screen !== screen || last.from !== null) return false;
	const moreTabs = groupedAdminNavSlots(tabs).find((slot) => slot.id === "slot:more")?.tabs || [];
	return moreTabs.some((tab) => tab.id === screen);
}

// Inbox notices that a request waits for an answer.
const REQUEST_NOTICE_KINDS = new Set(["publisher_request", "territory_request", "notice_proposal", "emergency_info_request", "maintenance_helper_request"]);
// Inbox notices about a notice an elder wrote: that it waits, and the answer to it.
const NOTICE_BOARD_KINDS = new Set(["notice_proposal", "notice_approved", "notice_declined"]);
const SERVANT_WRITE_PATH = /^territory-servant\/(?:cards\/[^/]+\/(?:issue|return)|requests\/[^/]+\/(?:approve|decline))$/;
// 409 answers from the territory servant routes whose message says what is in the way.
const SERVANT_CONFLICT_CODES = new Set(["slot_conflict", "request_group_mismatch", "request_not_open", "territory_not_issued"]);

/**
 * A refusal's code as the contracts name it. The plugin's REST routes send its codes with a
 * clm_ prefix (clm_territory_servant_required); the contracts leave it out, so codes are
 * compared without it. Empty when there is none.
 *
 * @param {unknown} error A refusal from client.request.
 * @returns {string}
 */
function serverErrorCode(error) {
	const code = error && typeof error === "object" ? error.code : undefined;
	return typeof code === "string" ? code.replace(/^clm_/, "") : "";
}

/* ------------------------------------------------------------------ */
/* Connect: links and iPhone/iPad codes (combined since plugin 0.1.230). */
/* ------------------------------------------------------------------ */

/** The one action that makes a link or code, once WordPress decides the kind from the person. */
export const CONNECT_SOMEONE = "Connect someone";

/** On this device's own card, and when WordPress refuses to disconnect it from the list. */
const THIS_DEVICE_TEXT = "This is the device you’re using. To disconnect it, use Settings → Disconnect this device.";

/** The device step's choices, in this order: a link for Android first, then a code, as on Android. */
export const CONNECT_DEVICE_CHOICES = Object.freeze([
	Object.freeze({ clientType: "android", label: "Android phone" }),
	Object.freeze({ clientType: "web", label: "iPhone or iPad" }),
]);

/** What the device step's choices are about. */
export const CONNECT_DEVICE_HEADING = "Their device";

/**
 * Why this web app can't connect an administrator, as WordPress says it beside such a person: an
 * administrator's code or link needs a hardware-backed key, so it is never made here.
 */
export const CONNECT_ADMINISTRATOR_FROM_WEB =
	"An administrator’s code or link is made on an Android administrator phone or on the Mobile App page in WordPress.";

/** When WordPress gave no reason for someone this web app may not connect. */
export const CONNECT_PERSON_UNAVAILABLE = "WordPress doesn’t allow it from this web app.";

/** As the Android app and WordPress say beside their codes: an older iPhone or iPad can't use one. */
export const WEB_CODE_IOS_NOTE = "The web app needs iOS or iPadOS 16.4 or newer.";

/** How the person connects with a code, as WordPress's participant web app dialog and Android say it. */
export const WEB_CODE_STEPS = Object.freeze([
	"On their iPhone or iPad, open the address in Safari.",
	"Tap Share, then Add to Home Screen.",
	"Open Cong. Assistant from the Home Screen and enter the code. Or copy the message, press and hold in the code box and tap Paste.",
]);

export const WEB_CODES_UNAVAILABLE_MESSAGE =
	"This site isn’t set up for the iPhone and iPad web app, so no code was made. " +
	"In WordPress, the site needs HTTPS and a permalink setting other than Plain.";

export const CONNECT_LINKS_UNAVAILABLE_MESSAGE =
	"This site isn’t set up for connect links, so no link was made. " +
	"In WordPress, the site needs HTTPS and a permalink setting other than Plain.";

export const CONNECT_FORBIDDEN_MESSAGE =
	"Only the Coordinator or the Secretary can make connect links and codes, for publishers their account looks after.";

export const CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE =
	"Nothing was made. Only the Coordinator can connect another administrator’s app.";

export const CONNECT_RATE_LIMITED_MESSAGE =
	"Nothing new was made. If you have 50 links and codes waiting to be used, revoke some you no longer need. " +
	"Otherwise wait a few minutes, then try again.";

export const CONNECT_LIST_OUTDATED_MESSAGE =
	"WordPress was updated since this page opened, so nothing was made. Close the web app completely and open it again, then try again.";

export const CONNECT_PERSON_GONE_MESSAGE =
	"That publisher is no longer listed as active, so nothing was made. Refresh the list, then try again.";

/**
 * "link" or "code", as cards, warnings and notices name a connect link or a web app code, and
 * "administrator link" or "administrator code" for an administrator's. A row from a plugin before
 * 0.1.230 says neither, and is a publisher's link.
 *
 * @param {string|undefined} clientType "android", "web", or anything else.
 * @param {string|undefined} kind "publisher", "administrator", or anything else.
 * @returns {string}
 */
export function connectNoun(clientType, kind) {
	const noun = clientType === "web" ? "code" : "link";
	return kind === "administrator" ? `administrator ${noun}` : noun;
}

/**
 * What a listed link or code is, as its card says (as on Android): "Connect link",
 * "Connection code", or "Administrator Android link (Secretary)". An administrator's link works
 * only on an Android phone; a publisher's also in the web app. Null when neither is known.
 *
 * @param {{clientType?: string, kind?: string, roleLabel?: string|null}} link A listed row.
 * @returns {string|null}
 */
export function connectLinkKindLabel(link) {
	const administrator = link.kind === "administrator";
	const linkLabel = administrator ? "Android link" : "Connect link";
	const device = link.clientType === "web" ? "Connection code" : link.clientType === "other" ? null : linkLabel;
	if (!administrator) return device;
	const role = typeof link.roleLabel === "string" && link.roleLabel.trim() !== "" ? ` (${link.roleLabel.trim()})` : "";
	return `${["Administrator", device].filter(Boolean).join(" ")}${role}`;
}

/**
 * Why WordPress made no link or code, in plain words, for the refusals the Connect section
 * explains; null for the others, which keep WordPress's own words. The same route makes both, so
 * most refusals read the same.
 *
 * @param {unknown} error A refusal from client.request.
 * @returns {string|null}
 */
export function connectCreateFailureMessage(error) {
	if (!error || typeof error !== "object") return null;
	const status = error.status;
	const code = serverErrorCode(error);
	if (status === 409 && code === "participant_web_configuration_required") return WEB_CODES_UNAVAILABLE_MESSAGE;
	if (status === 409 && code === "mobile_connection_configuration_required") return CONNECT_LINKS_UNAVAILABLE_MESSAGE;
	if (status === 403 && code === "connect_administrator_forbidden") return CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE;
	if (status === 403 && code === "forbidden") {
		// WordPress says why: the person is an administrator, whose code or link this web app may
		// never make, or this account may no longer make links at all.
		const said = typeof error.serverMessage === "string" ? error.serverMessage.trim() : "";
		return `Nothing was made. ${said || CONNECT_FORBIDDEN_MESSAGE}`;
	}
	if (status === 426) {
		return code === "administrator_needs_new_app"
			? CONNECT_LIST_OUTDATED_MESSAGE
			: "This web app is out of date. Close it completely and reopen it, then try again.";
	}
	if (status === 429) return CONNECT_RATE_LIMITED_MESSAGE;
	if (status === 404 && code === "not_found") return CONNECT_PERSON_GONE_MESSAGE;
	return null;
}

/**
 * The scopes, any one of which a write needs before it is sent: the swaps and
 * territory writes (saveSwapMutation), and the Schedule's Undo, Change history
 * restore, hospitality and Mark handled, the Overview's away dates and
 * notices, a person's own pioneer hours and auxiliary pioneer application, and
 * the answer to one under Requests (scopeAllowsWrite). Null for any other route:
 * nothing checks it here.
 * The territory servant routes take the scopes every device has (schedule:read
 * or session:self); WordPress checks the servant tick itself on every request.
 */
export function requiredScopeForPath(path) {
	const clean = String(path || "").replace(/^\/+/, "");
	if (clean === "assignment-slots" || /^weeks\/[^/]+\/revisions\/[^/]+\/restore$/.test(clean)) return ["schedule:swap"];
	if (clean === "service-schedule/assignment-slots" || /^service-schedule\/revisions\/[^/]+\/restore$/.test(clean)) return ["service-schedule:swap"];
	if (clean === "support-roster/assignment-slots" || /^support-roster\/revisions\/[^/]+\/restore$/.test(clean)) return ["support-roster:swap"];
	if (clean.startsWith("public-talks/") && clean.endsWith("/assignment-slot")) return ["public-talks:swap"];
	if (clean === "public-talks/conductor") return ["public-talks:swap"];
	// Each schedule takes its own of these, which openPublishSheet asks for.
	if (clean === DRAFT_PUBLISH_PATH) return Object.values(DRAFT_PUBLISH_SCOPES);
	if (/^assignment-notices\/[^/]+\/handled$/.test(clean)) return ["schedule:read"];
	// Answering an application for auxiliary pioneer service; WordPress checks the account's role itself.
	if (/^auxiliary-pioneer\/applications\/[^/]+\/(approve|decline)$/.test(clean)) return ["schedule:read"];
	if (/^public-talks\/[^/]+\/hospitality$/.test(clean)
		|| /^away-dates(?:\/remove)?$/.test(clean)
		|| /^assignment-notices(?:\/[^/]+\/withdraw)?$/.test(clean)
		// A person's own pioneer hours and application for auxiliary pioneer service.
		|| /^pioneer-hours\/\d{4}-\d{2}-\d{2}$/.test(clean)
		|| /^pioneer-hours\/goal\/\d{4}-\d{2}$/.test(clean)
		|| /^auxiliary-pioneer(?:\/[^/]+\/withdraw)?$/.test(clean)) {
		return ["assignments:self"];
	}
	if (clean === "territory-requests") return ["territories:request"];
	if (/^territory-cards\/[^/]+\/complete$/.test(clean)) return ["territories:complete"];
	if (/^territory-requests\/[^/]+\/(approve|decline)$/.test(clean)) return ["territories:manage"];
	if (SERVANT_WRITE_PATH.test(clean)) return ["schedule:read", "session:self"];
	return null;
}

/** "Service year 2030": the year only, as WordPress sets the month a service year starts. */
/**
 * The only query a person's own Pioneer hours or application form may send: GET
 * pioneer-hours takes serviceYear (four digits) and, only from a section opened for an
 * auxiliary pioneer (GET me's pioneerHoursAuxiliary), auxiliary with exactly "1", or only
 * from one opened for a special pioneer or field missionary (pioneerHoursTotals), totals
 * with exactly "1". Every other request of the two sections takes none.
 */
export function ownSectionQueryAllowed(name, method, path, query, auxiliary = false, totals = false) {
	if (query === undefined || query === null) return true;
	if (typeof query !== "object" || Array.isArray(query)) return false;
	const keys = Object.keys(query);
	if (keys.length === 0) return true;
	if (name !== "pioneer-hours" || method !== "GET" || String(path || "").replace(/^\/+/, "") !== "pioneer-hours") return false;
	return keys.every((key) => (key === "serviceYear" && typeof query[key] === "string" && /^\d{4}$/.test(query[key]))
		|| (key === "auxiliary" && auxiliary === true && query[key] === "1")
		|| (key === "totals" && totals === true && query[key] === "1"));
}

function serviceYearText(year) {
	return `Service year ${year}`;
}

/* ------------------------------------------------------------------ */
/* Response parsing (fail closed, Android parity caps).                */
/* ------------------------------------------------------------------ */

function reqString(value, field, maximum = 500) {
	return boundedText(value, field, maximum);
}

function optString(value, field, maximum = 500) {
	if (value === null || value === undefined) return null;
	return boundedText(value, field, maximum);
}

/**
 * Who offered to host a visiting speaker, for a device that manages public talks:
 * only such devices get the hostName key, null until someone offers. Publishers'
 * devices never learn who, so they show nothing here.
 */
export function talkHospitalityHost(hospitality) {
	if (!hospitality || typeof hospitality !== "object" || Array.isArray(hospitality)
		|| !Object.prototype.hasOwnProperty.call(hospitality, "hostName")) {
		return { hostShown: false, hostName: null };
	}
	const name = looseText(hospitality.hostName, "hospitality host", 201).trim();
	return { hostShown: true, hostName: hospitality.arranged === true ? (name || "Someone") : null };
}

/**
 * The groups whose publishers may offer hospitality (since plugin 0.1.192), as
 * {id, label} in display order; empty when anyone may, or from an older plugin.
 *
 * @param {unknown} hospitality The talk's hospitality as WordPress sent it.
 * @returns {ReadonlyArray<{id:number, label:string}>}
 */
export function talkHospitalityGroups(hospitality) {
	const groups = hospitality && typeof hospitality === "object" && !Array.isArray(hospitality) ? hospitality.groups : undefined;
	if (groups === undefined) return Object.freeze([]);
	if (!Array.isArray(groups) || groups.length > 200) {
		throw new Error("Invalid administrator response hospitality groups.");
	}
	return Object.freeze(groups.map((group) => {
		if (!group || typeof group !== "object" || !Number.isInteger(group.id) || group.id < 1) {
			throw new Error("Invalid administrator response hospitality groups.");
		}
		// Up to 120 characters, counted as WordPress counts them (an emoji is one).
		const label = group.label;
		if (typeof label !== "string" || label.length === 0 || Array.from(label).length > 120 || CONTROL_PATTERN.test(label)) {
			throw new Error("Invalid administrator response hospitality group.");
		}
		return Object.freeze({ id: group.id, label });
	}));
}

/**
 * What a talk's card says about hospitality on a device that manages public talks: who
 * offered, or, for a visiting talk still to come, that no one has (as Android does), and
 * which groups may when only some can. A talk already given needs no host. Null when there
 * is nothing to say.
 *
 * @param {{hostShown:boolean, hostName:(string|null), hospitalityGroups?:ReadonlyArray<{label:string}>, isLocal:boolean, status:string, date:string}} talk Parsed talk.
 * @param {string|null|undefined} today The congregation's date (YYYY-MM-DD), when the schedule says.
 * @returns {string|null}
 */
export function talkHospitalityLine(talk, today) {
	if (!talk.hostShown || talk.isLocal || talk.status === "cancelled") return null;
	if (talk.hostName) return `Hospitality is arranged: ${talk.hostName}.`;
	if (talk.weekendCancelled || talk.displacedByVisit || (today && talk.date < today)) return null;
	const groups = Array.isArray(talk.hospitalityGroups) ? talk.hospitalityGroups : [];
	return groups.length ? `No hospitality offer yet. ${hospitalityGroupsText(groups)}` : "No hospitality offer yet.";
}

function looseText(value, field, maximum = 500) {
	if (value === null || value === undefined) return "";
	if (typeof value !== "string" || value.length > maximum || CONTROL_PATTERN.test(value)) {
		throw new Error(`Invalid administrator response ${field}.`);
	}
	return value;
}

/** looseText for a text WordPress keeps the line breaks of: "\n" is allowed, every other control character is not. */
function looseMultilineText(value, field, maximum) {
	looseText(typeof value === "string" ? value.replaceAll("\n", " ") : value, field, maximum);
	return value ?? "";
}

function reqBool(value, field) {
	if (typeof value !== "boolean") throw new Error(`Invalid administrator response ${field}.`);
	return value;
}

function optBool(value, fallback = false) {
	return typeof value === "boolean" ? value : fallback;
}

function reqInt(value, field) {
	if (typeof value !== "number" || !Number.isSafeInteger(value)) {
		throw new Error(`Invalid administrator response ${field}.`);
	}
	return value;
}

function expectedOverviewBucket(date, today, weekEnd) {
	if (date < today) return "past";
	if (date === today) return "today";
	if (date <= weekEnd) return "thisWeek";
	return "upcoming";
}

export function parseAdminOverview(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The assignments response is invalid.");
	}
	const overview = response.overview;
	if (!overview || typeof overview !== "object" || Array.isArray(overview)) {
		throw new Error("This WordPress plugin does not provide the assignment overview yet.");
	}
	if (overview.contractVersion !== 1) {
		throw new Error("This assignment overview version is not supported.");
	}
	const from = reqString(overview.from, "range start", 10);
	const to = reqString(overview.to, "range end", 10);
	const today = reqString(overview.today, "today date", 10);
	const weekStart = reqString(overview.weekStart, "week start", 10);
	const weekEnd = reqString(overview.weekEnd, "week end", 10);
	if (![from, to, today, weekStart, weekEnd].every(isValidIsoDate) || from > to) {
		throw new Error("The assignment overview date range is invalid.");
	}
	if (response.from !== from || response.to !== to || today < weekStart || today > weekEnd) {
		throw new Error("The assignment overview dates are inconsistent.");
	}
	const revision = reqString(overview.revision, "revision", 64);
	if (!HEX64_PATTERN.test(revision)) throw new Error("The assignment overview revision is invalid.");
	if (!Array.isArray(overview.items) || overview.items.length > MAX_OVERVIEW_ITEMS) {
		throw new Error("The assignment overview is too large.");
	}
	const seen = new Set();
	const items = overview.items.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid assignment overview item.");
		}
		const id = reqString(raw.id, "ID", 256);
		const occurrenceDate = reqString(raw.occurrenceDate, "date", 10);
		if (!isValidIsoDate(occurrenceDate) || occurrenceDate < from || occurrenceDate > to) {
			throw new Error("Invalid assignment overview date.");
		}
		const type = reqString(raw.type, "type", 40);
		const status = reqString(raw.status, "status", 32);
		const bucket = reqString(raw.bucket, "bucket", 20);
		if (!OVERVIEW_TYPES.has(type) || !OVERVIEW_STATUSES.has(status) || !OVERVIEW_BUCKETS.has(bucket)) {
			throw new Error("Unsupported assignment overview value.");
		}
		if (bucket !== expectedOverviewBucket(occurrenceDate, today, weekEnd)) {
			throw new Error("Assignment overview bucket does not match its date.");
		}
		const itemRevision = reqString(raw.revision, "revision", 64);
		if (!HEX64_PATTERN.test(itemRevision)) throw new Error("Invalid assignment overview revision.");
		if (typeof raw.rescheduled !== "boolean" || typeof raw.circuitVisit !== "boolean") {
			throw new Error("Invalid assignment overview event state.");
		}
		if (seen.has(id)) throw new Error("The assignment overview contains a duplicate.");
		seen.add(id);
		return Object.freeze({
			id,
			occurrenceDate,
			type,
			title: reqString(raw.title, "title", 500),
			role: reqString(raw.role, "role", 64),
			roleLabel: reqString(raw.roleLabel, "role label", 500),
			status,
			contextLabel: raw.contextLabel === null ? null : reqString(raw.contextLabel, "context", 500),
			previousDate: raw.previousDate === null ? null : reqString(raw.previousDate, "previous date", 10),
			rescheduled: raw.rescheduled,
			circuitVisit: raw.circuitVisit,
			bucket,
			revision: itemRevision,
			// What the student works on; extra, so one that can't be read is left out.
			studyPoint: typeof raw.studyPoint === "string" && raw.studyPoint.trim().length <= 120 ? raw.studyPoint.trim() : "",
		});
	});
	const active = items.filter((item) => item.status === "active");
	return Object.freeze({
		contractVersion: 1,
		timezone: optString(overview.timezone, "timezone", 100) || "UTC",
		from,
		to,
		today,
		counts: Object.freeze({
			today: active.filter((item) => item.bucket === "today").length,
			thisWeek: active.filter((item) => item.bucket === "today" || item.bucket === "thisWeek").length,
			upcoming: active.filter((item) => item.bucket === "upcoming").length,
		}),
		items: Object.freeze(items),
	});
}

function parseStudentSlips(raw) {
	if (!Array.isArray(raw)) return Object.freeze([]);
	const slips = [];
	for (const item of raw) {
		if (!item || typeof item !== "object" || Array.isArray(item)) continue;
		const weekId = typeof item.weekId === "string" && ID_PATTERN.test(item.weekId) ? item.weekId : "";
		const partId = typeof item.partId === "string" && ID_PATTERN.test(item.partId) ? item.partId : "";
		const classroom = typeof item.classroom === "string" && ["main", "aux_1", "aux_2"].includes(item.classroom)
			? item.classroom
			: "";
		const month = Number.isInteger(item.month) && item.month >= 1 && item.month <= 12 ? item.month : 0;
		const year = Number.isInteger(item.year) && item.year >= 2000 && item.year <= 2200 ? item.year : 0;
		const message = typeof item.message === "string" ? item.message.trim() : "";
		if (!weekId || !partId || !classroom || !month || !year || !message) continue;
		slips.push(Object.freeze({
			weekId,
			partId,
			partNumber: Number.isInteger(item.partNumber) && item.partNumber >= 0 ? item.partNumber : 0,
			title: typeof item.title === "string" ? item.title.slice(0, 200) : "",
			classroom,
			classroomLabel: typeof item.classroomLabel === "string" ? item.classroomLabel.slice(0, 64) : "",
			studentName: typeof item.studentName === "string" ? item.studentName.slice(0, 200) : "________",
			assistantName: typeof item.assistantName === "string" ? item.assistantName.slice(0, 200) : null,
			month,
			year,
			message: message.slice(0, 4000),
			fingerprint: typeof item.fingerprint === "string" && /^[0-9a-f]{1,64}$/.test(item.fingerprint) ? item.fingerprint : null,
		}));
	}
	return Object.freeze(slips);
}

function parsePartAssignment(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid schedule assignment.");
	}
	const id = reqString(raw.id, "assignment ID", 64);
	if (!ID_PATTERN.test(id)) throw new Error("Invalid schedule assignment.");
	return Object.freeze({
		id,
		role: reqString(raw.role, "assignment role", 64),
		participantId: reqString(raw.participantId, "assignment participant", 64),
		displayName: reqString(raw.displayName, "assignment name", 500),
		// Waits to be published; only whoever plans a schedule gets it.
		draft: KNOWS_DRAFTS && raw.draft === true,
	});
}

function parseAssignmentSlot(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid schedule slot.");
	}
	const role = reqString(raw.role, "slot role", 64);
	const assignment = raw.assignment === null || raw.assignment === undefined
		? null
		: parsePartAssignment(raw.assignment);
	return Object.freeze({
		role,
		classroom: optString(raw.classroom, "slot classroom", 32) || "main",
		assignment,
		canChange: reqBool(raw.canChange, "slot change policy"),
		canClear: reqBool(raw.canClear, "slot clear policy"),
		actionReasonCode: optString(raw.actionReasonCode, "slot reason code", 64),
		actionReason: optString(raw.actionReason, "slot reason", 500),
	});
}

export function parseAdminSchedule(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The schedule response is invalid.");
	}
	const contractVersion = reqInt(response.contractVersion, "schedule contract");
	if (!Array.isArray(response.weeks) || response.weeks.length > 1000) {
		throw new Error("The schedule response is invalid.");
	}
	let slotCount = 0;
	const weeks = response.weeks.map((week) => {
		if (!week || typeof week !== "object" || Array.isArray(week)) {
			throw new Error("Invalid schedule week.");
		}
		const id = reqString(week.id, "week ID", 64);
		const meetingDate = reqString(week.meetingDate, "meeting date", 10);
		if (!isValidIsoDate(meetingDate)) throw new Error("Invalid schedule week date.");
		if (!Array.isArray(week.parts)) throw new Error("Invalid schedule week.");
		const parts = week.parts.map((part) => {
			if (!part || typeof part !== "object" || Array.isArray(part)) {
				throw new Error("Invalid schedule part.");
			}
			const slots = Array.isArray(part.assignmentSlots)
				? part.assignmentSlots.map(parseAssignmentSlot)
				: [];
			slotCount += slots.length;
			if (slotCount > 5000) throw new Error("The schedule response is too large.");
			return Object.freeze({
				id: reqString(part.id, "part ID", 64),
				section: looseText(part.section, "part section", 200),
				partNumber: typeof part.partNumber === "number" ? part.partNumber : 0,
				title: looseText(part.title, "part title", 500),
				duration: typeof part.duration === "number" ? part.duration : null,
				songNumber: typeof part.songNumber === "number" ? part.songNumber : null,
				startTimeOverride: optString(part.startTimeOverride, "part start time", 16),
				// Empty when neither the visit nor Settings has the circuit overseer's name.
				externalSpeakerName: optString(part.externalSpeakerName || null, "visiting speaker", 190),
				circuitVisitRole: optString(part.circuitVisitRole, "circuit role", 64),
				// Given to someone outside the programme's own roles: not a part to fill.
				delegated: part.delegated === true,
				assignments: Array.isArray(part.assignments)
					? Object.freeze(part.assignments.map(parsePartAssignment))
					: Object.freeze([]),
				assignmentSlots: Object.freeze(slots),
			});
		});
		const supportAssignments = Array.isArray(week.supportAssignments)
			? week.supportAssignments.map((row) => {
				if (!row || typeof row !== "object" || Array.isArray(row)) {
					throw new Error("Invalid support assignment.");
				}
				return Object.freeze({
					id: reqString(row.id, "support ID", 64),
					role: reqString(row.role, "support role", 64),
					participantId: reqString(row.participantId, "support participant", 64),
					displayName: reqString(row.displayName, "support name", 500),
					roleLabel: looseText(row.roleLabel, "support role label", 200) || String(row.role || ""),
					meetingScope: looseText(row.meetingScope, "support scope", 32) || "both",
					// A role disabled or removed in WordPress's settings takes no new name; its holder can be cleared.
					roleEnabled: row.roleEnabled !== false,
					draft: KNOWS_DRAFTS && row.draft === true,
				});
			})
			: [];
		return Object.freeze({
			id,
			// weekDate is the stored week label (week_date varchar(100)), not an
			// ISO date: the workbook import stores labels such as "NOVEMBER 12".
			weekDate: optString(week.weekDate, "week date", 100) || meetingDate,
			bibleReading: looseText(week.bibleReading, "Bible reading", 500),
			meetingDate,
			weekendDate: optString(week.weekendDate, "weekend date", 10) || optString(week.sundayDate, "weekend date", 10) || meetingDate,
			nominalMeetingDate: optString(week.nominalMeetingDate, "nominal date", 10) || meetingDate,
			// The month its midweek meeting and support team are published with.
			scheduleMonth: optString(week.scheduleMonth, "schedule month", 7) || mondayOf(meetingDate).slice(0, 7),
			// Both meetings, and since schema 1.0.85 each of them.
			cancelled: optBool(week.cancelled, false),
			midweekCancelled: optBool(week.cancelled, false) || optBool(week.midweekCancelled, false),
			weekendCancelled: optBool(week.cancelled, false) || optBool(week.weekendCancelled, false),
			circuitVisit: optBool(week.circuitVisit, false),
			rescheduled: optBool(week.rescheduled, false),
			readOnly: optBool(week.readOnly, false),
			archived: optBool(week.archived, false),
			canEdit: optBool(week.canEdit, false),
			canClear: optBool(week.canClear, false),
			actionReasonCode: optString(week.actionReasonCode, "week reason code", 64),
			actionReason: optString(week.actionReason, "week reason", 500),
			parts: Object.freeze(parts),
			supportAssignments: Object.freeze(supportAssignments),
			supportCopy: parseSupportCopy(week.supportCopy),
			studentSlips: parseStudentSlips(week.studentSlips),
			supportPolicy: parseSupportPolicy(week),
		});
	});
	const serviceAssignments = Array.isArray(response.serviceAssignments)
		? response.serviceAssignments.map((row) => {
			if (!row || typeof row !== "object" || Array.isArray(row)) {
				throw new Error("Invalid service assignment.");
			}
			return Object.freeze({
				id: reqString(row.id, "service ID", 64),
				kind: reqString(row.kind, "service kind", 64),
				date: reqString(row.date, "service date", 10),
				groupId: reqInt(row.groupId, "service group"),
				groupLabel: looseText(row.groupLabel, "service group label", 200),
				participantId: looseText(row.participantId, "service participant", 64) || null,
				participantName: looseText(row.participantName, "service name", 500) || null,
				draft: KNOWS_DRAFTS && row.draft === true,
				version: reqInt(row.version, "service version"),
				canEdit: optBool(row.canEdit, false),
				canClear: optBool(row.canClear, false),
				needsReview: optBool(row.needsReview, false),
				kindLabel: looseText(row.kindLabel, "service kind label", 200) || String(row.kind || ""),
				kindEnabled: optBool(row.kindEnabled, true),
				ownerArchived: optBool(row.ownerArchived, false),
				readOnly: optBool(row.readOnly, false),
				actionReasonCode: optString(row.actionReasonCode, "service reason code", 64),
				actionReason: optString(row.actionReason, "service reason", 500),
				expectedToken: optString(row.expectedToken, "service token", 64),
			});
		})
		: [];
	const publicTalks = Array.isArray(response.publicTalks)
		? response.publicTalks.map((raw) => {
			if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
				throw new Error("Invalid public talk.");
			}
			// A livestream from the branch office (since plugin 0.1.337), without what it says as a talk to
			// apps that do not know it. A page that still holds an older ./core shows it as that talk.
			const livestream = newerCoreFunction("parseTalkLivestream")?.(raw.livestream) ?? null;
			const talk = newerCoreFunction("talkRowWithoutLegacyWords")?.(raw, livestream) ?? raw;
			const parseHospitality = newerCoreFunction("parsePublicTalkHospitality");
			let hospitality = null;
			if (parseHospitality && talk.hospitality !== undefined && talk.hospitality !== null) {
				try {
					hospitality = parseHospitality(talk.hospitality);
				} catch {
					hospitality = null;
				}
			}
			return Object.freeze({
				id: reqString(talk.id, "talk ID", 64),
				date: reqString(talk.date, "talk date", 10),
				talkNumber: typeof talk.talkNumber === "number" ? talk.talkNumber : null,
				title: looseText(talk.title, "talk title", 500),
				speakerName: looseText(talk.speakerName, "speaker name", 500),
				isLocal: optBool(talk.isLocal, false),
				speakerParticipantId: optString(talk.speakerParticipantId, "speaker participant", 64),
				chairmanParticipantId: optString(talk.chairmanParticipantId, "chairman participant", 64),
				chairmanName: looseText(talk.chairmanName, "chairman name", 500) || null,
				watchtowerReaderParticipantId: optString(talk.watchtowerReaderParticipantId, "reader participant", 64),
				watchtowerReaderName: looseText(talk.watchtowerReaderName, "reader name", 500) || null,
				songNumber: typeof talk.songNumber === "number" ? talk.songNumber : null,
				status: optString(talk.status, "talk status", 32) || "planned",
				// An event cancels that weekend's meeting: the talk is kept only to be moved.
				weekendCancelled: optBool(talk.weekendCancelled, false),
				// The circuit overseer speaks that weekend instead: this talk has to be moved.
				displacedByVisit: optBool(talk.displacedByVisit, false),
				rowVersion: reqInt(talk.rowVersion, "talk version"),
				actionStateValid: optBool(talk.actionStateValid, true),
				...talkHospitalityHost(talk.hospitality),
				hospitalityGroups: talkHospitalityGroups(talk.hospitality),
				hospitality,
				livestream,
				// Which of its names wait to be published: speaker stands for the talk itself.
				draftRoles: newerCoreFunction("parseTalkDraftRoles")?.(talk.draftRoles) ?? Object.freeze([]),
			});
		})
		: [];
	const parseNotices = newerCoreFunction("parsePublisherNotices");
	const publisherNotices = parseNotices && Array.isArray(response.publisherNotices)
		? parseNotices(response.publisherNotices)
		: null;
	const parseSpecialEvents = newerCoreFunction("parseScheduleSpecialEvents");
	const specialEvents = parseSpecialEvents
		? parseSpecialEvents(response.specialEvents)
		: Object.freeze([]);
	const terminology = response.terminology && typeof response.terminology === "object" && !Array.isArray(response.terminology)
		? response.terminology
		: {};
	return Object.freeze({
		from: optString(response.from, "schedule start", 10) || "",
		to: optString(response.to, "schedule end", 10) || "",
		weeks: Object.freeze(weeks),
		serviceAssignments: Object.freeze(serviceAssignments),
		publicTalks: Object.freeze(publicTalks),
		// The circuit overseer's weekend programme, and who conducts the Watchtower study.
		weekends: newerCoreFunction("parseScheduleWeekends")?.(response.weekends) ?? Object.freeze([]),
		specialEvents,
		publisherNotices,
		// The months this account plans, with what waits in them; null when it plans none of the four schedules.
		drafts: newerCoreFunction("parseScheduleDrafts")?.(response.drafts) ?? null,
		unpublishedMonths: newerCoreFunction("parseUnpublishedMonths")?.(response.unpublishedMonths) ?? null,
		// The congregation's date: which talks are still to come.
		today: optString(response.today, "schedule today", 10),
		// The congregation's time zone: a saved copy's date moves on in it (rebaseScheduleToday).
		timezone: looseText(response.timezone, "schedule timezone", 64) || null,
		contractVersion,
		midweekMeetingLabel: looseText(terminology.midweekMeetingLabel, "meeting label", 200) || "Midweek meeting",
		weekendMeetingLabel: looseText(terminology.weekendMeetingLabel, "meeting label", 200) || "Weekend meeting",
		publicTalkLabel: looseText(terminology.publicTalkLabel, "talk label", 200) || "Public talk",
		// The days the congregation meets ("thursday"), for a week WordPress has not stored.
		midweekMeetingDay: looseText(terminology.midweekMeetingDay, "meeting day", 16),
		weekendMeetingDay: looseText(terminology.weekendMeetingDay, "meeting day", 16),
		canManagePublicTalks: optBool(response.canManagePublicTalks, false),
		canManageFieldServiceMeetings: typeof response.canManageFieldServiceMeetings === "boolean"
			? response.canManageFieldServiceMeetings
			: null,
		canManageShepherding: typeof response.canManageShepherding === "boolean"
			? response.canManageShepherding
			: null,
		canManageGroupVisits: typeof response.canManageGroupVisits === "boolean"
			? response.canManageGroupVisits
			: null,
		canManageSpecialEvents: typeof response.canManageSpecialEvents === "boolean"
			? response.canManageSpecialEvents
			: null,
		// Since plugin 0.1.240, left out by WordPress unless this account (exactly the Coordinator,
		// the Secretary or the Service Overseer) answers applications for auxiliary pioneer
		// service; the count of those waiting comes with it.
		canDecideAuxiliaryPioneer: response.canDecideAuxiliaryPioneer === true,
		auxiliaryPioneerOpenCount: response.canDecideAuxiliaryPioneer === true
			&& Number.isSafeInteger(response.auxiliaryPioneerOpenCount) && response.auxiliaryPioneerOpenCount >= 0
			? response.auxiliaryPioneerOpenCount
			: null,
		congregationName: optString(response.congregationName, "congregation name", 160),
		supportRoles: parseSupportRoles(response.supportRoles),
	});
}

/** "4 Oct 2026", as in the talk windows, whatever language the phone is in. */
function shortDateWithYear(iso) {
	const [year, month, day] = iso.split("-").map(Number);
	return `${day} ${"JanFebMarAprMayJunJulAugSepOctNovDec".slice(month * 3 - 3, month * 3)} ${year}`;
}

/**
 * What a candidate did in the six months before a midweek meeting; null for any other duty, and
 * from a plugin older than 0.1.316. partner is null while nobody has the other half of the part.
 */
function parseCandidateHistory(raw) {
	if (!Object.hasOwn(raw, "lastAssignedForPartType")) return null;
	const day = (value) => (typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : null);
	const count = raw.counterpartPairCount;
	return Object.freeze({
		lastOnPart: day(raw.lastAssignedForPartType),
		partner: Number.isSafeInteger(count) && count >= 0
			? Object.freeze({
				name: typeof raw.counterpartName === "string" ? raw.counterpartName.trim() : "",
				count,
				lastDate: day(raw.lastPairedWithCounterpartDate),
			})
			: null,
	});
}

/** The lines under a candidate's name, in WordPress's words; none for what was not in the six months. */
export function candidateHistoryLines({ history }) {
	const lines = [];
	if (history?.lastOnPart) lines.push(`Last on this part: ${shortDateWithYear(history.lastOnPart)}`);
	if (history?.partner?.lastDate) {
		const { name, count, lastDate } = history.partner;
		const date = shortDateWithYear(lastDate);
		lines.push(`With ${name || "the same partner"}: ${count > 1 ? `${count} times, last ${date}` : date}`);
	}
	return lines;
}

/** What the dates mean, and a missing one; "" where there are none to explain. */
export function candidateHistoryHelp(candidates) {
	const known = candidates.filter((candidate) => candidate.history);
	if (known.length === 0) return "";
	// Nothing about a partner while nobody has the other half: that would read as "never together".
	return known.some((candidate) => candidate.history.partner)
		? "The dates for \u201cLast on this part\u201d and for the same partner go back six months. No date: not in that time."
		: "The dates for \u201cLast on this part\u201d go back six months. No date: not in that time.";
}

/**
 * A candidate's weekend duties, or support duties, before and after the meeting. Null for any
 * other list, and from an older plugin. Which of the two it is shows in the key that says
 * whether he has such a duty the week after.
 */
function parseRecentDuty(raw) {
	const kind = ["weekend", "support"].find((name) => typeof raw[`${name}DutyNextWeek`] === "boolean");
	if (!kind) return null;
	const day = (value) => (typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value) ? value : null);
	return Object.freeze({
		kind,
		lastDate: day(raw.lastAssignedDate),
		lastInRole: day(raw.lastAssignedForRole),
		nextWeek: raw[`${kind}DutyNextWeek`],
	});
}

/** The lines about it under a name, in WordPress's words; not for whoever has the duty now. */
export function recentDutyLines({ recentDuty }) {
	if (!recentDuty) return [];
	const { kind, lastDate, lastInRole, nextWeek } = recentDuty;
	const lines = [];
	if (lastDate) lines.push(`Last ${kind} duty: ${shortDateWithYear(lastDate)}`);
	if (lastInRole && lastInRole !== lastDate) lines.push(`Last in this role: ${shortDateWithYear(lastInRole)}`);
	if (nextWeek) lines.push(kind === "weekend" ? "Has a weekend duty the next weekend" : "Has a support duty the next week");
	return lines;
}

/** What those dates count; "" where there are none to explain. */
export function recentDutyHelp(candidates) {
	const kind = candidates.find((candidate) => candidate.recentDuty)?.recentDuty.kind;
	if (!kind) return "";
	return kind === "weekend"
		? "\u201cLast weekend duty\u201d is the last one in the six months before this meeting: the talk, chairman, reader, a prayer or hosting. Midweek parts, talks in other congregations and conducting the Watchtower study do not count. No date: none in that time."
		: "\u201cLast support duty\u201d is the last one in the six months before that week. Parts in the meetings do not count. No date: none in that time.";
}

/**
 * What the Watchtower study adds to a candidate: `blockedReason` when he has the other duty that day
 * (nobody is both the conductor and the chairman or the reader; WordPress refuses it too),
 * `regularConductor`, and `dutyNote`: he conducts and gives the local talk, which he may.
 * Nothing for any other candidate.
 */
function weekendDutyOf(raw) {
	const blockedReason = raw.conductsWatchtower === true
		? "Conducts the Watchtower study that day"
		: { chairman: "Weekend chairman that day", watchtower_reader: "Watchtower reader that day" }[raw.duty];
	const dutyNote = raw.alsoConductsWatchtower === true
		? "Conducts the Watchtower study that day"
		: raw.givesPublicTalk === true ? "Gives the public talk that day" : null;
	return {
		...(blockedReason ? { blockedReason } : {}),
		...(dutyNote ? { dutyNote } : {}),
		...(raw.regular === true ? { regularConductor: true } : {}),
	};
}

export function parseAdminCandidates(response, { requireGroupId = false } = {}) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The candidate response is invalid.");
	}
	if (!Array.isArray(response.candidates) || response.candidates.length > 2000) {
		throw new Error("The candidate response is invalid.");
	}
	return Object.freeze(response.candidates.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid candidate.");
		}
		const sameWeekConflict = optBool(raw.sameWeekConflict, false);
		const token = optString(raw.sameWeekConflictToken, "conflict token", 64);
		if (sameWeekConflict && (token === null || !HEX64_PATTERN.test(token))) {
			throw new Error("A same-week conflict candidate requires a valid review token.");
		}
		const groupId = typeof raw.groupId === "number" && Number.isSafeInteger(raw.groupId) ? raw.groupId : null;
		if (requireGroupId && (groupId === null || groupId <= 0)) {
			throw new Error("A service candidate requires a valid group ID.");
		}
		return Object.freeze({
			id: reqString(raw.id, "candidate ID", 64),
			displayName: reqString(raw.displayName, "candidate name", 500),
			workedPreviousWeek: optBool(raw.workedPreviousWeek, false),
			groupId,
			sameWeekConflict,
			sameWeekConflictToken: sameWeekConflict ? token : null,
			onSupportRoster: optBool(raw.onSupportRoster, false),
			history: parseCandidateHistory(raw),
			recentDuty: parseRecentDuty(raw),
			...weekendDutyOf(raw),
		});
	}));
}

// The territory card and request parsers live in ./core, shared with the
// participant app's territory servant tools.
export { parseTerritoryCard, parseTerritoryPortfolio, parseTerritoryRequests };

/* ------------------------------------------------------------------ */
/* Swap body builders (exact key shapes mirrored from Android).        */
/* ------------------------------------------------------------------ */

export function buildScheduleSwapBody({ meetingPartId, role, classroom = "main", participantId, expectedAssignmentId, expectedParticipantId, conflictToken = null }) {
	if (typeof meetingPartId !== "string" || meetingPartId === "") {
		throw new Error("A meeting part is required.");
	}
	if (typeof role !== "string" || role === "") throw new Error("A slot role is required.");
	const body = {
		meetingPartId,
		role,
		participantId: participantId ?? null,
		expectedAssignmentId: expectedAssignmentId ?? null,
		expectedParticipantId: expectedParticipantId ?? null,
	};
	if (classroom && classroom !== "main") {
		body.classroom = classroom;
	}
	if (conflictToken !== null) {
		if (typeof conflictToken !== "string" || !HEX64_PATTERN.test(conflictToken)) {
			throw new Error("The same-week review token is invalid.");
		}
		body.allowSameWeekConflict = true;
		body.sameWeekConflictToken = conflictToken;
	}
	return Object.freeze(body);
}

export function buildServiceSwapBody({ kind, date, groupId, participantId, expectedVersion, expectedToken = null, clear = false }) {
	if (typeof kind !== "string" || kind === "") throw new Error("A service kind is required.");
	if (!isValidIsoDate(date)) throw new Error("A service date is required.");
	if (!Number.isSafeInteger(groupId) || groupId <= 0) throw new Error("A service group is required.");
	if (!Number.isSafeInteger(expectedVersion) || expectedVersion < 0) {
		throw new Error("The displayed service version is required.");
	}
	const body = {
		kind,
		date,
		groupId,
		participantId: participantId ?? null,
		expectedVersion,
		clear: clear === true,
	};
	if (expectedToken !== null) {
		if (typeof expectedToken !== "string" || !HEX64_PATTERN.test(expectedToken)) {
			throw new Error("The service freshness token is invalid.");
		}
		body.expectedToken = expectedToken;
	}
	return Object.freeze(body);
}

/**
 * What a service change sends for the name that was chosen in the list, as Android sends it.
 * WordPress wants the group of whoever gets the duty, not of whoever had it, and a cart duty
 * names a group and no person. Clearing (nobody chosen) names the group that has it now.
 */
export function serviceSwapChoice(assignment, candidates, candidateId) {
	if (candidateId === null) return { groupId: assignment.groupId, participantId: null, clear: true };
	const chosen = candidates.find((candidate) => candidate.id === candidateId);
	if (!chosen) throw new Error("Choose a name from the list.");
	return {
		groupId: chosen.groupId,
		participantId: assignment.kind === "cart_group" ? null : chosen.id,
		clear: false,
	};
}

/**
 * The meetings a support role serves at, midweek first: the one its scope names,
 * or both for "both" (and, as WordPress treats it, for a scope it doesn't know).
 */
export function supportRoleMeetings(meetingScope) {
	if (meetingScope === "midweek") return ["midweek"];
	if (meetingScope === "weekend") return ["weekend"];
	return ["midweek", "weekend"];
}

const NO_SUPPORT_CHANGES = Object.freeze({ canEdit: false, canClear: false, actionReasonCode: null, actionReason: null });

/**
 * What this device may do to a week's support team, by the support roster's own
 * rules: it archives its months and grants its rights apart from the meeting
 * programme, so a week's support can be open while its schedule month is
 * archived, or the other way round. The plugin that serves this page always
 * sends it; without one, or with a right that isn't a real boolean, nothing
 * can be changed.
 */
export function parseSupportPolicy(week) {
	const raw = week?.supportPolicy;
	if (!raw || typeof raw !== "object" || Array.isArray(raw)
		|| typeof raw.canEdit !== "boolean" || typeof raw.canClear !== "boolean") {
		return NO_SUPPORT_CHANGES;
	}
	return Object.freeze({
		canEdit: raw.canEdit,
		canClear: raw.canClear,
		actionReasonCode: optString(raw.actionReasonCode, "support reason code", 64),
		actionReason: optString(raw.actionReason, "support reason", 500),
	});
}

/** The most support roles a congregation's settings can hold. */
const MAX_SUPPORT_ROLES = 32;

/**
 * The congregation's configured support roles, as GET /schedule sends them
 * (`supportRoles`): label, whether the role can take a new name, and which
 * meetings it serves. Held rows arrive separately and do not include a role
 * nobody holds. Missing means none; anything else that is not that object is
 * refused, so a broken list cannot quietly hide roles.
 *
 * @param {unknown} raw
 * @returns {Readonly<Record<string, {label:string, enabled:boolean, meetingScope:string}>>}
 */
export function parseSupportRoles(raw) {
	if (raw === undefined || raw === null) return Object.freeze({});
	if (typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid support roles.");
	}
	const entries = Object.entries(raw);
	if (entries.length > MAX_SUPPORT_ROLES) throw new Error("The schedule response is too large.");
	const roles = {};
	for (const [role, definition] of entries) {
		// The same role id WordPress stores: a letter, then letters and digits.
		if (!/^[a-z][A-Za-z0-9]{0,39}$/.test(role)
			|| !definition || typeof definition !== "object" || Array.isArray(definition)) {
			throw new Error("Invalid support role.");
		}
		const scope = definition.meetingScope;
		if (scope !== undefined && scope !== null && typeof scope !== "string") {
			throw new Error("Invalid support role.");
		}
		const label = looseText(definition.label, "support role label", 80);
		roles[role] = Object.freeze({
			label: label || "Support assignment",
			enabled: definition.enabled === undefined ? true : reqBool(definition.enabled, "support role enabled"),
			meetingScope: scope === "midweek" || scope === "weekend" ? scope : "both",
		});
	}
	return Object.freeze(roles);
}

/**
 * The week's support rows: each role someone holds, in the order the server
 * sent them, and, when `includeEmpty`, a placeholder for every enabled
 * configured role nobody holds. The server sends only held rows, so without
 * the placeholders a role never filled, or one just cleared, could never be
 * assigned. Placeholders have no assignment id and no holder.
 *
 * @param {{supportAssignments: ReadonlyArray<{role:string}>}} week
 * @param {Readonly<Record<string, {label:string, enabled:boolean, meetingScope:string}>>} supportRoles
 * @param {boolean} includeEmpty
 */
export function supportTeamSlots(week, supportRoles, includeEmpty) {
	const filled = week.supportAssignments;
	if (!includeEmpty) return filled;
	const held = new Set(filled.map((row) => row.role));
	const empty = [];
	for (const [role, config] of Object.entries(supportRoles)) {
		if (!config.enabled || held.has(role)) continue;
		empty.push(Object.freeze({
			id: "",
			role,
			participantId: "",
			displayName: "Unassigned",
			roleLabel: config.label,
			meetingScope: config.meetingScope,
			roleEnabled: true,
		}));
	}
	return empty.length === 0 ? filled : Object.freeze([...filled, ...empty]);
}

/** The meetings of a week that are held, as the support team serves at them. */
function supportHeldMeetings(week) {
	return [["midweek", week.midweekCancelled], ["weekend", week.weekendCancelled]]
		.filter(([, cancelled]) => cancelled !== true)
		.map(([meeting]) => meeting);
}

/** Whether this week's team has a role that somebody can serve in, so that an archived month keeps an editor from filling it. */
function hasSupportRoleToFill(week, supportRoles) {
	const held = supportHeldMeetings(week);
	return supportTeamSlots(week, supportRoles, true)
		.some((row) => supportRoleMeetings(row.meetingScope).some((meeting) => held.includes(meeting)));
}

/** The dates the team serves on: both, or in a week with one cancelled meeting the other one's. */
function supportTeamDates(week) {
	const held = supportHeldMeetings(week);
	const dates = [["midweek", week.meetingDate], ["weekend", week.weekendDate]];
	return [...new Set((held.length === 1 ? dates.filter(([meeting]) => meeting === held[0]) : dates).map(([, date]) => date))].sort();
}

function supportCancelledText(week) {
	const held = supportHeldMeetings(week);
	if (held.length === 0) return "Meetings cancelled";
	return held[0] === "weekend" ? "Midweek meeting cancelled" : "Weekend meeting cancelled";
}

/* ------------------------------------------------------------------ */
/* What the Overview and More say about the congregation.              */
/* ------------------------------------------------------------------ */

/**
 * GET /overview/admin (contracts/fixtures/mobile-admin-overview-v1.json): numbers and dates
 * only. A block WordPress leaves out is null, never zero: this account does not have it, or it
 * could not be read.
 */
export function parseAdminNumbers(response) {
	if (!response || typeof response !== "object" || Array.isArray(response) || response.contractVersion !== 1) {
		throw new Error("The overview numbers are invalid.");
	}
	const count = (value) => {
		if (!Number.isSafeInteger(value) || value < 0) throw new Error("The overview numbers are invalid.");
		return value;
	};
	const date = (value) => {
		if (value === null) return null;
		if (typeof value !== "string" || !isValidIsoDate(value)) throw new Error("The overview numbers are invalid.");
		return value;
	};
	const block = (value, parse) => (value && typeof value === "object" && !Array.isArray(value) ? Object.freeze(parse(value)) : null);
	return Object.freeze({
		reports: block(response.reports, ({ month, year, received, expected }) => {
			if (!Number.isInteger(month) || month < 1 || month > 12) throw new Error("The overview numbers are invalid.");
			return { month, year: count(year), received: count(received), expected: count(expected) };
		}),
		attendance: block(response.attendance, ({ toEnter, latestDate, latestWeekStart }) => ({
			toEnter: count(toEnter),
			latestDate: date(latestDate),
			latestWeekStart: date(latestWeekStart),
		})),
		notices: block(response.notices, ({ showing, waiting }) => ({
			showing: count(showing),
			// How many wait for approval: only for who approves them, since plugin 0.1.322.
			waiting: waiting === undefined || waiting === null ? null : count(waiting),
		})),
	});
}

/**
 * "Needs you" from what can wait for this account: { kind, count, read } for each kind it has
 * something to do with. count is null while it is not known, and read says how the last look
 * went ("answered", "loading" or "failed"). needs are the kinds with something waiting ("3
 * things to sort out" counts kinds, not items). known is "all" only when every number is there:
 * then, and only then, no needs means that nothing waits.
 */
export function adminNeeds(sources) {
	return Object.freeze({
		needs: Object.freeze(sources
			.filter(({ count }) => count !== null && count > 0)
			.map(({ kind, count }) => Object.freeze({ kind, count }))),
		known: sources.some(({ read }) => read === "loading")
			? "checking"
			: sources.some(({ count, read }) => count === null || read !== "answered") ? "some" : "all",
	});
}

const MEETING_WEEKDAYS = Object.freeze(["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"]);
// The chairman again on the opening and concluding comments, and a classroom no longer used.
const SLOT_REASONS_NOT_TO_FILL = new Set(["derived_assignment", "assignment_read_only"]);

/** The Monday of a date's week. */
function mondayOf(date) {
	const [year, month, day] = date.split("-").map(Number);
	return shiftIsoDate(date, -((new Date(Date.UTC(year, month - 1, day)).getUTCDay() + 6) % 7));
}

/**
 * What is still open in this week's meetings on or after [today], or in next week's once both
 * are over. The rules, and worked cases that Android is tested with too, are in
 * contracts/fixtures/mobile-overview-meeting-cards-v1.json. Null when the schedule does not
 * reach that week or does not say when its meetings are.
 *
 * Each open row carries its target, what the start…Swap functions take: { kind: "part", part,
 * slot }, { kind: "support", week, assignment } or { kind: "talk", talk, role }.
 */
export function meetingFillSummary(schedule, today) {
	if (!schedule || !isValidIsoDate(today)) return null;
	const monday = mondayOf(today);
	const thisWeek = meetingsOfWeek(schedule, monday, today);
	if (thisWeek === null) return null;
	const left = thisWeek.filter((meeting) => meeting.date >= today);
	const next = left.length > 0 ? null : meetingsOfWeek(schedule, shiftIsoDate(monday, 7), today);
	if (left.length === 0 && next === null) return null;
	const drawn = (next ?? left).map((meeting) => (
		meeting.kind === "weekend" ? weekendCard(schedule, meeting) : midweekCard(schedule, meeting)
	));
	// An id is on both cards only for a support duty that is open at both meetings.
	const ids = drawn.flatMap((card) => card.rows.map((row) => row.id));
	const cards = drawn.map((card) => {
		// A cancelled meeting has no duty that choosing here could change.
		const other = drawn.find((entry) => entry !== card && entry.note !== "cancelled")?.meeting ?? null;
		return Object.freeze({
			...card,
			rows: Object.freeze(card.rows.map((row) => {
				const bothMeetings = ids.indexOf(row.id) !== ids.lastIndexOf(row.id);
				return Object.freeze({
					...row,
					bothMeetings,
					// Filled at the other meeting, by somebody whom choosing here takes from it too.
					alsoChanges: row.target.kind === "support" && row.canChange && !bothMeetings
						&& supportRoleMeetings(schedule.supportRoles[row.target.assignment.role].meetingScope).includes(other)
						? other
						: null,
				});
			})),
		});
	});
	// A congregation that keeps no talks here has no talk "missing".
	const canAddTalk = schedule.canManagePublicTalks
		&& cards.some((card) => card.note === "no_talk")
		&& schedule.publicTalks.some((talk) => talk.status !== "cancelled");
	return Object.freeze({
		week: next === null ? "this" : "next",
		cards: Object.freeze(cards),
		canAddTalk,
		// A duty open at both meetings counts once, and so does a talk still to be added.
		openParts: new Set(ids).size + (canAddTalk ? 1 : 0),
		needsYou: canAddTalk || cards.some((card) => card.rows.some((row) => row.canChange)),
	});
}

/**
 * Both meetings of the week from [monday], with the stored week, or null for one WordPress has
 * not stored. The schedule is read from two days back, so late in a week it may leave out a
 * meeting that is over; weeks past what was loaded are unknown, not empty.
 */
function meetingsOfWeek(schedule, monday, today) {
	const sunday = shiftIsoDate(monday, 6);
	if (!isValidIsoDate(schedule.from) || !isValidIsoDate(schedule.to)) return null;
	if (schedule.from > (monday > today ? monday : today) || schedule.to < sunday) return null;
	const inWeek = (date) => date >= monday && date <= sunday;
	const week = schedule.weeks.find((entry) => inWeek(entry.weekendDate))
		?? schedule.weeks.find((entry) => inWeek(entry.meetingDate))
		?? null;
	// A stored week says itself what it is. For any other the special events do: each says which
	// meetings it cancels (an older WordPress does not, and there an assembly or a convention
	// cancels both), and a visit belongs to the week it begins in.
	const events = schedule.specialEvents.filter((event) => event.startDate <= sunday && event.endDate >= monday);
	const cancels = (key) => events.some((event) => (
		typeof event[key] === "boolean" ? event[key] : ["assembly", "convention"].includes(event.type)
	));
	const { midweekCancelled, weekendCancelled, circuitVisit } = week ?? {
		midweekCancelled: cancels("cancelsMidweek"),
		weekendCancelled: cancels("cancelsWeekend"),
		circuitVisit: events.some((event) => event.type === "circuit-visit" && inWeek(event.startDate)),
	};
	const meetings = [["midweek", week?.meetingDate, schedule.midweekMeetingDay], ["weekend", week?.weekendDate, schedule.weekendMeetingDay]]
		.map(([kind, stored, day]) => {
			const weekday = MEETING_WEEKDAYS.indexOf(day);
			return {
				kind,
				date: stored ?? (weekday < 0 ? null : shiftIsoDate(monday, weekday)),
				week,
				cancelled: kind === "midweek" ? midweekCancelled : weekendCancelled,
				circuitVisit,
			};
		});
	return meetings.every((meeting) => meeting.date !== null) ? meetings : null;
}

/** Whether [month] of a schedule is not published and this account, which plans none of the four, is not sent its names. */
function namesNotSent(schedule, kind, month) {
	return schedule.drafts === null && schedule.unpublishedMonths?.[kind].includes(month) === true;
}

/** The same for one role of a talk ("chairman"): auto-fill's choice waits in a published month too. */
function talkRoleNotSent(schedule, talk, role) {
	return schedule.drafts === null && (
		talk.draftRoles.includes(TALK_DRAFT_ROLES[role]) || namesNotSent(schedule, "publicTalks", mondayOf(talk.date).slice(0, 7))
	);
}

/**
 * One meeting's card. [parts] are its parts and duties: an open row for each one to fill, null for each
 * filled one, and "not_sent" for one whose name may be there but is not published yet.
 */
function meetingCard(meeting, parts, note, visitingSpeaker = null) {
	const open = parts.filter((row) => row !== null && row !== "not_sent");
	return {
		meeting: meeting.kind,
		date: meeting.date,
		note: note ?? (parts.includes("not_sent") ? "not_published" : null),
		visitingSpeaker,
		// What someone can't do first; each group keeps the programme's order.
		rows: [...open.filter((row) => row.state === "cant_do"), ...open.filter((row) => row.state === "empty")],
	};
}

function midweekCard(schedule, meeting) {
	const { week } = meeting;
	if (meeting.cancelled) return meetingCard(meeting, [], "cancelled");
	const parts = (week?.parts ?? []).filter((part) => !part.delegated).flatMap((part) => part.assignmentSlots
		.filter((slot) => !SLOT_REASONS_NOT_TO_FILL.has(slot.actionReasonCode))
		.map((slot) => openRow(schedule, {
			id: `part:${part.id}:${slot.classroom}:${slot.role}`,
			label: openSlotLabel(part, slot),
			taken: slot.assignment !== null,
			noticeTarget: `meeting:${slot.assignment?.id}`,
			canChange: slot.canChange,
			target: { kind: "part", part, slot },
			notSent: namesNotSent(schedule, "midweek", week.scheduleMonth),
		})));
	return meetingCard(meeting, [...parts, ...supportDutyRows(schedule, meeting)], week?.parts.length > 0 ? null : "no_programme");
}

/** The part's title, with the role when it has more than one, and the room when it is not the main hall. */
function openSlotLabel(part, slot) {
	const roles = new Set(part.assignmentSlots.map((entry) => entry.role).filter((role) => role !== "counselor"));
	const role = slot.role !== "counselor" && roles.size > 1 ? `, ${wireLabel(slot.role)}` : "";
	const room = slot.classroom === "main" ? "" : ` (${classroomLabel(slot.classroom)})`;
	return `${meetingPartTitle(part, slot)}${role}${room}`;
}

function weekendCard(schedule, meeting) {
	if (meeting.cancelled) return meetingCard(meeting, [], "cancelled");
	const monday = mondayOf(meeting.date);
	// By its week, not its day: a talk can still be dated on the day the meeting used to be.
	const talks = schedule.publicTalks.filter((talk) => (
		talk.status !== "cancelled" && talk.date >= monday && talk.date <= shiftIsoDate(monday, 6)
	));
	const weekend = schedule.weekends?.find((entry) => entry.date >= monday && entry.date <= shiftIsoDate(monday, 6)) ?? null;
	const notSent = namesNotSent(schedule, "publicTalks", monday.slice(0, 7));
	// A livestream has the study in it, so nobody conducts.
	const conductorRow = weekend?.conductor && !talks.some((talk) => talk.livestream) ? [openRow(schedule, {
		id: `talk:${weekend.date}:watchtower_conductor`,
		label: "Watchtower conductor",
		taken: !weekend.conductor.needed,
		noticeTarget: `talk:${weekend.date}:watchtower_conductor`,
		canChange: schedule.canManagePublicTalks,
		target: { kind: "conductor", weekend },
	})] : [];
	const talkRows = talks.map((talk) => (talk.livestream ? [
		["opening_prayer", "Opening prayer", talk.livestream.openingPrayerParticipantId, talk.livestream.openingPrayerName, true],
		["closing_prayer", "Closing prayer", talk.livestream.closingPrayerParticipantId, talk.livestream.closingPrayerName, true],
	] : [
		// A visiting speaker is not chosen from this congregation; nor is the circuit overseer, who
		// speaks instead of the one whose talk has to be moved.
		...(talk.displacedByVisit ? [] : [["speaker", "Speaker", talk.speakerParticipantId, talk.speakerName, talk.isLocal]]),
		["chairman", "Chairman", talk.chairmanParticipantId, talk.chairmanName, true],
		["watchtower_reader", "Watchtower reader", talk.watchtowerReaderParticipantId, talk.watchtowerReaderName, true],
	])
		// The circuit overseer's visit has its Watchtower study without a reader; one who is named and can't do it is still open.
		.filter(([role, , holderId, holderName]) => role !== "watchtower_reader" || !meeting.circuitVisit || Boolean(holderId || holderName))
		.map(([role, label, holderId, holderName, canChoose]) => openRow(schedule, {
			id: `talk:${talk.id}:${role}`,
			label,
			taken: Boolean(holderId || holderName),
			noticeTarget: `talk:${talk.id}:${role}`,
			canChange: canChoose && schedule.canManagePublicTalks && talk.actionStateValid,
			target: { kind: "talk", talk, role },
			notSent: talkRoleNotSent(schedule, talk, role),
		})));
	const visit = weekend?.circuitVisit ?? null;
	// His talk is there without being entered, but its chairman is still to be chosen. Not in a
	// congregation that keeps no talks here, where none is "missing" either.
	const chairmanRow = visit && talks.length === 0 && schedule.publicTalks.some((talk) => talk.status !== "cancelled") ? [openRow(schedule, {
		id: `talk:${weekend.date}:chairman`,
		label: "Chairman",
		taken: false,
		noticeTarget: null,
		canChange: schedule.canManagePublicTalks,
		target: { kind: "visit_talk", weekend },
		notSent,
	})] : [];
	return meetingCard(
		meeting,
		[...talkRows.flat(), ...chairmanRow, ...conductorRow, ...supportDutyRows(schedule, meeting)],
		// The circuit overseer gives the talk of his visit, so none is missing. One of which nothing is
		// published is not sent, so none is known to be missing either.
		talks.length > 0 || visit ? null : notSent ? "not_published" : "no_talk",
		// His name from Special events, also where his own talk is entered as "Circuit overseer".
		visit?.overseerName ?? talks.find((talk) => !talk.isLocal && talk.speakerName && !talk.displacedByVisit)?.speakerName ?? null
	);
}

/** The meeting's support duties that are switched on, by name. A week that is not stored has none. */
function supportDutyRows(schedule, meeting) {
	const { week } = meeting;
	if (week === null) return [];
	return supportTeamSlots(week, schedule.supportRoles, true)
		.map((assignment) => ({ assignment, duty: schedule.supportRoles[assignment.role] }))
		.filter(({ duty }) => duty?.enabled === true && supportRoleMeetings(duty.meetingScope).includes(meeting.kind))
		.sort((left, right) => (
			left.duty.label.toLowerCase().localeCompare(right.duty.label.toLowerCase())
			|| left.assignment.role.localeCompare(right.assignment.role)
		))
		.map(({ assignment, duty }) => openRow(schedule, {
			id: `support:${assignment.role}`,
			label: duty.label,
			taken: assignment.participantId !== "",
			noticeTarget: `support:${assignment.id}:${meeting.kind}`,
			canChange: week.supportPolicy.canEdit && assignment.roleEnabled,
			target: { kind: "support", week, assignment },
			notSent: namesNotSent(schedule, "support", week.scheduleMonth),
		}));
}

/**
 * The row of a part nobody has, or whose holder said they can't do it (who, never why); null when it is
 * filled, and "not_sent" when nobody is named because the names are not published (see namesNotSent).
 */
function openRow(schedule, { id, label, taken, noticeTarget, canChange, target, notSent = false }) {
	if (!taken && notSent) return "not_sent";
	const notice = taken ? schedule.publisherNotices?.find((entry) => entry.target === noticeTarget) : null;
	if (taken && !notice) return null;
	return { id, label, state: taken ? "cant_do" : "empty", person: notice?.participantName?.trim() || null, canChange, target };
}

export function buildSupportSwapBody({ weekId, role, participantId, expectedParticipantId }) {
	if (typeof weekId !== "string" || weekId === "") throw new Error("A meeting week is required.");
	if (typeof role !== "string" || role === "") throw new Error("A support role is required.");
	return Object.freeze({
		meetingWeekId: weekId,
		role,
		participantId: participantId ?? null,
		expectedParticipantId: expectedParticipantId ?? null,
	});
}

export function buildPublicTalkSwapBody({ role, participantId, expectedVersion }) {
	if (!["speaker", "chairman", "watchtower_reader", "opening_prayer", "closing_prayer"].includes(role)) {
		throw new Error("A public-talk role is required.");
	}
	if (!Number.isSafeInteger(expectedVersion) || expectedVersion < 0) {
		throw new Error("The displayed talk version is required.");
	}
	return Object.freeze({ role, participantId: participantId ?? null, expectedVersion });
}

/* ------------------------------------------------------------------ */
/* Administrator shell.                                                */
/* ------------------------------------------------------------------ */

function defaultElement(tag, className = "", text = "") {
	const node = document.createElement(tag);
	if (className) node.className = className;
	if (text) node.textContent = text;
	return node;
}

/** True when the device asks for less motion (Reduce Motion on an iPhone or iPad). */
function prefersReducedMotion() {
	try {
		return typeof window.matchMedia === "function" &&
			window.matchMedia("(prefers-reduced-motion: reduce)").matches === true;
	} catch {
		return false;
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

function requestTitle(request) {
	if (request.territoryNumber !== null && request.territoryNumber !== undefined) {
		const locality = request.territoryLocality ? ` \u00B7 ${request.territoryLocality}` : "";
		const type = specialTerritoryType(request);
		return `Territory ${request.territoryNumber}${locality}${type ? ` \u00B7 ${type}` : ""}`;
	}
	return "Any available card";
}

function territoryLocalityLabel(locality) {
	return locality && locality.trim() !== "" ? locality : "Locality not provided";
}

/** The words for a card that is not house-to-house, or "" (also with a core from before the types). */
function specialTerritoryType(card) {
	return newerCoreFunction("specialTerritoryTypeLabel")?.(card) || "";
}

/** A row with the type of a card that is not house-to-house; nothing for an ordinary card. */
function territoryTypeRow(card) {
	const badge = newerCoreFunction("territoryTypeBadge")?.(document, card);
	if (!badge) return [];
	const row = document.createElement("p");
	row.className = "clm-territory-badge-row";
	row.append(badge);
	return [row];
}

function territoryPurposeLabel(purpose) {
	return {
		field_service: "Field Service",
		convention_campaign: "Convention Campaign",
		memorial_campaign: "Memorial Campaign",
	}[purpose] || wireLabel(purpose);
}

/** A swap WordPress refused because the row changed since it was loaded. */
function isStaleError(error) {
	return error && (
		error.code === "clm_stale_assignment" ||
		error.code === "clm_expected_state_required" ||
		error.code === "expected_state_required" ||
		error.code === "clm_version_conflict" ||
		error.code === "version_conflict" ||
		(error.status === 409 && !error.code)
	);
}

/**
 * A restore (Undo, or a version from Change history) WordPress refused: the week or month
 * changed since (clm_stale_schedule_week, clm_service_schedule_state_conflict,
 * clm_stale_support_month and the rest), or the saved version no longer fits it. Every one
 * is a 409, and Android reads any 409 so; trying the same restore again cannot work.
 */
function isRestoreConflict(error) {
	return Boolean(error) && error.status === 409;
}

/** WordPress's own 404 for a route an older plugin does not register, as Android's isMissingRoute. */
function isMissingRoute(error) {
	return Boolean(error) && error.status === 404 && error.code === "rest_no_route";
}

function isScopeError(error) {
	return error && (error.status === 401 || error.status === 403 ||
		error.code === "clm_mobile_scope_forbidden");
}

/**
 * WordPress refused a change, so nothing was changed. After any other failure (no answer, or the
 * server gave up on one) the change may have been made, and what it changes is read again.
 */
function isRefusal(error) {
	return error?.status >= 400 && error.status < 500;
}

/**
 * The same helpers, but a promise one rejects with an ended connection
 * (error.connectionEnded) is handed to `ended` before its caller sees it.
 */
function endingConnectionOnRefusal(helpers, ended) {
	if (!helpers) return null;
	const wrapped = {};
	for (const [name, value] of Object.entries(helpers)) {
		wrapped[name] = typeof value !== "function" ? value : (...args) => {
			const result = value.apply(helpers, args);
			if (!result || typeof result.then !== "function") return result;
			return result.then(undefined, (error) => {
				if (error?.connectionEnded === true) ended(error);
				throw error;
			});
		};
	}
	return wrapped;
}

/**
 * The ops sections these scopes and GET me's role and attendance flags show, without loading
 * ./admin-ops at a start.
 * Must stay in parity with opsSectionsForScopes() in admin-web-ops.mjs.
 */
export function opsSectionsForScopes(scopes, profile = null) {
	const set = new Set(Array.isArray(scopes) ? scopes : []);
	const out = [];
	if (set.has("field-service:read")) out.push("field-service");
	if (set.has("participants:read")) out.push("directory");
	if (set.has("emergency:read")) {
		// Families is for whoever may change them; the others with the scope only read emergency contacts.
		if (profile?.wpRole === "clm_coordinator" || profile?.wpRole === "clm_secretary") out.push("families");
		out.push("emergency");
	}
	if (set.has("attendance:read") || profile?.canViewAttendance === true || profile?.attendanceEntry) out.push("attendance");
	if (set.has("public-talks:candidates")) out.push("talk-details");
	return out;
}

/**
 * What this connection may do with attendance, as a name. WordPress goes by the person too, so
 * it can change while the scopes stay the same. As attendanceAccess() in admin-web-ops.mjs.
 */
export function attendanceAccessKind(scopes, profile = null) {
	const set = new Set(Array.isArray(scopes) ? scopes : []);
	if (profile?.attendanceEntry) return "entry";
	if (set.has("attendance:write") || profile?.canEditAttendance === true) return "edit";
	return set.has("attendance:read") || profile?.canViewAttendance === true ? "view" : "none";
}

export async function mountAdminShell(handover) {
	if (!handover || typeof handover !== "object") throw new Error("The administrator handover is invalid.");
	const {
		deviceId,
		privateKey,
		restRoot,
		appVersion,
		refreshConnection,
		disconnect,
		connectionEnded,
		setBusy,
		getSession,
		setSession,
	} = handover;
	const element = handover.helpers?.element || defaultElement;
	const showMessage = handover.helpers?.showMessage || (() => {});
	const externalShowToast = typeof handover.helpers?.showToast === "function" ? handover.helpers.showToast : null;
	const externalHideToast = typeof handover.helpers?.hideToast === "function" ? handover.helpers.hideToast : null;
	const externalWithdrawToast = typeof handover.helpers?.withdrawToast === "function" ? handover.helpers.withdrawToast : null;
	const externalAnnounce = typeof handover.helpers?.announce === "function" ? handover.helpers.announce : null;
	const notifyHostConnected = typeof handover.helpers?.setConnected === "function" ? handover.helpers.setConnected : null;
	const setBusyState = typeof setBusy === "function" ? setBusy : () => {};
	if (typeof deviceId !== "string" || typeof restRoot !== "string") {
		throw new Error("The administrator handover is invalid.");
	}
	if (typeof document === "undefined") {
		throw new Error("The administrator shell requires a browser document.");
	}

	const rootNode = handover.root instanceof HTMLElement
		? handover.root
		: document.querySelector(".clm-participant-shell");
	const skipLink = document.querySelector(".clm-app-skip-link");
	const appHeader = document.querySelector(".clm-app-header");
	const panel = document.querySelector("#clm-admin-panel");
	const nav = document.querySelector("#clm-admin-nav");
	const titleHeading = document.querySelector("#clm-admin-title");
	const backButton = document.querySelector("#clm-admin-back");
	// Its words: "More", or "Back" while the Inbox is open (Back returns to the section before it).
	const backLabel = backButton?.querySelector("span") ?? null;
	const statusLine = document.querySelector("#clm-admin-status");
	const content = document.querySelector("#clm-admin-content");
	const settingsActions = document.querySelector("#clm-admin-settings-actions");
	const inboxButton = document.querySelector("#clm-admin-inbox-btn");
	const inboxBadge = document.querySelector("#clm-admin-inbox-badge");
	const refreshButton = document.querySelector("#clm-admin-refresh");
	const disconnectButton = document.querySelector("#clm-admin-disconnect");
	if (!(panel instanceof HTMLElement) || !(nav instanceof HTMLElement) ||
		!(content instanceof HTMLElement)) {
		throw new Error("The administrator shell markup is unavailable.");
	}

	const FALLBACK_TEXT_SCALES = [
		{ id: "small", label: "Small" },
		{ id: "default", label: "Default" },
		{ id: "large", label: "Large" },
		{ id: "extra_large", label: "Extra large" },
	];
	const textScales = Array.isArray(handover.helpers?.textScales) && handover.helpers.textScales.length > 0
		? handover.helpers.textScales
		: FALLBACK_TEXT_SCALES;
	const getTextScale = typeof handover.helpers?.getTextScale === "function"
		? handover.helpers.getTextScale
		: () => document.documentElement?.getAttribute?.("data-text-scale") || "default";
	const setTextScale = typeof handover.helpers?.setTextScale === "function"
		? handover.helpers.setTextScale
		: (scale) => {
			document.documentElement?.setAttribute?.("data-text-scale", scale);
			return scale;
		};

	const origin = typeof window !== "undefined" && window.location ? window.location.origin : "";
	const offline = handover.helpers?.offline || null;
	// What this device remembers for the Overview. A page opened before plugin 0.1.321 has none to
	// hand over: see loadOverviewMarks.
	const overviewMarksStore = handover.helpers?.overviewMarks || null;
	// The Notifications card's calls are signed by the page, not by this shell's client,
	// so a refresh WordPress refuses there (or a connection another tab ended) ends it here too.
	const webPush = endingConnectionOnRefusal(handover.helpers?.webPush || null, (error) => endConnection(error));
	const client = createAdminClient({
		restRoot,
		origin,
		deviceId,
		privateKey,
		appVersion,
		getSession,
		setSession,
		refreshConnection: typeof refreshConnection === "function"
			? async () => {
				try {
					return await refreshConnection();
				} catch (error) {
					// WordPress refused the refresh (the device was revoked there), or the
					// saved connection was replaced by a recovery warning: end everything now.
					if (error?.connectionEnded === true) endConnection(error);
					throw error;
				}
			}
			: refreshConnection,
	});

	function emptyOverviewMarks(id) {
		return { deviceId: id, openedNotices: new Map(), reportHiddenFor: "", missingReportsHiddenFor: "", reportDueFor: "" };
	}

	// Memory-only shell state for active API responses; optional encrypted
	// offline snapshots live inside handover.helpers.offline (clm-participant-offline-v1).
	const state = {
		mounted: true,
		// True once WordPress ended this connection (see endConnection).
		connectionEnded: false,
		/** @type {null | (() => void)} Removes the #inbox and notification-tap listeners. */
		detachInbox: null,
		scopes: [...(getSession()?.scopes || [])],
		profile: null,
		// Counts GET me's answers and the end of the connection: what was asked for before the last
		// of them is dropped. Attendance taken from one alone does not count (takeAttendanceAccess).
		profileReads: 0,
		// The Refreshes that asked GET me, the last of them whose answer was taken, and the
		// profile that answer made (see readProfileOnRefresh).
		refreshesAsked: 0,
		refreshTaken: 0,
		refreshedProfile: null,
		// The privacy notice step while it is up, and the wait for it (see showPrivacyNotice).
		privacyNoticeStep: null,
		// True while a section loads or saves (its buttons are off): see setLocalBusy.
		localBusy: false,
		// Counts the draws of Messages, so only the latest one puts its answer on the page.
		messagesRender: 0,
		// The form for a new notice, kept while the section is drawn again so nothing typed is lost.
		noticeForm: null,
		privacyNoticeGate: null,
		focusTitleAfterNotice: false,
		tabs: [],
		activeTab: null,
		inboxOpen: false,
		inbox: null,
		inboxError: "",
		// The one GET /inbox in flight (later callers join it), when the last
		// one arrived, and a count that drops answers for a cleared shell.
		inboxFetch: null,
		inboxLoadedAt: 0,
		inboxGeneration: 0,
		moreOpen: false,
		// Ordered trail of { screen, from, controlKey } steps opened from Overview, Requests, or More.
		screenTrail: [],
		// The Inbox was opened from More, so Back returns there.
		inboxFromMore: false,
		/** @type {null | MutationObserver} Opens the Inbox once a saving section dialog has closed. */
		inboxAfterDialog: null,
		// The section whose words the page message shows (see sectionMessage), or null.
		messageTab: null,
		lastPeopleTab: null,
		overview: null,
		overviewRaw: null,
		overviewSelfService: null,
		// The last GET assignments went wrong and there is no saved copy: "Your own week" says so.
		ownWeekFailed: false,
		// Refresh on More could not read the person's public witnessing shifts again: their count may be old.
		ownShiftsFailed: false,
		// WordPress answered, but not with the person's own week: only that one is a saved copy.
		ownWeekSaved: false,
		// "Your own week" shows all its rows, on every render.
		ownWeekOpen: readOwnWeekOpen(),
		// Whose turn the hall is, for the Overview and More, with a count that drops an answer a
		// newer one has overtaken (see readHallPlan).
		overviewHallPlan: null,
		overviewHallGeneration: 0,
		// The notices for the top of the Overview, as this person sees them, with a count of the same kind.
		overviewNotices: [],
		// The routes of the pinned notice's files that are saved on this device.
		savedNoticeFiles: new Set(),
		overviewNoticesGeneration: 0,
		// This account approves elders' notices, by the last answer with the board; and how many wait by the
		// Notice board's own list after an answer given there (see noticesWaiting), or null.
		approvesNotices: false,
		noticesLeftToApprove: null,
		// The congregation's date the Overview was last drawn for, and the last control pressed on it
		// (its data-clm-overview-control), which takes the focus back after a dialog or a redraw.
		overviewDay: "",
		overviewControl: null,
		// The person's own row last pressed on More, which takes the focus back in the same way.
		moreTarget: null,
		// What the rows of the Overview were last drawn from, by their data-clm-overview-control:
		// a part of the page that stays as it is (see placeOverview) still opens what is there now.
		overviewRows: new Map(),
		// The person's own monthly reports, for To do.
		selfReports: null,
		selfReportsGeneration: 0,
		// What this device remembers for the Overview (see emptyOverviewMarks).
		overviewMarks: emptyOverviewMarks(deviceId),
		// GET overview/admin as last answered (parseAdminNumbers), and how the last looks at it and at
		// the schedule went: "none", "loading", "answered", "failed" or, for a plugin without that
		// route, "older". See loadOverviewNumbers, whose latest run (numbersRun) is the one that counts:
		// what it reads now, and what it still has to read (names of overviewReads).
		adminNumbers: null,
		numbersRead: "none",
		scheduleRead: "none",
		numbersRun: 0,
		numbersReading: new Set(),
		numbersToRead: new Set(),
		// Those numbers may have changed since they were last asked for (see readAgainAfterChange).
		numbersStale: false,
		// Counts the reads of those numbers, which of them was the last to answer, and the last one sent
		// before each number was changed here (see adminNumber).
		numbersAsked: 0,
		numbersAnswered: 0,
		numbersChangedAt: { attendance: -1, reports: -1, notices: -1, noticesWaiting: -1 },
		// What a section opens on, from the Overview's row (see renderOpsTab): the month of Attendance and
		// the meeting to enter ({year, month, date}), and the reports to list ("missing").
		attendancePeriod: null,
		reportsFilter: "",
		// This month's hours for More ("32 of 50"), "" while not known.
		pioneerMonth: "",
		// True after a start without a connection, as needsOnlineBoot is (the Overview's own
		// saved copy is overviewFromCache: a section that failed once is not the device offline).
		offlineMode: false,
		overviewRetrying: false,
		// True after a start without a connection: only the saved sections were
		// loaded, and the rest is loaded on the first Refresh that reaches WordPress.
		needsOnlineBoot: false,
		// That start found downloaded maps: Territory stays for them until that Refresh, and
		// after it until WordPress answers whether this device's person is a territory servant.
		offlineHasMaps: false,
		// The Overview shows its saved copy, read-only (WordPress could not be reached for it).
		overviewFromCache: false,
		overviewSavedAt: null,
		schedule: null,
		// Counts the reads of the schedule, and which of them was the last to answer (see reloadSchedule).
		scheduleGeneration: 0,
		scheduleAnswered: 0,
		// The last read sent before the schedule may have changed here (see readAgainAfterChange).
		scheduleChangedAt: -1,
		scheduleFromCache: false,
		scheduleSavedAt: null,
		scheduleWeekStart: null,
		scheduleAllDates: false,
		scheduleEditMode: false,
		scheduleUndo: null,
		publisherRequests: false,
		requestsFeed: null,
		// How many notices are open by whichever said so last, the schedule or Requests (see openRequests).
		openNoticeCount: null,
		// The last read of the schedule sent before Requests brought each of those two numbers: what
		// it says of them is older (see takeRequestCount).
		requestsCountedAt: { openNoticeCount: -1, auxiliaryOpenCount: -1 },
		// Applications for auxiliary pioneer service under Requests (parseAuxiliaryPioneerApplications),
		// why they could not be shown, how many wait by the schedule's count, and a count that
		// drops the answers of a cleared shell. WordPress refused this account (403
		// auxiliary_pioneer_forbidden) until GET me is read again.
		auxiliaryApplications: null,
		auxiliaryApplicationsNote: "",
		auxiliaryOpenCount: null,
		auxiliaryGeneration: 0,
		auxiliaryPioneerRefused: false,
		// The person's own Pioneer hours or auxiliary pioneer application, opened over a section
		// ({name, tabId}), with a count that drops the answers of one that was left. WordPress
		// said the person is not a regular pioneer until GET me is read again.
		ownSection: null,
		ownSectionGeneration: 0,
		pioneerHoursRefused: false,
		portfolio: null,
		territoryFromCache: false,
		// Those downloaded maps are shown because WordPress was reached but could not say whether
		// this device's person is a territory servant (not because the device is offline).
		territoryServantUnchecked: false,
		territorySavedAt: null,
		// The type of card the list shows: "" is every card.
		territoryTypeShown: "",
		cachedTerritoryCards: [],
		offlineMapsSaving: false,
		offlineMapsProgress: "",
		requests: null,
		// GET territory-servant: set while WordPress says this device's person
		// is a territory servant, which turns on the servant routes.
		servant: null,
		// True when the last GET territory-servant failed without an answer,
		// so it is asked again on the next refresh.
		servantUnknown: false,
		// That failure was WordPress not being reached at all (the device is offline).
		servantUnreachable: false,
		// A card request was answered here since the last answer: how many wait is not known.
		cardRequestsOutdated: false,
		// Counts the reads of GET territory-servant, which of them was the last to answer, and the last one
		// sent before a card or a card request was changed here, or the tools ended (see servantAnswerIsOld).
		servantAsked: 0,
		servantAnswered: 0,
		servantChangedAt: 0,
		// The groups this device may ask a card for (GET territory-requests).
		requestGroups: [],
		opsSections: [],
		s13Year: null,
		s13Generation: 0,
		messages: null,
		hallPlan: null,
		hallGeneration: 0,
		serverCanManageFieldServiceMeetings: null,
		serverCanManageShepherding: null,
		serverCanManageGroupVisits: null,
		serverCanManageSpecialEvents: null,
		fsmBundle: null,
		fsmGeneration: 0,
		shepherdingBundle: null,
		shepherdingOverview: null,
		// The last visits as drawn ({ view, sections }), for showing a newer answer in place.
		shepherdingOverviewList: null,
		shepherdingOverviewFilters: { view: "due", group: null, query: "" },
		shepherdingSection: "calls",
		shepherdingFilter: "upcoming",
		groupVisitsBundle: null,
		groupVisitsFilter: "upcoming",
		groupVisitsGeneration: 0,
		specialEventsBundle: null,
		specialEventsFilter: "upcoming",
		connectLinksOverview: null,
		connectLinksError: null,
		createdConnectLink: null,
		appConnections: null,
		appConnectionsError: null,
		showDisconnectedDevices: false,
		detailTerritoryId: null,
		detail: null,
		previewUrls: [],
		dialog: null,
		dialogBackdrop: null,
		dialogError: null,
		dialogController: null,
		// What the open dialog drops when it goes, however it goes (see openDialog).
		dialogOnClose: null,
		loadingTab: false,
		// The schedule row shown highlighted, and the timer that ends it.
		highlight: null,
		// The section the notifications offer card tops (the first one shown once the shell had a connection).
		notificationOfferTab: null,
		lastUpdatedAt: "",
	};
	const s13Share = createAdminPdfShareController({
		defaultLabel: "Share S-13 PDF",
		preparingText: "Preparing the S-13 territory record…",
		getGeneration: () => state.s13Generation,
	});
	const hallRotaShare = createAdminPdfShareController({
		defaultLabel: "Share rota (PDF)",
		preparingText: "Preparing the rota…",
		getGeneration: () => state.hallGeneration,
	});

	// A page opened before an update holds a core without the shared controller: this shell's own copy then.
	const createOfferController = newerCoreFunction("createNotificationOfferController") || legacyNotificationOfferController;
	const notificationOfferController = createOfferController(document, webPush, {
		isMounted: () => state.mounted,
		onStart: () => {
			state.notificationOfferTab = state.activeTab;
		},
		// The card is gone, so the title has the focus: a note that has it would stay over the page.
		onMessage: (text, kind) => {
			if (kind !== "error") adminFocusSectionHeading(titleHeading);
			message(text, kind, kind === "error");
		},
		onCardCreated: (card, action) => {
			// The card's words are a publisher's; a device with no linked publisher gets only message alerts.
			if (action === "offer" && !hasScope("assignments:self")) {
				const words = card?.querySelector?.("p.clm-help");
				if (words) words.textContent = "Get an alert on this device for new notices on the notice board.";
			}
		},
		onMount: () => placeNotificationOffer(),
		onKeep: () => placeNotificationOffer(),
		onHide: (card) => card.remove(),
	});

	// The phone's own bar follows the page's top bar, which is navy only over the Overview's header.
	const browserBarObserver = typeof MutationObserver === "function"
		? new MutationObserver(() => {
			newerCoreFunction("matchBrowserBar")?.(document, content.firstElementChild?.classList.contains("clm-hero") ? "navy" : "bar");
		})
		: null;
	browserBarObserver?.observe(content, { childList: true });

	function revokePreviews() {
		for (const url of state.previewUrls) {
			try { URL.revokeObjectURL(url); } catch { /* already revoked */ }
		}
		state.previewUrls = [];
	}

	function clearSensitiveState() {
		revokePreviews();
		hideNotificationOffer();
		state.lastUpdatedAt = "";
		state.opsLoaded = null;
		clearScheduleHighlight();
		state.overview = null;
		state.overviewRaw = null;
		state.overviewSelfService = null;
		state.ownWeekFailed = false;
		state.ownWeekSaved = false;
		state.overviewHallPlan = null;
		state.overviewHallGeneration += 1;
		state.overviewNotices = [];
		state.savedNoticeFiles = new Set();
		state.overviewNoticesGeneration += 1;
		topNoticeCards?.leave();
		noticeProposals?.clear();
		noticePreviews?.clear();
		boardFileRows.clear();
		state.approvesNotices = false;
		state.noticesLeftToApprove = null;
		state.overviewDay = "";
		state.overviewControl = null;
		state.moreTarget = null;
		state.overviewRows.clear();
		state.selfReports = null;
		state.selfReportsGeneration += 1;
		state.overviewMarks = emptyOverviewMarks(null);
		state.adminNumbers = null;
		state.numbersRead = "none";
		state.scheduleRead = "none";
		state.numbersRun += 1;
		state.numbersReading.clear();
		state.numbersToRead.clear();
		cancelNumbersRedraw();
		state.numbersStale = false;
		state.numbersChangedAt = { attendance: -1, reports: -1, notices: -1, noticesWaiting: -1 };
		state.attendancePeriod = null;
		state.reportsFilter = "";
		state.pioneerMonth = "";
		state.offlineMode = false;
		state.overviewFromCache = false;
		state.overviewSavedAt = null;
		state.schedule = null;
		// An answer still on its way is not taken any more.
		state.scheduleGeneration += 1;
		state.scheduleAnswered = state.scheduleGeneration;
		state.scheduleChangedAt = -1;
		state.scheduleFromCache = false;
		state.scheduleSavedAt = null;
		state.scheduleWeekStart = null;
		state.scheduleAllDates = false;
		state.scheduleEditMode = false;
		state.scheduleUndo = null;
		state.screenTrail = [];
		state.requestsFeed = null;
		state.openNoticeCount = null;
		state.auxiliaryApplications = null;
		state.auxiliaryApplicationsNote = "";
		state.auxiliaryOpenCount = null;
		state.auxiliaryGeneration += 1;
		state.auxiliaryPioneerRefused = false;
		state.ownSection = null;
		state.ownSectionGeneration += 1;
		state.pioneerHoursRefused = false;
		state.portfolio = null;
		state.territoryFromCache = false;
		state.territorySavedAt = null;
		state.cachedTerritoryCards = [];
		state.offlineMapsSaving = false;
		state.offlineMapsProgress = "";
		state.requests = null;
		state.requestGroups = [];
		state.servant = null;
		state.servantUnknown = false;
		state.cardRequestsOutdated = false;
		s13Share.reset();
		state.s13Generation += 1;
		state.messages = null;
		state.noticeForm = null;
		state.hallPlan = null;
		hallRotaShare.reset();
		state.hallGeneration += 1;
		state.serverCanManageFieldServiceMeetings = null;
		state.serverCanManageShepherding = null;
		state.serverCanManageGroupVisits = null;
		state.serverCanManageSpecialEvents = null;
		state.fsmBundle = null;
		state.fsmGeneration += 1;
		state.shepherdingBundle = null;
		state.shepherdingOverview = null;
		state.shepherdingOverviewList = null;
		state.shepherdingOverviewFilters = { view: "due", group: null, query: "" };
		state.shepherdingSection = "calls";
		state.shepherdingFilter = "upcoming";
		state.groupVisitsBundle = null;
		state.groupVisitsFilter = "upcoming";
		state.groupVisitsGeneration += 1;
		state.specialEventsBundle = null;
		state.specialEventsFilter = "upcoming";
		state.connectLinksOverview = null;
		state.connectLinksError = null;
		state.createdConnectLink = null;
		state.appConnections = null;
		state.appConnectionsError = null;
		state.showDisconnectedDevices = false;
		state.detail = null;
		state.detailTerritoryId = null;
		state.profile = null;
		state.profileReads += 1;
		endMaintenanceView();
		state.inbox = null;
		state.inboxOpen = false;
		state.inboxFromMore = false;
		state.inboxError = "";
		state.inboxFetch = null;
		state.inboxLoadedAt = 0;
		state.inboxGeneration += 1;
		updateAdminInboxBadge();
	}

	/**
	 * Nothing answered: offline, or WordPress could not be reached in time. Unlike
	 * the saved copy's rule, a 5xx is WordPress answering, so its reason is shown.
	 */
	function isNetworkFailure(error) {
		if (!error || typeof error !== "object") return false;
		if (typeof error.status === "number") return false;
		return error instanceof TypeError ||
			error.code === "local_read_timeout" ||
			error.name === "AbortError" ||
			(typeof navigator !== "undefined" && navigator.onLine === false);
	}

	function offlineBanner(savedAtMs, detailText, title = "Offline — showing saved copy") {
		const banner = element("section", "clm-offline-banner");
		banner.setAttribute("role", "status");
		const timeLabel = savedAtMs && offline
			? offline.formatSavedCopyTime(savedAtMs)
			: "";
		banner.append(
			element(
				"p",
				"clm-offline-banner__title",
				timeLabel ? `${title} (${timeLabel})` : title
			),
			element("p", "clm-offline-banner__meta", detailText)
		);
		return banner;
	}

	function closeDialog({ restoreFocus = true } = {}) {
		const controller = state.dialogController;
		if (controller) {
			controller.close({ restoreFocus });
			return;
		}
		const onClose = state.dialogOnClose;
		state.dialogOnClose = null;
		if (state.dialogBackdrop && state.dialogBackdrop instanceof HTMLElement) state.dialogBackdrop.remove();
		if (state.dialog && state.dialog instanceof HTMLElement) state.dialog.remove();
		state.dialogBackdrop = null;
		state.dialog = null;
		state.dialogError = null;
		syncDialogOpen();
		if (onClose) onClose();
	}

	/** The page behind does not scroll while any dialog is open, this shell's or a section's. */
	function syncDialogOpen() {
		document.documentElement.classList.toggle("clm-dialog-open", document.querySelector(".clm-ops-dialog-overlay") !== null);
	}

	/**
	 * A dialog over the whole screen. Its backdrop takes the taps and scrolls
	 * that miss the dialog, so nothing under it can be pressed. A tap on the
	 * backdrop closes the dialog, but not while a change is being saved (Close
	 * is disabled then) or once something in it has been typed or chosen.
	 * What goes wrong while it is open is said inside it, above Close: the
	 * page's own message is behind the backdrop.
	 *
	 * [onClose] runs once when the dialog goes, by Close, Escape, the backdrop,
	 * another dialog, the Inbox or a disconnect: a PDF export uses it to drop a
	 * file kept for a second tap and to stop one still being prepared.
	 * dialogOptions.onCancel runs only after the person closed it themselves, by
	 * Close, Escape or the backdrop: a question goes back to the dialog it was
	 * asked from.
	 */
	function openDialog(build, onClose = null, explicitOpener = undefined, dialogOptions = {}) {
		// A dialog opened from inside another (a confirmation) keeps the first one's opener. Otherwise
		// the controller takes the button or link focused now, and nothing else (see ./core).
		const active = document.activeElement instanceof HTMLElement ? document.activeElement : null;
		const opener = explicitOpener !== undefined
			? explicitOpener
			: (state.dialogController && state.dialog instanceof HTMLElement && active && state.dialog.contains(active))
				? state.dialogController.opener
				: undefined;
		const beforeClose = typeof dialogOptions?.beforeClose === "function" ? dialogOptions.beforeClose : null;
		const onCancel = typeof dialogOptions?.onCancel === "function" ? dialogOptions.onCancel : null;
		closeDialog({ restoreFocus: false });
		const backdrop = element("div", "clm-ops-dialog-overlay");
		const overlay = element("div", "clm-app-card clm-admin-dialog");
		overlay.setAttribute("role", "dialog");
		overlay.setAttribute("aria-modal", "true");
		build(overlay);
		const cancel = element("button", "", dialogOptions?.closeLabel ?? "Close");
		cancel.type = "button";
		cancel.addEventListener("click", () => {
			if (cancel.disabled) return;
			if (beforeClose?.() === false) return;
			closeDialog({ restoreFocus: true });
			onCancel?.();
		});
		const problem = element("p", "clm-app-notice clm-app-notice--error");
		problem.setAttribute("role", "alert");
		problem.setAttribute("tabindex", "-1");
		problem.hidden = true;
		const dialogValidation = createDialogValidationState(problem, "clm-admin-dialog-alert");
		overlay.append(problem, cancel);
		backdrop.append(overlay);
		panel.append(backdrop);
		state.dialogBackdrop = backdrop;
		state.dialog = overlay;
		state.dialogError = problem;
		state.dialogValidation = dialogValidation;
		state.dialogOnClose = typeof onClose === "function" ? onClose : null;
		const heading = overlay.querySelector("h2, h3");
		if (heading instanceof HTMLElement) {
			heading.setAttribute("tabindex", "-1");
		}
		state.dialogController = mountAdminAccessibleModal({
			overlay: backdrop,
			dialog: overlay,
			host: panel,
			opener,
			initialFocus: heading instanceof HTMLElement ? heading : null,
			// Asked here, an older ./core does it too. What may close is asked again, and says nothing.
			canDismiss: () => !cancel.disabled && state.dialogBackdrop === backdrop && beforeClose?.() !== false,
			onBeforeDismiss: beforeClose ?? undefined,
			onDismiss: () => onCancel?.(),
			onClose: (closed) => {
				dialogValidation.clear();
				const finish = state.dialogBackdrop === backdrop ? state.dialogOnClose : null;
				if (state.dialogBackdrop === backdrop) {
					state.dialogOnClose = null;
					state.dialogController = null;
					state.dialogBackdrop = null;
					state.dialog = null;
					state.dialogError = null;
					state.dialogValidation = null;
				}
				syncDialogOpen();
				if (finish) finish();
				if (closed?.restoreFocus) returnFocusAfterDialog(overlay.clmReturnFocus);
			},
		});
		return overlay;
	}

	/**
	 * Take the sections' own dialogs down (they sit on the page itself: admin-web-ops.mjs
	 * mountOverlayModal). Each is told first, so its own close() runs and its Escape listener
	 * goes with it: nothing it held (a visiting speaker's contact, pasted CSV rows) stays
	 * reachable after a disconnect.
	 */
	function dismissSectionDialogs() {
		for (const overlay of document.querySelectorAll(".clm-ops-dialog-overlay")) {
			overlay.dispatchEvent(new CustomEvent("clm-ops-dialog-dismiss"));
			overlay.remove();
		}
		syncDialogOpen();
	}

	function setConnectedShell(connected) {
		if (connected) rootNode?.classList?.add("clm-app-shell--connected");
		else rootNode?.classList?.remove("clm-app-shell--connected");
		if (skipLink instanceof HTMLElement) {
			skipLink.setAttribute("href", connected ? "#clm-admin-main" : "#clm-participant-content");
		}
		if (appHeader instanceof HTMLElement) appHeader.hidden = connected;
		if (!connected) hideToast();
		notifyHostConnected?.(connected);
	}

	/** Take the sections down; the page then shows why and offers Reset. */
	function unmountSections() {
		state.mounted = false;
		activeOpsReload = null;
		clearActiveDirtyGuard();
		document.removeEventListener("visibilitychange", onVisibilityForNotificationOffer);
		stopWaitingForSectionDialog();
		browserBarObserver?.disconnect();
		if (typeof state.detachInbox === "function") state.detachInbox();
		state.detachInbox = null;
		hideToast();
		// A later shell (after pairing again) adds its own when standalone.
		if (!externalShowToast && createdLocalToast && toastNode) toastNode.remove();
		closeDialog({ restoreFocus: false });
		// Directory, Field service and the other sections open theirs on the page itself.
		dismissSectionDialogs();
		state.privacyNoticeStep?.close();
		clearSensitiveState();
		content.replaceChildren();
		nav.replaceChildren();
		newerCoreFunction("matchBrowserBar")?.(document, "");
		if (settingsActions instanceof HTMLElement) settingsActions.hidden = true;
		setConnectedShell(false);
		panel.hidden = true;
	}

	/**
	 * The connection is gone for good (see the client's refreshConnection above).
	 * The sections and everything saved go at once, not on the next start, and the
	 * section that was loading says nothing more: the page explains what happened.
	 */
	function endConnection(error) {
		if (state.connectionEnded) return;
		state.connectionEnded = true;
		forgetOverviewMarks();
		unmountSections();
		if (typeof connectionEnded === "function") {
			Promise.resolve(connectionEnded(error)).catch(() => {});
		} else {
			offline?.clearAll().catch(() => {});
			showMessage(error instanceof Error ? error.message : "This device is no longer connected.", "error", true);
		}
	}

	/*
	 * Shared fixed toast just above the bottom bar. When hosted by participant-web-app.mjs,
	 * delegates to the host's #clm-app-toast region; when mounted standalone (e.g. unit tests),
	 * manages the toast element directly with identical accessibility and dismissal rules.
	 */
	let toastNode = null;
	let toastTextNode = null;
	let toastDismissButton = null;
	let createdLocalToast = false;
	let toastTimer = null;
	let currentToastKind = "info";

	if (!externalShowToast) {
		const existingToast = document.querySelector("#clm-app-toast");
		if (existingToast instanceof HTMLElement) {
			toastNode = existingToast;
			toastTextNode = existingToast.querySelector(".clm-app-toast-text");
			toastDismissButton = existingToast.querySelector(".clm-app-toast-dismiss");
		} else {
			createdLocalToast = true;
			toastNode = element("div", "clm-app-toast clm-admin-toast");
			toastNode.id = "clm-app-toast";
			toastNode.hidden = true;
			toastNode.dataset.clmAdminToast = "1";
			// A page from before this update: its own page message is the live region, so this
			// one only shows the words, or VoiceOver would hear them twice.
			toastNode.setAttribute("aria-live", "off");
			panel.append(toastNode);
		}
		if (!(toastTextNode instanceof HTMLElement)) {
			toastTextNode = element("p", "clm-app-toast-text");
			toastNode.append(toastTextNode);
		}
		if (!(toastDismissButton instanceof HTMLElement)) {
			toastDismissButton = element("button", "clm-app-toast-dismiss", "Dismiss");
			toastDismissButton.type = "button";
			toastDismissButton.hidden = true;
			toastNode.append(toastDismissButton);
		}
		toastDismissButton.addEventListener("click", (event) => {
			event.stopPropagation();
			hideToast();
		});
		toastNode.addEventListener("click", () => {
			if (currentToastKind === "info" || currentToastKind === "success") {
				hideToast();
			}
		});
	}

	function hideToast() {
		if (externalHideToast) {
			externalHideToast();
			return;
		}
		if (toastTimer !== null) {
			const clearTimer = typeof window !== "undefined" && typeof window.clearTimeout === "function"
				? window.clearTimeout.bind(window)
				: clearTimeout;
			clearTimer(toastTimer);
			toastTimer = null;
		}
		if (toastNode) toastNode.hidden = true;
		if (toastTextNode) toastTextNode.textContent = "";
		if (toastDismissButton) {
			toastDismissButton.hidden = true;
			toastDismissButton.textContent = "";
		}
	}

	// Takes down the error note a section raised, once that section says the error is over:
	// only while the note still says it.
	function withdrawToast(text) {
		if (!text) return;
		if (externalWithdrawToast) {
			externalWithdrawToast(text);
			return;
		}
		if (externalShowToast || externalHideToast) return;
		if (toastNode && !toastNode.hidden && currentToastKind === "error" && toastTextNode?.textContent === text) hideToast();
	}

	function toast(text, kind = "success", focus = false, options = {}) {
		if (externalShowToast) {
			if (state.connectionEnded || !text) {
				hideToast();
				return;
			}
			externalShowToast(text, kind, focus, options);
			return;
		}
		hideToast();
		if (state.connectionEnded || !text || !toastNode || !toastTextNode || !toastDismissButton) return;
		const normalizedKind = kind === "success" || kind === "warning" || kind === "error" ? kind : "info";
		const persistent = normalizedKind === "error" || normalizedKind === "warning";
		currentToastKind = normalizedKind;
		toastNode.className = `clm-app-toast clm-admin-toast clm-app-notice--${normalizedKind}`;
		if (!createdLocalToast) {
			if (options.quiet) {
				toastNode.removeAttribute("role");
				toastNode.setAttribute("aria-live", "off");
			} else {
				toastNode.setAttribute("role", normalizedKind === "error" ? "alert" : "status");
				toastNode.setAttribute("aria-live", normalizedKind === "error" ? "assertive" : "polite");
			}
		}
		toastTextNode.textContent = text;
		toastDismissButton.textContent = persistent ? "Dismiss" : "";
		toastDismissButton.hidden = !persistent;
		toastNode.hidden = false;
		if (!persistent) {
			toastTimer = window.setTimeout(hideToast, 5000);
			if (toastTimer && typeof toastTimer === "object" && typeof toastTimer.unref === "function") {
				toastTimer.unref();
			}
		}
	}

	// Counts what was said, so that a background read that ends later does not take it down.
	let messagesSaid = 0;

	function message(text, kind = "info", focus = false, { passive = false, quiet = false, inDialog: preferDialog = false, control = null, related = [] } = {}) {
		if (state.connectionEnded) return;
		if (!passive) messagesSaid += 1;
		const problem = state.dialogError;
		const inDialog = problem instanceof HTMLElement && text !== "" && (kind === "error" || preferDialog);
		// What the page behind says by itself (a refresh that ended) leaves the open dialog's own message alone.
		if (problem instanceof HTMLElement && !passive) {
			const dialogKind = kind === "success" || kind === "warning" || kind === "info" ? kind : "error";
			problem.textContent = inDialog ? text : "";
			problem.className = `clm-app-notice clm-app-notice--${inDialog ? dialogKind : "error"}`;
			problem.setAttribute("role", inDialog && dialogKind !== "error" ? "status" : "alert");
			problem.hidden = !inDialog;
			state.dialogValidation?.sync(inDialog ? text : "", dialogKind, inDialog ? control : null, related);
			// Focusing it also scrolls a long dialog to it.
			if (inDialog && focus) problem.focus();
		}
		state.messageTab = null;
		if (passive) {
			if (kind === "success") markUpdated();
			// The page's announcer takes down a note left from before (an offline warning, an
			// error), except the confirmation of a change; the shell's own toast does the same.
			if (externalAnnounce) externalAnnounce(text);
			else if (text && currentToastKind !== "success") hideToast();
		} else if (!inDialog) {
			if (text) toast(text, kind, focus, { quiet });
			else hideToast();
		}
		if (!externalShowToast) {
			showMessage(text, kind, focus && !inDialog);
		}
	}

	/** Says that a change was saved in [overlay], where the page's toast can't be heard; as a toast once it is closed. */
	function sayInDialog(overlay, text) {
		const open = state.dialog === overlay;
		// Somebody who went on to the next form keeps typing there.
		const typing = open && overlay.contains(document.activeElement) && document.activeElement.matches("input, textarea, select");
		message(text, "success", open && !typing, { inDialog: open });
	}

	let busyFocusedButton = null;
	// A field of the open dialog that had the focus: a browser takes it off one that is disabled.
	let busyFocusedField = null;

	function setLocalBusy(busy) {
		state.localBusy = Boolean(busy);
		setBusyState(busy);
		if (busy) {
			const active = document.activeElement;
			if (
				active instanceof HTMLButtonElement
				&& panel.contains(active)
				&& !active.disabled
				&& !notificationOfferController.currentCard()?.contains(active)
				&& !toastNode?.contains(active)
			) {
				busyFocusedButton = active;
			}
			if (active?.matches?.("input, select, textarea") && !active.disabled && state.dialog?.contains?.(active)) busyFocusedField = active;
		}
		for (const button of panel.querySelectorAll("button")) {
			// The "Turn on notifications" card keeps its own buttons: a section that
			// redraws while it loads takes the card out and puts it back after.
			if (notificationOfferController.currentCard()?.contains(button)) continue;
			if (toastNode?.contains(button)) continue;
			if (!busy && button.dataset?.clmBoundaryDisabled === "1") continue;
			if (button instanceof HTMLButtonElement) button.disabled = busy;
		}
		// The Schedule's Edit mode switch waits too: turned while a change saves, it would draw the
		// Schedule again with its buttons on, Undo among them.
		for (const toggle of panel.querySelectorAll("[data-clm-schedule-edit-mode]")) {
			if ("disabled" in toggle) toggle.disabled = busy;
		}
		if (state.dialog instanceof HTMLElement) {
			for (const field of state.dialog.querySelectorAll("input, select, textarea")) {
				if (!("disabled" in field)) continue;
				if (busy) {
					if (!field.disabled) {
						field.dataset.clmBusyDisabled = "1";
						field.disabled = true;
					}
				} else if (field.dataset?.clmBusyDisabled === "1") {
					delete field.dataset.clmBusyDisabled;
					field.disabled = false;
				}
			}
		}
		// Keep the dialog close control usable while idle errors show.
		if (!busy && state.dialog) {
			for (const button of state.dialog.querySelectorAll("button")) {
				if (button instanceof HTMLButtonElement && button.textContent === "Close") {
					button.disabled = false;
				}
			}
		}
		if (!busy && busyFocusedField) {
			const field = busyFocusedField;
			busyFocusedField = null;
			const active = document.activeElement;
			if ((!active || active === document.body) && !field.disabled && state.dialog?.contains?.(field)) adminFocusElement(field);
		}
		if (!busy && busyFocusedButton) {
			const target = busyFocusedButton;
			busyFocusedButton = null;
			const active = document.activeElement;
			const focusLost = !active || active === document.body || active === document.documentElement;
			if (
				focusLost
				&& !state.dialog
				&& target.isConnected
				&& !target.disabled
				&& !target.hidden
				&& !target.closest?.("[hidden]")
			) {
				adminFocusElement(target);
			}
		}
	}

	function hasScope(scope) {
		return state.scopes.includes(scope);
	}

	function servantMode() {
		return state.servant?.isTerritoryServant === true;
	}

	/**
	 * GET territory-servant. Only a "not a servant" answer, a refused servant
	 * request or a missing route (older plugins) turns servant mode off; any
	 * other failure keeps what was there and asks again on the next refresh.
	 * True when a servant state was loaded just now, by this or by a later read.
	 */
	async function loadServantState(sent = null) {
		state.servantAsked += 1;
		const asked = state.servantAsked;
		let next;
		try {
			const request = sent || client.request("GET", "territory-servant", { timeoutMs: READ_TIMEOUT_MS });
			next = parseTerritoryServantState(await request);
		} catch (error) {
			if (servantAnswerIsOld(asked)) return servantMode();
			if (error?.status === 404 || serverErrorCode(error) === "territory_servant_required") {
				state.servant = null;
				servantAnswered(asked);
			} else {
				state.servantUnknown = true;
				state.servantUnreachable = isNetworkFailure(error);
			}
			return false;
		}
		if (servantAnswerIsOld(asked)) return servantMode();
		servantAnswered(asked);
		state.servant = next.isTerritoryServant ? next : null;
		return servantMode();
	}

	/** Whether the read [asked] of GET territory-servant says how it was before a later one, before a change made here, or before servant mode ended. */
	function servantAnswerIsOld(asked) {
		return asked < state.servantAnswered || asked <= state.servantChangedAt;
	}

	/**
	 * WordPress answered GET territory-servant, the read [asked]. Once a start without a
	 * connection is behind (its Refresh reached WordPress), that answer, and no longer the
	 * downloaded maps, says whether Territory is there (see computeTabs).
	 */
	function servantAnswered(asked) {
		state.servantAnswered = asked;
		state.servantUnknown = false;
		state.cardRequestsOutdated = false;
		if (!state.needsOnlineBoot) state.offlineHasMaps = false;
	}

	/** Ask again after a failed GET territory-servant ([always] for a servant too), and update the tabs. */
	async function retryServantState({ always = false } = {}) {
		if (!state.servantUnknown && !(always && servantMode())) return;
		const wasServant = servantMode();
		const mapsKeptTerritory = state.offlineHasMaps;
		const answer = loadServantState();
		const asked = state.servantAsked;
		await answer;
		if (wasServant && !servantMode()) {
			// Ended by this answer; if it was by what Maps read meanwhile, that has been said.
			if (state.servantAnswered === asked) await endServantMode();
		} else if (servantMode() !== wasServant || mapsKeptTerritory !== state.offlineHasMaps) {
			if (offline && !state.needsOnlineBoot && !state.servantUnknown) {
				// WordPress answered: the maps kept while it could not go now if it says this device's
				// person is not a territory servant, as endServantMode and recoverFromOfflineBoot do.
				await offline.pruneForScopes(state.scopes, servantMode()).catch(() => {});
			}
			computeTabs();
			renderNav();
		}
	}

	/*
	 * The sections below need WordPress's answer to load, so they wait out a start without a
	 * connection (needsOnlineBoot, until a Refresh reaches WordPress). A section that once fell
	 * back to its saved copy (the Overview, say) is not the device being offline: they stay.
	 */
	function canManageFieldServiceMeetings() {
		if (state.needsOnlineBoot) return false;
		if (!hasScope("field-service:read") || !hasScope("field-service:write")) return false;
		if (state.serverCanManageFieldServiceMeetings !== null) return state.serverCanManageFieldServiceMeetings;
		return true;
	}

	/*
	 * GET me's canManageShepherding (any active elder, plugin 0.1.235) decides first. The
	 * schedule's flag stays Coordinator-only for older apps, which offer Delete without asking,
	 * so a false there does not hide the calls from an elder who is not the Coordinator.
	 */
	function canManageShepherding() {
		if (state.needsOnlineBoot || (!hasScope("schedule:read") && !hasScope("session:self"))) return false;
		if (state.profile?.canManageShepherding === true) return true;
		if (state.serverCanManageShepherding !== null) return state.serverCanManageShepherding;
		return state.profile?.wpRole === "clm_coordinator";
	}

	function canManageGroupVisits() {
		if (state.needsOnlineBoot || !hasScope("schedule:read")) return false;
		if (state.serverCanManageGroupVisits !== null) return state.serverCanManageGroupVisits;
		return state.profile?.wpRole === "clm_coordinator" || state.profile?.wpRole === "clm_service_overseer";
	}

	function canManageSpecialEvents() {
		if (state.needsOnlineBoot || !hasScope("schedule:read")) return false;
		if (state.serverCanManageSpecialEvents !== null) return state.serverCanManageSpecialEvents;
		return state.profile?.wpRole === "clm_coordinator";
	}

	/** The linked publisher is approved for public witnessing (GET me, since plugin 0.1.308). */
	function canBookPublicWitnessing() {
		return !state.needsOnlineBoot && state.profile?.publicWitnessing === true && newerCoreFunction("createPublicWitnessingView") !== null;
	}

	/** Task cards assigned to this person, or managed by the Kingdom Hall Contact, Assistant, Coordinator or Secretary. */
	function canSeeMaintenance() {
		return !state.needsOnlineBoot && state.profile?.maintenance === true && newerCoreFunction("createMaintenanceView") !== null;
	}

	function canManageConnectLinks() {
		if (state.needsOnlineBoot || !hasScope("schedule:read")) return false;
		return state.profile?.wpRole === "clm_coordinator" || state.profile?.wpRole === "clm_secretary";
	}

	/**
	 * Every administrator device lists the phones and web apps its account may manage, as on
	 * Android; WordPress checks the account on every request. Not over a start without a
	 * connection, as the list is never saved, nor with a ./core that cannot read it.
	 */
	function canManageDevices() {
		if (state.needsOnlineBoot || newerCoreFunction("parseAppConnections") === null) return false;
		return hasScope("schedule:read") || hasScope("session:self");
	}

	/*
	 * Whether this account answers applications for auxiliary pioneer service (since plugin
	 * 0.1.240): WordPress says so in GET me and GET schedule, only for exactly the Coordinator,
	 * the Secretary or the Service Overseer, and checks again on every request. Requests then
	 * shows even on a device with no swap scope. Never over a start without a connection.
	 */
	function canDecideAuxiliaryPioneer() {
		if (state.needsOnlineBoot || state.auxiliaryPioneerRefused || !hasScope("schedule:read")) return false;
		return state.profile?.canDecideAuxiliaryPioneer === true || state.schedule?.canDecideAuxiliaryPioneer === true;
	}

	/**
	 * A number of open requests ([name]: openNoticeCount or auxiliaryOpenCount) WordPress gave
	 * Requests just now; null when one was answered or sent here and the new number is not known yet.
	 */
	function takeRequestCount(name, count) {
		state[name] = count;
		state.requestsCountedAt[name] = state.scheduleGeneration;
	}

	/**
	 * The open requests this account answers: the notices of the kinds it manages, and the
	 * applications waiting. Each number is the one WordPress sent last, whether GET schedule or
	 * Requests brought it: a list kept from an earlier visit to Requests never outlasts a newer
	 * schedule answer. count is null, not 0, while the notices are not known (the applications alone
	 * would read as all there is), and all is whether both numbers are known. Null for an account that
	 * answers no requests.
	 */
	function openRequests() {
		const withoutNotices = state.publisherRequests && state.openNoticeCount === null;
		// A schedule without the list of notices, on a device that may change parts: they could not be
		// read. Only a plugin from before GET overview/admin never sent that list to some of them.
		if (withoutNotices && state.numbersRead !== "older") return { count: null, all: false };
		const numbers = state.publisherRequests && !(withoutNotices && state.scheduleRead === "answered") ? [state.openNoticeCount] : [];
		if (canDecideAuxiliaryPioneer()) numbers.push(state.auxiliaryOpenCount);
		if (numbers.length === 0) return null;
		const known = numbers.filter((number) => number !== null);
		return {
			count: known.length > 0 ? known.reduce((sum, number) => sum + number, 0) : null,
			all: known.length === numbers.length,
		};
	}

	function computeTabs() {
		if (!canSeeMaintenance()) endMaintenanceView();
		const callsEnabled = canManageShepherding();
		const visitsEnabled = canManageGroupVisits();
		state.tabs = tabsForScopes(state.scopes, state.opsSections, {
			// After a start without a connection, the downloaded maps keep Territory until a
			// Refresh reaches WordPress and it says whether this device's person is a servant
			// (while it cannot say, the maps are kept on the device, and Territory with them).
			territoryServant: servantMode() || ((state.needsOnlineBoot || state.servantUnknown) && state.offlineHasMaps),
			publisherRequests: state.publisherRequests || canDecideAuxiliaryPioneer(),
			fieldServiceMeetings: canManageFieldServiceMeetings(),
			shepherding: callsEnabled || visitsEnabled,
			shepherdingLabel: callsEnabled ? "Shepherding" : "Group visits",
			specialEvents: canManageSpecialEvents(),
			connectPhones: canManageConnectLinks() || canManageDevices(),
			publicWitnessing: canBookPublicWitnessing(),
			maintenance: canSeeMaintenance(),
		});
	}

	/** WordPress no longer counts this device's person as a territory servant. */
	async function endServantMode() {
		state.servant = null;
		state.servantUnknown = false;
		// An answer to what was asked before this does not bring it back.
		state.servantChangedAt = state.servantAsked;
		state.requestGroups = [];
		s13Share.reset();
		state.s13Generation += 1;
		state.portfolio = null;
		state.requests = null;
		state.detail = null;
		state.detailTerritoryId = null;
		revokePreviews();
		computeTabs();
		if (offline) {
			offline.pruneForScopes(state.scopes, false).catch(() => {});
		}
		if (state.activeTab === "territory" && !state.inboxOpen) {
			const stillThere = state.tabs.some((tab) => tab.id === "territory");
			content.replaceChildren();
			if (stillThere || state.tabs.length > 0) await showTab(stillThere ? "territory" : state.tabs[0].id);
			else renderNav();
		} else {
			renderNav();
		}
		message("This device can no longer manage territories.", "error", true);
	}

	function mutationsSupported() {
		return state.schedule !== null && state.schedule.contractVersion >= 2;
	}

	/**
	 * Reads GET me, and first shows the privacy notice it asks this person to read (see
	 * showPrivacyNotice): every caller goes on only once that step has been passed.
	 * True when there was a notice to read first.
	 */
	async function syncScopesWithServer(sent = null) {
		const notice = pendingPrivacyNotice(await readProfile(sent));
		await showPrivacyNotice(notice);
		return Boolean(notice);
	}

	/** The notice a GET me answer asks for, or null (also for a page still holding an older ./core). */
	function pendingPrivacyNotice(rawProfile) {
		const pending = newerCoreFunction("pendingPrivacyNotice");
		return pending && newerCoreFunction("openPrivacyNoticeStep") ? pending(rawProfile) : null;
	}

	/**
	 * The privacy notice (contracts/fixtures/mobile-privacy-notice-v1.json) as the only thing
	 * on the page, built by ./core as the participant app shows it: the sections stay hidden
	 * until its button's request succeeds. Disconnecting from it, or the connection ending,
	 * takes the sections down and is thrown, marked so that no caller says more about it.
	 */
	async function showPrivacyNotice(notice) {
		if (!notice || !state.mounted) return;
		// One at a time: a second reader of GET me waits for the same step.
		if (state.privacyNoticeGate) return state.privacyNoticeGate;
		const gate = (async () => {
			const panelWasHidden = panel.hidden;
			const wasConnected = rootNode?.classList?.contains("clm-app-shell--connected") === true;
			closeDialog({ restoreFocus: false });
			dismissSectionDialogs();
			hideToast();
			panel.hidden = true;
			setConnectedShell(false);
			message("");
			// The page is not busy while the person reads; a caller still loading is busy again after.
			const wasBusy = rootNode?.getAttribute?.("aria-busy") === "true";
			setBusyState(false);
			const step = newerCoreFunction("openPrivacyNoticeStep")({
				element,
				host: rootNode || panel.parentNode,
				notice,
				acknowledge: (revision) => client.request("POST", coreNamespace.PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE, { body: { revision } }),
				reload: async () => {
					try {
						return pendingPrivacyNotice(await readProfile());
					} catch (error) {
						// WordPress answered, but with a profile this device may not use (its
						// responsibilities changed): that reason is shown, not "check your connection".
						// A request that never got an answer keeps the step's own wording.
						if (typeof error?.status === "number" || !(error instanceof Error) || offline?.shouldFallbackToOffline(error)
							|| error.name === "TypeError" || error.name === "AbortError") {
							throw error;
						}
						throw Object.assign(new Error(`${error.message} Disconnect this device and connect it again if this stays.`), { status: 0 });
					}
				},
				disconnect: async () => (typeof disconnect === "function" ? disconnect() : false),
			});
			state.privacyNoticeStep = step;
			const outcome = await step.done;
			state.privacyNoticeStep = null;
			if (outcome === "disconnected") {
				unmountSections();
				throw Object.assign(new Error("This device was disconnected."), { disconnectedHere: true });
			}
			if (outcome !== "acknowledged" && outcome !== "cleared") {
				throw Object.assign(new Error("This device is no longer connected."), { connectionEnded: true });
			}
			if (wasBusy) setBusyState(true);
			panel.hidden = panelWasHidden;
			if (wasConnected) setConnectedShell(true);
			// The button that had the focus went with the step: put it on the sections' title,
			// now or (at a start) as soon as the sections are shown.
			state.focusTitleAfterNotice = true;
			focusTitleAfterNotice();
		})();
		state.privacyNoticeGate = gate;
		try {
			await gate;
		} finally {
			if (state.privacyNoticeGate === gate) state.privacyNoticeGate = null;
		}
	}

	function focusTitleAfterNotice() {
		if (!state.focusTitleAfterNotice || panel.hidden || !(titleHeading instanceof HTMLElement)) return;
		state.focusTitleAfterNotice = false;
		titleHeading.setAttribute("tabindex", "-1");
		titleHeading.focus({ preventScroll: true });
	}

	/**
	 * An ordinary Refresh also asks whether a privacy notice now waits (switched on, or sent
	 * out again, while this page stayed open), as the participant app does on every refresh,
	 * and what this person may do with attendance and public witnessing now. It runs beside the section's own reload
	 * and changes nothing else: a GET me that fails, or that this device may not use, is left
	 * to the requests that follow. [asked]: see redrawOpsSection.
	 */
	async function readProfileOnRefresh({ asked = false } = {}) {
		// On Overview and More, let the quiet Inbox check finish first so GET me does not push
		// the first refresh wave past the hosting provider's four-request concurrency budget.
		if ((state.moreOpen || state.activeTab === "overview") && state.inboxFetch) {
			await state.inboxFetch.catch(() => {});
			if (!state.mounted || state.needsOnlineBoot) return;
		}
		const known = state.profile;
		state.refreshesAsked += 1;
		const turn = state.refreshesAsked;
		let profile = null;
		let notice = null;
		try {
			const rawProfile = await client.request("GET", "me", { timeoutMs: READ_TIMEOUT_MS });
			profile = validateAdminProfile(rawProfile, deviceId, getSession()?.scopes);
			notice = pendingPrivacyNotice(rawProfile);
		} catch {
			return;
		}
		if (!state.mounted || state.needsOnlineBoot) return;
		// Disconnected from the notice, or the connection ended: the page has said so.
		if (notice) await showPrivacyNotice(notice).catch(() => {});
		if (!state.mounted || state.connectionEnded || state.needsOnlineBoot || turn < state.refreshTaken) return;
		// A refused request can have had the profile read again meanwhile: that answer is newer.
		// The answer to an earlier Refresh is not.
		if (state.profile !== known && state.profile !== state.refreshedProfile) return;
		state.refreshTaken = turn;
		await takeProfileAccess(profile, asked);
	}

	/**
	 * Attendance and Public Witnessing as GET me now allows them, in the menu and on the page, and
	 * whether the elders ask for the family's emergency information, on the Overview.
	 */
	async function takeProfileAccess({ canViewAttendance, canEditAttendance, attendanceEntry, publicWitnessing, maintenance, emergencyInfoRequest }, asked) {
		const before = attendanceAccessKind(state.scopes, state.profile);
		const couldBook = canBookPublicWitnessing();
		const hadMaintenance = canSeeMaintenance();
		const askedBefore = JSON.stringify(state.profile?.emergencyInfoRequest ?? null);
		state.profile = { ...state.profile, canViewAttendance, canEditAttendance, attendanceEntry, publicWitnessing, maintenance, emergencyInfoRequest };
		state.refreshedProfile = state.profile;
		if (attendanceAccessKind(state.scopes, state.profile) !== before || canBookPublicWitnessing() !== couldBook || canSeeMaintenance() !== hadMaintenance) {
			state.opsSections = opsSectionsForScopes(state.scopes, state.profile);
			computeTabs();
			renderNav();
			drawMore();
			redrawOverview();
		} else if (JSON.stringify(emergencyInfoRequest ?? null) !== askedBefore) {
			redrawOverview();
		}
		if (await closeEndedPublicWitnessing() || await closeEndedMaintenance() || await redrawOpsSection(before, asked)) message(SECTIONS_CHANGED_MESSAGE, "info");
	}

	/**
	 * After GET me: the shifts and the names on them leave the page with the approval, at once,
	 * and not only when the page that follows has loaded. True when the page was changed.
	 */
	async function closeEndedPublicWitnessing() {
		if (canBookPublicWitnessing()) return false;
		// The bookings end with the approval.
		takeOwnShifts([]);
		if (!sectionShown("public-witnessing")) return false;
		content.replaceChildren();
		await showTab(state.tabs[0].id);
		return true;
	}

	/** The same for the task cards, which computeTabs has emptied. True when the page was changed. */
	async function closeEndedMaintenance() {
		if (canSeeMaintenance() || !sectionShown("maintenance")) return false;
		await showTab(state.tabs[0].id);
		return true;
	}

	/**
	 * After GET me: the operations section on the page goes when it is no longer this person's,
	 * and Attendance is drawn again when it was drawn for other access than now. Counts typed
	 * and not saved are asked about first, as whenever a section is left. [asked]: Refresh has
	 * put that question itself and goes on from its answer, so it is not put twice.
	 * True when the page was changed.
	 */
	async function redrawOpsSection(attendanceBefore, asked = false) {
		const id = state.activeTab;
		if (typeof id !== "string" || !id.startsWith("ops:") || !sectionShown(id)) return false;
		// Pioneer hours opened from More is not in the section behind it.
		if (state.ownSection?.fromMore) return false;
		const available = state.tabs.some((tab) => tab.id === id);
		const attendance = attendanceAccessKind(state.scopes, state.profile);
		const drawnForOther = id === "ops:attendance" && (
			attendanceBefore !== attendance
			|| (activeOpsReload?.tabId === id && activeOpsReload.attendance !== attendance)
		);
		if (available && !drawnForOther) return false;
		if (asked && leavingNeedsQuestion()) return false;
		await showTab(id, { trail: available ? state.screenTrail : [] });
		// Still there: "Stay here" was the answer.
		return !leavingNeedsQuestion();
	}

	async function readProfile(sent = null) {
		const session = getSession();
		if (!session) throw new Error("The administrator connection is unavailable.");
		const rawProfile = await (sent || client.request("GET", "me", { timeoutMs: READ_TIMEOUT_MS }));
		const profile = validateAdminProfile(
			rawProfile,
			deviceId,
			session.scopes
		);
		state.profile = profile;
		state.profileReads += 1;
		state.scopes = [...profile.scopes];
		// WordPress has just said again what this person and this account may do.
		state.auxiliaryPioneerRefused = false;
		state.pioneerHoursRefused = false;
		if (offline) {
			// In the shape validateAdminProfile reads back at a start without a connection.
			offline.saveSnapshot("participant", {
				deviceId,
				mode: "admin",
				scopes: [...profile.scopes],
				wpRole: profile.wpRole,
				wpRoleLabel: profile.wpRoleLabel,
				isAdministrator: profile.isAdministrator,
				participant: profile.participant
					? { participantId: profile.participant.participantId, displayName: profile.participant.displayName }
					: null,
			}).catch(() => {});
		}
		return rawProfile;
	}

	async function handleScopeError(error) {
		// The connection is gone, not narrowed: there is nothing to ask WordPress.
		if (state.connectionEnded || error?.connectionEnded === true) return;
		const attendanceBefore = attendanceAccessKind(state.scopes, state.profile);
		try {
			await syncScopesWithServer();
			// After a start without a connection they come with the Refresh that reaches WordPress.
			if (!state.needsOnlineBoot) {
				state.opsSections = opsSectionsForScopes(state.scopes, state.profile);
				state.publisherRequests = canShowPublisherRequests(state.scopes);
			}
			if (offline) {
				// While the territory servant answer is unknown the downloaded maps are kept: also before
				// the first Refresh after a start without a connection, while computeTabs keeps Territory for them.
				await offline.pruneForScopes(
					state.scopes,
					servantMode() || state.servantUnknown || (state.needsOnlineBoot && state.offlineHasMaps)
				).catch(() => {});
			}
			computeTabs();
			renderNav();
			if (!await closeEndedPublicWitnessing() && !await closeEndedMaintenance()) await redrawOpsSection(attendanceBefore);
			message(SECTIONS_CHANGED_MESSAGE, "error", true);
		} catch (syncError) {
			// Disconnected from the privacy notice: the page has said so.
			if (syncError?.disconnectedHere === true) return;
			if (error?.status === 401) {
				await offline?.clearAll().catch(() => {});
			}
			message(error instanceof Error ? error.message : "This device is not allowed to perform that action.", "error", true);
		}
	}

	function roleLabel() {
		if (state.profile?.wpRoleLabel) return state.profile.wpRoleLabel;
		switch (state.profile?.wpRole) {
			case "clm_coordinator": return "Coordinator";
			case "clm_service_overseer": return "Service Overseer";
			case "clm_secretary": return "Secretary";
			case "clm_group_overseer": return "Group Overseer";
			default: return state.profile?.isAdministrator ? "Administrator" : "WordPress account";
		}
	}

	const NAV_ICON_PATHS = {
		overview: "M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z",
		schedule: "M7 3v3m10-3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1z",
		territory: "M9 18 3 21V6l6-3 6 3 6-3v15l-6 3-6-3Zm0-15v15m6-12v15",
		// A clipboard with an exclamation mark, as on Android. The warning triangle is Emergency info's.
		requests: "M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M12 9.5v4.5M12 17.3v.2",
		people: "M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75",
		directory: "M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z",
		families: "M3 11.5 12 4l9 7.5M5.5 9.5V20h13V9.5M9.5 20v-5.5h5V20",
		emergency: "M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Zm0-13v6m-3-3h6",
		messages: "M4 6h16a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H8l-4 3V7a1 1 0 0 1 1-1z",
		hall: "M3 20h18M7 20v-7a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v7M12 4v7",
		"ops:field-service": "M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 12h6M9 16h4",
		"ops:attendance": "M4 19h16M7 16V9m5 7V5m5 11v-4",
		"ops:talk-details": "M12 14a3 3 0 0 0 3-3V6a3 3 0 0 0-6 0v5a3 3 0 0 0 3 3Zm5-3a5 5 0 0 1-10 0M12 16v4m-3 0h6",
		"field-service-meetings": "M8 7V3m8 4V3M4 11h16M5 5h14a1 1 0 0 1 1 1v14H4V6a1 1 0 0 1 1-1Zm4 10h2m4 0h2",
		shepherding: "M12 21s-7-4.5-9-9.5A5.4 5.4 0 0 1 12 6a5.4 5.4 0 0 1 9 5.5C19 16.5 12 21 12 21Z",
		"special-events": "M12 3l2.2 4.5 5 .7-3.6 3.5.9 5L12 14.3 7.5 16.7l.9-5L4.8 8.2l5-.7L12 3Z",
		"public-witnessing": "M5 4h14l-1 10H6L5 4Zm2 10v5m10-5v5M7 19a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Zm10 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3Z",
		maintenance: "M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76Z",
		connect: "M10 13a5 5 0 0 0 7.07 0l2.83-2.83a5 5 0 0 0-7.07-7.07L11.4 4.5M14 11a5 5 0 0 0-7.07 0L4.1 13.83a5 5 0 0 0 7.07 7.07l1.4-1.4",
		settings: "M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z",
		more: "M5 12h.01M12 12h.01M19 12h.01",
		// The person's own rows on More.
		"my-report": "M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 5h6M9 12h6M9 16h4",
		"away-dates": "M12 2.5c-.9 0-1.5.9-1.5 2v5L3 14v2l7.5-2.2V18L8 19.8v1.7l4-1 4 1v-1.7L13.5 18v-4.2L21 16v-2l-7.5-4.5v-5c0-1.1-.6-2-1.5-2Z",
		outlines: "M6 3h9l4 4v14H6V3ZM9.5 11h6M9.5 15h6",
		"pioneer-hours": "M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM12 7v5l3.5 2",
		"auxiliary-pioneer": "M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18ZM12 8v8M8 12h8",
		"my-territories": "M12 21s-6-5.2-6-10a6 6 0 1 1 12 0c0 4.8-6 10-6 10Zm0-8a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z",
		"emergency-info": "M12 4 2.5 20h19L12 4ZM12 10v4.5M12 17.3v.2",
	};

	function createNavIcon(kind, className = "clm-bottom-nav-icon") {
		if (typeof document.createElementNS !== "function") return null;
		// A section's own tab is "ops:{name}"; some icons are listed under the bare name.
		const pathData = NAV_ICON_PATHS[kind]
			|| NAV_ICON_PATHS[String(kind).replace(/^ops:/, "")]
			|| NAV_ICON_PATHS.more;
		const ns = "http://www.w3.org/2000/svg";
		const svg = document.createElementNS(ns, "svg");
		svg.setAttribute("class", className);
		svg.setAttribute("viewBox", "0 0 24 24");
		svg.setAttribute("aria-hidden", "true");
		const path = document.createElementNS(ns, "path");
		path.setAttribute("fill", "none");
		path.setAttribute("stroke", "currentColor");
		// The three dots are only as large as the line is wide.
		path.setAttribute("stroke-width", pathData === NAV_ICON_PATHS.more ? "3.6" : "2");
		path.setAttribute("stroke-linecap", "round");
		path.setAttribute("stroke-linejoin", "round");
		path.setAttribute("d", pathData);
		svg.appendChild(path);
		return svg;
	}

	/**
	 * Whether the section [tabId] is still what the shell shows. The Inbox can
	 * open from an alert or a link while a section loads (when its buttons
	 * cannot be pressed), and the Inbox or More while maps are saved, so a
	 * section's late answer draws only while this is true.
	 */
	function sectionShown(tabId) {
		return state.mounted && !state.inboxOpen && !state.moreOpen && state.activeTab === tabId;
	}

	/**
	 * A section's page message, posted only while [tabId] is still shown: a
	 * late answer must not put its words (or, for an error, the focus) on the
	 * Inbox or More the person moved to.
	 */
	function sectionMessage(tabId, text, kind = "info", focus = false, options = {}) {
		if (!sectionShown(tabId)) return;
		message(text, kind, focus, options);
		state.messageTab = tabId;
	}

	const sectionLoads = new Map();

	/** Counts a load of [tabId]. Answers whether it is still the last one: one that fails late must not go over what a later one drew. */
	function startSectionLoad(tabId) {
		const turn = (sectionLoads.get(tabId) ?? 0) + 1;
		sectionLoads.set(tabId, turn);
		return () => sectionLoads.get(tabId) === turn;
	}

	/**
	 * What [tabId] shows when it could not be loaded: why, with Try again. The note by the
	 * bottom bar ([note], when it says more) is not read out as well. [below] keeps what the
	 * section already shows. Once Try again worked, the focus goes to the page's title.
	 */
	function showSectionLoadError(tabId, words, retry, loadingText, { note = words, below = false } = {}) {
		if (!sectionShown(tabId)) return;
		const tryAgain = () => {
			// The note goes with what it was about.
			clearSectionMessage();
			return retry();
		};
		const { card, alert } = renderAdminLoadErrorState(below ? null : content, words, tryAgain, {
			doc: document,
			embedded: below,
			loadingText,
			focusTarget: () => (sectionShown(tabId) ? titleHeading : null),
		});
		if (below) {
			content.append(card);
			adminFocusElement(alert);
		}
		sectionMessage(tabId, note, "error", false, { quiet: true });
	}

	/**
	 * On the way to the Inbox or More, a section's own words leave the page
	 * message: its "Loading…" would otherwise stay, as the answer that replaces
	 * it is no longer posted there. The shell's own words stay.
	 */
	function clearSectionMessage() {
		if (state.messageTab !== null) message("", "info");
	}

	function activeTabTitle() {
		if (state.inboxOpen) return "Inbox";
		if (state.moreOpen) return "More";
		if (state.ownSection?.fromMore) return OWN_SECTION_TITLES[state.ownSection.name];
		const current = state.tabs.find((entry) => entry.id === state.activeTab);
		return current ? current.label : "Congregation Assistant";
	}

	function inboxButtonLabel(count) {
		// The participant shell's words, from ./core; a page with an older core says the same.
		const label = newerCoreFunction("inboxButtonLabel");
		if (label) return label(count);
		if (!Number.isSafeInteger(count) || count <= 0) return "Inbox";
		return count === 1 ? "Inbox, 1 unread update" : `Inbox, ${count} unread updates`;
	}

	function updateAdminInboxBadge() {
		const allowed = state.mounted && state.scopes.includes("assignments:self");
		const count = state.inbox?.unreadCount ?? 0;
		if (inboxButton instanceof HTMLElement) {
			inboxButton.hidden = !allowed;
			inboxButton.setAttribute("aria-pressed", state.inboxOpen ? "true" : "false");
			// The label is all VoiceOver reads, so it carries the unread count the badge shows.
			inboxButton.setAttribute("aria-label", inboxButtonLabel(count));
		}
		if (inboxBadge instanceof HTMLElement) {
			const badgeFn = newerCoreFunction("formatInboxBadge");
			const text = badgeFn
				? badgeFn(count)
				: (Number.isSafeInteger(count) && count > 0 ? (count > 99 ? "99+" : String(count)) : "");
			inboxBadge.setAttribute("aria-hidden", "true");
			inboxBadge.textContent = text;
			inboxBadge.hidden = !allowed || text === "";
		}
	}

	function markUpdated() {
		state.lastUpdatedAt = `Updated ${new Intl.DateTimeFormat(undefined, { hour: "numeric", minute: "2-digit" }).format(new Date())}`;
		renderStatus();
	}

	function renderStatus() {
		if (titleHeading instanceof HTMLElement) {
			titleHeading.textContent = activeTabTitle();
		}
		const openerStep = !state.inboxOpen && !state.moreOpen && !state.ownSection?.fromMore
			? screenTrailOpenerStep(state.screenTrail, state.activeTab, state.tabs)
			: null;
		const backToMore = !state.inboxOpen && !state.moreOpen && (
			state.ownSection?.fromMore === true
			|| (!openerStep && screenTrailFromMore(state.screenTrail, state.activeTab, state.tabs))
		);
		const openerTab = openerStep ? state.tabs.find((tab) => tab.id === openerStep.from) : null;
		const backTitle = openerTab ? openerTab.label : (backToMore ? "More" : "");
		if (backButton instanceof HTMLElement) {
			const nextHidden = !state.inboxOpen && !openerStep && !backToMore;
			const backWasFocused = document.activeElement === backButton;
			backButton.hidden = nextHidden;
			if (nextHidden && backWasFocused) {
				adminFocusSectionHeading(titleHeading);
			}
			const back = state.inboxOpen ? "" : (backTitle || "More");
			if (backLabel instanceof HTMLElement) {
				backLabel.textContent = back || "Back";
			}
			// The word is not shown beside the arrow on the narrowest phones.
			backButton.setAttribute("aria-label", back ? `Back to ${back}` : "Back");
		}
		if (settingsActions instanceof HTMLElement) {
			settingsActions.hidden = state.inboxOpen || state.moreOpen || state.activeTab !== "settings";
		}
		updateAdminInboxBadge();
		if (!(statusLine instanceof HTMLElement)) return;
		const about = state.schedule?.congregationName || state.portfolio?.congregationName || `Signed in as ${roleLabel()}`;
		const updated = state.lastUpdatedAt ? ` \u00B7 ${state.lastUpdatedAt}` : "";
		// A live region: the same words are not said again.
		if (statusLine.textContent === about + updated) return;
		// The time is left out whole where the bar has no room for it.
		statusLine.replaceChildren(element("span", "", about), element("span", "clm-topbar-sub-extra", updated));
	}

	function renderNav() {
		const restoreFocus = adminPreserveContainedFocus(
			nav,
			(el) => el.closest?.("button[data-clm-admin-view]")?.dataset?.clmAdminView ?? el.dataset?.clmAdminView ?? null,
			(key, host) => [...host.querySelectorAll("button")].find((btn) => btn.dataset?.clmAdminView === key) || null,
			() => adminFocusSectionHeading(titleHeading)
		);
		nav.replaceChildren();
		for (const entry of groupedAdminNavSlots(state.tabs)) {
			const button = element("button", "");
			button.type = "button";
			button.dataset.clmAdminView = entry.id;
			const icon = createNavIcon(entry.icon);
			if (icon) button.append(icon);
			button.append(element("span", "clm-bottom-nav-label", entry.label));
			// Pioneer hours opened from More belongs there, whatever section is behind it.
			const inMore = state.moreOpen || state.ownSection?.fromMore === true;
			const selected = !state.inboxOpen && (entry.id === "slot:more"
				? inMore || entry.tabs.some((tab) => tab.id === state.activeTab)
				: !inMore && entry.tabs.some((tab) => tab.id === state.activeTab));
			button.setAttribute("aria-current", selected ? "page" : "false");
			if (selected) button.classList.add("is-active");
			button.addEventListener("click", () => {
				if (entry.id === "slot:more") {
					renderMoreTab();
					return;
				}
				if (entry.id === "slot:people") {
					const target = state.lastPeopleTab && entry.tabs.some((tab) => tab.id === state.lastPeopleTab)
						? state.lastPeopleTab
						: entry.tabs[0].id;
					showTab(target);
					return;
				}
				showTab(entry.tabs[0].id);
			});
			nav.append(button);
		}
		renderStatus();
		restoreFocus();
	}

	function renderMoreTab({ skipDirtyGuard = false } = {}) {
		if (!skipDirtyGuard && leavingNeedsQuestion()) {
			confirmBeforeLeavingDirtySection().then((ok) => {
				if (ok && state.mounted) renderMoreTab({ skipDirtyGuard: true });
			});
			return;
		}
		clearActiveDirtyGuard();
		// A dialog belongs to the section it was opened in.
		closeDialog({ restoreFocus: false });
		if (!state.moreOpen) readAgainAfterChange(CHANGED_IN[state.activeTab], { left: true });
		state.inboxOpen = false;
		state.moreOpen = true;
		state.screenTrail = [];
		state.inboxFromMore = false;
		state.attendancePeriod = null;
		state.reportsFilter = "";
		state.moreTarget = null;
		state.ownSection = null;
		state.ownSectionGeneration += 1;
		clearSectionMessage();
		renderNav();
		drawMore();
		if (typeof window.scrollTo === "function") window.scrollTo(0, 0);
		readForMore();
	}

	/** More's rows, drawn again as what they say comes in; the row in use keeps the focus. */
	function drawMore() {
		if (!state.mounted || !state.moreOpen || state.inboxOpen) return;
		state.overviewDay = congregationToday();
		const groups = moreGroups();
		const nodes = [
			// After a start without a connection most sections are not here, and the page says why.
			...(state.offlineMode ? [offlineBanner(null, "Some sections are not shown. Reconnect and refresh to see everything.", "You are offline")] : []),
			coreDrawsOverview ? moreMenuGroups(document, groups) : plainMoreMenu(groups),
		];
		// Nothing new: a tap on its way is not lost on a row that has just been replaced.
		if (nodes.length === content.children.length && nodes.every((node, index) => node.isEqualNode(content.children[index]))) return;
		const focused = content.contains(document.activeElement) ? document.activeElement.dataset.clmMoreTarget : undefined;
		content.replaceChildren(...nodes);
		if (state.localBusy) setLocalBusy(true);
		if (focused !== undefined) focusMoreRow(focused);
	}

	function focusMoreRow(target) {
		const row = [...content.querySelectorAll("[data-clm-more-target]")].find((node) => node.dataset.clmMoreTarget === target);
		if (row) adminFocusElement(row);
		else adminFocusSectionHeading(titleHeading);
	}

	/**
	 * More's groups: every section without a slot in the bar, under what it is about, and what is the
	 * person's own. A row says how things stand only where that is known (never 0, or "None", for
	 * what WordPress has not said), and never names anyone.
	 */
	function moreGroups() {
		const tabs = new Map(groupedAdminNavSlots(state.tabs).find((slot) => slot.id === "slot:more")?.tabs.map((tab) => [tab.id, tab]));
		const sections = (...ids) => ids.flatMap((id) => {
			const tab = tabs.get(id);
			if (!tab) return [];
			tabs.delete(id);
			return [{
				target: id,
				label: id === "ops:field-service" ? "Reports" : tab.label,
				...moreStatus(id),
				icon: moreIcon(id),
				onClick: () => showTab(id, { fromMore: true, focusTitle: true }),
			}];
		});
		const meetings = sections("requests", "ops:talk-details", "ops:attendance", "special-events");
		const service = sections("ops:field-service", "field-service-meetings", "public-witnessing");
		const app = sections("connect", "settings");
		return [
			{ title: "Meetings", rows: meetings },
			{ title: "Field service", rows: service },
			// Whatever has no place of its own is here too, so no section can be left out.
			{ title: "Congregation", rows: sections("messages", "hall", "maintenance", "shepherding", ...tabs.keys()) },
			{ title: "For you", rows: ownMoreRows() },
			{ title: "This app", rows: app },
		];
	}

	/** What a row of More says at its end, or nothing. Numbers, days and the group whose turn it is; no people. */
	function moreStatus(id) {
		const today = congregationToday();
		// Changed here since the schedule was read: no date until it is read again.
		const schedule = scheduleOutdated() ? null : state.schedule;
		const from = (dates) => dates.filter((date) => date >= today).sort()[0];
		if (id === "requests") {
			const requests = openRequests();
			if (requests?.count > 0) return { status: `${requests.count} waiting`, amber: true };
			return { status: requests?.count === 0 && requests.all ? "None waiting" : "" };
		}
		if (id === "ops:attendance") {
			return adminNumber("attendance")?.toEnter > 0 ? { status: "To enter", amber: true } : {};
		}
		if (id === "ops:field-service") {
			const reports = adminNumber("reports");
			return { status: reports ? `${reports.received} of ${reports.expected} in` : "" };
		}
		if (id === "public-witnessing") {
			const overview = ownWeekIsSaved() ? null : ownOverview();
			const shifts = overview ? overviewExtras(state.overviewRaw, overview.today, overview.to).witnessingShifts : [];
			return { status: newerCoreFunction("witnessingShiftsStatus")?.(shifts, today) ?? "" };
		}
		if (id === "messages") {
			const waiting = noticesWaiting();
			if (waiting > 0) return { status: `${waiting} waiting`, amber: true };
			const notices = adminNumber("notices");
			return { status: notices ? (notices.showing > 0 ? `${notices.showing} up now` : "None up now") : "" };
		}
		if (id === "ops:talk-details") {
			const next = from((schedule?.publicTalks ?? []).filter((talk) => talk.status !== "cancelled" && !talk.weekendCancelled && !talk.displacedByVisit).map((talk) => talk.date));
			return { status: next ? dayAndMonth(next) : "" };
		}
		if (id === "special-events") {
			// One that has started counts from today.
			const next = from((schedule?.specialEvents ?? []).filter((event) => event.endDate >= today)
				.map((event) => (event.startDate > today ? event.startDate : today)));
			return { status: next ? dayAndMonth(next) : "" };
		}
		if (id === "hall") {
			// The plan may have been read in an earlier week.
			const plan = state.overviewHallPlan;
			const thisWeek = plan && [plan.thisWeek, adminWeekStart(today)].sort()[1];
			return { status: plan?.weeks.find((week) => week.weekStart === thisWeek)?.cleaning?.label ?? "" };
		}
		return {};
	}

	/** The icon of a row on More; the notice board, hall cleaning and My report share the Overview's icons. */
	function moreIcon(target) {
		const shared = { messages: "notice", hall: "cleaning", "my-report": "report" }[target];
		return shared && coreDrawsOverview ? overviewIcon(document, shared, "clm-more-icon") : createNavIcon(target, "clm-more-icon");
	}

	/** What is the linked person's own on More. None of it works from a saved copy. */
	function ownMoreRows() {
		if (!hasScope("assignments:self") || state.offlineMode) return [];
		const row = (target, label, status, open) => ({
			target,
			label,
			status,
			icon: moreIcon(target),
			onClick: (button) => {
				state.moreTarget = target;
				// As in overviewControl: Safari gives a tapped button no focus.
				button.focus({ preventScroll: true });
				open();
			},
		});
		// The saved Overview says nothing about what WordPress offers now; the others need no word of it.
		const live = !ownWeekIsSaved();
		const ownSections = ownSectionNames();
		return [
			row("my-report", "My report", "", () => openAdminSelfReportDialog()),
			...(live && state.overviewSelfService?.awayDates ? [row("away-dates", "Away dates", "", () => openAwayDatesDialog())] : []),
			...(live && ownOutlinesOffered() ? [row("outlines", "Talk outlines", "", () => openAdminMyOutlinesDialog())] : []),
			...(ownSections.includes("pioneer-hours")
				? [row("pioneer-hours", OWN_SECTION_TITLES["pioneer-hours"], state.pioneerMonth, () => openOwnSection("pioneer-hours", { fromMore: true }))]
				: []),
			...(ownSections.includes("auxiliary-pioneer")
				? [row("auxiliary-pioneer", OWN_SECTION_TITLES["auxiliary-pioneer"], "", () => openOwnSection("auxiliary-pioneer", { fromMore: true }))]
				: []),
			...(ownTerritoriesOffered() ? [row("my-territories", "My territory cards", "", () => openMyTerritoriesDialog())] : []),
			row("emergency-info", "Emergency info", "Your family", () => openAdminSelfEmergencyDialog()),
		];
	}

	/** More on a page that still holds an older ./core (see coreDrawsOverview): the same rows in one list. */
	function plainMoreMenu(groups) {
		const list = element("div", "clm-more-list");
		for (const { target, label, status, icon, onClick } of groups.flatMap((group) => group.rows)) {
			const button = element("button", "clm-more-item");
			button.type = "button";
			button.dataset.clmMoreTarget = target;
			if (icon) button.append(icon);
			button.append(
				element("span", "clm-more-item-label", [label, status].filter(Boolean).join(", ")),
				element("span", "clm-more-item-chevron", "\u203A")
			);
			button.addEventListener("click", () => onClick(button));
			list.append(button);
		}
		return list;
	}

	/** What More says that has not been read yet, or may have changed since; the page is up meanwhile. */
	function readForMore() {
		readPioneerMonth().catch(() => {});
		readMissingNumbers();
	}

	/** The person's own week is not there, or only as a saved copy: More then lacks some of its rows. */
	function ownWeekMissing() {
		return hasScope("assignments:self") && (state.overview === null || state.ownWeekFailed || ownWeekIsSaved());
	}

	/** Whose turn it is at the hall is not there, on an account that More has the row for. */
	function hallPlanMissing() {
		return state.overviewHallPlan === null && coreDrawsOverview && state.tabs.some((tab) => tab.id === "hall");
	}

	function readMissingNumbers() {
		const reading = state.numbersReading;
		const names = [];
		if (ownWeekMissing() && !reading.has("ownWeek")) names.push("ownWeek");
		// One sent after the change is the answer to wait for.
		const scheduleOnItsWay = reading.has("schedule") && state.scheduleGeneration > state.scheduleChangedAt;
		if (hasScope("schedule:read") && (state.scheduleRead !== "answered" || scheduleOutdated()) && !scheduleOnItsWay) names.push("schedule");
		if (state.numbersStale || (!["answered", "older"].includes(state.numbersRead) && !reading.has("numbers"))) names.push("numbers");
		if (hallPlanMissing() && !reading.has("hall")) names.push("hall");
		if (names.length === 0) return;
		if (reading.size === 0) {
			loadOverviewNumbers(names).catch(() => {});
		} else {
			// The run under way reads them as well.
			for (const name of names) state.numbersToRead.add(name);
		}
	}

	/** What the Overview and More say that is changed in a section: a number of GET overview/admin, or the schedule. */
	const CHANGED_IN = {
		"ops:attendance": "attendance",
		"ops:field-service": "reports",
		messages: "notices",
		"ops:talk-details": "schedule",
		"special-events": "schedule",
	};

	/** Whether everything More speaks of has been read. */
	function moreIsComplete() {
		return (!hasScope("schedule:read") || state.scheduleRead === "answered")
			&& ["answered", "older"].includes(state.numbersRead)
			&& !ownWeekMissing()
			&& !(state.ownShiftsFailed && canBookPublicWitnessing())
			&& !hallPlanMissing();
	}

	/**
	 * [what] (see CHANGED_IN, or the "hall" plan, or the "applications" the schedule counts) was changed
	 * here, or its section was only [left], where it may have been: it is read again now on the Overview
	 * or More, else when either opens. What was changed here is not shown as it was until then (see
	 * adminNumber).
	 */
	function readAgainAfterChange(what, { left = false } = {}) {
		if (what === undefined) return;
		if (what === "schedule" || what === "applications") {
			state.scheduleChangedAt = state.scheduleGeneration;
			// Whose part it is decides which notices are open.
			if (what === "schedule" && !left) takeRequestCount("openNoticeCount", null);
		} else if (what === "hall") {
			state.overviewHallPlan = null;
			state.overviewHallGeneration += 1;
		} else {
			state.numbersStale = true;
			if (!left) state.numbersChangedAt[what] = state.numbersAsked;
		}
		const more = state.moreOpen && !state.inboxOpen;
		if (!more && !sectionShown("overview")) return;
		readMissingNumbers();
		if (left) return;
		if (more) drawMore();
		else redrawOverview();
	}

	/** Whether a number of GET overview/admin was changed here since the one on the page was asked for. */
	function numberOutdated(name) {
		return state.numbersAnswered <= state.numbersChangedAt[name];
	}

	/** A number of GET overview/admin ("attendance", "reports" or "notices"), or null when it is not known. */
	function adminNumber(name) {
		return numberOutdated(name) ? null : state.adminNumbers?.[name] ?? null;
	}

	/**
	 * How many elders' notices wait for this account to approve them: after an answer given here by the
	 * list it came with, until WordPress has counted again. Null when that is not known, for everybody
	 * who approves none, and on a page whose older ./core cannot show them.
	 */
	function noticesWaiting() {
		if (noticeProposals === null) return null;
		return (numberOutdated("noticesWaiting") ? state.noticesLeftToApprove : state.adminNumbers?.notices?.waiting) ?? null;
	}

	/** Whether the schedule may have changed here since the one on the page was asked for. */
	function scheduleOutdated() {
		return state.scheduleAnswered <= state.scheduleChangedAt;
	}

	/** This month's hours for a pioneer's row on More, read each time it opens; not known when WordPress does not answer. */
	async function readPioneerMonth() {
		const words = newerCoreFunction("pioneerMonthText");
		if (words === null || !ownSectionNames().includes("pioneer-hours")) return;
		const { profileReads } = state;
		let status = "";
		let refused = false;
		try {
			status = words(await client.request("GET", "pioneer-hours", {
				query: ownPioneerHoursAuxiliary() ? { auxiliary: "1" } : ownPioneerHoursTotals() ? { totals: "1" } : {},
				timeoutMs: READ_TIMEOUT_MS,
			}));
		} catch (error) {
			refused = serverErrorCode(error) === "pioneer_hours_forbidden";
		}
		// Disconnected meanwhile, or GET me was read again.
		if (state.profileReads !== profileReads) return;
		state.pioneerMonth = status;
		if (refused) state.pioneerHoursRefused = true;
		drawMore();
	}

	function renderPeopleSwitcher(activeId) {
		const hasDirectory = state.tabs.some((tab) => tab.id === "ops:directory");
		const hasFamilies = state.tabs.some((tab) => tab.id === "ops:families");
		const hasEmergency = state.tabs.some((tab) => tab.id === "ops:emergency");
		const items = [
			hasDirectory ? { id: "ops:directory", label: "Directory" } : null,
			hasFamilies ? { id: "ops:families", label: "Families" } : null,
			hasEmergency ? { id: "ops:emergency", label: "Emergency" } : null,
		].filter(Boolean);
		if (items.length < 2) return null;
		// Each as wide as its word, and on another row when they do not fit side by side.
		const switcher = element("div", "clm-ops-segmented clm-ops-segmented--fit clm-people-switcher");
		switcher.setAttribute("role", "group");
		switcher.setAttribute("aria-label", "People sections");
		for (const item of items) {
			const button = element("button", "", item.label);
			button.type = "button";
			button.setAttribute("aria-pressed", item.id === activeId ? "true" : "false");
			button.addEventListener("click", () => {
				if (item.id !== activeId) showTab(item.id, { focusTitle: true });
			});
			switcher.append(button);
		}
		return switcher;
	}

	function renderSettingsTab() {
		const connection = element("section", "clm-settings-card");
		connection.append(
			element("h2", "clm-section-title", "Secure connection"),
			element("p", "", `Signed in as ${roleLabel()}.`)
		);
		if (state.profile?.participant?.displayName) {
			connection.append(element("p", "", `Linked to ${state.profile.participant.displayName}.`));
		}
		const congregation = state.schedule?.congregationName || state.portfolio?.congregationName;
		if (congregation) {
			connection.append(element("p", "", congregation));
		}
		if (appVersion) {
			connection.append(element("p", "clm-help", `App version ${appVersion}`));
		}

		const textScaleCard = element("section", "clm-settings-card");
		textScaleCard.append(
			element("h2", "clm-section-title", "Text size"),
			element("p", "clm-help", "Adjust how large text appears across the app on this device.")
		);
		const switcher = element("div", "clm-text-scale-switcher");
		switcher.setAttribute("role", "group");
		switcher.setAttribute("aria-label", "Text size");
		const activeScale = getTextScale();
		for (const option of textScales) {
			const button = element("button", "", option.label);
			button.type = "button";
			button.dataset.clmTextScale = option.id;
			button.setAttribute("aria-pressed", option.id === activeScale ? "true" : "false");
			button.addEventListener("click", () => {
				// Mark the choice in place, so the tapped button keeps the focus.
				setTextScale(option.id);
				const chosen = getTextScale();
				for (const other of switcher.querySelectorAll("button")) {
					other.setAttribute("aria-pressed", other.dataset.clmTextScale === chosen ? "true" : "false");
				}
			});
			switcher.append(button);
		}
		textScaleCard.append(switcher);

		const cards = [connection, textScaleCard];
		if (offline) {
			const storageCard = element("section", "clm-settings-card");
			storageCard.append(
				element("h2", "clm-section-title", "Storage and offline copy"),
				element(
					"p",
					"clm-help",
					"Keeps an encrypted copy of your Overview (your assignments, your group\u2019s meetings for field service and group visits), the schedule and the territory maps you download, for viewing offline. Shepherding visits, emergency information, field service reports, the directory and attendance are never saved. Of the notices only the files of the pinned one are, so that they show sooner. Turning this off erases the copy and the maps."
				)
			);
			const toggleRow = element("label", "clm-storage-toggle");
			const checkbox = document.createElement("input");
			checkbox.type = "checkbox";
			checkbox.checked = offline.isEnabled();
			toggleRow.append(checkbox, document.createTextNode(" Keep a saved copy for offline viewing"));
			storageCard.append(toggleRow);

			const statsLine = element("p", "clm-help", "Checking saved storage…");
			storageCard.append(statsLine);

			const actions = element("div", "clm-storage-actions");
			const clearCopyBtn = element("button", "", "Clear saved copy");
			clearCopyBtn.type = "button";
			const clearMapsBtn = element("button", "", "Delete downloaded maps");
			clearMapsBtn.type = "button";
			actions.append(clearCopyBtn, clearMapsBtn);
			storageCard.append(actions);

			const refreshStats = () => {
				offline.stats().then(
					(stats) => {
						if (!state.mounted) return;
						statsLine.textContent = `Saved copy: ${offline.formatBytes(stats.snapshotBytes)} \u00B7 Downloaded maps: ${stats.mapCount} (${offline.formatBytes(stats.mapBytes)})`;
					},
					() => {
						if (state.mounted) statsLine.textContent = "Saved storage details unavailable.";
					}
				);
			};
			refreshStats();

			const disableOfflineCopyBody = (stats) => {
				if (!stats) {
					return "Turning off offline copy erases your saved copy and any downloaded territory maps from this device. Getting them back needs a network connection.";
				}
				const hasCopy = stats.snapshotBytes > 0;
				const hasMaps = stats.mapCount > 0 || stats.mapBytes > 0;
				const copyPart = hasCopy ? `your saved copy (${offline.formatBytes(stats.snapshotBytes)})` : "";
				const mapsPart = hasMaps
					? (stats.mapCount > 0
						? `${stats.mapCount === 1 ? "1 downloaded territory map" : `${stats.mapCount} downloaded territory maps`} (${offline.formatBytes(stats.mapBytes)})`
						: `downloaded territory maps (${offline.formatBytes(stats.mapBytes)})`)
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
			checkbox.addEventListener("change", () => {
				const nextEnabled = checkbox.checked;
				if (nextEnabled) {
					offline.setEnabled(true).then(
						() => {
							checkbox.checked = offline.isEnabled();
							refreshStats();
							message("Offline copy enabled.", "success");
						},
						() => {
							checkbox.checked = offline.isEnabled();
							message("Could not update offline copy setting.", "error", true);
						}
					);
					return;
				}
				// Keep checked until storage stats confirm nothing is stored or the user confirms erasure.
				checkbox.checked = true;
				if (checkingDisableOffline) return;
				checkingDisableOffline = true;
				offline.stats().then(
					(stats) => stats,
					() => null
				).then((stats) => {
					checkingDisableOffline = false;
					// Settings was left meanwhile: nothing was turned off, and no question opens elsewhere.
					if (!state.mounted || !checkbox.isConnected) return;
					const hasStoredData = stats === null || stats.snapshotBytes > 0 || stats.mapCount > 0 || stats.mapBytes > 0;
					if (!hasStoredData) {
						offline.setEnabled(false).then(
							() => {
								checkbox.checked = offline.isEnabled();
								refreshStats();
								message("Offline copy turned off.", "success");
							},
							() => {
								checkbox.checked = offline.isEnabled();
								message("Could not update offline copy setting.", "error", true);
							}
						);
						return;
					}
					openConfirmDialog({
						title: "Turn off offline copy?",
						body: disableOfflineCopyBody(stats),
						confirmLabel: "Turn off and erase",
						danger: true,
						opener: checkbox,
						onConfirm: () => offline.setEnabled(false).then(
							() => {
								checkbox.checked = offline.isEnabled();
								closeDialog();
								refreshStats();
								message("Offline copy turned off. The saved copy and downloaded maps were erased.", "success");
							},
							() => {
								checkbox.checked = offline.isEnabled();
								message("Could not update offline copy setting.", "error", true);
							}
						),
					});
				});
			});

			// Both ask first: one tap would otherwise erase maps that take a connection to get back.
			clearCopyBtn.addEventListener("click", () => {
				openConfirmDialog({
					title: "Clear saved copy?",
					body: "The saved Overview and schedule are erased from this device. They are saved again the next time they load.",
					confirmLabel: "Clear saved copy",
					onConfirm: () => offline.clearSnapshots().then(
						() => {
							closeDialog();
							refreshStats();
							message("Saved offline copy cleared.", "success");
						},
						() => message("Could not clear saved copy.", "error", true)
					),
				});
			});

			clearMapsBtn.addEventListener("click", () => {
				openConfirmDialog({
					title: "Delete downloaded maps?",
					body: "Every territory map saved on this device is deleted. Saving them again needs a connection.",
					confirmLabel: "Delete downloaded maps",
					danger: true,
					onConfirm: () => offline.clearMaps().then(
						() => {
							closeDialog();
							refreshStats();
							message("Downloaded territory maps deleted.", "success");
						},
						() => message("Could not delete downloaded maps.", "error", true)
					),
				});
			});

			cards.push(storageCard);
		}

		// Assignment reminders, report reminders and the Inbox are a publisher's own: they need the
		// account's linked publisher, which is what gives a device its own-assignments permission.
		const linkedToPublisher = hasScope("assignments:self");
		// A page opened before an update holds a core without the shared card: this shell's own copy then.
		const buildNotificationsCard = newerCoreFunction("notificationsSettingsCard") || legacyNotificationsSettingsCard;
		const notes = buildNotificationsCard(document, webPush, {
			introText: linkedToPublisher
				? "Receive an alert when a new notice is posted on the notice board, an assignment is due soon, your inbox has a new update, or your monthly field service report is due. An alert can name your new assignment and its date, or the title of a new notice. Your device’s settings decide what shows while it is locked."
				: "Receive an alert when a new notice is posted on the notice board.",
			linkedToPublisher,
			isMounted: () => state.mounted,
			onMessage: (text, kind, focus) => message(text, kind, focus),
			onRerender: () => {
				if (sectionShown("settings")) renderSettingsTab();
			},
			// Turned on here, or refused here (which rests the card): the first section no longer offers them.
			onEnabled: () => hideNotificationOffer(),
			onBlocked: () => hideNotificationOffer(),
		});
		cards.push(notes);

		content.replaceChildren(...cards);
	}

	/**
	 * The Settings Notifications card as this shell drew it before ./core shared
	 * notificationsSettingsCard, for a page opened before an update: that page keeps its older
	 * core, which lacks it (see newerCoreFunction). Takes the core builder's arguments.
	 */
	function legacyNotificationsSettingsCard(doc, push, { introText, linkedToPublisher, isMounted, onMessage, onRerender, onEnabled, onBlocked }) {
		const notes = element("section", "clm-settings-card");
		notes.append(
			element("h2", "clm-section-title", "Notifications"),
			element("p", "clm-help", introText)
		);
		if (!linkedToPublisher) {
			const unlinkedNote = element(
				"p",
				"clm-help",
				"This device is not linked to a publisher, so it gets no assignment or report reminders, and it has no Inbox."
			);
			unlinkedNote.dataset.clmPushUnlinked = "1";
			notes.append(unlinkedNote);
		}
		if (!push) {
			notes.append(element("p", "clm-help", "Push notifications are unavailable in this web shell."));
			return notes;
		}
		if (!push.isSupported()) {
			notes.append(
				element(
					"p",
					"",
					push.isStandalone()
						? "Push notifications are not available in this browser."
						: "Add Congregation Assistant to your Home Screen first (iOS/iPadOS 16.4+), then open it from the Home Screen icon to enable notifications."
				)
			);
			return notes;
		}
		if (push.permission() === "denied") {
			notes.append(
				element(
					"p",
					"clm-app-notice clm-app-notice--error",
					// A page from before 0.1.226 has no blockedMessage: it was only ever this.
					typeof push.blockedMessage === "function"
						? push.blockedMessage()
						: "Notifications are blocked for this app. Re-enable them in your device Settings app under Notifications."
				)
			);
			return notes;
		}
		const pushStatusLine = element("p", "clm-notification-status", "Checking notification status…");
		const controls = element("div", "");
		notes.append(pushStatusLine, controls);
		// The controls are rebuilt only when notifications go on or off. moveFocus then puts the
		// keyboard and VoiceOver focus on the control that took the place of the one just used.
		const renderPushState = (pushStatus, moveFocus = false) => {
			if (!isMounted()) return;
			controls.replaceChildren();
			if (pushStatus.subscribed) {
				pushStatusLine.textContent = "Notifications are on for this device.";
				const msgRow = element("label", "clm-storage-toggle");
				const msgBox = doc.createElement("input");
				msgBox.type = "checkbox";
				msgBox.checked = pushStatus.notifyMessages;
				msgBox.dataset.clmPushMessages = "1";
				msgRow.append(msgBox, doc.createTextNode(" Notice board"));

				const asgRow = element("label", "clm-storage-toggle");
				const asgBox = doc.createElement("input");
				asgBox.type = "checkbox";
				asgBox.checked = pushStatus.notifyAssignments;
				asgBox.dataset.clmPushAssignments = "1";
				asgRow.append(asgBox, doc.createTextNode(" Upcoming assignment reminders"));

				const inboxRow = element("label", "clm-storage-toggle");
				const inboxBox = doc.createElement("input");
				inboxBox.type = "checkbox";
				inboxBox.checked = pushStatus.notifyInbox !== false;
				inboxBox.dataset.clmPushInbox = "1";
				inboxRow.append(inboxBox, doc.createTextNode(" Inbox updates"));

				const reportsRow = element("label", "clm-storage-toggle");
				const reportsBox = doc.createElement("input");
				reportsBox.type = "checkbox";
				reportsBox.checked = pushStatus.notifyReports !== false;
				reportsBox.dataset.clmPushReports = "1";
				reportsRow.append(reportsBox, doc.createTextNode(" Monthly field service report reminders"));
				// The choice is kept either way; nothing is sent while the congregation switch is off.
				const reportsOffNote = pushStatus.reportRemindersAvailable === false
					? element("p", "clm-help", "Your congregation has not turned on report reminders, so none are sent for now.")
					: null;
				if (reportsOffNote) reportsOffNote.dataset.clmPushReportsOff = "1";

				// What WordPress has. The boxes stay where they are (so the one just used keeps the focus),
				// one save runs at a time, and a save that fails puts the boxes back.
				let saved = {
					notifyMessages: pushStatus.notifyMessages,
					notifyAssignments: pushStatus.notifyAssignments,
					notifyInbox: pushStatus.notifyInbox !== false,
					notifyReports: pushStatus.notifyReports !== false,
				};
				let saving = false;
				let changedAgain = false;
				const showSaved = () => {
					msgBox.checked = saved.notifyMessages;
					asgBox.checked = saved.notifyAssignments;
					inboxBox.checked = saved.notifyInbox;
					reportsBox.checked = saved.notifyReports;
				};
				const savePrefs = () => {
					if (saving) {
						changedAgain = true;
						return;
					}
					saving = true;
					push.updatePreferences({
						notifyMessages: msgBox.checked,
						notifyAssignments: asgBox.checked,
						notifyInbox: inboxBox.checked,
						notifyReports: reportsBox.checked,
					}).then(
						(next) => {
							saving = false;
							if (!next.subscribed) {
								renderPushState(next, true);
								return;
							}
							saved = {
								notifyMessages: next.notifyMessages,
								notifyAssignments: next.notifyAssignments,
								notifyInbox: next.notifyInbox !== false,
								notifyReports: next.notifyReports !== false,
							};
							if (changedAgain) {
								// A box was changed while this save was on its way: send what the boxes show now.
								changedAgain = false;
								savePrefs();
								return;
							}
							showSaved();
							onMessage("Notification preferences saved.", "success");
						},
						(error) => {
							saving = false;
							changedAgain = false;
							showSaved();
							onMessage(error instanceof Error ? error.message : "Could not update notification preferences.", "error", true);
						}
					);
				};
				msgBox.addEventListener("change", savePrefs);
				asgBox.addEventListener("change", savePrefs);
				inboxBox.addEventListener("change", savePrefs);
				reportsBox.addEventListener("change", savePrefs);

				const actions = element("div", "clm-storage-actions");
				const testBtn = element("button", "", "Send test notification");
				testBtn.type = "button";
				testBtn.dataset.clmPushTest = "1";
				testBtn.addEventListener("click", () => {
					push.sendTest().then(
						() => onMessage("Test notification sent.", "success"),
						(error) => {
							onMessage(error instanceof Error ? error.message : "Could not send test notification.", "error", true);
							// WordPress removes a subscription that stopped working: show what is true now.
							push.getStatus().then(
								(now) => {
									if (!now.subscribed) renderPushState(now);
								},
								() => {}
							);
						}
					);
				});
				const disableBtn = element("button", "", "Turn off notifications");
				disableBtn.type = "button";
				disableBtn.dataset.clmPushDisable = "1";
				disableBtn.addEventListener("click", () => {
					push.disable().then(
						(next) => {
							renderPushState(next, true);
							onMessage("Notifications turned off for this device.", "success");
						},
						(error) => onMessage(error instanceof Error ? error.message : "Could not turn off notifications.", "error", true)
					);
				});
				actions.append(testBtn, disableBtn);
				// Without a linked publisher only the messages choice applies; the others keep what is stored.
				if (linkedToPublisher) controls.append(msgRow, asgRow, inboxRow, reportsRow, ...(reportsOffNote ? [reportsOffNote] : []), actions);
				else controls.append(msgRow, actions);
				if (moveFocus) msgBox.focus({ preventScroll: true });
			} else {
				pushStatusLine.textContent = pushStatus.workerReady === false
					? "Notifications are not ready on this device yet. Close this app completely (swipe it away in the app switcher), open it again from the Home Screen icon, then try again."
					: "Notifications are off on this device.";
				const actions = element("div", "clm-storage-actions");
				const enableBtn = element("button", "", "Enable notifications");
				enableBtn.type = "button";
				enableBtn.dataset.clmPushEnable = "1";
				enableBtn.addEventListener("click", () => {
					push.enable().then(
						(next) => {
							renderPushState(next, true);
							onEnabled();
							onMessage("Notifications enabled for this device.", "success");
						},
						(error) => {
							onMessage(error instanceof Error ? error.message : "Could not enable notifications.", "error", true);
							// Don't Allow here rests the first section's card for 7 days, as Don't Allow on the card does.
							if (error?.code === "notifications_blocked") {
								if (typeof push.dismissOffer === "function") push.dismissOffer();
								onBlocked();
							}
							// Once the device has said no, the button can do nothing more: show how to allow notifications instead.
							if (push.permission() === "denied") onRerender();
						}
					);
				});
				actions.append(enableBtn);
				controls.append(actions);
				if (moveFocus) enableBtn.focus({ preventScroll: true });
			}
		};
		let statusGeneration = 0;
		const loadPushStatus = (isRetry = false) => {
			const gen = ++statusGeneration;
			if (isRetry) {
				pushStatusLine.hidden = false;
				pushStatusLine.textContent = "Checking notification status…";
			}
			return push.getStatus().then(
				(pushStatus) => {
					if (!isMounted() || gen !== statusGeneration) return;
					pushStatusLine.hidden = false;
					renderPushState(pushStatus, isRetry);
				},
				() => {
					if (!isMounted() || gen !== statusGeneration) return;
					pushStatusLine.hidden = true;
					pushStatusLine.textContent = "";
					renderAdminLoadErrorState(
						controls,
						"Notification settings are unavailable right now. Check your connection and try again.",
						() => loadPushStatus(true),
						{ doc, embedded: true, focusAlert: true }
					);
				}
			);
		};
		loadPushStatus(false);
		return notes;
	}

	function formatAdminInboxTimestamp(iso) {
		try {
			return new Intl.DateTimeFormat(undefined, { dateStyle: "medium", timeStyle: "short" }).format(new Date(iso));
		} catch {
			return iso;
		}
	}

	function parseAdminInboxPayload(raw) {
		const parse = newerCoreFunction("parseInbox");
		if (parse) return parse(raw);
		return raw && typeof raw === "object" && Array.isArray(raw.items) ? raw : { items: [], unreadCount: 0, version: "", versionToken: null };
	}

	/** One GET /inbox at a time: a caller while it is in flight waits for the same answer. */
	function fetchAdminInbox() {
		if (state.inboxFetch) return state.inboxFetch;
		const generation = state.inboxGeneration;
		const request = client.request("GET", "inbox", { timeoutMs: READ_TIMEOUT_MS })
			.then((raw) => {
				const parsed = parseAdminInboxPayload(raw);
				if (generation !== state.inboxGeneration || !state.mounted) return null;
				state.inbox = parsed;
				state.inboxError = "";
				state.inboxLoadedAt = Date.now();
				updateAdminInboxBadge();
				if (state.inboxOpen) renderAdminInbox();
				return state.inbox;
			})
			.finally(() => {
				if (state.inboxFetch === request) state.inboxFetch = null;
			});
		state.inboxFetch = request;
		return request;
	}

	/**
	 * Load the inbox. With maxAgeMs, a copy that arrived that recently is used
	 * as it is, so opening the Inbox just after the start-up load sends no second GET.
	 */
	async function loadAdminInbox({ quiet = false, maxAgeMs = 0 } = {}) {
		if (!state.scopes.includes("assignments:self")) return null;
		if (maxAgeMs > 0 && state.inbox && !state.inboxFetch && Date.now() - state.inboxLoadedAt < maxAgeMs) {
			return state.inbox;
		}
		const generation = state.inboxGeneration;
		try {
			return await fetchAdminInbox();
		} catch (error) {
			if (generation !== state.inboxGeneration) return null;
			if (quiet) return null;
			state.inboxError = error instanceof Error ? error.message : "Could not load your inbox.";
			if (state.inboxOpen) renderAdminInbox();
			throw error;
		}
	}

	/**
	 * After a change that may have answered a request: WordPress then takes the notices about it
	 * that were not read out of every Inbox, this person's too. So the Inbox is read again, after
	 * any read already under way (which may be older), or its badge would go on counting them.
	 */
	async function rereadInboxWithRequests() {
		await state.inboxFetch?.catch(() => {});
		if (state.inbox?.items.some((item) => item.readAt === null && REQUEST_NOTICE_KINDS.has(item.kind))) {
			await loadAdminInbox({ quiet: true });
		}
	}

	/**
	 * What in the Inbox has the focus before it is drawn again: a row (by its
	 * notification id), "Mark all read", or something else in it.
	 */
	function adminInboxFocusBefore() {
		const active = typeof document !== "undefined" ? document.activeElement : null;
		if (!active || active === content || typeof content.contains !== "function" || !content.contains(active)) return null;
		if (active.dataset?.clmInboxId) return { id: active.dataset.clmInboxId };
		if (active.dataset?.clmInboxMarkAll) return { markAll: true };
		return { summary: true };
	}

	/** Puts the focus back on the same row, "Mark all read", or else the summary line. */
	function restoreAdminInboxFocus(before) {
		if (!before) return;
		const find = (selector, test) => Array.from(content.querySelectorAll(selector)).find(test);
		const target = (before.id && find("[data-clm-inbox-id]", (node) => node.dataset.clmInboxId === before.id))
			|| (before.markAll && find("[data-clm-inbox-mark-all]", (node) => !node.disabled))
			|| content.querySelector("[data-clm-inbox-summary]");
		if (target instanceof HTMLElement) target.focus({ preventScroll: true });
	}

	/** focusBefore: where the focus was, when taken before the shell disabled its buttons. */
	function renderAdminInbox(focusBefore = adminInboxFocusBefore()) {
		if (!state.mounted || !state.inboxOpen) return;
		if (state.inboxError && !state.inbox) {
			const card = element("section", "clm-app-card");
			card.append(element("p", "clm-app-notice clm-app-notice--error", state.inboxError));
			content.replaceChildren(card);
			return;
		}
		if (!state.inbox) {
			content.replaceChildren(element("p", "clm-empty-state", "Loading inbox\u2026"));
			return;
		}
		const toolbar = element("div", "clm-inbox-toolbar");
		const unreadCount = state.inbox.unreadCount || 0;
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
			const markAllBtn = element("button", "clm-button", "Mark all read");
			markAllBtn.type = "button";
			markAllBtn.dataset.clmInboxMarkAll = "1";
			markAllBtn.addEventListener("click", () => {
				// Taken first: a browser moves the focus off a button that is disabled while busy.
				const focusBefore = { markAll: true };
				setLocalBusy(true);
				client.request("POST", "inbox/read-all", { body: {} })
					.then((raw) => {
						state.inbox = parseAdminInboxPayload(raw);
						state.inboxLoadedAt = Date.now();
						updateAdminInboxBadge();
						renderAdminInbox(focusBefore);
						message("All inbox updates marked as read.", "success");
					})
					.catch((error) => message(error instanceof Error ? error.message : "Could not mark inbox as read.", "error", true))
					.finally(() => setLocalBusy(false));
			});
			toolbar.append(markAllBtn);
		}
		if (state.inbox.items.length === 0) {
			content.replaceChildren(toolbar, element("p", "clm-empty-state", "No notifications yet."));
			restoreAdminInboxFocus(focusBefore);
			return;
		}
		const catFn = newerCoreFunction("inboxCategoryLabel");
		const list = element("div", "clm-inbox-list");
		for (const item of state.inbox.items) {
			const unread = item.readAt === null;
			const rowBtn = element("button", unread ? "clm-inbox-item clm-inbox-item--unread" : "clm-inbox-item");
			rowBtn.type = "button";
			rowBtn.dataset.clmInboxId = item.id;
			const top = element("div", "clm-inbox-item-top");
			top.append(
				element("span", "clm-inbox-category", catFn ? catFn(item.category) : String(item.category || "")),
				element("span", "clm-inbox-time", formatAdminInboxTimestamp(item.createdAt))
			);
			rowBtn.append(
				top,
				element("p", "clm-inbox-title", item.title),
				element("p", "clm-inbox-body", item.body)
			);
			rowBtn.addEventListener("click", () => {
				if (unread) {
					client.request("POST", `inbox/${encodeURIComponent(item.id)}/read`, { body: {} })
						.then((raw) => {
							state.inbox = parseAdminInboxPayload(raw);
							state.inboxLoadedAt = Date.now();
							updateAdminInboxBadge();
						})
						// Answered or withdrawn since the Inbox was read, so it is gone: read the Inbox again.
						.catch((error) => {
							if (error?.status === 404) loadAdminInbox({ quiet: true }).catch(() => {});
						});
				}
				// An application or a publisher's notice waiting for an answer opens Requests; the answer
				// to the person's own application opens it over the Overview.
				const toRequests = ["auxiliary_pioneer_application", "publisher_request"].includes(item.kind) && state.tabs.some((tab) => tab.id === "requests");
				const ownAnswer = item.kind === "auxiliary_pioneer_approved" || item.kind === "auxiliary_pioneer_declined";
				// A territory reminder opens the Territory tab for a territory servant (every card and
				// who has it is there); for anyone else it is about a card of their own.
				const territoryAlert = ["territory_due_soon", "territory_overdue", "territory_holder_left"].includes(item.kind);
				// So does a request for a card: Card requests is at the top of the tab.
				const toTerritory = state.tabs.some((tab) => tab.id === "territory")
					&& ((territoryAlert && servantMode()) || (item.kind === "territory_request" && (servantMode() || hasScope("territories:manage"))));
				// The person's own shift; a place somebody gave up is filled in WordPress.
				const toWitnessing = item.category === "public_witnessing" && item.kind !== "public_witnessing_late_cancel"
					&& state.tabs.some((tab) => tab.id === "public-witnessing");
				// Also for the author, whose own notices for approval are there.
				const toNoticeBoard = NOTICE_BOARD_KINDS.has(item.kind) && state.tabs.some((tab) => tab.id === "messages");
				const toMaintenance = item.category === "maintenance" && state.tabs.some((tab) => tab.id === "maintenance");
				// A month that is not published yet, at the week of its first name: the bar that publishes it is there.
				if (item.kind === "schedule_draft" && state.tabs.some((tab) => tab.id === "schedule")) {
					openScheduleAt(isValidIsoDate(item.occurrenceDate) ? item.occurrenceDate : congregationToday());
					return;
				}
				if (item.category === "maintenance" && !toMaintenance) {
					// Their first card, given since GET me was read: it says what is true now.
					message("Loading task cards\u2026");
					readProfileOnRefresh().then(() => {
						if (!state.mounted || !state.inboxOpen) return;
						if (state.tabs.some((tab) => tab.id === "maintenance")) {
							openTaskCardNext(item);
							return showTab("maintenance", { focusTitle: true });
						}
						message("There are no task cards to open. Refresh to check again.");
					}).catch(() => {});
					return;
				}
				const targetTab = toMaintenance
					? "maintenance"
					: toWitnessing
					? "public-witnessing"
					: toNoticeBoard
					? "messages"
					: toRequests
					? "requests"
					: toTerritory
						? "territory"
						: item.targetTab === "field_service" && !ownAnswer && item.category !== "public_witnessing"
							? (state.tabs.find((tab) => tab.ops && String(tab.ops).includes("field"))?.id || "overview")
							: "overview";
				if (toMaintenance) openTaskCardNext(item);
				const shown = showTab(targetTab, { fromMore: false }).then(() => {
					if (ownAnswer && sectionShown("overview") && ownSectionNames().includes("auxiliary-pioneer")) {
						openOwnSection("auxiliary-pioneer");
					}
					if (territoryAlert && !toTerritory && item.kind !== "territory_holder_left" && sectionShown("overview")) {
						openMyTerritoriesDialog();
					}
					if (item.kind === "emergency_info_request") openEmergencyFromAlert();
				});
				// The row goes with the Inbox, so the section's title takes its focus.
				if (titleHeading instanceof HTMLElement) {
					titleHeading.setAttribute("tabindex", "-1");
					titleHeading.focus({ preventScroll: true });
				}
				shown.catch(() => {});
			});
			list.append(rowBtn);
		}
		content.replaceChildren(toolbar, list);
		restoreAdminInboxFocus(focusBefore);
	}

	/** A tapped report reminder: the person's own report, unless a dialog with their typing is open. */
	function openReportFromAlert() {
		if (!state.scopes.includes("assignments:self") || state.offlineMode) return;
		if (document.querySelector(".clm-ops-dialog-overlay") !== null) return;
		openAdminSelfReportDialog();
	}

	/**
	 * A tapped alert about a congregation message (Messages) or an upcoming assignment (Overview):
	 * that section, read again when it is the one on screen. A dialog, or words being typed in
	 * the section, stay as they are.
	 */
	async function openSectionFromAlert(tabId, { readAgain = true } = {}) {
		// Started without a connection: the saved sections stay until Refresh loads the rest.
		if (state.needsOnlineBoot || !state.tabs.some((tab) => tab.id === tabId)) return;
		if (state.dialogController || document.querySelector(".clm-ops-dialog-overlay") !== null) return;
		const changesSection = !sectionShown(tabId);
		if (!changesSection) {
			// Already loading or saving: that draw shows what is new, and a second one over it would
			// put the section on the page twice.
			if (!readAgain || state.localBusy || leavingNeedsQuestion()) return;
			const typed = [...content.querySelectorAll("textarea, input:not([type='checkbox']):not([type='radio'])")]
				.some((field) => field.value !== field.defaultValue);
			if (typed) return;
		}
		const focusBefore = document.activeElement;
		await showTab(tabId).catch(() => {});
		if (!sectionShown(tabId) || !(titleHeading instanceof HTMLElement)) return;
		// No nav button was pressed, so nothing holds the focus: the section's title takes it when
		// the section changed, or when the control that had it went with the old contents. An error
		// the section focused keeps it.
		const focusNow = document.activeElement;
		const focusLost = !focusNow || focusNow === document.body || !focusNow.isConnected;
		if (focusLost || (changesSection && focusNow === focusBefore)) {
			titleHeading.setAttribute("tabindex", "-1");
			titleHeading.focus({ preventScroll: true });
		}
	}

	/**
	 * The alert's address has been acted on: take it off, so a later reload of the page (iOS
	 * does that to an app left in the background) does not open that screen again.
	 */
	function clearAlertHash() {
		if (alertKindFromHash() === null) return;
		try {
			window.history.replaceState(null, "", window.location.pathname + window.location.search);
		} catch {
			// The address stays; the screen is open either way.
		}
	}

	/** Which screen the address asks for (#inbox and the like, as the service worker opens the app from an alert). */
	function alertKindFromHash() {
		const hash = typeof window !== "undefined" ? window.location?.hash : "";
		return typeof hash === "string" && Object.hasOwn(ALERT_KINDS_BY_HASH, hash) ? ALERT_KINDS_BY_HASH[hash] : null;
	}

	/**
	 * Open the screen a tapped alert is about. The Inbox, the person's own report and the Overview
	 * need a device linked to a publisher; Messages is there for every administrator device.
	 */
	async function openFromAlert(kind, { readAgain = true } = {}) {
		if (kind === "messages") {
			await openSectionFromAlert("messages", { readAgain });
			return;
		}
		if (!state.scopes.includes("assignments:self")) return;
		if (kind === "inbox") await openInboxView().catch(() => {});
		else if (kind === "report") openReportFromAlert();
		else if (kind === "assignments") await openSectionFromAlert("overview", { readAgain });
	}

	async function openInboxView({ skipDirtyGuard = false } = {}) {
		if (!state.scopes.includes("assignments:self")) return;
		if (!skipDirtyGuard && leavingNeedsQuestion()) {
			const ok = await confirmBeforeLeavingDirtySection();
			if (!ok || !state.mounted) return;
		}
		// A section's dialog that is saving stays, as it says there how the save
		// went: an alert tapped meanwhile opens the Inbox once that dialog closes.
		if (document.querySelector(".clm-ops-dialog-overlay[data-clm-saving]") !== null) {
			openInboxAfterSectionDialog();
			return;
		}
		clearActiveDirtyGuard();
		closeDialog({ restoreFocus: false });
		// A section's own dialogs are on the page itself, and an alert can open the Inbox while one is open.
		dismissSectionDialogs();
		// Back returns to More when the Inbox was opened from there (an alert while it is open keeps that).
		state.inboxFromMore = state.moreOpen || state.ownSection?.fromMore === true || (state.inboxOpen && state.inboxFromMore);
		state.inboxOpen = true;
		state.moreOpen = false;
		clearSectionMessage();
		renderNav();
		renderAdminInbox();
		if (typeof window.scrollTo === "function") window.scrollTo(0, 0);
		// Joins the start-up load in flight, and reuses one that has just arrived.
		await loadAdminInbox({ maxAgeMs: INBOX_FRESH_MS }).catch((error) => message(error instanceof Error ? error.message : "Could not load inbox.", "error", true));
	}

	function stopWaitingForSectionDialog() {
		if (state.inboxAfterDialog) state.inboxAfterDialog.disconnect();
		state.inboxAfterDialog = null;
	}

	function openInboxAfterSectionDialog() {
		if (state.inboxAfterDialog || typeof MutationObserver !== "function") return;
		const observer = new MutationObserver(() => {
			if (!state.mounted) {
				stopWaitingForSectionDialog();
				return;
			}
			if (document.querySelector(".clm-ops-dialog-overlay") !== null) return;
			stopWaitingForSectionDialog();
			openInboxView().catch(() => {});
		});
		observer.observe(document.body, { childList: true });
		state.inboxAfterDialog = observer;
	}

	async function showTab(id, {
		from = null,
		fromMore = false,
		fromRequests = false,
		controlKey = null,
		trail = null,
		returnOverviewControl = null,
		scrollTop = true,
		skipDirtyGuard = false,
		sentAssignments = null,
		focusTitle = false,
		servant = false,
		overviewConcurrency = 3,
	} = {}) {
		const tab = state.tabs.find((entry) => entry.id === id) || state.tabs[0];
		if (!tab) {
			content.replaceChildren(element("p", "clm-empty-state", "No administrator sections are available for this device."));
			return;
		}
		if (!skipDirtyGuard && leavingNeedsQuestion()) {
			const ok = await confirmBeforeLeavingDirtySection();
			if (!ok || !state.mounted) return;
		}
		clearActiveDirtyGuard();
		// A dialog belongs to the section it was opened in.
		closeDialog({ restoreFocus: false });
		// A section left behind is not kept (see renderOpsTab), nor its note.
		if (state.opsLoaded && state.opsLoaded.tabId !== tab.id) state.opsLoaded = null;
		if (tab.id !== "connect") state.createdConnectLink = null;
		hideToast();
		if (!state.moreOpen) readAgainAfterChange(CHANGED_IN[state.activeTab], { left: true });
		// A refresh of the Overview leaves the notice that is open as it is.
		if (tab.id !== "overview" || !sectionShown("overview")) topNoticeCards?.leave();
		state.activeTab = tab.id;
		state.inboxOpen = false;
		state.inboxFromMore = false;
		state.moreOpen = false;
		if (tab.id !== id) {
			state.screenTrail = [];
		} else if (Array.isArray(trail)) {
			state.screenTrail = trail;
		} else if (fromMore) {
			state.screenTrail = pushScreenTrail(state.screenTrail, tab.id, null, null);
		} else if (from || fromRequests) {
			const origin = from || (fromRequests ? "requests" : null);
			state.screenTrail = pushScreenTrail(state.screenTrail, tab.id, origin, controlKey);
		} else {
			state.screenTrail = [];
		}
		if (tab.id === "ops:directory" || tab.id === "ops:families" || tab.id === "ops:emergency") {
			state.lastPeopleTab = tab.id;
		}
		state.detailTerritoryId = null;
		state.detail = null;
		state.overviewControl = null;
		if (tab.id !== "ops:attendance") state.attendancePeriod = null;
		if (tab.id !== "ops:field-service") state.reportsFilter = "";
		// Pioneer hours or the application form, opened over a section, goes with it.
		state.ownSection = null;
		state.ownSectionGeneration += 1;
		renderNav();
		if (focusTitle) {
			adminFocusSectionHeading(titleHeading);
		}
		if (scrollTop && typeof window.scrollTo === "function") {
			window.scrollTo(0, 0);
		}
		if (tab.id === "settings") {
			renderSettingsTab();
		} else if (tab.ops) {
			await renderOpsTab(tab);
		} else if (tab.id === "overview") {
			await renderOverviewTab(sentAssignments, { servant, overviewConcurrency });
			if (returnOverviewControl && sectionShown("overview") && !ownSectionCovers()) {
				state.overviewControl = returnOverviewControl;
				focusOverviewControl(returnOverviewControl);
			}
		} else if (tab.id === "schedule") {
			await renderScheduleTab();
		} else if (tab.id === "requests") {
			await renderRequestsTab();
		} else if (tab.id === "territory") {
			await renderTerritoryTab();
		} else if (tab.id === "messages") {
			await renderMessagesTab();
		} else if (tab.id === "hall") {
			await renderHallTab();
		} else if (tab.id === "field-service-meetings") {
			await renderFieldServiceMeetingsTab();
		} else if (tab.id === "shepherding") {
			await renderShepherdingTab();
		} else if (tab.id === "special-events") {
			await renderSpecialEventsTab();
		} else if (tab.id === "public-witnessing") {
			await renderPublicWitnessingTab();
		} else if (tab.id === "maintenance") {
			await renderMaintenanceTab();
		} else if (tab.id === "connect") {
			await renderConnectTab();
		}
		placeNotificationOffer();
	}

	/* ---------------- Turn on notifications --------------------------- */

	function offerNotifications() {
		notificationOfferController.offer(true);
	}

	function recheckNotificationOffer() {
		notificationOfferController.recheck();
	}

	/**
	 * The notifications card's looks and lifecycle as this shell kept them before ./core shared
	 * createNotificationOfferController, for a page opened before an update: that page keeps its
	 * older core, which lacks it (see newerCoreFunction). Takes the core controller's arguments
	 * and gives what this shell uses of it.
	 */
	function legacyNotificationOfferController(doc, push, { isMounted, onStart, onMessage, onCardCreated, onMount, onKeep, onHide }) {
		// The card while it is offered, and which one it is ("offer", or "blocked": how to allow
		// them); whether the page was asked; the step seen then (see recheck); and a look that is under way.
		let card = null;
		let kind = null;
		let started = false;
		let stepSeen = null;
		let checking = false;

		const hide = () => {
			if (card) onHide(card);
			card = null;
			kind = null;
		};

		/** The card for the page's answer ("offer", "blocked", or none), kept when it is the right one already. */
		const show = (action) => {
			if (!isMounted()) return;
			if (action !== "offer" && action !== "blocked") {
				hide();
				return;
			}
			if (card && kind === action) {
				onKeep(card);
				return;
			}
			hide();
			const buildCard = newerCoreFunction(action === "blocked" ? "notificationBlockedCard" : "notificationOfferCard");
			if (buildCard === null) return;
			card = buildCard(doc, push, {
				onMessage: (text, messageKind, focus) => onMessage(text, messageKind, focus),
				onDone: () => hide(),
			});
			onCardCreated(card, action);
			kind = action;
			onMount(card);
		};

		const look = (recheck) => {
			const step = typeof push.offerStepNow === "function" ? push.offerStepNow() : null;
			// A card on screen when the look began that has gone since (Not now, or turned on) was
			// answered by the person: what WordPress said before that is out of date.
			const cardAtStart = card;
			checking = true;
			push.startupOffer({ recheck }).then(
				(action) => {
					if (cardAtStart !== null && card !== cardAtStart) return;
					stepSeen = step;
					show(action);
				},
				// Settings still offers them; a connection that ended has ended the shell already.
				() => {}
			).finally(() => {
				checking = false;
			});
		};

		return {
			offer: () => {
				if (started) return;
				if (!push || typeof push.startupOffer !== "function" || newerCoreFunction("notificationOfferCard") === null) return;
				started = true;
				onStart();
				look(false);
			},
			recheck: () => {
				if (!isMounted() || !started || checking) return;
				if (typeof push?.offerStepNow !== "function") return;
				if (!card && push.offerStepNow() === stepSeen) return;
				look(true);
			},
			hide,
			currentCard: () => card,
		};
	}

	function onVisibilityForNotificationOffer() {
		const visible = document.visibilityState === "visible";
		const newVisit = topNoticeCards?.newVisit?.(visible) === true && sectionShown("overview");
		if (!visible) return;
		recheckNotificationOffer();
		if (newVisit) topNoticeCards.leave();
		// Back on a later day, perhaps: "in 2 days", and which week the page is about, move on with it.
		const laterDay = state.overviewDay !== "" && state.overviewDay !== congregationToday();
		if (laterDay) drawMore();
		if (laterDay || newVisit) redrawOverview();
	}

	/**
	 * Whether the section [tabId] shows saved data rather than WordPress's: the saved Overview
	 * or a start without a connection, the saved schedule, the downloaded maps, a section kept
	 * from earlier because WordPress could not be reached, or any saved-copy banner on screen.
	 */
	function sectionShowsSavedCopy(tabId) {
		if (state.offlineMode || state.needsOnlineBoot) return true;
		if (tabId === "schedule" && state.scheduleFromCache === true) return true;
		if (tabId === "territory" && state.territoryFromCache === true) return true;
		if (state.opsLoaded?.tabId === tabId && state.opsLoaded.fromEarlier === true) return true;
		return content.querySelector(".clm-offline-banner") !== null;
	}

	/** Put the card at the top of its section (under the Overview's header and notices) while that section shows from WordPress, never over saved data. */
	function placeNotificationOffer() {
		const card = notificationOfferController.currentCard();
		if (!card || !sectionShown(state.notificationOfferTab)) return;
		if (sectionShowsSavedCopy(state.notificationOfferTab)) {
			card.remove();
			return;
		}
		// The notices stand right under the header, before it.
		const above = content.querySelector(":scope > .clm-top-notices") ?? content.querySelector(":scope > .clm-hero");
		// Not taken out and put back in its place: that would drop a tap on it.
		if (above) {
			if (above.nextElementSibling !== card) above.after(card);
		} else if (content.firstElementChild !== card) content.prepend(card);
	}

	function hideNotificationOffer() {
		notificationOfferController.hide();
	}

	/* ---------------- Overview (participant renderer patterns) -------- */

	function selfServiceNoticeFor(itemId) {
		const notices = state.overviewSelfService?.notices;
		if (!Array.isArray(notices)) return null;
		return notices.find((notice) => notice.target === itemId) || null;
	}

	/**
	 * The person's away dates, Remove on those added in the app, and a form to add more.
	 * [shown], when given, is the list WordPress has just answered with (after a removal),
	 * drawn at once instead of loaded. [clashes] are the parts new dates cover, when coming back
	 * from "Can’t do this part?" on one of them or from Remove: WordPress names them only in its
	 * answer to the save.
	 */
	function openAwayDatesDialog(shown = null, clashes = []) {
		const parseAway = newerCoreFunction("parseAwayDates");
		if (!parseAway) return;
		// A page opened before an update holds a core without the shared builders: this shell's own copies then.
		const buildPeriodList = newerCoreFunction("awayDatesPeriodList") || legacyAwayDatesPeriodList;
		const buildAddForm = newerCoreFunction("awayDatesAddForm") || legacyAwayDatesAddForm;
		const buildClashWarning = newerCoreFunction("awayDatesClashWarning");
		const showClashWarning = newerCoreFunction("showAwayClashWarning");
		const clashesAfterNotice = newerCoreFunction("awayClashesAfterNotice");
		const clashesAfterChange = newerCoreFunction("awayClashesAfterChange") || ((earlier, updated) => updated.clashes || []);
		const shiftDate = newerCoreFunction("shiftIsoDate");
		const daysLabel = newerCoreFunction("awayDaysLabel") || legacyAwayDaysLabel;
		const introText = typeof coreNamespace.AWAY_DATES_INTRO_TEXT === "string"
			? coreNamespace.AWAY_DATES_INTRO_TEXT
			: "Add the days you\u2019ll be away so planners avoid giving you new parts then. Any parts you already have stay yours until a planner replaces you.";
		let warning = null;
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Away dates"));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading your away dates…"));
			overlay.append(body);

			let loadGen = 0;
			const refreshList = async (isRetry = false) => {
				const gen = ++loadGen;
				try {
					const raw = await client.request("GET", "away-dates");
					if (state.dialog !== overlay || gen !== loadGen) return;
					const data = parseAway(raw);
					drawAwayContent(data);
					if (isRetry) overlay.querySelector?.("h2, h3")?.focus?.({ preventScroll: true });
				} catch (error) {
					// Closed meanwhile: its words do not go into the dialog open now.
					if (state.dialog !== overlay || gen !== loadGen) return;
					message("");
					renderAdminLoadErrorState(
						body,
						error instanceof Error && error.message ? error.message : "Away dates could not be loaded.",
						() => refreshList(true),
						{ doc: document, embedded: true, loadingText: "Loading your away dates…" }
					);
				}
			};

			const drawAwayContent = (data, clashes = []) => {
				warning = buildClashWarning?.(document, clashes, {
					formatDate: friendlyDate,
					onCantDo: (clash) => {
						if (!clash.noticeTarget || !state.overviewSelfService) return;
						const overviewItem = state.overview?.items?.find((item) => item.id === clash.noticeTarget) || {
							id: clash.noticeTarget,
							title: clash.label,
							roleLabel: clash.label,
							occurrenceDate: clash.date,
							askLabel: "Can\u2019t do this part?",
						};
						const until = state.overviewSelfService.noticeTargets?.[clash.noticeTarget]?.until
							|| (shiftDate ? shiftDate(clash.date, -(state.overviewSelfService.noticeMinDays || 3)) : clash.date);
						openSendNoticeDialog(overviewItem, until, ({ refusal = "" }) => {
							openAwayDatesDialog(data, clashesAfterNotice
								? clashesAfterNotice(clashes, { notices: state.overviewSelfService?.notices, target: clash.noticeTarget, refusal })
								: clashes);
						});
					},
				}) ?? null;
				body.replaceChildren();
				body.append(
					element("p", "clm-help", introText),
					// Above the list, which may be long: this is what there is to do now.
					...(warning ? [warning] : []),
					buildPeriodList(document, data.periods, {
						formatDate: friendlyDate,
						onRemove: (period, range) => {
							openConfirmDialog({
								title: "Remove away dates?",
								body: `Remove ${range} (${daysLabel(period.days).toLowerCase()})?`,
								confirmLabel: "Remove away dates",
								danger: true,
								onCancel: () => openAwayDatesDialog(data, clashes),
								onConfirm: panelBusyWhile(async () => {
									const confirmDialog = state.dialog;
									if (!(await scopeAllowsWrite("away-dates/remove"))) return;
									let updated;
									try {
										updated = parseAway(await client.request("POST", "away-dates/remove", { body: { key: period.key } }));
									} catch (error) {
										if (isScopeError(error)) {
											if (state.dialog === confirmDialog) closeDialog();
											await handleScopeError(error);
										} else {
											message(error instanceof Error ? error.message : "Away dates could not be removed.", "error", true);
										}
										return;
									}
									// Back to the list the dates were removed from, as WordPress has it now
									// (unless an alert opened the Inbox meanwhile).
									if (state.dialog === confirmDialog) openAwayDatesDialog(updated, clashesAfterChange(clashes, updated));
									message("Away dates removed.", "success");
									toast("Away dates removed.", "success");
								}),
							});
						},
					})
				);

				const addSection = buildAddForm(document, data, {
					cannotAddMessage: "Away dates can only be added for an active publisher link.",
					onSubmit: async (payload) => {
						if (!(await scopeAllowsWrite("away-dates"))) return;
						// Every button in the panel waits for the answer, Close too (see panelBusyWhile).
						setLocalBusy(true);
						message("");
						try {
							const updated = parseAway(await client.request("POST", "away-dates", { body: payload }));
							// Closed meanwhile (an alert opened the Inbox): nothing is drawn.
							if (state.dialog === overlay) drawAwayContent(updated, clashesAfterChange(clashes, updated));
							message("Away dates saved.", "success");
							toast("Away dates saved.", "success");
							if (state.dialog === overlay) showClashWarning?.(warning);
						} catch (error) {
							if (isScopeError(error)) {
								if (state.dialog === overlay) closeDialog();
								await handleScopeError(error);
							} else {
								message(error instanceof Error ? error.message : "Away dates could not be saved.", "error", true);
							}
						} finally {
							setLocalBusy(false);
						}
					},
				});
				if (addSection) body.append(addSection);
			};

			if (shown) {
				drawAwayContent(shown, clashes);
				return;
			}
			refreshList(false);
		});
		showClashWarning?.(warning);
	}

	/*
	 * The away dates dialog's parts as this shell drew them before ./core shared awayDaysLabel,
	 * awayDatesPeriodList and awayDatesAddForm, for a page opened before an update: that page
	 * keeps its older core, which lacks them (see newerCoreFunction). Each takes the core
	 * builder's arguments.
	 */

	function legacyAwayDaysLabel(days) {
		if (days === "midweek") return "Midweek meeting only";
		if (days === "weekend") return "Weekend meeting only";
		return "Both meetings";
	}

	function legacyAwayDatesPeriodList(doc, periods, { formatDate, onRemove }) {
		if (periods.length === 0) return element("p", "clm-empty-state", "No upcoming away dates are recorded.");
		const list = element("div", "clm-away-list");
		for (const period of periods) {
			const row = element("article", "clm-app-card");
			const range = period.start === period.end
				? formatDate(period.start)
				: `${formatDate(period.start)} – ${formatDate(period.end)}`;
			row.append(
				element("p", "clm-assignment-title", range),
				element("p", "clm-help", legacyAwayDaysLabel(period.days))
			);
			if (period.note) row.append(element("p", "", period.note));
			if (period.addedInApp && period.key) {
				const remove = element("button", "clm-app-button--danger", "Remove");
				remove.type = "button";
				remove.setAttribute("aria-label", `Remove: ${range}`);
				remove.addEventListener("click", () => onRemove(period, range));
				row.append(remove);
			} else {
				row.append(element("p", "clm-help", "Recorded in WordPress."));
			}
			list.append(row);
		}
		return list;
	}

	function legacyAwayDatesAddForm(doc, data, { onSubmit, cannotAddMessage }) {
		if (!data.canAdd) return element("p", "clm-help", cannotAddMessage);
		const form = element("form", "clm-app-form");
		form.append(element("h3", "clm-section-title", "Add away dates"));
		const startInput = doc.createElement("input");
		startInput.type = "date";
		startInput.required = true;
		startInput.min = data.today;
		startInput.max = data.latestStart;
		startInput.value = data.today;
		const endInput = doc.createElement("input");
		endInput.type = "date";
		endInput.required = true;
		endInput.min = data.today;
		endInput.value = data.today;
		const daysSelect = doc.createElement("select");
		for (const [value, label] of [["both", "Both meetings"], ["midweek", "Midweek meeting only"], ["weekend", "Weekend meeting only"]]) {
			const opt = doc.createElement("option");
			opt.value = value;
			opt.textContent = label;
			daysSelect.append(opt);
		}
		const noteInput = doc.createElement("textarea");
		noteInput.rows = 2;
		noteInput.maxLength = data.noteMaxLength;
		noteInput.placeholder = "Optional note for schedulers";
		const saveBtn = element("button", "clm-button clm-button--primary", "Save away dates");
		saveBtn.type = "submit";
		form.append(
			labeledControl("First day away", startInput),
			labeledControl("Last day away", endInput),
			labeledControl("Meetings missed", daysSelect),
			labeledControl(`Note (optional, up to ${data.noteMaxLength} characters)`, noteInput),
			saveBtn
		);
		form.addEventListener("submit", (event) => {
			event.preventDefault();
			onSubmit({
				start: startInput.value,
				end: endInput.value,
				days: daysSelect.value,
				note: noteInput.value.trim(),
			});
		});
		return form;
	}

	/**
	 * The linked publisher's own territory cards (GET me's personalTerritories, since plugin
	 * 0.1.290). Never from a saved copy, and not from a ./core loaded before it could read them.
	 */
	function ownTerritoriesOffered() {
		return state.profile?.personalTerritories === true
			&& hasScope("assignments:self")
			&& !state.offlineMode
			&& ["parsePersonalTerritories", "parsePersonalTerritoryReturn", "personalTerritoryRequestBody"].every((name) => newerCoreFunction(name) !== null);
	}

	function ownTerritoryDueText(card) {
		const due = shortSiteDate(card.dueDate);
		if (card.isOverdue) return `Overdue · due ${due}`;
		return card.isDueSoon ? `Due soon · due ${due}` : `Due ${due}`;
	}

	/**
	 * My territory cards: the cards this person holds, with Open card (verified S-12 map preview,
	 * highlighted roads, and two-step Return card confirmation) and Request a personal territory.
	 * All personal territory data stays in memory only.
	 */
	function openMyTerritoriesDialog() {
		if (!ownTerritoriesOffered()) return;
		const parseOwn = newerCoreFunction("parsePersonalTerritories");
		const parseReturn = newerCoreFunction("parsePersonalTerritoryReturn");
		const requestBody = newerCoreFunction("personalTerritoryRequestBody");
		const buildViewState = newerCoreFunction("personalTerritoryViewState");
		const cardTitle = newerCoreFunction("personalTerritoryCardTitle") || ((card) => `Territory ${card.number}${card.locality ? ` · ${card.locality}` : ""}`);
		const dueBadge = newerCoreFunction("personalTerritoryDueBadge");
		const buildPendingCard = newerCoreFunction("personalTerritoryRequestStatusCard");
		const buildDetailSection = newerCoreFunction("personalTerritoryDetailSection");
		const buildMapNodes = newerCoreFunction("personalTerritoryMapNodes");

		let currentData = null;
		let activeDetail = null;
		const ownPreviewUrls = [];

		const registerPreviewUrl = (url) => {
			state.previewUrls.push(url);
			ownPreviewUrls.push(url);
		};

		const revokeOwnPreviews = () => {
			if (ownPreviewUrls.length === 0) return;
			const toRevoke = new Set(ownPreviewUrls);
			for (const url of ownPreviewUrls) {
				try { URL.revokeObjectURL(url); } catch { /* already revoked */ }
			}
			ownPreviewUrls.length = 0;
			state.previewUrls = state.previewUrls.filter((url) => !toRevoke.has(url));
		};

		const fallbackViewState = (data) => {
			const cards = Array.isArray(data?.cards) ? data.cards : [];
			const requests = Array.isArray(data?.requests) ? data.requests : [];
			const openRequests = requests.filter((request) => request?.status === "open");
			const decidedRequests = requests.filter((request) => request?.status !== "open");
			return {
				today: data?.today || "",
				cards,
				requests,
				openRequests,
				decidedRequests,
				hasOpenRequest: openRequests.length > 0,
				canRequest: openRequests.length === 0,
			};
		};

		const fallbackDueBadge = (card) => ({
			text: ownTerritoryDueText(card),
			className: card.isOverdue ? "clm-badge clm-badge--cancelled" : (card.isDueSoon ? "clm-badge clm-badge--review" : "clm-badge"),
		});

		const fallbackPendingCard = (openRequests) => {
			const box = element("div", "clm-app-notice clm-app-notice--info clm-territory-pending-card");
			box.setAttribute("role", "status");
			box.append(element("p", "clm-territory-pending-title", "Your request for a personal territory is waiting for an answer."));
			for (const request of openRequests) {
				const note = typeof request?.note === "string" ? request.note.trim() : "";
				box.append(element("p", "clm-help clm-territory-pending-detail", note ? `Pending — ${note}` : "Pending"));
			}
			return box;
		};

		const fallbackMapNodes = (detail, cardNumber) => {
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
				nodes.push(element("p", "clm-empty-state", "This card has no map yet. Ask the territory servant."));
			}
			if (info && Array.isArray(info.highlightedRoads) && info.highlightedRoads.length > 0) {
				nodes.push(element("h3", "clm-territory-title", "Roads on this card"));
				const roads = element("ul", "clm-territory-roads");
				for (const road of info.highlightedRoads) roads.append(element("li", "", road));
				nodes.push(roads);
			}
			return nodes;
		};

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "My territory cards"));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading your territory cards…"));
			overlay.append(body);
			const field = (labelText, control) => {
				const wrap = element("label", "clm-app-field");
				wrap.append(element("span", "", labelText), control);
				return wrap;
			};

			const renderMapSection = (detail) => {
				if (state.dialog !== overlay || activeDetail !== detail || !detail.mapSection) return;
				detail.mapSection.replaceChildren(
					...(buildMapNodes
						? buildMapNodes(document, detail, detail.cardNumber)
						: fallbackMapNodes(detail, detail.cardNumber))
				);
			};

			let loadGen = 0;
			const load = async (isRetry = false) => {
				const gen = ++loadGen;
				const data = parseOwn(await client.request("GET", "my-territories", { timeoutMs: READ_TIMEOUT_MS }));
				if (state.dialog === overlay && gen === loadGen) {
					currentData = data;
					draw(data);
					if (isRetry) overlay.querySelector?.("h2, h3")?.focus?.({ preventScroll: true });
				}
			};
			/** Answers whether the list was read again; if not, the dialog says so and offers Try again. */
			const loadWithErrorState = (isRetry = false) => {
				const gen = loadGen + 1;
				return load(isRetry).then(() => true, (error) => {
					// Closed meanwhile: its words do not go into the dialog open now.
					if (state.dialog !== overlay || gen !== loadGen) return false;
					message("");
					const errMsg = error instanceof TypeError
						? "You are offline. Your territory cards could not be loaded."
						: error instanceof Error && error.message ? error.message : "Your territory cards could not be loaded.";
					renderAdminLoadErrorState(
						body,
						errMsg,
						() => loadWithErrorState(true),
						{ doc: document, embedded: true, loadingText: "Loading your territory cards…" }
					);
					return false;
				});
			};

			/** Send one change; a refusal means the list shown is out of date, so it is loaded again. */
			const send = async (path, payload, done, staleText, fallback, { closeCardOnDone = false } = {}) => {
				setLocalBusy(true);
				message("");
				try {
					const said = done(await client.request("POST", path, { body: payload }));
					if (closeCardOnDone) {
						activeDetail = null;
						revokeOwnPreviews();
					}
					// A list that cannot be read again is not left there: it still has the card just returned.
					if (state.dialog === overlay) await loadWithErrorState();
					message(said, "success");
					toast(said, "success");
				} catch (error) {
					if (error?.status === 404 || error?.status === 409) {
						if (closeCardOnDone) {
							activeDetail = null;
							revokeOwnPreviews();
						}
						const refreshed = state.dialog === overlay && await loadWithErrorState();
						message(refreshed ? `${staleText(error)} The list was refreshed.` : staleText(error), "error", true);
					} else if (isScopeError(error)) {
						if (state.dialog === overlay) closeDialog();
						await handleScopeError(error);
					} else if (error instanceof TypeError && typeof error.status !== "number") {
						message(`You are offline. ${fallback} Try again when you are connected.`, "error", true);
					} else {
						message(error instanceof Error && error.message ? error.message : fallback, "error", true);
					}
				} finally {
					setLocalBusy(false);
				}
			};

			const loadCardDetail = async (detail) => {
				const route = `my-territories/${encodeURIComponent(detail.territoryId)}`;
				try {
					const info = parseTerritoryCard(await client.request("GET", route, { timeoutMs: READ_TIMEOUT_MS }));
					if (state.dialog !== overlay || activeDetail !== detail) return;
					detail.info = info;
					if (!info.mapCard) return;
					renderMapSection(detail);
					const bytes = await client.requestBytes(`${route}/preview`, {
						expectedRevision: info.mapCard.revision,
						expectedSize: info.mapCard.byteSize,
						timeoutMs: READ_TIMEOUT_MS,
					});
					try {
						if (state.dialog !== overlay || activeDetail !== detail) return;
						const url = URL.createObjectURL(new Blob([bytes], { type: "image/jpeg" }));
						registerPreviewUrl(url);
						detail.mapUrl = url;
					} finally {
						bytes.fill(0);
					}
				} catch (error) {
					if (state.dialog !== overlay || activeDetail !== detail) return;
					if (isScopeError(error)) {
						closeDialog();
						await handleScopeError(error);
						return;
					}
					if (error?.status === 404) {
						activeDetail = null;
						revokeOwnPreviews();
						const refreshed = await loadWithErrorState();
						if (state.dialog !== overlay) return;
						const gone = "This territory card is no longer checked out to you.";
						message(refreshed ? `${gone} The list was refreshed.` : gone, "error", true);
						return;
					}
					detail.error = error instanceof TypeError && typeof error.status !== "number"
						? "You are offline. The card could not be loaded. Try again when you are connected."
						: (error instanceof Error && error.message ? error.message : "The card could not be loaded.");
				} finally {
					detail.loading = false;
					renderMapSection(detail);
				}
			};

			const openCard = (card) => {
				revokeOwnPreviews();
				const detail = {
					territoryId: card.territoryId,
					cardNumber: card.number,
					info: null,
					mapUrl: null,
					loading: true,
					error: "",
					mapSection: null,
				};
				activeDetail = detail;
				if (currentData) draw(currentData);
				loadCardDetail(detail).catch(() => {});
			};

			const returnCard = (card, dateCompleted, today) => {
				let payload;
				try {
					const value = checkedServantDate(dateCompleted, today);
					if (value < card.dateAssigned) {
						throw new Error(`This card was assigned on ${shortSiteDate(card.dateAssigned)}. Choose that day or later.`);
					}
					payload = territoryReturnBody({ dateCompleted: value, today });
				} catch (error) {
					message(error instanceof Error && error.message ? error.message : "Choose a valid return date.", "error", true);
					return Promise.resolve();
				}
				return send(
					`my-territories/${encodeURIComponent(card.territoryId)}/return`,
					payload,
					(raw) => `Territory ${parseReturn(raw).territoryNumber} returned. Thank you.`,
					(error) => (error.status === 404 ? "This card is no longer checked out to you." : error.message),
					"The card may not have been returned.",
					{ closeCardOnDone: true }
				);
			};

			const fallbackDetailSection = (card, today) => {
				const section = element("section", "clm-app-card");
				const title = cardTitle(card);
				section.append(element("h3", "clm-section-title", title));
				const meta = element("div", "clm-territory-meta");
				meta.append(element("p", "clm-territory-holder", `Assigned ${shortSiteDate(card.dateAssigned)}`));
				const badge = dueBadge ? dueBadge(card, shortSiteDate) : fallbackDueBadge(card);
				const badgeRow = element("p", "clm-territory-badge-row");
				badgeRow.append(element("span", badge.className, badge.text));
				meta.append(badgeRow);
				if (card.groupLabel) meta.append(element("p", "clm-help", `Group: ${card.groupLabel}`));
				section.append(meta);
				const actions = element("div", "clm-territory-actions");
				const showStepOne = () => {
					const btn = element("button", "clm-button", "Return card");
					btn.type = "button";
					btn.setAttribute("aria-label", adminAccessibleLabel("Return card", title));
					btn.addEventListener("click", () => {
						const form = element("div", "clm-app-form clm-territory-form");
						form.setAttribute("role", "group");
						form.setAttribute("aria-label", "Return this territory card");
						const date = document.createElement("input");
						date.type = "date";
						date.required = true;
						date.value = today;
						date.min = card.dateAssigned;
						date.max = today;
						const confirmBtn = element("button", "clm-button clm-button--primary", "Confirm return");
						confirmBtn.type = "button";
						const cancelBtn = element("button", "clm-button clm-territory-secondary", "Cancel");
						cancelBtn.type = "button";
						confirmBtn.addEventListener("click", () => {
							returnCard(card, date.value, today);
						});
						cancelBtn.addEventListener("click", showStepOne);
						form.append(
							element("p", "clm-territory-form-title", "Return this territory card"),
							field("Date completed", date),
							confirmBtn,
							cancelBtn
						);
						actions.replaceChildren(form);
						date.focus({ preventScroll: true });
					});
					actions.replaceChildren(btn);
				};
				showStepOne();
				section.append(actions);
				return section;
			};

			const drawDetail = (data, card) => {
				const back = element("button", "clm-button clm-territory-secondary", "Back to my territories");
				back.type = "button";
				back.addEventListener("click", () => {
					activeDetail = null;
					revokeOwnPreviews();
					draw(data);
				});
				const summary = buildDetailSection
					? buildDetailSection(document, {
						card,
						today: data.today,
						formatDate: shortSiteDate,
						onConfirmReturn: (value) => returnCard(card, value, data.today),
						onValidationError: (text) => message(text, "error", true),
						headingTag: "h3",
						headingId: "clm-admin-territory-card-title",
						sectionClass: "clm-app-card",
						buttonClass: "clm-button",
						primaryButtonClass: "clm-button clm-button--primary",
						secondaryButtonClass: "clm-button clm-territory-secondary",
					})
					: fallbackDetailSection(card, data.today);
				summary.dataset.clmOwnTerritory = card.territoryId;

				const map = element("section", "clm-app-card");
				if (activeDetail) {
					activeDetail.mapSection = map;
					activeDetail.cardNumber = card.number;
				}
				map.replaceChildren(
					...(buildMapNodes
						? buildMapNodes(document, activeDetail, card.number)
						: fallbackMapNodes(activeDetail, card.number))
				);
				body.replaceChildren(back, summary, map);
			};

			/** Draw the list or the open card; when that removes what had the focus, its heading takes it. */
			const draw = (data) => {
				const hadFocus = body.contains(document.activeElement);
				drawBody(data);
				if (hadFocus && !body.contains(document.activeElement)) {
					adminFocusSectionHeading(activeDetail ? body.querySelector("h3") : overlay.querySelector("h2"));
				}
			};

			const drawBody = (data) => {
				const viewState = buildViewState ? buildViewState(data) : fallbackViewState(data);
				if (activeDetail) {
					const heldCard = viewState.cards.find((card) => card.territoryId === activeDetail.territoryId) || null;
					if (heldCard) {
						drawDetail(data, heldCard);
						return;
					}
					activeDetail = null;
					revokeOwnPreviews();
				}

				body.replaceChildren();
				if (viewState.cards.length === 0) {
					body.append(element("p", "clm-empty-state", "You do not have any personal territory cards checked out right now."));
				}
				for (const card of viewState.cards) {
					const title = cardTitle(card);
					const row = element("article", "clm-app-card");
					row.dataset.clmOwnTerritory = card.territoryId;
					const meta = element("div", "clm-territory-meta");
					meta.append(element("p", "clm-territory-holder", `Assigned ${shortSiteDate(card.dateAssigned)}`));
					const badge = dueBadge ? dueBadge(card, shortSiteDate) : fallbackDueBadge(card);
					const [badgeRow = element("p", "clm-territory-badge-row")] = territoryTypeRow(card);
					badgeRow.append(element("span", badge.className, badge.text));
					meta.append(badgeRow);
					if (card.groupLabel) meta.append(element("p", "clm-help", `Group: ${card.groupLabel}`));
					const openBtn = element("button", "clm-button", "Open card");
					openBtn.type = "button";
					openBtn.setAttribute("aria-label", adminAccessibleLabel("Open card", title));
					openBtn.addEventListener("click", () => openCard(card));
					row.append(
						element("p", "clm-assignment-title", title),
						meta,
						openBtn
					);
					body.append(row);
				}

				const requestSection = element("section", "clm-app-card");
				requestSection.append(element("h3", "clm-section-title", "Personal territory requests"));
				if (viewState.hasOpenRequest) {
					requestSection.append(
						buildPendingCard
							? buildPendingCard(document, viewState.openRequests)
							: fallbackPendingCard(viewState.openRequests)
					);
				} else {
					const reqActions = element("div", "clm-territory-actions");
					const showRequestButton = () => {
						const reqBtn = element("button", "clm-button", "Request a personal territory");
						reqBtn.type = "button";
						reqBtn.addEventListener("click", () => {
							const requestForm = element("form", "clm-app-form clm-territory-form");
							requestForm.append(element("p", "clm-territory-form-title", "Request a personal territory card"));
							const note = document.createElement("input");
							note.type = "text";
							note.maxLength = 240;
							note.placeholder = "Optional note (e.g. near home)";
							const sendBtn = element("button", "clm-button clm-button--primary", "Send request");
							sendBtn.type = "submit";
							const cancelBtn = element("button", "clm-button clm-territory-secondary", "Cancel");
							cancelBtn.type = "button";
							cancelBtn.addEventListener("click", showRequestButton);
							requestForm.append(field("Note (optional)", note), sendBtn, cancelBtn);
							requestForm.addEventListener("submit", (event) => {
								event.preventDefault();
								let payload;
								try {
									payload = requestBody({ note: note.value });
								} catch (error) {
									message(error instanceof Error && error.message ? error.message : "Check your note and try again.", "error", true);
									return;
								}
								send(
									"my-territories/requests",
									payload,
									() => "Your personal territory request was sent.",
									(error) => (serverErrorCode(error) === "request_exists" ? "A request from you is already waiting for an answer." : error.message),
									"Your request may not have been sent."
								);
							});
							reqActions.replaceChildren(requestForm);
							note.focus({ preventScroll: true });
						});
						reqActions.replaceChildren(reqBtn);
					};
					showRequestButton();
					requestSection.append(reqActions);
				}
				if (viewState.decidedRequests.length > 0) {
					const reqList = element("ul", "clm-territory-decided");
					for (const req of viewState.decidedRequests) {
						const statusWord = req.status === "approved" ? "Approved" : "Declined";
						const notePart = req.note ? ` — ${req.note}` : "";
						reqList.append(element("li", "", `${requestTitle(req)}: ${statusWord}${notePart}`));
					}
					requestSection.append(reqList);
				}
				body.append(requestSection);
			};

			loadWithErrorState(false);
		}, () => {
			activeDetail = null;
			revokeOwnPreviews();
		});
	}

	const SELF_REPORT_MONTHS = ["", "January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
	const SELF_REPORT_DATE_RE = /^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/;

	function selfReportDayLabel(date) {
		if (!SELF_REPORT_DATE_RE.test(String(date || ""))) return String(date || "");
		const [year, month, day] = String(date).split("-").map(Number);
		return `${day} ${SELF_REPORT_MONTHS[month] || ""} ${year}`;
	}

	function selfReportSummaryLine(report) {
		const parts = [report.sharedInMinistry ? "Shared in the ministry" : "Did not share in the ministry"];
		if (report.bibleStudies > 0) parts.push(`${report.bibleStudies} Bible ${report.bibleStudies === 1 ? "study" : "studies"}`);
		if (report.auxiliaryPioneer) parts.push("Auxiliary pioneer");
		if (report.hours !== null && report.hours !== undefined) parts.push(`${report.hours} hours`);
		// Beside the hours, never part of them.
		if (Number(report.creditHours) > 0) parts.push(`${report.creditHours} credit hours`);
		return parts.join(" · ");
	}

	function selfReportSentText(report, person) {
		if (!report) return "Not sent yet.";
		if (report.sentBy === "congregation") return "Recorded by the secretary. Ask the secretary if it needs to change.";
		if (report.sentBy === "you") return "Sent by you. You can still correct it.";
		if (report.sentBy === "publisher") return `Sent by ${person.displayName}. You can still correct it.`;
		return "Sent by someone else who reports for this publisher. You can still correct it.";
	}

	/**
	 * The card that asks for the linked publisher's family's emergency information, or null when
	 * nobody asks, over a saved copy, or on an older ./core, which does not know of it.
	 */
	function emergencyRequestCard() {
		const request = state.profile?.emergencyInfoRequest;
		const build = newerCoreFunction("emergencyInfoRequestCard");
		if (!request || !build || !hasScope("assignments:self") || state.offlineMode || overviewIsSaved()) return null;
		const card = build(document, request, { onOpen: () => openAdminSelfEmergencyDialog() });
		overviewControl(card.querySelector("button"), "emergency-info-request");
		return card;
	}

	/**
	 * The family has answered: saved or confirmed here, or by somebody else in it. The card goes
	 * now and not at the next refresh, and WordPress has taken the notice about it out of the
	 * unread ones, so the Inbox is read again. The profile is a new one, also when it held no
	 * request: a GET me sent before the answer is not taken then (see readProfileOnRefresh).
	 */
	function endEmergencyRequest() {
		if (!state.mounted || !state.profile) return;
		state.profile = { ...state.profile, emergencyInfoRequest: null };
		redrawOverview();
		rereadInboxWithRequests().catch(() => {});
	}

	/** An alert that asks for the family's emergency information: the form that answers it, over the Overview. */
	function openEmergencyFromAlert() {
		if (!sectionShown("overview") || !hasScope("assignments:self") || state.offlineMode) return;
		// Closed again, the focus goes to the card's button, or to the title when there is no card.
		state.overviewControl = "emergency-info-request";
		openAdminSelfEmergencyDialog({ checkRequest: true });
	}

	/**
	 * The linked person's own family emergency information. With checkRequest (opened from an
	 * alert) a request the profile does not know of yet is looked up too, before the form is drawn.
	 */
	function openAdminSelfEmergencyDialog({ checkRequest = false } = {}) {
		const parseInfo = newerCoreFunction("parseSelfEmergencyInfo");
		const buildPayload = newerCoreFunction("buildSelfEmergencyInfoPayload");
		const formatTime = newerCoreFunction("formatWordPressUtcTime");
		// Not on a ./core from before the elders could ask for it (plugin 0.1.336).
		const parseConfirmation = newerCoreFunction("parseEmergencyInfoConfirmation");
		const answered = newerCoreFunction("emergencyInfoRequestAnswered");
		const sameRecord = newerCoreFunction("sameSelfEmergencyRecord");
		const notSavedText = newerCoreFunction("selfEmergencyNotSavedText");
		if (!parseInfo || !buildPayload) {
			message("Emergency info tools are still updating. Refresh the page and try again.", "error", true);
			return;
		}
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Family emergency info"));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading family emergency info…"));
			overlay.append(body);

			const errorText = (error, fallback) => (error instanceof Error ? error.message : fallback);
			// WordPress refuses a form whose version of the record is not the saved one.
			const isStale = (error) => error?.status === 409 || ["stale_row", "conflict"].includes(String(error?.code || "").replace(/^clm_/, ""));
			// The saved record after such a refusal; null for another error, or when it could not be read.
			const readSaved = async (error) => {
				if (!isStale(error)) return null;
				try {
					return parseInfo(await client.request("GET", "self-emergency-info"));
				} catch {
					return null;
				}
			};
			// Somebody else in the family may have been first.
			const endIfAnswered = (info) => {
				if (info.canEdit && answered?.(state.profile?.emergencyInfoRequest, info.updatedAt)) endEmergencyRequest();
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
					// WordPress's time (UTC) in this device's own time; info.updatedAt itself goes back as expectedUpdatedAt.
					header.textContent = [
						info.familyName,
						info.updatedAt && `Updated ${formatTime ? formatTime(info.updatedAt) : info.updatedAt}`,
					].filter(Boolean).join(" · ");
					header.hidden = header.textContent === "";
				};
				showHeader();
				body.append(header);
				const payload = info.payload || {};
				if (!info.canEdit) {
					// WordPress sends the record only to whoever may change it, so the others hear
					// whether one is on file, in Android's words (selfEmergencyNotPrimaryText), as the
					// publisher web app says it.
					body.append(element("p", "clm-app-notice", `Only your family\u2019s primary contact can see and change this. Your family has ${info.hasRecord ? "a record on file" : "no record on file yet"}.`));
					return;
				}

				const form = element("form", "clm-app-form");
				const field = (labelText, control) => {
					const wrap = element("label", "clm-app-field");
					wrap.append(element("span", "", labelText), control);
					return wrap;
				};
				const inputBox = (val, type = "text", maxLen = 200, required = false) => {
					const el = document.createElement("input");
					el.type = type;
					el.value = val || "";
					el.maxLength = maxLen;
					if (required) el.required = true;
					return el;
				};

				// The fields WordPress requires, at its lengths (Emergency::overseer_payload), as the
				// WordPress public form marks them: an incomplete form is never sent.
				const contactName = inputBox(payload.contactName, "text", 120, true);
				const contactPhone = inputBox(payload.contactPhone, "tel", 40, true);
				const contactEmail = inputBox(payload.contactEmail, "email", 254);

				const makeAddressFields = (legendText, addr = {}) => {
					const fs = element("fieldset", "clm-emergency-fieldset");
					fs.append(element("legend", "", legendText));
					const line1 = inputBox(addr?.line1, "text", 160, true);
					const line2 = inputBox(addr?.line2, "text", 160);
					const unit = inputBox(addr?.unit, "text", 80);
					const suburb = inputBox(addr?.suburb, "text", 80);
					const city = inputBox(addr?.city, "text", 80, true);
					const province = inputBox(addr?.province, "text", 80);
					const postalCode = inputBox(addr?.postalCode, "text", 20);
					const country = inputBox(addr?.country, "text", 80, true);
					fs.append(
						field("Street address", line1),
						field("Address line 2", line2),
						field("Unit / apartment", unit),
						field("Suburb", suburb),
						field("City / town", city),
						field("Province / state", province),
						field("Postal code", postalCode),
						field("Country", country)
					);
					return {
						fs,
						read: () => ({
							line1: line1.value,
							line2: line2.value,
							unit: unit.value,
							suburb: suburb.value,
							city: city.value,
							province: province.value,
							postalCode: postalCode.value,
							country: country.value,
						}),
					};
				};

				const curAddr = makeAddressFields("Current address", payload.currentAddress);
				const emergencyContactName = inputBox(payload.emergencyContactName, "text", 120, true);
				const emergencyContactRelationship = inputBox(payload.emergencyContactRelationship, "text", 80);
				const emergencyContactPhone = inputBox(payload.emergencyContactPhone, "tel", 40, true);
				const emergencyContactEmail = inputBox(payload.emergencyContactEmail, "email", 254);
				const emAddr = makeAddressFields("Emergency contact address", payload.emergencyAddress);
				const notesInput = document.createElement("textarea");
				notesInput.rows = 3;
				notesInput.maxLength = 2000;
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
				const confirmBox = info.hasRecord && info.updatedAt && state.profile?.emergencyInfoRequest && parseConfirmation
					? element("div", "clm-dialog-stack")
					: null;
				const confirmBtn = element("button", "clm-button", "Still up to date");
				confirmBtn.type = "button";
				confirmBtn.dataset.clmEmergencyConfirm = "1";
				confirmBox?.append(element("p", "clm-help", "Is everything still right? Then there is nothing to change."), confirmBtn);
				const setSaving = (on) => {
					saveBtn.disabled = on;
					confirmBtn.disabled = on;
				};
				// The saved record, read after a refusal. When only its version is new (somebody confirmed it,
				// or this device did and the answer was lost), the form stays with all that was typed and takes
				// that version. Any other record is drawn in its place, and the caller says so. True when it stayed.
				// "sent" is what this form sent itself: that is no change by somebody else either.
				const takeSaved = (saved, sent = []) => {
					if (![info, ...sent].some((known) => sameRecord?.(known, saved))) {
						drawInfo(saved);
						return false;
					}
					info = saved;
					showHeader();
					endIfAnswered(info);
					if (!state.profile?.emergencyInfoRequest) confirmBox?.remove();
					return true;
				};
				confirmBtn.addEventListener("click", async () => {
					message("");
					setSaving(true);
					try {
						const { updatedAt } = parseConfirmation(await client.request("POST", "self-emergency-info/confirm", { body: { expectedUpdatedAt: info.updatedAt } }));
						// The form stays as it is: a later save names this version, or WordPress would refuse it.
						info = { ...info, updatedAt };
						showHeader();
						confirmBox.remove();
						endEmergencyRequest();
						message("Thank you. Your family emergency info is confirmed as up to date.", "success", true, { inDialog: state.dialog === overlay });
					} catch (error) {
						const saved = await readSaved(error);
						if (saved) takeSaved(saved);
						// Confirmed by somebody else in the family, or by this device when only the answer was lost.
						if (saved && !state.profile?.emergencyInfoRequest) {
							message("Your family has answered already. This is what is saved now.", "success", true, { inDialog: state.dialog === overlay });
						} else {
							message(errorText(error, "Family emergency info could not be confirmed."), "error", true);
						}
					} finally {
						setSaving(false);
					}
				});

				form.append(
					field("Family contact name", contactName),
					field("Family contact phone", contactPhone),
					field("Family contact email", contactEmail),
					curAddr.fs,
					field("Emergency contact name", emergencyContactName),
					field("Relationship", emergencyContactRelationship),
					field("Emergency contact phone", emergencyContactPhone),
					field("Emergency contact email", emergencyContactEmail),
					emAddr.fs,
					field("Additional notes", notesInput),
					saveBtn,
					...(confirmBox ? [confirmBox] : [])
				);
				const syncConfirm = () => {
					if (confirmBox) confirmBox.hidden = JSON.stringify(readDraft()) !== asSaved;
				};
				form.addEventListener("input", syncConfirm);
				form.addEventListener("change", syncConfirm);

				// Each save this form sent: its answer can be lost, and then WordPress has it all the same.
				const sent = [];
				form.addEventListener("submit", async (event) => {
					event.preventDefault();
					message("");
					const built = buildPayload(readDraft(), info);
					if (built.error) {
						message(built.error, "error", true);
						return;
					}
					const send = async () => parseInfo(await client.request("PUT", "self-emergency-info", { body: { ...built.payload, expectedUpdatedAt: info.updatedAt } }));
					sent.push({ ...info, hasRecord: true, payload: built.payload });
					setSaving(true);
					try {
						let updated;
						try {
							updated = await send();
						} catch (error) {
							const saved = await readSaved(error);
							if (!saved) throw error;
							if (!takeSaved(saved, sent)) {
								message(notSavedText?.(saved) ?? errorText(error, "Family emergency info could not be saved."), "error", true);
								return;
							}
							// Nobody else changed the details, so the save goes once more, under the new version.
							updated = await send();
						}
						// Before the form is drawn again, so that it no longer offers to confirm.
						endEmergencyRequest();
						drawInfo(updated);
						sayInDialog(overlay, "Family emergency info saved.");
					} catch (error) {
						message((isStale(error) && notSavedText?.(null)) || errorText(error, "Family emergency info could not be saved."), "error", true);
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
					client.request("GET", "self-emergency-info"),
					// Extra: the form opens without it too.
					checkRequest && !state.profile?.emergencyInfoRequest ? readProfileOnRefresh() : null,
				])
					.then(([raw]) => {
						if (state.dialog !== overlay || gen !== loadGen) return;
						drawInfo(parseInfo(raw));
						if (isRetry) overlay.querySelector?.("h2, h3")?.focus?.({ preventScroll: true });
					})
					.catch((error) => {
						if (state.dialog !== overlay || gen !== loadGen) return;
						message("");
						renderAdminLoadErrorState(
							body,
							error instanceof Error && error.message ? error.message : "Family emergency info could not be loaded.",
							() => loadEmergency(true),
							{ doc: document, embedded: true, loadingText: "Loading family emergency info…" }
						);
					});
			};
			loadEmergency(false);
		});
	}

	function openAdminMyOutlinesDialog() {
		let activeFilterStatus = null;
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "My public talk outlines"));
			overlay.append(element("p", "clm-help", "Suggest changes to the talk outlines you can give. Nothing changes until the public talk overseer accepts the list."));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading your outlines…"));
			overlay.append(body);

			const drawOutlines = (raw) => {
				activeFilterStatus?.clear();
				activeFilterStatus = null;
				body.replaceChildren();
				if (raw?.enabled === false) {
					body.append(element("p", "clm-app-notice", "Talk outline suggestions are turned off in this congregation."));
					return;
				}
				if (raw?.approved === false) {
					body.append(element("p", "clm-app-notice", "Only approved local speakers can suggest changes to their talk outlines."));
					return;
				}
				const outlines = Array.isArray(raw?.outlines) ? raw.outlines.filter((o) => o && o.active !== false) : [];
				const pending = Array.isArray(raw?.pending) ? raw.pending : null;
				const initialIds = new Set((pending !== null ? pending : (Array.isArray(raw?.selected) ? raw.selected : [])).map(String));
				if (pending !== null) {
					body.append(element("p", "clm-app-notice", "A suggestion is already waiting for the public talk overseer. Sending replaces it."));
				}
				if (outlines.length === 0) {
					body.append(element("p", "clm-help", "No active public talk outlines are available."));
					return;
				}
				const filterStatus = newerCoreFunction("createFilterStatusRegion")?.(document) ?? null;
				activeFilterStatus = filterStatus;
				const search = document.createElement("input");
				search.type = "search";
				search.placeholder = "Search outlines";
				const searchWrap = element("label", "clm-app-field");
				searchWrap.append(element("span", "", "Filter outlines"), search);

				const list = element("div", "clm-talk-outline-list");
				const rows = outlines.map((outline) => {
					const box = document.createElement("input");
					box.type = "checkbox";
					box.checked = initialIds.has(String(outline.id));
					box.dataset.outlineId = String(outline.id);
					const label = element("label", "clm-talk-outline-item", `${outline.number}. ${outline.title}`);
					label.prepend(box);
					list.append(label);
					return { box, label };
				});

				search.addEventListener("input", () => {
					const query = search.value.trim().toLowerCase();
					let visibleCount = 0;
					for (const row of rows) {
						const hide = query !== "" && !row.label.textContent.toLowerCase().includes(query);
						row.label.hidden = hide;
						if (!hide) visibleCount += 1;
					}
					filterStatus?.announceCount(visibleCount, "outline", "outlines", "No outlines match.", query !== "");
				});

				const saveBtn = element("button", "clm-button clm-button--primary", pending !== null ? "Replace pending suggestion" : "Send to overseer");
				saveBtn.type = "button";
				saveBtn.addEventListener("click", async () => {
					saveBtn.disabled = true;
					message("");
					try {
						const outlineIds = rows.filter((r) => r.box.checked).map((r) => r.box.dataset.outlineId);
						await client.request("POST", "my-public-talk-outlines", { body: { outlineIds } });
						const refreshed = await client.request("GET", "my-public-talk-outlines");
						drawOutlines(refreshed);
						sayInDialog(overlay, "Sent. The overseer will accept or reject it.");
					} catch (error) {
						message(error instanceof Error ? error.message : "The suggestion could not be sent.", "error", true);
					} finally {
						saveBtn.disabled = false;
					}
				});

				body.append(searchWrap, ...(filterStatus ? [filterStatus.node] : []), list, saveBtn);
			};

			let loadGen = 0;
			const loadOutlines = (isRetry = false) => {
				const gen = ++loadGen;
				return client.request("GET", "my-public-talk-outlines")
					.then((raw) => {
						if (state.dialog !== overlay || gen !== loadGen) return;
						drawOutlines(raw);
						if (isRetry) overlay.querySelector?.("h2, h3")?.focus?.({ preventScroll: true });
					})
					.catch((error) => {
						if (state.dialog !== overlay || gen !== loadGen) return;
						message("");
						renderAdminLoadErrorState(
							body,
							error instanceof Error && error.message ? error.message : "Outlines could not be loaded.",
							() => loadOutlines(true),
							{ doc: document, embedded: true, loadingText: "Loading your outlines…" }
						);
					});
			};
			loadOutlines(false);
		}, () => {
			activeFilterStatus?.clear();
			activeFilterStatus = null;
		});
	}

	function openAdminSelfReportDialog(onSaved = null) {
		const parseReports = newerCoreFunction("parseSelfReportsOverview");
		const buildPayload = newerCoreFunction("buildSelfReportPayload");
		if (!parseReports || !buildPayload) {
			message("Monthly report tools are still updating. Refresh the page and try again.", "error", true);
			return;
		}
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "My field service report"));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading monthly report form…"));
			overlay.append(body);

			// Each month's form on screen: what WordPress said when it was drawn, and whether something
			// was typed in it since. Sending one report leaves the others as they are.
			let drawnMonths = new Map();
			const reportMonthKey = (person, entry) => `${person.participantId}|${entry.year}|${entry.month}`;
			const drawReports = (data, sentKey = null) => {
				const before = drawnMonths;
				drawnMonths = new Map();
				body.replaceChildren();
				for (const person of data.people) {
					const card = element("section", "clm-app-card");
					card.append(element("h3", "clm-section-title", person.isSelf ? "Your report" : person.displayName));
					const ongoingPioneer = Boolean(person.pioneerStatus && person.pioneerStatus !== "none");
					for (const entry of person.reports) {
						const monthLabel = `${SELF_REPORT_MONTHS[entry.month] || ""} ${entry.year}`;
						const monthKey = reportMonthKey(person, entry);
						const signature = JSON.stringify([{ ...person, reports: null }, entry]);
						const shownMonth = before.get(monthKey);
						if (shownMonth && monthKey !== sentKey && shownMonth.signature === signature && shownMonth.unsent()) {
							drawnMonths.set(monthKey, shownMonth);
							card.append(shownMonth.node);
							continue;
						}
						const monthBox = element("div", "clm-report-month");
						monthBox.append(element("h4", "", monthLabel));
						const report = entry.report;
						if (report?.locked) {
							monthBox.append(
								element("p", "", selfReportSummaryLine(report)),
								element("p", "clm-help", selfReportSentText(report, person))
							);
							card.append(monthBox);
							continue;
						}
						if (!report && entry.dueFrom === null) {
							monthBox.append(element("p", "clm-help", "No report is needed for this month: it was before joining the congregation."));
							card.append(monthBox);
							continue;
						}
						const form = element("form", "clm-app-form clm-report-form");
						const field = (labelText, control) => {
							const wrap = element("label", "clm-app-field");
							wrap.append(element("span", "", labelText), control);
							return wrap;
						};
						const shared = document.createElement("input");
						shared.type = "checkbox";
						shared.checked = Boolean(report?.sharedInMinistry);
						const sharedRow = element("label", "clm-report-check");
						sharedRow.append(shared, document.createTextNode(" Shared in the ministry this month"));

						const studies = document.createElement("input");
						studies.type = "number";
						studies.min = "0";
						studies.max = "999";
						studies.inputMode = "numeric";
						studies.value = report ? String(report.bibleStudies ?? 0) : "";

						const auxiliary = document.createElement("input");
						auxiliary.type = "checkbox";
						// Ticked already for a continuous auxiliary pioneer, and for a month whose application was approved.
						auxiliary.checked = Boolean(report?.auxiliaryPioneer)
							|| (!report && (person.isContinuousAuxiliary === true || entry.auxiliaryApproved === true));
						const auxRow = element("label", "clm-report-check");
						auxRow.append(auxiliary, document.createTextNode(" Auxiliary pioneer this month"));

						const hours = document.createElement("input");
						hours.type = "number";
						hours.min = "0";
						hours.max = "744";
						// Two decimals, as WordPress, Android and the Field service list take (12.3 or 7.15).
						hours.step = "0.01";
						hours.inputMode = "decimal";
						hours.value = report?.hours === null || report?.hours === undefined ? "" : String(report.hours);
						// Not the label itself: the pioneer log's buttons stand under the box.
						const hoursField = element("div", "clm-report-field");
						hoursField.append(field("Hours", hours));

						// Credit hours have a box of their own, only when WordPress says this person reports them.
						const credit = document.createElement("input");
						credit.type = "number";
						credit.min = "0";
						credit.max = "744";
						credit.step = "0.01";
						credit.inputMode = "decimal";
						credit.value = Number(report?.creditHours) > 0 ? String(report.creditHours) : "";
						const creditField = field("Credit hours (optional)", credit);
						creditField.append(element("small", "clm-help", "Not part of the hours above."));

						const remarks = document.createElement("textarea");
						remarks.rows = 2;
						remarks.maxLength = 1000;
						remarks.value = report?.remarks || "";

						const sync = () => {
							hoursField.hidden = !(ongoingPioneer || auxiliary.checked);
							if (hoursField.hidden) hours.value = "";
							if (Number(studies.value) > 0 || Number(hours.value) > 0 || (!ongoingPioneer && auxiliary.checked)) {
								shared.checked = true;
							}
						};
						for (const ctrl of [auxiliary, studies, hours]) ctrl.addEventListener("input", sync);
						auxiliary.addEventListener("change", sync);
						sync();
						const typed = () => JSON.stringify([shared.checked, studies.value, auxiliary.checked, hours.value, credit.value, remarks.value]);
						const drawn = typed();
						let openedEarly = false;
						drawnMonths.set(monthKey, { node: monthBox, signature, unsent: () => openedEarly || typed() !== drawn });

						const saveBtn = element("button", "clm-button clm-button--primary", report ? "Update report" : "Send report");
						saveBtn.type = "submit";
						form.append(sharedRow, field("Bible studies conducted", studies));
						if (!ongoingPioneer) form.append(auxRow);
						form.append(hoursField);
						if (person.reportsCredit === true) form.append(creditField);
						// "Use my pioneer log", as in the publishers' web app; null for whoever keeps none.
						const logBlock = ownSectionNames().includes("pioneer-hours") ? newerCoreFunction("pioneerLogReportBlock")?.(document, {
							profile: state.profile,
							person,
							entry,
							label: monthLabel,
							hours,
							credit,
							onFilled: sync,
							request: (method, path, options) => client.request(method, path, options),
							onError: (error, fallback, block) => {
								if (serverErrorCode(error) === "pioneer_hours_forbidden") {
									state.pioneerHoursRefused = true;
									block.hidden = true;
								}
								// Not once the window was closed or drawn again.
								if (block.isConnected) message(error instanceof Error ? error.message : fallback, "error", true);
							},
						}) : null;
						if (logBlock) hoursField.append(logBlock);
						form.append(field("Comments for the secretary (optional)", remarks), saveBtn);

						form.addEventListener("submit", async (event) => {
							event.preventDefault();
							message("");
							const built = buildPayload(person, entry, {
								sharedInMinistry: shared.checked,
								bibleStudies: studies.value,
								auxiliaryPioneer: !ongoingPioneer && auxiliary.checked,
								hours: hoursField.hidden ? "" : hours.value,
								creditHours: credit.value,
								remarks: remarks.value,
							});
							if (built.error) {
								message(built.error, "error", true);
								return;
							}
							saveBtn.disabled = true;
							try {
								const updated = parseReports(await client.request("PUT", "reports", { body: built.payload }));
								takeSelfReports(updated);
								drawReports(updated, monthKey);
								// By name once there is more than one person to send for.
								const whose = updated.people.length < 2 ? "Report" : person.isSelf ? "Your report" : `${person.displayName}’s report`;
								sayInDialog(overlay, `${whose} for ${monthLabel} sent.`);
								if (typeof onSaved === "function") onSaved(updated);
								// It counts among the reports the Overview and More speak of.
								readAgainAfterChange("reports");
							} catch (error) {
								message(error instanceof Error ? error.message : "The report could not be sent.", "error", true);
							} finally {
								saveBtn.disabled = false;
							}
						});

						if (!report && !entry.due) {
							const earlyBtn = element("button", "clm-button", "Send early");
							earlyBtn.type = "button";
							earlyBtn.setAttribute("aria-label", adminAccessibleLabel("Send early", `report for ${monthLabel}`));
							form.hidden = true;
							earlyBtn.addEventListener("click", () => {
								form.hidden = false;
								earlyBtn.hidden = true;
								openedEarly = true;
								shared.focus();
							});
							monthBox.append(
								element("p", "clm-help", `Due from ${selfReportDayLabel(entry.dueFrom)}. You can send it early.`),
								earlyBtn,
								form
							);
						} else {
							monthBox.append(form, element("p", "clm-help", selfReportSentText(report, person)));
						}
						card.append(monthBox);
					}
					body.append(card);
				}
			};

			let loadGen = 0;
			const loadReports = (isRetry = false) => {
				const gen = ++loadGen;
				return client.request("GET", "reports")
					.then((raw) => {
						if (state.dialog !== overlay || gen !== loadGen) return;
						const parsed = parseReports(raw);
						takeSelfReports(parsed);
						drawReports(parsed);
						if (isRetry) overlay.querySelector?.("h2, h3")?.focus?.({ preventScroll: true });
					})
					.catch((error) => {
						if (state.dialog !== overlay || gen !== loadGen) return;
						message("");
						renderAdminLoadErrorState(
							body,
							error instanceof Error && error.message ? error.message : "Your report could not be loaded right now.",
							() => loadReports(true),
							{ doc: document, embedded: true, loadingText: "Loading monthly report form…" }
						);
					});
			};
			loadReports(false);
		});
	}

	/* A person's own Pioneer hours and application for auxiliary pioneer service (since plugin
	 * 0.1.240), for an administrator device linked to a publisher: the buttons sit beside My
	 * report, and each section opens over the section it was opened from, drawn by ./admin-ops
	 * as the participant app draws it. WordPress checks who may use them on every request. */

	const OWN_SECTION_TITLES = { "pioneer-hours": "Pioneer hours", "auxiliary-pioneer": "Auxiliary pioneer" };

	/** Which of the two this device offers now. None while the page still holds an older ./core. */
	function ownSectionNames() {
		const profile = state.profile;
		if (!hasScope("assignments:self") || state.offlineMode || !profile?.participant?.participantId) return [];
		// An older ./core does not read GET me's pioneerHours: neither is offered until the app is opened again.
		if (typeof profile.pioneerHours !== "boolean") return [];
		// A regular pioneer keeps hours; everyone else may ask to auxiliary pioneer (WordPress says who may).
		// So does a special pioneer or field missionary, without a goal.
		if (profile.pioneerHours || ownPioneerHoursTotals()) return state.pioneerHoursRefused ? [] : ["pioneer-hours"];
		// An approved auxiliary pioneer (since plugin 0.1.269) keeps hours too, and can still apply for another month.
		if (ownPioneerHoursAuxiliary() && !state.pioneerHoursRefused) return ["pioneer-hours", "auxiliary-pioneer"];
		return ["auxiliary-pioneer"];
	}

	/** GET me said the linked publisher is an approved auxiliary pioneer: only then is auxiliary=1 sent. */
	function ownPioneerHoursAuxiliary() {
		return state.profile?.pioneerHoursAuxiliary === true && state.profile.pioneerHours !== true;
	}

	/** GET me said the linked publisher has totals and no goal: only then is totals=1 sent. */
	function ownPioneerHoursTotals() {
		return state.profile?.pioneerHoursTotals === true && state.profile.pioneerHours !== true && !ownPioneerHoursAuxiliary();
	}

	function ownSectionButtons() {
		return ownSectionNames().map((name) => {
			const button = element("button", "clm-button", OWN_SECTION_TITLES[name]);
			button.type = "button";
			button.dataset.clmOwnSection = name;
			button.addEventListener("click", () => openOwnSection(name));
			return button;
		});
	}

	/** Whether Pioneer hours or the application form is on screen now, over the section it was opened from. */
	function ownSectionCovers() {
		return state.ownSection !== null && content.querySelector("[data-clm-own-section-open]") !== null;
	}

	/** Open Pioneer hours or the application form over the section shown, or from More; Back shows that again. */
	function openOwnSection(name, { skipDirtyGuard = false, fromMore = false } = {}) {
		if (fromMore && ownSectionNames().includes(name)) {
			state.moreOpen = false;
		}
		const tab = state.tabs.find((entry) => entry.id === state.activeTab);
		if (!tab || !sectionShown(tab.id) || !ownSectionNames().includes(name)) return;
		// It takes the place of the section under it, so what was typed there would go.
		if (!skipDirtyGuard && leavingNeedsQuestion()) {
			confirmBeforeLeavingDirtySection().then((ok) => {
				if (ok && state.mounted) openOwnSection(name, { skipDirtyGuard: true });
			});
			return;
		}
		clearActiveDirtyGuard();
		closeDialog({ restoreFocus: false });
		hideToast();
		clearSectionMessage();
		state.ownSectionGeneration += 1;
		const generation = state.ownSectionGeneration;
		state.ownSection = { name, tabId: tab.id, fromMore };
		// It is over the Overview then: a file that a notice there still loads must not open here.
		topNoticeCards?.leave();
		// A section left behind is not kept (see renderOpsTab).
		state.opsLoaded = null;
		const back = element("button", "clm-button clm-own-section-back", `Back to ${tab.label}`);
		back.type = "button";
		back.addEventListener("click", () => {
			showTab(tab.id, { trail: state.screenTrail }).catch(() => {});
		});
		const body = element("div", "clm-own-section-body");
		body.dataset.clmOwnSectionOpen = name;
		body.append(element("p", "clm-empty-state", `Loading ${OWN_SECTION_TITLES[name]}…`));
		// From More, the top bar has the title and the way back.
		content.replaceChildren(...(fromMore ? [] : [back]), body);
		if (fromMore) {
			renderNav();
			adminFocusSectionHeading(titleHeading);
		}
		if (typeof window.scrollTo === "function") window.scrollTo(0, 0);
		// Left (another section, the Inbox, More, a disconnect) or drawn over: nothing more is drawn or said.
		const current = () => state.mounted && generation === state.ownSectionGeneration && sectionShown(tab.id) && body.isConnected;
		mountOwnSection(name, body, current).catch(() => {});
	}

	async function mountOwnSection(name, body, current) {
		// As GET me said when the section was opened; it is opened again after a change.
		const auxiliary = name === "pioneer-hours" && ownPioneerHoursAuxiliary();
		const totals = name === "pioneer-hours" && ownPioneerHoursTotals();
		try {
			const ops = await import("./admin-ops");
			if (!current()) return;
			if (!ops || typeof ops.renderOpsSection !== "function") {
				throw new Error("This section is unavailable in this web app.");
			}
			await ops.renderOpsSection(name, body, {
				// A person's own: WordPress decides by the linked publisher, not by a scope.
				scopes: [],
				profile: null,
				isCurrent: current,
				onNotEligible: () => {
					// No longer someone who keeps Pioneer hours: the button goes until GET me says otherwise.
					if (name === "pioneer-hours") state.pioneerHoursRefused = true;
				},
				// The section asks for the auxiliary answer (auxiliary=1) only then.
				pioneerHoursAuxiliary: auxiliary,
				// The same for the answer without a goal (totals=1).
				pioneerHoursTotals: totals,
				request: async (method, path, options) => {
					if (!current()) throw new Error("This section was closed.");
					if (!ownSectionQueryAllowed(name, method, path, options?.query, auxiliary, totals)) {
						throw new Error("This request is not part of this section.");
					}
					if (method !== "GET" && !(await scopeAllowsWrite(path))) {
						throw new Error("This device is not allowed to perform that action.");
					}
					const answer = client.request(method, path, options || {});
					if (name === "auxiliary-pioneer" && method !== "GET") {
						// Sent or taken back: this account may be one of those who answer it. Also when the
						// section was left before WordPress answered.
						answer.then(applicationsChanged, (error) => {
							if (!isRefusal(error)) applicationsChanged();
						});
					}
					return answer;
				},
				helpers: {
					element,
					showMessage: (text, kind, focus, options) => {
						if (current()) message(text, kind, false, options);
					},
					withdrawMessage: (text) => {
						if (current()) withdrawToast(text);
					},
					mountAccessibleModal: mountAdminAccessibleModal,
					createValidationState: (alertEl) => createDialogValidationState(alertEl, "clm-ops-dialog-alert"),
					deliverPdf,
					createPdfShareController: createAdminPdfShareController,
				},
			});
		} catch (error) {
			if (!current()) return;
			renderAdminLoadErrorState(
				body,
				error instanceof Error && error.message ? error.message : "This section could not be loaded.",
				() => {
					if (!current()) return;
					return mountOwnSection(name, body, current);
				},
				{
					doc: document,
					embedded: true,
					loadingText: `Loading ${OWN_SECTION_TITLES[name] || "section"}…`,
					focusTarget: () => (current() ? (body.querySelector?.("h1, h2, h3, h4, h5, h6") || body) : null),
				}
			);
		}
	}

	/** "Closing prayer (Prayer)": the part, with its role in brackets only where that says more. */
	function ownPartName(item) {
		return item.roleLabel && item.roleLabel !== item.title ? `${item.title} (${item.roleLabel})` : item.title;
	}

	/** [goBack], from the Away dates dialog, opens that again once the notice is sent or this is closed ({ refusal }). */
	function openSendNoticeDialog(item, until, goBack = null) {
		const selfService = state.overviewSelfService;
		if (!selfService) return;
		// What WordPress refused the notice with, if it did.
		let refusal = "";
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", item.askLabel || "Can\u2019t do this part?"));
			overlay.append(element("p", "", `${ownPartName(item)} on ${friendlyDate(item.occurrenceDate)}.`));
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
			const wrap = element("label", "clm-app-field");
			wrap.append(element("span", "", `Reason (optional, up to ${selfService.reasonMaxLength} characters)`), reasonInput);
			const sendBtn = element("button", "clm-button clm-button--primary", "Tell the scheduler");
			sendBtn.type = "submit";
			form.append(
				element("p", "clm-help", `This tells whoever schedules this part without removing you right away. Last day to send: ${friendlyDate(until)}.`),
				wrap,
				sendBtn
			);
			form.addEventListener("submit", async (event) => {
				event.preventDefault();
				const dialog = state.dialog;
				if (!(await scopeAllowsWrite("assignment-notices"))) return;
				// Every button in the panel waits for the answer, Close too (see panelBusyWhile).
				setLocalBusy(true);
				message("");
				try {
					const response = await client.request("POST", "assignment-notices", {
						body: { target: item.id, reason: reasonInput.value.trim() },
					});
					const parseOwn = newerCoreFunction("parseOwnNotices");
					if (parseOwn && state.overviewSelfService) {
						state.overviewSelfService = Object.freeze({
							...state.overviewSelfService,
							notices: parseOwn(response),
						});
					}
					const back = state.dialog === dialog ? goBack : null;
					if (state.dialog === dialog) closeDialog();
					redrawOverview({ returnFocus: true });
					back?.({});
					// Back in the Away dates dialog the focus stays on the parts, where this one now says so.
					message("Notice sent to the scheduler.", "success", back === null, { inDialog: back !== null });
					toast("Notice sent to the scheduler.", "success");
					// The part is open again, and one more request waits.
					readAgainAfterChange("schedule");
				} catch (error) {
					if (isScopeError(error)) {
						if (state.dialog === dialog) closeDialog();
						await handleScopeError(error);
					} else {
						refusal = serverErrorCode(error);
						if (!isRefusal(error)) readAgainAfterChange("schedule");
						message(error instanceof Error ? error.message : "The notice could not be sent.", "error", true);
					}
				} finally {
					setLocalBusy(false);
				}
			});
			overlay.append(form);
		}, null, undefined, { onCancel: () => goBack?.({ refusal }) });
	}

	function confirmWithdrawNotice(item, notice) {
		openConfirmDialog({
			title: "Withdraw your notice?",
			body: `Tell the scheduler you can do ${ownPartName(item)} on ${friendlyDate(item.occurrenceDate)} after all?`,
			confirmLabel: "I can do it after all",
			onConfirm: panelBusyWhile(async () => {
				const confirmDialog = state.dialog;
				const path = `assignment-notices/${encodeURIComponent(notice.id)}/withdraw`;
				if (!(await scopeAllowsWrite(path))) return;
				try {
					const response = await client.request("POST", path, { body: {} });
					const parseOwn = newerCoreFunction("parseOwnNotices");
					if (parseOwn && state.overviewSelfService) {
						state.overviewSelfService = Object.freeze({
							...state.overviewSelfService,
							notices: parseOwn(response),
						});
					}
					if (state.dialog === confirmDialog) closeDialog();
					redrawOverview({ returnFocus: true });
					message("Notice withdrawn.", "success", true);
					toast("Notice withdrawn.", "success");
					readAgainAfterChange("schedule");
				} catch (error) {
					if (isScopeError(error)) {
						if (state.dialog === confirmDialog) closeDialog();
						await handleScopeError(error);
					} else {
						if (!isRefusal(error)) readAgainAfterChange("schedule");
						message(error instanceof Error ? error.message : "The notice could not be withdrawn.", "error", true);
					}
				}
			}),
		});
	}

	/*
	 * The administrator's Overview: what needs this account, what the next meetings still need, and
	 * the week of the person it is linked to. GET assignments (only for a linked account) opens the
	 * page; the schedule, the numbers and the hall plan follow one at a time and fill it in (see
	 * loadOverviewNumbers). What WordPress has not said is never shown as 0, or as nothing waiting.
	 */

	/** The congregation's date now: WordPress's, moved on with the clock while the page stays open. */
	function congregationToday() {
		const schedule = newerCoreFunction("rebaseScheduleToday")?.(state.schedule) ?? state.schedule;
		return [schedule?.today, ownOverview()?.today].filter(isValidIsoDate).sort().at(-1) ?? localTodayIso();
	}

	/** The person's own assignments, sorted into today, this week and later for today's date. */
	function ownOverview() {
		return newerCoreFunction("rebaseAssignmentOverview")?.(state.overview) ?? state.overview;
	}

	/** Whether "Your own week" is a copy saved on this device, with the rest of the page or on its own. */
	function ownWeekIsSaved() {
		return state.overviewFromCache || state.ownWeekSaved;
	}

	/** Whether the Overview shows a copy saved on this device, which is read-only and may be old. */
	function overviewIsSaved() {
		return state.needsOnlineBoot || state.overviewFromCache || state.scheduleFromCache;
	}

	/** What can wait for this account, in the order it is listed (see adminNeeds). */
	function needSources(meetings) {
		// An answer from before a change made here is read again.
		const read = (last, outdated) => (overviewIsSaved() ? "failed" : outdated && last === "answered" ? "loading" : last);
		const scheduleRead = read(state.scheduleRead, scheduleOutdated());
		// A month whose first name is near comes first: until it is published nobody is told.
		const sources = urgentDrafts().map(({ draft }) => ({ kind: draftNeedKind(draft), count: draft.waiting, read: scheduleRead }));
		const requests = openRequests();
		if (requests !== null) {
			// Whether WordPress should have sent a number that is not there, GET overview/admin says (see openRequests).
			const missing = state.numbersRead === "loading" ? "loading" : "failed";
			sources.push({ kind: "requests", count: requests.count, read: requests.all || scheduleRead !== "answered" ? scheduleRead : missing });
		}
		if (servantMode()) {
			const waiting = state.servant.requests.filter((request) => request.status === "open");
			const cardsRead = state.servantUnknown ? "failed" : state.cardRequestsOutdated ? "loading" : "answered";
			sources.push({ kind: "cardRequests", count: state.cardRequestsOutdated ? null : waiting.length, read: cardsRead });
		} else if (state.servantUnknown) {
			sources.push({ kind: "cardRequests", count: null, read: "failed" });
		}
		if (state.numbersRead !== "older") {
			const reports = adminNumber("reports");
			const attendance = adminNumber("attendance");
			const numberRead = (name) => read(state.numbersRead, numberOutdated(name));
			// Only who approves notices is sent this number, and WordPress leaves out the whole block when it
			// cannot read it. A plugin before 0.1.322 sends the block without it: then nothing is missing.
			const waiting = noticesWaiting();
			const answeredHere = numberOutdated("noticesWaiting");
			const approver = ["clm_coordinator", "clm_secretary"].includes(state.profile?.wpRole);
			if (noticeProposals !== null && (waiting !== null || answeredHere || (approver && !state.adminNumbers?.notices))) {
				sources.push({
					kind: "notices",
					count: waiting,
					read: waiting !== null && answeredHere ? read("answered", false) : numberRead("noticesWaiting"),
				});
			}
			if (hasScope("field-service:read") && !missingReportsHidden()) {
				sources.push({ kind: "reports", count: reports ? Math.max(0, reports.expected - reports.received) : null, read: numberRead("reports") });
			}
			// Also for an elder without a scope of it, whom WordPress may refuse all the same: then none
			// is missing. An attendant's few days are not in this number.
			const expected = hasScope("attendance:read") && hasScope("attendance:write");
			if (attendanceAccessKind(state.scopes, state.profile) === "edit" && (attendance || expected || numberRead("attendance") !== "answered")) {
				sources.push({ kind: "attendance", count: attendance ? attendance.toEnter : null, read: numberRead("attendance") });
			}
		}
		const openParts = meetings?.needsYou ? meetings.openParts : 0;
		sources.push({ kind: "openParts", count: meetings === null ? null : openParts, read: scheduleRead });
		return sources;
	}

	/** The months this account plans whose first waiting name is near, soonest first, each with its words (scheduleDraftNeed). */
	function urgentDrafts() {
		const words = newerCoreFunction("scheduleDraftNeed");
		const today = congregationToday();
		return (state.schedule?.drafts ?? [])
			.map((draft) => ({ draft, words: words(draft, today) }))
			.filter((entry) => entry.words !== null)
			.sort((left, right) => left.draft.firstDate.localeCompare(right.draft.firstDate));
	}

	function draftNeedKind({ kind, month }) {
		return `draft:${kind}:${month}`;
	}

	/**
	 * Whether this account may hide "Reports missing" until next month. The Secretary may not: getting
	 * the congregation's reports in is the Secretary's own work, and for the others it is only good to know.
	 */
	function mayHideMissingReports() {
		return state.profile !== null && state.profile.wpRole !== "clm_secretary";
	}

	function missingReportsHidden() {
		return mayHideMissingReports() && state.overviewMarks.missingReportsHiddenFor === congregationToday().slice(0, 7);
	}

	const SOME_NUMBERS_MISSING = "Some numbers could not be loaded.";

	/** The header's words: how many kinds of things wait, and when the next meeting is. */
	function needsYouWords({ needs, known }, meetings, today) {
		const unknown = { checking: "Checking what needs you\u2026", some: SOME_NUMBERS_MISSING }[known] ?? "";
		const next = meetings?.cards.find((card) => card.note !== "cancelled");
		const away = next ? daysAwayText?.(today, next.date) : "";
		return {
			title: needs.length === 0
				? unknown || "Nothing waiting"
				: `${needs.length} ${needs.length === 1 ? "thing" : "things"} to sort out`,
			lines: [needs.length === 0 ? "" : unknown, away ? `${weekdayName(next.date)}\u2019s meeting is ${away}` : ""].filter(Boolean),
		};
	}

	/** Names a control of the Overview, so that the focus can go back to it (see redrawOverview). */
	function overviewControl(button, key) {
		button.dataset.clmOverviewControl = key;
		// Before the button's own work: Safari gives a tapped button no focus, and the dialog it
		// opens would hand the focus back to the one used before it.
		button.addEventListener("click", () => {
			state.overviewControl = key;
			button.focus({ preventScroll: true });
		}, { capture: true });
		return button;
	}

	/** A row for each kind that waits. Open parts have none: they stand on the meetings below. */
	function needRows(needs) {
		const reports = adminNumber("reports");
		const latest = adminNumber("attendance")?.latestDate;
		const rows = {
			requests: { title: "Requests", line: () => "From publishers", tab: "requests" },
			cardRequests: { title: "Map card requests", line: () => "Waiting for an answer", tab: "territory" },
			notices: { title: "Notices to approve", line: (count) => `${count} waiting`, tab: "messages" },
			reports: {
				title: "Reports missing",
				line: () => `${SELF_REPORT_MONTHS[reports.month]}: ${reports.received} of ${reports.expected} are in`,
				tab: "ops:field-service",
			},
			attendance: {
				title: "Attendance to enter",
				line: (count) => (latest ? `${count > 1 ? `${count} meetings, latest ` : ""}${friendlyDate(latest)}` : ""),
				tab: "ops:attendance",
			},
			// The bar that publishes it is at the top of that week.
			...Object.fromEntries(urgentDrafts().map(({ draft, words }) => [draftNeedKind(draft), {
				title: words.title,
				line: () => words.line,
				open: (controlKey) => openScheduleAt(draft.firstDate, null, { from: "overview", controlKey }),
			}])),
		};
		return needs.filter(({ kind }) => kind in rows).map(({ kind, count }) => {
			const { title, line, tab, open } = rows[kind];
			const row = overviewControl(overviewRow(document, {
				title,
				line: line(count),
				tile: { count },
				tone: "amber",
				onClick: () => {
					if (open) {
						open(`need:${kind}`);
						return;
					}
					const missing = kind === "attendance" ? state.adminNumbers?.attendance?.latestDate : null;
					if (missing) state.attendancePeriod = { year: Number(missing.slice(0, 4)), month: Number(missing.slice(5, 7)), date: missing };
					if (kind === "reports") state.reportsFilter = "missing";
					showTab(tab, { from: "overview", controlKey: `need:${kind}`, focusTitle: true }).catch(() => {});
				},
			}), `need:${kind}`);
			if (kind !== "reports" || !mayHideMissingReports()) return row;
			const hide = element("button", "clm-row-aside", "Hide until next month");
			hide.type = "button";
			hide.setAttribute("aria-label", `Hide until next month, ${title}`);
			hide.addEventListener("click", () => {
				state.overviewMarks.missingReportsHiddenFor = congregationToday().slice(0, 7);
				saveOverviewMarks();
				redrawOverview();
				message("Hidden until next month. You can still see them in More, under Reports.", "success");
			});
			return [row, overviewControl(hide, "hide:reports")];
		});
	}

	/** Which Overview summary feeds failed or are still missing, so the hero retry reloads only those. */
	function failedOverviewFeeds() {
		// A new answer for the person's own week ends the saved copy, so the rest of the page is read with it.
		if (state.overviewFromCache) return ["ownWeek", "schedule", "numbers", "hall", "reports", "notices", "servant"];
		const feeds = [];
		if (ownWeekMissing()) feeds.push("ownWeek");
		if (state.scheduleRead === "failed" || state.scheduleFromCache || scheduleOutdated()) feeds.push("schedule");
		const expectedReports = hasScope("field-service:read") && !adminNumber("reports");
		const expectedAttendance = attendanceAccessKind(state.scopes, state.profile) === "edit" && !adminNumber("attendance");
		if (
			state.numbersRead !== "older"
			&& (
				state.numbersRead === "failed"
				|| state.adminNumbers === null
				|| Object.keys(state.numbersChangedAt).some(numberOutdated)
				|| expectedReports
				|| expectedAttendance
			)
		) {
			feeds.push("numbers");
		}
		if (state.servantUnknown || state.cardRequestsOutdated) feeds.push("servant");
		return feeds.length > 0 ? feeds : ["schedule", "numbers"];
	}

	/** Hero "Try again" button when some Overview numbers could not be loaded. */
	function overviewHeroRetryButton() {
		const button = element("button", "clm-hero-button", "Try again");
		button.type = "button";
		button.dataset.clmRetry = "1";
		// The Overview is drawn again while the answers come in: each new button says that it is still trying.
		const show = (shown) => {
			shown.setAttribute("aria-busy", String(state.overviewRetrying));
			shown.setAttribute("aria-disabled", String(state.overviewRetrying));
			shown.textContent = state.overviewRetrying ? "Trying again\u2026" : "Try again";
		};
		show(button);
		button.addEventListener("click", () => {
			if (state.overviewRetrying) return;
			state.overviewRetrying = true;
			show(button);
			sectionMessage("overview", "Checking what needs you\u2026", "status", false, { passive: true });
			const tried = state.needsOnlineBoot ? connectAfterOfflineStart() : loadOverviewAndSay(failedOverviewFeeds());
			Promise.resolve(tried).catch(() => {}).finally(() => {
				state.overviewRetrying = false;
				const shown = content.querySelector(".clm-hero-button[data-clm-retry]");
				if (shown) show(shown);
			});
		});
		return overviewControl(button, "retry:hero");
	}

	/** This week's meetings, or next week's once both are over (see meetingFillSummary). */
	function meetingsSection(meetings, today) {
		const id = "clm-meetings-title";
		if (meetings === null) {
			if (state.scheduleRead === "failed") {
				const { card, retryButton } = renderAdminLoadErrorState(
					null,
					"This week\u2019s meetings could not be loaded. Check your connection and try again.",
					() => loadOverviewAndSay(["schedule"]),
					{
						doc: document,
						embedded: true,
						replace: false,
						focusAlert: false,
						loadingText: "Loading the meeting schedule\u2026",
					}
				);
				overviewControl(retryButton, "retry:schedule");
				return overviewSection(document, {
					id,
					title: "This week\u2019s meetings",
					children: [card],
				});
			}
			return overviewSection(document, {
				id,
				title: "This week\u2019s meetings",
				children: [element("p", "clm-overview-quiet", state.scheduleRead === "loading"
					? "Loading the meeting schedule\u2026"
					: "The schedule isn\u2019t available yet.")],
			});
		}
		const cards = element("div", "clm-meeting-cards");
		const weekdays = Object.fromEntries(meetings.cards.map((card) => [card.meeting, weekdayName(card.date)]));
		cards.append(...meetings.cards.map((card) => meetingCardNode(card, meetings.canAddTalk && card.note === "no_talk", today, weekdays)));
		return overviewSection(document, {
			id,
			title: meetings.week === "this" ? "This week\u2019s meetings" : "Next week\u2019s meetings",
			beside: meetings.openParts === 0 ? null : element(
				"span",
				"clm-overview-note clm-overview-note--amber",
				meetings.openParts === 1 ? "1 open part" : `${meetings.openParts} open parts`
			),
			children: [cards],
		});
	}

	/** One meeting: when it is, and the first few parts nobody has or whose holder can't do them. */
	function meetingCardNode(card, canAddTalk, today, weekdays) {
		const title = `${weekdays[card.meeting]} meeting`;
		const article = element("article", "clm-meeting-card");
		const heading = element("h3", "clm-meeting-title", title);
		heading.id = `clm-meeting-${card.meeting}`;
		// It takes the focus for a part that went (see focusOverviewControl).
		heading.tabIndex = -1;
		article.setAttribute("aria-labelledby", heading.id);
		const when = card.visitingSpeaker ? `${card.visitingSpeaker} visiting` : daysAwayText(today, card.date);
		article.append(heading, element("p", "clm-meeting-line", [dayAndMonth(card.date), when].filter(Boolean).join(", ")));
		if (card.note === "cancelled") article.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", "Cancelled"));
		if (card.note === "not_published") article.append(element("p", "clm-meeting-line", "Not all names are published yet"));
		if (card.note === "no_programme") article.append(element("p", "clm-meeting-line", "The programme has not been added yet."));
		const publicTalks = canAddTalk && state.tabs.some((tab) => tab.id === "ops:talk-details");
		if (card.note === "no_talk" && !publicTalks) article.append(element("p", "clm-meeting-line", "No public talk entered yet"));

		const rows = element("ul", "clm-meeting-rows");
		// Safari drops a list without bullets from VoiceOver unless it says it is one.
		rows.setAttribute("role", "list");
		if (publicTalks) {
			rows.append(meetingRow(`add-talk:${card.meeting}`, ["No public talk entered yet"], `${title}, open public talks`, () => {
				showTab("ops:talk-details", { from: "overview", controlKey: `add-talk:${card.meeting}`, focusTitle: true }).catch(() => {});
			}));
		}
		const shown = card.rows.slice(0, MEETING_CARD_ROWS);
		for (const row of shown) {
			const cantDo = row.state === "cant_do";
			const line = cantDo ? (row.person ? `${row.person} can\u2019t do it` : "Can\u2019t do it") : "Nobody yet";
			const canChoose = row.canChange && canChooseFor(row.target.kind);
			const also = canChoose && row.alsoChanges ? `Also changes the ${weekdays[row.alsoChanges]} meeting` : "";
			const key = `part:${card.meeting}:${row.id}`;
			state.overviewRows.set(key, row);
			const item = meetingRow(
				key,
				[row.label, line, row.bothMeetings ? "Both meetings" : "", also].filter(Boolean),
				`${title}, see schedule`,
				() => openScheduleAt(card.date, openPartAnchor(state.overviewRows.get(key), card.meeting), { from: "overview", controlKey: key })
			);
			if (canChoose) {
				const verb = cantDo ? "Replace" : "Choose";
				const choose = element("button", "clm-pill", verb);
				choose.type = "button";
				choose.setAttribute("aria-label", [
					cantDo && row.person ? `Replace ${row.person}, ${row.label}` : `${verb} ${row.label}`,
					title,
					also,
				].filter(Boolean).join(", "));
				choose.addEventListener("click", () => chooseFor(state.overviewRows.get(key).target, also || (row.bothMeetings ? FILLS_BOTH_MEETINGS : "")));
				item.append(overviewControl(choose, `choose:${card.meeting}:${row.id}`));
			}
			rows.append(item);
		}
		if (rows.childElementCount > 0) article.append(rows);
		const more = card.rows.length - shown.length;
		if (more > 0) {
			const all = element("button", "clm-overview-link clm-overview-link--below", `and ${more} more`);
			all.type = "button";
			all.setAttribute("aria-label", `and ${more} more, ${title}`);
			all.addEventListener("click", () => openScheduleAt(card.date, null, { from: "overview", controlKey: `more:${card.meeting}` }));
			article.append(overviewControl(all, `more:${card.meeting}`));
		}
		return article;
	}

	/** One line of a meeting's card: words that open where it is, with room for a button beside them. */
	function meetingRow(key, [role, ...lines], context, onClick) {
		const item = element("li", "clm-meeting-row");
		const words = element("button", "clm-meeting-row-text");
		words.type = "button";
		words.append(element("span", "clm-meeting-role", role), ...lines.map((line) => element("span", "clm-meeting-open", line)));
		words.setAttribute("aria-label", [role, ...lines, context].join(", "));
		words.addEventListener("click", onClick);
		item.append(overviewControl(words, key));
		return item;
	}

	/** The schedule's own id for what is open, where its row has one: nothing marks a part nobody has. */
	function openPartAnchor({ target }, meeting) {
		if (target.kind === "talk") return `talk:${target.talk.id}:${target.role}`;
		if (target.kind === "conductor") return `talk:${target.weekend.date}:watchtower_conductor`;
		if (target.kind === "visit_talk") return `talk:${target.weekend.date}:chairman`;
		if (target.kind === "support") return target.assignment.id ? `support:${target.assignment.id}:${meeting}` : null;
		return target.slot.assignment ? `meeting:${target.slot.assignment.id}` : null;
	}

	/** Open the schedule at the row [anchor] names, or without one at the week of [date]. */
	function openScheduleAt(date, anchor = null, { from = null, controlKey = null } = {}) {
		let opened;
		if (anchor === null) {
			state.scheduleAllDates = false;
			state.scheduleWeekStart = adminWeekStart(date);
			opened = showTab("schedule", { from, controlKey, focusTitle: true });
		} else {
			opened = showInSchedule(anchor, date, { from, controlKey });
		}
		opened.catch((error) => {
			message(error instanceof Error ? error.message : "The schedule could not be opened.", "error", true);
		});
	}

	/** Whether this device may choose somebody here now; never over a saved copy. WordPress checks again. */
	function canChooseFor(kind) {
		const scope = { part: "schedule:swap", support: "support-roster:swap", talk: "public-talks:swap", conductor: "public-talks:swap", visit_talk: "public-talks:swap" }[kind];
		return !overviewIsSaved() && mutationsSupported() && hasScope(scope);
	}

	/** The Schedule's own dialogs, opened over the Overview (see saveSwapMutation for what follows); [also] is what else the choice changes. */
	function chooseFor(target, also) {
		if (target.kind === "part") startScheduleSwap(target.part, target.slot);
		else if (target.kind === "support") startSupportSwap(target.week, target.assignment, { also });
		else if (target.kind === "conductor") startConductorSwap(target.weekend);
		else if (target.kind === "visit_talk") startVisitWeekendTalk(target.weekend).catch(() => {});
		else startPublicTalkSwap(target.talk, target.role);
	}

	/** What is coming up for the linked person, as the participant app lists it, and the buttons for their own things. */
	function ownWeekSection() {
		const id = "clm-own-week-title";
		const overview = ownOverview();
		if (overview === null) {
			if (state.ownWeekFailed) {
				const { card, retryButton } = renderAdminLoadErrorState(
					null,
					"Your own week could not be loaded. Check your connection and try again.",
					() => retryOwnWeek(),
					{
						doc: document,
						embedded: true,
						replace: false,
						focusAlert: false,
						loadingText: "Loading your own week\u2026",
					}
				);
				overviewControl(retryButton, "retry:own-week");
				return overviewSection(document, {
					id,
					title: "Your own week",
					children: [card],
				});
			}
			return overviewSection(document, {
				id,
				title: "Your own week",
				children: [element("p", "clm-overview-quiet", "Loading your own week\u2026")],
			});
		}
		const saved = ownWeekIsSaved();
		const extras = overviewExtras(state.overviewRaw, overview.today, overview.to);
		const entries = overviewComingUp({
			overview,
			// The header is about the congregation here, so the next part is in the list.
			nextPart: null,
			...extras,
			nextPublicTalk: ownWeekTalk(extras.nextPublicTalk, overview),
			hallDutyWeeks: state.overviewFromCache ? [] : ownHallDutyWeeks(state.overviewHallPlan, overview.today),
		});
		const first = overviewFirstRows(entries, overview);
		const rows = (state.ownWeekOpen ? entries : first.rows).map((entry) => {
			const words = overviewRowText(entry, { today: overview.today, offline: saved });
			const key = `own:${entry.key}`;
			state.overviewRows.set(key, entry);
			return overviewControl(overviewRow(document, {
				...words,
				tone: words.own ? "own" : "",
				onClick: () => openOwnWeekDialog(state.overviewRows.get(key), words, ownOverview().today),
			}), key);
		});
		let toggle = null;
		if (first.leftOut) {
			toggle = element("button", "clm-overview-link", state.ownWeekOpen ? "Show less" : "See all");
			toggle.type = "button";
			toggle.setAttribute("aria-label", `${toggle.textContent}: your own week`);
			toggle.addEventListener("click", () => {
				state.ownWeekOpen = !state.ownWeekOpen;
				writeOwnWeekOpen(state.ownWeekOpen);
				redrawOverview();
			});
			overviewControl(toggle, "own-week-all");
		}
		return overviewSection(document, {
			id,
			title: "Your own week",
			beside: toggle,
			children: [
				...(state.ownWeekSaved ? [element("p", "clm-overview-quiet", ownWeekSavedText())] : []),
				rows.length > 0
					? overviewRowList(document, rows)
					: element("p", "clm-overview-quiet", "Nothing is assigned to you so far. Later weeks may not be scheduled yet."),
			],
		});
	}

	/** The congregation's next talk is on the cards above: here only with something of the person's own in it. */
	function ownWeekTalk(talk, overview) {
		if (talk === null) return null;
		// The speaker of our own needs none.
		const hospitality = talk.isLocal ? null : talk.hospitality;
		// An offer needs WordPress, so over the saved copy there is nothing to do about it.
		const own = hospitality?.mine || (hospitality?.canOffer && !hospitality.arranged && !ownWeekIsSaved())
			|| overview.items.some((item) => item.id.startsWith(`talk:${talk.id}:`));
		return own ? talk : null;
	}

	function ownOutlinesOffered() {
		const outlines = state.overviewRaw?.selfService?.publicTalkOutlines;
		return hasScope("assignments:self") && !ownWeekIsSaved() && outlines?.enabled === true && outlines.approved === true;
	}

	function parseSavedOverviewMarks(saved) {
		const marks = emptyOverviewMarks(deviceId);
		if (!saved || saved.deviceId !== deviceId) return marks;
		if (typeof readOpenedNotices === "function") {
			marks.openedNotices = readOpenedNotices(saved.openedNotices);
		} else if (Array.isArray(saved.openedNotices)) {
			for (const entry of saved.openedNotices) {
				const [id, fingerprint] = Array.isArray(entry) ? entry : [entry, ""];
				if (typeof id === "string" && typeof fingerprint === "string") marks.openedNotices.set(id, fingerprint);
			}
		}
		if (typeof saved.reportHiddenFor === "string") marks.reportHiddenFor = saved.reportHiddenFor;
		if (typeof saved.missingReportsHiddenFor === "string") marks.missingReportsHiddenFor = saved.missingReportsHiddenFor;
		if (typeof saved.reportDueFor === "string") marks.reportDueFor = saved.reportDueFor;
		return marks;
	}

	async function loadOverviewMarks() {
		if (overviewMarksStore && typeof overviewMarksStore.load === "function") {
			try {
				const saved = await overviewMarksStore.load(deviceId);
				state.overviewMarks = parseSavedOverviewMarks(saved);
				return;
			} catch {
				// Fall through to localStorage fallback.
			}
		}
		try {
			const raw = window.localStorage?.getItem(OVERVIEW_MARKS_STORAGE_KEY);
			state.overviewMarks = raw ? parseSavedOverviewMarks(JSON.parse(raw)) : emptyOverviewMarks(deviceId);
		} catch {
			state.overviewMarks = emptyOverviewMarks(deviceId);
		}
	}

	function saveOverviewMarks() {
		if (!state.overviewMarks.deviceId) return;
		const payload = { ...state.overviewMarks, openedNotices: [...state.overviewMarks.openedNotices] };
		if (overviewMarksStore && typeof overviewMarksStore.save === "function") {
			Promise.resolve(overviewMarksStore.save(payload)).catch(() => {});
			return;
		}
		try {
			window.localStorage?.setItem(OVERVIEW_MARKS_STORAGE_KEY, JSON.stringify(payload));
		} catch {
			// Still applies for this session.
		}
	}

	function forgetOverviewMarks() {
		state.overviewMarks = emptyOverviewMarks(null);
		if (overviewMarksStore && typeof overviewMarksStore.forget === "function") {
			Promise.resolve(overviewMarksStore.forget()).catch(() => {});
			return;
		}
		try {
			window.localStorage?.removeItem(OVERVIEW_MARKS_STORAGE_KEY);
		} catch {
			// Best effort.
		}
	}

	function rememberReportDue(reports) {
		const due = (reports?.people ?? []).flatMap((person) => person.reports ?? []).find((entry) => entry.due && entry.report === null);
		const month = due ? `${due.year}-${String(due.month).padStart(2, "0")}` : "";
		if (state.overviewMarks.reportDueFor === month) return;
		state.overviewMarks.reportDueFor = month;
		saveOverviewMarks();
	}

	function takeSelfReports(reports) {
		state.selfReports = reports;
		rememberReportDue(reports);
	}

	/** Opened, or marked as read: it is not new any more, until it says something else. */
	function markNoticeOpened(notice) {
		const fingerprint = noticeFingerprint(notice);
		if (state.overviewMarks.openedNotices.get(notice.id) === fingerprint) return;
		state.overviewMarks.openedNotices.set(notice.id, fingerprint);
		saveOverviewMarks();
	}

	/** This month ("2030-01"), for which the report row can be hidden. */
	function overviewMonth(today) {
		return isValidIsoDate(today) ? today.slice(0, 7) : "";
	}

	/** What the due monthly report row says, or null. */
	function reportRowWords(today) {
		if (!hasScope("assignments:self") || typeof monthlyReportRow !== "function") return null;
		if (state.selfReports !== null) return monthlyReportRow(state.selfReports);
		const month = overviewMonth(today);
		if (!month) return null;
		const lastMonth = shiftIsoDate(`${month}-01`, -1).slice(0, 7);
		if (state.overviewMarks.reportDueFor !== lastMonth) return null;
		const [year, monthNum] = lastMonth.split("-").map(Number);
		const { title, line } = monthlyReportRow({ people: [{ isSelf: true, reports: [{ year, month: monthNum, due: true, report: null }] }] });
		return { title, line };
	}

	/** The due monthly report row + Hide until next month aside button, or null. */
	function reportToDo(today) {
		const month = overviewMonth(today);
		if (!hasScope("assignments:self") || state.offlineMode || overviewIsSaved() || !month || state.overviewMarks.reportHiddenFor === month) {
			return null;
		}
		const words = reportRowWords(today);
		if (words === null) return null;
		const row = overviewControl(overviewRow(document, {
			...words,
			tile: { icon: "report" },
			tone: "amber",
			onClick: () => openAdminSelfReportDialog(),
		}), "report");
		const hide = element("button", "clm-row-aside", "Hide until next month");
		hide.type = "button";
		hide.setAttribute("aria-label", adminAccessibleLabel("Hide until next month", words.title));
		hide.addEventListener("click", () => {
			state.overviewMarks.reportHiddenFor = overviewMonth(congregationToday() || today);
			saveOverviewMarks();
			redrawOverview();
		});
		overviewControl(hide, "report-hide");
		return [row, hide];
	}

	/** What waits for this person: a report not sent yet. The notices stand under the header. */
	function toDoSection(today) {
		const report = reportToDo(today);
		if (report === null) return null;
		return overviewSection(document, { id: "clm-to-do-title", title: "To do", children: [overviewRowList(document, [report])] });
	}

	/** What the scheduler was told about a part, and the buttons the person has for it (none over the saved copy). */
	function ownPartNotice(item, context = "") {
		const selfService = ownWeekIsSaved() ? null : state.overviewSelfService;
		const sent = selfService ? selfServiceNoticeFor(item.id) : null;
		const target = selfService?.noticeTargets?.[item.id];
		const button = (label, onClick) => {
			const node = element("button", "clm-button", label);
			node.type = "button";
			if (context) node.setAttribute("aria-label", `${label}: ${context}`);
			node.addEventListener("click", onClick);
			return node;
		};
		if (sent) {
			const takesBack = sent.status === "sent"
				&& (!selfService.today || !sent.withdrawUntil || selfService.today <= sent.withdrawUntil);
			return [
				element("p", "clm-assignment-status", sent.seen ? "Notice seen by scheduler." : "Notice sent to scheduler."),
				...(takesBack ? [button("I can do it after all", () => confirmWithdrawNotice(item, sent))] : []),
			];
		}
		return target && item.status !== "cancelled"
			? [button(item.askLabel || "Can\u2019t do this part?", () => openSendNoticeDialog(item, target.until))]
			: [];
	}

	/** What is different about a part, in sentences. */
	function ownPartChanges(item) {
		const lines = [];
		if (item.rescheduled) lines.push(element("p", "clm-assignment-status", item.previousDate ? `Moved from ${friendlyDate(item.previousDate)}.` : "This meeting was moved."));
		if (item.circuitVisit) lines.push(element("p", "clm-assignment-status", "Circuit overseer visit."));
		if (item.status === "cancelled") lines.push(element("p", "clm-assignment-status clm-assignment-status--cancelled", "Cancelled \u2014 no action is needed."));
		if (item.status === "needs_review") lines.push(element("p", "clm-assignment-status clm-assignment-status--review", "An administrator needs to review this assignment."));
		return lines;
	}

	/** "See schedule", which opens it at the row [anchor] names; [named] tells it from the others. */
	function seeScheduleButton(anchor, date, named) {
		if (!state.tabs.some((tab) => tab.id === "schedule")) return [];
		const show = element("button", "clm-button clm-button--primary", "See schedule");
		show.type = "button";
		show.setAttribute("aria-label", `See schedule: ${named}, ${friendlyDate(date)}`);
		show.addEventListener("click", () => openScheduleAt(date, anchor, { from: "overview", controlKey: state.overviewControl }));
		return [show];
	}

	/** One of the person's own parts in full, with what they can do about it. */
	function ownPartNodes(item, today) {
		const named = [item.title];
		if (item.roleLabel && item.roleLabel !== item.title) named.push(item.roleLabel);
		return [
			element("p", "clm-assignment-date", overviewDateLine?.(today, item.occurrenceDate) ?? friendlyDate(item.occurrenceDate)),
			element("p", "clm-assignment-category", assignmentTypeLabel(item.type, item)),
			...(named.length > 1 ? [element("p", "clm-assignment-role", item.roleLabel)] : []),
			...(item.contextLabel ? [element("p", "clm-assignment-context", item.contextLabel)] : []),
			...(item.studyPoint ? [element("p", "clm-assignment-context", `Study point: ${item.studyPoint}`)] : []),
			...ownPartChanges(item),
			// A talk in another congregation is not on this one's schedule.
			...(isAwayTalkOverviewItem(item) ? [] : seeScheduleButton(item.id, item.occurrenceDate, named.join(", "))),
			...ownPartNotice(item),
		];
	}

	/** The next public talk: the person's own part in it, and hospitality for the speaker. A livestream has no speaker. */
	function ownTalkNodes(talk, ownParts, today) {
		const title = talk.title.trim() || "Title to be announced";
		const speaker = talk.speakerName.trim();
		const { hospitality, livestream } = talk;
		const nodes = [
			element("p", "clm-assignment-date", overviewDateLine(today, talk.date)),
			element("p", "clm-public-talk-title", talk.talkNumber === null ? title : `No. ${talk.talkNumber} \u00B7 ${title}`),
			// The dialog's title has the name already.
			...(livestream || (speaker && talk.isLocal) ? [] : [element("p", "clm-public-talk-speaker", speaker ? "Visiting speaker" : "Speaker to be announced")]),
			...ownParts.flatMap((item) => [element("p", "clm-assignment-role", `Your part: ${item.roleLabel}`), ...ownPartChanges(item)]),
		];
		const offers = Boolean(hospitality) && !hospitality.mine && !hospitality.arranged && hospitality.canOffer;
		if (hospitality?.mine) nodes.push(element("p", "clm-public-talk-hospitality", "You are providing hospitality. Thank you!"));
		if (offers) nodes.push(element("p", "clm-public-talk-hospitality", "Would you like to take the speaker for coffee or a meal?"));
		if (!ownWeekIsSaved() && (offers || hospitality?.mine)) {
			const button = element("button", "clm-button", offers ? "Provide hospitality" : "Withdraw my offer");
			button.type = "button";
			button.addEventListener("click", () => promptAdminTalkHospitality(talk, offers, today));
			nodes.push(button);
		}
		return [
			...nodes,
			...seeScheduleButton(ownParts[0]?.id ?? `talk:${talk.id}:${livestream ? "opening_prayer" : "speaker"}`, talk.date, livestream ? "Branch programme" : "Public talk"),
			...ownParts.flatMap((item) => ownPartNotice(newerCoreFunction("overviewOwnPart")?.(item) ?? item, ownParts.length > 1 ? item.roleLabel : "")),
		];
	}

	/** A meeting, visit or event as its card in ./core has it, without the title the dialog already has. */
	function ownCardNodes(kind, source, title) {
		const build = {
			meeting: "fieldServiceMeetingsSection",
			groupVisit: "groupVisitsSection",
			event: "specialEventsSection",
			visit: "shepherdingVisitsSection",
			witnessing: "witnessingShiftsSection",
		}[kind];
		const card = newerCoreFunction(build)?.(document, [source])?.querySelector(".clm-assignment-card");
		return [...(card?.children ?? [])].filter((node) => node.textContent !== title);
	}

	/** A field service meeting, and the way for the person who conducts it to say that they can't make it. */
	function ownMeetingNodes(meeting, title) {
		const item = newerCoreFunction("fieldServiceMeetingNoticeItem")?.(meeting) ?? null;
		return [...ownCardNodes("meeting", meeting, title), ...(item === null ? [] : ownPartNotice(item))];
	}

	/** One booked shift, and the way to the page where shifts are booked and cancelled; not from a saved copy. */
	function ownShiftNodes(shift, title) {
		const nodes = ownCardNodes("witnessing", shift, title);
		if (ownWeekIsSaved() || !state.tabs.some((tab) => tab.id === "public-witnessing")) return nodes;
		const button = element("button", "clm-button clm-button--primary", "See all shifts");
		button.type = "button";
		button.addEventListener("click", () => {
			showTab("public-witnessing", { from: "overview", controlKey: state.overviewControl, focusTitle: true }).catch(() => {});
		});
		return [...nodes, button];
	}

	function openOwnWeekDialog({ kind, source, ownParts }, words, today) {
		const title = kind === "groupVisit" ? `Service Overseer visit \u00B7 ${source.groupName}` : words.title;
		const nodes = {
			part: () => ownPartNodes(source, today),
			talk: () => ownTalkNodes(source, ownParts, today),
			hallDuty: () => [
				element("p", "clm-assignment-date", adminWeekRangeLabel(source.weekStart)),
				element("p", "clm-assignment-role", ownHallDutySentence(source)),
			],
			meeting: () => ownMeetingNodes(source, title),
			witnessing: () => ownShiftNodes(source, title),
		}[kind]?.() ?? ownCardNodes(kind, source, title);
		const isButton = (node) => node.tagName === "BUTTON";
		openDialog((overlay) => {
			const facts = element("div", "clm-coming-up-facts");
			facts.append(...nodes.filter((node) => !isButton(node)));
			overlay.append(element("h2", "clm-section-title", title), facts, ...nodes.filter(isButton));
		});
	}

	/** The Overview on a page that still holds an older ./core (see coreDrawsOverview): the header's words and the person's own parts. */
	function plainOverviewNodes({ title, lines }) {
		const glance = element("section", "clm-glance-card");
		glance.append(
			element("h2", "clm-section-title", "Needs you"),
			element("p", "clm-glance-primary", title),
			...lines.map((line) => element("p", "clm-glance-secondary", line))
		);
		const overview = ownOverview();
		if (overview === null) return [glance];
		const section = element("section", "clm-assignment-section");
		const list = element("div", "clm-assignment-list");
		for (const item of overview.items.filter((entry) => entry.bucket !== "past")) {
			const article = element("article", `clm-assignment-card clm-assignment-card--${item.status}`);
			article.append(element("h3", "clm-assignment-title", item.title), ...ownPartNodes(item, overview.today));
			list.append(article);
		}
		section.append(element("h2", "clm-section-title", "Your own week"), list);
		return [glance, section];
	}

	/** What the Overview says now, from what has been read. */
	function overviewStanding() {
		const today = congregationToday();
		const meetings = meetingFillSummary(state.schedule, today);
		const needs = adminNeeds(needSources(meetings));
		return { today, meetings, needs, words: needsYouWords(needs, meetings, today) };
	}

	/** The notices at the top of the Overview; null on a page that still holds an older ./core. */
	const topNoticeCards = newerCoreFunction("overviewTopNotices")?.(document, {
		opened: () => state.overviewMarks.openedNotices,
		markOpened: markNoticeOpened,
		details: topNoticeDetails,
		redraw: () => redrawOverview(),
		seeAll: () => showTab("messages", { focusTitle: true, from: "overview", controlKey: "notices-all" }).catch(() => {}),
	}) ?? null;

	/** With the text of a notice opened on the Overview: who it is from, and its files. */
	function topNoticeDetails(notice, isOpen) {
		const facts = [
			`From ${notice.authorName}`,
			noticeTime(notice.createdAt),
			notice.isStanding || notice.expiresAt === null ? "until turned off" : `until ${noticeTime(notice.expiresAt)}`,
			notice.audienceType !== "all" && notice.audienceLabel ? `For: ${notice.audienceLabel}` : "",
		];
		const nodes = [element("p", "clm-message-time", facts.filter(Boolean).join(" \u00B7 "))];
		if (notice.attachments.length === 0) return nodes;
		const files = element("div", "clm-notice-attachments");
		// Over the saved copy only the pinned notice's files can be here.
		const isHere = (route) => !overviewIsSaved() || state.savedNoticeFiles.has(route);
		const here = notice.attachments.map((file) => isHere(noticeFilePath(notice.id, file.id)));
		if (!here.every(Boolean)) {
			files.append(element("p", "clm-help", here.some(Boolean)
				? "Some files are not saved on this device. Reconnect to open them."
				: "Files are not saved on this device. Reconnect to open them."));
		}
		files.append(...noticeFileViews(notice.id, notice.attachments.map((file) => ({ ...file, name: file.fileName })), {
			section: "overview",
			isOpen,
			canOpen: isHere,
		}));
		return [...nodes, files];
	}

	/** The notices for the top of the Overview. When they do not come, the last ones stay. */
	async function readTopNotices() {
		const parse = newerCoreFunction("parseCongregationMessages");
		if (topNoticeCards === null || parse === null || state.offlineMode) return;
		// Gone on to the Notice board, say, which reads them itself.
		if (!sectionShown("overview") || !state.tabs.some((tab) => tab.id === "messages")) return;
		state.overviewNoticesGeneration += 1;
		const generation = state.overviewNoticesGeneration;
		let notices;
		try {
			notices = parse(await client.request("GET", "messages", { query: { board: "1" }, timeoutMs: READ_TIMEOUT_MS }));
		} catch (error) {
			// What this account may no longer see goes, but not what was opened: a refusal can pass.
			if (isScopeError(error) && generation === state.overviewNoticesGeneration) state.overviewNotices = [];
			return;
		}
		if (generation === state.overviewNoticesGeneration) keepTopNotices(notices);
	}

	function keepTopNotices(notices) {
		state.overviewNotices = notices;
		// Read before the page is drawn with it.
		const read = (route, file) => noticePreviews.read(route, { ...file, name: file.fileName });
		if (noticePreviews && offline?.readAndSavePinnedFiles) {
			offline.readAndSavePinnedFiles(notices, read).then((saved) => {
				if (state.overviewNotices === notices) state.savedNoticeFiles = saved;
			}, () => {});
		} else if (noticePreviews) {
			for (const { route, file } of newerCoreFunction("pinnedNoticeFiles")?.(notices) ?? []) read(route, file).catch(() => {});
		}
		const opened = openedNoticesNow(state.overviewMarks.openedNotices, notices);
		if (opened === state.overviewMarks.openedNotices) return;
		state.overviewMarks.openedNotices = opened;
		saveOverviewMarks();
	}

	/** The board as the Notice board just read or changed it ([raw]): a read under way for the Overview is older. */
	function takeTopNotices(raw) {
		const parse = newerCoreFunction("parseCongregationMessages");
		if (topNoticeCards === null || parse === null) return;
		state.overviewNoticesGeneration += 1;
		try {
			keepTopNotices(parse(raw));
		} catch {
			// The section itself says what is wrong with the answer.
		}
	}

	/** An answer with the whole board, read or changed on the Notice board: what else is drawn from it. */
	function takeBoard(raw) {
		takeTopNotices(raw);
		state.approvesNotices = newerCoreFunction("noticeBoardRights")?.(raw).canApprove === true;
		noticeProposals?.take(raw);
	}

	function drawOverview() {
		const { today, meetings, needs, words } = overviewStanding();
		const savedAt = state.overviewFromCache ? state.overviewSavedAt : state.scheduleSavedAt;
		const saved = state.overviewFromCache || state.scheduleFromCache;
		const savedNote = coreDrawsOverview && saved ? newerCoreFunction("overviewSavedCopyNote") : null;
		const banner = saved && savedNote === null ? [offlineBanner(savedAt, "Read-only while offline.")] : [];
		const linked = hasScope("assignments:self");
		state.overviewDay = today;
		state.overviewRows.clear();
		if (coreDrawsOverview) {
			const rows = needRows(needs.needs);
			const waiting = element("div", "clm-overview-section");
			waiting.append(overviewRowList(document, rows));
			const heroActions = needs.known === "some" ? [overviewHeroRetryButton()] : [];
			const header = overviewHero(document, { eyebrow: "Needs you", ...words, actions: heroActions });
			if (savedNote !== null) header.prepend(savedNote(document, savedAt ? offline?.formatSavedCopyTime(savedAt) : ""));
			const notices = topNoticeCards?.draw(state.overviewNotices, saved ? "saved" : "");
			const todo = toDoSection(today);
			const emergencyRequest = emergencyRequestCard();
			placeOverview([
				// First on the page, so the top bar takes its colour.
				["header", header],
				...banner.map((node) => ["banner", node]),
				...(notices ? [["notices", notices]] : []),
				...(emergencyRequest ? [["emergency-request", emergencyRequest]] : []),
				...(rows.length > 0 ? [["needs", waiting]] : []),
				["meetings", meetingsSection(meetings, today)],
				...(linked ? [["own-week", ownWeekSection()]] : []),
				...(todo ? [["to-do", todo]] : []),
			]);
		} else {
			content.replaceChildren(...banner, ...plainOverviewNodes(words));
			// Drawn while something loads or saves: its buttons wait like the others.
			if (state.localBusy) setLocalBusy(true);
		}
		placeNotificationOffer();
		// The congregation's name comes with the schedule.
		renderStatus();
	}

	/**
	 * Puts the parts of the Overview ([name, node], from the top) on the page. One that says nothing
	 * new stays as it is: an answer that comes in takes no button from under a finger, and a screen
	 * reader keeps its place. So what a row opens is looked up when it is pressed (state.overviewRows).
	 */
	function placeOverview(parts) {
		const shown = new Map([...content.children].map((node) => [node.dataset.clmOverviewPart, node]));
		const nodes = parts.map(([name, node]) => {
			node.dataset.clmOverviewPart = name;
			// Drawn while something loads or saves: its buttons wait like the others.
			if (state.localBusy) for (const button of node.querySelectorAll("button")) button.disabled = true;
			const old = shown.get(name);
			// The notices come as the same node while nothing changed. What a card looks like is not
			// all of it: the file buttons in it work for the card that was drawn last.
			if (old === node || name === "notices" || !old?.isEqualNode(node)) return node;
			return old;
		});
		const card = notificationOfferController.currentCard();
		// Under the header, and under the notices when there are any.
		if (card?.parentNode === content) nodes.splice(Math.max(1, parts.findIndex(([name]) => name === "notices") + 1), 0, card);
		for (const node of [...content.childNodes]) if (!nodes.includes(node)) node.remove();
		let next = content.firstChild;
		for (const node of nodes) {
			if (node === next) next = next.nextSibling;
			else content.insertBefore(node, next);
		}
	}

	/**
	 * Draws the Overview again where it is on screen. The control that had the focus keeps it; with
	 * [returnFocus], after a dialog's change, the one that opened the dialog gets it back.
	 */
	function redrawOverview({ returnFocus = false } = {}) {
		if (!sectionShown("overview") || ownSectionCovers()) return;
		const active = document.activeElement;
		// While the page loads, the button that had the focus is off and only remembered (see setLocalBusy).
		const focusLost = !active || active === document.body || active === document.documentElement;
		const waiting = state.localBusy && focusLost && !state.dialog && content.contains(busyFocusedButton) ? busyFocusedButton : null;
		const inside = content.contains(active) ? active : waiting;
		const key = inside?.dataset.clmOverviewControl ?? (returnFocus ? state.overviewControl : null);
		drawOverview();
		if (inside && (document.activeElement === inside || (waiting && inside.isConnected))) return;
		if (key) focusOverviewControl(key);
		// Kept as it is by the redraw (the notifications card): only taken out and put back.
		else if (inside?.isConnected) adminFocusElement(inside);
		// A heading given the focus for a part that went (see focusOverviewControl): the same one of the new page.
		else if (inside) adminFocusSectionHeading((inside.id && content.querySelector(`#${inside.id}`)) || titleHeading);
	}

	/**
	 * The control [key] names; for a part no longer open, its meeting's title; for the report in To do,
	 * that title; for a notice, the first one that is still at the top; else the page's.
	 */
	function focusOverviewControl(key) {
		const control = [...content.querySelectorAll("[data-clm-overview-control]")].find((node) => node.dataset.clmOverviewControl === key);
		if (control?.disabled) {
			// Off while a change is saved: it takes the focus when that is done (see setLocalBusy).
			busyFocusedButton = control;
		} else if (control) {
			adminFocusElement(control);
		} else if (key === "report" || key === "report-hide") {
			adminFocusSectionHeading(content.querySelector("#clm-to-do-title") ?? titleHeading);
		} else if (key.startsWith("notice-") && content.querySelector(".clm-top-notice-button")) {
			adminFocusElement(content.querySelector(".clm-top-notice-button"));
		} else {
			const meeting = /^(?:choose|part|more|add-talk):(midweek|weekend)/.exec(key)?.[1];
			adminFocusSectionHeading(content.querySelector(`#clm-meeting-${meeting}`) ?? titleHeading);
		}
	}

	/**
	 * A dialog closed over an Overview or a More that was drawn again under it: the button it came
	 * from is a new one. [elsewhere] finds it in another section (see focusDrawnAgain).
	 */
	function returnFocusAfterDialog(elsewhere = null) {
		const active = document.activeElement;
		if ((active && active !== document.body && active.isConnected) || state.dialog) return;
		if (typeof elsewhere === "function") elsewhere();
		else if (state.moreOpen && !state.inboxOpen) {
			if (state.moreTarget) focusMoreRow(state.moreTarget);
		} else if (state.overviewControl && sectionShown("overview") && !ownSectionCovers()) {
			focusOverviewControl(state.overviewControl);
		}
	}

	/**
	 * A change drew the section again, with the button its dialog was opened from: the new one
	 * (the button whose dataset has [control] as [key]) takes the focus, or the page's title when it
	 * is not there any more. Not from somebody who went on meanwhile.
	 */
	function focusDrawnAgain(tabId, key, control) {
		if (!sectionShown(tabId) || state.dialog) return;
		const active = document.activeElement;
		if (active && active !== document.body && active !== document.documentElement) return;
		const button = [...content.querySelectorAll("button")]
			.find((other) => other.dataset[key] === control && !other.disabled && !other.closest("[hidden]"));
		if (!button) {
			adminFocusSectionHeading(titleHeading);
			return;
		}
		adminFocusElement(button);
		button.scrollIntoView?.({ block: "center" });
	}

	/** What the Overview and More are drawn from, in the order it is read (see loadOverviewNumbers). */
	const overviewReads = {
		ownWeek: async () => {
			// The Overview may have read it meanwhile.
			if (ownWeekMissing()) await rereadOwnWeek().catch(() => {});
		},
		// More counts the person's shifts, which are in their own week.
		ownShifts: async () => {
			state.ownShiftsFailed = await rereadOwnWeek().then(() => false, () => true);
		},
		schedule: readScheduleQuietly,
		numbers: readAdminNumbers,
		notices: readTopNotices,
		hall: readHallPlan,
		reports: readSelfReportsQuietly,
		// Which map card requests wait.
		servant: () => retryServantState({ always: true }),
	};

	let numbersRedrawTimer = null;
	let numbersRedrawPending = false;
	let numbersRedrawRun = 0;

	function cancelNumbersRedraw() {
		if (numbersRedrawTimer !== null) {
			clearTimeout(numbersRedrawTimer);
			numbersRedrawTimer = null;
		}
		numbersRedrawPending = false;
	}

	function flushNumbersRedraw(run = numbersRedrawRun) {
		if (numbersRedrawTimer !== null) {
			clearTimeout(numbersRedrawTimer);
			numbersRedrawTimer = null;
		}
		if (!numbersRedrawPending) return;
		numbersRedrawPending = false;
		if (!state.mounted || run !== state.numbersRun) return;
		if (state.moreOpen) drawMore();
		else redrawOverview();
	}

	function scheduleNumbersRedraw(run = state.numbersRun) {
		if (!state.mounted || run !== state.numbersRun) return;
		numbersRedrawPending = true;
		numbersRedrawRun = run;
		if (numbersRedrawTimer !== null) return;
		numbersRedrawTimer = setTimeout(() => {
			numbersRedrawTimer = null;
			flushNumbersRedraw(run);
		}, 0);
	}

	/**
	 * What "Needs you", the meetings, the hall and More are drawn from, read in bounded parallel
	 * waves once a page is up: responses settling together coalesce into one DOM redraw and focus
	 * pass, and what does not answer leaves it standing. A newer run takes over from an older one,
	 * with what that had still to read. True when this run came to its end.
	 */
	function loadOverviewNumbers(names, options) {
		overviewLoad = readOverviewFeeds(names, options);
		return overviewLoad;
	}

	/** The run asked for last, for who waits until the page has its answers. */
	let overviewLoad = null;

	async function readOverviewFeeds(names = ["schedule", "numbers", "hall"], { concurrency = 3 } = {}) {
		if (state.needsOnlineBoot) return false;
		const left = state.numbersToRead;
		for (const name of names) left.add(name);
		for (const name of state.numbersReading) left.add(name);
		state.numbersReading.clear();
		cancelNumbersRedraw();
		state.numbersRun += 1;
		const run = state.numbersRun;
		// What was answered before stays known while it is read again, unless it was changed here since.
		if (left.has("schedule") && (state.scheduleRead !== "answered" || scheduleOutdated())) state.scheduleRead = "loading";
		if (left.has("numbers") && !["answered", "older"].includes(state.numbersRead)) state.numbersRead = "loading";
		const order = Object.keys(overviewReads);
		const limit = Math.max(1, Math.min(3, concurrency));
		const takeNext = () => {
			const name = order.find((entry) => left.has(entry) && !state.numbersReading.has(entry)) ?? null;
			if (name !== null) {
				left.delete(name);
				state.numbersReading.add(name);
			}
			return name;
		};
		const worker = async () => {
			while (state.mounted && run === state.numbersRun) {
				const name = takeNext();
				if (name === null) return;
				try {
					await overviewReads[name]();
				} finally {
					if (run === state.numbersRun) state.numbersReading.delete(name);
				}
				if (!state.mounted || run !== state.numbersRun) return;
				scheduleNumbersRedraw(run);
			}
		};
		const workerCount = Math.min(limit, Math.max(1, left.size));
		await Promise.all(Array.from({ length: workerCount }, () => worker()));
		if (!state.mounted || run !== state.numbersRun) {
			if (numbersRedrawRun === run) cancelNumbersRedraw();
			return false;
		}
		flushNumbersRedraw(run);
		return true;
	}

	/**
	 * Reads what the Overview is drawn from, and says how it stands once that is in: a screen reader
	 * does not read the header out by itself. Nothing is said over other words that came meanwhile.
	 */
	function loadOverviewAndSay(names, options) {
		const numbers = loadOverviewNumbers(names, options);
		const messagesBefore = messagesSaid;
		return numbers.then((finished) => {
			if (!finished || messagesBefore !== messagesSaid) return finished;
			if (!hasScope("assignments:self") && state.scheduleRead !== "answered") {
				// The schedule is what opened the page for an account without a week of its own.
				if (state.scheduleFromCache) sectionMessage("overview", "Showing saved overview while offline.", "warning");
				else if (state.scheduleRead === "failed") sectionMessage("overview", "The overview could not be loaded.", "error");
				return finished;
			}
			// Still the saved copy: nothing was updated.
			if (state.overviewFromCache) sectionMessage("overview", "Showing saved overview while offline.", "warning");
			else sayOverviewStanding();
			return finished;
		}).catch(() => false);
	}

	/** How the Overview stands, for a screen reader only: its header on the page says it to everyone else. */
	function sayOverviewStanding() {
		const { needs, words } = overviewStanding();
		const said = ["Overview updated."];
		if (needs.needs.length > 0 || needs.known === "all") said.push(`${words.title}.`);
		if (needs.known === "some") said.push(SOME_NUMBERS_MISSING);
		sectionMessage("overview", said.join(" "), "success", false, { passive: true });
	}

	async function readScheduleQuietly() {
		if (!hasScope("schedule:read")) return;
		const run = state.numbersRun;
		try {
			await reloadSchedule();
		} catch (error) {
			// A read sent later is on its way.
			if (state.scheduleRead !== "failed") return;
			if (isScopeError(error)) {
				// What this account may no longer see goes; the rest was to be read with the rights it had.
				state.schedule = null;
				state.numbersToRead.clear();
				state.numbersReading.clear();
				cancelNumbersRedraw();
				state.numbersRun += 1;
				if (state.numbersRead === "loading" || Object.keys(state.numbersChangedAt).some(numberOutdated)) state.numbersRead = "failed";
				await handleScopeError(error);
				if (state.mounted) {
					if (state.moreOpen) drawMore();
					else redrawOverview();
				}
				return;
			}
			// Said on the page: the saved copy with its banner, or that some numbers could not be loaded.
			if (offline?.shouldFallbackToOffline(error) && (state.schedule === null || isNetworkFailure(error))) await useSavedSchedule();
		} finally {
			// The run that asked has ended (the person's own week failed): the page still says that this is loading.
			if (run !== state.numbersRun) scheduleNumbersRedraw();
		}
	}

	async function readAdminNumbers() {
		const run = state.numbersRun;
		let numbers = state.adminNumbers;
		let read = "failed";
		state.numbersStale = false;
		state.numbersAsked += 1;
		const asked = state.numbersAsked;
		try {
			numbers = parseAdminNumbers(await client.request("GET", "overview/admin", { timeoutMs: READ_TIMEOUT_MS }));
			read = "answered";
		} catch (error) {
			// A plugin without this route: those rows are not there, and nothing is missing.
			if (isMissingRoute(error)) read = "older";
			// What this account may no longer see goes; after any other failure the last numbers stay.
			if (read === "older" || isScopeError(error)) numbers = null;
		}
		if (run !== state.numbersRun) return;
		state.adminNumbers = numbers;
		state.numbersRead = read;
		if (read === "answered") state.numbersAnswered = asked;
	}

	/** Whose turn it is at the hall, for the person's own week (a reminder of it opens the Overview) and for More. */
	async function readHallPlan() {
		if (!coreDrawsOverview || !state.tabs.some((tab) => tab.id === "hall")) return;
		state.overviewHallGeneration += 1;
		const generation = state.overviewHallGeneration;
		let plan = null;
		try {
			plan = parseHallDuties(await client.request("GET", "hall-duties", { timeoutMs: READ_TIMEOUT_MS }));
		} catch {
			plan = null;
		}
		if (generation === state.overviewHallGeneration) state.overviewHallPlan = plan;
	}

	/** The person's own monthly reports, for To do; what was there stays when they do not come. */
	async function readSelfReportsQuietly() {
		const parseReports = newerCoreFunction("parseSelfReportsOverview");
		if (!coreDrawsOverview || !sectionShown("overview") || !hasScope("assignments:self") || state.offlineMode || state.needsOnlineBoot || !parseReports) return;
		state.selfReportsGeneration += 1;
		const generation = state.selfReportsGeneration;
		try {
			const parsed = parseReports(await client.request("GET", "reports", { timeoutMs: READ_TIMEOUT_MS }));
			if (generation === state.selfReportsGeneration) takeSelfReports(parsed);
		} catch (error) {
			if (generation === state.selfReportsGeneration && isScopeError(error)) {
				state.selfReports = null;
			}
		}
	}

	/** GET /assignments as the page keeps it. */
	function takeAssignments(payload) {
		const overview = parseAdminOverview(payload);
		const parseSelfService = newerCoreFunction("parseAssignmentSelfService");
		state.overviewSelfService = parseSelfService ? parseSelfService(payload) : null;
		state.overview = overview;
		state.overviewRaw = payload;
		state.ownWeekFailed = false;
		state.ownShiftsFailed = false;
		state.ownWeekSaved = false;
		state.overviewFromCache = false;
		state.overviewSavedAt = null;
		if (offline) offline.saveSnapshot("assignments", payload).catch(() => {});
	}

	/** The person's own week again: after a change made on the Overview, or for More. Without an answer it stays as it was. */
	async function rereadOwnWeek() {
		if (!hasScope("assignments:self")) return;
		const { overview, overviewRaw, profileReads } = state;
		const payload = await client.request("GET", "assignments", { query: assignmentsQuery(), timeoutMs: READ_TIMEOUT_MS });
		// Read again, or disconnected, meanwhile.
		if (state.overview !== overview || state.profileReads !== profileReads) return;
		// A shift booked or cancelled meanwhile (see takeOwnShifts) is newer than this answer.
		const newer = state.overviewRaw !== overviewRaw && state.overviewRaw !== null;
		takeAssignments(newer ? { ...payload, witnessingShifts: state.overviewRaw.witnessingShifts } : payload);
	}

	/** Retries only GET /assignments for the linked administrator's own week without clearing healthy sections. */
	async function retryOwnWeek() {
		if (!hasScope("assignments:self")) return false;
		try {
			await rereadOwnWeek();
			redrawOverview();
			if (ownOverview() !== null) {
				sectionMessage("overview", "Your own week updated.", "success", false, { passive: true });
			}
			return true;
		} catch (error) {
			if (error?.status === 401) {
				await offline?.clearAll().catch(() => {});
			}
			if (isScopeError(error)) await handleScopeError(error);
			state.ownWeekFailed = true;
			redrawOverview();
			if (!isScopeError(error)) {
				sectionMessage("overview", error instanceof Error ? error.message : "Your own week could not be loaded.", "error", false, { passive: true });
			}
			return false;
		}
	}

	/** [servant] also asks again which map card requests wait. */
	async function renderOverviewTab(sentAssignments = null, { servant = false, overviewConcurrency = 3 } = {}) {
		state.ownWeekFailed = false;
		const rest = [
			"schedule",
			"numbers",
			"notices",
			"hall",
			...(hasScope("assignments:self") ? ["reports"] : []),
			...(servant || state.cardRequestsOutdated ? ["servant"] : []),
		];
		if (!hasScope("assignments:self")) {
			// Not linked to a publisher: no week of their own, and no request for one.
			if (state.needsOnlineBoot) {
				if (state.schedule === null) await useSavedSchedule();
				redrawOverview();
				if (state.schedule !== null) sectionMessage("overview", "Showing saved overview while offline.", "warning");
				return;
			}
			loadOverviewAndSay(rest, { concurrency: overviewConcurrency });
			redrawOverview();
			return;
		}
		setLocalBusy(true);
		// Start independent overview reads concurrently with GET /assignments (whether pipelined or
		// sent here) in a bounded wave (assignments + up to 2 workers = 3 Overview GETs, leaving
		// room for background inbox reads within the 4-request edge budget).
		const concurrentRest = !state.needsOnlineBoot;
		let assignmentsPromise = sentAssignments;
		let numbersPromise = null;
		let numbersRunAtStart = state.numbersRun;
		if (concurrentRest) {
			if (!assignmentsPromise) {
				assignmentsPromise = client.request("GET", "assignments", { query: assignmentsQuery(), timeoutMs: READ_TIMEOUT_MS });
			}
			numbersPromise = loadOverviewNumbers(rest, { concurrency: Math.min(2, overviewConcurrency) });
			numbersRunAtStart = state.numbersRun;
		}
		try {
			takeAssignments(await (assignmentsPromise
				|| client.request("GET", "assignments", { query: assignmentsQuery(), timeoutMs: READ_TIMEOUT_MS })));
			if (numbersPromise) {
				const messagesBefore = messagesSaid;
				numbersPromise.then((finished) => {
					if (!finished || messagesBefore !== messagesSaid) return;
					sayOverviewStanding();
				}).catch(() => {});
				// Coalesce with Wave 1 when Overview is already on screen and rest reads are still
				// in flight; otherwise draw immediately so initial boot and tab switches never wait.
				const overviewDrawn = content.querySelector("[data-clm-overview-part]") !== null;
				if (overviewDrawn && numbersRunAtStart === state.numbersRun && state.numbersReading.size > 0) {
					scheduleNumbersRedraw(numbersRunAtStart);
				} else {
					redrawOverview();
				}
			} else {
				loadOverviewAndSay(rest, { concurrency: overviewConcurrency });
				redrawOverview();
			}
		} catch (error) {
			// WordPress answered, though not with this: the rest of the page does not need the person's own week.
			const answered = !isNetworkFailure(error) && !state.needsOnlineBoot;
			if (numbersPromise && (!answered || isScopeError(error))) {
				state.numbersToRead.clear();
				state.numbersReading.clear();
				cancelNumbersRedraw();
				state.numbersRun += 1;
				// The answer still on its way is not taken any more, so nothing waits for it.
				if (state.numbersRead === "loading" || Object.keys(state.numbersChangedAt).some(numberOutdated)) state.numbersRead = "failed";
			}
			if (offline && offline.shouldFallbackToOffline(error)) {
				const cached = await offline.loadSnapshot("assignments").catch(() => null);
				if (cached) {
					// Sorted again for today's date as it is drawn (see ownOverview): the copy may be days old.
					state.overview = parseAdminOverview(cached.raw);
					state.overviewRaw = cached.raw;
					state.overviewSelfService = null;
					// The Overview's own copy: the other sections still load from WordPress.
					state.ownWeekSaved = answered;
					state.overviewFromCache = !answered;
					state.overviewSavedAt = cached.savedAt;
					if (answered && !numbersPromise) loadOverviewNumbers(rest, { concurrency: overviewConcurrency }).catch(() => {});
					else if (!answered && state.schedule === null) await useSavedSchedule();
					redrawOverview();
					sectionMessage("overview", answered ? ownWeekSavedText() : "Showing saved overview while offline.", "warning");
					return;
				}
			}
			state.overview = null;
			state.overviewRaw = null;
			state.overviewSelfService = null;
			state.ownWeekFailed = true;
			state.ownWeekSaved = false;
			if (error?.status === 401) {
				await offline?.clearAll().catch(() => {});
			}
			if (isScopeError(error)) await handleScopeError(error);
			if (answered && (!numbersPromise || isScopeError(error))) loadOverviewNumbers(rest, { concurrency: overviewConcurrency }).catch(() => {});
			redrawOverview();
			if (!isScopeError(error)) sectionMessage("overview", error instanceof Error ? error.message : "The overview could not be loaded.", "error", true);
		} finally {
			setLocalBusy(false);
		}
	}

	/** Said where only the person's own week is a saved copy. */
	function ownWeekSavedText() {
		const time = state.overviewSavedAt ? offline?.formatSavedCopyTime(state.overviewSavedAt) : "";
		return `Your own week could not be loaded. Showing the saved copy${time ? ` (${time})` : ""}.`;
	}

	/* ---------------- Opening the schedule at an assignment ----------- */

	/*
	 * An Overview item's id names the schedule row it comes from (WordPress
	 * builds both from the same schedule), and each row carries it in
	 * data-clm-schedule-anchor:
	 * - meeting:{assignmentId}, a meeting part's slot (renderWeekCard);
	 * - support:{id}:midweek or support:{id}:weekend, a support duty at one of
	 *   the week's meetings (appendSupportTeam). The week's support team shows
	 *   each role once, so its row carries both meetings' ids, space-separated.
	 * - talk:{talkId}:{role}, a public talk's speaker, chairman, Watchtower
	 *   reader or hospitality host, or a livestream's opening_prayer or
	 *   closing_prayer (renderPublicTalkCard);
	 * - talk:{date}:watchtower_conductor, who conducts the Watchtower study that weekend;
	 * - service:{id}, a service schedule duty (renderServiceCard).
	 */

	/**
	 * Open the Schedule tab, which loads the schedule again, at the row an
	 * Overview card names: scrolled to the middle of the screen, focused so
	 * VoiceOver reads it, and highlighted for a few seconds. A row that is
	 * still there opens even if it changed, and shows who has it now: a part
	 * or duty given to someone else keeps its id, and a public talk keeps a
	 * row for each role, cleared or not. Only when no row carries the id (its
	 * part, week or talk was removed, or a meeting part or support duty was
	 * cleared) does the schedule show from its top, under a note saying so,
	 * which takes the focus.
	 */
	function scheduleAnchorDate(schedule, anchor, fallbackDate = null) {
		if (!schedule) return fallbackDate;
		for (const week of schedule.weeks) {
			for (const part of week.parts) {
				for (const slot of part.assignmentSlots) {
					if (slot.assignment && `meeting:${slot.assignment.id}` === anchor) return week.meetingDate;
				}
			}
			for (const support of week.supportAssignments) {
				const prefix = `support:${support.id}:`;
				if (anchor === `${prefix}midweek`) return week.meetingDate;
				if (anchor === `${prefix}weekend`) return week.weekendDate;
			}
		}
		for (const talk of schedule.publicTalks) {
			if (anchor.startsWith(`talk:${talk.id}:`)) return talk.date;
		}
		for (const weekend of schedule.weekends) {
			if (anchor === `talk:${weekend.date}:watchtower_conductor`) return weekend.date;
		}
		for (const service of schedule.serviceAssignments) {
			if (`service:${service.id}` === anchor) return service.date;
		}
		return fallbackDate;
	}

	async function showInSchedule(anchor, dateHint = null, { fromRequests = false, from = null, controlKey = null } = {}) {
		const origin = from ?? (fromRequests ? "requests" : null);
		await showTab("schedule", { from: origin, controlKey, scrollTop: false });
		// A failed load keeps its error message in front.
		if (!sectionShown("schedule") || state.schedule === null) return;
		const targetDate = scheduleAnchorDate(state.schedule, anchor, dateHint);
		if (targetDate && ISO_DATE_PATTERN.test(targetDate)) {
			state.scheduleAllDates = false;
			state.scheduleWeekStart = adminWeekStart(targetDate);
			await renderScheduleTab(true);
		}
		clearScheduleHighlight();
		const behavior = prefersReducedMotion() ? "auto" : "smooth";
		const row = scheduleRow(anchor, dateHint);
		if (row === null) {
			const notice = element(
				"p",
				"clm-app-notice clm-schedule-missing",
				"That assignment is no longer on the schedule. It may have changed since the Overview loaded."
			);
			notice.setAttribute("tabindex", "-1");
			content.prepend(notice);
			// The note is the first thing on the page, right under the top bar.
			if (typeof window.scrollTo === "function") window.scrollTo({ top: 0, behavior });
			notice.focus({ preventScroll: true });
			return;
		}
		row.scrollIntoView?.({ block: "center", behavior });
		row.setAttribute("tabindex", "-1");
		row.focus({ preventScroll: true });
		row.classList.add(SCHEDULE_HIGHLIGHT_CLASS);
		state.highlight = {
			row,
			timer: window.setTimeout(() => clearScheduleHighlight(), SCHEDULE_HIGHLIGHT_MS),
		};
	}

	function scheduleRow(anchor, date = null) {
		for (const node of content.querySelectorAll("[data-clm-schedule-anchor]")) {
			// Ids never contain spaces, so a row that answers to several lists them so.
			if (node instanceof HTMLElement && node.dataset.clmScheduleAnchor.split(" ").includes(anchor)) return node;
		}
		// Only a device that manages talks sees one whose weekend meeting is cancelled; for any other, the week that says so.
		return anchor.startsWith("talk:") && ISO_DATE_PATTERN.test(date ?? "")
			? content.querySelector(`[data-clm-schedule-cancelled-weekend="${date}"]`)
			: null;
	}

	function clearScheduleHighlight() {
		if (state.highlight === null) return;
		window.clearTimeout(state.highlight.timer);
		state.highlight.row.classList.remove(SCHEDULE_HIGHLIGHT_CLASS);
		state.highlight = null;
	}

	/* ---------------- Schedule + compare-and-swap --------------------- */

	function meetingSlotAction(slot, canManage) {
		if (!canManage) return "none";
		if (slot.canChange && slot.assignment === null) return "assign";
		if (slot.canChange) return "change";
		if (slot.canClear && slot.assignment !== null) return "clear";
		return "none";
	}

	function slotActionLabel(slotLabel, action) {
		const label = slotLabel.toLowerCase();
		if (action === "assign") return `Assign ${label}`;
		if (action === "change") return `Change ${label} assignment`;
		if (action === "clear") return `Clear ${label} assignment`;
		return "";
	}

	function actionReasonText(code, serverMessage) {
		if (serverMessage) return serverMessage;
		return {
			schedule_month_archived: "This schedule is archived. Restore it in WordPress before making changes.",
			service_schedule_month_archived: "This service schedule month is archived. Restore it in WordPress before making changes.",
			support_month_archived: "This support roster month is archived. Restore it in WordPress before making changes.",
			owner_month_archived: "This schedule is archived. Restore it in WordPress before making changes.",
			schedule_week_cancelled: "This meeting was cancelled. New or replacement assignments are unavailable.",
			kind_disabled: "This type of service assignment is disabled in congregation settings.",
			outside_configured_day: "This date is outside the currently configured service day. It may only be cleared.",
		}[code || ""] || null;
	}

	/**
	 * Why a card's names can't all be changed; null when they can. An archived month (YYYY-MM) is a panel
	 * with a heading, so that it is not read past, and anything else one line.
	 */
	function actionReasonNode(code, serverMessage, month) {
		const reason = actionReasonText(code, serverMessage);
		if (!reason) return null;
		if (!ARCHIVED_MONTH_CODES.has(code)) return element("p", "clm-help", reason);
		const panel = element("div", "clm-schedule-locked");
		panel.append(
			element("p", "clm-schedule-locked-title", `${monthAndYear(month)} is locked`),
			element("p", "", reason)
		);
		return panel;
	}

	/** Whether a week's cards (or every loaded one) include an archived month that this device could change otherwise. */
	function showsLockedMonth({ weeks, serviceAssignments }, supportRoles) {
		// A support team that has nobody, and no role to fill, has no card to say it on.
		const lockedTeam = (week) => ARCHIVED_MONTH_CODES.has(week.supportPolicy.actionReasonCode)
			&& (week.supportAssignments.length > 0 || hasSupportRoleToFill(week, supportRoles));
		return weeks.some((week) => ARCHIVED_MONTH_CODES.has(week.actionReasonCode) || lockedTeam(week))
			|| serviceAssignments.some((duty) => ARCHIVED_MONTH_CODES.has(duty.actionReasonCode));
	}

	async function reloadSchedule(silent = false) {
		// classrooms: this page shows and changes the auxiliary classrooms' slots; an older plugin ignores it.
		// slips: the S-89 slips, which this page leaves out of its saved copy; an older page would keep them.
		// meetings: this page knows a week in which only one meeting is cancelled.
		// drafts: it marks the names that wait to be published itself.
		const query = { ...scheduleRangeQuery(), classrooms: "1", slips: "1", meetings: "1", ...(KNOWS_DRAFTS ? { drafts: "1" } : {}) };
		state.scheduleGeneration += 1;
		const generation = state.scheduleGeneration;
		let payload;
		let schedule;
		try {
			payload = await client.request("GET", "schedule", { query, timeoutMs: READ_TIMEOUT_MS });
			schedule = parseAdminSchedule(payload);
		} catch (error) {
			// A read sent later has answered already, or says how it stands once it does.
			if (generation < state.scheduleAnswered) return state.schedule;
			if (generation === state.scheduleGeneration) state.scheduleRead = "failed";
			throw error;
		}
		// A read sent later (the Schedule was opened, or a change saved, meanwhile) has answered already.
		if (generation < state.scheduleAnswered) return state.schedule;
		state.scheduleAnswered = generation;
		state.scheduleRead = "answered";
		state.schedule = schedule;
		state.scheduleFromCache = false;
		state.scheduleSavedAt = null;
		if (state.schedule.canManageFieldServiceMeetings !== null) {
			state.serverCanManageFieldServiceMeetings = state.schedule.canManageFieldServiceMeetings;
		}
		if (state.schedule.canManageShepherding !== null) {
			state.serverCanManageShepherding = state.schedule.canManageShepherding;
		}
		if (state.schedule.canManageGroupVisits !== null) {
			state.serverCanManageGroupVisits = state.schedule.canManageGroupVisits;
		}
		if (state.schedule.canManageSpecialEvents !== null) {
			state.serverCanManageSpecialEvents = state.schedule.canManageSpecialEvents;
		}
		// The schedule's numbers are the newest now, unless Requests was read since it was asked for.
		if (generation > state.requestsCountedAt.auxiliaryOpenCount) state.auxiliaryOpenCount = state.schedule.auxiliaryPioneerOpenCount;
		if (generation > state.requestsCountedAt.openNoticeCount) state.openNoticeCount = state.schedule.publisherNotices?.length ?? null;
		computeTabs();
		renderNav();
		if (offline) {
			const weeks = payload.weeks.map((week) => {
				const { studentSlips, ...kept } = week;
				void studentSlips;
				return kept;
			});
			offline.saveSnapshot("schedule", { ...payload, weeks }).catch(() => {});
		}
		if (!silent) renderStatus();
		return state.schedule;
	}

	/** Takes the schedule saved on this device, unless WordPress answers meanwhile. True when there is one to show. */
	async function useSavedSchedule() {
		const { scheduleAnswered } = state;
		const cached = await offline?.loadSnapshot("schedule").catch(() => null);
		if (state.scheduleAnswered !== scheduleAnswered) return state.schedule !== null;
		if (!cached) return false;
		// Its date moves on to today's, as the saved Overview's does, so "This week" is
		// this week by the clock and not the week the copy was saved in.
		const saved = parseAdminSchedule(cached.raw);
		const rebase = newerCoreFunction("rebaseScheduleToday");
		const deviceToday = localTodayIso();
		state.schedule = rebase
			? rebase(saved, Date.now())
			: (saved.today && deviceToday > saved.today ? Object.freeze({ ...saved, today: deviceToday }) : saved);
		state.scheduleFromCache = true;
		state.scheduleSavedAt = cached.savedAt;
		return true;
	}

	// Added to the words for a change WordPress saved when the schedule could not be loaded after it.
	const SCHEDULE_NOT_RELOADED = "The schedule could not be loaded again. Tap the refresh button at the top to see the latest.";

	/**
	 * The schedule loaded again after a change WordPress saved. A load that fails (offline,
	 * too slow, or refused) does not make the saved change look failed: the page keeps what it
	 * had, drawn again by the caller with what is now known (the Undo banner included), and
	 * the words add SCHEDULE_NOT_RELOADED. True when it loaded.
	 * noticesKnown: how many notices are open after the change is known without it. Another change
	 * may have answered one (a part given to somebody else), so then their number is not known.
	 */
	async function reloadScheduleAfterSave({ noticesKnown = false } = {}) {
		try {
			await reloadSchedule();
			return true;
		} catch {
			if (!noticesKnown) takeRequestCount("openNoticeCount", null);
			return false;
		}
	}

	/**
	 * Whether this device may send a write to [path] by the scopes WordPress gave it
	 * (requiredScopeForPath), checked before it is sent as Android checks. When it may not,
	 * the dialog closes and the sections are brought up to date (handleScopeError).
	 */
	async function scopeAllowsWrite(path, requiredScopes = requiredScopeForPath(path)) {
		if (!requiredScopes || requiredScopes.some((scope) => hasScope(scope))) return true;
		closeDialog();
		await handleScopeError(Object.assign(
			new Error("This device is not allowed to perform that action."),
			{ status: 403, code: "clm_mobile_scope_forbidden" }
		));
		return false;
	}

	function matchesSwapCandidate(entry, trimmedQuery, hideSameWeekConflicts) {
		return (
			(!hideSameWeekConflicts || !entry.sameWeekConflict) &&
			(!trimmedQuery || entry.searchName.includes(trimmedQuery))
		);
	}

	function swapCandidateCountText(visible, total) {
		return `Showing ${visible} of ${total} ${total === 1 ? "name" : "names"}`;
	}

	/**
	 * Who takes a part, then the review of the change, then the saving of it. [label] is what the part
	 * is called on the Overview. [also] is said in both steps: what the change does beside the part it
	 * was opened for.
	 */
	function openSwapDialog({ label: part, currentName, currentReason = "", allowClear = false, clearBody = null, also = "", candidates = [], loadingError = "", onRetry, onConfirm = () => {} }) {
		let selectedId = null;
		let selectedRow = null;
		let query = "";
		let hideConflicts = false;
		const dialog = openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `${currentName ? "Replace" : "Choose"}: ${part}`));
			overlay.append(element("p", "", `Currently assigned: ${currentName || "Nobody yet"}`));
			if (currentReason) overlay.append(element("p", "clm-app-notice clm-app-notice--warning", currentReason));
			if (also) overlay.append(element("p", "clm-help", also));
			if (loadingError) {
				overlay.append(element("p", "clm-app-notice clm-app-notice--error", loadingError));
				const retry = element("button", "", "Try loading names again");
				retry.type = "button";
				retry.addEventListener("click", () => { closeDialog(); onRetry(); });
				overlay.append(retry);
				return;
			}
			if (candidates.length === 0) {
				overlay.append(element("p", "clm-empty-state", "No eligible replacements are available for this assignment."));
				return;
			}
			overlay.classList.add("clm-admin-dialog--swap");
			overlay.append(element("h3", "clm-section-title", currentName ? "Choose a replacement" : "Choose a name"));
			overlay.append(element("p", "clm-help", "Select one name. You will review the change before it is saved."));
			const historyHelp = candidateHistoryHelp(candidates) || recentDutyHelp(candidates);
			if (historyHelp) overlay.append(element("p", "clm-help", historyHelp));

			const controls = element("div", "clm-swap-controls");
			const searchLabel = element("label", "clm-sr-only", "Search eligible participants");
			searchLabel.setAttribute("for", "clm-swap-search");
			const searchBox = element("div", "clm-swap-search-box");
			const searchIcon = element("span", "clm-swap-search-icon", "🔍");
			searchIcon.setAttribute("aria-hidden", "true");
			const searchInput = document.createElement("input");
			searchInput.type = "text";
			searchInput.id = "clm-swap-search";
			searchInput.className = "clm-swap-search-input";
			searchInput.placeholder = "Search eligible participants";
			searchInput.autocomplete = "off";
			const clearSearchBtn = element("button", "clm-swap-search-clear", "");
			clearSearchBtn.type = "button";
			clearSearchBtn.setAttribute("aria-label", "Clear search");
			clearSearchBtn.hidden = true;
			const clearIcon = element("span", "", "×");
			clearIcon.setAttribute("aria-hidden", "true");
			clearSearchBtn.append(clearIcon);
			searchBox.append(searchIcon, searchInput, clearSearchBtn);
			controls.append(searchLabel, searchBox);

			const metaRow = element("div", "clm-swap-meta");
			const hasConflicts = candidates.some((candidate) => Boolean(candidate.sameWeekConflict));
			let conflictToggle = null;
			if (hasConflicts) {
				conflictToggle = element("button", "clm-swap-conflict-toggle", "");
				conflictToggle.type = "button";
				conflictToggle.setAttribute("aria-pressed", "false");
				const checkMark = element("span", "clm-swap-conflict-check", "✓");
				checkMark.setAttribute("aria-hidden", "true");
				conflictToggle.append(checkMark, element("span", "", "Hide same-week conflicts"));
				metaRow.append(conflictToggle);
			}
			const countText = element("span", "clm-swap-count", swapCandidateCountText(candidates.length, candidates.length));
			countText.setAttribute("role", "status");
			countText.setAttribute("aria-live", "polite");
			countText.setAttribute("aria-atomic", "true");
			metaRow.append(countText);
			controls.append(metaRow);
			overlay.append(controls);

			// Named as the heading above the search, which is in sight already.
			const candidateGroup = fieldsetGroup(currentName ? "Choose a replacement" : "Choose a name", { legendClassName: "clm-sr-only" });
			const list = element("div", "clm-assignment-list");
			const selectionSummary = element("div", "clm-swap-selection", "");
			selectionSummary.hidden = true;

			function updateSelectionSummary() {
				const selected = candidates.find((candidate) => candidate.id === selectedId) || null;
				if (selected) {
					selectionSummary.textContent = `Selected: ${selected.displayName}`;
					selectionSummary.hidden = false;
				} else {
					selectionSummary.textContent = "";
					selectionSummary.hidden = true;
				}
			}

			const candidateEntries = candidates.map((candidate, candidateIndex) => {
				const isCurrent = Boolean(currentName && candidate.displayName === currentName);
				const row = element("div", "clm-app-card clm-choice-card");
				const label = element("label", "clm-choice", "");
				const radio = document.createElement("input");
				radio.type = "radio";
				radio.name = "clm-swap-candidate";
				radio.value = candidate.id;
				if (isCurrent || candidate.blockedReason) radio.disabled = true;
				radio.addEventListener("change", () => {
					selectedId = candidate.id;
					if (selectedRow && selectedRow !== row) selectedRow.classList.remove("clm-choice-card--selected");
					row.classList.add("clm-choice-card--selected");
					selectedRow = row;
					updateSelectionSummary();
				});
				label.append(radio, element("span", "", candidate.displayName));
				row.append(label);
				// A screen reader reads what is under the name with it.
				const notes = [];
				const addNote = (className, text) => {
					const note = element("p", className, text);
					note.id = `clm-swap-note-${candidateIndex}-${notes.length}`;
					notes.push(note);
					row.append(note);
				};
				if (candidate.regularConductor) addNote("clm-help", "Regular conductor");
				if (isCurrent) addNote("clm-help", "Current assignment");
				else if (candidate.blockedReason) {
					addNote("clm-assignment-status clm-assignment-status--review", candidate.blockedReason);
				} else if (candidate.sameWeekConflict) {
					addNote("clm-assignment-status clm-assignment-status--review", "Already has an assignment this week — review required");
				} else if (candidate.workedPreviousWeek) {
					addNote("clm-help", "Had an assignment last week");
				}
				if (candidate.dutyNote) addNote("clm-help", candidate.dutyNote);
				if (!isCurrent && candidate.onSupportRoster) addNote("clm-help", "On the support roster this Sunday");
				for (const line of candidateHistoryLines(candidate)) addNote("clm-help", line);
				if (!isCurrent) for (const line of recentDutyLines(candidate)) addNote("clm-help", line);
				if (notes.length > 0) radio.setAttribute("aria-describedby", notes.map((note) => note.id).join(" "));
				list.append(row);
				return {
					id: candidate.id,
					searchName: String(candidate.displayName || "").toLowerCase(),
					sameWeekConflict: Boolean(candidate.sameWeekConflict),
					row,
					radio,
				};
			});

			const emptyPanel = element("div", "clm-swap-empty-matches");
			emptyPanel.hidden = true;
			emptyPanel.append(
				element("p", "clm-empty-state", "No eligible names match the current search or conflict filter."),
			);
			const clearFilters = element("button", "clm-swap-clear-filters", "Clear filters");
			clearFilters.type = "button";
			clearFilters.addEventListener("click", () => {
				query = "";
				hideConflicts = false;
				searchInput.value = "";
				if (conflictToggle) conflictToggle.setAttribute("aria-pressed", "false");
				renderCandidates();
				searchInput.focus();
			});
			emptyPanel.append(clearFilters);

			function renderCandidates() {
				const trimmed = String(query || "").trim().toLowerCase();
				const hideSameWeekConflicts = hideConflicts && hasConflicts;
				let visibleCount = 0;
				for (const entry of candidateEntries) {
					const matches = matchesSwapCandidate(entry, trimmed, hideSameWeekConflicts);
					entry.row.hidden = !matches;
					// A ticked button that is hidden would keep Tab away from the names still shown.
					entry.radio.checked = matches && entry.id === selectedId;
					if (matches) visibleCount += 1;
				}
				clearSearchBtn.hidden = query.length === 0;
				countText.textContent = swapCandidateCountText(visibleCount, candidates.length);
				if (visibleCount === 0) {
					emptyPanel.hidden = false;
					if (emptyPanel.parentNode !== list) list.append(emptyPanel);
				} else {
					emptyPanel.hidden = true;
					if (emptyPanel.parentNode === list) emptyPanel.remove();
				}
			}

			searchInput.addEventListener("input", () => {
				query = searchInput.value;
				renderCandidates();
			});
			clearSearchBtn.addEventListener("click", () => {
				query = "";
				searchInput.value = "";
				renderCandidates();
				searchInput.focus();
			});
			if (conflictToggle) {
				conflictToggle.addEventListener("click", () => {
					hideConflicts = !hideConflicts;
					conflictToggle.setAttribute("aria-pressed", hideConflicts ? "true" : "false");
					renderCandidates();
				});
			}

			renderCandidates();
			candidateGroup.append(list);
			overlay.append(candidateGroup);
			overlay.append(selectionSummary);
			if (allowClear) {
				const clear = element("button", "clm-app-button--danger", "Clear assignment");
				clear.type = "button";
				clear.addEventListener("click", () => {
					closeDialog();
					openClearDialog({
						label: part,
						body: [
							clearBody || `${currentName || "The current assignment"} will be removed. The slot will be left empty.`,
							// Only choosing somebody fills anything.
							...(also && also !== FILLS_BOTH_MEETINGS ? [`${also}.`] : []),
						].join("\n\n"),
						onConfirm: () => onConfirm(null, null),
					});
				});
				overlay.append(clear);
			}
			const review = element("button", "clm-button clm-button--primary", "Review change");
			review.type = "button";
			review.addEventListener("click", () => {
				const selected = candidates.find((candidate) => candidate.id === selectedId) || null;
				if (!selected) {
					message("Select one name first.", "error", true, { control: candidateGroup });
					return;
				}
				closeDialog();
				let body = currentName
					? `Replace ${currentName} with ${selected.displayName}?`
					: `Assign ${selected.displayName}?`;
				if (also) body += `\n\n${also}.`;
				if (selected.sameWeekConflict) {
					body += "\n\nThis person already has an assignment this week. Confirm only after reviewing the extra same-week duty.";
				}
				openConfirmDialog({
					title: `Review: ${part}`,
					body,
					confirmLabel: "Save change",
					onConfirm: () => onConfirm(selected.id, selected.sameWeekConflictToken),
				});
			});
			overlay.append(review);
		});
		return dialog;
	}

	/** The question before a part ([label]) is left without anyone. */
	function openClearDialog({ label, body, onConfirm }) {
		openConfirmDialog({ title: `Clear: ${label}`, body, confirmLabel: "Clear assignment", danger: true, onConfirm });
	}

	/** [quote] is a person's own text, shown under [body] with its line breaks. [danger]: the button takes something away. [onCancel]: see openDialog. */
	function openConfirmDialog({ title, body, quote = "", confirmLabel, danger = false, opener = undefined, onConfirm, onCancel = undefined }) {
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", title));
			for (const paragraph of String(body).split("\n\n")) {
				overlay.append(element("p", "", paragraph));
			}
			if (quote) overlay.append(element("p", "clm-message-body", quote));
			const confirm = element("button", danger ? "clm-app-button--danger" : "clm-button clm-button--primary", confirmLabel);
			confirm.type = "button";
			confirm.addEventListener("click", async () => {
				confirm.disabled = true;
				try {
					await onConfirm();
				} finally {
					if (state.dialog && state.dialog.contains(confirm)) confirm.disabled = false;
				}
			});
			overlay.append(confirm);
		}, null, opener, { onCancel });
	}

	/**
	 * An onConfirm for openConfirmDialog whose [save] waits for WordPress with every button in
	 * the panel off, Close (and with it Escape and the backdrop) and the bottom bar too, as a
	 * swap does: the dialog is then still the one open when the answer comes, and says there
	 * how it went, and the answer's words land on the section it was started from.
	 */
	function panelBusyWhile(save) {
		return async () => {
			setLocalBusy(true);
			try {
				await save();
			} finally {
				setLocalBusy(false);
			}
		};
	}

	async function saveSwapMutation({ build, path, method = "PUT", successMessage = "Change saved.", undoKind = null, undoWeekId = null }) {
		if (!(await scopeAllowsWrite(path))) return;
		const servantWrite = SERVANT_WRITE_PATH.test(String(path || "").replace(/^\/+/, ""));
		// Which card requests wait is not known after this until Territory is read again.
		const changesCardRequests = servantMode() && String(path || "").includes("requests");
		// Territory is drawn again after this: the card's button in the list, or the one that asks for a card.
		const territoryControl = state.detailTerritoryId ? `card-${state.detailTerritoryId}` : path === "territory-requests" ? "request" : null;
		const focusTerritory = () => focusDrawnAgain("territory", "clmTerritoryControl", territoryControl);
		setLocalBusy(true);
		try {
			const result = await client.request(method, path, { body: build() }).finally(() => {
				if (changesCardRequests) state.cardRequestsOutdated = true;
				if (servantWrite || changesCardRequests) state.servantChangedAt = state.servantAsked;
			});
			closeDialog();
			let note = "Change saved.";
			try {
				note = typeof successMessage === "function" ? successMessage(result) : successMessage;
			} catch {
				// The refreshed list shows what happened.
			}
			if (undoKind) {
				const parseUndo = newerCoreFunction("parseScheduleUndoReceipt");
				const receipt = parseUndo ? parseUndo(result, undoKind, undoWeekId, false) : null;
				state.scheduleUndo = receipt ? { receipt, notice: note } : null;
			} else if (state.activeTab === "schedule" || state.activeTab === "overview") {
				state.scheduleUndo = null;
			}
			// Saved: a schedule that cannot be loaded again now is drawn as it was, with the new
			// Undo, and the words say so; only a refused write reaches the catch below.
			let reloaded = true;
			if (state.activeTab === "schedule") {
				reloaded = await reloadScheduleAfterSave();
				await renderScheduleTab(true);
			} else if (state.activeTab === "overview") {
				reloaded = await reloadScheduleAfterSave();
				redrawOverview({ returnFocus: true });
				rereadOwnWeek().then(() => redrawOverview()).catch(() => {});
			} else if (state.activeTab === "territory") {
				await renderTerritoryTab();
				focusTerritory();
			} else if (state.activeTab === "ops:talk-details") {
				readAgainAfterChange("schedule");
				if (activeOpsReload?.tabId === "ops:talk-details" && typeof activeOpsReload.reload === "function") {
					const opsReloaded = await activeOpsReload.reload();
					reloaded = opsReloaded !== false;
				}
			}
			rereadInboxWithRequests().catch(() => {});
			if (!servantWrite || servantMode()) {
				const onOverview = sectionShown("overview");
				const words = [
					note,
					...(onOverview && state.scheduleUndo ? ["Undo is on the Schedule."] : []),
					...(reloaded ? [] : [SCHEDULE_NOT_RELOADED]),
				].join(" ");
				message(words, "success");
				toast(words, "success");
				// What was said when the page opened still has the old number. A schedule that was not
				// read again has it too, and must not be called updated.
				if (onOverview && reloaded) sayOverviewStanding();
			}
		} catch (error) {
			if (serverErrorCode(error) === "territory_servant_required") {
				closeDialog();
				await endServantMode();
			} else if (serverErrorCode(error) === "group_scope_required") {
				// A group outside this device's own; not a change of role. Another can be chosen in the dialog.
				message(error instanceof Error && error.message ? error.message : "This device cannot ask for a card for that group.", "error", true);
			} else if (isScopeError(error)) {
				closeDialog();
				await handleScopeError(error);
			} else if (isStaleError(error) || (servantWrite && error?.status === 409)) {
				// The reason stays in the dialog, where the person is looking, while the
				// list behind it is refreshed. The save cannot work any more, so only
				// Close is left; closing shows the refreshed list.
				const dialog = state.dialog;
				let refreshed = false;
				try {
					if (state.activeTab === "schedule") {
						await reloadSchedule();
						await renderScheduleTab(true);
						refreshed = true;
					} else if (state.activeTab === "overview") {
						// Closing the dialog hands the focus to what now stands where it was opened (see openDialog).
						await reloadSchedule();
						redrawOverview();
						refreshed = true;
					} else if (state.activeTab === "territory") {
						const shown = state.portfolio;
						if (dialog instanceof HTMLElement) dialog.clmReturnFocus = focusTerritory;
						await renderTerritoryTab();
						// Offline, Territory keeps what it had; only a newly loaded list counts.
						refreshed = state.portfolio !== null && state.portfolio !== shown && !state.territoryFromCache;
					} else if (state.activeTab === "ops:talk-details") {
						readAgainAfterChange("schedule");
						if (activeOpsReload?.tabId === "ops:talk-details" && typeof activeOpsReload.reload === "function") {
							const opsRefreshed = await activeOpsReload.reload();
							refreshed = opsRefreshed !== false;
						}
					}
				} catch { /* the note below says to refresh */ }
				rereadInboxWithRequests().catch(() => {});
				const reason = servantWrite && SERVANT_CONFLICT_CODES.has(serverErrorCode(error)) && error?.serverMessage
					? error.serverMessage
					: "Someone else changed this first.";
				const inDialog = dialog instanceof HTMLElement && state.dialog === dialog;
				const next = refreshed
					? (inDialog ? "Close this to see the latest list." : "The list now shows the latest.")
					: (inDialog
						? "Close this, then tap the refresh button at the top to see the latest list."
						: "Tap the refresh button at the top to see the latest list.");
				const note = `${reason} ${next}`;
				if (inDialog) {
					// Nothing here can be saved any more: only Close is left.
					for (const button of dialog.querySelectorAll("button")) {
						if (button instanceof HTMLButtonElement && button.textContent !== "Close") button.hidden = true;
					}
					for (const field of dialog.querySelectorAll("input, select, textarea")) {
						delete field.dataset.clmBusyDisabled;
						field.disabled = true;
					}
					message(note, "error", true);
					// What the page keeps for after Close: no dialog to close by then.
					showMessage(`${reason} ${refreshed ? "The list now shows the latest." : "Tap the refresh button at the top to see the latest list."}`, "error", false);
				} else {
					closeDialog();
					message(note, "error", true);
					toast(note, "error");
				}
			} else {
				// The territory cards have their own word on this (see above).
				if (!isRefusal(error) && !/^\/*territor/.test(path)) readAgainAfterChange("schedule");
				message(error instanceof Error ? error.message : "The change could not be saved.", "error", true);
			}
		} finally {
			setLocalBusy(false);
		}
	}

	function startScheduleSwap(part, slot) {
		const action = meetingSlotAction(slot, true);
		const label = openSlotLabel(part, slot);
		const current = slot.assignment;
		const successMessage = slot.classroom === "main"
			? "Change saved."
			: `Change saved for ${classroomLabel(slot.classroom)}.`;
		if (action === "clear") {
			openClearDialog({
				label,
				body: `${current?.displayName || "The current assignment"} will be removed. The slot will be left empty.`,
				onConfirm: () => saveSwapMutation({
					path: "assignment-slots",
					successMessage,
					undoKind: "meeting_week",
					build: () => buildScheduleSwapBody({
						meetingPartId: part.id,
						role: slot.role,
						classroom: slot.classroom || "main",
						participantId: null,
						expectedAssignmentId: current?.id ?? null,
						expectedParticipantId: current?.participantId ?? null,
					}),
				}),
			});
			return;
		}
		setLocalBusy(true);
		message("Finding eligible replacements…");
		const candidateQuery = { role: slot.role, includeSameWeekConflicts: "1" };
		if (slot.classroom && slot.classroom !== "main") {
			candidateQuery.classroom = slot.classroom;
		}
		client.request("GET", `parts/${encodeURIComponent(part.id)}/candidates`, {
			query: candidateQuery,
		}).then(
			(payload) => {
				setLocalBusy(false);
				message("");
				const candidates = parseAdminCandidates(payload);
				openSwapDialog({
					label,
					currentName: current?.displayName || null,
					allowClear: slot.canClear && current !== null,
					candidates,
					onRetry: () => startScheduleSwap(part, slot),
					onConfirm: (participantId, conflictToken) => saveSwapMutation({
						path: "assignment-slots",
						successMessage,
						undoKind: "meeting_week",
						build: () => buildScheduleSwapBody({
							meetingPartId: part.id,
							role: slot.role,
							classroom: slot.classroom || "main",
							participantId,
							expectedAssignmentId: current?.id ?? null,
							expectedParticipantId: current?.participantId ?? null,
							conflictToken,
						}),
					}),
				});
			},
			(error) => {
				setLocalBusy(false);
				if (isScopeError(error)) {
					handleScopeError(error).catch(() => {});
					return;
				}
				openSwapDialog({
					label,
					currentName: current?.displayName || null,
					loadingError: error instanceof Error ? error.message : "Names could not be loaded.",
					onRetry: () => startScheduleSwap(part, slot),
				});
			}
		);
	}

	function startServiceSwap(assignment) {
		const canChange = assignment.canEdit;
		const canClearOnly = !assignment.canEdit && assignment.canClear;
		if (!canChange && !canClearOnly) return;
		if (canChange && (assignment.kindEnabled === false || assignment.ownerArchived || assignment.readOnly)) return;
		if (canChange && assignment.expectedToken === null && state.schedule.contractVersion >= 2) {
			message("Refresh the schedule before making changes. If this continues, update the WordPress plugin.", "error", true);
			return;
		}
		const currentName = assignment.kind === "cart_group"
			? assignment.groupLabel
			: (assignment.participantName || null);
		const label = `${assignment.kindLabel}, ${friendlyDate(assignment.date)}`;
		if (canClearOnly) {
			openClearDialog({
				label,
				body: `${currentName || "The current assignment"} will be removed.`,
				onConfirm: () => saveSwapMutation({
					path: "service-schedule/assignment-slots",
					undoKind: "service_month",
					build: () => buildServiceSwapBody({
						kind: assignment.kind,
						date: assignment.date,
						groupId: assignment.groupId,
						participantId: null,
						expectedVersion: assignment.version,
						expectedToken: assignment.expectedToken,
						clear: true,
					}),
				}),
			});
			return;
		}
		setLocalBusy(true);
		message("Finding eligible replacements…");
		client.request("GET", "service-schedule/candidates", {
			query: { kind: assignment.kind, date: assignment.date },
		}).then(
			(payload) => {
				setLocalBusy(false);
				message("");
				const candidates = parseAdminCandidates(payload, { requireGroupId: true });
				openSwapDialog({
					label,
					currentName,
					allowClear: assignment.canClear,
					candidates,
					onRetry: () => startServiceSwap(assignment),
					onConfirm: (participantId) => saveSwapMutation({
						path: "service-schedule/assignment-slots",
						undoKind: "service_month",
						build: () => buildServiceSwapBody({
							kind: assignment.kind,
							date: assignment.date,
							...serviceSwapChoice(assignment, candidates, participantId),
							expectedVersion: assignment.version,
							expectedToken: assignment.expectedToken,
						}),
					}),
				});
			},
			(error) => {
				setLocalBusy(false);
				if (isScopeError(error)) {
					handleScopeError(error).catch(() => {});
					return;
				}
				message(error instanceof Error ? error.message : "Names could not be loaded.", "error", true);
			}
		);
	}

	/**
	 * Fill or change a support role for the week, or, with `clear`, take it from its
	 * holder where nobody new can be given it: a cancelled week, or a role disabled
	 * in WordPress's settings. An open week's Change dialog also offers Clear, because
	 * the empty role stays on the page and can be filled again.
	 */
	function startSupportSwap(week, assignment, { clear = false, also = "" } = {}) {
		const label = assignment.roleLabel;
		const held = assignment.participantId !== "";
		const clearBody = `${assignment.displayName} will be removed for the week of ${friendlyDate(week.meetingDate)}.`;
		const save = (participantId) => saveSwapMutation({
			path: "support-roster/assignment-slots",
			// A role cleared where nobody new can take it can't be put back: restoring the month
			// checks each assignment again, and WordPress refuses it. So no Undo then, as on Android.
			undoKind: clear ? null : "support_month",
			build: () => buildSupportSwapBody({
				weekId: week.id,
				role: assignment.role,
				participantId,
				expectedParticipantId: held ? assignment.participantId : null,
			}),
			// One change covers the role at both of the week's meetings.
			successMessage: participantId === null
				? "Support assignment cleared."
				: (held ? "Support change saved." : "Support assignment saved."),
		});
		if (clear) {
			openClearDialog({ label, body: clearBody, onConfirm: () => save(null) });
			return;
		}
		setLocalBusy(true);
		message("Finding eligible replacements…");
		client.request("GET", "support-roster/candidates", {
			query: { weekId: week.id, role: assignment.role },
		}).then(
			(payload) => {
				setLocalBusy(false);
				message("");
				openSwapDialog({
					label,
					currentName: held ? assignment.displayName : null,
					allowClear: held && week.supportPolicy.canClear,
					clearBody,
					also,
					candidates: parseAdminCandidates(payload),
					onRetry: () => startSupportSwap(week, assignment, { also }),
					onConfirm: (participantId) => save(participantId),
				});
			},
			(error) => {
				setLocalBusy(false);
				if (isScopeError(error)) {
					handleScopeError(error).catch(() => {});
					return;
				}
				message(error instanceof Error ? error.message : "Names could not be loaded.", "error", true);
			}
		);
	}

	function startPublicTalkSwap(talk, role) {
		const [label, holderName] = {
			speaker: ["Speaker", talk.speakerName],
			chairman: ["Chairman", talk.chairmanName],
			watchtower_reader: ["Watchtower reader", talk.watchtowerReaderName],
			opening_prayer: ["Opening prayer", talk.livestream?.openingPrayerName],
			closing_prayer: ["Closing prayer", talk.livestream?.closingPrayerName],
		}[role];
		setLocalBusy(true);
		message("Finding eligible replacements…");
		client.request("GET", `public-talks/${encodeURIComponent(talk.id)}/candidates`, {
			query: { role },
		}).then(
			(payload) => {
				setLocalBusy(false);
				message("");
				const candidates = parseAdminCandidates(payload);
				openSwapDialog({
					label,
					currentName: holderName || null,
					candidates,
					onRetry: () => startPublicTalkSwap(talk, role),
					onConfirm: (participantId) => saveSwapMutation({
						path: `public-talks/${encodeURIComponent(talk.id)}/assignment-slot`,
						build: () => buildPublicTalkSwapBody({ role, participantId, expectedVersion: talk.rowVersion }),
					}),
				});
			},
			(error) => {
				setLocalBusy(false);
				if (isScopeError(error)) {
					handleScopeError(error).catch(() => {});
					return;
				}
				message(error instanceof Error ? error.message : "Names could not be loaded.", "error", true);
			}
		);
	}

	/** Another brother conducts the Watchtower study on one weekend, or the regular one again. */
	/**
	 * The Add talk dialog of Public talks, filled in for the circuit overseer's own talk: the chairman
	 * and the reader of his weekend are chosen there. Nothing is saved until the dialog is.
	 */
	async function startVisitWeekendTalk(weekend) {
		setLocalBusy(true);
		let ops = null;
		try {
			ops = await import("./admin-ops");
		} catch {
			// Said below.
		} finally {
			setLocalBusy(false);
		}
		if (!state.mounted) return;
		if (typeof ops?.openVisitWeekendTalk !== "function") {
			message("The dialog could not be opened. Reload the page and try again.", "error", true);
			return;
		}
		ops.openVisitWeekendTalk({
			scopes: [...state.scopes],
			request: async (method, path, options) => {
				if (method !== "GET" && !(await scopeAllowsWrite(path))) throw new Error("This device is not allowed to perform that action.");
				return client.request(method, path, options || {});
			},
			helpers: {
				element,
				showMessage: message,
				withdrawMessage: withdrawToast,
				mountAccessibleModal: mountAdminAccessibleModal,
				createValidationState: (alertEl) => createDialogValidationState(alertEl, "clm-ops-dialog-alert"),
			},
		}, weekend, async () => {
			const reloaded = await showScheduleAgain();
			if (reloaded === null) return;
			if (!reloaded) message(`Public talk added. ${SCHEDULE_NOT_RELOADED}`, "success");
			else if (state.activeTab === "overview") sayOverviewStanding();
		}, async (error) => {
			// Somebody else planned a talk for that weekend meanwhile: its card is shown, with why.
			await showScheduleAgain();
			message(error.message, "error", true);
		});
	}

	/** After a dialog of ./admin-ops: the Schedule or the Overview with what WordPress has now. False when it could not be loaded, null on another page. */
	async function showScheduleAgain() {
		const onOverview = state.activeTab === "overview";
		if (!onOverview && state.activeTab !== "schedule") return null;
		const reloaded = await reloadScheduleAfterSave();
		if (onOverview) redrawOverview({ returnFocus: true });
		else await renderScheduleTab(true);
		return reloaded;
	}

	function startConductorSwap(weekend) {
		setLocalBusy(true);
		message("Finding eligible replacements…");
		client.request("GET", "public-talks/conductor-candidates", { query: { date: weekend.date } }).then(
			(payload) => {
				setLocalBusy(false);
				message("");
				const candidates = parseAdminCandidates(payload);
				const now = payload.conductor && typeof payload.conductor === "object" ? payload.conductor : {};
				openSwapDialog({
					label: "Watchtower conductor",
					currentName: looseText(now.name, "conductor name", 500) || null,
					currentReason: now.needed === true ? `Conductor needed. ${looseText(now.reason, "reason", 500)}`.trim() : "",
					also: `Only for ${friendlyDate(weekend.date)}`,
					candidates,
					onRetry: () => startConductorSwap(weekend),
					onConfirm: (participantId) => saveSwapMutation({
						path: "public-talks/conductor",
						build: () => Object.freeze({ date: weekend.date, participantId, expectedVersion: reqString(now.version, "conductor version", 64) }),
					}),
				});
			},
			(error) => {
				setLocalBusy(false);
				if (isScopeError(error)) {
					handleScopeError(error).catch(() => {});
					return;
				}
				message(error instanceof Error ? error.message : "Names could not be loaded.", "error", true);
			}
		);
	}

	function linkedParticipantId() {
		const id = state.profile?.participant?.participantId;
		return typeof id === "string" && id.trim() !== "" ? id.trim() : null;
	}

	/**
	 * Tint a schedule row or card this device's own person holds and put a "You" chip in it,
	 * before [before] (the row's start, or a card's "Assigned to" line so its heading stays
	 * first). VoiceOver reads the chip as "Your assignment"; the row gets no name of its own.
	 */
	function decorateOwnScheduleRow(row, holderParticipantId, before = row.firstChild) {
		// No chip while this page still holds a core from before plugin 0.1.203.
		const isMine = newerCoreFunction("scheduleAssignmentIsMine");
		if (isMine === null || !isMine(linkedParticipantId(), holderParticipantId)) return;
		row.classList.add("clm-schedule-own");
		const chip = element("span", "clm-schedule-you-chip");
		const shown = element("span", "", "You");
		shown.setAttribute("aria-hidden", "true");
		chip.append(shown, element("span", "clm-sr-only", "Your assignment"));
		row.insertBefore(chip, before);
	}

	function adminWeekStart(date) {
		const fn = newerCoreFunction("scheduleWeekStart");
		if (fn) return fn(date);
		const [year, month, day] = String(date).split("-").map(Number);
		const weekday = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
		return shiftIsoDate(date, -((weekday + 6) % 7));
	}

	function adminWeekBounds(schedule) {
		const fn = newerCoreFunction("scheduleWeekBounds");
		if (fn) return fn(schedule);
		if (!schedule || !ISO_DATE_PATTERN.test(schedule.from) || !ISO_DATE_PATTERN.test(schedule.to)) return null;
		let first = adminWeekStart(schedule.from);
		let last = adminWeekStart(schedule.to);
		if (first > last) return null;
		for (const date of [
			...schedule.weeks.flatMap((week) => [week.meetingDate, week.weekendDate]),
			...schedule.publicTalks.map((talk) => talk.date),
			...schedule.weekends.map((weekend) => weekend.date),
			...schedule.serviceAssignments.map((assignment) => assignment.date),
		]) {
			if (!ISO_DATE_PATTERN.test(date)) continue;
			const week = adminWeekStart(date);
			if (week < first) first = week;
			if (week > last) last = week;
		}
		return { first, last };
	}

	function adminWeekRangeLabel(weekStart) {
		const fn = newerCoreFunction("scheduleWeekRangeLabel");
		if (fn) return fn(weekStart);
		return `${friendlyDate(weekStart)} – ${friendlyDate(shiftIsoDate(weekStart, 6))}`;
	}

	function adminSectionsForWeek(schedule, weekStart) {
		const specialEventsFn = newerCoreFunction("specialEventsForWeek");
		const allSpecialEvents = Array.isArray(schedule.specialEvents) ? schedule.specialEvents : [];
		if (!weekStart) {
			return {
				weeks: schedule.weeks,
				publicTalks: schedule.publicTalks,
				weekends: schedule.weekends,
				serviceAssignments: schedule.serviceAssignments,
				specialEvents: specialEventsFn ? specialEventsFn(schedule, null) : allSpecialEvents,
			};
		}
		const start = adminWeekStart(weekStart);
		const end = shiftIsoDate(start, 6);
		const inWeek = (date) => typeof date === "string" && ISO_DATE_PATTERN.test(date) && date >= start && date <= end;
		return {
			weeks: schedule.weeks.filter((week) => inWeek(week.meetingDate) || inWeek(week.weekendDate)),
			publicTalks: schedule.publicTalks.filter((talk) => inWeek(talk.date)),
			weekends: schedule.weekends.filter((weekend) => inWeek(weekend.date)),
			serviceAssignments: schedule.serviceAssignments.filter((assignment) => inWeek(assignment.date)),
			specialEvents: specialEventsFn
				? specialEventsFn(schedule, weekStart)
				: allSpecialEvents.filter((event) => event.endDate >= start && event.startDate <= end),
		};
	}

	function localTodayIso() {
		const now = new Date();
		return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, "0"), String(now.getDate()).padStart(2, "0")].join("-");
	}

	function scheduleRevisionPath(target) {
		if (target.kind === "meeting_week") return { path: `weeks/${encodeURIComponent(target.weekId)}/revisions`, query: {} };
		if (target.kind === "service_month") return { path: "service-schedule/revisions", query: { month: String(target.month), year: String(target.year) } };
		return { path: "support-roster/revisions", query: { month: String(target.month), year: String(target.year) } };
	}

	function scheduleRestorePath(kind, weekId, revisionId) {
		if (kind === "meeting_week") return `weeks/${encodeURIComponent(weekId)}/revisions/${encodeURIComponent(revisionId)}/restore`;
		if (kind === "service_month") return `service-schedule/revisions/${encodeURIComponent(revisionId)}/restore`;
		return `support-roster/revisions/${encodeURIComponent(revisionId)}/restore`;
	}

	/**
	 * Undo puts back the version WordPress saved before the change. Its answer is the
	 * checkpoint saved just before the undo, which the banner offers next (Undo again puts
	 * the change back). The banner is drawn from state.scheduleUndo every time, also when
	 * the schedule cannot be loaded after it, so it never offers a receipt already used.
	 * An answer that comes once the banner offers something else (another Undo answered
	 * first) neither changes nor takes away what it offers, nor says this one failed.
	 */
	async function runScheduleUndo(renderSchedule) {
		const undo = state.scheduleUndo;
		if (!undo) return;
		const { receipt } = undo;
		const path = scheduleRestorePath(receipt.kind, receipt.weekId, receipt.revisionId);
		if (!(await scopeAllowsWrite(path))) return;
		setLocalBusy(true);
		try {
			let response;
			try {
				response = await client.request("POST", path, { body: { expectedToken: receipt.stateToken } });
			} catch (error) {
				if (isScopeError(error)) {
					await handleScopeError(error);
					return;
				}
				if (!isRefusal(error)) readAgainAfterChange("schedule");
				// An answer for an Undo the banner no longer offers (another one answered first) changes nothing else.
				if (state.scheduleUndo !== undo) return;
				if (isRestoreConflict(error) || error?.status === 404) {
					// Changed since, its version or week gone, or an older plugin: this Undo can never
					// work, so it goes, and the schedule shows what is there now. The words are
					// Android's: the update note for a missing route, the stale note for a 409, and
					// WordPress's own for any other 404 (the week was deleted, say), a classroom
					// that is no longer used, or a month archived since.
					state.scheduleUndo = null;
					await reloadScheduleAfterSave();
					renderSchedule();
					let words;
					if (isMissingRoute(error)) {
						words = "Update the WordPress plugin to undo changes from the app. You can still restore the earlier version from the WordPress Schedule page\u2019s history.";
					} else if (isRestoreConflict(error) && serverErrorCode(error) !== "revision_classroom_closed" && !ARCHIVED_MONTH_CODES.has(serverErrorCode(error))) {
						words = `This part of the schedule has changed since, so the change can\u2019t be undone automatically. ${state.scheduleEditMode ? "Tap" : "Turn on Edit mode and tap"} Change history to choose a version.`;
					} else {
						words = error instanceof Error && error.message ? error.message : "Could not undo schedule change.";
					}
					message(words, "error", true);
				} else {
					// No answer (offline, say): the Undo stays, to try again. Had it worked after all,
					// its token no longer matches, and WordPress refuses it (the branch above).
					message(error instanceof Error ? error.message : "Could not undo schedule change.", "error", true);
				}
				return;
			}
			const parseUndo = newerCoreFunction("parseScheduleUndoReceipt");
			const nextReceipt = parseUndo ? parseUndo(response, receipt.kind, receipt.weekId, true) : null;
			// Only the Undo still offered is replaced: one that another Undo put there stays.
			if (state.scheduleUndo === undo) {
				state.scheduleUndo = nextReceipt ? { receipt: nextReceipt, notice: "Undid last schedule change." } : null;
			}
			const reloaded = await reloadScheduleAfterSave();
			renderSchedule();
			message(reloaded ? "Change undone." : `Change undone. ${SCHEDULE_NOT_RELOADED}`, "success", true);
			toast("Change undone.", "success");
		} finally {
			setLocalBusy(false);
		}
	}

	/**
	 * The saved versions of one week or month, each with Restore. [problem], when given, is why
	 * the last restore failed: said in this dialog, which loads the versions afresh (and with
	 * them WordPress's current state token), so the next try can work, as Android does.
	 */
	function openScheduleHistoryTargetDialog(target, renderSchedule, problem = null) {
		const parseHistory = newerCoreFunction("parseScheduleRevisionHistory");
		const revLabel = newerCoreFunction("scheduleRevisionLabel");
		const restoreScope = newerCoreFunction("scheduleRestoreScope");
		const formatTime = newerCoreFunction("formatWordPressUtcTime");
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", target.title));
			const body = element("div", "clm-dialog-stack");
			body.append(element("p", "clm-help", "Loading change history…"));
			overlay.append(body);

			const req = scheduleRevisionPath(target);
			client.request("GET", req.path, { query: req.query }).then(
				(raw) => {
					// Closed meanwhile: nothing is drawn, here or in the dialog open now.
					if (state.dialog !== overlay) return;
					// An answer the page cannot read throws here, and the catch below says why.
					const history = parseHistory ? parseHistory(raw) : raw;
					body.replaceChildren();
					if (history.readOnly) {
						body.append(element("p", "clm-app-notice clm-app-notice--warning", "This schedule period is archived and read-only."));
					}
					if (!Array.isArray(history.revisions) || history.revisions.length === 0) {
						body.append(element("p", "clm-empty-state", "No saved versions are available for this period yet."));
						return;
					}
					const list = element("div", "clm-revision-list");
					for (const rev of history.revisions) {
						const card = element("article", "clm-app-card");
						const label = revLabel ? revLabel(target.kind, rev.action) : rev.action;
						const when = formatTime ? formatTime(rev.createdAt) : rev.createdAt;
						card.append(
							element("h3", "clm-assignment-title", label),
							element("p", "clm-help", `${when} \u2022 By ${rev.actorName} \u2022 ${rev.assignmentCount} assignment${rev.assignmentCount === 1 ? "" : "s"}`)
						);
						if (!rev.restorable) {
							card.append(element("p", "clm-help", "The schedule layout changed since this version, so it can\u2019t be restored automatically."));
						} else if (!history.readOnly) {
							const restoreBtn = element("button", "clm-button", "Restore this version");
							restoreBtn.type = "button";
							restoreBtn.addEventListener("click", () => {
								const scopeText = restoreScope ? restoreScope(target.kind) : "this schedule";
								openConfirmDialog({
									title: "Restore earlier version?",
									body: `Restore ${scopeText} to "${label}" (${when})? A checkpoint of the current assignments is saved first so you can undo.`,
									confirmLabel: "Restore version",
									onConfirm: panelBusyWhile(async () => {
										const confirmDialog = state.dialog;
										const path = scheduleRestorePath(target.kind, target.weekId, rev.id);
										if (!(await scopeAllowsWrite(path))) return;
										let response;
										try {
											response = await client.request("POST", path, { body: { expectedToken: history.stateToken } });
										} catch (error) {
											const reason = error instanceof Error && error.message ? error.message : "Could not restore schedule version.";
											if (isScopeError(error)) {
												if (state.dialog === confirmDialog) closeDialog();
												await handleScopeError(error);
											} else if ((isRestoreConflict(error) || error?.status === 404) && state.dialog === confirmDialog) {
												// Changed since the versions were loaded, or this one is gone: they load
												// again, with the token the next try needs, and say why this one failed.
												openScheduleHistoryTargetDialog(target, renderSchedule, reason);
											} else {
												if (!isRefusal(error)) readAgainAfterChange("schedule");
												message(reason, "error", true);
											}
											return;
										}
										const parseUndo = newerCoreFunction("parseScheduleUndoReceipt");
										const receipt = parseUndo ? parseUndo(response, target.kind, target.weekId, true) : null;
										state.scheduleUndo = receipt ? { receipt, notice: "Restored earlier version." } : null;
										if (state.dialog === confirmDialog) closeDialog();
										// Restored: a schedule that cannot be loaded again now still shows the new Undo.
										const reloaded = await reloadScheduleAfterSave();
										renderSchedule();
										message(reloaded ? "Earlier schedule version restored." : `Earlier schedule version restored. ${SCHEDULE_NOT_RELOADED}`, "success", true);
										toast("Earlier schedule version restored.", "success");
									}),
								});
							});
							card.append(restoreBtn);
						}
						list.append(card);
					}
					body.append(list);
				}
			).catch((error) => {
				// A failed load, or an answer that could not be read or drawn, is said in place of
				// the loading words, as Android says it: the update note only for a plugin without
				// the route, WordPress's own words for any other refusal ("Week not found.").
				// Closed meanwhile: its words do not go into the dialog open now.
				if (state.dialog !== overlay) return;
				body.replaceChildren();
				const msg = isMissingRoute(error)
					? "Update the WordPress plugin to see change history in the app. The history is still available on the WordPress Schedule page."
					: (error instanceof Error && error.message ? error.message : "Could not load change history.");
				message(msg, "error", true);
			});
		});
		if (problem) message(problem, "error", true);
	}

	function openScheduleHistoryChooser(targets, renderSchedule) {
		if (targets.length === 1) {
			openScheduleHistoryTargetDialog(targets[0], renderSchedule);
			return;
		}
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Which history?"));
			overlay.append(element("p", "clm-help", "Choose which part of the schedule\u2019s change history to open."));
			const list = element("div", "clm-dialog-stack");
			for (const target of targets) {
				const btn = element("button", "clm-button", target.title);
				btn.type = "button";
				btn.addEventListener("click", () => {
					closeDialog();
					openScheduleHistoryTargetDialog(target, renderSchedule);
				});
				list.append(btn);
			}
			overlay.append(list);
		});
	}

	/**
	 * Mark handled, from the Schedule's notices card ([renderSchedule] draws it again) or from
	 * Requests. The words take the focus, as the button that was pressed is gone after.
	 */
	async function handlePublisherNotice(noticeId, renderSchedule) {
		const path = `assignment-notices/${encodeURIComponent(noticeId)}/handled`;
		if (!(await scopeAllowsWrite(path))) return;
		setLocalBusy(true);
		try {
			let raw;
			try {
				raw = await client.request("POST", path, { body: {} });
			} catch (error) {
				if (isScopeError(error)) {
					await handleScopeError(error);
					return;
				}
				// Withdrawn by the publisher, or gone, meanwhile: the list shows what is current.
				if (error?.status === 404 || error?.status === 409) await showNoticesAfterChange(renderSchedule, noticeId, null);
				else if (!isRefusal(error)) readAgainAfterChange("schedule");
				message(error?.status === 404
					? "This notice is no longer there."
					: (error instanceof Error ? error.message : "Could not mark notice handled."), "error", true);
				return;
			}
			const refreshed = await showNoticesAfterChange(renderSchedule, noticeId, raw);
			message(refreshed ? "Notice marked handled." : `Notice marked handled. ${state.activeTab === "requests"
				? "The requests could not be loaded again. Tap the refresh button at the top to see the latest."
				: SCHEDULE_NOT_RELOADED}`, "success", true);
			toast("Notice marked handled.", "success");
		} finally {
			setLocalBusy(false);
		}
	}

	/**
	 * After Mark handled, or a refusal saying the notice [goneId] is no longer open: the
	 * schedule's notices brought up to date (from WordPress's answer [raw] when it has them)
	 * and the section shown drawn again. Requests is loaded again, as Android does, and keeps
	 * its list less that notice if it cannot be. The schedule is loaded again only while it is
	 * on screen and the answer has no notices: one not loaded yet loads when it opens. False
	 * when a load failed, so the words can say so.
	 */
	async function showNoticesAfterChange(renderSchedule, goneId, raw) {
		rereadInboxWithRequests().catch(() => {});
		const parseNotices = newerCoreFunction("parsePublisherNotices");
		let notices = null;
		try {
			if (parseNotices && Array.isArray(raw?.publisherNotices)) notices = parseNotices(raw.publisherNotices);
		} catch {
			notices = null;
		}
		if (state.schedule && Array.isArray(state.schedule.publisherNotices) && (notices || goneId)) {
			state.schedule = Object.freeze({
				...state.schedule,
				publisherNotices: notices || Object.freeze(state.schedule.publisherNotices.filter((notice) => notice.id !== goneId)),
			});
			takeRequestCount("openNoticeCount", state.schedule.publisherNotices.length);
		}
		// The list Requests last showed loses the notice too, so nothing kept still counts or shows it.
		if (goneId && state.requestsFeed && state.requestsFeed.open.some((notice) => notice.id === goneId)) {
			state.requestsFeed = Object.freeze({
				...state.requestsFeed,
				open: Object.freeze(state.requestsFeed.open.filter((notice) => notice.id !== goneId)),
			});
			if (!notices && !(state.schedule && Array.isArray(state.schedule.publisherNotices))) {
				takeRequestCount("openNoticeCount", state.requestsFeed.open.length);
			}
		}
		let loaded = true;
		if (!notices && state.schedule && state.activeTab === "schedule") loaded = await reloadScheduleAfterSave({ noticesKnown: true });
		if (state.activeTab === "requests") {
			loaded = await renderRequestsTab({ afterChange: true, goneId });
		} else if (renderSchedule) {
			renderSchedule();
		}
		return loaded;
	}

	function promptAdminTalkHospitality(talk, offer, today) {
		// The section it was asked in, as it is now.
		const showLatest = async () => {
			if (state.activeTab === "overview") {
				await renderOverviewTab();
				return true;
			}
			const loaded = await reloadScheduleAfterSave();
			await renderScheduleTab(true);
			return loaded;
		};
		const hostNote = !offer && talk.hospitality && !talk.hospitality.canOffer && talk.hospitality.groups?.length
			? `Withdraw your hospitality offer? ${hospitalityGroupsText(talk.hospitality.groups)} You will not be able to offer again.`
			: (offer
				? "Offer to provide hospitality for the visiting speaker? The coordinator will see your name."
				: "Withdraw your hospitality offer? Someone else will then be able to offer.");
		void today;
		openConfirmDialog({
			title: offer ? "Provide hospitality?" : "Withdraw hospitality offer?",
			body: hostNote,
			confirmLabel: offer ? "Provide hospitality" : "Withdraw my offer",
			onConfirm: panelBusyWhile(async () => {
				const confirmDialog = state.dialog;
				const path = `public-talks/${encodeURIComponent(talk.id)}/hospitality`;
				if (!(await scopeAllowsWrite(path))) return;
				try {
					await client.request("POST", path, { body: { offer } });
				} catch (error) {
					if (isScopeError(error)) {
						if (state.dialog === confirmDialog) closeDialog();
						await handleScopeError(error);
						return;
					}
					if (error?.status === 409 || error?.code === "clm_hospitality_group_only") await showLatest();
					message(error instanceof Error ? error.message : "Hospitality choice could not be saved.", "error", true);
					return;
				}
				if (state.dialog === confirmDialog) closeDialog();
				// Saved: a schedule that cannot be loaded again now does not make it look failed.
				const reloaded = await showLatest();
				returnFocusAfterDialog();
				const done = offer ? "Hospitality offer recorded. Thank you!" : "Hospitality offer withdrawn.";
				message(reloaded ? done : `${done} ${SCHEDULE_NOT_RELOADED}`, "success");
				toast(done, "success");
			}),
		});
	}

	/* ---------------- Drafts: a month's names, seen by everyone once they are published --------- */

	function draftBadge() {
		return element("span", "clm-badge clm-badge--draft", DRAFT_BADGE);
	}

	/** A line with a name, and the Draft badge while that name waits to be published. */
	function draftLine(text, draft, className = "") {
		const line = element("p", className, text);
		if (draft) line.append(" ", draftBadge());
		return line;
	}

	/** "support roster" as a heading, and several of them as one: "Midweek schedule and support roster". */
	function draftHeading(kinds) {
		const names = [...new Set(kinds)].map((kind) => SCHEDULE_DRAFT_NAMES[kind]);
		const text = names.length === 1 ? names[0] : `${names.slice(0, -1).join(", ")} and ${names.at(-1)}`;
		return `${text.charAt(0).toUpperCase()}${text.slice(1)}`;
	}

	/**
	 * The months of the schedules this account plans that a week belongs to. A service duty of the week can
	 * belong to the month after it (see scheduleOwnerMonth). With no week, the months in which names wait.
	 */
	function scheduleDraftsFor(schedule, weekStart) {
		if (schedule.drafts === null) return [];
		if (weekStart === null) return schedule.drafts.filter((draft) => draft.waiting > 0);
		const ownerMonth = newerCoreFunction("scheduleOwnerMonth");
		const end = shiftIsoDate(weekStart, 6);
		const months = new Set([
			...SCHEDULE_DRAFT_KINDS.map((kind) => `${kind}:${ownerMonth(weekStart)}`),
			...schedule.serviceAssignments
				.filter((duty) => duty.date >= weekStart && duty.date <= end)
				.map((duty) => `service:${ownerMonth(duty.date, duty.kind)}`),
		]);
		return schedule.drafts.filter((draft) => months.has(`${draft.kind}:${draft.month}`));
	}

	/**
	 * The card that says which months are not published, with Publish for each in which names wait; null when
	 * there is nothing to say. The months in which nobody was chosen yet share one line. [refresh] shows what
	 * was published (see openPublishSheet); over a saved copy ([online] false) nothing can be.
	 */
	function draftBars(drafts, today, { online, refresh }) {
		const bars = drafts.filter((draft) => draft.waiting > 0).map((draft) => {
			const { text, first, button: label } = newerCoreFunction("scheduleDraftWords")(draft, today);
			const bar = element("div", first ? "clm-draft-bar clm-draft-bar--urgent" : "clm-draft-bar");
			const heading = element("h2", "clm-draft-bar-title", draftHeading([draft.kind]));
			heading.append(" ", draftBadge());
			bar.append(heading, element("p", "", text));
			if (first) bar.append(element("p", "clm-draft-bar-first", first));
			if (online) {
				if (hasScope(DRAFT_PUBLISH_SCOPES[draft.kind])) {
					const publish = element("button", "clm-button clm-button--primary clm-ops-primary", label);
					publish.type = "button";
					publish.dataset.clmDraftPublish = `${draft.kind}:${draft.month}`;
					publish.setAttribute("aria-label", adminAccessibleLabel(label, SCHEDULE_DRAFT_NAMES[draft.kind]));
					publish.addEventListener("click", () => openPublishSheet(draft, refresh).catch(() => {}));
					bar.append(publish);
				} else {
					bar.append(element("p", "clm-help", "It cannot be published on this device. Publish it in WordPress."));
				}
			}
			return bar;
		});
		const quiet = drafts.filter((draft) => draft.waiting === 0 && !draft.published);
		if (quiet.length > 0) {
			const bar = element("div", "clm-draft-bar");
			bar.append(
				element("h2", "clm-draft-bar-title", draftHeading(quiet.map(({ kind }) => kind))),
				element("p", "", newerCoreFunction("scheduleNotPublishedText")([...new Set(quiet.map(({ month }) => month))].sort()))
			);
			bars.push(bar);
		}
		if (bars.length === 0) return null;
		const card = element("section", "clm-app-card clm-draft-card");
		card.setAttribute("aria-label", NOT_PUBLISHED_YET);
		card.append(...bars);
		return card;
	}

	/** For an account that plans none of the schedules: what this week (or all loaded dates) has nothing of because it is not published. */
	function notPublishedLine(schedule, weekStart, { weeks, publicTalks, weekends, serviceAssignments }) {
		if (schedule.drafts !== null || schedule.unpublishedMonths === null) return null;
		if (weekStart === null) {
			const missingByKind = newerCoreFunction("unpublishedScheduleMonths")?.(schedule, null);
			const monthText = newerCoreFunction("scheduleNotPublishedMonthText");
			if (!missingByKind || !monthText) return null;
			// A week card already renders "Support team: Not published yet" for its own month.
			const weekMonths = new Set(weeks.map((entry) => entry.scheduleMonth));
			const items = [];
			for (const kind of SCHEDULE_DRAFT_KINDS) {
				const months = kind === "support"
					? missingByKind[kind].filter((month) => !weekMonths.has(month))
					: missingByKind[kind];
				for (const month of months) {
					const row = element("div", "clm-draft-bar");
					row.dataset.clmNotPublished = `${kind}:${month}`;
					row.append(
						element("h3", "clm-schedule-unpublished-title", draftHeading([kind])),
						element("p", "clm-schedule-unpublished-body clm-schedule-unpublished", monthText(kind, month))
					);
					items.push(row);
				}
			}
			if (items.length === 0) return null;
			const card = element("section", "clm-app-card clm-schedule-unpublished-card");
			card.setAttribute("aria-label", NOT_PUBLISHED_YET);
			card.append(element("h2", "clm-section-title", NOT_PUBLISHED_YET), ...items);
			return card;
		}
		const shown = {
			// A week's card says it of its support team itself.
			midweek: weeks.length > 0,
			support: weeks.length > 0,
			service: serviceAssignments.length > 0,
			publicTalks: publicTalks.length > 0 || weekends.some((weekend) => weekend.circuitVisit),
		};
		const missing = newerCoreFunction("unpublishedScheduleKinds")(schedule, weekStart).filter((kind) => !shown[kind]);
		return missing.length === 0 ? null : element("p", "clm-schedule-unpublished", `${NOT_PUBLISHED_YET}: ${draftHeading(missing).toLowerCase()}`);
	}

	/** Warm amber callout listing every conflicted assignment before publishing. */
	function publishSheetConflictsCallout(conflicts) {
		if (!Array.isArray(conflicts) || conflicts.length === 0) return null;
		const section = element("section", "clm-draft-callout clm-draft-callout--warning");
		section.setAttribute("aria-label", "Needs a look");
		const list = element("ul", "clm-draft-conflict-list");
		list.setAttribute("role", "list");
		for (const conflict of conflicts) {
			const item = element("li", "clm-draft-conflict-row");
			item.append(
				element("span", "clm-draft-conflict-summary", conflict.summary),
				element("span", "clm-draft-problem clm-draft-conflict-reason", conflict.reason),
			);
			list.append(item);
		}
		section.append(element("h3", "clm-draft-callout-title", `Needs a look (${conflicts.length})`), list);
		return section;
	}

	/** Soft blue-gray callout listing non-app publishers with a Copy list button and polite live confirmation. */
	function publishSheetOfflineCallout(groups, fallbackCount, { primaryCopy = false } = {}) {
		const listGroups = Array.isArray(groups) ? groups : [];
		const count = listGroups.length || fallbackCount;
		if (!count) return null;
		const formatter = newerCoreFunction("formatOfflineFollowUpText");
		const copyValue = formatter
			? formatter(listGroups)
			: listGroups.map((group) => group.line).filter(Boolean).join("\n");
		const section = element("section", "clm-draft-callout clm-draft-callout--offline");
		section.setAttribute("aria-label", "No app: tell them yourself");
		const header = element("div", "clm-draft-callout-header");
		header.append(element("h3", "clm-draft-callout-title", `No app: tell them yourself (${count})`));
		const status = element("p", "clm-draft-copy-status", "");
		status.setAttribute("role", "status");
		status.setAttribute("aria-live", "polite");
		status.setAttribute("aria-atomic", "true");
		if (copyValue) {
			const copyButton = element("button", primaryCopy ? "clm-button clm-button--primary clm-draft-copy-btn" : "clm-button clm-draft-copy-btn", "Copy list");
			copyButton.type = "button";
			let resetTimer = null;
			copyButton.addEventListener("click", async () => {
				const copied = await copyText(copyValue);
				if (copied) {
					copyButton.textContent = "Copied";
					status.textContent = "The list is copied.";
					if (resetTimer) clearTimeout(resetTimer);
					resetTimer = setTimeout(() => {
						if (copyButton.isConnected) copyButton.textContent = "Copy list";
					}, 1800);
				} else {
					status.textContent = "Could not copy automatically. Select and copy the list above.";
				}
			});
			header.append(copyButton);
		}
		section.append(header);
		if (listGroups.length > 0) {
			const list = element("ul", "clm-draft-offline-list");
			list.setAttribute("role", "list");
			for (const group of listGroups) {
				list.append(element("li", "", group.line));
			}
			section.append(list);
		} else {
			section.append(element("p", "", `${count === 1 ? "1 person doesn’t" : `${count} people don’t`} use the app: tell them yourself.`));
		}
		section.append(status);
		return section;
	}

	/** Who gets a notice, grouped conflict and offline callouts, then the names by date. */
	function publishSheetNames(words) {
		const nodes = [element("p", "", words.people)];
		const conflictsCallout = publishSheetConflictsCallout(words.conflicts);
		if (conflictsCallout) nodes.push(conflictsCallout);
		// A page that still holds the ./core from before has only the sentence.
		else if (words.problems) nodes.push(element("p", "clm-draft-problem", words.problems));
		const fallbackOfflineCount = words.withoutApp ? (Number.parseInt(words.withoutApp, 10) || 1) : 0;
		const offlineCallout = publishSheetOfflineCallout(words.offline, fallbackOfflineCount);
		if (offlineCallout) nodes.push(offlineCallout);
		const dateNodes = [];
		for (const { title, notHeld, lines } of words.dates) {
			const list = element("ul", "clm-draft-names");
			// Safari drops a list without bullets from VoiceOver unless it says it is one.
			list.setAttribute("role", "list");
			for (const line of lines) {
				const item = element("li", "");
				const name = element("p", "");
				name.append(element("strong", "", line.name), ` \u2014 ${line.role}`);
				item.append(name);
				if (line.problem) item.append(element("p", "clm-draft-problem", line.problem));
				if (line.notHeld) item.append(element("p", "clm-help", line.notHeld));
				if (line.noApp) item.append(element("p", "clm-help", line.noApp));
				list.append(item);
			}
			dateNodes.push(element("h3", "clm-draft-date", title), ...(notHeld ? [element("p", "clm-help", notHeld)] : []), list);
		}
		if (words.hasCallouts && dateNodes.length > 0) {
			const total = Number.isSafeInteger(words.totalNames) ? words.totalNames : words.dates.reduce((sum, date) => sum + date.lines.length, 0);
			const disclosure = element("details", "clm-draft-disclosure");
			disclosure.append(
				element("summary", "clm-draft-disclosure-summary", total === 1 ? "Show 1 name by date" : `Show all ${total} names by date`),
				...dateNodes,
			);
			nodes.push(disclosure);
		} else {
			nodes.push(...dateNodes);
		}
		return nodes;
	}

	/**
	 * The Publish sheet of one month. The names are read again first, so that what is shown is what goes
	 * out, whatever somebody else changed since; WordPress refuses anything else (expectedToken). [refresh]
	 * shows what was published where the sheet was opened: false when it could not be read again.
	 */
	async function openPublishSheet({ kind, month }, refresh) {
		const readDetail = async () => newerCoreFunction("parseScheduleDraftDetail")(
			await client.request("GET", "schedule-drafts", { query: { kind, month }, timeoutMs: READ_TIMEOUT_MS })
		);
		/** Refresh the underlying schedule views after publishing. */
		const refreshPublishedViews = async () => {
			let reloaded;
			setLocalBusy(true);
			try {
				reloaded = await refresh();
			} finally {
				setLocalBusy(false);
			}
			// A page that did not read the schedule itself now has the one from before.
			if (!sectionShown("schedule") && !sectionShown("overview")) readAgainAfterChange("schedule");
			rereadInboxWithRequests().catch(() => {});
			return reloaded;
		};
		/** What happened, on a page that shows it. */
		const finish = async (text) => {
			const reloaded = await refreshPublishedViews();
			if (sectionShown("schedule")) focusScheduleControl("drafts");
			message([text, ...(reloaded === false ? [SCHEDULE_NOT_RELOADED] : [])].join(" "), "success");
		};
		const alreadyDone = (detail = null) => finish(detail?.published === false ? "No names are waiting any more." : "It was published already.");
		const failed = async (error, otherwise) => {
			if (isScopeError(error)) {
				closeDialog();
				await handleScopeError(error);
			} else {
				message(error instanceof Error ? error.message : otherwise, "error", true);
			}
		};

		setLocalBusy(true);
		message("Loading the names that wait\u2026");
		let detail;
		try {
			detail = await readDetail();
		} catch (error) {
			setLocalBusy(false);
			await failed(error, "The draft could not be loaded.");
			return;
		}
		setLocalBusy(false);
		if (!state.mounted) return;
		message("");
		if (detail.waiting === 0) {
			await alreadyDone(detail);
			return;
		}

		const classifyFailure = newerCoreFunction("classifySchedulePublishFailure") ?? ((error) => {
			const code = serverErrorCode(error);
			if (code === "nothing_to_publish") return "published_already";
			if (code === "draft_changed") return "draft_changed";
			if (code === "month_archived") return "month_archived";
			return isRefusal(error) ? "refused" : "uncertain";
		});
		const wentThrough = newerCoreFunction("schedulePublishWentThrough")
			?? ((item) => Boolean(item && item.published === true && item.waiting === 0));
		const words = newerCoreFunction("schedulePublishWords");
		const groupOffline = newerCoreFunction("scheduleOfflineFollowUpGroups");
		const names = element("div", "clm-draft-sheet");
		names.append(...publishSheetNames(words(detail)));
		const banner = element("p", "clm-app-notice clm-app-notice--warning", "");
		banner.setAttribute("role", "status");
		banner.tabIndex = -1;
		const note = element("p", "clm-help", words(detail).note);
		const publish = element("button", "clm-button--primary", "Publish");
		publish.type = "button";
		let headingNode = null;
		let overlayNode = null;
		let handoffCompleted = false;
		let uncertain = false;
		let archived = detail.archived === true;
		let needsRefreshOnClose = archived;
		const showBanner = (text) => {
			banner.textContent = text;
			if (!banner.isConnected) names.before(banner);
		};
		const showArchived = () => {
			archived = true;
			uncertain = false;
			publish.remove();
			note.remove();
			showBanner(DRAFT_ARCHIVED_TEXT);
		};
		publish.addEventListener("click", async () => {
			if (publish.disabled || archived) return;
			if (!uncertain && !(await scopeAllowsWrite(DRAFT_PUBLISH_PATH, [DRAFT_PUBLISH_SCOPES[kind]]))) return;
			setLocalBusy(true);
			publish.textContent = uncertain ? "Checking\u2026" : "Publishing\u2026";
			banner.remove();
			message("");
			let done = null;
			let handoff = null;
			let focusBanner = false;
			const verifyStatus = async (warningText) => {
				try {
					const latest = await readDetail();
					if (wentThrough(latest)) {
						needsRefreshOnClose = false;
						done = () => finish(newerCoreFunction("schedulePublishedText")(0));
						return;
					}
					if (latest.waiting === 0) {
						needsRefreshOnClose = false;
						done = () => alreadyDone(latest);
						return;
					}
					detail = latest;
					names.replaceChildren(...publishSheetNames(words(detail)));
					if (detail.archived) {
						needsRefreshOnClose = true;
						readAgainAfterChange("schedule");
						showArchived();
					} else {
						uncertain = false;
						showBanner(warningText);
					}
					focusBanner = true;
				} catch (readError) {
					if (isScopeError(readError)) {
						needsRefreshOnClose = false;
						await failed(readError, "The draft could not be loaded.");
						return;
					}
					uncertain = true;
					needsRefreshOnClose = true;
					readAgainAfterChange("schedule");
					showBanner(PUBLISH_UNCERTAIN_TEXT);
					focusBanner = true;
				}
			};
			try {
				if (uncertain) {
					await verifyStatus("The draft is still waiting to be published. Look at it again.");
				} else {
					try {
						const answer = await client.request("POST", DRAFT_PUBLISH_PATH, { body: { kind, month, expectedToken: detail.stateToken } });
						// Published, whatever else the answer says.
						const told = Number.isSafeInteger(answer?.told) && answer.told > 0 ? answer.told : 0;
						const withoutApp = Number.isSafeInteger(answer?.withoutApp) && answer.withoutApp > 0 ? answer.withoutApp : 0;
						const rawOffline = Array.isArray(answer?.offlineFollowUp) ? answer.offlineFollowUp : [];
						needsRefreshOnClose = false;
						if (rawOffline.length > 0 || withoutApp > 0) {
							handoff = { told, withoutApp, rawOffline };
						} else {
							done = () => finish(newerCoreFunction("schedulePublishedText")(told));
						}
					} catch (error) {
						const failure = classifyFailure(error);
						if (failure === "published_already") {
							needsRefreshOnClose = false;
							done = () => alreadyDone();
						} else if (failure === "month_archived") {
							needsRefreshOnClose = true;
							readAgainAfterChange("schedule");
							showArchived();
							focusBanner = true;
						} else if (failure === "draft_changed") {
							try {
								detail = await readDetail();
								if (detail.waiting === 0) {
									needsRefreshOnClose = false;
									done = () => alreadyDone(detail);
								} else {
									names.replaceChildren(...publishSheetNames(words(detail)));
									if (detail.archived) {
										needsRefreshOnClose = true;
										readAgainAfterChange("schedule");
										showArchived();
									} else {
										showBanner("The draft changed. Look at it again.");
									}
									focusBanner = true;
								}
							} catch (readError) {
								await failed(readError, "The draft could not be loaded.");
							}
						} else if (failure === "uncertain") {
							// No answer: verify against GET schedule-drafts without sending a second POST.
							needsRefreshOnClose = true;
							readAgainAfterChange("schedule");
							const fallbackWarning = error instanceof Error && error.message
								? error.message
								: "The schedule could not be published.";
							await verifyStatus(fallbackWarning);
						} else {
							await failed(error, "The schedule could not be published.");
						}
					}
				}
			} finally {
				publish.textContent = uncertain ? "Check status" : "Publish";
				setLocalBusy(false);
			}
			if (handoff) {
				// Refresh the underlying schedule before showing the handoff state so no stale draft bars remain.
				const reloaded = await refreshPublishedViews();
				handoffCompleted = true;
				const publishedText = newerCoreFunction("schedulePublishedText")(handoff.told);
				const summaryText = handoff.told === 0
					? "Everyone can see these names. Nobody gets a notice."
					: `${handoff.told === 1 ? "1 person gets" : `${handoff.told} people get`} a notice, and everyone can see these names.`;
				const groups = groupOffline ? groupOffline(handoff.rawOffline) : [];
				const offlineCard = publishSheetOfflineCallout(groups, handoff.withoutApp, { primaryCopy: true });
				const statusBanner = element("p", "clm-app-notice clm-app-notice--success", [publishedText, ...(reloaded === false ? [SCHEDULE_NOT_RELOADED] : [])].join(" "));
				statusBanner.setAttribute("role", "status");
				if (headingNode) headingNode.textContent = "Published";
				names.replaceChildren(statusBanner, element("p", "", summaryText), ...(offlineCard ? [offlineCard] : []));
				note.remove();
				publish.remove();
				const closeButton = overlayNode ? [...overlayNode.querySelectorAll("button")].at(-1) : null;
				if (closeButton) closeButton.textContent = "Done";
				headingNode?.focus();
			} else if (done) {
				closeDialog();
				await done();
			} else if (focusBanner && banner.isConnected) {
				// Move focus to the warning banner so keyboard and screen reader users hear the status change.
				banner.focus();
			}
		});
		overlayNode = openDialog((overlay) => {
			headingNode = element("h2", "clm-section-title", words(detail).title);
			overlay.append(headingNode, names);
			if (archived) {
				showBanner(DRAFT_ARCHIVED_TEXT);
			} else {
				overlay.append(note, publish);
			}
		}, () => {
			if (handoffCompleted) {
				if (sectionShown("schedule")) focusScheduleControl("drafts");
				return;
			}
			// A disconnect takes the sheet down too: then nothing is read any more.
			if (!needsRefreshOnClose || !state.mounted) return;
			needsRefreshOnClose = false;
			readAgainAfterChange("schedule");
			Promise.resolve(refresh?.()).then(() => {
				// The button that opened the sheet was drawn again. Someone who moved on keeps their place.
				const active = document.activeElement;
				if (sectionShown("schedule") && !state.dialog && (!active || active === document.body)) focusScheduleControl("drafts");
			}).catch(() => {});
		}, undefined, { closeLabel: "Not now" });
	}

	/** What the talk pages of ./admin-ops show of it, or null on a page that still holds an older ./core. */
	function talkDrafts() {
		if (!KNOWS_DRAFTS) return null;
		return Object.freeze({
			badge: draftBadge,
			/** The months of the public talks in a GET schedule answer, with Publish (see draftBars). */
			bars: (answer, refresh) => draftBars(
				(newerCoreFunction("parseScheduleDrafts")(answer?.drafts) ?? []).filter(({ kind }) => kind === "publicTalks"),
				answer?.today ?? localTodayIso(),
				{ online: answer?.contractVersion >= 2, refresh }
			),
			notPublishedYet: NOT_PUBLISHED_YET,
			/** The month a talk is published with. */
			monthOf: (date) => mondayOf(date).slice(0, 7),
		});
	}

	function scheduleNoticeTargetsSet(schedule) {
		if (!schedule || !Array.isArray(schedule.publisherNotices)) return new Set();
		return new Set(schedule.publisherNotices.map((notice) => notice.target));
	}

	function rowHasPublisherNotice(noticeTargets, anchorValue) {
		if (!noticeTargets || noticeTargets.size === 0 || !anchorValue) return false;
		return String(anchorValue).split(" ").some((token) => noticeTargets.has(token));
	}

	/**
	 * Give the focus back once the Schedule was drawn again (which replaced the control that
	 * had it), so VoiceOver and the keyboard keep their place, as the Inbox does: [key] is a week
	 * bar control (its data-clm-schedule-week), "edit-mode" for the Edit mode switch, which
	 * Dismiss on the Undo banner leaves it on too, or "drafts" for the next month to publish. A control that is gone or turned off (Next on
	 * the last week) hands it to the week bar's first one that can be pressed.
	 */
	function focusScheduleControl(key) {
		if (!key) return;
		const target = key === "edit-mode"
			? content.querySelector("[data-clm-schedule-edit-mode]")
			: key === "drafts"
			? content.querySelector("[data-clm-draft-publish]")
			: [...content.querySelectorAll("[data-clm-schedule-week]")].find((button) => button.dataset.clmScheduleWeek === key && !button.disabled);
		const next = target || [...content.querySelectorAll(".clm-schedule-week-bar button")].find((button) => !button.disabled);
		if (next instanceof HTMLElement) next.focus({ preventScroll: true });
	}

	function renderScheduleTab(keepData = false) {
		// A redraw in the section (after a change is saved) keeps the notifications card on top.
		const render = (focusKey = null) => {
			drawSchedule(focusKey);
			placeNotificationOffer();
		};
		const drawSchedule = (focusKey = null) => {
			if (!sectionShown("schedule")) return;
			drawScheduleNodes();
			// On every way out of the drawing, the early ones for an empty week included.
			focusScheduleControl(focusKey);
		};
		const drawScheduleNodes = () => {
			const schedule = state.schedule;
			content.replaceChildren();
			if (!schedule) {
				content.append(element("p", "clm-empty-state", "The schedule isn\u2019t available yet."));
				return;
			}
			const isCached = state.scheduleFromCache === true;
			if (isCached) {
				content.append(offlineBanner(state.scheduleSavedAt, "Changes are paused until you reconnect."));
			}
			const today = schedule.today || localTodayIso();
			const currentWeek = adminWeekStart(today);
			const bounds = adminWeekBounds(schedule);
			let selectedWeek = state.scheduleWeekStart || currentWeek;
			if (bounds && selectedWeek < bounds.first) selectedWeek = bounds.first;
			if (bounds && selectedWeek > bounds.last) selectedWeek = bounds.last;
			if (!state.scheduleAllDates) state.scheduleWeekStart = selectedWeek;

			const editOn = !isCached && mutationsSupported() && state.scheduleEditMode === true;
			const canChangeMeeting = editOn && hasScope("schedule:swap");
			const canChangeService = editOn && hasScope("service-schedule:swap");
			const canChangeSupport = editOn && hasScope("support-roster:swap");
			const canChangeTalk = editOn && hasScope("public-talks:swap") && schedule.canManagePublicTalks === true;
			const anySwap = hasScope("schedule:swap") || hasScope("service-schedule:swap") ||
				hasScope("public-talks:swap") || hasScope("support-roster:swap");

			// Week filter bar (matches Participant Schedule & Android ScheduleWeekFilter).
			const weekBar = element("section", "clm-schedule-week-bar");
			const weekStatus = element("div", "clm-schedule-week-label");
			const makeWeekBtn = (label, ariaLabel, key, onClick, disabled = false) => {
				const btn = element("button", "clm-schedule-week-button", label);
				btn.type = "button";
				if (ariaLabel) btn.setAttribute("aria-label", ariaLabel);
				btn.dataset.clmScheduleWeek = key;
				if (disabled) {
					btn.disabled = true;
					btn.dataset.clmBoundaryDisabled = "1";
				}
				btn.addEventListener("click", () => {
					if (btn.disabled) return;
					onClick();
					render(key);
				});
				return btn;
			};
			if (state.scheduleAllDates) {
				weekStatus.append(element("p", "clm-schedule-week-range", "All loaded dates"));
				weekBar.append(weekStatus, makeWeekBtn("This week", `Show this week: ${adminWeekRangeLabel(currentWeek)}`, "this-week", () => {
					state.scheduleAllDates = false;
					state.scheduleWeekStart = currentWeek;
				}));
			} else {
				const prevWeek = shiftIsoDate(selectedWeek, -7);
				const nextWeek = shiftIsoDate(selectedWeek, 7);
				const prevBtn = makeWeekBtn("\u2039", `Previous week, ${adminWeekRangeLabel(prevWeek)}`, "previous", () => {
					state.scheduleWeekStart = prevWeek;
				}, !bounds || selectedWeek <= bounds.first);
				const nextBtn = makeWeekBtn("\u203A", `Next week, ${adminWeekRangeLabel(nextWeek)}`, "next", () => {
					state.scheduleWeekStart = nextWeek;
				}, !bounds || selectedWeek >= bounds.last);
				weekStatus.append(
					element("p", "clm-schedule-week-range", adminWeekRangeLabel(selectedWeek)),
					element("p", "clm-help", selectedWeek === currentWeek ? "This week" : "Not this week")
				);
				const weekActions = element("div", "clm-schedule-week-actions");
				if (selectedWeek !== currentWeek) {
					weekActions.append(makeWeekBtn("Back to this week", `Back to this week: ${adminWeekRangeLabel(currentWeek)}`, "back", () => {
						state.scheduleWeekStart = currentWeek;
					}));
				}
				weekActions.append(makeWeekBtn("Show all dates", "", "all", () => {
					state.scheduleAllDates = true;
				}));
				weekBar.append(prevBtn, weekStatus, nextBtn, weekActions);
			}
			content.append(weekBar);

			const week = state.scheduleAllDates ? null : selectedWeek;
			const filtered = adminSectionsForWeek(schedule, week);
			if (anySwap && !mutationsSupported()) {
				const note = element("section", "clm-app-card clm-app-card--warning");
				note.append(element("h2", "clm-section-title", "Schedule changes need an update"));
				note.append(element("p", "", MOBILE_ADMIN_UPDATE_MESSAGE));
				content.append(note);
			} else if (anySwap && !isCached) {
				const editCard = element("section", "clm-app-card clm-schedule-edit-bar");
				const row = element("div", "clm-switch-row");
				const toggleLabel = element("label", "clm-switch-label");
				const toggle = document.createElement("input");
				toggle.type = "checkbox";
				toggle.setAttribute("role", "switch");
				toggle.checked = state.scheduleEditMode === true;
				toggle.dataset.clmScheduleEditMode = "1";
				toggle.addEventListener("change", () => {
					state.scheduleEditMode = toggle.checked;
					// The switch drawn again keeps the focus, so VoiceOver says it is on or off.
					render("edit-mode");
				});
				toggleLabel.append(toggle, element("span", "", "Edit mode"));
				row.append(toggleLabel);
				const targetsFn = newerCoreFunction("scheduleHistoryTargets");
				const targets = state.scheduleEditMode && targetsFn
					? targetsFn(schedule, state.scheduleAllDates ? currentWeek : selectedWeek, state.scopes)
					: [];
				if (targets.length > 0) {
					const historyBtn = element("button", "clm-button", "Change history");
					historyBtn.type = "button";
					historyBtn.addEventListener("click", () => openScheduleHistoryChooser(targets, () => render()));
					row.append(historyBtn);
				}
				editCard.append(row);
				editCard.append(element(
					"p",
					"clm-help",
					state.scheduleEditMode
						? "Edit mode is on. Tap Assign or Change on any row to make a swap."
						: "Turn on Edit mode to make last-minute swaps or view change history."
				));
				if (state.scheduleEditMode && showsLockedMonth(filtered, schedule.supportRoles)) {
					editCard.append(element("p", "clm-help", "An archived month is locked until it is restored in WordPress, under View archived months."));
				}
				content.append(editCard);
			}

			if (!isCached && state.scheduleUndo) {
				const undoCard = element("aside", "clm-app-notice clm-schedule-undo-banner");
				undoCard.dataset.clmScheduleUndo = "1";
				undoCard.append(element("span", "", state.scheduleUndo.notice || "Change saved."));
				const undoBtn = element("button", "clm-button", "Undo");
				undoBtn.type = "button";
				undoBtn.addEventListener("click", () => runScheduleUndo(() => render()));
				const dismissBtn = element("button", "clm-button", "Dismiss");
				dismissBtn.type = "button";
				dismissBtn.addEventListener("click", () => {
					state.scheduleUndo = null;
					// The banner is gone: the focus goes to the Edit mode switch just above it.
					render("edit-mode");
				});
				undoCard.append(undoBtn, dismissBtn);
				content.append(undoCard);
			}

			const drafts = draftBars(scheduleDraftsFor(schedule, week), today, { online: !isCached && mutationsSupported(), refresh: showScheduleAgain });
			if (drafts) content.append(drafts);

			if (!isCached && Array.isArray(schedule.publisherNotices) && schedule.publisherNotices.length > 0) {
				const noticesCard = element("section", "clm-app-card clm-app-card--warning");
				noticesCard.dataset.clmPublisherNotices = "1";
				noticesCard.append(element("h2", "clm-section-title", "Notices from publishers"));
				for (const notice of schedule.publisherNotices) {
					const item = element("div", "clm-schedule-notice-item");
					item.append(
						element("p", "clm-assignment-title", `${notice.participantName} — ${notice.part || notice.role}`),
						element("p", "clm-help", `${friendlyDate(notice.date)} \u2022 ${notice.reason || "No reason given"}`)
					);
					const handledBtn = element("button", "clm-button", "Mark handled");
					handledBtn.type = "button";
					handledBtn.addEventListener("click", () => handlePublisherNotice(notice.id, () => render()));
					item.append(handledBtn);
					noticesCard.append(item);
				}
				content.append(noticesCard);
			}

			// Special event banners come first; the empty-state text still shows
			// when the week has no meetings or duties of its own.
			const bannersFn = newerCoreFunction("specialEventsWeekBanners");
			if (bannersFn && filtered.specialEvents.length > 0) {
				content.append(...bannersFn(document, filtered.specialEvents));
			}
			const unpublishedAllDates = week === null && schedule.drafts === null && schedule.unpublishedMonths !== null
				? newerCoreFunction("unpublishedScheduleMonths")?.(schedule, null) ?? null
				: null;
			const serviceHidden = new Set(unpublishedAllDates?.service ?? []);
			const ownerMonth = newerCoreFunction("scheduleOwnerMonth");
			const visibleService = serviceHidden.size > 0 && ownerMonth
				? filtered.serviceAssignments.filter((assignment) => !serviceHidden.has(ownerMonth(assignment.date, assignment.kind)))
				: filtered.serviceAssignments;
			if (schedule.weeks.length === 0 && schedule.serviceAssignments.length === 0 && schedule.publicTalks.length === 0 && schedule.weekends.length === 0) {
				content.append(notPublishedLine(schedule, week, filtered) ?? element("p", "clm-empty-state", "No schedules have been added for these dates."));
				return;
			}
			if (filtered.weeks.length === 0 && visibleService.length === 0 && filtered.publicTalks.length === 0 && filtered.weekends.length === 0) {
				content.append(notPublishedLine(schedule, week, filtered) ?? element("p", "clm-empty-state", week === null
					? "No schedules have been added for these dates."
					: "No schedule items for this week."));
				return;
			}
			const noticeTargets = !isCached ? scheduleNoticeTargetsSet(schedule) : new Set();
			const meetingLabels = { midweek: schedule.midweekMeetingLabel, weekend: schedule.weekendMeetingLabel };
			for (const week of filtered.weeks) {
				content.append(renderWeekCard(week, canChangeMeeting, canChangeSupport, meetingLabels, schedule.supportRoles, noticeTargets));
			}
			const { byTalk, alone } = newerCoreFunction("weekendsByTalk")?.(filtered.weekends, filtered.publicTalks) ?? { byTalk: new Map(), alone: [] };
			const weekendCards = [
				...alone.map((weekend) => [weekend.date, renderWeekendCard(weekend, filtered.publicTalks, canChangeTalk, schedule, noticeTargets)]),
				...filtered.publicTalks.map((talk) => [talk.date, renderPublicTalkCard(talk, canChangeTalk, schedule.today, !isCached, noticeTargets, byTalk.get(talk.id) ?? null, filtered.weekends)]),
			].sort(([left], [right]) => left.localeCompare(right));
			content.append(...weekendCards.map(([, card]) => card));
			for (const service of visibleService) {
				content.append(renderServiceCard(service, canChangeService, noticeTargets));
			}
			const notPublished = notPublishedLine(schedule, week, filtered);
			if (notPublished) content.append(notPublished);
		};
		if (keepData && state.schedule) {
			render();
			return Promise.resolve();
		}
		setLocalBusy(true);
		sectionMessage("schedule", "Loading schedule…", "info", false, { passive: true });
		return reloadSchedule().then(
			() => {
				render();
				renderStatus();
				sectionMessage("schedule", "Schedule updated.", "success", false, { passive: true });
			},
			async (error) => {
				if (offline && offline.shouldFallbackToOffline(error)) {
					if (await useSavedSchedule()) {
						render();
						renderStatus();
						if (state.scheduleFromCache) sectionMessage("schedule", "Showing saved schedule while offline.", "warning");
						else sectionMessage("schedule", "Schedule updated.", "success", false, { passive: true });
						return;
					}
				}
				state.schedule = null;
				state.scheduleFromCache = false;
				state.scheduleSavedAt = null;
				if (sectionShown("schedule")) content.replaceChildren();
				if (error?.status === 401) {
					await offline?.clearAll().catch(() => {});
				}
				if (isScopeError(error)) return handleScopeError(error);
				sectionMessage("schedule", error instanceof Error ? error.message : "The schedule could not be loaded.", "error", true);
			}
		).finally(() => setLocalBusy(false));
	}

	function renderWeekCard(week, canChangeMeeting, canChangeSupport, meetingLabels, supportRoles, noticeTargets = new Set()) {
		const card = element("section", "clm-app-card");
		card.append(element("h2", "clm-section-title", friendlyDate(week.meetingDate)));
		if (week.midweekCancelled) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", week.cancelled ? "Midweek and weekend meetings cancelled" : "Midweek meeting cancelled"));
		} else if (week.rescheduled && week.nominalMeetingDate !== week.meetingDate) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--review", `Meeting moved from ${friendlyDate(week.nominalMeetingDate)}.`));
		}
		if (week.weekendCancelled) card.dataset.clmScheduleCancelledWeekend = week.weekendDate;
		if (week.weekendCancelled && !week.cancelled) {
			card.append(element("p", "clm-assignment-status", "No weekend meeting this week."));
		}
		if (week.circuitVisit) {
			card.append(element("p", "clm-assignment-status", "Circuit overseer visit this week."));
		}
		if (canChangeMeeting) {
			const reason = actionReasonNode(week.actionReasonCode, week.actionReason, week.scheduleMonth);
			if (reason) card.append(reason);
		}
		// A cancelled meeting's programme only matters while somebody is still assigned in it.
		const listed = !week.midweekCancelled || week.parts.some((part) => part.assignmentSlots.some((slot) => slot.assignment));
		const notSent = namesNotSent(state.schedule, "midweek", week.scheduleMonth);
		// With no name in it at all, that is said once and the programme follows without its rows of roles.
		const namesToCome = notSent && !week.midweekCancelled && week.parts.length > 0
			&& !week.parts.some((part) => part.assignmentSlots.some((slot) => slot.assignment));
		if (namesToCome) card.append(element("p", "clm-schedule-unpublished", "Names not published yet"));
		if (listed && week.bibleReading) card.append(element("p", "", `Bible reading: ${week.bibleReading}`));
		if (listed && week.parts.length === 0) {
			card.append(element("p", "clm-empty-state", "The programme has not been added yet."));
		}
		for (const part of listed ? week.parts : []) {
			const block = element("div", "");
			block.append(element("p", "clm-assignment-category", wireLabel(part.section)));
			block.append(element("h3", "clm-assignment-title", part.title));
			const details = [];
			if (part.duration !== null) details.push(`${part.duration} min`);
			if (part.songNumber !== null) details.push(`Song ${part.songNumber}`);
			if (part.startTimeOverride) details.push(`Starts at ${part.startTimeOverride}`);
			if (details.length > 0) block.append(element("p", "clm-help", details.join(" \u2022 ")));
			if (part.circuitVisitRole === "serviceTalk") {
				block.append(element("p", "", `Circuit overseer: ${part.externalSpeakerName || "Name TBD"}`));
				block.append(element("p", "clm-help", "This visiting speaker is set in WordPress and cannot be changed from this app."));
			} else {
				for (const slot of namesToCome ? [] : part.assignmentSlots) {
					const row = element("div", "");
					if (slot.assignment) row.dataset.clmScheduleAnchor = `meeting:${slot.assignment.id}`;
					const slotLabel = meetingSlotLabel(part, slot);
					row.append(element("p", "clm-assignment-category", slotLabel));
					row.append(slot.assignment
						? draftLine(`Currently assigned: ${slot.assignment.displayName}`, slot.assignment.draft)
						: element("p", "", notSent ? NOT_PUBLISHED_YET : "No one is assigned"));
					if (rowHasPublisherNotice(noticeTargets, row.dataset.clmScheduleAnchor)) {
						row.append(element("p", "clm-assignment-status clm-assignment-status--review", "Can\u2019t do this part"));
					}
					decorateOwnScheduleRow(row, slot.assignment?.participantId ?? null);
					const action = meetingSlotAction(slot, canChangeMeeting);
					if (action !== "none") {
						const button = element("button", "", slotActionLabel(slotLabel, action));
						button.type = "button";
						button.addEventListener("click", () => startScheduleSwap(part, slot));
						row.append(button);
					} else if (canChangeMeeting && !slot.canChange) {
						const reason = slot.actionReasonCode === week.actionReasonCode && slot.actionReason === week.actionReason
							? null
							: actionReasonText(slot.actionReasonCode, slot.actionReason);
						if (reason) row.append(element("p", "clm-help", reason));
					}
					block.append(row);
				}
			}
			card.append(block);
		}
		appendSupportTeam(card, week, canChangeSupport, meetingLabels, supportRoles, noticeTargets);
		if (week.supportCopy) appendSupportCopy(card, week.supportCopy, friendlyDate(week.meetingDate));
		if (Array.isArray(week.studentSlips) && week.studentSlips.length > 0) {
			appendStudentSlips(card, week.studentSlips, friendlyDate(week.meetingDate));
		}
		return card;
	}

	/**
	 * The week's support team, once: the same people serve at both of its meetings,
	 * so each role is one row, and a role for one meeting says which ("Thursday
	 * meeting only", as the away dates say it). Each meeting's duty keeps its own
	 * id, as the Overview names it, and the row carries one for each meeting the
	 * role serves at, so either opens the schedule at it. An editor who can still
	 * give a role to someone also sees each enabled role nobody holds, so it can
	 * be filled; that row has no id, and no Overview item names it.
	 */
	function appendSupportTeam(card, week, canChangeSupport, meetingLabels, supportRoles, noticeTargets = new Set()) {
		const policy = week.supportPolicy;
		// Only an editor of an open support week sees the roles nobody holds. A
		// cancelled week, an archived support month, or a device that cannot
		// change support keeps the held rows alone.
		// A role whose only meeting is cancelled can take nobody: it shows only while somebody holds it.
		const held = supportHeldMeetings(week);
		const roleOpen = (row) => supportRoleMeetings(row.meetingScope).some((meeting) => held.includes(meeting));
		const rows = supportTeamSlots(week, supportRoles, canChangeSupport && policy.canEdit)
			.filter((row) => row.participantId !== "" || roleOpen(row));
		// WordPress sends the names that are published, and no place for the others.
		const notSent = namesNotSent(state.schedule, "support", week.scheduleMonth) && held.length > 0;
		if (rows.length === 0) {
			// Without this an editor would see nothing where the empty roles of an open month are.
			if (canChangeSupport && ARCHIVED_MONTH_CODES.has(policy.actionReasonCode) && hasSupportRoleToFill(week, supportRoles)) {
				card.append(element("h3", "clm-section-title", "Support team"), actionReasonNode(policy.actionReasonCode, policy.actionReason, week.scheduleMonth));
				return;
			}
			if (notSent && newerCoreFunction("unpublishedScheduleKinds")(state.schedule, week.nominalMeetingDate).includes("support")) {
				card.append(element("h3", "clm-section-title", "Support team"), element("p", "clm-schedule-unpublished", NOT_PUBLISHED_YET));
			}
			return;
		}
		card.append(element("h3", "clm-section-title", "Support team"));
		// The card is dated by its midweek meeting; the team serves at both, as the copied message
		// says. In the order they come (ISO dates sort as text), as the Android app gives them.
		const dates = supportTeamDates(week).map(friendlyDate);
		card.append(element("p", "clm-help", `${dates.length === 1 ? "Meeting date" : "Meeting dates"}: ${dates.join(" and ")}`));
		if (held.length < 2) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", supportCancelledText(week)));
		}
		// The support roster's own rules, not the meeting programme's: support can be open while the
		// schedule month is archived, and a cancelled week's roles can still be cleared.
		if (canChangeSupport) {
			const reason = actionReasonNode(policy.actionReasonCode, policy.actionReason, week.scheduleMonth);
			if (reason) card.append(reason);
		}
		for (const row of rows) {
			const meetings = supportRoleMeetings(row.meetingScope);
			const taken = row.participantId !== "";
			const line = element("div", "");
			// A placeholder for a role nobody holds has no assignment id to open at.
			if (row.id !== "") {
				line.dataset.clmScheduleAnchor = meetings.map((meeting) => `support:${row.id}:${meeting}`).join(" ");
			}
			line.append(draftLine(`${row.roleLabel}: ${row.displayName}`, row.draft));
			decorateOwnScheduleRow(line, row.participantId || null);
			if (rowHasPublisherNotice(noticeTargets, line.dataset.clmScheduleAnchor)) {
				line.append(element("p", "clm-assignment-status clm-assignment-status--review", "Can\u2019t do this part"));
			}
			if (meetings.length === 1) {
				line.append(element("p", "clm-help", `${meetingLabels[meetings[0]]} only`));
			}
			// Fill or change a role while it can take a new name. Where nobody new can be
			// given it (a cancelled week, or a role disabled in settings), only clear it.
			let action = "none";
			if (canChangeSupport) {
				const canChoose = policy.canEdit && row.roleEnabled && roleOpen(row);
				if (canChoose) action = taken ? "change" : "assign";
				else if (policy.canClear && taken) action = "clear";
			}
			if (action !== "none") {
				const verb = action === "assign" ? "Assign" : action === "clear" ? "Clear" : "Change";
				const role = row.roleLabel.toLowerCase();
				const button = element("button", action === "clear" ? "clm-app-button--danger" : "", `${verb} ${role}`);
				button.type = "button";
				button.setAttribute("aria-label", `${verb} ${role} for the week of ${friendlyDate(week.meetingDate)}`);
				button.addEventListener("click", () => startSupportSwap(week, row, { clear: action === "clear" }));
				line.append(button);
			}
			card.append(line);
		}
		if (notSent) card.append(element("p", "clm-schedule-unpublished", "The rest is not published yet"));
	}

	/** Copy plain text to the clipboard via navigator.clipboard.writeText; returns false if unavailable or rejected. */
	async function copyText(text) {
		try {
			if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
				await navigator.clipboard.writeText(text);
				return true;
			}
		} catch {
			return false;
		}
		return false;
	}

	/**
	 * The WordPress weekly support message, copied one section at a time
	 * (Security, Microphones & Sound, ...) or all together.
	 */
	function appendSupportCopy(card, copy, dateLabel) {
		card.append(element("h3", "clm-section-title", "Copy support team message"));
		if (!copy.complete) {
			card.append(element("p", "clm-help", "Some roles are UNASSIGNED. They are marked in the copied text."));
		}
		const copyButton = (text, context, label, message) => {
			const button = element("button", "", text);
			button.type = "button";
			button.setAttribute("aria-label", adminAccessibleLabel(text, context));
			button.addEventListener("click", async () => {
				const copied = await copyText(message);
				showCopyResult(copied, label);
			});
			card.append(button);
		};
		for (const section of copy.sections) {
			copyButton(`Copy ${section.label}`, `week of ${dateLabel}`, section.label, section.message);
		}
		if (copy.sections.length > 1) {
			copyButton("Copy all sections", `support team for the week of ${dateLabel}`, "support team", copy.message);
		}
	}

	/**
	 * Server-formatted S-89 student assignment slips for this week, with
	 * plain-text copy and single-page PDF share actions for authorized overseers.
	 */
	function appendStudentSlips(card, slips, dateLabel) {
		card.append(element("h3", "clm-section-title", "Student assignment slips (S-89)"));
		card.append(element(
			"p",
			"clm-help",
			"Copy or share an individual S-89 slip only through an approved private congregation channel. Data copied or shared leaves WordPress hosting safeguards.",
		));
		for (const slip of slips) {
			const row = element("div", "clm-student-slip-row");
			const roomSuffix = slip.classroom !== "main" && slip.classroomLabel ? ` \u2014 ${slip.classroomLabel}` : "";
			const heading = `${slip.partNumber > 0 ? `Part ${slip.partNumber}: ` : ""}${slip.title || "Student assignment"}${roomSuffix}`;
			row.append(element("p", "clm-assignment-category", heading));
			row.append(element("p", "", slip.studentName || "________"));

			const status = element("p", "clm-help");
			status.setAttribute("role", "status");

			const slipContext = `S-89 for ${heading}, week of ${dateLabel}`;

			const copyBtn = element("button", "", "Copy slip");
			copyBtn.type = "button";
			copyBtn.setAttribute("aria-label", adminAccessibleLabel("Copy slip", slipContext));
			copyBtn.addEventListener("click", async () => {
				const copied = await copyText(slip.message);
				showCopyResult(copied, heading);
			});

			const shareBtn = element("button", "", "Share PDF");
			shareBtn.type = "button";
			shareBtn.setAttribute("aria-label", adminAccessibleLabel("Share PDF", slipContext));
			const pdfShare = createAdminPdfShareController({
				button: shareBtn,
				status,
				defaultLabel: "Share PDF",
				accessibleContext: slipContext,
				preparingText: "Preparing S-89 PDF\u2026",
				downloadedText: "S-89 PDF downloaded. Share only through an approved private channel.",
				getGeneration: () => state.scheduleGeneration ?? 0,
			});
			shareBtn.addEventListener("click", () => {
				pdfShare.share({
					fetchPdf: () => client.requestPdf("schedule/slip-pdf", {
						query: {
							month: String(slip.month),
							year: String(slip.year),
							weekId: slip.weekId,
							partId: slip.partId,
							classroom: slip.classroom,
							...(slip.fingerprint ? { fingerprint: slip.fingerprint } : {}),
						},
					}),
					resolveFilename: (result) => (
						/^S-89_\d{4}_\d{2}(?:_\d{2})?_part(?:_\d+)?(?:_aux_[12])?\.pdf$/.test(result.filename)
							? result.filename
							: `S-89_${slip.partNumber || "slip"}.pdf`
					),
					onError: (error, { stale }) => {
						if (stale) return;
						message(error instanceof Error ? error.message : "The S-89 PDF could not be prepared.", "error", true);
					},
				}).catch(() => {});
			});

			row.append(copyBtn, shareBtn, status);
			card.append(row);
		}
		if (slips.length > 1) {
			const copyAllBtn = element("button", "", "Copy all slips");
			copyAllBtn.type = "button";
			copyAllBtn.setAttribute("aria-label", adminAccessibleLabel("Copy all slips", `S-89 for week of ${dateLabel}`));
			copyAllBtn.addEventListener("click", async () => {
				const combined = slips.map((slip) => slip.message).join("\n\n---\n\n");
				const copied = await copyText(combined);
				showCopyResult(copied, "S-89 student slips");
			});
			card.append(copyAllBtn);
		}
	}

	function showCopyResult(copied, label) {
		message(
			copied ? `Copied the ${label} message.` : `Could not copy the ${label} message. Copy it by hand instead.`,
			copied ? "info" : "error",
		);
	}

	/**
	 * Who conducts the Watchtower study, with Change for whoever manages the talks; nothing when the
	 * congregation has no conductors. "Conductor needed", and why, only comes to that device.
	 */
	function conductorRows(weekend, canChangeTalk, today, noticeTargets) {
		const conductor = weekend?.conductor;
		if (!conductor || (!conductor.name && !conductor.needed)) return [];
		const row = element("div", "");
		row.dataset.clmScheduleAnchor = `talk:${weekend.date}:watchtower_conductor`;
		row.append(element("p", "clm-assignment-category", "Watchtower conductor"));
		if (conductor.needed) {
			row.append(element("p", "clm-assignment-status clm-assignment-status--review", "Conductor needed"));
			if (conductor.reason) row.append(element("p", "clm-help", conductor.reason));
		} else {
			row.append(draftLine(conductor.name, conductor.draft === true));
		}
		if (rowHasPublisherNotice(noticeTargets, row.dataset.clmScheduleAnchor)) {
			row.append(element("p", "clm-assignment-status clm-assignment-status--review", "Can\u2019t do this part"));
		}
		decorateOwnScheduleRow(row, conductor.participantId);
		if (canChangeTalk && conductor.version && (!today || weekend.date >= today)) {
			const button = element("button", "", conductor.needed ? "Choose Watchtower conductor" : "Change Watchtower conductor");
			button.type = "button";
			button.addEventListener("click", () => startConductorSwap(weekend));
			row.append(button);
		}
		return [row];
	}

	/** One line of the circuit overseer's weekend programme. */
	function visitRow(label, text) {
		const row = element("div", "");
		row.append(element("p", "clm-assignment-category", label), element("p", "", text));
		return row;
	}

	/** A weekend with no talk that is held: the circuit overseer's programme, or only who conducts the Watchtower study. */
	function renderWeekendCard(weekend, talks, canChangeTalk, schedule, noticeTargets) {
		const card = element("section", "clm-app-card");
		card.append(element("h2", "clm-section-title", friendlyDate(weekend.date)), element("p", "clm-assignment-category", schedule.weekendMeetingLabel));
		const visit = weekend.circuitVisit;
		const words = visit ? newerCoreFunction("visitWeekendWords")(visit) : null;
		if (words) {
			card.append(
				element("p", "clm-assignment-status", "Circuit overseer visit this week."),
				element("h3", "clm-assignment-title", words.publicTalk),
				visitRow("Speaker", words.speaker)
			);
			// While another talk is still planned that day, its chairman and reader are on its own card.
			if (canChangeTalk && (!schedule.today || weekend.date >= schedule.today) && !talks.some((talk) => talk.date === weekend.date && talk.status !== "cancelled")) {
				const row = visitRow("Chairman", "Not assigned");
				row.dataset.clmScheduleAnchor = `talk:${weekend.date}:chairman`;
				const button = element("button", "", "Choose chairman and reader");
				button.type = "button";
				button.addEventListener("click", () => startVisitWeekendTalk(weekend).catch(() => {}));
				row.append(button);
				card.append(row);
			}
			card.append(visitRow("Watchtower study", words.study));
		}
		card.append(...conductorRows(weekend, canChangeTalk, schedule.today, noticeTargets));
		if (words) card.append(visitRow("Concluding talk", words.concludingTalk), visitRow("Closing song", words.closingSong));
		return card;
	}

	/** What to do with a talk on the weekend of a visit; ownTalk: the circuit overseer's own is planned as well. */
	function moveTalkHint(talk, ownTalk) {
		const move = "The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it";
		if (ownTalk) return `${move}.`;
		// A talk typed by hand may have him under another name.
		return `${move}, so choose them again for the visit weekend.${talk.isLocal ? "" : " If it is the circuit overseer\u2019s own talk, change its speaker to \u201cCircuit overseer\u201d instead."}`;
	}

	/**
	 * weekend is what the meeting has besides this talk, null when the talk is not held; weekends are
	 * all there are. A livestream from the branch office has two prayers, and nothing else of a talk.
	 */
	function renderPublicTalkCard(talk, canChangeTalk, today, online = false, noticeTargets = new Set(), weekend = null, weekends = []) {
		const { livestream } = talk;
		const visitWords = weekend?.circuitVisit ? newerCoreFunction("visitWeekendWords")(weekend.circuitVisit) : null;
		const cancelled = talk.status === "cancelled";
		const card = element("section", "clm-app-card");
		card.append(element("h2", "clm-section-title", friendlyDate(talk.date)));
		if (cancelled) card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", `${livestream ? "Branch programme" : "Public talk"} cancelled`));
		else if (talk.weekendCancelled) card.append(element("p", "clm-assignment-status clm-assignment-status--cancelled", "Weekend meeting cancelled"));
		else if (talk.displacedByVisit) {
			card.append(
				element("p", "clm-assignment-status clm-assignment-status--review", "Circuit Overseer visit: move this talk"),
				element("p", "clm-help", moveTalkHint(talk, Boolean(weekends?.find((entry) => entry.date === talk.date)?.circuitVisit?.talkId)))
			);
		} else if (visitWords) card.append(element("p", "clm-assignment-status", "Circuit overseer visit this week."));
		if (livestream) card.append(element("p", "clm-assignment-category", "Branch programme"));
		// The title and his name from Special events come first, as publishers and the PDF have them.
		const title = visitWords && !talk.displacedByVisit ? visitWords.publicTalk : talk.title || "Public talk";
		const heading = `${talk.talkNumber !== null ? `Talk ${talk.talkNumber} \u2014 ` : ""}${title}`;
		// That the circuit overseer speaks, everybody sees from the event.
		const hisTalk = visitWords !== null && !talk.displacedByVisit;
		const notSent = (role) => !(hisTalk && role === "speaker") && talkRoleNotSent(state.schedule, talk, role);
		const waits = (role) => state.schedule.drafts !== null && !(hisTalk && role === "speaker") && talk.draftRoles.includes(TALK_DRAFT_ROLES[role]);
		// While the talk itself waits, its number, title and song are not sent either.
		if (!(notSent("speaker") && talk.draftRoles.includes("speaker"))) {
			const titleLine = element("h3", "clm-assignment-title", heading);
			// With no speaker yet, what waits is the talk that was chosen.
			if (waits("speaker") && !talk.speakerName && (talk.title || talk.talkNumber !== null)) titleLine.append(" ", draftBadge());
			card.append(titleLine);
		}
		if (talk.songNumber !== null) card.append(element("p", "clm-help", `Song ${talk.songNumber}`));
		const actionsAvailable = canChangeTalk && talk.actionStateValid && !cancelled;
		const duties = livestream ? [
			{ role: "opening_prayer", label: "Opening prayer", name: "opening prayer", holderId: livestream.openingPrayerParticipantId, holderName: livestream.openingPrayerName, clearable: false, enabled: true },
			{ role: "closing_prayer", label: "Closing prayer", name: "closing prayer", holderId: livestream.closingPrayerParticipantId, holderName: livestream.closingPrayerName, clearable: false, enabled: true },
		] : [
			{ role: "speaker", label: "Speaker", name: "speaker", holderId: talk.speakerParticipantId, holderName: weekend?.circuitVisit?.overseerName ?? talk.speakerName, clearable: false, enabled: talk.isLocal },
			{ role: "chairman", label: "Chairman", name: "chairman", holderId: talk.chairmanParticipantId, holderName: talk.chairmanName, clearable: false, enabled: true },
			{ role: "watchtower_reader", label: "Watchtower reader", name: "Watchtower reader", holderId: talk.watchtowerReaderParticipantId, holderName: talk.watchtowerReaderName, clearable: false, enabled: true },
		];
		for (const duty of duties) {
			if (duty.role === "watchtower_reader") {
				if (visitWords) card.append(visitRow("Watchtower study", visitWords.study));
				card.append(...conductorRows(weekend, canChangeTalk, today, noticeTargets));
				// The study of a visit week is usually held without a reader.
				if (visitWords && !duty.holderName && !(actionsAvailable && duty.enabled)) continue;
			}
			const row = element("div", "");
			row.dataset.clmScheduleAnchor = `talk:${talk.id}:${duty.role}`;
			row.append(element("p", "clm-assignment-category", duty.label));
			row.append(draftLine(duty.holderName || (notSent(duty.role) ? NOT_PUBLISHED_YET : "Not assigned"), Boolean(duty.holderName) && waits(duty.role)));
			if (rowHasPublisherNotice(noticeTargets, row.dataset.clmScheduleAnchor)) {
				row.append(element("p", "clm-assignment-status clm-assignment-status--review", "Can\u2019t do this part"));
			}
			decorateOwnScheduleRow(row, duty.holderId ?? null);
			if (actionsAvailable && duty.enabled) {
				const button = element("button", "", duty.holderId ? `Change ${duty.name}` : `Assign ${duty.name}`);
				button.type = "button";
				button.addEventListener("click", () => startPublicTalkSwap(talk, duty.role));
				row.append(button);
			}
			card.append(row);
		}
		if (visitWords) card.append(visitRow("Concluding talk", visitWords.concludingTalk), visitRow("Closing song", visitWords.closingSong));
		if (canChangeTalk && !talk.actionStateValid) {
			card.append(element("p", "clm-help", "Refresh the schedule before changing these assignments."));
		}
		// The hospitality host's row, which that person's own Overview card opens at.
		const hosting = element("div", "");
		hosting.dataset.clmScheduleAnchor = `talk:${talk.id}:hospitality_host`;
		const talkHospitality = talk.hospitality;
		const visiting = !talk.isLocal && !cancelled;
		// Who offered hospitality, on a device that manages public talks. Any other learns only that its own person did.
		const hospitality = talkHospitalityLine(talk, today)
			|| (visiting && !talk.weekendCancelled && talkHospitality?.mine ? "You are providing hospitality. Thank you!" : null);
		if (hospitality) hosting.append(draftLine(hospitality, Boolean(talk.hostName) && waits("hospitality_host"), "clm-help"));
		if (online && hasScope("assignments:self") && visiting && (!today || talk.date >= today) && talkHospitality) {
			if (talkHospitality.mine) {
				const withdraw = element("button", "clm-button", "Withdraw my offer");
				withdraw.type = "button";
				withdraw.addEventListener("click", () => promptAdminTalkHospitality(talk, false, today));
				hosting.append(withdraw);
			} else if (talkHospitality.canOffer && !talkHospitality.arranged) {
				const offerBtn = element("button", "clm-button", "Provide hospitality");
				offerBtn.type = "button";
				offerBtn.addEventListener("click", () => promptAdminTalkHospitality(talk, true, today));
				hosting.append(offerBtn);
			}
		}
		if (hosting.childElementCount > 0) card.append(hosting);
		return card;
	}

	function renderServiceCard(assignment, canChangeService, noticeTargets = new Set()) {
		const card = element("section", "clm-app-card");
		card.dataset.clmScheduleAnchor = `service:${assignment.id}`;
		card.append(element("p", "clm-assignment-category", friendlyDate(assignment.date)));
		card.append(element("h3", "clm-assignment-title", assignment.kindLabel));
		const ownerMonth = newerCoreFunction("scheduleOwnerMonth")?.(assignment.date, assignment.kind);
		const assignedTo = (assignment.kind === "cart_group" ? assignment.groupLabel : assignment.participantName)
			|| (namesNotSent(state.schedule, "service", ownerMonth) ? NOT_PUBLISHED_YET : assignment.kind === "cart_group" ? "" : "Not assigned");
		const assignedLine = draftLine(`${assignment.kind === "cart_group" ? "Group" : "Assigned to"}: ${assignedTo}`, assignment.draft);
		card.append(assignedLine);
		if (rowHasPublisherNotice(noticeTargets, card.dataset.clmScheduleAnchor)) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--review", "Can\u2019t do this part"));
		}
		decorateOwnScheduleRow(card, assignment.participantId ?? null, assignedLine);
		if (assignment.needsReview) {
			card.append(element("p", "clm-assignment-status clm-assignment-status--review", "This assignment needs review in WordPress."));
		}
		let action = "none";
		if (canChangeService) {
			if (assignment.canEdit) action = "change";
			else if (assignment.canClear) action = "clear";
		}
		if (action !== "none") {
			const label = action === "clear"
				? "Clear service assignment"
				: (assignment.kind !== "cart_group" && assignment.participantId === null ? "Assign someone" : "Change service assignment");
			const button = element("button", "", label);
			button.type = "button";
			button.addEventListener("click", () => startServiceSwap(assignment));
			card.append(button);
			const reason = actionReasonText(assignment.actionReasonCode, assignment.actionReason);
			if (reason) card.append(element("p", "clm-help", reason));
		} else if (canChangeService && ARCHIVED_MONTH_CODES.has(assignment.actionReasonCode)) {
			// A week can have several of these cards, so this is short: how to restore a month stands once, under the
			// Edit mode switch. The month is named, as a duty early in January can belong to December's schedule.
			card.append(element("p", "clm-help", `Locked: ${ownerMonth ? monthAndYear(ownerMonth) : "this month"} is archived on the Service Schedule page.`));
		}
		return card;
	}

	/* ---------------- Requests from publishers ------------------------ */

	function requestDueLabel(date, today) {
		if (!today) return "";
		if (date === today) return "Today";
		const tomorrow = shiftIsoDate(today, 1);
		if (date === tomorrow) return "Tomorrow";
		const a = new Date(`${today}T12:00:00Z`).getTime();
		const b = new Date(`${date}T12:00:00Z`).getTime();
		const diffDays = Math.round((b - a) / 86_400_000);
		if (diffDays > 1 && diffDays <= 14) return `In ${diffDays} days`;
		return "";
	}

	/* Applications for auxiliary pioneer service (since plugin 0.1.240; contract: contracts/
	 * fixtures/mobile-auxiliary-pioneer-v1.json). The Coordinator, the Secretary and the Service
	 * Overseer answer them under Requests, above the notices, with Approve or Not approved
	 * after a confirm step. WordPress checks the account on every request. */

	function isAuxiliaryPioneerForbidden(error) {
		return error?.status === 403 && String(error?.code || "").replace(/^clm_/, "") === "auxiliary_pioneer_forbidden";
	}

	/** WordPress's and both apps' words for an approver's own application: another approver answers it. */
	const AUXILIARY_OWN_APPLICATION = "Another approver must answer your own application.";

	/** The applicant is the publisher linked to this account: nothing about the account or device changed. */
	function isAuxiliaryOwnApplication(error) {
		return error?.status === 403 && String(error?.code || "").replace(/^clm_/, "") === "auxiliary_pioneer_own_application";
	}

	/** Whether Requests has an applications part to draw: the list, or why there is none. */
	function auxiliaryApplicationsShown() {
		return state.auxiliaryApplications !== null || state.auxiliaryApplicationsNote !== "";
	}

	function forgetAuxiliaryApplications() {
		state.auxiliaryApplications = null;
		state.auxiliaryApplicationsNote = "";
		state.auxiliaryGeneration += 1;
		return Promise.resolve(false);
	}

	function storeAuxiliaryApplications(lists) {
		state.auxiliaryApplications = lists;
		state.auxiliaryApplicationsNote = "";
		takeRequestCount("auxiliaryOpenCount", lists.open.length);
	}

	/** WordPress no longer lets this account answer: Requests goes unless this device handles notices too. */
	function endAuxiliaryDeciding(error) {
		state.auxiliaryPioneerRefused = true;
		state.auxiliaryApplications = null;
		state.auxiliaryOpenCount = null;
		state.auxiliaryApplicationsNote = error instanceof Error && error.message
			? error.message
			: "Only the Coordinator, Secretary or Service Overseer can answer auxiliary pioneer applications.";
		computeTabs();
		renderNav();
	}

	/**
	 * GET auxiliary-pioneer/applications into the state. Never throws: what went wrong is
	 * said in the applications part of Requests. True when the list was loaded.
	 */
	async function loadAuxiliaryApplications() {
		const parse = newerCoreFunction("parseAuxiliaryPioneerApplications");
		if (!parse) {
			state.auxiliaryApplications = null;
			state.auxiliaryApplicationsNote = "Auxiliary pioneer applications are still updating. Refresh the page and try again.";
			return false;
		}
		state.auxiliaryGeneration += 1;
		const generation = state.auxiliaryGeneration;
		try {
			const raw = await client.request("GET", "auxiliary-pioneer/applications", { timeoutMs: READ_TIMEOUT_MS });
			if (generation !== state.auxiliaryGeneration) return false;
			storeAuxiliaryApplications(parse(raw));
			return true;
		} catch (error) {
			if (generation !== state.auxiliaryGeneration) return false;
			if (isAuxiliaryPioneerForbidden(error)) {
				endAuxiliaryDeciding(error);
				return false;
			}
			state.auxiliaryApplications = null;
			state.auxiliaryApplicationsNote = error?.status === 404
				? "Update the WordPress plugin to see auxiliary pioneer applications in this web app."
				: (error instanceof Error && error.message ? error.message : "The applications could not be loaded.");
			return false;
		}
	}

	/** One was sent, taken back or answered here, or may have been: how many wait is not known until the schedule is read. */
	function applicationsChanged() {
		if (!state.mounted || !canDecideAuxiliaryPioneer()) return;
		takeRequestCount("auxiliaryOpenCount", null);
		readAgainAfterChange("applications");
	}

	/** The same after an application was answered, here or elsewhere: how many wait is not known until it is read. */
	async function reloadAnsweredApplications() {
		takeRequestCount("auxiliaryOpenCount", null);
		// The schedule brings the number as well, when More or the Overview opens.
		if (!(await loadAuxiliaryApplications())) readAgainAfterChange("applications");
	}

	function auxiliaryMonthLabel(application) {
		return `${SELF_REPORT_MONTHS[application.month] || ""} ${application.year}`;
	}

	/** Approve or Not approved, after the confirm step. */
	async function answerAuxiliaryApplication(application, approve) {
		const path = `auxiliary-pioneer/applications/${encodeURIComponent(application.id)}/${approve ? "approve" : "decline"}`;
		if (!(await scopeAllowsWrite(path))) return;
		const parse = newerCoreFunction("parseAuxiliaryPioneerApplications");
		const redraw = () => {
			if (sectionShown("requests")) drawRequests(state.publisherRequests ? state.requestsFeed : null);
		};
		let raw;
		try {
			raw = await client.request("POST", path, { body: {} });
		} catch (error) {
			if (isAuxiliaryPioneerForbidden(error)) {
				closeDialog();
				endAuxiliaryDeciding(error);
				redraw();
				message(state.auxiliaryApplicationsNote, "error", true);
				return;
			}
			if (isAuxiliaryOwnApplication(error)) {
				// Their own application (linked to this account meanwhile, or an older list): the
				// list is read again, so it says so in place of the buttons. Not a change of scopes.
				closeDialog();
				await loadAuxiliaryApplications();
				redraw();
				message(error instanceof Error && error.message ? error.message : AUXILIARY_OWN_APPLICATION, "error", true);
				return;
			}
			if (isScopeError(error)) {
				closeDialog();
				await handleScopeError(error);
				return;
			}
			if (error?.status === 404 || error?.status === 409) {
				// Withdrawn or answered meanwhile, the person may no longer auxiliary pioneer, or the
				// month is over: the list shows what is current, and WordPress's words say why.
				closeDialog();
				await reloadAnsweredApplications();
				redraw();
			} else if (!isRefusal(error)) {
				applicationsChanged();
			}
			message(error instanceof Error && error.message ? error.message : "The answer could not be saved.", "error", true);
			return;
		}
		closeDialog();
		const month = auxiliaryMonthLabel(application);
		const who = `${application.displayName}, ${month}`;
		let said = approve ? `Approved: ${who}.` : `Not approved: ${who}.`;
		let lists = null;
		try {
			lists = parse ? parse(raw) : null;
		} catch {
			lists = null;
		}
		if (lists) {
			storeAuxiliaryApplications(lists);
			if (approve && lists.continuousPending === true) {
				// The month applied for has not started: nothing is ticked until it does.
				said = `Approved: ${who}. “Continuous auxiliary pioneer” will be ticked on ${application.displayName}’s record when ${month} starts.`;
			} else if (approve && lists.continuousSet === true) {
				said = `Approved: ${who}. Continuous auxiliary pioneer is now ticked on the record.`;
			} else if (approve && lists.continuousSet === false) {
				said = `Approved: ${who}. Continuous auxiliary pioneer could not be ticked on the record. Set it in WordPress.`;
			}
		} else {
			// Saved, but the answer could not be read: the list is read again.
			await reloadAnsweredApplications();
		}
		redraw();
		message(said, "success", true);
		toast(approve ? `Approved: ${who}.` : `Not approved: ${who}.`, "success");
	}

	function confirmAuxiliaryAnswer(application, approve) {
		// Android's question and explanation (AuxiliaryPioneer.kt auxiliaryDecisionQuestion and
		// -Explanation). The record is ticked when the month applied for starts, so only an
		// application for a month that has started (by this device's date) is said to be ticked on
		// approval; the answer's own words then say what WordPress did.
		const month = auxiliaryMonthLabel(application);
		const now = new Date();
		const monthStarted = application.year < now.getFullYear()
			|| (application.year === now.getFullYear() && application.month <= now.getMonth() + 1);
		const who = `${application.displayName}, ${month}.`;
		openConfirmDialog({
			title: approve ? "Approve this application?" : "Answer \u201cNot approved\u201d?",
			body: !approve
				? `${who} They will be told it was not approved.`
				: application.continuous && monthStarted
					? `${who} They asked to serve continuously, so Continuous auxiliary pioneer is ticked on their record. They will be told it was approved.`
					: application.continuous
						? `${who} They asked to serve continuously, so “Continuous auxiliary pioneer” will be ticked on their record when ${month} starts. They will be told it was approved.`
						: `${who} They will be told it was approved.`,
			confirmLabel: approve ? "Approve" : "Not approved",
			onConfirm: panelBusyWhile(() => answerAuxiliaryApplication(application, approve)),
		});
	}

	/** The applications part of Requests: those waiting, then those answered lately. */
	function auxiliaryApplicationsNodes() {
		const formatTime = newerCoreFunction("formatWordPressUtcTime");
		const answerLabel = newerCoreFunction("auxiliaryPioneerAnswerLabel");
		const lists = state.auxiliaryApplications;
		const waiting = element("section", "clm-assignment-section");
		waiting.dataset.clmAuxiliaryApplications = "open";
		// "Auxiliary pioneer applications (2)" once the list is loaded, as on Android.
		waiting.append(element("h2", "clm-section-title", lists
			? `Auxiliary pioneer applications (${lists.open.length})`
			: "Auxiliary pioneer applications"));
		if (!lists) {
			waiting.append(element("p", "clm-empty-state", state.auxiliaryApplicationsNote));
			return [waiting];
		}
		const about = (application) => [
			element("h3", "clm-assignment-title", application.displayName),
			element("p", "", `Auxiliary pioneer in ${auxiliaryMonthLabel(application)}`),
			...(application.continuous ? [element("p", "", "Wishes to serve continuously, until further notice")] : []),
			...(application.groupName ? [element("p", "clm-help", application.groupName)] : []),
		];
		if (lists.open.length === 0) {
			waiting.append(element("p", "clm-empty-state", "No applications are waiting for an answer."));
		}
		for (const application of lists.open) {
			const card = element("article", "clm-app-card");
			card.dataset.clmAuxiliaryApplication = application.id;
			card.append(
				...about(application),
				element("p", "clm-help", `Sent ${formatTime ? formatTime(application.createdAt) : application.createdAt}`)
			);
			if (application.own === true) {
				// Nobody answers their own application: it waits, and counts, for another approver.
				const own = element("p", "clm-help", AUXILIARY_OWN_APPLICATION);
				own.dataset.clmAuxiliaryOwn = application.id;
				card.append(own);
				waiting.append(card);
				continue;
			}
			const actions = element("div", "clm-overview-card-actions");
			const approveBtn = element("button", "clm-button", "Approve");
			approveBtn.type = "button";
			approveBtn.dataset.clmAuxiliaryApprove = application.id;
			approveBtn.setAttribute("aria-label", `Approve: ${application.displayName}, ${auxiliaryMonthLabel(application)}`);
			approveBtn.addEventListener("click", () => confirmAuxiliaryAnswer(application, true));
			const declineBtn = element("button", "clm-button", "Not approved");
			declineBtn.type = "button";
			declineBtn.dataset.clmAuxiliaryDecline = application.id;
			declineBtn.setAttribute("aria-label", `Not approved: ${application.displayName}, ${auxiliaryMonthLabel(application)}`);
			declineBtn.addEventListener("click", () => confirmAuxiliaryAnswer(application, false));
			actions.append(approveBtn, declineBtn);
			card.append(actions);
			waiting.append(card);
		}
		const answered = element("section", "clm-assignment-section");
		answered.dataset.clmAuxiliaryApplications = "recent";
		answered.append(element("h2", "clm-section-title", `Answered in the last ${lists.recentDays} days`));
		if (lists.recent.length === 0) {
			answered.append(element("p", "clm-empty-state", `None in the last ${lists.recentDays} days.`));
		}
		for (const application of lists.recent) {
			const card = element("article", "clm-app-card");
			const answer = answerLabel ? answerLabel(application.status) : (application.status === "approved" ? "Approved" : "Not approved");
			const when = formatTime ? formatTime(application.resolvedAt) : application.resolvedAt;
			card.append(
				element("p", "clm-assignment-category", answer),
				...about(application),
				element("p", "clm-help", [...(application.resolvedByName ? [`By ${application.resolvedByName}`] : []), when].join(", "))
			);
			answered.append(card);
		}
		return [waiting, answered];
	}

	/**
	 * The Requests section drawn from [feed] (parsePublisherRequests) and the applications for
	 * auxiliary pioneer service in the state, or a note when there is neither. [feed] is null
	 * on a device that handles no notices, and when they could not be loaded.
	 */
	function drawRequests(feed) {
		const kindLabel = newerCoreFunction("publisherNoticeKindLabel");
		const formatTime = newerCoreFunction("formatWordPressUtcTime");
		const withApplications = auxiliaryApplicationsShown();
		content.replaceChildren();
		if (!feed && !withApplications) {
			content.append(element("p", "clm-empty-state", "Requests are unavailable in this web app."));
			return;
		}
		// The applications come first, as on Android; the summary below is about the notices.
		if (withApplications) content.append(...auxiliaryApplicationsNodes());
		// No notices on this device, or they could not be loaded (the page's message says why).
		if (!feed) return;
		const today = state.schedule?.today || state.overview?.today || localTodayIso();
		const summaryCard = element("section", "clm-app-card clm-request-summary");
		summaryCard.append(
			element("h2", "clm-section-title", "Summary"),
			element("p", "clm-glance-primary", feed.open.length === 0
				? "No open requests"
				: (feed.open.length === 1 ? "1 open request" : `${feed.open.length} open requests`)),
			element("p", "clm-help", `Handled in the last ${feed.handledDays} days: ${feed.handled.length}`)
		);
		if (feed.open.length > 0) {
			const byKind = new Map();
			for (const item of feed.open) {
				const label = kindLabel ? kindLabel(item.kind, item.target) : item.kind;
				byKind.set(label, (byKind.get(label) || 0) + 1);
			}
			const breakdown = [...byKind.entries()].map(([k, n]) => `${k}: ${n}`).join(" \u2022 ");
			summaryCard.append(element("p", "clm-help", breakdown));
		}
		content.append(summaryCard);

		if (feed.open.length === 0) {
			content.append(element("p", "clm-empty-state", "No open \u201ccan\u2019t do this part\u201d requests right now."));
		} else {
			const byWeek = new Map();
			for (const notice of feed.open) {
				const wk = adminWeekStart(notice.date);
				if (!byWeek.has(wk)) byWeek.set(wk, []);
				byWeek.get(wk).push(notice);
			}
			for (const [wk, notices] of byWeek.entries()) {
				const weekSection = element("section", "clm-assignment-section");
				weekSection.append(element("h2", "clm-section-title", adminWeekRangeLabel(wk)));
				for (const notice of notices) {
					const card = element("article", "clm-app-card");
					const due = requestDueLabel(notice.date, today);
					const meta = [kindLabel ? kindLabel(notice.kind, notice.target) : notice.kind, friendlyDate(notice.date)];
					if (due) meta.push(due);
					card.append(
						element("p", "clm-assignment-category", meta.join(" \u2022 ")),
						element("h3", "clm-assignment-title", notice.part || notice.role || "Assignment"),
						element("p", "", `${notice.participantName}${notice.role ? ` — ${notice.role}` : ""}`),
						element("p", "clm-help", notice.reason ? `Reason: ${notice.reason}` : "No reason given"),
						element("p", "clm-help", `Sent ${formatTime ? formatTime(notice.sentAt) : notice.sentAt}`)
					);
					const actions = element("div", "clm-overview-card-actions");
					// A meeting for field service is not in the schedule: its own section has it.
					const isMeeting = notice.kind === "field_service";
					const showBtn = element("button", "clm-button", isMeeting ? "Change overseer" : "Show in schedule");
					showBtn.type = "button";
					showBtn.addEventListener("click", () => {
						if (isMeeting) {
							changeOverseerForNotice(notice.target).catch(() => {});
							return;
						}
						showInSchedule(notice.target, notice.date, { from: "requests" }).catch((error) => {
							message(error instanceof Error ? error.message : "Could not open schedule.", "error", true);
						});
					});
					const handleBtn = element("button", "clm-button", "Mark handled");
					handleBtn.type = "button";
					handleBtn.addEventListener("click", () => handlePublisherNotice(notice.id, null));
					if (!isMeeting || state.tabs.some((tab) => tab.id === "field-service-meetings")) actions.append(showBtn);
					actions.append(handleBtn);
					card.append(actions);
					weekSection.append(card);
				}
				content.append(weekSection);
			}
		}

		if (feed.handled.length > 0) {
			const historySection = element("section", "clm-assignment-section");
			historySection.append(element("h2", "clm-section-title", `Handled in the last ${feed.handledDays} days`));
			for (const item of feed.handled) {
				const card = element("article", "clm-app-card");
				card.append(
					element("p", "clm-assignment-category", `${kindLabel ? kindLabel(item.kind, item.target) : item.kind} \u2022 ${friendlyDate(item.date)}`),
					element("h3", "clm-assignment-title", item.part || item.role || "Assignment"),
					element("p", "", `${item.participantName}${item.role ? ` — ${item.role}` : ""}`),
					element("p", "clm-help", `${item.handledByName ? `Handled by ${item.handledByName}` : "Handled"} \u2022 ${formatTime ? formatTime(item.handledAt) : item.handledAt}`)
				);
				historySection.append(card);
			}
			content.append(historySection);
		}
	}

	/**
	 * More > Requests, loaded from WordPress. After a change ([afterChange]: Mark handled, or a
	 * refusal saying the notice [goneId] is no longer open) the change's words are the page's,
	 * and a load that fails keeps the list shown, less that notice. False when it did not load.
	 */
	async function renderRequestsTab({ afterChange = false, goneId = null } = {}) {
		const parseRequests = newerCoreFunction("parsePublisherRequests");
		const latest = startSectionLoad("requests");
		setLocalBusy(true);
		if (!afterChange) sectionMessage("requests", "Loading publisher requests…", "info", false, { passive: true });
		// The applications for auxiliary pioneer service are read beside the notices, on their
		// own route; what goes wrong with them is said in their own part of the section.
		const applications = canDecideAuxiliaryPioneer() ? loadAuxiliaryApplications() : forgetAuxiliaryApplications();
		try {
			if (!state.publisherRequests) {
				// This device handles no notices (no swap scope): GET assignment-notices would refuse it.
				const loaded = await applications;
				if (!sectionShown("requests")) return true;
				state.requestsFeed = null;
				state.openNoticeCount = null;
				drawRequests(null);
				if (!afterChange) sectionMessage("requests", loaded ? "Requests updated." : "", loaded ? "success" : "info", false, { passive: true });
				return loaded;
			}
			const [raw] = await Promise.all([
				client.request("GET", "assignment-notices", { timeoutMs: READ_TIMEOUT_MS }),
				applications,
			]);
			// Left meanwhile (the Inbox opened, say): nothing to draw or say.
			if (!sectionShown("requests")) return true;
			const feed = parseRequests ? parseRequests(raw) : null;
			state.requestsFeed = feed;
			if (feed) takeRequestCount("openNoticeCount", feed.open.length);
			drawRequests(feed);
			if (feed && !afterChange) sectionMessage("requests", "Requests updated.", "success", false, { passive: true });
			return true;
		} catch (error) {
			await applications;
			if (!sectionShown("requests")) return true;
			if (afterChange && state.requestsFeed) {
				// The change was saved: the list stays as it was, less the notice no longer open.
				const feed = state.requestsFeed;
				state.requestsFeed = Object.freeze({
					...feed,
					open: Object.freeze(feed.open.filter((notice) => notice.id !== goneId)),
				});
				takeRequestCount("openNoticeCount", state.requestsFeed.open.length);
				drawRequests(state.requestsFeed);
				return false;
			}
			if (!latest() && !isScopeError(error)) return false;
			content.replaceChildren();
			// The applications loaded on their own route still show.
			if (auxiliaryApplicationsShown()) drawRequests(null);
			if (error?.status === 404) {
				content.append(element("p", "clm-empty-state", "Update the WordPress plugin to see publisher requests in this web app."));
				sectionMessage("requests", "", "info");
				return false;
			}
			if (isScopeError(error)) {
				await handleScopeError(error);
				return false;
			}
			const errMsg = error instanceof Error && error.message ? error.message : "Requests could not be loaded.";
			showSectionLoadError("requests", errMsg, () => renderRequestsTab(), "Loading publisher requests…", { below: auxiliaryApplicationsShown() });
			return false;
		} finally {
			setLocalBusy(false);
		}
	}

	/* ---------------- Territory --------------------------------------- */

	/*
	 * Servant mode: when GET territory-servant says this device's person is a
	 * territory servant (the Coordinator, the Service Overseer, or a ticked
	 * publisher), the tab uses the territory-servant routes for the list, the
	 * card, its map, approve, decline, Give out, Mark returned and the S-13.
	 * Every other device keeps the territory-cards and territory-requests routes.
	 */
	async function reloadTerritory() {
		const read = (route, options = {}) => {
			const sent = client.request("GET", route, options);
			// Taken up below, or never: a failure nobody waits for is not an error of its own.
			sent.catch(() => {});
			return sent;
		};
		let sentServant = read("territory-servant", { timeoutMs: READ_TIMEOUT_MS });
		const sentCards = !servantMode() && hasScope("territories:cards:read")
			? read("territory-cards", { timeoutMs: READ_TIMEOUT_MS })
			: null;
		const sentRequests = hasScope("territories:request") ? read("territory-requests") : null;
		let loaded = false;
		if (!servantMode()) {
			// Not a servant as far as this shell knows (or the first answer
			// failed): ask again, so a new tick or a passing failure is picked up.
			const mapsKeptTerritory = state.offlineHasMaps;
			loaded = await loadServantState(sentServant);
			sentServant = null;
			if (loaded || mapsKeptTerritory !== state.offlineHasMaps) {
				computeTabs();
				renderNav();
			}
			if (!state.tabs.some((tab) => tab.id === "territory")) {
				// Territory was there only for the downloaded maps, and WordPress has now said this
				// device's person is not a territory servant: it goes, as endServantMode shows.
				throw Object.assign(new Error("This device can no longer manage territories."), {
					status: 403,
					code: "territory_servant_required",
				});
			}
			if ((state.needsOnlineBoot || state.servantUnknown) && state.offlineHasMaps
				&& !servantMode()
				&& !hasScope("territories:cards:read")
				&& await useSavedTerritoryMaps({ servantUnchecked: !state.needsOnlineBoot && state.servantUnknown && !state.servantUnreachable })) {
				// Territory is there only for the downloaded maps: until a Refresh after a start
				// without a connection, or while WordPress has not answered, show them (this device
				// may not read the territory cards, so they are never asked for). A servant answer that
				// has just arrived goes on to the servant route below instead.
				return null;
			}
		}
		if (servantMode()) {
			if (!loaded) state.servantAsked += 1;
			const asked = loaded ? state.servantAnswered : state.servantAsked;
			// The servant list has every group; a request is still only for
			// this device's own groups, which GET territory-requests lists.
			// The servant tools do not need that list, so any failure there,
			// a refusal included, only hides Request a territory card.
			// Only an earlier read can have turned servant mode on while this one
			// failed: then ask again, as the read above has nothing to say.
			const [answer, own] = await Promise.all([
				loaded ? state.servant : (sentServant || read("territory-servant", { timeoutMs: READ_TIMEOUT_MS })).then(parseTerritoryServantState),
				ownRequestGroups({ servant: true, sent: sentRequests }),
			]);
			const old = servantAnswerIsOld(asked);
			const servant = old ? state.servant : answer;
			if (!servant?.isTerritoryServant) {
				throw Object.assign(new Error("This device can no longer manage territories."), {
					status: 403,
					code: "territory_servant_required",
				});
			}
			if (!old) {
				state.servant = servant;
				state.servantAnswered = asked;
				state.servantUnknown = false;
				state.cardRequestsOutdated = false;
			}
			state.portfolio = servant.portfolio;
			state.territoryFromCache = false;
			state.territorySavedAt = null;
			state.cachedTerritoryCards = [];
			state.requests = Object.freeze({ groups: servant.portfolio.groups, requests: servant.requests });
			state.requestGroups = own ? own.groups : [];
			if (offline) {
				offline.retainMaps(servant.portfolio.cards.map((card) => card.territoryId)).catch(() => {});
			}
			return state.portfolio;
		}
		const portfolio = parseTerritoryPortfolio(await (sentCards || client.request("GET", "territory-cards", { timeoutMs: READ_TIMEOUT_MS })));
		const requests = await ownRequestGroups({ sent: sentRequests });
		state.portfolio = portfolio;
		state.territoryFromCache = false;
		state.territorySavedAt = null;
		state.cachedTerritoryCards = [];
		state.requests = requests;
		state.requestGroups = requests?.groups.length ? requests.groups : portfolio.groups;
		if (offline) {
			offline.retainMaps(portfolio.cards.map((card) => card.territoryId)).catch(() => {});
		}
		return portfolio;
	}

	/**
	 * GET territory-requests for a device that may ask for cards; null when it
	 * cannot be read. Outside servant mode the list is the tab's own data, so a
	 * refusal (401/403) is passed on; in servant mode it never is.
	 */
	async function ownRequestGroups({ servant = false, sent = null } = {}) {
		if (!hasScope("territories:request")) return null;
		try {
			const request = sent || client.request("GET", "territory-requests");
			return parseTerritoryRequests(await request);
		} catch (error) {
			if (!servant && isScopeError(error)) throw error;
			return null;
		}
	}

	function renderOfflinePortfolio() {
		if (!sectionShown("territory")) return;
		revokePreviews();
		state.detail = null;
		state.detailTerritoryId = null;
		content.replaceChildren();
		content.append(state.territoryServantUnchecked
			? offlineBanner(state.territorySavedAt, "The territory servant tools could not be checked.", "Showing saved copy")
			: offlineBanner(state.territorySavedAt, "Showing downloaded maps. Changes require a connection."));
		content.append(element("h2", "clm-section-title", "Downloaded territory cards"));
		if (state.cachedTerritoryCards.length === 0) {
			content.append(element("p", "clm-empty-state", "No territory maps are saved on this device."));
			return;
		}
		for (const entry of state.cachedTerritoryCards) {
			const detail = entry.detail;
			const article = element("article", "clm-app-card");
			article.append(element("h3", "clm-assignment-title", `#${detail.number} \u00B7 ${territoryLocalityLabel(detail.locality)}`), ...territoryTypeRow(detail));
			article.append(element("p", "", detail.responsibleLabel));
			if (detail.mapCard?.byteSize && offline) {
				article.append(element("p", "clm-help", `Saved map \u00B7 ${offline.formatBytes(detail.mapCard.byteSize)}`));
			}
			const open = element("button", "", "Open saved map");
			open.type = "button";
			open.dataset.clmTerritoryControl = `card-${detail.territoryId}`;
			open.addEventListener("click", () => openTerritoryDetail(detail.territoryId));
			article.append(open);
			content.append(article);
		}
	}

	/** Switch Territory to the maps saved on this device. False when none are saved. */
	async function useSavedTerritoryMaps({ servantUnchecked = false } = {}) {
		const maps = offline ? await offline.listMaps().catch(() => []) : [];
		if (maps.length === 0) return false;
		state.territoryFromCache = true;
		state.territoryServantUnchecked = servantUnchecked;
		state.cachedTerritoryCards = maps;
		state.territorySavedAt = maps.reduce((max, entry) => Math.max(max, entry.savedAt || 0), 0) || null;
		state.portfolio = null;
		state.requests = null;
		state.requestGroups = [];
		return true;
	}

	async function saveAdminTerritoryMapsBatch(cards) {
		if (!offline || state.offlineMapsSaving) return;
		state.offlineMapsSaving = true;
		const servant = servantMode();
		// Read once for the whole run: "Delete downloaded maps" (or turning the
		// saved copy off) stops the run, and no map of it is saved afterwards.
		// A page opened before an update can hold a helper without the count.
		const erasedCount = typeof offline.mapsErasedCount === "function" ? offline.mapsErasedCount : null;
		const erasedAtStart = erasedCount ? erasedCount() : undefined;
		const mapsErased = () => erasedCount !== null && erasedCount() !== erasedAtStart;
		let saved = 0;
		try {
			// The cards not saved yet come first, so each press saves the next ones.
			const previewCards = cards.filter((card) => card.hasPreview);
			const savedIds = new Set((await offline.listMaps().catch(() => [])).map((entry) => entry.detail.territoryId));
			const pending = previewCards.filter((card) => !savedIds.has(card.territoryId));
			const targets = (pending.length > 0 ? pending : previewCards).slice(0, OFFLINE_MAP_BATCH_SIZE);
			if (targets.length === 0) return;
			state.offlineMapsProgress = `Downloading 0 of ${targets.length} maps…`;
			if (state.activeTab === "territory" && !state.detailTerritoryId) renderPortfolio();
			// A page opened before an update can hold an older core or offline helper.
			// Only the newer helper (the one with refreshMapDetail) lets saves take
			// turns, so without it the maps are saved one at a time, as before.
			const runPool = newerCoreFunction("runBoundedWorkerPool");
			const severalAtOnce = Boolean(runPool) && typeof offline.refreshMapDetail === "function";
			const saveOne = async (card) => {
				const cardPath = servant
					? `territory-servant/cards/${encodeURIComponent(card.territoryId)}`
					: `territory-cards/${encodeURIComponent(card.territoryId)}`;
				const previewPath = servant
					? `territory-servant/cards/${encodeURIComponent(card.territoryId)}/preview`
					: `territory-cards/${encodeURIComponent(card.territoryId)}/preview`;
				const detail = parseTerritoryCard(await client.request("GET", cardPath));
				if (!detail.mapCard) return false;
				// An unchanged map needs only its details renewed: one request, not two.
				if (severalAtOnce && await offline.refreshMapDetail(detail, erasedAtStart)) return true;
				if (mapsErased()) return false;
				const bytes = await client.requestBytes(previewPath, {
					expectedRevision: detail.mapCard.revision,
					expectedSize: detail.mapCard.byteSize,
				});
				try {
					return Boolean(await offline.saveMap(detail, bytes, erasedAtStart));
				} finally {
					bytes.fill(0);
				}
			};
			const cardDone = (ok) => {
				if (mapsErased()) return;
				if (ok) saved += 1;
				state.offlineMapsProgress = `Saved ${saved} of ${targets.length} maps…`;
			};
			if (severalAtOnce) {
				// Each map is saved and listed as it arrives. The pool waits for the
				// maps in flight before it returns, so none is saved after an error.
				const outcome = await runPool(targets, saveOne, {
					concurrency: OFFLINE_MAP_BATCH_CONCURRENCY,
					shouldStop: () => !state.mounted || mapsErased(),
					onItemDone: ({ result }) => cardDone(result),
				});
				if (outcome.error) throw outcome.error;
			} else {
				for (const card of targets) {
					if (!state.mounted || mapsErased()) break;
					cardDone(await saveOne(card));
				}
			}
			state.offlineMapsProgress = mapsErased()
				? "Saving stopped: the downloaded maps were deleted."
				: `Saved ${saved} map${saved === 1 ? "" : "s"} for offline viewing.`;
			// Territory shows it again when the person comes back from the Inbox or More.
			sectionMessage("territory", state.offlineMapsProgress, mapsErased() ? "info" : "success");
		} catch (error) {
			if (error?.status === 401) {
				await offline.clearAll().catch(() => {});
			}
			state.offlineMapsProgress = error instanceof Error ? error.message : "Could not download maps.";
			sectionMessage("territory", state.offlineMapsProgress, "error", true);
		} finally {
			state.offlineMapsSaving = false;
			if (state.mounted && state.activeTab === "territory" && !state.detailTerritoryId && state.portfolio) {
				renderPortfolio();
			}
		}
	}

	function renderTerritoryTab(keepData = false) {
		if (keepData && state.territoryFromCache && !state.detailTerritoryId) {
			renderOfflinePortfolio();
			return Promise.resolve();
		}
		if (keepData && state.portfolio && !state.detailTerritoryId) {
			renderPortfolio();
			return Promise.resolve();
		}
		if (keepData && state.detail) {
			renderTerritoryDetail(state.detail);
			return Promise.resolve();
		}
		const latest = startSectionLoad("territory");
		setLocalBusy(true);
		sectionMessage("territory", "Loading territory cards…", "info", false, { passive: true });
		return reloadTerritory().then(
			() => {
				renderPortfolio();
				renderStatus();
				if (state.territoryFromCache) {
					sectionMessage("territory", state.territoryServantUnchecked
						? "Showing downloaded territory maps. The territory servant tools could not be checked. Tap the refresh button at the top to try again."
						: "Showing downloaded territory maps while offline. Tap the refresh button at the top when you are connected again.", "warning");
					return;
				}
				sectionMessage("territory", "Territory cards updated.", "success", false, { passive: true });
			},
			async (error) => {
				if (!latest() && !isScopeError(error)) return;
				if (offline && offline.shouldFallbackToOffline(error)) {
					if (await useSavedTerritoryMaps()) {
						renderOfflinePortfolio();
						renderStatus();
						sectionMessage("territory", "Showing downloaded territory maps while offline.", "warning");
						return;
					}
				}
				if (isNetworkFailure(error)) {
					if (state.portfolio && !state.territoryFromCache) {
						// Loaded earlier while online: keep it rather than empty the section.
						renderPortfolio();
						renderStatus();
						sectionMessage("territory", "This device is offline or could not reach WordPress, so these are the territory cards loaded earlier. Changes need a connection.", "warning");
						return;
					}
					state.portfolio = null;
					state.territoryFromCache = false;
					state.territorySavedAt = null;
					state.cachedTerritoryCards = [];
					state.requests = null;
					state.requestGroups = [];
					showSectionLoadError(
						"territory",
						"Territory cards need a connection. Check your connection and try again.",
						() => renderTerritoryTab(false),
						"Loading territory cards…",
						{ note: ADMIN_UNREACHABLE_MESSAGE }
					);
					return;
				}
				state.portfolio = null;
				state.territoryFromCache = false;
				state.territorySavedAt = null;
				state.cachedTerritoryCards = [];
				state.requests = null;
				state.requestGroups = [];
				if (sectionShown("territory")) content.replaceChildren();
				if (error?.status === 401) {
					await offline?.clearAll().catch(() => {});
				}
				if (serverErrorCode(error) === "territory_servant_required") return endServantMode();
				if (isScopeError(error)) return handleScopeError(error);
				const errMsg = error instanceof Error && error.message ? error.message : "Territory cards could not be loaded.";
				showSectionLoadError("territory", errMsg, () => renderTerritoryTab(false), "Loading territory cards…");
			}
		).finally(() => setLocalBusy(false));
	}

	/** The territory cards; a redraw in the section (Back from a card, a request sent) keeps the notifications card on top. */
	function renderPortfolio() {
		drawPortfolio();
		placeNotificationOffer();
	}

	function drawPortfolio() {
		if (!sectionShown("territory")) return;
		if (state.territoryFromCache) {
			renderOfflinePortfolio();
			return;
		}
		revokePreviews();
		state.detail = null;
		state.detailTerritoryId = null;
		const portfolio = state.portfolio;
		content.replaceChildren();
		if (!portfolio) {
			renderAdminLoadErrorState(
				content,
				"Territory cards are unavailable. Check your connection and try again.",
				() => renderTerritoryTab(false),
				{ doc: document, loadingText: "Loading territory cards…", focusTarget: () => (sectionShown("territory") ? titleHeading : null) }
			);
			return;
		}
		const servant = servantMode() ? state.servant : null;
		const heading = element("h2", "clm-section-title", portfolio.accessMode === "all" ? "All territory cards" : "Allocated territory cards");
		content.append(heading);
		content.append(element("p", "clm-help", servant
			? "Open a card to see its map, give it out or mark it returned. Add or change territories and maps in WordPress."
			: "Saved S-12 cards cannot be edited here. A preview is downloaded from WordPress only when you open it."));
		const previewCards = portfolio.cards.filter((card) => card.hasPreview);
		// Maps are saved only while Keep a saved copy is on (Settings).
		if (offline && offline.isEnabled() && previewCards.length > 0) {
			const bar = element("div", "clm-offline-maps-bar");
			const saveAll = element("button", "", state.offlineMapsSaving ? "Saving maps…" : "Save maps for offline use");
			saveAll.type = "button";
			saveAll.disabled = state.offlineMapsSaving;
			saveAll.addEventListener("click", () => {
				saveAdminTerritoryMapsBatch(portfolio.cards).catch(() => {});
			});
			bar.append(
				saveAll,
				element(
					"p",
					"clm-help",
					state.offlineMapsProgress || (previewCards.length > OFFLINE_MAP_BATCH_SIZE
						? `Saves ${OFFLINE_MAP_BATCH_SIZE} S-12 maps at a time for offline viewing, the ones not saved yet first.`
						: "Saves the S-12 maps for offline viewing.")
				)
			);
			content.append(bar);
		}
		if (hasScope("territories:request") && state.requestGroups.length > 0) {
			const requestButton = element("button", "", "Request a territory card");
			requestButton.type = "button";
			requestButton.dataset.clmTerritoryControl = "request";
			requestButton.addEventListener("click", openTerritoryRequestDialog);
			content.append(requestButton);
		}
		const openRequests = (state.requests?.requests || []).filter((request) => request.status === "open");
		const decidedRequests = (state.requests?.requests || []).filter((request) => request.status !== "open");
		if (openRequests.length > 0 || decidedRequests.length > 0) {
			content.append(element("h3", "clm-section-title", "Card requests"));
			for (const request of [...openRequests, ...decidedRequests]) {
				content.append(renderTerritoryRequestCard(request));
			}
		}
		if (portfolio.cards.length === 0) {
			content.append(element("p", "clm-empty-state", portfolio.accessMode === "allocated"
				? "No active territory cards are currently allocated to your group."
				: "No active territory cards are available in WordPress."));
			if (servant) content.append(createS13Share(servant));
			return;
		}
		const drawn = [];
		portfolio.cards.forEach((card, index) => {
			const article = element("article", "clm-app-card");
			article.append(element("h3", "clm-assignment-title", `#${card.number} \u00B7 ${territoryLocalityLabel(card.locality)}`), ...territoryTypeRow(card));
			if (servant) article.append(element("p", "clm-assignment-role", territoryHolderText(servant.cardStates[index])));
			article.append(element("p", "", card.responsibleLabel));
			article.append(element("p", "clm-help", `Purpose: ${territoryPurposeLabel(card.allocationPurpose)}`));
			if (card.assignedDate) article.append(element("p", "clm-help", `Assigned: ${friendlyDate(card.assignedDate)}`));
			if (card.estimatedCompletionDate) article.append(element("p", "clm-help", `Target: ${friendlyDate(card.estimatedCompletionDate)}`));
			article.append(element("p", "clm-help", card.hasPreview ? "Preview ready" : "No preview"));
			const open = element("button", "", card.hasPreview ? "Preview card" : "View card details");
			open.type = "button";
			open.dataset.clmTerritoryControl = `card-${card.territoryId}`;
			open.addEventListener("click", () => openTerritoryDetail(card.territoryId));
			article.append(open);
			drawn.push({ card, node: article });
		});
		const typeFilter = newerCoreFunction("territoryTypeFilterBar")?.(document, drawn, state.territoryTypeShown, (type) => { state.territoryTypeShown = type; });
		if (typeFilter) content.append(typeFilter);
		content.append(...drawn.map(({ node }) => node));
		if (servant) content.append(createS13Share(servant));
	}

	function renderTerritoryRequestCard(request) {
		const servant = servantMode() ? state.servant : null;
		const article = element("article", "clm-app-card");
		article.append(element("h3", "clm-assignment-title", requestTitle(request)));
		const statusWord = request.status === "approved" ? "Approved" : request.status === "declined" ? "Declined" : "Open";
		article.append(element("p", "", `Status: ${statusWord}`));
		if (request.requesterName) article.append(element("p", "", `Asked for by ${request.requesterName}`));
		if (servant) article.append(element("p", "", `For ${territoryGroupLabel(request.groupId)}`));
		if (request.note) article.append(element("p", "clm-territory-note", `Note: ${request.note}`));
		article.append(element("p", "clm-help", `Requested: ${requestDateText(servant, request.createdAt)}`));
		if (request.resolvedAt) article.append(element("p", "clm-help", `Decided: ${requestDateText(servant, request.resolvedAt)}`));
		if ((servant || hasScope("territories:manage")) && request.status === "open") {
			// A servant chooses the card for a request for any free card here,
			// and can approve one that names a card only while that card is in.
			const blocker = servant ? territoryApproveBlocker(servant, request) : null;
			const row = element("div", "");
			if (blocker === null) {
				const approve = element("button", "", "Approve");
				approve.type = "button";
				approve.addEventListener("click", () => openTerritoryApproveDialog(request));
				row.append(approve);
			}
			const decline = element("button", "", "Decline");
			decline.type = "button";
			decline.addEventListener("click", () => {
				openConfirmDialog({
					title: `Decline ${requestTitle(request)}?`,
					body: "The requesting group stays without a new card. This cannot be undone here.",
					confirmLabel: "Decline request",
					onConfirm: () => saveSwapMutation({
						method: "POST",
						path: servant
							? `territory-servant/requests/${encodeURIComponent(request.id)}/decline`
							: `territory-requests/${encodeURIComponent(request.id)}/decline`,
						build: () => null,
						successMessage: servant
							? (result) => {
								parseTerritoryRequestResponse(result);
								return "Request declined.";
							}
							: "Request declined.",
					}),
				});
			});
			row.append(decline);
			article.append(row);
			if (blocker !== null) {
				article.append(element("p", "clm-help", blocker));
			} else if (!servant && request.territoryId === null) {
				article.append(element("p", "clm-help", "Open-ended requests need a specific card chosen in WordPress before approval."));
			}
		}
		return article;
	}

	/**
	 * A request time (UTC) as a date. Servant mode knows the site's time zone;
	 * the older territory-requests route does not, so it shows the UTC date.
	 */
	function requestDateText(servant, timestamp) {
		return friendlyDate((servant ? siteDateFromUtc(timestamp, servant.timeZone) : null) ?? timestamp.slice(0, 10));
	}

	function territoryGroupLabel(groupId) {
		return state.portfolio?.groups.find((group) => group.id === groupId)?.label || "the group";
	}

	function territoryOutText(assignment) {
		const who = assignment.assigneeType === "circuit_overseer"
			? `circuit overseer ${assignment.overseerName}`.trim()
			: assignment.overseerName || "the group";
		return `Territory ${assignment.territoryNumber} is out to ${who}.`;
	}

	/** Give to (the group, an active publisher or the circuit overseer), who that is and the date given out. */
	function appendAssigneeControls(overlay, groupLabel, today, request = null) {
		const giveToLabel = element("label", "", "Give to");
		const giveTo = document.createElement("select");
		// The publishers a card may go to, as GET territory-servant lists them (since plugin 0.1.290).
		const publishers = Array.isArray(state.servant?.publishers) ? state.servant.publishers : [];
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
		giveToLabel.append(giveTo);
		const publisherLabel = element("label", "", "Publisher");
		const publisher = document.createElement("select");
		// Nobody is chosen to begin with, so a card is never given to the first name by accident.
		for (const [value, text] of [["", "Choose a publisher"], ...publishers.map((entry) => [entry.id, entry.name])]) {
			const option = document.createElement("option");
			option.value = value;
			option.textContent = text;
			publisher.append(option);
		}
		publisherLabel.append(publisher);
		publisherLabel.hidden = true;
		const nameLabel = element("label", "", "Circuit overseer's name");
		const name = document.createElement("input");
		name.type = "text";
		name.maxLength = 190;
		name.autocomplete = "off";
		nameLabel.append(name);
		nameLabel.hidden = true;
		giveTo.addEventListener("change", () => {
			publisherLabel.hidden = giveTo.value !== "publisher";
			nameLabel.hidden = giveTo.value !== "circuit_overseer";
		});
		const dateLabel = element("label", "", "Date given out");
		const date = document.createElement("input");
		date.type = "date";
		date.value = today;
		date.max = today;
		dateLabel.append(date);
		// A publisher's own request can only be answered to that publisher.
		if (request?.participantId) {
			overlay.append(element("p", "clm-help", `The card goes to ${request.requesterName || "the publisher who asked"}.`), dateLabel);
		} else {
			overlay.append(giveToLabel, publisherLabel, nameLabel, dateLabel);
		}
		return () => ({
			assigneeType: giveTo.value,
			participantId: giveTo.value === "publisher" ? publisher.value : null,
			circuitOverseerName: giveTo.value === "circuit_overseer" ? name.value : null,
			dateAssigned: checkedServantDate(date.value, today),
		});
	}

	function checkedServantDate(value, today) {
		if (!isValidIsoDate(value)) throw new Error("Choose a date.");
		if (value > today) throw new Error("The date cannot be after today.");
		return value;
	}

	/** Build the body first, so a mistake in the form is said before anything is sent. */
	function sendServantWrite(path, buildBody, successMessage) {
		let body;
		try {
			body = buildBody();
		} catch (error) {
			message(error instanceof Error ? error.message : "Check the form and try again.", "error", true);
			return;
		}
		saveSwapMutation({ method: "POST", path, build: () => body, successMessage });
	}

	function openServantApproveDialog(request) {
		const servant = state.servant;
		// A publisher's own request takes any free card; a core from before that
		// rule (a page opened before the update) offers the request's group's.
		const cardsForRequest = newerCoreFunction("issuableCardsForRequest");
		const freeCards = request.territoryId !== null
			? null
			: cardsForRequest ? cardsForRequest(servant, request) : issuableCardsForGroup(servant, request.groupId);
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `Approve ${requestTitle(request)}?`));
			let cardPicker = null;
			if (freeCards) {
				const cardLabel = element("label", "", "Card");
				cardPicker = document.createElement("select");
				for (const card of freeCards) {
					const option = document.createElement("option");
					option.value = card.territoryId;
					option.textContent = [`#${card.number}`, territoryLocalityLabel(card.locality), specialTerritoryType(card)].filter(Boolean).join(" · ");
					cardPicker.append(option);
				}
				cardLabel.append(cardPicker);
				overlay.append(cardLabel);
			}
			const choice = appendAssigneeControls(overlay, territoryGroupLabel(request.groupId), servant.today, request);
			const confirm = element("button", "", "Approve request");
			confirm.type = "button";
			confirm.addEventListener("click", () => sendServantWrite(
				`territory-servant/requests/${encodeURIComponent(request.id)}/approve`,
				() => territoryApproveBody(request, { ...choice(), territoryId: cardPicker ? cardPicker.value : null }),
				(result) => `Request approved. ${territoryOutText(parseTerritoryAssignmentResponse(result))}`
			));
			overlay.append(confirm);
		});
	}

	function openGiveOutDialog(detail, cardState) {
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `Give out territory ${detail.number}?`));
			const choice = appendAssigneeControls(overlay, territoryGroupLabel(cardState.groupId), state.servant.today);
			const confirm = element("button", "", "Give out");
			confirm.type = "button";
			confirm.addEventListener("click", () => sendServantWrite(
				`territory-servant/cards/${encodeURIComponent(detail.territoryId)}/issue`,
				() => territoryIssueBody(choice()),
				(result) => territoryOutText(parseTerritoryAssignmentResponse(result))
			));
			overlay.append(confirm);
		});
	}

	function openMarkReturnedDialog(detail, cardState) {
		const today = state.servant.today;
		const since = cardState.holder?.since ?? null;
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `Mark territory ${detail.number} returned?`));
			overlay.append(element("p", "clm-help", territoryHolderText(cardState)));
			const dateLabel = element("label", "", "Date returned");
			const date = document.createElement("input");
			date.type = "date";
			date.value = today;
			date.max = today;
			if (since) date.min = since;
			dateLabel.append(date);
			overlay.append(dateLabel);
			const confirm = element("button", "", "Mark returned");
			confirm.type = "button";
			confirm.addEventListener("click", () => sendServantWrite(
				`territory-servant/cards/${encodeURIComponent(detail.territoryId)}/return`,
				() => {
					const value = checkedServantDate(date.value, today);
					if (since && value < since) {
						throw new Error(`The card was given out on ${shortSiteDate(since)}. Choose that day or later.`);
					}
					return territoryReturnBody({ dateCompleted: value, today });
				},
				(result) => `Territory ${parseTerritoryAssignmentResponse(result).territoryNumber} is marked returned.`
			));
			overlay.append(confirm);
		});
	}

	/** The S-13 territory record for a chosen service year, as a PDF to share. */
	function createS13Share(servant) {
		const section = element("section", "clm-app-card");
		section.append(element("h3", "clm-section-title", "S-13 territory record"));
		section.append(element("p", "clm-help", "Who had each card and when, for one service year. It has names in it, so share it only with those who look after territories."));
		const yearLabel = element("label", "clm-territory-field", "Service year");
		const year = document.createElement("select");
		for (const value of servant.recordServiceYears) {
			const option = document.createElement("option");
			option.value = String(value);
			option.textContent = serviceYearText(value);
			year.append(option);
		}
		if (!servant.recordServiceYears.includes(state.s13Year)) state.s13Year = servant.recordServiceYears[0];
		year.value = String(state.s13Year);
		yearLabel.append(year);
		const share = element("button", "", s13Share.buttonLabel());
		share.type = "button";
		const status = element("p", "clm-help", "");
		status.setAttribute("role", "status");
		year.addEventListener("change", () => {
			state.s13Year = Number(year.value);
			state.s13Generation += 1;
			s13Share.reset({ button: share, status });
		});
		share.addEventListener("click", () => {
			shareS13(share, status).catch(() => {});
		});
		section.append(yearLabel, share, status);
		return section;
	}

	async function shareS13(button, status) {
		const serviceYear = state.s13Year;
		await s13Share.share({
			button,
			status,
			canShare: () => Boolean(servantMode()),
			fetchPdf: () => client.requestPdf("territory-servant/record", { query: territoryRecordQuery(serviceYear) }),
			resolveFilename: (result) => s13FileName(serviceYear, result.filename),
			onError: async (error, { stale }) => {
				if (stale) return;
				if (serverErrorCode(error) === "territory_servant_required") await endServantMode();
				else if (isScopeError(error)) await handleScopeError(error);
				else message(error instanceof Error ? error.message : "The S-13 territory record could not be prepared.", "error", true);
			},
		});
	}

	function openTerritoryRequestDialog() {
		const groups = state.requestGroups;
		if (groups.length === 0) {
			message("No groups are available for a territory request.", "error", true);
			return;
		}
		let selectedGroupId = groups[0].id;
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Request a territory card"));
			overlay.append(element("p", "clm-help", "Ask a territory manager for an available card for the group."));
			const picker = document.createElement("select");
			for (const group of groups) {
				const option = document.createElement("option");
				option.value = String(group.id);
				option.textContent = group.label;
				picker.append(option);
			}
			picker.addEventListener("change", () => { selectedGroupId = Number(picker.value); });
			overlay.append(labeledControl("Group", picker));
			const noteLabel = element("label", "", "Note for the manager");
			const note = document.createElement("textarea");
			note.rows = 2;
			note.maxLength = 500;
			note.placeholder = "Optional";
			noteLabel.append(note);
			overlay.append(noteLabel);
			const send = element("button", "", "Send request");
			send.type = "button";
			send.addEventListener("click", () => {
				saveSwapMutation({
					method: "POST",
					path: "territory-requests",
					build: () => ({ territoryId: null, groupId: selectedGroupId, note: note.value.trim() }),
					successMessage: "Territory request sent.",
				});
			});
			overlay.append(send);
		});
	}

	/**
	 * The button that opened a card is gone with the list: the card's title takes the focus. Not
	 * from somebody who went on to another section, a dialog or the bars while the card loaded.
	 */
	function focusOpenedTerritoryCard() {
		if (!sectionShown("territory") || state.dialog) return;
		const active = document.activeElement;
		if (active && active !== document.body && active !== document.documentElement) return;
		const heading = content.querySelector("h2");
		adminFocusSectionHeading(heading);
		heading?.scrollIntoView?.({ block: "center" });
	}

	/** Back from a card: to the button that opened it, or to the page's title when that card is not listed any more. */
	function focusTerritoryCardOpener(territoryId) {
		if (!sectionShown("territory") || state.dialog) return;
		const opener = [...content.querySelectorAll("button")]
			.find((button) => button.dataset.clmTerritoryControl === `card-${territoryId}` && !button.disabled && !button.closest?.("[hidden]"));
		if (!opener) {
			adminFocusSectionHeading(titleHeading);
			return;
		}
		adminFocusElement(opener);
		opener.scrollIntoView?.({ block: "center" });
	}

	function openTerritoryDetail(territoryId) {
		if (state.territoryFromCache && offline) {
			setLocalBusy(true);
			offline.loadMap(territoryId).then(
				(entry) => {
					if (!state.mounted) return;
					if (!entry) {
						sectionMessage("territory", "This territory map is not saved on this device.", "error", true);
						return;
					}
					state.detailTerritoryId = territoryId;
					state.detail = entry.detail;
					renderTerritoryDetail(entry.detail, { offlineEntry: entry });
					focusOpenedTerritoryCard();
					sectionMessage("territory", "");
				},
				() => sectionMessage("territory", "The saved territory card could not be opened.", "error", true)
			).finally(() => setLocalBusy(false));
			return;
		}
		setLocalBusy(true);
		sectionMessage("territory", "Opening territory card…");
		const path = servantMode()
			? `territory-servant/cards/${encodeURIComponent(territoryId)}`
			: `territory-cards/${encodeURIComponent(territoryId)}`;
		client.request("GET", path, { timeoutMs: READ_TIMEOUT_MS }).then(parseTerritoryCard).then(
			(detail) => {
				state.detailTerritoryId = territoryId;
				state.detail = detail;
				renderTerritoryDetail(detail);
				focusOpenedTerritoryCard();
				sectionMessage("territory", "");
			},
			async (error) => {
				if (offline && offline.shouldFallbackToOffline(error)) {
					const entry = await offline.loadMap(territoryId).catch(() => null);
					if (entry && state.mounted) {
						// Territory now shows the saved maps, so Back lists them all.
						if (!(await useSavedTerritoryMaps())) {
							state.territoryFromCache = true;
							state.cachedTerritoryCards = [{ detail: entry.detail, savedAt: entry.savedAt }];
							state.territorySavedAt = entry.savedAt;
						}
						if (!state.mounted) return;
						state.detailTerritoryId = territoryId;
						state.detail = entry.detail;
						renderTerritoryDetail(entry.detail, { offlineEntry: entry });
						focusOpenedTerritoryCard();
						sectionMessage("territory", "Showing downloaded territory map while offline.", "warning");
						return;
					}
				}
				if (error?.status === 401) {
					await offline?.clearAll().catch(() => {});
				}
				if (serverErrorCode(error) === "territory_servant_required") {
					endServantMode().catch(() => {});
					return;
				}
				if (isScopeError(error)) {
					handleScopeError(error).catch(() => {});
					return;
				}
				sectionMessage("territory", error instanceof Error ? error.message : "The card could not be loaded.", "error", true);
			}
		).finally(() => setLocalBusy(false));
	}

	function renderTerritoryDetail(detail, { offlineEntry = null } = {}) {
		if (!sectionShown("territory")) return;
		revokePreviews();
		content.replaceChildren();
		const isOffline = Boolean(offlineEntry) || state.territoryFromCache;
		const back = element("button", "", "Back to territory cards");
		back.type = "button";
		back.addEventListener("click", () => {
			if (state.territoryFromCache) renderOfflinePortfolio();
			else renderPortfolio();
			focusTerritoryCardOpener(detail.territoryId);
		});
		content.append(back);
		if (isOffline) {
			const savedAt = offlineEntry?.savedAt || state.territorySavedAt;
			// Online with only the servant check failed: the list says "Showing saved copy", so the card does too.
			content.append(state.territoryFromCache && state.territoryServantUnchecked
				? offlineBanner(savedAt, "Read-only saved copy. The territory servant tools could not be checked.", "Showing saved copy")
				: offlineBanner(savedAt, "Read-only offline copy."));
		}
		content.append(element("h2", "clm-section-title", `Territory ${detail.number}`));
		const servant = servantMode() ? state.servant : null;
		if (servant) {
			const index = servant.portfolio.cards.findIndex((card) => card.territoryId === detail.territoryId);
			const cardState = index >= 0 ? servant.cardStates[index] : null;
			if (cardState) {
				content.append(element("p", "clm-assignment-role", territoryHolderText(cardState)));
				if (!isOffline) {
					if (cardState.holder) {
						const returned = element("button", "", "Mark returned");
						returned.type = "button";
						returned.addEventListener("click", () => openMarkReturnedDialog(detail, cardState));
						content.append(returned);
					} else if (cardState.issuable) {
						const giveOut = element("button", "", "Give out");
						giveOut.type = "button";
						giveOut.addEventListener("click", () => openGiveOutDialog(detail, cardState));
						content.append(giveOut);
					} else {
						content.append(element("p", "clm-help", "This card is not given out by a group. Change that in WordPress."));
					}
				}
			}
		} else if (!isOffline && hasScope("territories:complete")) {
			const complete = element("button", "", "Mark complete");
			complete.type = "button";
			complete.addEventListener("click", () => openTerritoryCompleteDialog(detail));
			content.append(complete);
		}
		const summary = element("section", "clm-app-card");
		summary.append(element("h3", "clm-assignment-title", territoryLocalityLabel(detail.locality)));
		summary.append(element("p", "", `Responsible: ${detail.responsibleLabel}`));
		summary.append(element("p", "", `Purpose: ${territoryPurposeLabel(detail.allocationPurpose)}`));
		if (specialTerritoryType(detail)) summary.append(element("p", "", `Type: ${specialTerritoryType(detail)}`));
		if (detail.assignedDate) summary.append(element("p", "", `Assigned: ${friendlyDate(detail.assignedDate)}`));
		if (detail.estimatedCompletionDate) summary.append(element("p", "", `Target: ${friendlyDate(detail.estimatedCompletionDate)}`));
		content.append(summary);
		content.append(element("h3", "clm-section-title", "Saved S-12 preview"));
		const showPreviewBytes = (status, bytes) => {
			const url = URL.createObjectURL(new Blob([bytes], { type: "image/jpeg" }));
			bytes.fill(0);
			state.previewUrls.push(url);
			const image = document.createElement("img");
			image.src = url;
			image.alt = `Saved S-12 card for territory ${detail.number}`;
			image.style.maxWidth = "100%";
			status.replaceWith(image);
		};
		if (!detail.mapCard) {
			content.append(element("p", "clm-empty-state", "This territory does not have a saved S-12 image yet. An administrator can create or save it in WordPress."));
		} else if (offlineEntry?.jpegBytes) {
			const status = element("p", "", "Loading saved territory map…");
			content.append(status);
			showPreviewBytes(status, offlineEntry.jpegBytes);
		} else {
			const status = element("p", "", `Loading the secure territory card (captured ${detail.mapCard.capturedAt})…`);
			content.append(status);
			const previewPath = servant
				? `territory-servant/cards/${encodeURIComponent(detail.territoryId)}/preview`
				: `territory-cards/${encodeURIComponent(detail.territoryId)}/preview`;
			client.requestBytes(previewPath, {
				expectedRevision: detail.mapCard.revision,
				expectedSize: detail.mapCard.byteSize,
				timeoutMs: READ_TIMEOUT_MS,
			}).then(
				(bytes) => {
					if (!state.mounted || state.detailTerritoryId !== detail.territoryId) return;
					showPreviewBytes(status, bytes);
				},
				async (error) => {
					if (!state.mounted || state.detailTerritoryId !== detail.territoryId) return;
					if (offline && offline.shouldFallbackToOffline(error)) {
						const cached = await offline.loadMap(detail.territoryId).catch(() => null);
						if (cached && state.mounted && state.detailTerritoryId === detail.territoryId) {
							showPreviewBytes(status, cached.jpegBytes);
							return;
						}
					}
					if (error?.status === 401) {
						await offline?.clearAll().catch(() => {});
					}
					if (serverErrorCode(error) === "territory_servant_required") {
						endServantMode().catch(() => {});
						return;
					}
					if (isScopeError(error)) {
						handleScopeError(error).catch(() => {});
						return;
					}
					status.textContent = error instanceof Error ? error.message : "Preview unavailable.";
					status.className = "clm-app-notice clm-app-notice--error";
				}
			);
		}
		content.append(element("h3", "clm-section-title", "Highlighted roads \u2014 text alternative"));
		if (detail.highlightedRoads.length === 0) {
			content.append(element("p", "clm-empty-state", "No highlighted road names were supplied with this card."));
		} else {
			content.append(element("p", "", `${detail.highlightedRoads.length} highlighted road names are available.`));
			const list = element("div", "clm-assignment-list");
			for (const road of detail.highlightedRoads) {
				list.append(element("p", "clm-app-card", road));
			}
			content.append(list);
		}
		content.append(element("p", "clm-help", "Edit territory boundaries, roads, assignments, and card framing in WordPress."));
	}

	function openTerritoryCompleteDialog(detail) {
		const today = congregationToday();
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `Mark territory ${detail.number} complete?`));
			overlay.append(element("p", "clm-help", "The card leaves your open list. Managers can still correct the date in WordPress."));
			const dateLabel = element("label", "", "Completion date");
			const date = document.createElement("input");
			date.type = "date";
			date.value = today;
			// For the calendar; WordPress decides, and refuses a day after its own today.
			date.max = today;
			dateLabel.append(date);
			overlay.append(dateLabel);
			const confirm = element("button", "", "Mark complete");
			confirm.type = "button";
			confirm.addEventListener("click", () => {
				const completed = date.value;
				if (!isValidIsoDate(completed)) {
					message("Choose a completion date.", "error", true, { control: date });
					return;
				}
				saveSwapMutation({
					method: "POST",
					path: `territory-cards/${encodeURIComponent(detail.territoryId)}/complete`,
					build: () => ({ dateCompleted: completed }),
					successMessage: "Territory marked complete.",
				});
			});
			overlay.append(confirm);
		});
	}

	function openTerritoryApproveDialog(request) {
		if (servantMode()) {
			openServantApproveDialog(request);
			return;
		}
		let assigneeType = "group";
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `Approve ${requestTitle(request)}?`));
			overlay.append(element("p", "clm-help", "The service year defaults to the congregation\u2019s current one."));
			const nameLabel = element("label", "", "Circuit overseer name");
			const name = document.createElement("input");
			name.type = "text";
			name.maxLength = 190;
			nameLabel.append(name);
			nameLabel.hidden = true;
			const setAssigneeType = (nextType) => {
				assigneeType = nextType;
				nameLabel.hidden = assigneeType !== "circuit_overseer";
			};
			const groupChoice = document.createElement("label");
			const groupRadio = document.createElement("input");
			groupRadio.type = "radio";
			groupRadio.name = "clm-assignee-type";
			groupRadio.checked = true;
			groupRadio.addEventListener("change", () => { setAssigneeType("group"); });
			groupChoice.append(groupRadio, document.createTextNode("Service group \u2014 assign the card to the requesting group"));
			const overseerChoice = document.createElement("label");
			const overseerRadio = document.createElement("input");
			overseerRadio.type = "radio";
			overseerRadio.name = "clm-assignee-type";
			overseerRadio.addEventListener("change", () => { setAssigneeType("circuit_overseer"); });
			overseerChoice.append(overseerRadio, document.createTextNode("Circuit overseer \u2014 record a visiting circuit overseer by name"));
			const assigneeGroup = fieldsetGroup("Assign territory to");
			assigneeGroup.append(groupChoice, overseerChoice);
			overlay.append(assigneeGroup, nameLabel);
			const dateLabel = element("label", "", "Date assigned");
			const dateAssigned = document.createElement("input");
			dateAssigned.type = "date";
			dateAssigned.value = congregationToday();
			dateAssigned.min = TERRITORY_EARLIEST_DATE;
			dateLabel.append(dateAssigned);
			overlay.append(dateLabel);
			const confirm = element("button", "", "Approve request");
			confirm.type = "button";
			confirm.addEventListener("click", () => {
				const assigned = dateAssigned.value;
				if (!isValidIsoDate(assigned)) {
					message("Choose an assignment date.", "error", true, { control: dateAssigned });
					return;
				}
				// A year left half typed is a date too: "202" gives 0202.
				if (assigned < TERRITORY_EARLIEST_DATE) {
					message("Check the year of the assignment date.", "error", true, { control: dateAssigned });
					return;
				}
				const overseerName = name.value.trim();
				if (assigneeType === "circuit_overseer" && overseerName === "") {
					message("Enter the circuit overseer\u2019s name.", "error", true, { control: name, related: [groupRadio] });
					return;
				}
				// Only with a circuit overseer: WordPress refuses the field, even empty, with a group.
				const body = assigneeType === "circuit_overseer"
					? { assigneeType, circuitOverseerName: overseerName, dateAssigned: assigned }
					: { assigneeType, dateAssigned: assigned };
				saveSwapMutation({
					method: "POST",
					path: `territory-requests/${encodeURIComponent(request.id)}/approve`,
					build: () => body,
					successMessage: "Request approved.",
				});
			});
			overlay.append(confirm);
		});
	}

	/* ---------------- Notice board ----------------------------------- */

	const NOTICE_TITLE_LIMIT = 120;
	const NOTICE_BODY_LIMIT = 4000;
	const PINNED_NOTICE_HELP = "The pinned notice stands open at the top of the Overview, until you unpin it or it ends. Only one can be pinned: pinning this one unpins the other.";
	const NOTICE_DAYS = [7, 14, 30, 60, 90, 180, 365];
	const NOTICE_AUDIENCES = [
		["all", "All publishers"],
		["elders", "Elders"],
		["ministerial_servants", "Ministerial servants"],
		["pioneers", "Pioneers"],
		["group", "One field service group"],
	];
	// The second list is for a page that still holds the core from before the notice board (see newerCoreFunction).
	const noticeCategories = Object.entries(coreNamespace.NOTICE_CATEGORY_LABELS || {
		general: "General",
		letters: "Letters",
		accounts: "Accounts",
		schedules: "Schedules",
		field_service: "Field service",
	});
	const fileSize = newerCoreFunction("fileSizeText") || ((bytes) => `${Math.ceil(bytes / 1024)} KB`);

	function parseCongregationMessages(response) {
		if (!response || typeof response !== "object" || Array.isArray(response)) {
			throw new Error("The messages response is invalid.");
		}
		if (!Array.isArray(response.messages)) {
			throw new Error("The messages response is invalid.");
		}
		const messages = response.messages.map((raw) => {
			if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
				throw new Error("The messages response is invalid.");
			}
			const id = reqString(raw.id, "message ID", 64);
			if (!ID_PATTERN.test(id)) throw new Error("The messages response is invalid.");
			return {
				id,
				title: looseText(raw.title, "title", 2 * NOTICE_TITLE_LIMIT),
				// With noText nobody wrote the body: it is there for older apps.
				body: raw.noText === true ? "" : looseMultilineText(raw.body, "message", 2 * NOTICE_BODY_LIMIT),
				category: looseText(raw.category, "category", 64) || "general",
				isPinned: optBool(raw.isPinned),
				isStanding: optBool(raw.isStanding),
				audienceType: looseText(raw.audienceType, "audience", 64) || "all",
				audienceGroupId: Number.isSafeInteger(raw.audienceGroupId) ? raw.audienceGroupId : null,
				audienceLabel: looseText(raw.audienceLabel, "audience", 500),
				authorName: looseText(raw.authorName, "author", 500),
				createdAt: looseText(raw.createdAt, "sent date", 64),
				expiresAt: looseText(raw.expiresAt, "expiry date", 64),
				mine: optBool(raw.mine),
				// Absent on a plugin before 0.1.318, and for who only reads the board.
				revision: looseText(raw.revision, "notice version", 64),
				files: (Array.isArray(raw.attachments) ? raw.attachments : []).map((file) => {
					const fileId = reqString(file?.id, "file ID", 64);
					if (!ID_PATTERN.test(fileId)) throw new Error("The messages response is invalid.");
					return {
						id: fileId,
						name: looseText(file.fileName, "file name", 255) || "File",
						mimeType: reqString(file.mimeType, "file type", 100),
						byteSize: reqInt(file.byteSize, "file size"),
					};
				}),
			};
		});
		return {
			messages,
			canSend: reqBool(response.canSend, "canSend"),
			version: looseText(response.version, "messages version", 256),
			groups: (Array.isArray(response.groups) ? response.groups : []).map((group) => ({
				id: reqInt(group?.id, "group"),
				label: looseText(group.label, "group", 500),
			})),
			// Absent on a plugin before 0.1.330, where every notice needs a text.
			textOptional: optBool(response.textOptional),
			// A page that still holds an older ./core adds no files until it is opened again.
			...(newerCoreFunction("noticeFileLimits")?.(response) ?? { filesEnabled: false, filesSetupMessage: "" }),
		};
	}

	function messageLength(text) {
		return Array.from(String(text).trim()).length;
	}

	function noticeSelect(options, value) {
		const picker = document.createElement("select");
		for (const [key, label] of options) {
			const option = document.createElement("option");
			option.value = String(key);
			option.textContent = label;
			picker.append(option);
		}
		picker.value = String(value);
		return picker;
	}

	function noticeCheckbox(text, checked) {
		const label = element("label", "clm-storage-toggle");
		const box = document.createElement("input");
		box.type = "checkbox";
		box.checked = checked;
		label.append(box, document.createTextNode(` ${text}`));
		return { label, box };
	}

	/**
	 * The fields of a notice, for a new one or [notice] being corrected. The document goes after
	 * titleField; setFileCount() says how many files the notice has, and with one the text is optional.
	 * payload() is what WordPress gets; it throws what is still missing.
	 */
	function noticeFields(data, notice = null) {
		const node = element("div", "clm-notice-form");
		const title = document.createElement("input");
		title.type = "text";
		title.maxLength = NOTICE_TITLE_LIMIT;
		title.value = notice?.title ?? "";
		const body = document.createElement("textarea");
		body.rows = 5;
		body.value = notice?.body ?? "";
		const count = element("p", "clm-help");
		const showCount = () => { count.textContent = `${messageLength(body.value)} / ${NOTICE_BODY_LIMIT}`; };
		body.addEventListener("input", showCount);
		showCount();
		const titleField = labeledControl(`Title (up to ${NOTICE_TITLE_LIMIT} characters)`, title);
		const bodyField = labeledControl("", body);
		let textMayBeEmpty = false;
		const setFileCount = (fileCount) => {
			textMayBeEmpty = data.textOptional && fileCount > 0;
			bodyField.firstElementChild.textContent = textMayBeEmpty
				? "Text (optional)"
				: `Text (up to ${NOTICE_BODY_LIMIT.toLocaleString("en")} characters)`;
		};
		setFileCount(notice?.files.length ?? 0);

		const category = noticeSelect(noticeCategories, notice?.category ?? "general");
		const audience = noticeSelect(NOTICE_AUDIENCES, notice?.audienceType ?? "all");
		const groups = data.groups.map((group) => [group.id, group.label]);
		// A notice for a group that is no longer active keeps it.
		if (notice?.audienceGroupId && !data.groups.some((group) => group.id === notice.audienceGroupId)) {
			groups.push([notice.audienceGroupId, notice.audienceLabel]);
		}
		const group = noticeSelect(groups, notice?.audienceGroupId ?? groups[0]?.[0] ?? "");
		const groupField = labeledControl("Group", group);
		const showGroup = () => { groupField.hidden = audience.value !== "group"; };
		audience.addEventListener("change", showGroup);
		showGroup();

		const days = NOTICE_DAYS.map((count) => [count, `${count} days from today`]);
		const until = notice === null
			? noticeSelect([...days, ["standing", "Until it is turned off"]], 30)
			: noticeSelect([
				["keep", notice.isStanding ? "Until it is turned off" : `Until ${noticeTime(notice.expiresAt)}, as now`],
				...days,
				...(notice.isStanding ? [] : [["standing", "Until it is turned off"]]),
			], "keep");
		const pin = noticeCheckbox("Pin to the top", notice?.isPinned ?? false);
		// Once a pin was sent, the box is always sent: the first try may be saved although its answer was lost.
		let pinSent = notice === null;
		const initial = {
			title: title.value,
			body: body.value,
			category: category.value,
			audience: audience.value,
			group: audience.value === "group" ? group.value : "",
			until: until.value,
			pin: pin.box.checked,
		};
		node.append(
			titleField,
			bodyField,
			count,
			labeledControl("Category", category),
			labeledControl("Who sees it", audience),
			groupField,
			labeledControl("Show it", until),
			pin.label,
			element("p", "clm-help", PINNED_NOTICE_HELP)
		);
		return {
			node,
			titleField,
			setFileCount,
			audienceText: () => (audience.value === "group"
				? group.selectedOptions[0]?.textContent
				: audience.selectedOptions[0]?.textContent) || "",
			typed: () => title.value.trim() !== "" || body.value.trim() !== "",
			isDirty: () => title.value !== initial.title
				|| body.value !== initial.body
				|| category.value !== initial.category
				|| audience.value !== initial.audience
				|| (audience.value === "group" ? group.value : "") !== initial.group
				|| until.value !== initial.until
				|| pin.box.checked !== initial.pin,
			payload() {
				if (messageLength(title.value) < 1) throw new Error("Write a title first.");
				if (messageLength(body.value) < 1 && !textMayBeEmpty) {
					throw new Error(data.textOptional && data.filesEnabled ? "Write the text, or add a document or picture." : "Write the text first.");
				}
				if (messageLength(body.value) > NOTICE_BODY_LIMIT) {
					throw new Error(`The text can be up to ${NOTICE_BODY_LIMIT.toLocaleString("en")} characters.`);
				}
				if (audience.value === "group" && !group.value) throw new Error("There is no active group to choose.");
				const payload = {
					title: title.value.trim(),
					body: body.value.trim(),
					category: category.value,
					audienceType: audience.value,
					audienceGroupId: audience.value === "group" ? Number(group.value) : null,
				};
				// Someone else may have pinned the notice since: only a box changed here is sent.
				pinSent = pinSent || pin.box.checked !== notice.isPinned;
				if (pinSent) payload.isPinned = pin.box.checked;
				if (notice?.revision) payload.revision = notice.revision;
				if (until.value === "standing") payload.isStanding = true;
				else if (until.value !== "keep") {
					payload.isStanding = false;
					payload.expiryDays = Number(until.value);
				}
				return payload;
			},
		};
	}

	function parseNoticeControlKey(key) {
		if (typeof key !== "string" || !key.startsWith("notice:")) return { noticeId: null, isFile: false };
		const rest = key.slice("notice:".length);
		const fileMarker = ":file:";
		const filePos = rest.indexOf(fileMarker);
		if (filePos !== -1) return { noticeId: rest.slice(0, filePos), isFile: true };
		const lastColon = rest.lastIndexOf(":");
		if (lastColon === -1) return { noticeId: null, isFile: false };
		return { noticeId: rest.slice(0, lastColon), isFile: rest.slice(lastColon + 1) === "file-add" };
	}

	function captureNoticeFocusDescriptor(trigger) {
		if (!(trigger instanceof HTMLElement) || !content.contains(trigger)) return null;
		const control = trigger.closest?.("[data-clm-notice-control]") || trigger;
		const key = control?.dataset?.clmNoticeControl ?? null;
		const article = trigger.closest?.("article[data-clm-notice-id]") || null;
		const articles = [...content.querySelectorAll("article[data-clm-notice-id]")];
		const noticeIndex = article ? articles.indexOf(article) : -1;
		const parsed = parseNoticeControlKey(key);
		const noticeId = article?.dataset?.clmNoticeId ?? parsed.noticeId;
		let fileIndex = null;
		if (article && parsed.isFile) {
			const rows = [...article.querySelectorAll(".clm-notice-attachment-row")];
			const row = trigger.closest?.(".clm-notice-attachment-row") || null;
			const foundRow = row ? rows.indexOf(row) : -1;
			fileIndex = foundRow >= 0 ? foundRow : rows.length;
		}
		if (!key && !noticeId) return null;
		return {
			key,
			noticeId,
			noticeIndex: noticeIndex >= 0 ? noticeIndex : null,
			fileIndex,
			isFile: parsed.isFile,
		};
	}

	function captureNoticeFocusTarget({ includeDialogOpener = false } = {}) {
		if (includeDialogOpener && state.dialogController?.opener instanceof HTMLElement) {
			return captureNoticeFocusDescriptor(state.dialogController.opener);
		}
		if (state.dialog) return null;
		return captureNoticeFocusDescriptor(document.activeElement);
	}

	function findNoticeFocusReplacement(target, host) {
		if (!target || !host) return null;
		const descriptor = typeof target === "string"
			? { key: target, ...parseNoticeControlKey(target), noticeIndex: null, fileIndex: null }
			: target;
		const { key, noticeId, noticeIndex, fileIndex, isFile } = descriptor;
		const controls = [...host.querySelectorAll("[data-clm-notice-control]")];
		const exact = key ? controls.find((el) => el.dataset?.clmNoticeControl === key && !el.disabled) : null;
		if (exact) return exact;
		const articles = [...host.querySelectorAll("article[data-clm-notice-id]")];
		const article = noticeId ? articles.find((el) => el.dataset?.clmNoticeId === noticeId) : null;
		if (article) {
			if (isFile) {
				const rows = [...article.querySelectorAll(".clm-notice-attachment-row")];
				if (rows.length > 0) {
					const rowIndex = Math.max(0, Math.min(fileIndex ?? 0, rows.length - 1));
					const row = rows[rowIndex];
					const rowControl = row?.querySelector('[data-clm-notice-control$=":remove"]:not(:disabled)')
						|| row?.querySelector('[data-clm-notice-control]:not(:disabled)')
						|| row?.querySelector('button:not(:disabled)');
					if (rowControl) return rowControl;
				}
				const addFile = controls.find((el) => el.dataset?.clmNoticeControl === `notice:${noticeId}:file-add` && !el.disabled);
				if (addFile) return addFile;
			}
			const pinButton = controls.find((el) => el.dataset?.clmNoticeControl === `notice:${noticeId}:pin` && !el.disabled);
			if (pinButton) return pinButton;
			const articleControl = article.querySelector("button:not(:disabled), input:not(:disabled)");
			if (articleControl) return articleControl;
		}
		if (articles.length > 0) {
			const nextIndex = Math.max(0, Math.min(noticeIndex ?? 0, articles.length - 1));
			const nextArticle = articles[nextIndex];
			const primary = nextArticle?.querySelector(".clm-notice-actions button:not(:disabled)")
				|| nextArticle?.querySelector("button:not(:disabled)")
				|| nextArticle?.querySelector("input:not(:disabled)");
			if (primary) return primary;
		}
		return null;
	}

	/**
	 * The Open button of a file of a notice. A phone that lets a file be shared only right after a
	 * tap gets "Tap to open" once the file is here ([opener] then says "needs-tap").
	 */
	function noticeOpenButton(name, opener, { shown, focusBack, say, idleClass = "" }) {
		const open = element("button", idleClass, "Open");
		open.type = "button";
		let readyForTap = false;
		const label = (text, className) => {
			open.textContent = text;
			open.setAttribute("aria-label", `${text} ${name}`);
			open.className = className;
		};
		label("Open", idleClass);
		open.addEventListener("click", () => adminRunWithBusyButtonFocus(open, async () => {
			readyForTap = false;
			label("Opening\u2026", open.className);
			try {
				const outcome = await opener();
				if (outcome === "needs-tap" && shown()) {
					readyForTap = true;
					label("Tap to open", "clm-button clm-button--primary");
					say("The file is ready. Tap to open.", "success");
				} else if (outcome === "downloaded") {
					say("The file was downloaded. Open it from your Files or Downloads.", "success");
				}
			} catch (error) {
				if (isScopeError(error)) await handleScopeError(error);
				else say(error instanceof Error ? error.message : "The file could not be opened.", "error");
			} finally {
				if (!readyForTap) label("Open", idleClass);
			}
		}, { shouldRestore: focusBack }));
		return open;
	}

	/** Sends a change of the board, then draws the list WordPress answers with. */
	async function saveNotice(send, done, failed) {
		const pressed = document.activeElement;
		let restoreKey = captureNoticeFocusTarget({ includeDialogOpener: true });
		setLocalBusy(true);
		try {
			// Also when no answer came, or the section was left meanwhile: it may have been changed.
			const raw = await send().finally(() => {
				if (state.mounted) readAgainAfterChange(CHANGED_IN.messages);
			});
			const answer = parseCongregationMessages(raw);
			takeBoard(raw);
			// Somebody who went on to another field while it saved is not taken back to the notice.
			const focused = document.activeElement;
			const movedOn = !state.dialog && focused && focused !== document.body && focused !== pressed && focused.isConnected;
			if (movedOn) restoreKey = null;
			closeDialog({ restoreFocus: false });
			await renderMessagesTab(answer, { restoreKey });
			// Drawn again: the form for a new notice stays, but taking it out took the focus from its field.
			if (movedOn && focused.isConnected && document.activeElement === document.body) adminFocusElement(focused);
			message(done, "success");
			return true;
		} catch (error) {
			if (isScopeError(error)) {
				closeDialog();
				await handleScopeError(error);
			} else {
				// Someone else changed the notice: the list behind the dialog shows it as it is now.
				// A list from before the plugin was updated has no revisions yet. And when WordPress asks
				// for a text or a file, a file that this page still shows may be gone.
				if (["stale_row", "revision_required", "message_required", "file_required"].includes(serverErrorCode(error))) await renderMessagesTab();
				message(error instanceof Error ? error.message : failed, "error", true);
			}
			return false;
		} finally {
			setLocalBusy(false);
		}
	}

	function newNoticeForm(data) {
		const fields = noticeFields(data);
		const node = element("section", "clm-app-card");
		node.append(element("h3", "clm-section-title", "New notice"), fields.node);
		const post = element("button", "clm-button clm-button--primary", "Post notice");
		post.type = "button";
		post.dataset.clmNoticeControl = "post-notice";
		const fileField = data.filesEnabled ? coreNamespace.noticeFileField(document, {
			limits: data,
			textOptional: data.textOptional,
			reading: setLocalBusy,
			failed: (text) => message(text, "error", true),
			changed: (files) => fields.setFileCount(files.length),
			focusAfter: () => post,
		}) : null;
		if (fileField !== null) {
			fields.titleField.after(...fileField.nodes);
		} else if (data.filesSetupMessage) {
			node.append(element("p", "clm-help", data.filesSetupMessage));
		}
		post.addEventListener("click", () => {
			let payload;
			try {
				payload = fields.payload();
			} catch (error) {
				message(error.message, "error", true);
				return;
			}
			const files = fileField?.files() ?? [];
			if (files.length > 0) {
				payload.attachments = files.map(({ fileName, mimeType, contentBase64 }) => ({ fileName, mimeType, contentBase64 }));
			}
			openConfirmDialog({
				title: "Post this notice?",
				body: `For: ${fields.audienceText()}. Their phones are told there is a new notice.`,
				quote: `${payload.title}\n${payload.body || files.map((file) => file.fileName).join(", ")}`,
				confirmLabel: "Post",
				onConfirm: () => saveNotice(
					async () => {
						const answer = await client.request("POST", "messages", { query: { board: "1" }, body: payload });
						state.noticeForm = null;
						return answer;
					},
					"Notice posted.",
					"The notice could not be posted."
				),
			});
		});
		node.append(post);
		return { node, typed: () => fields.typed() || (fileField !== null && fileField.files().length > 0) };
	}

	function openNoticeEditor(data, notice) {
		let fields = null;
		let editorOverlay = null;
		let confirmController = null;
		// The files it has now. The form stays on the version it was opened on, also when a file goes or
		// comes: somebody else may have changed the words or who sees it, which nobody has read here.
		let currentNotice = notice;
		const closeConfirm = (restoreFocus = false) => {
			if (!confirmController) return;
			const active = confirmController;
			confirmController = null;
			active.close({ restoreFocus, reason: restoreFocus ? "cancel" : "confirm" });
		};
		const openEditorConfirm = ({ title, body, confirmLabel, cancelLabel = "Keep editing", danger = true, onConfirm, opener = null }) => {
			if (confirmController?.isOpen()) return;
			const active = document.activeElement instanceof HTMLElement ? document.activeElement : null;
			const returnTo = opener instanceof HTMLElement
				? opener
				: (active && editorOverlay && editorOverlay.contains(active)
					? active
					: (editorOverlay?.querySelector("input, textarea, select, button") || editorOverlay));
			const confirmBackdrop = element("div", "clm-ops-dialog-overlay clm-discard-confirm-overlay");
			const confirmDialog = element("div", "clm-app-card clm-admin-dialog clm-discard-confirm-dialog");
			confirmDialog.setAttribute("role", "dialog");
			confirmDialog.setAttribute("aria-modal", "true");
			const heading = element("h2", "clm-section-title", title);
			const keepEditing = element("button", "clm-button clm-button--primary", cancelLabel);
			keepEditing.type = "button";
			keepEditing.addEventListener("click", () => closeConfirm(true));
			const confirmButton = element("button", danger ? "clm-app-button--danger" : "clm-button clm-button--primary", confirmLabel);
			confirmButton.type = "button";
			confirmButton.addEventListener("click", () => {
				if (state.localBusy) return;
				closeConfirm(false);
				onConfirm();
			});
			const actions = element("div", "clm-discard-confirm-actions");
			actions.append(keepEditing, confirmButton);
			confirmDialog.append(
				heading,
				element("p", "", body),
				actions
			);
			confirmBackdrop.append(confirmDialog);
			panel.append(confirmBackdrop);
			confirmController = mountAdminAccessibleModal({
				overlay: confirmBackdrop,
				dialog: confirmDialog,
				host: panel,
				opener: returnTo instanceof HTMLElement ? returnTo : null,
				initialFocus: keepEditing,
				canDismiss: () => !state.localBusy,
				onClose: () => {
					if (confirmController && !confirmController.isOpen()) confirmController = null;
					syncDialogOpen();
				},
			});
		};
		const openDiscardConfirm = () => openEditorConfirm({
			title: "Discard your changes?",
			body: "Your edits to this notice have not been saved.",
			confirmLabel: "Discard changes",
			cancelLabel: "Keep editing",
			danger: true,
			onConfirm: () => closeDialog({ restoreFocus: true }),
		});
		openDialog((overlay) => {
			editorOverlay = overlay;
			overlay.append(element("h2", "clm-section-title", "Edit notice"));
			fields = noticeFields(data, notice);
			const save = element("button", "", "Save");
			save.type = "button";

			const filesSection = element("div", "clm-notice-attachments");
			const filesHeading = element("p", "clm-board-att-heading", data.textOptional ? "Document or picture" : "Files");
			const filesList = element("div", "clm-notice-attachments");
			let picker = null;
			let addWrap = null;

			const focusAfterFileChange = (removedIndex = -1) => {
				if (picker) picker.disabled = false;
				if (state.dialog !== editorOverlay) return;
				if (removedIndex >= 0) {
					const remaining = [...filesList.querySelectorAll("button[data-clm-editor-file-remove]")].filter((btn) => !btn.disabled);
					if (remaining.length > 0) {
						adminFocusElement(remaining[Math.min(removedIndex, remaining.length - 1)]);
						return;
					}
				}
				if (picker && addWrap && !addWrap.hidden) {
					adminFocusElement(picker);
					return;
				}
				const fallback = filesList.querySelector("button:not(:disabled)") || save;
				adminFocusElement(fallback);
			};

			const saveFileInEditor = async (send, done, failed, removedIndex = -1) => {
				setLocalBusy(true);
				if (picker) picker.disabled = true;
				try {
					const raw = await send().finally(() => {
						if (state.mounted) readAgainAfterChange(CHANGED_IN.messages);
					});
					const answer = parseCongregationMessages(raw);
					takeBoard(raw);
					await renderMessagesTab(answer, { inPlace: true });
					const updated = answer.messages.find((other) => other.id === notice.id) ?? null;
					if (updated) currentNotice = updated;
					if (state.dialog === editorOverlay) {
						showFiles(updated ? updated.files : []);
						focusAfterFileChange(removedIndex);
						message(done, "success");
					}
					return true;
				} catch (error) {
					if (isScopeError(error)) {
						closeDialog();
						await handleScopeError(error);
					} else {
						if (["stale_row", "revision_required", "message_required", "file_required"].includes(serverErrorCode(error))) {
							await renderMessagesTab(null, { inPlace: true });
							const updated = state.messages?.messages.find((other) => other.id === notice.id) ?? null;
							if (updated) {
								currentNotice = updated;
								if (state.dialog === editorOverlay) showFiles(updated.files);
							}
						}
						if (state.dialog === editorOverlay) {
							focusAfterFileChange(removedIndex);
							message(error instanceof Error ? error.message : failed, "error", true);
						}
					}
					return false;
				} finally {
					if (picker) picker.disabled = false;
					setLocalBusy(false);
				}
			};

			if (data.filesEnabled) {
				picker = document.createElement("input");
				picker.type = "file";
				picker.accept = coreNamespace.NOTICE_FILE_TYPES;
				picker.dataset.clmNoticeControl = `editor:${notice.id}:file-add`;
				picker.addEventListener("change", () => {
					const [file] = picker.files;
					picker.value = "";
					if (!file) return;
					saveFileInEditor(
						async () => client.request("POST", noticeFilesPath(currentNotice), {
							body: {
								...await coreNamespace.readNoticeFile(file, data, currentNotice.files.map((other) => other.byteSize)),
								...(notice.revision ? { revision: notice.revision } : {}),
							},
						}),
						"File added.",
						"The file could not be added."
					);
				});
				addWrap = labeledControl("Add a file", picker);
			}

			const helpText = data.filesEnabled
				? [
					"A PDF or a picture.",
					...(data.textOptional ? ["With a file, the text is optional."] : []),
					"Files are added and removed at once, without Save.",
				].join(" ")
				: String(data.filesSetupMessage || "");
			const filesHelp = element("p", "clm-help", helpText);
			filesHelp.hidden = helpText === "";

			const showFiles = (files) => {
				fields.setFileCount(files.length);
				filesList.replaceChildren();
				for (let i = 0; i < files.length; i += 1) {
					const file = files[i];
					const row = element("div", "clm-notice-attachment-row");
					row.append(element("span", "clm-notice-attachment-name", `${file.name} (${fileSize(file.byteSize)})`));
					const open = fileOpenButton(`${noticeFilesPath(currentNotice)}/${encodeURIComponent(file.id)}`, file, "messages", () => state.dialog === editorOverlay, (text, kind) => message(text, kind, kind === "error", { inDialog: true }));
					if (open) row.append(open);
					const remove = element("button", "clm-button", "Remove");
					remove.type = "button";
					remove.dataset.clmEditorFileRemove = String(i);
					remove.setAttribute("aria-label", `Remove ${file.name}`);
					remove.addEventListener("click", () => {
						openEditorConfirm({
							title: "Remove this file?",
							body: `${file.name} is deleted from the notice.`,
							confirmLabel: "Remove",
							cancelLabel: "Keep file",
							danger: true,
							opener: remove,
							onConfirm: () => saveFileInEditor(
								() => client.request("DELETE", `${noticeFilesPath(currentNotice)}/${encodeURIComponent(file.id)}`),
								"File removed.",
								"The file could not be removed.",
								i
							),
						});
					});
					row.append(remove);
					filesList.append(row);
				}
				filesList.hidden = files.length === 0;
				if (addWrap) addWrap.hidden = !data.filesEnabled || files.length >= data.maxFiles;
				filesSection.hidden = files.length === 0 && !data.filesEnabled && filesHelp.hidden;
			};

			filesSection.append(filesHeading, filesList, ...(addWrap ? [addWrap] : []), filesHelp);
			showFiles(notice.files);
			if (data.filesEnabled || notice.files.length > 0 || (data.textOptional && !filesHelp.hidden)) {
				fields.titleField.after(filesSection);
			}
			save.addEventListener("click", () => {
				let payload;
				try {
					payload = fields.payload();
				} catch (error) {
					message(error.message, "error", true);
					return;
				}
				saveNotice(
					() => client.request("PATCH", `messages/${encodeURIComponent(notice.id)}`, { body: payload }),
					"Notice saved.",
					"The notice could not be saved."
				).then((saved) => {
					// Refused: the list behind this form may have been read again, and tells which files are left.
					const current = saved ? null : state.messages?.messages.find((other) => other.id === notice.id);
					if (current) {
						currentNotice = current;
						showFiles(current.files);
					}
				});
			});
			overlay.append(fields.node, element("p", "clm-help", "Phones are not told again."), save);
		}, () => {
			closeConfirm(false);
		}, undefined, {
			beforeClose: () => {
				if (state.localBusy) return false;
				if (!fields?.isDirty()) return true;
				openDiscardConfirm();
				return false;
			},
		});
	}

	const noticeFilesPath = (notice) => `messages/${encodeURIComponent(notice.id)}/attachments`;

	/** The files of a notice: Open for everyone who sees it, Remove for those who post. */
	function noticeFiles(data, notice) {
		const box = element("div", "clm-notice-attachments");
		const removeButton = (file, label) => {
			const remove = element("button", "", "Remove");
			remove.type = "button";
			remove.dataset.clmNoticeControl = `notice:${notice.id}:file:${file.id}:remove`;
			remove.setAttribute("aria-label", `Remove ${label}`);
			remove.addEventListener("click", () => {
				openConfirmDialog({
					title: "Remove this file?",
					body: `${file.name} is deleted from the notice.`,
					confirmLabel: "Remove",
					danger: true,
					onConfirm: () => saveNotice(
						() => client.request("DELETE", `${noticeFilesPath(notice)}/${encodeURIComponent(file.id)}`),
						"File removed.",
						"The file could not be removed."
					),
				});
			});
			return remove;
		};
		box.append(...noticeFileViews(notice.id, notice.files, {
			section: "messages",
			keptAs: String(data.canSend),
			more: (file, label) => (data.canSend ? [removeButton(file, label)] : []),
		}));
		return box;
	}

	/** "Add a file" on a notice that has room for one. */
	function noticeFileAdder(data, notice) {
		const picker = document.createElement("input");
		picker.type = "file";
		picker.accept = coreNamespace.NOTICE_FILE_TYPES;
		picker.dataset.clmNoticeControl = `notice:${notice.id}:file-add`;
		picker.addEventListener("change", () => {
			const [file] = picker.files;
			picker.value = "";
			if (!file) return;
			saveNotice(
				async () => client.request("POST", noticeFilesPath(notice), {
					body: {
						...await coreNamespace.readNoticeFile(file, data, notice.files.map((other) => other.byteSize)),
						...(notice.revision ? { revision: notice.revision } : {}),
					},
				}),
				"File added.",
				"The file could not be added."
			);
		});
		const box = element("div", "clm-notice-attachments");
		box.append(labeledControl("Add a file", picker));
		return box;
	}

	/**
	 * "Read", or the button that says it was: the notice is not new at the top of the Overview then.
	 * Null for the person's own, which never is, and on a page opened before an update.
	 */
	function noticeReadMark(item, card) {
		if (typeof isNoticeOpened !== "function" || item.mine) return null;
		const notice = { id: item.id, title: item.title, body: item.body, attachments: item.files };
		if (isNoticeOpened(state.overviewMarks.openedNotices, notice)) return element("p", "clm-board-read", "Read");
		const button = element("button", "clm-board-read-btn", "Mark as read");
		button.type = "button";
		button.setAttribute("aria-label", `Mark as read: ${item.title || `Notice from ${item.authorName}`}`);
		button.addEventListener("click", () => {
			markNoticeOpened(notice);
			button.replaceWith(element("p", "clm-board-read", "Read"));
			// The button that was tapped is gone: its own card takes the focus.
			adminFocusSectionHeading(card.querySelector("h4") ?? card);
			externalAnnounce?.("Marked as read");
		});
		return button;
	}

	/** What notices show of their files; null on a page that still holds an older ./core. The page saves those of the pinned one. */
	const noticePreviews = newerCoreFunction("createNoticePreviews")?.({
		fetchBytes: (route, file) => {
			const fetchBytes = () => client.requestFile(route, file);
			return offline?.readWithPinnedFiles ? offline.readWithPinnedFiles(route, file, fetchBytes) : fetchBytes();
		},
	}) ?? null;
	/** The files on the Notice board, each row the same one while the board is drawn again: the pictures stay, and so does the place on the page. */
	const boardFileRows = new Map();

	function noticeFilePath(noticeId, fileId) {
		return `messages/${encodeURIComponent(noticeId)}/attachments/${encodeURIComponent(fileId)}`;
	}

	/**
	 * The files of a notice on the board, as ./core shows them: a picture or the first page of a PDF, and
	 * never their names. more(file, label) are the buttons beside one. A page opened before an update has
	 * the names, and a button that opens each.
	 */
	function noticeFileViews(noticeId, files, { section, isOpen, canOpen = () => true, keptAs = null, more = () => [] }) {
		const labels = newerCoreFunction("noticeFileLabels")?.(files) ?? files.map((file) => file.name);
		const view = newerCoreFunction("noticeFileView");
		return files.map((file, index) => {
			const label = labels[index];
			const route = noticeFilePath(noticeId, file.id);
			const key = `${route} ${label} ${keptAs}`;
			if (keptAs !== null && boardFileRows.has(key)) return boardFileRows.get(key);
			const button = canOpen(route) ? fileOpenButton(route, { ...file, label }, section, isOpen) : null;
			if (button !== null) button.dataset.clmNoticeControl = `notice:${noticeId}:file:${file.id}:open`;
			if (view) {
				const shown = view(document, { file, label, button, readPreview: noticePreviews && (() => noticePreviews.read(route, file)), more: more(file, label) });
				if (keptAs !== null) boardFileRows.set(key, shown);
				return shown;
			}
			const row = element("div", "clm-notice-attachment-row");
			row.append(element("span", "clm-notice-attachment-name", `${label} (${fileSize(file.byteSize)})`), ...[button, ...more(file, label)].filter(Boolean));
			return row;
		});
	}

	/**
	 * A button that hands the file at this route to the share sheet, or downloads it where there is none.
	 * [section] is the tab it stands on. Null on a page opened before an update, whose ./core cannot
	 * do it: open the app again to open files. isOpen() is false once the notice was closed.
	 */
	function fileOpenButton(route, file, section, isOpen = () => true, say = null) {
		const shown = () => sectionShown(section) && isOpen();
		const opener = newerCoreFunction("noticeFileOpener")?.({
			fetchBytes: () => noticePreviews?.bytes(route, file) ?? client.requestFile(route, file),
			fileName: file.name,
			mimeType: file.mimeType,
			isCurrent: shown,
		});
		if (!opener) return null;
		const open = noticeOpenButton(file.label ?? file.name, opener, {
			shown,
			focusBack: () => shown() && (!state.dialog || state.dialog.contains(open)),
			say: (text, kind) => (say ? say(text, kind) : sectionMessage(section, text, kind, kind === "error")),
			// On the Overview its card gives it its look.
			idleClass: section === "messages" ? "clm-button" : "",
		});
		return open;
	}

	/*
	 * Notices that elders write and the Coordinator or Secretary approves (since plugin 0.1.322;
	 * contract: contracts/fixtures/mobile-notice-proposals-v1.json). ./core draws and runs all of it,
	 * as in the participant app: "Write a notice" and "Change" for an elder or the Service Overseer,
	 * what waits, and what was answered. It is kept in memory only. Null on a page that still holds an
	 * older ./core: the board is then as it was before.
	 */
	const noticeProposals = newerCoreFunction("createNoticeProposalsView")?.({
		doc: document,
		headingLevel: 3,
		request: (method, route, body) => client.request(method, route, method === "GET" ? { timeoutMs: READ_TIMEOUT_MS } : { body }),
		fileButton: (route, file, isOpen, sayThere) => fileOpenButton(route, { ...file, name: file.fileName }, "messages", isOpen, sayThere),
		readPreview: noticePreviews && ((route, file) => noticePreviews.read(route, file)),
		openDialog: openProposalForm,
		closeDialog: () => closeDialog(),
		confirm: ({ title, body, confirmLabel, danger, opener }, proceed) => {
			// Safari gives a tapped button no focus, and the dialog hands it back to what had it.
			adminFocusElement(opener);
			openConfirmDialog({
				title,
				body,
				confirmLabel,
				danger,
				onConfirm: () => {
					closeDialog();
					proceed();
				},
			});
		},
		say: (text, kind, focus) => sectionMessage("messages", text, kind, focus),
		failed: async (error) => {
			if (!isScopeError(error)) return false;
			// Off the page until the board is read again. What was written stays in memory.
			noticeProposals.take(null);
			if (proposalForm !== null && state.dialog === proposalForm) closeDialog();
			await handleScopeError(error);
			return true;
		},
		readBoard: async () => (await renderMessagesTab(null, { inPlace: true }) ? state.messages.messages : null),
		changed: proposalsChanged,
	}) ?? null;
	// The form of an elder's notice while it is the dialog on the page.
	let proposalForm = null;

	/** The form of an elder's notice, in this shell's own dialog. Not over another page the person went to. */
	function openProposalForm(build) {
		if (!sectionShown("messages")) return;
		let shown = null;
		const isOpen = () => shown !== null && state.dialog === shown;
		shown = openDialog((overlay) => build(overlay, {
			say: (text, kind = "error", control = null) => {
				if (!isOpen()) return;
				message(text, kind, text !== "" && kind === "error", { inDialog: true, control });
			},
			isOpen,
			saving: (on) => setLocalBusy(on),
		}), () => {
			if (proposalForm === shown) proposalForm = null;
		});
		proposalForm = shown;
	}

	/**
	 * Something was sent, taken back or answered: [list] is what WordPress has after it, or null when
	 * no answer came and it may have been. Only what an approver does here changes what the Overview,
	 * More and the Inbox say.
	 */
	function proposalsChanged(list) {
		if (!state.mounted || !state.approvesNotices) return;
		state.noticesLeftToApprove = list === null ? null : list.waiting.length;
		state.numbersChangedAt.noticesWaiting = state.numbersAsked;
		readAgainAfterChange(CHANGED_IN.messages);
		rereadInboxWithRequests().catch(() => {});
	}

	/**
	 * [answer] is the list a change was just answered with; without it the list is read, and with
	 * [inPlace] the page stays as it is until then. [restoreKey] is the control that gets the focus
	 * back (see captureNoticeFocusTarget). True when the board was drawn.
	 */
	async function renderMessagesTab(answer = null, { inPlace = false, restoreKey = null, tryingAgain = false } = {}) {
		// Called again after a send: an alert may have opened the Inbox meanwhile.
		if (!sectionShown("messages")) return false;
		// A later draw (the person left and an alert brought them back while this one waited) takes over.
		state.messagesRender += 1;
		const render = state.messagesRender;
		const latest = () => render === state.messagesRender;
		let showingNowHeading = null;
		let boardHeading = null;
		const restoreBoardFocus = () => {
			if (restoreKey === null || !latest() || !sectionShown("messages") || state.dialog) return;
			const replacement = findNoticeFocusReplacement(restoreKey, content);
			if (replacement) {
				adminFocusElement(replacement);
			} else if (showingNowHeading) {
				adminFocusSectionHeading(showingNowHeading);
			} else if (boardHeading) {
				adminFocusSectionHeading(boardHeading);
			}
		};
		setLocalBusy(true);
		// Try again stays until the answer, and says that it is trying.
		if (!inPlace && !tryingAgain) content.replaceChildren();
		if (!inPlace && answer === null) boardFileRows.clear();
		try {
			const raw = answer === null ? await client.request("GET", "messages", { query: { board: "1" } }) : null;
			const data = answer ?? parseCongregationMessages(raw);
			if (!latest() || !sectionShown("messages")) return false;
			if (raw !== null) takeBoard(raw);
			state.messages = data;
			boardHeading = element("h2", "clm-section-title", "Notice board");
			content.replaceChildren(boardHeading);
			// The same node each time, so that nothing in it is lost. It hides itself while it is empty.
			if (noticeProposals !== null) content.append(noticeProposals.node);
			if (data.canSend) {
				content.append(element("p", "clm-help", "A new notice stands at the top of the Overview until it is opened. The pinned one stays there, open; only one can be pinned. All notices are under More, Notice board, until the day you choose or until you turn them off."));
				if (!state.noticeForm?.typed()) state.noticeForm = newNoticeForm(data);
				content.append(state.noticeForm.node);
			}
			showingNowHeading = element("h3", "clm-section-title", "Showing now");
			content.append(showingNowHeading);
			if (data.messages.length === 0) content.append(element("p", "clm-empty-state", "No notices are showing."));
			for (const item of data.messages) {
				const article = element("article", "clm-app-card");
				article.dataset.clmNoticeId = String(item.id);
				const facts = [
					item.isPinned ? "Pinned" : "",
					noticeCategories.find(([key]) => key === item.category)?.[1] || "General",
					item.audienceLabel ? `For: ${item.audienceLabel}` : "",
				];
				article.append(element("p", "clm-help", facts.filter(Boolean).join(" \u00B7 ")));
				if (item.title) article.append(element("h4", "clm-message-title", item.title));
				if (item.files.length > 0) article.append(noticeFiles(data, item));
				if (item.body) article.append(element("p", "clm-message-body", item.body));
				const dates = [
					item.authorName,
					item.createdAt ? noticeTime(item.createdAt) : "",
					item.isStanding ? "until turned off" : (item.expiresAt ? `until ${noticeTime(item.expiresAt)}` : ""),
				];
				article.append(element("p", "clm-help", dates.filter(Boolean).join(" \u00B7 ")));
				if (data.canSend && data.filesEnabled && item.files.length < data.maxFiles) article.append(noticeFileAdder(data, item));
				const read = noticeReadMark(item, article);
				if (read !== null) article.append(read);
				// "Change", for who sends notices for approval.
				const change = noticeProposals?.changeButton(item) ?? null;
				if (change !== null) article.append(change);
				if (data.canSend) {
					const name = item.title || "this notice";
					const pin = element("button", "", item.isPinned ? "Unpin" : "Pin");
					pin.type = "button";
					pin.dataset.clmNoticeControl = `notice:${item.id}:pin`;
					pin.setAttribute("aria-label", `${pin.textContent} ${name}`);
					const other = data.messages.find((entry) => entry.isPinned && entry.id !== item.id);
					const pinned = other ? `Notice pinned in place of \u201C${other.title || "the other one"}\u201D.` : "Notice pinned.";
					pin.addEventListener("click", () => saveNotice(
						() => client.request("POST", `messages/${encodeURIComponent(item.id)}/pin`, { body: { pinned: !item.isPinned } }),
						item.isPinned ? "Notice unpinned." : pinned,
						"The notice could not be changed."
					));
					const edit = element("button", "", "Edit");
					edit.type = "button";
					edit.dataset.clmNoticeControl = `notice:${item.id}:edit`;
					edit.setAttribute("aria-label", `Edit ${name}`);
					edit.addEventListener("click", () => openNoticeEditor(data, item));
					const turnOff = element("button", "", "Turn off");
					turnOff.type = "button";
					turnOff.dataset.clmNoticeControl = `notice:${item.id}:turn-off`;
					turnOff.setAttribute("aria-label", adminAccessibleLabel("Turn off", name));
					turnOff.addEventListener("click", () => {
						openConfirmDialog({
							title: "Turn off this notice?",
							body: "It stops showing for everyone and can\u2019t be turned back on.",
							confirmLabel: "Turn off",
							danger: true,
							onConfirm: () => saveNotice(
								() => client.request("POST", `messages/${encodeURIComponent(item.id)}/turn-off`, { query: { board: "1" } }),
								"Notice turned off.",
								"The notice could not be turned off."
							),
						});
					});
					const actions = element("div", "clm-notice-actions");
					actions.append(pin, edit, turnOff);
					article.append(actions);
				}
				content.append(article);
			}
			for (const [key, row] of boardFileRows) {
				if (!row.isConnected) boardFileRows.delete(key);
				// One that was there before is off while this draws, and could not take the focus.
				for (const button of row.querySelectorAll("button")) button.disabled = false;
			}
			restoreBoardFocus();
			// What waits is read after the board, which says who may; a change of the board can outdate one of them.
			noticeProposals?.load().catch(() => {});
			return true;
		} catch (error) {
			// Read in place, the board stays, unless this account may not see it any more.
			if (isScopeError(error)) {
				if (latest() && sectionShown("messages")) content.replaceChildren();
				await handleScopeError(error);
			} else if (latest()) {
				const errMsg = error instanceof Error && error.message ? error.message : "Notices are unavailable.";
				if (inPlace) {
					sectionMessage("messages", errMsg, "error", true);
				} else {
					showSectionLoadError(
						"messages",
						isNetworkFailure(error) ? "This needs a connection." : errMsg,
						() => renderMessagesTab(null, { tryingAgain: true }),
						"Loading notices…",
						{ note: errMsg }
					);
				}
			}
			return false;
		} finally {
			// A draw that was overtaken leaves the buttons to the one that took over.
			if (latest()) setLocalBusy(false);
			// Also after a send or Turn off, which draw the section again.
			placeNotificationOffer();
		}
	}

	/* ---------------- Hall cleaning ----------------------------------- */

	function hallDutyText(entry, plan) {
		if (!entry) return "Not planned yet";
		if (entry.shared) return entry.label || plan.sharedCongregation || "Another congregation";
		const own = plan.ownGroupId !== null && entry.groupId === plan.ownGroupId ? " (your group)" : "";
		return `${entry.label || "Group"}${own}`;
	}

	function hallPicker(options, value) {
		const picker = document.createElement("select");
		for (const [optionValue, text] of options) {
			const option = document.createElement("option");
			option.value = optionValue;
			option.textContent = text;
			picker.append(option);
		}
		picker.value = value;
		return picker;
	}

	async function renderHallTab({ tryingAgain = false } = {}) {
		// Called again after a change: an alert may have opened the Inbox meanwhile.
		if (!sectionShown("hall")) return;
		const latest = startSectionLoad("hall");
		setLocalBusy(true);
		// Try again stays until the answer, and says that it is trying.
		if (!tryingAgain) content.replaceChildren();
		try {
			state.hallPlan = parseHallDuties(await client.request("GET", "hall-duties"));
			// The Overview and More have it too, over an answer still on its way to them.
			state.overviewHallPlan = state.hallPlan;
			state.overviewHallGeneration += 1;
			if (!sectionShown("hall")) return;
			content.replaceChildren();
			const plan = state.hallPlan;
			content.append(element("h2", "clm-section-title", "Hall cleaning"));
			content.append(element("p", "clm-help", plan.congregations !== null && plan.congregations.length > 0
				? "Each week one of our groups, or another congregation at the hall, cleans the hall and does the gardening."
				: "Each week one group cleans the hall and one does the gardening."));
			if (plan.canEdit && plan.congregations !== null) {
				const tools = element("div", "clm-hall-rota-share");
				const fill = element("button", "", "Fill weeks with a pattern");
				fill.type = "button";
				fill.dataset.clmHallControl = "fill";
				fill.addEventListener("click", () => openHallFillDialog());
				const share = element("button", "", hallRotaShare.buttonLabel());
				share.type = "button";
				const status = element("p", "clm-help");
				status.setAttribute("role", "status");
				status.setAttribute("aria-live", "polite");
				share.addEventListener("click", () => {
					shareHallRota(share, status).catch(() => {});
				});
				tools.append(fill, share, status);
				content.append(tools);
			}
			for (const week of plan.weeks) {
				const article = element("article", "clm-app-card");
				const title = `Week of ${friendlyDate(week.weekStart)}${week.weekStart === plan.thisWeek ? " (this week)" : ""}`;
				article.append(element("h3", "clm-assignment-title", title));
				article.append(element("p", "", `Cleaning: ${hallDutyText(week.cleaning, plan)}`));
				article.append(element("p", "", `Gardening: ${hallDutyText(week.gardening, plan)}`));
				if (plan.canEdit) {
					const change = element("button", "", "Change this week");
					change.type = "button";
					// Starts with the visible words; the week tells the buttons apart for VoiceOver.
					change.setAttribute("aria-label", `Change this week, week of ${friendlyDate(week.weekStart)}`);
					change.dataset.clmHallControl = week.weekStart;
					change.addEventListener("click", () => openHallWeekDialog(week));
					article.append(change);
				}
				content.append(article);
			}
		} catch (error) {
			if (isScopeError(error)) {
				if (sectionShown("hall")) content.replaceChildren();
				await handleScopeError(error);
			} else if (latest()) {
				const errMsg = error instanceof Error && error.message ? error.message : "Hall cleaning is unavailable.";
				showSectionLoadError(
					"hall",
					isNetworkFailure(error) ? "This needs a connection." : errMsg,
					() => renderHallTab({ tryingAgain: true }),
					"Loading hall cleaning…",
					{ note: errMsg }
				);
			}
		} finally {
			setLocalBusy(false);
			// Also after a week is changed, which draws the section again.
			placeNotificationOffer();
		}
	}

	/** Sends a change from the open dialog, which stays as it is when it is refused. [control]: the button it was opened from. */
	async function saveHallChange(method, route, body, success, control) {
		const dialog = state.dialog;
		setLocalBusy(true);
		try {
			const answer = await client.request(method, route, { body }).finally(() => {
				// Also when no answer came: it may have been changed.
				if (state.mounted) readAgainAfterChange("hall");
			});
			closeIfStillOpen(dialog);
			await renderHallTab();
			focusDrawnAgain("hall", "clmHallControl", control);
			message(success(answer), "success");
		} catch (error) {
			if (isScopeError(error)) {
				closeIfStillOpen(dialog);
				await handleScopeError(error);
			} else {
				message(error instanceof Error ? error.message : "Hall cleaning could not be saved.", "error", true);
			}
		} finally {
			setLocalBusy(false);
		}
	}

	function openHallWeekDialog(week) {
		const plan = state.hallPlan;
		if (!plan || !plan.canEdit) {
			message("Only the Coordinator and cleaning coordinators can plan hall cleaning.", "error", true);
			return;
		}
		const pickers = {};
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", `Plan the week of ${friendlyDate(week.weekStart)}`));
			for (const duty of ["cleaning", "gardening"]) {
				const label = element("label", "clm-territory-field");
				label.append(element("span", "", duty === "cleaning" ? "Cleaning" : "Gardening"));
				const options = hallDutyOptions(plan, week[duty], "Not planned yet").map(([value, text]) => [
					value,
					plan.ownGroupId !== null && value === String(plan.ownGroupId) ? `${text} (your group)` : text,
				]);
				pickers[duty] = hallPicker(options, hallDutyChoice(week[duty]));
				label.append(pickers[duty]);
				overlay.append(label);
			}
			const save = element("button", "", "Save this week");
			save.type = "button";
			save.addEventListener("click", () => {
				let body;
				try {
					body = {
						weeks: [{
							weekStart: week.weekStart,
							cleaning: hallDutyRequestValue(pickers.cleaning.value),
							gardening: hallDutyRequestValue(pickers.gardening.value),
						}],
					};
				} catch {
					message("Choose a group or congregation from the list.", "error", true);
					return;
				}
				saveHallChange("PUT", "hall-duties", body, () => "Hall cleaning saved.", week.weekStart).catch(() => {});
			});
			overlay.append(save);
		});
	}

	/** The rotation helper: groups and congregations take turns over unplanned weeks. */
	function openHallFillDialog() {
		const plan = state.hallPlan;
		if (!plan || !plan.canEdit || plan.congregations === null) return;
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Fill weeks with a pattern"));
			overlay.append(element("p", "clm-help", "Choose who takes turns, in order. Each week takes the next turn, starting again at the top. Only duties that are not planned yet are filled."));
			const field = (text, control) => {
				const label = element("label", "clm-territory-field");
				label.append(element("span", "", text), control);
				overlay.append(label);
				return control;
			};
			const firstOpen = plan.weeks.find((week) => week.cleaning === null || week.gardening === null);
			const from = field("First week", hallPicker(plan.weeks.map((week) => [week.weekStart, `Week of ${friendlyDate(week.weekStart)}`]), (firstOpen || plan.weeks[0] || { weekStart: plan.from }).weekStart));
			const weeks = field("How many weeks", hallPicker([4, 8, 13, 26, 52].map((count) => [String(count), `${count} weeks`]), "8"));
			const duties = field("Duties", hallPicker([["both", "Cleaning and gardening"], ["cleaning", "Cleaning only"], ["gardening", "Gardening only"]], "both"));
			const turnOptions = hallDutyOptions(plan, null, "—").filter(([value]) => value !== "shared");
			const turns = element("div", "clm-hall-fill-turns");
			const turnPickers = [];
			overlay.append(turns);
			const addTurn = element("button", "", "Add a turn");
			addTurn.type = "button";
			const appendTurn = () => {
				if (turnPickers.length >= HALL_PATTERN_MAX) return;
				const label = element("label", "clm-territory-field");
				const picker = hallPicker(turnOptions, "");
				turnPickers.push(picker);
				label.append(element("span", "", `Turn ${turnPickers.length}`), picker);
				turns.append(label);
				setBoundaryDisabled(addTurn, turnPickers.length >= HALL_PATTERN_MAX);
			};
			appendTurn();
			appendTurn();
			addTurn.addEventListener("click", appendTurn);
			const fill = element("button", "", "Fill unplanned weeks");
			fill.type = "button";
			fill.addEventListener("click", () => {
				let body;
				try {
					body = hallFillRequest(from.value, weeks.value, duties.value, turnPickers.map((picker) => picker.value));
				} catch (error) {
					message(error instanceof Error ? error.message : "Check the pattern.", "error", true);
					return;
				}
				saveHallChange("POST", "hall-duties/fill", body, (answer) => {
					const filled = Number.isInteger(answer?.filled) ? answer.filled : 0;
					return filled === 0
						? "Nothing was filled: those weeks were already planned."
						: `Filled ${filled === 1 ? "1 duty" : `${filled} duties`}. Weeks already planned kept their choice.`;
				}, "fill").catch(() => {});
			});
			overlay.append(addTurn, fill);
		});
	}

	/** The rota for the other congregations: the next 26 weeks, congregation names only. */
	async function shareHallRota(button, status) {
		await hallRotaShare.share({
			button,
			status,
			fetchPdf: () => client.requestPdf("hall-duties/rota-pdf", { query: { weeks: "26" } }),
			resolveFilename: (result) => (
				/^clm-hall-rota-[0-9-]{10}-[0-9]{1,2}-weeks?\.pdf$/.test(result.filename) ? result.filename : "clm-hall-rota.pdf"
			),
			onError: async (error) => {
				if (isScopeError(error)) await handleScopeError(error);
				else message(error instanceof Error ? error.message : "The rota could not be prepared.", "error", true);
			},
		});
	}

	/* ---------------- Field service meetings -------------------------- */

	function coreFn(name) {
		return newerCoreFunction(name);
	}

	function zoomParagraph(rawUrl) {
		const text = String(rawUrl || "").trim();
		const p = element("p", "");
		if (!text) return null;
		let parsed = null;
		try {
			if (!/\s/.test(text)) parsed = new URL(text);
		} catch {
			parsed = null;
		}
		if (parsed && parsed.protocol === "https:") {
			const label = element("span", "", "Zoom: ");
			const link = document.createElement("a");
			link.href = parsed.href;
			link.target = "_blank";
			link.rel = "noopener noreferrer";
			link.textContent = text;
			p.append(label, link);
		} else {
			p.textContent = `Zoom: ${text}`;
		}
		return p;
	}

	function setBoundaryDisabled(button, disabled) {
		button.disabled = Boolean(disabled);
		if (button.dataset) {
			if (disabled) button.dataset.clmBoundaryDisabled = "1";
			else delete button.dataset.clmBoundaryDisabled;
		}
	}

	function labeledControl(labelText, control) {
		const wrap = element("label", "clm-app-field");
		wrap.append(element("span", "", labelText), control);
		return wrap;
	}

	function fieldsetGroup(legendText, { className = "clm-app-fieldset", legendClassName = "", inlineReset = true } = {}) {
		const buildFieldset = coreFn("formFieldset");
		if (buildFieldset) {
			return buildFieldset(document, legendText, { className, legendClassName, inlineReset });
		}
		const fieldset = element("fieldset", className);
		const legend = element("legend", legendClassName, legendText);
		if (inlineReset) {
			// Also set here, not only in the stylesheet: a page that was open before an
			// update loads this file new beside the stylesheet it already had, which has
			// no rule for the group and would draw the browser's own border around it.
			fieldset.style.cssText = "border:0;margin:0;padding:0;min-width:0";
			legend.style.cssText = "padding:0;margin:0 0 0.35rem;font:inherit";
		}
		fieldset.append(legend);
		return fieldset;
	}

	function buildSelectControl(choices, selectedValue, emptyOption = null) {
		const select = document.createElement("select");
		if (emptyOption !== null) {
			const opt = document.createElement("option");
			opt.value = "";
			opt.textContent = emptyOption;
			select.append(opt);
		}
		for (const choice of choices) {
			const opt = document.createElement("option");
			opt.value = String(choice.value);
			opt.textContent = choice.label;
			select.append(opt);
		}
		select.value = selectedValue === null || selectedValue === undefined ? "" : String(selectedValue);
		return select;
	}

	function fsmGroupChoices(bundle, type) {
		const real = (bundle.groups || []).filter((g) => g.id !== 0);
		if (type === "cart_witnessing") return real;
		if (bundle.canManageAllGroups) {
			return [{ id: 0, name: "Whole congregation" }, ...real];
		}
		return bundle.groups || [];
	}

	/**
	 * The group a form goes on with when [choices] changed: the one it has, else the first. Once
	 * groups took turns nobody's is taken by itself: whose meeting it is from now on is asked.
	 */
	function fsmGroupAmong(choices, draft) {
		if (choices.some((g) => g.id === draft.groupId)) return draft.groupId;
		return choices.length > 1 && (draft.groupTurns ?? []).length > 0 ? null : (choices[0]?.id ?? null);
	}

	/**
	 * Whether this device may change [row], a repeating meeting or one date: one for the whole
	 * congregation needs every group, and so does one whose groups take turns, whichever group a
	 * date of it shows.
	 */
	function fsmCanEdit(bundle, row) {
		return Boolean(bundle?.canManageAllGroups) || (row.groupId !== 0 && !row.groupTurns && !row.groupTurn);
	}

	/** Said on a [row] this device can only look at. */
	function fsmReadOnlyNote(row) {
		return element("p", "clm-help", row.groupTurns || row.groupTurn
			? fsmTurnsText("readOnly")
			: "For the whole congregation. Only the Coordinator, Service Overseer or Secretary can change it.");
	}

	/** Words about groups that take turns: only where the bundle has such a meeting or offers it, so ./core has them. */
	function fsmTurnsText(key, values = {}, repeat = "weekly") {
		return coreFn("fieldServiceGroupTurnsText")(key, values, repeat);
	}

	/** A button's name for a screen reader: what it does, then the meeting it is about. */
	function meetingActionLabel(actionText, about, groupName) {
		const context = [about, groupName]
			.map((part) => String(part ?? "").trim())
			.filter(Boolean)
			.join(", ");
		return context ? `${actionText}: ${context}` : actionText;
	}

	function fsmMeetingAbout(meeting) {
		return `${friendlyDate(meeting.date)} at ${meeting.startTime}`;
	}

	/*
	 * Field service meetings, Shepherding calls and Group visits send their changes the same way.
	 * The page waits while one is sent (setLocalBusy), so Close, the backdrop, Escape and the
	 * bottom bar can't be used until WordPress answers, as for the schedule's changes; the answer
	 * then closes, or writes into, the dialog that sent it only while that dialog is still open.
	 * An alert or an #inbox link still opens the Inbox meanwhile, and that closes the dialog: the
	 * answer is then said on the page and in the toast (see [changeListNote]), never dropped.
	 * Once WordPress has saved a change, the dialog closes and says so at once, and the list is
	 * loaded again on its own: a reload that fails is never taken for a save that failed, which
	 * would invite the same change a second time.
	 */

	const LIST_CHANGED_FIRST_NOTE = "Someone else changed this first.";
	// As Android says it (EDITED_MEANWHILE_MESSAGE).
	const EDITOR_CHANGED_MEANWHILE_NOTE = "Someone else changed this meanwhile. Their changes are now shown here, and what you typed is kept. Check it before you save.";

	/**
	 * Where a Field service meetings change belongs: its tab, how its list is loaded and drawn, how
	 * access ends, and what else it changes: whose meeting it is decides which notices are open.
	 */
	function fsmChangeList() {
		return {
			tabId: "field-service-meetings",
			reload: reloadFieldServiceMeetingsBundle,
			redraw: () => renderFieldServiceMeetingsTab(true),
			endAccess: endFieldServiceMeetingsAccess,
			changed: () => {
				readAgainAfterChange("schedule");
				rereadInboxWithRequests().catch(() => {});
			},
		};
	}

	function closeIfStillOpen(dialog) {
		if (dialog !== null && state.dialog === dialog) closeDialog();
	}

	/**
	 * How a change went: on the section's page and in the toast. When the section is no longer
	 * shown (an alert opened the Inbox while the change was sent) or another dialog is open, it
	 * is still said, on the page without taking the focus and in the toast, but never in that
	 * dialog, which is about something else.
	 */
	function changeListNote(section, text, kind) {
		if (!state.mounted || state.connectionEnded) return;
		if (sectionShown(section.tabId) && state.dialog === null) {
			sectionMessage(section.tabId, text, kind, kind === "error");
		} else {
			state.messageTab = null;
			toast(text, kind);
			if (!externalShowToast) showMessage(text, kind, false);
		}
		// Saved, but something is left to do: that stays until the person dismisses it.
		if (kind === "warning") handover.helpers?.keepToast?.();
	}

	/**
	 * What the page keeps, as the section's own words, for after a dialog that stays open to say
	 * more is closed: by then the dialog, and what was typed in it, are gone.
	 */
	function noteForAfterClose(section, text) {
		showMessage(text, "error", false);
		state.messageTab = section.tabId;
	}

	/**
	 * Sends a change from the dialog that is open (none for a card's own button) while the page
	 * waits. Saved: that dialog closes and [afterListChangeSaved] follows. Refused: [listChangeRefused].
	 *
	 * @param {{ send: () => Promise<unknown>, note: string | ((saved: unknown) => string), kind?: string | ((saved: unknown) => string), section: object, failure: string, rebase?: (() => boolean) | null }} change
	 *   [section] as [fsmChangeList] gives it, its changed() (if any) for a change that was or may have
	 *   been made; [rebase] moves an open editor on to the newer version
	 *   of what it edits (see [afterListChangedMeanwhile]).
	 * @returns {Promise<boolean>} Whether WordPress saved it.
	 */
	async function sendListChange({ send, note, kind = "success", section, failure, rebase = null }) {
		const dialog = state.dialog;
		setLocalBusy(true);
		try {
			let noteKind = kind;
			try {
				const saved = await send();
				if (typeof note === "function") note = note(saved);
				if (typeof noteKind === "function") noteKind = noteKind(saved);
				section.changed?.();
			} catch (error) {
				if (!isRefusal(error)) section.changed?.();
				await listChangeRefused(error, { dialog, section, failure, rebase });
				return false;
			}
			closeIfStillOpen(dialog);
			await afterListChangeSaved(note, section, noteKind);
			return true;
		} finally {
			setLocalBusy(false);
		}
	}

	/**
	 * After WordPress saved a change: [note] at once, then the list loaded again and drawn. A list
	 * that can't be loaded stays as shown, and the note says so; nothing is sent again.
	 */
	async function afterListChangeSaved(note, section, kind = "success") {
		changeListNote(section, note, kind);
		try {
			await section.reload();
		} catch (error) {
			if (section.endAccess(serverErrorCode(error))) return;
			if (isScopeError(error)) {
				await handleScopeError(error);
				return;
			}
			// Only where the list is shown: anywhere else, it is loaded again when it is opened.
			if (sectionShown(section.tabId)) {
				changeListNote(section, `${note} The list could not be refreshed. Tap the refresh button at the top to see the latest list.`, "error");
			}
			return;
		}
		await section.redraw();
	}

	/**
	 * A refused change. When the device may no longer use the section, the section ends. When the
	 * row was changed or removed meanwhile, see [afterListChangedMeanwhile]. A 403 group_forbidden
	 * names the group in the way, as Android reads it, so it is said and the dialog stays open;
	 * any other 403 means this device's responsibilities changed. Anything else is said where the
	 * change was asked for: in its dialog, or on the section's page for a card's own button. When
	 * that is gone (an alert opened the Inbox meanwhile), the page still says what was not saved.
	 */
	async function listChangeRefused(error, { dialog, section, failure, rebase }) {
		const code = serverErrorCode(error);
		if (section.endAccess(code)) {
			closeIfStillOpen(dialog);
			return;
		}
		if (code === "stale_row" || code === "not_found") {
			await afterListChangedMeanwhile(dialog, section, rebase, failure);
			return;
		}
		if (typeof section.reloadsOnRefusal === "function" && section.reloadsOnRefusal(code)) {
			await afterListRefusedForGood(error, dialog, section, failure);
			return;
		}
		if (code !== "group_forbidden" && isScopeError(error)) {
			closeIfStillOpen(dialog);
			await handleScopeError(error);
			return;
		}
		const reason = error instanceof Error && error.message ? error.message : failure;
		const whereAsked = dialog !== null
			? state.dialog === dialog
			: state.dialog === null && sectionShown(section.tabId);
		if (whereAsked) {
			message(reason, "error", true);
			return;
		}
		changeListNote(section, reason === failure ? failure : `${failure} ${reason}`, "error");
	}

	/**
	 * Someone else changed (or removed) the row first, so the same request would be refused
	 * again: the list is loaded again. An editor that can still edit the newer version moves on
	 * to it, keeping what was typed ([rebase]), and says so; any other dialog closes, so the
	 * person sees the latest list. When the list can't be loaded, an editor keeps what was typed
	 * on screen with only Close left, as nothing in it can be saved any more. Away from where the
	 * change was asked for (an alert opened the Inbox, which also takes away the dialog and what
	 * was typed in it), the page says, with [failure], what was not saved, and, as the refresh
	 * button there refreshes something else, to open the section again.
	 */
	async function afterListChangedMeanwhile(dialog, section, rebase, failure) {
		let reloaded = false;
		try {
			await section.reload();
			reloaded = true;
		} catch (error) {
			if (section.endAccess(serverErrorCode(error))) {
				closeIfStillOpen(dialog);
				return;
			}
			if (isScopeError(error)) {
				closeIfStillOpen(dialog);
				await handleScopeError(error);
				return;
			}
		}
		if (reloaded) await section.redraw();
		let note = reloaded
			? `${LIST_CHANGED_FIRST_NOTE} The list now shows the latest.`
			: `${LIST_CHANGED_FIRST_NOTE} Tap the refresh button at the top to see the latest list.`;
		if (!sectionShown(section.tabId)) {
			const label = state.tabs.find((tab) => tab.id === section.tabId)?.label;
			note = `${LIST_CHANGED_FIRST_NOTE} Open ${label || "the section"} again to see the latest list.`;
		}
		const whereAsked = dialog !== null
			? state.dialog === dialog
			: state.dialog === null && sectionShown(section.tabId);
		if (!whereAsked) {
			changeListNote(section, `${failure} ${note}`, "error");
			return;
		}
		if (reloaded && typeof rebase === "function" && rebase()) {
			message(EDITOR_CHANGED_MEANWHILE_NOTE, "error", true);
			noteForAfterClose(section, note);
			return;
		}
		if (!reloaded && dialog !== null && typeof rebase === "function") {
			for (const button of dialog.querySelectorAll("button")) {
				if (button instanceof HTMLButtonElement && button.textContent !== "Close") button.hidden = true;
			}
			for (const field of dialog.querySelectorAll("input, select, textarea")) {
				delete field.dataset.clmBusyDisabled;
				field.disabled = true;
			}
			message(`${LIST_CHANGED_FIRST_NOTE} Close this, then tap the refresh button at the top to see the latest list.`, "error", true);
			noteForAfterClose(section, note);
			return;
		}
		closeIfStillOpen(dialog);
		changeListNote(section, note, "error");
	}

	/**
	 * WordPress refused the change for a reason that sending it again can't get past (an elder
	 * saving a call that visits him): the dialog closes, the list is loaded again, and WordPress's
	 * own words are said on the section's page, not the "schedule changed" wording of a 409.
	 */
	async function afterListRefusedForGood(error, dialog, section, failure) {
		const said = typeof error?.serverMessage === "string" ? error.serverMessage.trim() : "";
		const reason = said || (error instanceof Error && error.message ? error.message : failure);
		closeIfStillOpen(dialog);
		try {
			await section.reload();
		} catch (reloadError) {
			if (section.endAccess(serverErrorCode(reloadError))) return;
			if (isScopeError(reloadError)) {
				await handleScopeError(reloadError);
				return;
			}
			changeListNote(section, `${reason} Tap the refresh button at the top to see the latest list.`, "error");
			return;
		}
		await section.redraw();
		changeListNote(section, reason, "error");
	}

	function sameEditorValue(typed, opened) {
		if (Array.isArray(typed) || Array.isArray(opened)) {
			return Array.isArray(typed) && Array.isArray(opened) && typed.length === opened.length
				&& typed.every((item, index) => item === opened[index]);
		}
		if (typeof typed === "string" && typeof opened === "string") return typed.trim() === opened.trim();
		return typed === opened;
	}

	/**
	 * What an editor holds once what it edits was changed by someone else meanwhile, from
	 * [opened] to [now], as Android's rebasedOnto: what the person changed stays as typed and
	 * everything else takes the newer value, so a save never sends back an old value the person
	 * did not touch. [turnsMovedOn] says that the first turn of the groups is another one only
	 * because a meeting was held since.
	 */
	function rebasedEditorDraft(typed, opened, now, turnsMovedOn = false) {
		const next = {};
		for (const key of Object.keys(now)) {
			const value = sameEditorValue(typed[key], opened[key]) ? now[key] : typed[key];
			next[key] = Array.isArray(value) ? [...value] : value;
		}
		if (now.groupTurns) {
			// The groups are counted from their first turn: a list keeps the one it was made for once that
			// is over, and a first turn its list. A date or day someone else chose is theirs. When the
			// groups are others by now, WordPress can't tell from an older list who went last.
			const inOrder = (turns) => [...turns].sort((a, b) => a - b);
			const otherGroups = opened.groupTurns.length > 0 && !sameEditorValue(inOrder(opened.groupTurns), inOrder(now.groupTurns));
			const listTyped = !otherGroups && !sameEditorValue(typed.groupTurns, opened.groupTurns);
			const firstTurnTyped = !sameFsmPattern(typed, opened) || typed.groupTurnsStartDate !== opened.groupTurnsStartDate;
			next.groupTurns = [...(listTyped || (!otherGroups && firstTurnTyped && typed.groupTurnsStartDate) ? typed : now).groupTurns];
			next.groupTurnsStartDate = (firstTurnTyped || (listTyped && turnsMovedOn) ? typed : now).groupTurnsStartDate;
		}
		return next;
	}

	/** The arrangement editor's start: the stored meeting, or a new weekly Saturday one. */
	function fsmArrangementDraft(arrangement, bundle) {
		const rotation = (arrangement?.conductorRotation || []).map((c) => c.participantId);
		const groupTurns = arrangement?.groupTurns ?? null;
		return {
			// Groups that take turns have no one group: ending the turns asks whose meeting it is.
			groupId: arrangement ? (groupTurns ? null : arrangement.groupId) : (fsmGroupChoices(bundle, "midweek")[0]?.id ?? null),
			weekday: arrangement ? arrangement.weekday : 6,
			startTime: arrangement ? arrangement.startTime : "",
			locationLabel: arrangement ? arrangement.locationLabel : "",
			conductorParticipantId: arrangement ? arrangement.conductorParticipantId : null,
			zoomUrl: arrangement ? (arrangement.zoomUrl || "") : "",
			locationNotes: arrangement ? (arrangement.locationNotes || "") : "",
			takesTurns: rotation.length > 0,
			conductorRotation: rotation,
			rotationStartDate: arrangement ? (arrangement.rotationStartDate || null) : null,
			type: arrangement ? arrangement.type : "midweek",
			repeat: arrangement ? arrangement.repeat : "weekly",
			monthWeek: arrangement ? (arrangement.monthWeek || 1) : 1,
			groupsTakeTurns: groupTurns !== null,
			groupTurns: (groupTurns?.groups || []).map((group) => group.id),
			groupTurnsStartDate: groupTurns?.startDate ?? null,
		};
	}

	/** Whether [a] and [b] repeat alike: the same day, weekly or monthly, and the same week of the month. */
	function sameFsmPattern(a, b) {
		return a.weekday === b.weekday && a.repeat === b.repeat && (a.repeat !== "monthly" || a.monthWeek === b.monthWeek);
	}

	/**
	 * The first turn once Repeats, Week of the month or Day changed from [before], as Android
	 * keeps it (withFirstTurnFor), so the form shows what a save sends. Back on the pattern the
	 * editor [opened] with, its first turn returns, unless a date of that pattern was chosen
	 * meanwhile. On another pattern only a first turn the person chose that is a date of it
	 * stays; otherwise none is chosen (null), so with the same brothers nothing about the turns
	 * is sent, and WordPress moves the first turn to the new pattern's next meeting itself,
	 * keeping the brother who is due next. [key] is the first turn's field: the brothers', or the
	 * groups' (groupTurnsStartDate), which goes the same way.
	 */
	function fsmFirstTurnAfterPatternChange(draft, opened, before, key = "rotationStartDate") {
		const chosen = draft[key] || null;
		if (sameFsmPattern(draft, before)) return chosen;
		const isOccurrence = coreFn("isFieldServiceOccurrence");
		const fits = chosen !== null && isOccurrence !== null
			&& isOccurrence(draft.repeat, draft.weekday, draft.repeat === "monthly" ? draft.monthWeek : null, chosen);
		if (sameFsmPattern(draft, opened)) return fits ? chosen : (opened[key] || null);
		return fits && chosen !== opened[key] ? chosen : null;
	}

	/**
	 * The date editor's start: the stored date, or a new one-off today. Where groups take turns its
	 * group is 0, whoever's turn it is, unless one was chosen for the date.
	 */
	function fsmDateDraft(meeting, bundle) {
		const groupOf = coreFn("fieldServiceDateGroup") || ((entry) => entry.groupId);
		return {
			groupId: meeting ? groupOf(meeting) : (fsmGroupChoices(bundle, "midweek")[0]?.id ?? null),
			date: meeting ? meeting.date : bundle.today,
			startTime: meeting ? meeting.startTime : "",
			locationLabel: meeting ? meeting.locationLabel : "",
			conductorParticipantId: meeting ? meeting.conductorParticipantId : null,
			zoomUrl: meeting ? (meeting.zoomUrl || "") : "",
			locationNotes: meeting ? (meeting.locationNotes || "") : "",
			type: meeting ? meeting.type : "midweek",
		};
	}

	async function reloadFieldServiceMeetingsBundle() {
		const queryDate = state.fsmBundle?.today || deviceIsoDate();
		const from = queryDate;
		const to = shiftIsoDate(from, 41);
		const parseFsm = coreFn("parseFieldServiceMeetingsBundle");
		if (!parseFsm) throw new Error("Field service meetings are not available yet.");
		const kinds = { wholeCongregation: "1", monthly: "1", ...(KNOWS_GROUP_TURNS ? { groupTurns: "1" } : {}) };
		const raw = await client.request("GET", "field-service-meetings", {
			query: { from, to, ...kinds },
			timeoutMs: READ_TIMEOUT_MS,
		});
		let bundle = parseFsm(raw);
		if (bundle.today !== queryDate) {
			const retryRaw = await client.request("GET", "field-service-meetings", {
				query: { from: bundle.today, to: shiftIsoDate(bundle.today, 41), ...kinds },
				timeoutMs: READ_TIMEOUT_MS,
			});
			bundle = parseFsm(retryRaw);
		}
		state.fsmBundle = bundle;
		return bundle;
	}

	function endFieldServiceMeetingsAccess(code) {
		if (code !== "forbidden" && code !== "group_scope_required" && code !== "clm_forbidden") return false;
		state.fsmBundle = null;
		state.fsmGeneration += 1;
		state.serverCanManageFieldServiceMeetings = false;
		computeTabs();
		if (state.activeTab === "field-service-meetings") {
			if (state.tabs.length > 0) {
				showTab(state.tabs[0].id).catch(() => {});
			} else {
				content.replaceChildren();
				renderNav();
			}
		} else {
			renderNav();
		}
		message("This device is not allowed to manage meetings for field service.", "error", true);
		return true;
	}

	function createFsmEditorSession(original, initialBundle, toDraft, findFresh) {
		const session = {
			bundle: initialBundle,
			current: original,
			opened: toDraft(original, initialBundle),
			draft: toDraft(original, initialBundle),
			rebase(onRebased) {
				const nextBundle = state.fsmBundle;
				const fresh = findFresh(nextBundle, session.current);
				if (!fresh || !fsmCanEdit(nextBundle, fresh)) return false;
				// A date skipped meanwhile is held again under its own question, which says whose turn that moves.
				if (fresh.groupTurn && fresh.groupTurn.skipped !== "none") return false;
				session.bundle = nextBundle;
				const now = toDraft(fresh, nextBundle);
				const from = now.groupTurnsStartDate ? coreFn("fieldServiceGroupTurnsFrom")(now, fresh, nextBundle) : null;
				const turnsMovedOn = from !== null && sameFsmPattern(now, session.opened) && session.opened.groupTurnsStartDate < from
					&& now.groupTurnsStartDate === coreFn("nextFieldServiceOccurrence")(now.repeat, now.weekday, now.monthWeek, from);
				Object.assign(session.draft, rebasedEditorDraft(session.draft, session.opened, now, turnsMovedOn));
				session.opened = now;
				session.current = fresh;
				onRebased();
				return true;
			},
		};
		return session;
	}

	function redrawFsmForm(body, drawForm, ...names) {
		drawForm();
		const controls = [...body.querySelectorAll("[data-clm-fsm-control]")];
		for (const name of names) {
			const next = controls.find((control) => control.dataset.clmFsmControl === name && !control.disabled);
			if (next) {
				adminFocusElement(next);
				return;
			}
		}
	}

	function buildFsmTypeControl(draft, bundle, onChange) {
		const typeSelect = buildSelectControl([
			{ value: "midweek", label: "Midweek" },
			{ value: "cart_witnessing", label: "Cart Witnessing" },
			{ value: "afternoon_witnessing", label: "Afternoon Witnessing" },
		], draft.type);
		typeSelect.dataset.clmFsmControl = "type";
		typeSelect.addEventListener("change", () => {
			draft.type = typeSelect.value;
			draft.groupId = fsmGroupAmong(fsmGroupChoices(bundle, draft.type), draft);
			onChange();
		});
		return labeledControl("Type", typeSelect);
	}

	function buildFsmGroupControl(draft, bundle) {
		const groups = fsmGroupChoices(bundle, draft.type);
		const groupSelect = buildSelectControl(
			groups.map((g) => ({ value: g.id, label: g.name })),
			draft.groupId,
			groups.length > 1 ? "Choose group" : null
		);
		groupSelect.addEventListener("change", () => {
			draft.groupId = groupSelect.value === "" ? null : Number(groupSelect.value);
		});
		return labeledControl("Group", groupSelect);
	}

	/** Who goes on one date of a meeting whose groups take turns: whoever's turn it is, or a group chosen for this date only. */
	function buildFsmDateGroupControl(draft, bundle, meeting) {
		const groupSelect = buildSelectControl([
			{ value: 0, label: fsmTurnsText("whoeversTurn", { group: meeting.groupTurn.turnGroupName }) },
			...fsmGroupChoices(bundle, "cart_witnessing").map((g) => ({ value: g.id, label: g.name })),
		], draft.groupId);
		groupSelect.addEventListener("change", () => { draft.groupId = Number(groupSelect.value); });
		return labeledControl(fsmTurnsText("groupForDate"), groupSelect);
	}

	/**
	 * Who goes on a repeating Cart Witnessing meeting: one group, or groups that take turns, with
	 * their order and first turn. [redraw] draws the form again with the focus on the first control
	 * named that can take it (data-clm-fsm-control). [firstTurnInput] is the form's first-turn field.
	 */
	function buildFsmWhoGoesControls(draft, bundle, firstTurnInput, redraw) {
		const text = (key) => fsmTurnsText(key, {}, draft.repeat);
		const groups = fsmGroupChoices(bundle, "cart_witnessing");
		const named = (control, name) => {
			control.dataset.clmFsmControl = name;
			return control;
		};
		const whoSelect = named(buildSelectControl([
			{ value: "one", label: text("oneGroup") },
			{ value: "turns", label: text("takeTurns") },
		], draft.groupsTakeTurns ? "turns" : "one"), "who-goes");
		whoSelect.addEventListener("change", () => {
			draft.groupsTakeTurns = whoSelect.value === "turns";
			if (!draft.groupsTakeTurns) draft.groupId = fsmGroupAmong(groups, draft);
			else if (draft.groupTurns.length === 0) draft.groupTurns = groups.map((group) => group.id);
			redraw("who-goes");
		});
		const who = labeledControl(text("whoGoes"), whoSelect);
		if (!draft.groupsTakeTurns) return [who, buildFsmGroupControl(draft, bundle)];

		const order = element("fieldset", "clm-app-fieldset");
		order.append(element("legend", "", text("order")));
		const list = element("div", "clm-rotation-list");
		const last = draft.groupTurns.length - 1;
		const swap = (from, to, ...focus) => {
			[draft.groupTurns[from], draft.groupTurns[to]] = [draft.groupTurns[to], draft.groupTurns[from]];
			redraw(...focus);
		};
		draft.groupTurns.forEach((id, index) => {
			const name = `${index + 1}. ${groups.find((group) => group.id === id)?.name ?? "Name not available"}`;
			const row = element("div", "clm-rotation-row");
			row.append(element("span", "", name));
			const button = (label, control, className, press) => {
				const node = named(element("button", className, label), `${control}-${id}`);
				node.type = "button";
				// The place in the order is in the name, so it is heard where a move went.
				node.setAttribute("aria-label", meetingActionLabel(label, name));
				node.addEventListener("click", press);
				row.append(node);
				return node;
			};
			setBoundaryDisabled(button("Up", "up", "clm-button", () => swap(index, index - 1, `up-${id}`, `down-${id}`)), index === 0);
			setBoundaryDisabled(button("Down", "down", "clm-button", () => swap(index, index + 1, `down-${id}`, `up-${id}`)), index === last);
			button("Remove", "remove", "clm-app-button--danger", () => {
				draft.groupTurns.splice(index, 1);
				const next = draft.groupTurns[Math.min(index, draft.groupTurns.length - 1)];
				redraw(`remove-${next}`, "add-group");
			});
			list.append(row);
		});
		order.append(list);

		const left = groups.filter((group) => !draft.groupTurns.includes(group.id));
		if (left.length > 0 && draft.groupTurns.length < 12) {
			const addSelect = named(buildSelectControl(left.map((group) => ({ value: group.id, label: group.name })), "", "Choose group"), "add-group");
			addSelect.addEventListener("change", () => {
				if (addSelect.value === "") return;
				const id = Number(addSelect.value);
				draft.groupTurns.push(id);
				redraw("add-group", `remove-${id}`);
			});
			order.append(labeledControl(text("addGroup"), addSelect));
		}
		return [
			who,
			element("p", "clm-help", text("explanation")),
			order,
			labeledControl(text("firstTurn"), firstTurnInput),
			describedHint(firstTurnInput, "clm-fsm-first-turn-help", text("firstTurnHelp")),
		];
	}

	/** [groupControls] say whose meeting it is, between its time and its place. */
	function buildFsmCommonFieldControls(draft, timePlaceholder, groupControls, onTimeChange = () => {}) {
		const timeInput = document.createElement("input");
		timeInput.type = "text";
		timeInput.placeholder = timePlaceholder;
		timeInput.value = draft.startTime;
		timeInput.addEventListener("input", () => {
			draft.startTime = timeInput.value;
			onTimeChange();
		});

		const placeInput = document.createElement("input");
		placeInput.type = "text";
		placeInput.maxLength = 120;
		placeInput.value = draft.locationLabel;
		placeInput.addEventListener("input", () => { draft.locationLabel = placeInput.value; });

		return [
			labeledControl("Start time (HH:MM)", timeInput),
			...groupControls,
			labeledControl("Place", placeInput),
		];
	}

	function buildFsmConductorControl(draft, bundle, label) {
		const condSelect = buildSelectControl(
			bundle.candidates.map((c) => ({ value: c.id, label: c.displayName })),
			draft.conductorParticipantId,
			"No conductor chosen yet"
		);
		condSelect.addEventListener("change", () => {
			draft.conductorParticipantId = condSelect.value || null;
		});
		return labeledControl(label, condSelect);
	}

	function buildFsmDetailControls(draft) {
		const zoomInput = document.createElement("input");
		zoomInput.type = "text";
		zoomInput.maxLength = 500;
		zoomInput.value = draft.zoomUrl;
		zoomInput.addEventListener("input", () => { draft.zoomUrl = zoomInput.value; });

		const notesInput = document.createElement("textarea");
		notesInput.rows = 3;
		notesInput.maxLength = 1000;
		notesInput.value = draft.locationNotes;
		notesInput.addEventListener("input", () => { draft.locationNotes = notesInput.value; });

		return [
			labeledControl("Zoom link (optional)", zoomInput),
			labeledControl("Notes (optional)", notesInput),
		];
	}

	/**
	 * Sends a change of these meetings (see sendListChange). [back], for one asked for in "Whose
	 * turn", opens that again once WordPress has answered (see fsmBackToWhoseTurn).
	 */
	async function sendFsmChange(change, back = null) {
		const before = state.fsmBundle;
		const saved = await sendListChange({ ...change, section: fsmChangeList() });
		back?.answered(saved ? change.note : null, before);
	}

	function buildFsmSaveButton({ label, buildPayload, unavailableError, draft, current, bundle, path, note, failure, rebase, back = null }) {
		const saveBtn = element("button", "clm-button clm-button--primary", label);
		saveBtn.type = "button";
		saveBtn.addEventListener("click", () => {
			const check = buildPayload ? buildPayload(draft, current, bundle) : { error: unavailableError };
			if (check.error) {
				message(check.error, "error", true);
				return;
			}
			if (!check.payload) {
				closeDialog();
				back?.closed();
				return;
			}
			sendFsmChange({
				send: () => client.request("PUT", path, { body: check.payload }),
				note: typeof note === "function" ? note() : note,
				failure,
				rebase: current ? rebase : null,
			}, back).catch(() => {});
		});
		return saveBtn;
	}

	function openFsmArrangementDialog(original = null) {
		if (!state.fsmBundle) return;
		const buildPayload = coreFn("buildFieldServiceArrangementSavePayload");
		const weekdayName = coreFn("fieldServiceWeekdayName") || ((d) => `Day ${d}`);
		const monthWeekName = coreFn("fieldServiceMonthWeekName") || ((p) => `Week ${p}`);
		const nextOccurrence = coreFn("nextFieldServiceOccurrence");
		// The meeting as stored, and what the editor opened with: both move on to the newer
		// version when someone else changes the meeting meanwhile (see rebase below).
		const session = createFsmEditorSession(
			original,
			state.fsmBundle,
			fsmArrangementDraft,
			(bundle, current) => bundle?.arrangements.find((entry) => entry.id === current?.id)
		);
		const { draft } = session;
		// The first turn's field, while Brothers take turns or Groups take turns is shown.
		let firstTurnInput = null;
		// Not chosen, the first turn is the next meeting, which WordPress then takes.
		const shownFirstTurn = () => draft.rotationStartDate
			|| (nextOccurrence ? nextOccurrence(draft.repeat, draft.weekday, draft.monthWeek, session.bundle.today) || "" : "");
		// The groups' first turn is sent as shown.
		const shownFirstGroupTurn = () => draft.groupTurnsStartDate
			|| coreFn("fieldServiceFirstGroupTurn")(draft, session.current, session.bundle) || "";
		const cartGroupsCanTurn = () => draft.type === "cart_witnessing"
			&& session.bundle.canManageAllGroups && session.bundle.groupTurnsSupported === true;
		const showFirstTurn = () => {
			if (!firstTurnInput) return;
			if (draft.type !== "cart_witnessing") {
				firstTurnInput.value = shownFirstTurn();
				return;
			}
			firstTurnInput.min = coreFn("fieldServiceGroupTurnsFrom")(draft, session.current, session.bundle);
			firstTurnInput.value = shownFirstGroupTurn();
		};
		const changePattern = (change) => {
			const before = { weekday: draft.weekday, repeat: draft.repeat, monthWeek: draft.monthWeek };
			change();
			for (const key of ["rotationStartDate", "groupTurnsStartDate"]) {
				draft[key] = fsmFirstTurnAfterPatternChange(draft, session.opened, before, key);
			}
			showFirstTurn();
		};

		openDialog((overlay) => {
			overlay.append(element(
				"h2",
				"clm-section-title",
				original ? `Edit ${draft.repeat === "monthly" ? "monthly" : "weekly"} meeting` : "Add a repeating meeting"
			));
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);

			const redraw = (...names) => redrawFsmForm(body, drawForm, ...names);

			const drawForm = () => {
				body.replaceChildren();
				firstTurnInput = null;

				const repeatSelect = buildSelectControl([
					{ value: "weekly", label: "Weekly" },
					{ value: "monthly", label: "Monthly" },
				], draft.repeat);
				repeatSelect.dataset.clmFsmControl = "repeat";
				repeatSelect.addEventListener("change", () => {
					changePattern(() => { draft.repeat = repeatSelect.value; });
					redraw("repeat");
				});

				const monthWeekSelect = buildSelectControl(
					[1, 2, 3, 4, 5].map((pos) => ({ value: pos, label: monthWeekName(pos) })),
					draft.monthWeek
				);
				monthWeekSelect.addEventListener("change", () => {
					changePattern(() => { draft.monthWeek = Number(monthWeekSelect.value); });
				});

				const weekdaySelect = buildSelectControl(
					[1, 2, 3, 4, 5, 6, 7].map((day) => ({ value: day, label: weekdayName(day) })),
					draft.weekday
				);
				weekdaySelect.addEventListener("change", () => {
					changePattern(() => { draft.weekday = Number(weekdaySelect.value); });
				});

				let groupControls = [];
				if (cartGroupsCanTurn()) {
					const groupsFirstTurn = document.createElement("input");
					groupsFirstTurn.type = "date";
					groupsFirstTurn.addEventListener("input", () => { draft.groupTurnsStartDate = groupsFirstTurn.value || null; });
					if (draft.groupsTakeTurns) firstTurnInput = groupsFirstTurn;
					showFirstTurn();
					groupControls = buildFsmWhoGoesControls(draft, session.bundle, groupsFirstTurn, redraw);
				} else {
					groupControls = [buildFsmGroupControl(draft, session.bundle)];
				}

				body.append(
					buildFsmTypeControl(draft, session.bundle, () => redraw("type")),
					labeledControl("Repeats", repeatSelect),
					...(draft.repeat === "monthly" ? [labeledControl("Week of the month", monthWeekSelect)] : []),
					labeledControl("Day", weekdaySelect),
					...buildFsmCommonFieldControls(draft, "08:30", groupControls, () => {
						// Whether today's meeting is over depends on its time.
						if (draft.type === "cart_witnessing") showFirstTurn();
					})
				);

				if (draft.type === "cart_witnessing") {
					if (!draft.groupsTakeTurns) {
						body.append(element("p", "clm-help", "Cart Witnessing has no conductor. Only the group is chosen."));
					}
				} else {
					const modeSelect = buildSelectControl([
						{ value: "single", label: "One conductor" },
						{ value: "turns", label: "Brothers take turns" },
					], draft.takesTurns ? "turns" : "single");
					modeSelect.dataset.clmFsmControl = "conductor-mode";
					modeSelect.addEventListener("change", () => {
						draft.takesTurns = modeSelect.value === "turns";
						redraw("conductor-mode");
					});
					body.append(labeledControl("Conductor", modeSelect));

					if (!draft.takesTurns) {
						body.append(buildFsmConductorControl(draft, session.bundle, "Brother conducting"));
					} else {
						const rotBox = element("div", "clm-dialog-stack");
						rotBox.append(element(
							"p",
							"clm-help",
							`One brother each ${draft.repeat === "monthly" ? "month" : "week"}, in order.`
						));
						const rotList = element("div", "clm-rotation-list");
						draft.conductorRotation.forEach((pid, index) => {
							const cand = session.bundle.candidates.find((c) => c.id === pid);
							const itemRow = element("div", "clm-rotation-row");
							itemRow.append(element("span", "", `${index + 1}. ${cand ? cand.displayName : pid}`));
							const btnUp = element("button", "clm-button", "Up");
							btnUp.type = "button";
							btnUp.dataset.clmFsmControl = `conductor-up-${pid}`;
							setBoundaryDisabled(btnUp, index === 0);
							btnUp.addEventListener("click", () => {
								[draft.conductorRotation[index - 1], draft.conductorRotation[index]] = [draft.conductorRotation[index], draft.conductorRotation[index - 1]];
								redraw(`conductor-up-${pid}`, `conductor-down-${pid}`);
							});
							const btnDown = element("button", "clm-button", "Down");
							btnDown.type = "button";
							btnDown.dataset.clmFsmControl = `conductor-down-${pid}`;
							setBoundaryDisabled(btnDown, index === draft.conductorRotation.length - 1);
							btnDown.addEventListener("click", () => {
								[draft.conductorRotation[index + 1], draft.conductorRotation[index]] = [draft.conductorRotation[index], draft.conductorRotation[index + 1]];
								redraw(`conductor-down-${pid}`, `conductor-up-${pid}`);
							});
							const btnRemove = element("button", "clm-app-button--danger", "Remove");
							btnRemove.type = "button";
							btnRemove.dataset.clmFsmControl = `conductor-remove-${pid}`;
							btnRemove.addEventListener("click", () => {
								draft.conductorRotation.splice(index, 1);
								const nextPid = draft.conductorRotation[Math.min(index, draft.conductorRotation.length - 1)];
								redraw(...(nextPid !== undefined ? [`conductor-remove-${nextPid}`] : []), "add-conductor", "conductor-mode");
							});
							itemRow.append(btnUp, btnDown, btnRemove);
							rotList.append(itemRow);
						});
						rotBox.append(rotList);
						const remainingCandidates = session.bundle.candidates.filter((c) => !draft.conductorRotation.includes(c.id));
						if (remainingCandidates.length > 0 && draft.conductorRotation.length < 12) {
							const addSelect = buildSelectControl(
								remainingCandidates.map((c) => ({ value: c.id, label: c.displayName })),
								"",
								"Add a brother…"
							);
							addSelect.dataset.clmFsmControl = "add-conductor";
							addSelect.addEventListener("change", () => {
								if (addSelect.value) {
									const pid = addSelect.value;
									draft.conductorRotation.push(pid);
									redraw("add-conductor", `conductor-remove-${pid}`);
								}
							});
							rotBox.append(labeledControl("Add a brother", addSelect));
						}
						const startDateInput = document.createElement("input");
						startDateInput.type = "date";
						startDateInput.value = shownFirstTurn();
						startDateInput.addEventListener("input", () => { draft.rotationStartDate = startDateInput.value || null; });
						firstTurnInput = startDateInput;
						rotBox.append(labeledControl("First turn date (optional)", startDateInput));
						body.append(rotBox);
					}
				}

				body.append(...buildFsmDetailControls(draft));

				if (session.current && session.current.zoomUrl === null && session.current.locationNotes === null) {
					body.append(element("p", "clm-help", "Zoom link and notes could not be read on this device; editing either replaces both."));
				}

				body.append(buildFsmSaveButton({
					label: session.current ? "Save meeting" : "Add meeting",
					buildPayload,
					unavailableError: "Field service meetings helper unavailable.",
					draft,
					current: session.current,
					bundle: session.bundle,
					path: "field-service-meetings/arrangements",
					note: () => {
						const word = draft.repeat === "monthly" ? "Monthly" : "Weekly";
						return session.current ? `${word} meeting saved.` : `${word} meeting added.`;
					},
					failure: "The meeting could not be saved.",
					rebase,
				}));
			};

			/** Someone else changed the meeting meanwhile: the editor moves on to their version, keeping what was typed. */
			const rebase = () => session.rebase(drawForm);

			drawForm();
		});
	}

	/** [back]: opened from "Whose turn" (see fsmBackToWhoseTurn). */
	function openFsmDateDialog(original = null, back = null) {
		if (!state.fsmBundle) return;
		const buildPayload = coreFn("buildFieldServiceDateSavePayload");
		const meetingByKey = coreFn("fieldServiceMeetingByKey")
			|| ((bundle, key) => bundle.meetings.find((entry) => entry.key === key));
		// The date as stored, and what the editor opened with: both move on to the newer version
		// when someone else changes the date meanwhile (see rebase below).
		const session = createFsmEditorSession(
			original,
			state.fsmBundle,
			fsmDateDraft,
			(bundle, current) => (bundle && current ? meetingByKey(bundle, current.key) : null)
		);
		const { draft } = session;
		let saveButton = null;

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", original ? `Change ${friendlyDate(original.date)}` : "Add a one-off meeting"));
			// One date of a repeating meeting: what changing it does, as the date is now.
			const scope = original && original.arrangementId ? element("p", "clm-help") : null;
			if (scope) overlay.append(scope);
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);

			const redraw = (...names) => redrawFsmForm(body, drawForm, ...names);

			const drawForm = () => {
				body.replaceChildren();
				const turnsDate = session.current?.groupTurn ? session.current : null;
				if (turnsDate) {
					scope.textContent = fsmTurnsText("changeExplanation");
				} else if (scope) {
					const others = session.current.repeat === "monthly" ? "months" : "weeks";
					scope.textContent = session.current.status === "cancelled"
						? `${friendlyDate(session.current.date)} only. It takes place again with what is chosen here; other ${others} stay as they are.`
						: `${friendlyDate(session.current.date)} only. Other ${others} stay as they are.`;
				}
				if (!session.current) {
					const dateInput = document.createElement("input");
					dateInput.type = "date";
					dateInput.min = session.bundle.from;
					dateInput.max = session.bundle.to;
					dateInput.value = draft.date;
					dateInput.addEventListener("input", () => { draft.date = dateInput.value; });
					body.append(
						buildFsmTypeControl(draft, session.bundle, () => redraw("type")),
						labeledControl("Date", dateInput)
					);
				}

				body.append(...buildFsmCommonFieldControls(draft, "18:00", [
					turnsDate ? buildFsmDateGroupControl(draft, session.bundle, turnsDate) : buildFsmGroupControl(draft, session.bundle),
				]));

				if (draft.type !== "cart_witnessing") {
					body.append(buildFsmConductorControl(draft, session.bundle, "Conductor"));
				}

				body.append(...buildFsmDetailControls(draft));

				saveButton = buildFsmSaveButton({
					label: session.current ? (session.current.status === "cancelled" ? "Change and restore" : "Save date") : "Add one-off meeting",
					buildPayload,
					unavailableError: "Field service date helper unavailable.",
					draft,
					current: session.current,
					path: "field-service-meetings/dates",
					note: session.current ? "Date updated." : "One-off meeting added.",
					failure: "The date could not be saved.",
					rebase,
					back,
				});
				body.append(saveButton);
			};

			/**
			 * Someone else changed the date meanwhile (changed, cancelled or restored it): the editor
			 * moves on to their version, keeping what was typed, and its next save is made against it.
			 */
			const rebase = () => session.rebase(drawForm);

			drawForm();
		}, null, undefined, {
			onCancel: () => {
				// With only Close left, the list could not be loaded again (see afterListChangedMeanwhile).
				if (!saveButton.hidden) back?.closed();
			},
		});
	}

	/** Takes away what is stored for one date: a one-off itself, or what was changed for a date of a repeating meeting. */
	function openFsmRemoveDateDialog(meeting, back = null) {
		const isOneOff = meeting.repeat === "once";
		const repeatWord = meeting.repeat === "monthly" ? "monthly" : "weekly";
		const detailsWord = meeting.type === "cart_witnessing" ? "time and place" : "time, place and conductor";
		openConfirmDialog({
			title: isOneOff ? `Delete ${friendlyDate(meeting.date)}?` : `Back to the ${repeatWord} meeting?`,
			body: isOneOff
				? `Delete the one-off meeting on ${friendlyDate(meeting.date)}?`
				: `This date goes back to the ${repeatWord} meeting\u2019s ${detailsWord}. What was changed for it is removed.`,
			confirmLabel: isOneOff ? "Delete one-off" : `Back to ${repeatWord}`,
			danger: isOneOff,
			onConfirm: () => sendFsmChange({
				send: () => client.request("POST", `field-service-meetings/dates/${encodeURIComponent(meeting.overrideId)}/delete`, {
					body: { rowVersion: meeting.rowVersion },
				}),
				note: isOneOff ? "One-off meeting deleted." : `Back to the ${repeatWord} meeting.`,
				failure: "The date could not be removed.",
			}, back),
			onCancel: back?.closed,
		});
	}

	/*
	 * Groups that take turns on a repeating Cart Witnessing meeting. The turns are counted, so
	 * skipping a date, or holding a skipped one, moves everyone's turn after it: each has its own
	 * question that says so, and never the words of an ordinary meeting's cancelled date.
	 */

	/** Who goes on [meeting]'s date or why nobody does, then the week's events and, when a group was chosen, whose turn it was. */
	function fsmTurnLines(meeting) {
		const turn = meeting.groupTurn;
		const group = turn.turnGroupName;
		const events = turn.events.join(", ");
		const skippedByEvent = turn.skipped === "special_week" && events !== "";
		let goes = meeting.groupName;
		if (skippedByEvent) goes = fsmTurnsText("skippedEvent", { events, group });
		else if (turn.skipped !== "none") goes = fsmTurnsText(turn.movesOn ? "skippedMovesOn" : "skippedMisses", { group });
		const lines = [element("p", "", goes)];
		if (events && !skippedByEvent) lines.push(element("p", "clm-help", fsmTurnsText("events", { events })));
		if (turn.chosen) lines.push(element("p", "clm-help", fsmTurnsText("chosenNote", { group, chosen: meeting.groupName })));
		return lines;
	}

	function fsmTurnBadge(meeting) {
		const { badge } = coreFn("fieldServiceTurnState")(meeting);
		if (badge === null) return null;
		return badge === "skipped"
			? element("span", "clm-badge clm-badge--cancelled", fsmTurnsText("skippedBadge"))
			: element("span", "clm-badge clm-badge--review", "Changed");
	}

	/** The buttons of [meeting]'s date, the same in the list of coming dates and in "Whose turn" ([back]). */
	function fsmTurnButtons(meeting, back = null) {
		const kinds = {
			change: { label: "Change this date", open: openFsmDateDialog },
			skip: { label: fsmTurnsText("skip", {}, meeting.repeat), open: openFsmSkipDialog },
			back: { label: `Back to ${meeting.repeat === "monthly" ? "monthly" : "weekly"}`, open: openFsmRemoveDateDialog },
			hold: { label: fsmTurnsText("hold"), open: openFsmHoldDialog, primary: true },
			undoSkip: { label: fsmTurnsText("undo"), open: openFsmHoldDialog, primary: true },
		};
		const row = element("div", "clm-overview-actions");
		for (const name of coreFn("fieldServiceTurnState")(meeting).buttons) {
			const { label, open, primary } = kinds[name];
			const button = element("button", primary ? "clm-button clm-button--primary" : "clm-button", label);
			button.type = "button";
			button.setAttribute("aria-label", meetingActionLabel(label, fsmMeetingAbout(meeting), meeting.groupName));
			button.addEventListener("click", () => open(meeting, back));
			row.append(button);
		}
		return row;
	}

	/** Skip one date: does its group go next time, or miss this turn? */
	function openFsmSkipDialog(meeting, back = null) {
		const text = (key, values) => fsmTurnsText(key, values, meeting.repeat);
		const group = meeting.groupTurn.turnGroupName;
		const date = friendlyDate(meeting.date);
		const dates = state.fsmBundle?.arrangements.find((entry) => entry.id === meeting.arrangementId)?.groupTurns?.dates ?? [];
		const hint = coreFn("fieldServiceSkipHint")(meeting, dates);
		let turnMovesOn = true;
		openDialog((overlay) => {
			const choices = element("fieldset", "clm-app-fieldset");
			choices.append(element("legend", "", text("skipWho")));
			for (const [value, key] of [[true, "skipMoveOn"], [false, "skipMiss"]]) {
				const radio = document.createElement("input");
				radio.type = "radio";
				radio.name = "clm-fsm-skip-turn";
				radio.value = value ? "moves-on" : "misses";
				radio.checked = value === turnMovesOn;
				radio.addEventListener("change", () => { turnMovesOn = value; });
				const row = element("label", "clm-talk-outline-item", text(key, { group }));
				row.prepend(radio);
				choices.append(row);
				if (value && hint) {
					choices.append(describedHint(radio, "clm-fsm-skip-next", text(hint.key, {
						chosen: hint.next.groupName,
						date: friendlyDate(hint.next.date),
						group,
					})));
				}
			}
			const confirm = element("button", "clm-app-button--danger", text("skip"));
			confirm.type = "button";
			confirm.addEventListener("click", () => {
				sendFsmTurn(meeting, "skip", text("skipDone", { date }), back, turnMovesOn).catch(() => {});
			});
			overlay.append(
				element("h2", "clm-section-title", text("skipQuestion", { date })),
				choices,
				element("p", "clm-help", text("skipSeen", { goes: meeting.groupName })),
				confirm
			);
		}, null, undefined, { onCancel: back?.closed });
	}

	/** Hold a date after all that an event skipped, or that was skipped by hand. */
	function openFsmHoldDialog(meeting, back = null) {
		const { movesOn, skipped } = meeting.groupTurn;
		const values = { date: friendlyDate(meeting.date), goes: meeting.groupName };
		const text = (key) => fsmTurnsText(key, values, meeting.repeat);
		const byEvent = skipped === "special_week";
		const undoExplanation = movesOn ? "undoExplanation" : "undoExplanationMisses";
		openConfirmDialog({
			title: text(byEvent ? "holdQuestion" : "undoQuestion"),
			body: text(byEvent ? "holdExplanation" : undoExplanation),
			confirmLabel: text(byEvent ? "hold" : "undo"),
			onConfirm: () => sendFsmTurn(meeting, byEvent ? "hold" : "undoSkip", text("holdDone"), back),
			onCancel: back?.closed,
		});
	}

	function sendFsmTurn(meeting, action, note, back, turnMovesOn = true) {
		const { method, path, body } = coreFn("fieldServiceTurnRequest")(meeting, action, turnMovesOn);
		return sendFsmChange({
			send: () => client.request(method, path, { body }),
			note,
			failure: "The date could not be saved.",
		}, back);
	}

	/**
	 * Back to "Whose turn", at the date a question or a date's form was opened for: closed() when
	 * that was closed or changed nothing, answered() once WordPress has answered, with what was
	 * saved ([saved]), or null when someone else changed the date first. What was saved is said on
	 * that date too, as the page's own words are behind the dialog. It stays closed while the
	 * question is still open with what went wrong, and when the list could not be loaded again
	 * (the bundle is still [before]): the page says so, and the turns would be from before the change.
	 */
	function fsmBackToWhoseTurn(arrangementId, key) {
		return {
			closed: () => openFsmWhoseTurnDialog(arrangementId, { key }),
			answered: (saved, before) => {
				if (state.dialog !== null || !sectionShown("field-service-meetings") || state.fsmBundle === before) return;
				openFsmWhoseTurnDialog(arrangementId, {
					key,
					note: saved ?? `${LIST_CHANGED_FIRST_NOTE} The list now shows the latest.`,
					kind: saved === null ? "error" : "success",
				});
			},
		};
	}

	/**
	 * "Whose turn": the next dates of a meeting whose groups take turns, with who goes on each. It
	 * opens at the date with [key], under [note], after something was done there. A note about a
	 * refusal takes the focus, so a screen reader reads it; any other describes the heading that
	 * has the focus.
	 */
	function openFsmWhoseTurnDialog(arrangementId, { key = null, note = null, kind = "success" } = {}) {
		const arrangement = state.fsmBundle?.arrangements.find((entry) => entry.id === arrangementId);
		if (!arrangement?.groupTurns) return;
		const canEdit = fsmCanEdit(state.fsmBundle, arrangement);
		const { dates } = arrangement.groupTurns;
		// The list was drawn again with the change: closing the dialog goes back to the new button.
		const opener = [...content.querySelectorAll("[data-clm-fsm-whose-turn]")].find((entry) => entry.dataset.clmFsmWhoseTurn === arrangementId);
		let returnTo = null;
		openDialog((overlay) => {
			const title = element("h2", "clm-section-title", fsmTurnsText("title"));
			overlay.append(
				title,
				element("p", "clm-help", coreFn("fieldServiceWhenLabel")(arrangement)),
				canEdit ? element("p", "clm-help", fsmTurnsText("titleHelp", {}, arrangement.repeat)) : fsmReadOnlyNote(arrangement)
			);
			const said = note === null ? null : element("p", `clm-app-notice clm-app-notice--${kind}`, note);
			const list = element("div", "");
			for (const meeting of dates) {
				const card = element("article", "clm-app-card");
				const heading = element("h3", "clm-assignment-title", fsmMeetingAbout(meeting));
				if (meeting.key === key) {
					heading.setAttribute("tabindex", "-1");
					returnTo = heading;
					if (said) card.append(said);
				}
				const badge = fsmTurnBadge(meeting);
				if (badge) {
					const badges = element("div", "clm-assignment-badges");
					badges.append(badge);
					card.append(badges);
				}
				card.append(heading, ...fsmTurnLines(meeting));
				if (canEdit) card.append(fsmTurnButtons(meeting, fsmBackToWhoseTurn(arrangementId, meeting.key)));
				list.append(card);
			}
			if (said && !returnTo) overlay.append(said);
			if (dates.length === 0) overlay.append(element("p", "clm-empty-state", fsmTurnsText("none")));
			overlay.append(list);
			if (said && kind === "error") {
				said.setAttribute("tabindex", "-1");
				returnTo = said;
			} else if (said) {
				said.id = "clm-fsm-turn-said";
				(returnTo ?? title).setAttribute("aria-describedby", said.id);
			}
		}, null, opener);
		if (returnTo) {
			adminFocusElement(returnTo);
			(returnTo.closest("article") ?? returnTo).scrollIntoView?.({ block: "nearest" });
		}
	}

	/** What "Change overseer" needs from ./core (plugin 0.1.312). */
	const FSM_OVERSEER_HELPERS = ["fieldServiceOverseerText", "fieldServiceOverseerDates", "buildFieldServiceOverseerPayload"];

	/**
	 * Another brother for one date: choose the date, then the brother. Only the conductor is
	 * sent, so nothing else about the date changes, and neither do the repeating meeting and its
	 * order. [arrangement] offers that meeting's coming dates; [meeting] starts on that date (a
	 * one-off has only its own). A date the account may not change, such as one moved to the
	 * whole congregation, is not offered.
	 */
	function openFsmOverseerDialog({ arrangement = null, meeting = null }) {
		const text = coreFn("fieldServiceOverseerText");
		const datesIn = coreFn("fieldServiceOverseerDates");
		const buildPayload = coreFn("buildFieldServiceOverseerPayload");
		let bundle = state.fsmBundle;
		if (!bundle || !text || !datesIn || !buildPayload) return;
		const datesOf = (from, which) => datesIn(from, which).filter((entry) => fsmCanEdit(from, entry));
		const wanted = { arrangementId: arrangement?.id ?? meeting?.arrangementId ?? null, key: meeting?.key ?? null };
		let dates = datesOf(bundle, wanted);
		if (dates.length === 0) {
			sectionMessage("field-service-meetings", text("noDates"), "info", true);
			return;
		}
		const isOneOff = !wanted.arrangementId;
		const takesTurns = bundle.arrangements.some((entry) => entry.id === wanted.arrangementId && entry.conductorRotation.length > 0);
		let chosenKey = (dates.find((entry) => entry.key === meeting?.key) || dates[0]).key;
		let brotherId = "";

		openDialog((overlay) => {
			overlay.append(
				element("h2", "clm-section-title", text("title")),
				element("p", "clm-help", isOneOff ? `${dates[0].groupName}, ${friendlyDate(dates[0].date)}` : dates[0].groupName)
			);
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);
			const chosen = () => dates.find((entry) => entry.key === chosenKey) || dates[0];
			const line = (entry, none, away, named) => {
				const values = { date: friendlyDate(entry.date), name: entry.conductorName || "Name not available" };
				return text(!entry.conductorParticipantId ? none : (entry.conductorAway ? away : named), values);
			};
			const now = element("p", "");
			now.setAttribute("role", "status");
			const brothers = element("div", "");
			const drawBrothers = () => {
				const current = chosen();
				now.textContent = line(current, "currentNone", "currentAway", "current");
				// The brother who has the date now is not offered: choosing him would change nothing.
				const offered = bundle.candidates.filter((entry) => entry.id !== current.conductorParticipantId);
				const isAway = (entry) => Array.isArray(entry.awayDates) && entry.awayDates.includes(current.date);
				const available = offered.filter((entry) => !isAway(entry));
				const away = offered.filter(isAway);
				if (!available.some((entry) => entry.id === brotherId)) brotherId = "";
				const own = available.filter((entry) => entry.groupId === current.groupId);
				const others = available.filter((entry) => entry.groupId !== current.groupId);
				const select = buildSelectControl(
					[...own, ...others].map((entry) => ({ value: entry.id, label: entry.displayName })),
					brotherId,
					"Choose a brother"
				);
				if (away.length > 0) {
					const awayOwn = away.filter((entry) => entry.groupId === current.groupId);
					const awayOthers = away.filter((entry) => entry.groupId !== current.groupId);
					const group = document.createElement("optgroup");
					group.label = "Away on this date";
					group.disabled = true;
					for (const entry of [...awayOwn, ...awayOthers]) {
						const opt = document.createElement("option");
						opt.value = String(entry.id);
						opt.textContent = `${entry.displayName} (away)`;
						opt.disabled = true;
						group.append(opt);
					}
					select.append(group);
				}
				select.dataset.clmFsmOverseer = "1";
				select.addEventListener("change", () => { brotherId = select.value; });
				brothers.replaceChildren(labeledControl(text("overseer"), select));
			};
			const drawForm = () => {
				body.replaceChildren();
				if (!isOneOff) {
					const dateSelect = buildSelectControl(
						dates.map((entry) => ({ value: entry.key, label: line(entry, "choiceNone", "choiceAway", "choice") })),
						chosenKey
					);
					dateSelect.dataset.clmFsmOverseerDate = "1";
					dateSelect.addEventListener("change", () => {
						chosenKey = dateSelect.value;
						drawBrothers();
					});
					body.append(labeledControl(text("date"), dateSelect));
				}
				drawBrothers();
				const saveBtn = element("button", "clm-button clm-button--primary", "Save");
				saveBtn.type = "button";
				saveBtn.addEventListener("click", () => {
					const current = chosen();
					const check = buildPayload(current, brotherId);
					if (check.error) {
						message(check.error, "error", true);
						return;
					}
					if (!check.payload) {
						closeDialog();
						return;
					}
					const name = bundle.candidates.find((entry) => entry.id === brotherId)?.displayName || "";
					sendListChange({
						send: () => client.request("PUT", "field-service-meetings/dates", { body: check.payload }),
						note: text("saved", { name, date: friendlyDate(current.date) }),
						section: fsmChangeList(),
						failure: "The date could not be saved.",
						rebase,
					}).catch(() => {});
				});
				body.append(
					now,
					brothers,
					element("p", "clm-help", text(isOneOff ? "explanationOneOff" : (takesTurns ? "explanationRotation" : "explanation"))),
					saveBtn
				);
			};

			/** Someone else changed the date meanwhile: the dates and who has them are shown as they are now. */
			const rebase = () => {
				// The date being changed stays, also when its meeting has started by now.
				const fresh = state.fsmBundle ? datesOf(state.fsmBundle, { ...wanted, key: chosenKey }) : [];
				const date = chosen().date;
				const same = fresh.find((entry) => entry.key === chosenKey) || fresh.find((entry) => entry.date === date);
				if (!same) return false;
				bundle = state.fsmBundle;
				dates = fresh;
				chosenKey = same.key;
				drawForm();
				return true;
			};

			drawForm();
		});
	}

	/**
	 * Whether [load] read the meetings again, with their list still in front. A failed load keeps
	 * its error message there: the list from before is not used.
	 */
	async function fsmReadAgain(load) {
		const before = state.fsmBundle;
		await load();
		return sectionShown("field-service-meetings") && Boolean(state.fsmBundle) && state.fsmBundle !== before && state.dialog === null;
	}

	/**
	 * Change overseer on a repeating meeting: the list is read again first, because a meeting in
	 * it may have begun since it was loaded, or been yesterday's on a page left open.
	 */
	async function changeOverseerOfRepeating(arrangement, label) {
		if (!await fsmReadAgain(() => renderFieldServiceMeetingsTab())) return;
		// The button was drawn again with the list: closing the dialog goes back to the new one.
		const button = [...content.querySelectorAll("button")].find((entry) => entry.getAttribute("aria-label") === label);
		button?.focus({ preventScroll: true });
		openFsmOverseerDialog({ arrangement });
	}

	/** Requests > Change overseer: the Field service meetings section, on the date the brother can't make. */
	async function changeOverseerForNotice(target) {
		if (!await fsmReadAgain(() => showTab("field-service-meetings", { from: "requests" }))) return;
		const meeting = coreFn("fieldServiceMeetingForNotice")?.(state.fsmBundle, target);
		if (!meeting) {
			sectionMessage("field-service-meetings", "That meeting is outside the next six weeks or no longer takes place, so its overseer can't be changed here.", "info", true);
			return;
		}
		if (meeting.status === "cancelled") {
			sectionMessage("field-service-meetings", "That meeting has been cancelled, so its overseer can't be changed.", "info", true);
			return;
		}
		if (meeting.started === true) {
			sectionMessage("field-service-meetings", "That meeting has already started, so its overseer can't be changed.", "info", true);
			return;
		}
		if (!coreFn("fieldServiceOverseerCanChange")?.(meeting)) {
			sectionMessage("field-service-meetings", "That meeting has no overseer to change.", "info", true);
			return;
		}
		if (!fsmCanEdit(state.fsmBundle, meeting)) {
			sectionMessage("field-service-meetings", "You can't change the overseer for that group's meeting.", "info", true);
			return;
		}
		openFsmOverseerDialog({ meeting });
	}

	function openFsmExportPdfDialog() {
		const bundle = state.fsmBundle;
		if (!bundle) return;
		const FSM_MONTH_NAMES = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
		const [startY, startM] = bundle.today.split("-").map(Number);
		const monthOptions = [];
		for (let i = 0; i < 6; i += 1) {
			const totalM = (startM - 1) + i;
			const y = startY + Math.floor(totalM / 12);
			const m = (totalM % 12) + 1;
			const label = `${FSM_MONTH_NAMES[m - 1]} ${y}`;
			monthOptions.push({ value: `${y}-${m}`, year: y, month: m, label });
		}
		let chosenPeriod = monthOptions[0];
		let monthsCount = 1;
		let pdfShare = null;

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Export field service meetings (PDF)"));
			overlay.append(element(
				"p",
				"clm-help",
				"A PDF of the field service meetings in those months, under Midweek, Cart Witnessing and Afternoon Witnessing, with each date, time, group, place and conductor. Dates before today are left out. Zoom links and notes are left out."
			));
			const status = element("p", "clm-help");
			status.setAttribute("role", "status");
			const exportBtn = element("button", "clm-button clm-button--primary", "Share PDF");
			exportBtn.type = "button";
			pdfShare = createAdminPdfShareController({
				button: exportBtn,
				status,
				defaultLabel: "Share PDF",
				preparingText: "Preparing PDF…",
				downloadedText: "The PDF was downloaded.",
				getGeneration: () => state.fsmGeneration,
			});
			const forgetFile = () => pdfShare.reset();
			const startSelect = buildSelectControl(monthOptions.map((o) => ({ value: o.value, label: o.label })), chosenPeriod.value);
			startSelect.addEventListener("change", () => {
				chosenPeriod = monthOptions.find((o) => o.value === startSelect.value) || monthOptions[0];
				forgetFile();
			});
			const countSelect = buildSelectControl([
				{ value: "1", label: "1 month" },
				{ value: "2", label: "2 months" },
				{ value: "3", label: "3 months" },
			], "1");
			countSelect.addEventListener("change", () => {
				monthsCount = Number(countSelect.value);
				forgetFile();
			});
			exportBtn.addEventListener("click", () => {
				pdfShare.share({
					fetchPdf: () => client.requestPdf("field-service-meetings/schedule-pdf", {
						query: {
							month: String(chosenPeriod.month),
							year: String(chosenPeriod.year),
							months: String(monthsCount),
						},
					}),
					resolveFilename: (result) => (
						/^clm-field-service-meetings-\d{4}-\d{2}(-to-\d{4}-\d{2})?\.pdf$/.test(result.filename)
							? result.filename
							: "clm-field-service-meetings.pdf"
					),
					onError: (error, { stale }) => {
						const code = serverErrorCode(error);
						if (endFieldServiceMeetingsAccess(code)) {
							closeIfStillOpen(overlay);
							return;
						}
						if (stale) return;
						message(error instanceof Error ? error.message : "The schedule PDF could not be prepared.", "error", true);
					},
				}).catch(() => {});
			});
			overlay.append(
				labeledControl("Starting", startSelect),
				labeledControl("Months", countSelect),
				status,
				exportBtn
			);
		}, () => {
			if (pdfShare) pdfShare.reset();
		});
	}

	async function renderFieldServiceMeetingsTab(keepData = false) {
		const draw = () => {
			if (!sectionShown("field-service-meetings")) return;
			const bundle = state.fsmBundle;
			content.replaceChildren();
			if (!bundle) {
				content.append(element("p", "clm-empty-state", "Meetings for field service aren\u2019t available yet."));
				return;
			}
			const typeLabel = coreFn("fieldServiceMeetingTypeLabel") || ((t) => t);
			const whenLabel = coreFn("fieldServiceWhenLabel") || ((a) => a.startTime);
			const canEdit = (row) => fsmCanEdit(bundle, row);
			const canAdd = fsmGroupChoices(bundle, "midweek").length > 0;
			// A page still holding the ./core from before plugin 0.1.312 has no "Change overseer".
			const canChangeOverseer = FSM_OVERSEER_HELPERS.every((name) => coreFn(name));
			const overseerText = coreFn("fieldServiceOverseerText") || (() => "Away \u2014 change this date");
			const overseerButton = (which, about) => {
				const button = element("button", "clm-button", overseerText("button"));
				button.type = "button";
				const label = meetingActionLabel(overseerText("button"), about, (which.arrangement || which.meeting).groupName);
				button.setAttribute("aria-label", label);
				button.addEventListener("click", () => {
					if (which.arrangement) changeOverseerOfRepeating(which.arrangement, label).catch(() => {});
					else openFsmOverseerDialog(which);
				});
				return button;
			};

			const actions = element("div", "clm-overview-actions");
			const exportBtn = element("button", "clm-button", "Export PDF");
			exportBtn.type = "button";
			exportBtn.addEventListener("click", () => {
				openFsmExportPdfDialog();
			});
			actions.append(exportBtn);
			if (canAdd) {
				const addArrBtn = element("button", "clm-button clm-button--primary", "Add a repeating meeting");
				addArrBtn.type = "button";
				addArrBtn.addEventListener("click", () => openFsmArrangementDialog(null));
				const addOneOffBtn = element("button", "clm-button", "Add a one-off meeting");
				addOneOffBtn.type = "button";
				addOneOffBtn.addEventListener("click", () => openFsmDateDialog(null));
				actions.append(addArrBtn, addOneOffBtn);
			}
			content.append(actions);

			content.append(element("h2", "clm-section-title", "Repeating meetings"));
			for (const type of ["midweek", "cart_witnessing", "afternoon_witnessing"]) {
				const typeHeading = element("h3", "clm-schedule-part-section", typeLabel(type));
				content.append(typeHeading);
				const ofType = bundle.arrangements.filter((a) => a.type === type);
				if (ofType.length === 0) {
					content.append(element("p", "clm-help", "None yet."));
					continue;
				}
				for (const arr of ofType) {
					const arrAbout = whenLabel(arr);
					const card = element("article", "clm-app-card");
					card.append(element("h4", "clm-assignment-title", arrAbout));
					if (arr.groupTurns) {
						const { groups, dates } = arr.groupTurns;
						if (groups.length === 0) {
							card.append(element("p", "", fsmTurnsText("none")));
						} else {
							card.append(element("p", "", fsmTurnsText("line", { groups: groups.map((group) => group.name).join(", ") })));
							const next = dates.find((meeting) => meeting.groupTurn.skipped === "none" && !meeting.started);
							if (next) card.append(element("p", "", fsmTurnsText("next", { goes: next.groupName, date: friendlyDate(next.date) })));
						}
					} else {
						card.append(element("p", "clm-help", arr.groupName));
					}
					card.append(element("p", "", `Place: ${arr.locationLabel}`));
					if (arr.type !== "cart_witnessing") {
						if (arr.conductorRotation.length > 0) {
							card.append(element("p", "", `Takes turns: ${arr.conductorRotation.map((c) => c.name).join(", ")}`));
							if (arr.rotationStartDate) {
								card.append(element("p", "clm-help", `First turn on ${friendlyDate(arr.rotationStartDate)}, then one each ${arr.repeat === "monthly" ? "month" : "week"} in this order`));
							}
						} else {
							card.append(element("p", "", arr.conductorName ? `Conducted by ${arr.conductorName}` : "No conductor chosen yet"));
						}
					}
					const zoomEl = zoomParagraph(arr.zoomUrl);
					if (zoomEl) card.append(zoomEl);
					if (arr.locationNotes) card.append(element("p", "clm-help", arr.locationNotes));
					const rowBtns = element("div", "clm-overview-actions");
					if (arr.groupTurns) {
						const turnBtn = element("button", "clm-button", fsmTurnsText("button"));
						turnBtn.type = "button";
						turnBtn.dataset.clmFsmWhoseTurn = arr.id;
						turnBtn.setAttribute("aria-label", meetingActionLabel(fsmTurnsText("button"), arrAbout, arr.groupName));
						turnBtn.addEventListener("click", () => openFsmWhoseTurnDialog(arr.id));
						rowBtns.append(turnBtn);
					}
					if (!canEdit(arr)) {
						card.append(fsmReadOnlyNote(arr));
					} else {
						if (canChangeOverseer && arr.type !== "cart_witnessing") rowBtns.append(overseerButton({ arrangement: arr }, arrAbout));
						const editBtn = element("button", "clm-button", "Edit");
						editBtn.type = "button";
						editBtn.setAttribute("aria-label", meetingActionLabel("Edit", arrAbout, arr.groupName));
						editBtn.addEventListener("click", () => openFsmArrangementDialog(arr));
						const retireBtn = element("button", "clm-app-button--danger", "Retire");
						retireBtn.type = "button";
						retireBtn.setAttribute("aria-label", meetingActionLabel("Retire", arrAbout, arr.groupName));
						retireBtn.addEventListener("click", () => {
							const word = arr.repeat === "monthly" ? "monthly" : "weekly";
							openConfirmDialog({
								title: `Retire this ${word} meeting?`,
								body: "It no longer takes place, and its changed or cancelled dates are removed too. One-off meetings stay.",
								confirmLabel: `Retire ${word} meeting`,
								danger: true,
								onConfirm: () => sendListChange({
									send: () => client.request("POST", `field-service-meetings/arrangements/${encodeURIComponent(arr.id)}/delete`, {
										body: { rowVersion: arr.rowVersion },
									}),
									note: `${arr.repeat === "monthly" ? "Monthly" : "Weekly"} meeting retired.`,
									section: fsmChangeList(),
									failure: "The meeting could not be retired.",
								}),
							});
						});
						rowBtns.append(editBtn, retireBtn);
					}
					if (rowBtns.childElementCount > 0) card.append(rowBtns);
					content.append(card);
				}
			}

			content.append(element("h2", "clm-section-title", "Next 6 weeks"));
			if (bundle.meetings.length === 0) {
				content.append(element("p", "clm-empty-state", "No meetings in the next 6 weeks."));
				return;
			}
			for (const meeting of bundle.meetings) {
				const meetingAbout = fsmMeetingAbout(meeting);
				const card = element("article", "clm-app-card");
				const badges = element("div", "clm-assignment-badges");
				badges.append(element("span", "clm-badge clm-badge--info", typeLabel(meeting.type)));
				badges.append(element("span", "clm-badge clm-badge--info", meeting.repeat === "once" ? "One-off" : (meeting.repeat === "monthly" ? "Monthly" : "Weekly")));
				if (meeting.groupTurn) {
					const badge = fsmTurnBadge(meeting);
					if (badge) badges.append(badge);
				} else if (meeting.status === "cancelled") {
					badges.append(element("span", "clm-badge clm-badge--cancelled", "Cancelled"));
				} else if (meeting.changed && meeting.repeat !== "once") {
					badges.append(element("span", "clm-badge clm-badge--review", "Changed"));
				}
				card.append(
					badges,
					element("h3", "clm-assignment-title", meetingAbout),
					...(meeting.groupTurn ? fsmTurnLines(meeting) : [element("p", "clm-help", meeting.groupName)]),
					element("p", "", `Place: ${meeting.locationLabel}`)
				);
				if (meeting.type !== "cart_witnessing") {
					card.append(element("p", "", meeting.conductorName ? `Conducted by ${meeting.conductorName}` : "No conductor chosen yet"));
					// A cancelled date needs no brother, so it shows no away warning.
					if (meeting.conductorAway && meeting.status !== "cancelled") {
						card.append(element("p", "clm-app-notice clm-app-notice--warning", overseerText("awayBadge")));
					}
				}
				const zoomEl = zoomParagraph(meeting.zoomUrl);
				if (zoomEl) card.append(zoomEl);
				if (meeting.locationNotes) card.append(element("p", "clm-help", meeting.locationNotes));

				if (!canEdit(meeting)) {
					card.append(fsmReadOnlyNote(meeting));
				} else if (meeting.groupTurn) {
					card.append(fsmTurnButtons(meeting));
				} else {
					const rowBtns = element("div", "clm-overview-actions");
					if (canChangeOverseer && coreFn("fieldServiceOverseerCanChange")?.(meeting)) {
						rowBtns.append(overseerButton({ meeting }, meetingAbout));
					}
					const editText = meeting.repeat === "once" ? "Edit" : "Change this date";
					const editBtn = element("button", "clm-button", editText);
					editBtn.type = "button";
					editBtn.setAttribute("aria-label", meetingActionLabel(editText, meetingAbout, meeting.groupName));
					editBtn.addEventListener("click", () => openFsmDateDialog(meeting));
					rowBtns.append(editBtn);

					if (meeting.status === "cancelled") {
						const restoreText = meeting.repeat === "once" ? "Restore" : "Restore this date";
						const restoreBtn = element("button", "clm-button clm-button--primary", restoreText);
						restoreBtn.type = "button";
						restoreBtn.setAttribute("aria-label", meetingActionLabel(restoreText, meetingAbout, meeting.groupName));
						restoreBtn.addEventListener("click", () => {
							const useDelete = Boolean(meeting.arrangementId) && !meeting.detailsChanged && Boolean(meeting.overrideId);
							const repeatWord = meeting.repeat === "monthly" ? "monthly" : "weekly";
							const detailsWord = meeting.type === "cart_witnessing" ? "time and place" : "time, place and conductor";
							const explanation = useDelete
								? `It takes place again as the ${repeatWord} meeting does now, with its ${detailsWord}.`
								: (meeting.arrangementId
									? (meeting.type === "cart_witnessing"
										? "It takes place again with the changes made for this date (its time, place or details)."
										: "It takes place again with the changes made for this date (its time, place, conductor or details). Its conductor is checked again.")
									: "This one-off meeting takes place again.");
							openConfirmDialog({
								title: `Restore ${friendlyDate(meeting.date)}?`,
								body: explanation,
								confirmLabel: "Restore date",
								onConfirm: () => sendListChange({
									send: () => (useDelete
										? client.request("POST", `field-service-meetings/dates/${encodeURIComponent(meeting.overrideId)}/delete`, {
											body: { rowVersion: meeting.rowVersion },
										})
										: client.request("PUT", "field-service-meetings/dates", {
											body: { overrideId: meeting.overrideId, rowVersion: meeting.rowVersion, status: "scheduled" },
										})),
									note: "Date restored.",
									section: fsmChangeList(),
									failure: "The date could not be restored.",
								}),
							});
						});
						rowBtns.append(restoreBtn);
					} else {
						const cancelBtn = element("button", "clm-app-button--danger", "Cancel this date");
						cancelBtn.type = "button";
						cancelBtn.setAttribute("aria-label", meetingActionLabel("Cancel this date", meetingAbout, meeting.groupName));
						cancelBtn.addEventListener("click", () => {
							openConfirmDialog({
								title: `Cancel ${friendlyDate(meeting.date)}?`,
								body: meeting.arrangementId
									? `${friendlyDate(meeting.date)} only. Other ${meeting.repeat === "monthly" ? "months" : "weeks"} stay as they are.`
									: `Cancel the one-off meeting on ${friendlyDate(meeting.date)}?`,
								confirmLabel: "Cancel this date",
								danger: true,
								onConfirm: () => sendListChange({
									send: () => client.request("PUT", "field-service-meetings/dates", {
										body: meeting.overrideId
											? { overrideId: meeting.overrideId, rowVersion: meeting.rowVersion, status: "cancelled" }
											: { arrangementId: meeting.arrangementId, date: meeting.date, status: "cancelled" },
									}),
									note: "Date cancelled.",
									section: fsmChangeList(),
									failure: "The date could not be cancelled.",
								}),
							});
						});
						rowBtns.append(cancelBtn);
					}

					if (meeting.overrideId && (meeting.repeat === "once" || meeting.status !== "cancelled")) {
						const isOneOff = meeting.repeat === "once";
						const backText = isOneOff ? "Delete" : `Back to ${meeting.repeat === "monthly" ? "monthly" : "weekly"}`;
						const backBtn = element(
							"button",
							isOneOff ? "clm-app-button--danger" : "clm-button",
							backText
						);
						backBtn.type = "button";
						backBtn.setAttribute("aria-label", meetingActionLabel(backText, meetingAbout, meeting.groupName));
						backBtn.addEventListener("click", () => openFsmRemoveDateDialog(meeting));
						rowBtns.append(backBtn);
					}
					card.append(rowBtns);
				}
				content.append(card);
			}
		};

		if (keepData && state.fsmBundle) {
			draw();
			return;
		}
		const latest = startSectionLoad("field-service-meetings");
		setLocalBusy(true);
		sectionMessage("field-service-meetings", "Loading meetings for field service…", "info", false, { passive: true });
		try {
			await reloadFieldServiceMeetingsBundle();
			draw();
			renderStatus();
			sectionMessage("field-service-meetings", "Meetings for field service updated.", "success", false, { passive: true });
		} catch (error) {
			if (endFieldServiceMeetingsAccess(serverErrorCode(error))) return;
			if (isScopeError(error)) {
				if (sectionShown("field-service-meetings")) content.replaceChildren();
				await handleScopeError(error);
			} else if (latest()) {
				const errMsg = error instanceof Error && error.message ? error.message : "Couldn\u2019t load the meetings.";
				showSectionLoadError("field-service-meetings", errMsg, () => renderFieldServiceMeetingsTab(false), "Loading meetings for field service…");
			}
		} finally {
			setLocalBusy(false);
		}
	}

	/* ---------------- Shepherding & Group Visits ---------------------- */

	function statusBadgeClass(status) {
		if (status === "completed") return "clm-badge clm-badge--info";
		if (status === "postponed") return "clm-badge clm-badge--review";
		if (status === "cancelled") return "clm-badge clm-badge--cancelled";
		return "clm-badge";
	}

	/** A card's status, as a badge on a row of its own. */
	function visitStatusBadges(status, label) {
		const badges = element("div", "clm-assignment-badges");
		badges.append(element("span", statusBadgeClass(status), label));
		return badges;
	}

	/**
	 * A row of buttons choosing one of [choices], the chosen one marked aria-pressed="true", as
	 * the People switcher and the ops sections' view switches are.
	 *
	 * @param {string} label What the row chooses, for VoiceOver.
	 * @param {{ id: string, label: string }[]} choices
	 * @param {string} chosen
	 * @param {(id: string) => void} onChoose Called for a choice other than the chosen one.
	 * @param {string} className
	 */
	function pressedChoiceBar(label, choices, chosen, onChoose, className) {
		const bar = element("div", className);
		bar.setAttribute("role", "group");
		bar.setAttribute("aria-label", label);
		bar.dataset.clmChoiceGroup = label;
		for (const choice of choices) {
			const button = element("button", "", choice.label);
			button.type = "button";
			button.dataset.clmChoiceId = choice.id;
			button.setAttribute("aria-pressed", choice.id === chosen ? "true" : "false");
			button.addEventListener("click", () => {
				if (choice.id !== chosen) onChoose(choice.id);
			});
			bar.append(button);
		}
		return bar;
	}

	function captureFocusedChoice(container) {
		const active = typeof document !== "undefined" ? document.activeElement : null;
		if (!active || typeof container?.contains !== "function" || !container.contains(active)) {
			return null;
		}
		const id = active.dataset?.clmChoiceId;
		if (!id) return null;
		const bar = typeof active.closest === "function" ? active.closest("[data-clm-choice-group]") : null;
		const group = bar?.dataset?.clmChoiceGroup;
		if (!group) return null;
		return { group, id };
	}

	function restoreFocusedChoice(container, saved) {
		if (!saved || !container) return;
		const bars = container.querySelectorAll("[data-clm-choice-group]");
		for (const bar of bars) {
			if (bar.dataset?.clmChoiceGroup !== saved.group) continue;
			const buttons = bar.querySelectorAll("[data-clm-choice-id]");
			const target = [...buttons].find((button) => button.dataset?.clmChoiceId === saved.id) || buttons[0] || null;
			if (target && typeof target.focus === "function") {
				target.focus({ preventScroll: true });
			}
			return;
		}
	}

	/** Where a Shepherding call change belongs (see fsmChangeList). */
	function callsChangeList() {
		return {
			tabId: "shepherding",
			// A call added from the last visits changes them and the calls.
			reload: async () => {
				await reloadShepherdingBundle();
				if (state.shepherdingSection === "last-visits") await reloadShepherdingOverview();
			},
			redraw: () => renderShepherdingTab(true),
			endAccess: endShepherdingAccess,
			// A call that visits this elder himself: another elder arranges it, and he keeps Shepherding.
			reloadsOnRefusal: (code) => code === "shepherding_own_call",
		};
	}

	/** Where a Group visits change belongs (see fsmChangeList). */
	function visitsChangeList() {
		return {
			tabId: "shepherding",
			reload: reloadGroupVisitsBundle,
			redraw: () => renderShepherdingTab(true),
			endAccess: endGroupVisitsAccess,
		};
	}

	/**
	 * Whether this page's ./core reads calls with no date (Date TBD), several visited publishers
	 * and two visitors (plugin 0.1.232). A page opened before that update keeps its older core,
	 * whose parser refuses the whole list over one undated call and whose save builder knows
	 * only one publisher and a dated call: such a page asks for dated calls only (no undated=1)
	 * and leaves Date TBD and a second publisher to the web app once it is opened again.
	 */
	function coreKnowsShepherdingTbd() {
		return coreFn("groupShepherdingHouseholds") !== null;
	}

	/**
	 * The call editor's start: the stored call, or a new planned one today. householdParticipantId
	 * is the first publisher chosen, which is all an older core's save builder reads.
	 * person is whom a new call is for, when it is started from the last visits.
	 */
	function shepherdingCallDraft(call, bundle, person = null) {
		const householdIds = call
			? (Array.isArray(call.households) && call.households.length > 0
				? call.households.map((h) => h.participantId)
				: (call.householdParticipantId ? [call.householdParticipantId] : []))
			: (person !== null ? [person.id] : []);
		return {
			dateTbd: Boolean(call && !call.visitDate),
			visitDate: call ? (call.visitDate || "") : bundle.today,
			householdIds,
			householdParticipantId: householdIds[0] ?? null,
			status: call ? call.status : "planned",
			visitorIds: call ? call.visitors.map((v) => v.participantId) : [],
			notes: call ? (call.notes || "") : "",
		};
	}

	/** The group visit editor's start: the stored visit, or a new planned one on the next weekend. */
	function groupVisitDraft(visit, bundle) {
		const suggestStart = coreFn("suggestedGroupVisitStart");
		const suggestEnd = coreFn("suggestedGroupVisitEnd");
		const startDefault = suggestStart ? suggestStart(bundle.today) : bundle.today;
		return {
			groupId: visit ? visit.groupId : (bundle.groups[0]?.id ?? null),
			startDate: visit ? visit.startDate : startDefault,
			endDate: visit ? visit.endDate : (suggestEnd ? suggestEnd(startDefault) : startDefault),
			status: visit ? visit.status : "planned",
			notes: visit ? (visit.notes || "") : "",
		};
	}

	async function reloadShepherdingBundle() {
		const parseCalls = coreFn("parseShepherdingBundle");
		if (!parseCalls) throw new Error("Shepherding calls are not available yet.");
		// undated=1 adds the Date TBD calls, which only a core from plugin 0.1.232 on can read.
		const query = coreKnowsShepherdingTbd() ? { undated: "1" } : {};
		const raw = await client.request("GET", "shepherding-calls", { query, timeoutMs: READ_TIMEOUT_MS });
		state.shepherdingBundle = parseCalls(raw);
		return state.shepherdingBundle;
	}

	/**
	 * Whether this page's ./core can read and draw the last visits (plugin 0.1.323). A page opened
	 * before that update shows the calls only, until the web app is opened again.
	 */
	function coreKnowsShepherdingOverview() {
		return coreFn("parseShepherdingOverview") !== null && coreFn("shepherdingOverviewView") !== null;
	}

	/** When each publisher was last visited: read when that section is opened, kept in memory only. */
	async function reloadShepherdingOverview() {
		const raw = await client.request("GET", "shepherding-calls/overview", { timeoutMs: READ_TIMEOUT_MS });
		state.shepherdingOverview = coreFn("parseShepherdingOverview")(raw);
		return state.shepherdingOverview;
	}

	/** A new call for a publisher in the last visits; the form's lists come with the calls. */
	async function addCallFromLastVisits(person) {
		// Read again each time: a publisher added since, and today's date, must be in the form.
		setLocalBusy(true);
		try {
			await reloadShepherdingBundle();
		} catch (error) {
			if (endShepherdingAccess(serverErrorCode(error))) return;
			if (isScopeError(error)) await handleScopeError(error);
			else message(error instanceof Error ? error.message : "The call form could not be opened.", "error", true);
			return;
		} finally {
			setLocalBusy(false);
		}
		if (!sectionShown("shepherding") || state.shepherdingSection !== "last-visits" || state.dialog !== null) return;
		openShepherdingCallDialog(null, person);
	}

	/** Skip a publisher in the last visits, after a question, or undo that at once ([change] is ./core's). */
	function changeShepherdingSkip(change, button) {
		let answer = null;
		const save = () => sendListChange({
			send: async () => {
				answer = await client.request("PUT", change.route, { body: change.body });
			},
			note: change.saved,
			section: {
				...callsChangeList(),
				// WordPress answers with the new list; it is read again only after a refusal.
				reload: async () => {
					if (answer === null) await reloadShepherdingOverview();
					else state.shepherdingOverview = coreFn("parseShepherdingOverview")(answer);
				},
				redraw: async () => {
					await renderShepherdingTab(true);
					if (answer !== null && state.dialog === null && sectionShown("shepherding")) state.shepherdingOverviewList?.view.clmFocusAfterSkip();
				},
			},
			failure: change.failure,
		});
		if (!change.question) {
			save().catch(() => {});
			return;
		}
		openConfirmDialog({ title: change.title, body: change.question, confirmLabel: change.label, opener: button, onConfirm: save });
	}

	async function reloadGroupVisitsBundle() {
		const parseVisits = coreFn("parseGroupVisitsBundle");
		if (!parseVisits) throw new Error("Group visits are not available yet.");
		const raw = await client.request("GET", "group-visits", { timeoutMs: READ_TIMEOUT_MS });
		state.groupVisitsBundle = parseVisits(raw);
		return state.groupVisitsBundle;
	}

	function endShepherdingAccess(code) {
		if (code !== "shepherding_forbidden" && code !== "clm_shepherding_forbidden") return false;
		state.shepherdingBundle = null;
		state.shepherdingOverview = null;
		state.shepherdingOverviewList = null;
		state.serverCanManageShepherding = false;
		// The profile's answer is out of date too, until GET me is asked again.
		if (state.profile?.canManageShepherding === true) {
			state.profile = { ...state.profile, canManageShepherding: false };
		}
		computeTabs();
		if (canManageGroupVisits()) {
			state.shepherdingSection = "group-visits";
			renderNav();
			renderShepherdingTab();
		} else if (state.activeTab === "shepherding") {
			if (state.tabs.length > 0) showTab(state.tabs[0].id).catch(() => {});
			else renderNav();
		} else {
			renderNav();
		}
		message("Only active elders can manage shepherding calls.", "error", true);
		return true;
	}

	function endGroupVisitsAccess(code) {
		if (code !== "group_visits_forbidden" && code !== "clm_group_visits_forbidden") return false;
		state.groupVisitsBundle = null;
		state.groupVisitsGeneration += 1;
		state.serverCanManageGroupVisits = false;
		computeTabs();
		if (canManageShepherding()) {
			state.shepherdingSection = "calls";
			renderNav();
			renderShepherdingTab();
		} else if (state.activeTab === "shepherding") {
			if (state.tabs.length > 0) showTab(state.tabs[0].id).catch(() => {});
			else renderNav();
		} else {
			renderNav();
		}
		message("Only the Coordinator or Service Overseer can manage group visits.", "error", true);
		return true;
	}

	/**
	 * Whether an older core, which sends only the first publisher chosen, would lose a publisher
	 * ticked in [draft]: more than one is chosen and the choice differs from the call's own.
	 */
	function shepherdingOlderCoreLosesHouseholds(draft, call) {
		if (draft.householdIds.length < 2) return false;
		const stored = new Set(call?.households?.length
			? call.households.map((h) => h.participantId)
			: (call?.householdParticipantId ? [call.householdParticipantId] : []));
		return draft.householdIds.length !== stored.size || draft.householdIds.some((id) => !stored.has(id));
	}

	/*
	 * The call editor's publisher and visitor lists as this shell drew them before ./core shared
	 * shepherdingHouseholdPicker, shepherdingVisitorPicker and shepherdingVisitorText, for a page
	 * opened before an update: that page keeps its older core, which lacks them (see
	 * newerCoreFunction). Each takes the core builder's arguments.
	 */

	/** "Alan Elder (elder)", with "not eligible now" for someone the call has who can't be chosen now. */
	function legacyShepherdingVisitorText(name, appointment, eligible) {
		const role = appointment === "elder"
			? "elder"
			: (appointment === "ministerial_servant" ? "ministerial servant" : (appointment === "publisher" ? "publisher" : ""));
		const text = role ? `${name} (${role})` : name;
		return eligible ? text : `${text}, not eligible now`;
	}

	function legacyShepherdingHouseholdPicker(doc, { sections, selectedIds, onChange }) {
		const householdField = fieldsetGroup("Publishers / families visited (sorted by surname)");
		const householdSearch = doc.createElement("input");
		householdSearch.type = "search";
		householdSearch.placeholder = "Type a name or family";
		householdSearch.autocomplete = "off";
		const householdList = element("div", "clm-household-list");
		const memberItems = [];
		const groupItems = [];
		const normSearch = (v) => String(v || "").normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
		const addHouseholdRow = (entry, className = "clm-checkbox-row") => {
			const row = element("label", className);
			const cb = doc.createElement("input");
			cb.type = "checkbox";
			cb.value = entry.id;
			cb.checked = selectedIds.includes(entry.id);
			const suffix = entry.groupName ? ` — ${entry.groupName}` : "";
			const note = entry.stored ? " (not eligible now)" : "";
			const text = `${entry.displayName}${suffix}${note}`;
			row.append(cb, element("span", "", text));
			const item = { entry, cb, row, key: normSearch(`${text} ${entry.familyName || ""} ${entry.lastName || ""}`) };
			memberItems.push(item);
			return item;
		};
		for (const section of sections) {
			if (section.kind === "single") {
				householdList.append(addHouseholdRow(section.entry).row);
				continue;
			}
			const wrap = element("div", "clm-household-group");
			const groupRow = element("label", "clm-checkbox-row clm-household-group-toggle");
			const groupCb = doc.createElement("input");
			groupCb.type = "checkbox";
			const membersWrap = element("div", "clm-household-members");
			const members = section.members.map((m) => {
				const item = addHouseholdRow(m, "clm-checkbox-row clm-household-member");
				membersWrap.append(item.row);
				return item;
			});
			groupRow.append(groupCb, element("span", "", `${section.label} (${members.length})`));
			wrap.append(groupRow, membersWrap);
			householdList.append(wrap);
			groupItems.push({ groupCb, labelKey: normSearch(section.label), members, wrap });
		}
		const syncHouseholds = () => {
			const q = normSearch(householdSearch.value);
			for (const item of memberItems) {
				item.row.hidden = Boolean(q) && !item.cb.checked && !item.key.includes(q);
			}
			for (const group of groupItems) {
				if (q && group.labelKey.includes(q)) {
					for (const m of group.members) m.row.hidden = false;
				}
				group.wrap.hidden = group.members.every((m) => m.row.hidden);
				const count = group.members.filter((m) => m.cb.checked).length;
				group.groupCb.checked = count === group.members.length;
				group.groupCb.indeterminate = count > 0 && count < group.members.length;
			}
			onChange(memberItems.filter((m) => m.cb.checked).map((m) => m.entry.id));
		};
		householdSearch.addEventListener("input", syncHouseholds);
		for (const item of memberItems) item.cb.addEventListener("change", syncHouseholds);
		for (const group of groupItems) {
			group.groupCb.addEventListener("change", () => {
				for (const m of group.members) m.cb.checked = group.groupCb.checked;
				syncHouseholds();
			});
		}
		syncHouseholds();
		householdField.append(labeledControl("Filter publishers or families", householdSearch), householdList);
		return householdField;
	}

	function legacyShepherdingVisitorPicker(doc, { visitors, storedVisitors, selectedIds, onChange }) {
		const visitorsField = fieldsetGroup("Visiting brothers (2, at least one elder)");
		const visitorList = element("div", "clm-visitor-list");
		// Someone the call has who can no longer be chosen (no longer an elder or ministerial
		// servant, or gone) is listed first, ticked, under the name the call has, so he can
		// be taken off; WordPress checks every visitor again when the date or the list changes.
		const listed = new Set(visitors.map((visitor) => visitor.id));
		const rows = [
			...storedVisitors
				.filter((visitor) => !listed.has(visitor.participantId))
				.map((visitor) => ({ id: visitor.participantId, text: legacyShepherdingVisitorText(visitor.name, visitor.appointment, false) })),
			...visitors.map((visitor) => ({ id: visitor.id, text: legacyShepherdingVisitorText(visitor.displayName, visitor.appointment, true) })),
		];
		let selected = [...selectedIds];
		for (const visitor of rows) {
			const row = element("label", "clm-checkbox-row");
			const cb = doc.createElement("input");
			cb.type = "checkbox";
			cb.value = visitor.id;
			cb.checked = selected.includes(visitor.id);
			cb.addEventListener("change", () => {
				if (cb.checked) {
					if (!selected.includes(visitor.id)) selected = [...selected, visitor.id];
				} else {
					selected = selected.filter((id) => id !== visitor.id);
				}
				onChange(selected);
			});
			row.append(cb, element("span", "", visitor.text));
			visitorList.append(row);
		}
		visitorsField.append(visitorList);
		return visitorsField;
	}

	function openShepherdingCallDialog(original = null, person = null) {
		let bundle = state.shepherdingBundle;
		if (!bundle) return;
		const buildPayload = coreFn("buildShepherdingCallSavePayload");
		// The call as stored, and what the editor opened with: both move on to the newer version
		// when someone else changes the call meanwhile (see rebase below).
		let current = original;
		let opened = shepherdingCallDraft(original, bundle, person);
		const draft = shepherdingCallDraft(original, bundle, person);

		let activeHouseholdField = null;
		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", original ? "Edit shepherding call" : "Add shepherding call"));
			// Ticked in the list below, which may be too long to show it.
			if (person !== null) overlay.append(element("p", "clm-help", `Visiting ${person.displayName}. Tick anyone else visited too.`));
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);

			const drawForm = () => {
				activeHouseholdField?.clmClearFilterStatus?.();
				activeHouseholdField = null;
				body.replaceChildren();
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
				tbdCb.name = "visitDateTbd";
				tbdCb.checked = draft.dateTbd;
				tbdCb.addEventListener("change", () => {
					draft.dateTbd = tbdCb.checked;
					dateInput.disabled = tbdCb.checked;
					if (tbdCb.checked) {
						draft.visitDate = "";
						dateInput.value = "";
					} else {
						// Back to the call's own date: never moved to today by a tick taken back.
						draft.visitDate = current?.visitDate || bundle.today;
						dateInput.value = draft.visitDate;
					}
				});
				tbdRow.append(tbdCb, element("span", "", "Date TBD (set a date later)"));
				dateField.append(labeledControl("Visit date", dateInput), tbdRow);

				const storedHouseholds = current?.households?.length
					? current.households
					: (current?.householdParticipantId ? [{ participantId: current.householdParticipantId, name: current.householdName }] : []);
				const groupFn = coreFn("groupShepherdingHouseholds");
				// A core from before 0.1.232 has no grouping: the offered publishers, then the call's own
				// that are no longer offered (gone, for example), ticked, so a notes or status edit keeps them.
				const householdSections = groupFn
					? groupFn(bundle.households, storedHouseholds)
					: [
						...bundle.households.map((h) => ({ kind: "single", entry: h })),
						...storedHouseholds
							.filter((s) => s?.participantId && !bundle.households.some((h) => h.id === s.participantId))
							.map((s) => ({
								kind: "single",
								entry: { id: s.participantId, displayName: s.name || "Name not available", groupName: null, stored: true },
							})),
					];
				// A page opened before an update holds a core without the shared pickers: this shell's own copies then.
				const buildHouseholdPicker = coreFn("shepherdingHouseholdPicker") || legacyShepherdingHouseholdPicker;
				const householdField = buildHouseholdPicker(document, {
					sections: householdSections,
					selectedIds: draft.householdIds,
					inlineReset: true,
					onChange: (ids) => {
						draft.householdIds = ids;
						draft.householdParticipantId = ids[0] ?? null;
					},
				});
				activeHouseholdField = householdField;

				const statusSelect = buildSelectControl([
					{ value: "planned", label: "Planned" },
					{ value: "completed", label: "Completed" },
					{ value: "postponed", label: "Postponed" },
					{ value: "cancelled", label: "Cancelled" },
				], draft.status);
				statusSelect.addEventListener("change", () => { draft.status = statusSelect.value; });

				const buildVisitorPicker = coreFn("shepherdingVisitorPicker") || legacyShepherdingVisitorPicker;
				const visitorsField = buildVisitorPicker(document, {
					visitors: bundle.visitors,
					storedVisitors: current?.visitors || [],
					selectedIds: draft.visitorIds,
					inlineReset: true,
					onChange: (ids) => { draft.visitorIds = ids; },
				});

				const notesInput = document.createElement("textarea");
				notesInput.rows = 3;
				notesInput.maxLength = 4000;
				notesInput.value = draft.notes;
				notesInput.addEventListener("input", () => { draft.notes = notesInput.value; });

				const saveBtn = element("button", "clm-button clm-button--primary", "Save call");
				saveBtn.type = "button";
				saveBtn.addEventListener("click", () => {
					if (!coreKnowsShepherdingTbd() && (draft.dateTbd || shepherdingOlderCoreLosesHouseholds(draft, current))) {
						message("This web app is out of date. Close it completely and reopen it, then try again.", "error", true);
						return;
					}
					const check = buildPayload ? buildPayload(draft, current, bundle) : { error: "Shepherding helper unavailable." };
					if (check.error) {
						const shepherdingControls = {
							visitDate: dateInput.disabled ? tbdCb : dateInput,
							householdIds: householdField,
							visitorIds: visitorsField,
							status: statusSelect,
							notes: notesInput,
						};
						message(check.error, "error", true, {
							control: shepherdingControls[check.field] || null,
							related: [
								...(check.field === "visitDate" ? [dateField] : []),
								...(check.related || []).map((key) => shepherdingControls[key]),
							],
						});
						return;
					}
					if (!check.payload) {
						closeDialog();
						return;
					}
					sendListChange({
						send: () => client.request("PUT", "shepherding-calls", { body: check.payload }),
						note: "Shepherding call saved.",
						section: callsChangeList(),
						failure: "The shepherding call could not be saved.",
						rebase: current ? rebase : null,
					}).catch(() => {});
				});

				body.append(
					dateField,
					householdField,
					labeledControl("Status", statusSelect),
					visitorsField,
					labeledControl("Notes (optional, encrypted)", notesInput),
					saveBtn
				);
			};

			/** Someone else changed the call meanwhile: the editor moves on to their version, keeping what was typed. */
			const rebase = () => {
				const fresh = state.shepherdingBundle?.calls.find((entry) => entry.id === current?.id);
				if (!fresh) return false;
				bundle = state.shepherdingBundle;
				const now = shepherdingCallDraft(fresh, bundle);
				Object.assign(draft, rebasedEditorDraft(draft, opened, now));
				opened = now;
				current = fresh;
				drawForm();
				return true;
			};

			drawForm();
		}, () => {
			activeHouseholdField?.clmClearFilterStatus?.();
			activeHouseholdField = null;
		});
	}

	function openGroupVisitDialog(original = null) {
		let bundle = state.groupVisitsBundle;
		if (!bundle) return;
		const buildPayload = coreFn("buildGroupVisitSavePayload");
		// The visit as stored, and what the editor opened with: both move on to the newer version
		// when someone else changes the visit meanwhile (see rebase below).
		let current = original;
		let opened = groupVisitDraft(original, bundle);
		const draft = groupVisitDraft(original, bundle);

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", original ? "Edit group visit" : "Add group visit"));
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);

			const drawForm = () => {
				body.replaceChildren();
				const groupSelect = buildSelectControl(
					bundle.groups.map((g) => ({ value: g.id, label: g.name })),
					draft.groupId,
					bundle.groups.length > 1 ? "Choose group" : null
				);
				groupSelect.addEventListener("change", () => {
					draft.groupId = groupSelect.value === "" ? null : Number(groupSelect.value);
				});

				const startInput = document.createElement("input");
				startInput.type = "date";
				startInput.min = bundle.from;
				startInput.max = bundle.to;
				startInput.value = draft.startDate;

				const endInput = document.createElement("input");
				endInput.type = "date";
				endInput.min = bundle.from;
				endInput.max = bundle.to;
				endInput.value = draft.endDate;

				startInput.addEventListener("input", () => {
					draft.startDate = startInput.value;
					if (!current && coreFn("suggestedGroupVisitEnd")) {
						draft.endDate = coreFn("suggestedGroupVisitEnd")(draft.startDate);
						endInput.value = draft.endDate;
					}
				});
				endInput.addEventListener("input", () => { draft.endDate = endInput.value; });

				const statusSelect = buildSelectControl([
					{ value: "planned", label: "Planned" },
					{ value: "completed", label: "Completed" },
					{ value: "postponed", label: "Postponed" },
					{ value: "cancelled", label: "Cancelled" },
				], draft.status);
				statusSelect.addEventListener("change", () => { draft.status = statusSelect.value; });

				const notesInput = document.createElement("textarea");
				notesInput.rows = 3;
				notesInput.maxLength = 4000;
				notesInput.value = draft.notes;
				notesInput.addEventListener("input", () => { draft.notes = notesInput.value; });

				const saveBtn = element("button", "clm-button clm-button--primary", "Save group visit");
				saveBtn.type = "button";
				saveBtn.addEventListener("click", () => {
					const check = buildPayload ? buildPayload(draft, current, bundle) : { error: "Group visit helper unavailable." };
					if (check.error) {
						message(check.error, "error", true);
						return;
					}
					if (!check.payload) {
						closeDialog();
						return;
					}
					sendListChange({
						send: () => client.request("PUT", "group-visits", { body: check.payload }),
						note: "Group visit saved.",
						section: visitsChangeList(),
						failure: "The group visit could not be saved.",
						rebase: current ? rebase : null,
					}).catch(() => {});
				});

				body.append(
					labeledControl("Group", groupSelect),
					labeledControl("Start date", startInput),
					labeledControl("End date", endInput),
					labeledControl("Status", statusSelect),
					labeledControl("Notes (optional, encrypted)", notesInput),
					saveBtn
				);
			};

			/** Someone else changed the visit meanwhile: the editor moves on to their version, keeping what was typed. */
			const rebase = () => {
				const fresh = state.groupVisitsBundle?.visits.find((entry) => entry.id === current?.id);
				if (!fresh) return false;
				bundle = state.groupVisitsBundle;
				const now = groupVisitDraft(fresh, bundle);
				Object.assign(draft, rebasedEditorDraft(draft, opened, now));
				opened = now;
				current = fresh;
				drawForm();
				return true;
			};

			drawForm();
		});
	}

	function openGenerateGroupVisitsDialog() {
		const bundle = state.groupVisitsBundle;
		if (!bundle) return;
		const startDefault = coreFn("suggestedGroupVisitStart") ? coreFn("suggestedGroupVisitStart")(bundle.today) : bundle.today;
		const stateGen = {
			startDate: startDefault,
			interval: "monthly",
			count: Math.min(24, Math.max(1, bundle.groups.length)),
			groupIds: bundle.groups.map((g) => g.id),
			skipCongregationEvents: true,
			preview: null,
			// The choices the preview was made for (choicesKey): it is shown, and saved, only while
			// they still hold, as Android's previewedFor.
			previewedFor: null,
		};
		// The choices as they are sent, the groups in the order they were ticked.
		const choicesKey = () => JSON.stringify([
			stateGen.startDate,
			stateGen.interval,
			stateGen.count,
			stateGen.groupIds,
			stateGen.skipCongregationEvents,
		]);
		const generateBody = (save) => ({
			startDate: stateGen.startDate,
			interval: stateGen.interval,
			count: stateGen.count,
			groupIds: [...stateGen.groupIds],
			skipCongregationEvents: stateGen.skipCongregationEvents,
			save,
		});

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Generate group visit schedule"));
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);
			// The preview's card, with its Save schedule.
			let previewCard = null;
			/** A choice changed: a preview made for other choices goes, Save schedule with it. */
			const choiceChanged = () => {
				if (stateGen.preview !== null && stateGen.previewedFor === choicesKey()) return;
				stateGen.preview = null;
				stateGen.previewedFor = null;
				previewCard?.remove();
				previewCard = null;
			};

			const drawGen = () => {
				body.replaceChildren();
				previewCard = null;
				const startInput = document.createElement("input");
				startInput.type = "date";
				startInput.value = stateGen.startDate;
				startInput.addEventListener("input", () => {
					stateGen.startDate = startInput.value;
					choiceChanged();
				});

				const intervalSelect = buildSelectControl([
					{ value: "monthly", label: "Monthly" },
					{ value: "every_2_weeks", label: "Every 2 weeks" },
					{ value: "every_3_weeks", label: "Every 3 weeks" },
					{ value: "every_4_weeks", label: "Every 4 weeks" },
				], stateGen.interval);
				intervalSelect.addEventListener("change", () => {
					stateGen.interval = intervalSelect.value;
					choiceChanged();
				});

				const countInput = document.createElement("input");
				countInput.type = "number";
				countInput.min = "1";
				countInput.max = "24";
				countInput.value = String(stateGen.count);
				countInput.addEventListener("input", () => {
					stateGen.count = Math.max(1, Math.min(24, Number(countInput.value) || 1));
					choiceChanged();
				});

				const skipLabel = element("label", "clm-checkbox-row");
				const skipCb = document.createElement("input");
				skipCb.type = "checkbox";
				skipCb.checked = stateGen.skipCongregationEvents;
				skipCb.addEventListener("change", () => {
					stateGen.skipCongregationEvents = skipCb.checked;
					choiceChanged();
				});
				skipLabel.append(skipCb, element("span", "", "Skip congregation events"));

				const groupField = fieldsetGroup("Groups to visit");
				const groupList = element("div", "clm-rotation-list");
				bundle.groups.forEach((g) => {
					const row = element("div", "clm-rotation-row");
					const lbl = element("label", "clm-checkbox-row");
					const cb = document.createElement("input");
					cb.type = "checkbox";
					cb.checked = stateGen.groupIds.includes(g.id);
					cb.addEventListener("change", () => {
						if (cb.checked) {
							if (!stateGen.groupIds.includes(g.id)) stateGen.groupIds.push(g.id);
						} else {
							stateGen.groupIds = stateGen.groupIds.filter((id) => id !== g.id);
						}
						choiceChanged();
					});
					lbl.append(cb, element("span", "", g.name));
					row.append(lbl);
					groupList.append(row);
				});
				groupField.append(groupList);

				const previewBtn = element("button", "clm-button", "Preview schedule");
				previewBtn.type = "button";
				previewBtn.addEventListener("click", async () => {
					if (stateGen.groupIds.length === 0) {
						message("Choose at least one group.", "error", true, { control: groupField });
						return;
					}
					const key = choicesKey();
					// The choices stay as they are while WordPress works out their dates.
					const fields = [...body.querySelectorAll("input, select")];
					for (const field of fields) field.disabled = true;
					setLocalBusy(true);
					try {
						const raw = await client.request("POST", "group-visits/generate", { body: generateBody(false) });
						const parseGen = coreFn("parseGroupVisitsGenerateResponse");
						const parsed = parseGen ? parseGen(raw) : raw;
						// Closed, or other choices made meanwhile: these dates are for nothing on screen.
						if (state.dialog !== overlay || choicesKey() !== key) return;
						stateGen.preview = parsed;
						stateGen.previewedFor = key;
						drawGen();
					} catch (error) {
						if (endGroupVisitsAccess(serverErrorCode(error))) {
							closeIfStillOpen(overlay);
							return;
						}
						if (state.dialog === overlay) message(error instanceof Error ? error.message : "Could not generate group visits.", "error", true);
					} finally {
						for (const field of fields) field.disabled = false;
						setLocalBusy(false);
					}
				});

				body.append(
					labeledControl("First weekend", startInput),
					labeledControl("Interval", intervalSelect),
					labeledControl("Visits to schedule (1–24)", countInput),
					skipLabel,
					groupField,
					previewBtn
				);

				if (stateGen.preview) {
					const pv = stateGen.preview;
					const pvBox = element("div", "clm-app-card");
					pvBox.append(element("h3", "clm-assignment-title", `Proposed visits (${pv.visits.length})`));
					for (const visit of pv.visits) {
						pvBox.append(element("p", "", `${visit.groupName}: ${friendlyDate(visit.startDate)} – ${friendlyDate(visit.endDate)}`));
					}
					if (pv.skippedEvents.length > 0) {
						pvBox.append(element("p", "clm-help", `Skipped events: ${pv.skippedEvents.map((e) => `${friendlyDate(e.date)} (${e.label})`).join(", ")}`));
					}
					if (pv.alreadyPlanned.length > 0) {
						pvBox.append(element("p", "clm-help", `Already planned: ${pv.alreadyPlanned.map((v) => `${v.groupName} (${friendlyDate(v.startDate)})`).join(", ")}`));
					}
					const saveGenBtn = element("button", "clm-button clm-button--primary", "Save schedule");
					saveGenBtn.type = "button";
					setBoundaryDisabled(saveGenBtn, pv.visits.length === 0);
					saveGenBtn.addEventListener("click", () => {
						// Only dates that were previewed are saved: other choices need a preview of their own.
						if (stateGen.preview === null || stateGen.previewedFor !== choicesKey()) {
							choiceChanged();
							message("Preview the dates for these choices before saving.", "error", true);
							return;
						}
						sendListChange({
							send: () => client.request("POST", "group-visits/generate", { body: generateBody(true) }),
							note: "Group visit schedule saved.",
							section: visitsChangeList(),
							failure: "The group visit schedule could not be saved.",
						}).catch(() => {});
					});
					pvBox.append(saveGenBtn);
					previewCard = pvBox;
					body.append(pvBox);
				}
			};
			drawGen();
		});
	}

	function openGroupVisitsExportPdfDialog() {
		const bundle = state.groupVisitsBundle;
		if (!bundle) return;
		let fromDate = bundle.today;
		let toDate = shiftIsoDate(bundle.today, 365);
		let pdfShare = null;

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", "Export group visits PDF"));
			const status = element("p", "clm-help");
			status.setAttribute("role", "status");
			const exportBtn = element("button", "clm-button clm-button--primary", "Share PDF");
			exportBtn.type = "button";
			pdfShare = createAdminPdfShareController({
				button: exportBtn,
				status,
				defaultLabel: "Share PDF",
				preparingText: "Preparing PDF…",
				downloadedText: "The PDF was downloaded.",
				getGeneration: () => state.groupVisitsGeneration,
			});
			const forgetFile = () => pdfShare.reset();

			const fromInput = document.createElement("input");
			fromInput.type = "date";
			fromInput.value = fromDate;
			const toInput = document.createElement("input");
			toInput.type = "date";
			toInput.value = toDate;
			for (const kind of ["input", "change"]) {
				fromInput.addEventListener(kind, () => {
					if (fromInput.value === fromDate) return;
					fromDate = fromInput.value;
					forgetFile();
				});
				toInput.addEventListener(kind, () => {
					if (toInput.value === toDate) return;
					toDate = toInput.value;
					forgetFile();
				});
			}

			exportBtn.addEventListener("click", () => {
				pdfShare.share({
					canShare: () => {
						if (!fromDate || !toDate || fromDate > toDate) {
							message("Choose a valid date range.", "error", true);
							return false;
						}
						return true;
					},
					fetchPdf: () => client.requestPdf("group-visits/schedule-pdf", {
						query: { from: fromDate, to: toDate },
					}),
					resolveFilename: (result) => (
						/^clm-group-visits-\d{4}-\d{2}(-to-\d{4}-\d{2})?\.pdf$/.test(result.filename)
							? result.filename
							: "clm-group-visits.pdf"
					),
					onError: (error, { stale }) => {
						const code = serverErrorCode(error);
						if (endGroupVisitsAccess(code)) {
							closeIfStillOpen(overlay);
							return;
						}
						if (stale) return;
						message(error instanceof Error ? error.message : "Group visits PDF could not be prepared.", "error", true);
					},
				}).catch(() => {});
			});
			overlay.append(
				labeledControl("From", fromInput),
				labeledControl("To", toInput),
				status,
				exportBtn
			);
		}, () => {
			if (pdfShare) pdfShare.reset();
		});
	}

	async function renderShepherdingTab(keepData = false) {
		const callsAllowed = canManageShepherding();
		const visitsAllowed = canManageGroupVisits();
		if (!callsAllowed && !visitsAllowed) {
			if (sectionShown("shepherding")) content.replaceChildren(element("p", "clm-empty-state", "Shepherding is not available for this device."));
			return;
		}
		if (!callsAllowed) state.shepherdingSection = "group-visits";
		else if (
			(state.shepherdingSection === "group-visits" && !visitsAllowed)
			|| (state.shepherdingSection === "last-visits" && !coreKnowsShepherdingOverview())
		) state.shepherdingSection = "calls";
		const sections = [
			...(callsAllowed ? [{ id: "calls", label: "Calls" }] : []),
			...(callsAllowed && coreKnowsShepherdingOverview() ? [{ id: "last-visits", label: "Last visits" }] : []),
			...(visitsAllowed ? [{ id: "group-visits", label: "Group visits" }] : []),
		];
		const activeSection = state.shepherdingSection;

		const draw = (fallbackChoice = null) => {
			if (!sectionShown("shepherding")) return;
			const shownList = state.shepherdingOverviewList;
			if (
				activeSection === "last-visits"
				&& state.shepherdingOverview
				&& shownList !== null
				&& shownList.sections === sections.length
				&& content.contains(shownList.view)
			) {
				// A newer answer goes into the list on screen, so a name being typed is not lost.
				shownList.view.clmShowOverview(state.shepherdingOverview);
				return;
			}
			const active = typeof document !== "undefined" ? document.activeElement : null;
			const focusDroppedToBody = !active || (typeof document !== "undefined" && active === document.body);
			const focusedChoice = captureFocusedChoice(content) || (focusDroppedToBody ? fallbackChoice : null);
			try {
				content.replaceChildren();
			if (sections.length > 1) {
				content.append(pressedChoiceBar("Shepherding sections", sections, activeSection, (id) => {
					state.shepherdingSection = id;
					// The last visits are read each time they are opened.
					renderShepherdingTab(id !== "last-visits" && Boolean(id === "calls" ? state.shepherdingBundle : state.groupVisitsBundle));
				}, "clm-ops-segmented clm-people-switcher"));
			}

			const filterOptions = [
				{ id: "upcoming", label: "Upcoming" },
				...(activeSection === "calls" ? [{ id: "completed", label: "Completed" }] : []),
				{ id: "past", label: "Past" },
				{ id: "all", label: "All" },
			];
			// Below the section switcher, so marked as the second choice; as wide as the words need.
			const filterClass = "clm-ops-segmented clm-ops-segmented--secondary clm-ops-segmented--fit";

			if (activeSection === "group-visits") {
				const gvBundle = state.groupVisitsBundle;
				content.append(element(
					"p",
					"clm-help",
					"Schedule when the Service Overseer visits each field service group. Both the Coordinator and Service Overseer can plan the schedule; the Service Overseer conducts every visit."
				));
				if (!gvBundle) {
					content.append(element("p", "clm-empty-state", "Group visits aren\u2019t available yet."));
					return;
				}
				const actions = element("div", "clm-overview-actions");
				const addBtn = element("button", "clm-button clm-button--primary", "Add group visit");
				addBtn.type = "button";
				setBoundaryDisabled(addBtn, gvBundle.groups.length === 0);
				addBtn.addEventListener("click", () => openGroupVisitDialog(null));
				const genBtn = element("button", "clm-button", "Generate schedule");
				genBtn.type = "button";
				setBoundaryDisabled(genBtn, gvBundle.groups.length === 0);
				genBtn.addEventListener("click", () => openGenerateGroupVisitsDialog());
				const pdfBtn = element("button", "clm-button", "Export PDF");
				pdfBtn.type = "button";
				pdfBtn.addEventListener("click", () => {
					openGroupVisitsExportPdfDialog();
				});
				actions.append(addBtn, genBtn, pdfBtn);
				content.append(actions);

				content.append(pressedChoiceBar("Group visits to show", filterOptions, state.groupVisitsFilter, (id) => {
					state.groupVisitsFilter = id;
					draw();
				}, filterClass));

				const filterVisits = coreFn("filterGroupVisits");
				const statusLabel = coreFn("shepherdingStatusLabel") || ((s) => s);
				const shown = filterVisits ? filterVisits(gvBundle.visits, gvBundle.today, state.groupVisitsFilter) : gvBundle.visits;
				if (shown.length === 0) {
					content.append(element(
						"p",
						"clm-empty-state",
						state.groupVisitsFilter === "past"
							? "No group visits in the last year."
							: (state.groupVisitsFilter === "all" ? "No group visits are arranged." : "No Service Overseer group visits are arranged from today.")
					));
					return;
				}
				for (const visit of shown) {
					const card = element("article", "clm-app-card");
					const dateRange = visit.startDate === visit.endDate
						? friendlyDate(visit.startDate)
						: `${friendlyDate(visit.startDate)} – ${friendlyDate(visit.endDate)}`;
					card.append(
						visitStatusBadges(visit.status, statusLabel(visit.status)),
						element("h3", "clm-assignment-title", visit.groupName),
						element("p", "", dateRange)
					);
					if (visit.notes) card.append(element("p", "clm-help", visit.notes));
					const rowBtns = element("div", "clm-overview-actions");
					if (visit.status === "planned" || visit.status === "postponed") {
						const doneBtn = element("button", "clm-button clm-button--primary", "Mark done");
						doneBtn.type = "button";
						doneBtn.addEventListener("click", () => {
							sendListChange({
								send: () => client.request("PUT", "group-visits", {
									body: { id: visit.id, rowVersion: visit.rowVersion, status: "completed" },
								}),
								note: "Group visit marked done.",
								section: visitsChangeList(),
								failure: "The group visit could not be updated.",
							}).catch(() => {});
						});
						rowBtns.append(doneBtn);
					}
					const editBtn = element("button", "clm-button", "Edit");
					editBtn.type = "button";
					editBtn.addEventListener("click", () => openGroupVisitDialog(visit));
					const deleteBtn = element("button", "clm-app-button--danger", "Delete");
					deleteBtn.type = "button";
					deleteBtn.addEventListener("click", () => {
						openConfirmDialog({
							title: "Delete this group visit?",
							body: `Delete ${visit.groupName} (${dateRange})?`,
							confirmLabel: "Delete group visit",
							danger: true,
							onConfirm: () => sendListChange({
								send: () => client.request("POST", `group-visits/${encodeURIComponent(visit.id)}/delete`, {
									body: { rowVersion: visit.rowVersion },
								}),
								note: "Group visit deleted.",
								section: visitsChangeList(),
								failure: "The group visit could not be deleted.",
							}),
						});
					});
					rowBtns.append(editBtn, deleteBtn);
					card.append(rowBtns);
					content.append(card);
				}
				return;
			}

			if (activeSection === "last-visits") {
				if (!state.shepherdingOverview) {
					content.append(element("p", "clm-empty-state", "The last visits aren\u2019t available yet."));
					return;
				}
				const view = coreFn("shepherdingOverviewView")(document, {
					overview: state.shepherdingOverview,
					filters: state.shepherdingOverviewFilters,
					onAddCall: (person) => { addCallFromLastVisits(person).catch(() => {}); },
					onSkip: changeShepherdingSkip,
				});
				state.shepherdingOverviewList = { view, sections: sections.length };
				content.append(view);
				return;
			}

			// Calls section
			const bundle = state.shepherdingBundle;
			if (!bundle) {
				content.append(element("p", "clm-empty-state", "Shepherding calls aren\u2019t available yet."));
				return;
			}
			const actions = element("div", "clm-overview-actions");
			const addCallBtn = element("button", "clm-button clm-button--primary", "Add shepherding call");
			addCallBtn.type = "button";
			addCallBtn.addEventListener("click", () => openShepherdingCallDialog(null));
			actions.append(addCallBtn);
			content.append(actions);

			content.append(pressedChoiceBar("Shepherding calls to show", filterOptions, state.shepherdingFilter, (id) => {
				state.shepherdingFilter = id;
				draw();
			}, filterClass));

			const filterCalls = coreFn("filterShepherdingCalls");
			const statusLabel = coreFn("shepherdingStatusLabel") || ((s) => s);
			const visitorsText = coreFn("shepherdingVisitorsLine") || (() => "");
			const shown = filterCalls ? filterCalls(bundle.calls, bundle.today, state.shepherdingFilter) : bundle.calls;
			if (shown.length === 0) {
				// Which of the filters is shown, in words, as Android says it.
				const emptyMessage = state.shepherdingFilter === "completed"
					? "No completed calls in this period."
					: (state.shepherdingFilter === "past"
						? "No calls in the last year."
						: (state.shepherdingFilter === "all" ? "No calls are arranged." : "No calls are arranged from today."));
				content.append(element(
					"p",
					"clm-empty-state",
					emptyMessage
				));
				return;
			}
			for (const call of shown) {
				const card = element("article", "clm-app-card");
				card.append(
					visitStatusBadges(call.status, statusLabel(call.status)),
					element("h3", "clm-assignment-title", call.householdName),
					element("p", "", friendlyDate(call.visitDate)),
					element("p", "", visitorsText(call.visitors))
				);
				if (call.notes) card.append(element("p", "clm-help", call.notes));
				const rowBtns = element("div", "clm-overview-actions");
				// A call with no date can only be planned or postponed (WordPress: date_required), so it
				// is given its date in Edit before it is marked done.
				if (call.visitDate && (call.status === "planned" || call.status === "postponed")) {
					const doneBtn = element("button", "clm-button clm-button--primary", "Mark done");
					doneBtn.type = "button";
					doneBtn.addEventListener("click", () => {
						sendListChange({
							send: () => client.request("PUT", "shepherding-calls", {
								body: { id: call.id, rowVersion: call.rowVersion, status: "completed" },
							}),
							note: "Shepherding call marked done.",
							section: callsChangeList(),
							failure: "The shepherding call could not be updated.",
						}).catch(() => {});
					});
					rowBtns.append(doneBtn);
				}
				const editBtn = element("button", "clm-button", "Edit");
				editBtn.type = "button";
				editBtn.addEventListener("click", () => openShepherdingCallDialog(call));
				rowBtns.append(editBtn);
				if (bundle.canDelete !== false) {
					const deleteBtn = element("button", "clm-app-button--danger", "Delete");
					deleteBtn.type = "button";
					deleteBtn.addEventListener("click", () => {
						openConfirmDialog({
							title: "Delete this shepherding call?",
							body: call.visitDate
								? `Delete the shepherding call to ${call.householdName} on ${friendlyDate(call.visitDate)}?`
								: `Delete the shepherding call to ${call.householdName} (Date TBD)?`,
							confirmLabel: "Delete call",
							danger: true,
							onConfirm: () => sendListChange({
								send: () => client.request("POST", `shepherding-calls/${encodeURIComponent(call.id)}/delete`, {
									body: { rowVersion: call.rowVersion },
								}),
								note: "Shepherding call deleted.",
								section: callsChangeList(),
								failure: "The shepherding call could not be deleted.",
							}),
						});
					});
					rowBtns.append(deleteBtn);
				}
				card.append(rowBtns);
				content.append(card);
			}
			} finally {
				restoreFocusedChoice(content, focusedChoice);
			}
		};

		const loaded = {
			calls: state.shepherdingBundle,
			"last-visits": state.shepherdingOverview,
			"group-visits": state.groupVisitsBundle,
		};
		if (keepData && loaded[activeSection]) {
			draw();
			return;
		}
		const pendingChoice = captureFocusedChoice(content);
		setLocalBusy(true);
		const loadingText = { calls: "Loading shepherding calls…", "last-visits": "Loading last visits…", "group-visits": "Loading group visits…" };
		sectionMessage("shepherding", loadingText[activeSection], "info", false, { passive: true });
		try {
			if (activeSection === "group-visits") {
				await reloadGroupVisitsBundle();
				draw(pendingChoice);
				sectionMessage("shepherding", "Group visits updated.", "success", false, { passive: true });
			} else if (activeSection === "last-visits") {
				await reloadShepherdingOverview();
				draw(pendingChoice);
				sectionMessage("shepherding", "Last visits updated.", "success", false, { passive: true });
			} else {
				await reloadShepherdingBundle();
				draw(pendingChoice);
				sectionMessage("shepherding", "Shepherding calls updated.", "success", false, { passive: true });
			}
			renderStatus();
		} catch (error) {
			const code = serverErrorCode(error);
			if (activeSection === "group-visits" && endGroupVisitsAccess(code)) return;
			if (activeSection !== "group-visits" && endShepherdingAccess(code)) return;
			// The last visits keep the row of sections, so the calls can still be opened.
			if (activeSection === "last-visits") draw(pendingChoice);
			else if (sectionShown("shepherding")) content.replaceChildren();
			if (isScopeError(error)) await handleScopeError(error);
			else sectionMessage("shepherding", error instanceof Error ? error.message : "Couldn\u2019t load shepherding.", "error", true);
		} finally {
			setLocalBusy(false);
		}
	}

	/* ---------------- Special events & weeks (Coordinator) ------------ */

	function specialEventsChangeList() {
		return {
			tabId: "special-events",
			reload: reloadSpecialEventsBundle,
			redraw: () => renderSpecialEventsTab(true),
			endAccess: endSpecialEventsAccess,
		};
	}

	async function reloadSpecialEventsBundle() {
		const parseBundle = coreFn("parseSpecialEventsBundle");
		if (!parseBundle) throw new Error("Special events are not available yet.");
		const raw = await client.request("GET", "special-events", { timeoutMs: READ_TIMEOUT_MS });
		state.specialEventsBundle = parseBundle(raw);
		return state.specialEventsBundle;
	}

	function endSpecialEventsAccess(code) {
		if (code !== "special_events_forbidden" && code !== "clm_special_events_forbidden") return false;
		state.specialEventsBundle = null;
		state.serverCanManageSpecialEvents = false;
		computeTabs();
		if (state.activeTab === "special-events") {
			if (state.tabs.length > 0) showTab(state.tabs[0].id).catch(() => {});
			else renderNav();
		} else {
			renderNav();
		}
		message("Only the Coordinator can manage special events.", "error", true);
		return true;
	}

	// A help line under a dialog field, read out with the field.
	function describedHint(control, id, text) {
		const hint = element("p", "clm-help", text);
		hint.id = id;
		control.setAttribute("aria-describedby", id);
		return hint;
	}

	function openSpecialEventDialog(original = null) {
		const bundle = state.specialEventsBundle;
		if (!bundle || original?.readOnly === true) return;
		const eventTypes = coreFn("SPECIAL_EVENT_TYPES") || ["assembly", "convention", "circuit-visit", "memorial", "branch-visit", "other"];
		const typeLabelFn = coreFn("specialEventTypeLabel") || ((t) => t);
		const buildPayload = coreFn("buildSpecialEventSavePayload");
		const rangeLabelFn = coreFn("groupVisitDateRangeText") || ((s, e) => (s === e ? s : `${s} – ${e}`));

		const initialType = original?.type || "assembly";
		const draft = {
			type: initialType,
			label: original?.label || typeLabelFn(initialType),
			startDate: original?.startDate || bundle.today,
			endDate: original?.endDate || bundle.today,
			notes: original?.notes || "",
			circuitOverseerName: original?.circuitOverseerName || "",
			serviceTalkTitle: original?.serviceTalkTitle || "",
			closingSongNumber: original?.closingSongNumber !== null && original?.closingSongNumber !== undefined
				? String(original.closingSongNumber)
				: "",
		};
		// An older WordPress has no weekend programme and refuses its three keys.
		const weekendProgramme = bundle.weekendProgramme === true;
		if (weekendProgramme) {
			draft.publicTalkTitle = original?.publicTalkTitle || "";
			draft.concludingTalkTitle = original?.concludingTalkTitle || "";
			draft.weekendClosingSongNumber = String(original?.weekendClosingSongNumber ?? "");
		}
		// Null from an older WordPress, which decides by the event's type and refuses the two keys.
		const cancellingTypes = Array.isArray(bundle.cancellingTypes) ? bundle.cancellingTypes : null;
		if (cancellingTypes) {
			draft.cancelsMidweek = original ? original.cancelsMidweek === true : cancellingTypes.includes(initialType);
			draft.cancelsWeekend = original ? original.cancelsWeekend === true : cancellingTypes.includes(initialType);
		}
		let labelEdited = Boolean(original);
		let endEdited = Boolean(original);

		openDialog((overlay) => {
			overlay.append(element("h2", "clm-section-title", original ? "Edit special event" : "Add special event"));
			const form = element("div", "clm-dialog-stack");
			overlay.append(form);

			const typeSelect = document.createElement("select");
			for (const t of eventTypes) {
				const opt = document.createElement("option");
				opt.value = t;
				opt.textContent = typeLabelFn(t);
				typeSelect.append(opt);
			}
			typeSelect.value = draft.type;

			const titleInput = document.createElement("input");
			titleInput.type = "text";
			titleInput.maxLength = 190;
			titleInput.value = draft.label;
			titleInput.addEventListener("input", () => {
				draft.label = titleInput.value;
				labelEdited = Boolean(titleInput.value.trim());
			});

			const startInput = document.createElement("input");
			startInput.type = "date";
			startInput.value = draft.startDate;

			const endInput = document.createElement("input");
			endInput.type = "date";
			endInput.value = draft.endDate;

			startInput.addEventListener("input", () => {
				const prev = draft.startDate;
				draft.startDate = startInput.value;
				if (!endEdited || draft.endDate === prev || draft.endDate < draft.startDate) {
					draft.endDate = draft.startDate;
					endInput.value = draft.endDate;
				}
			});
			endInput.addEventListener("input", () => {
				draft.endDate = endInput.value;
				endEdited = true;
			});

			const notesInput = document.createElement("textarea");
			notesInput.rows = 3;
			notesInput.maxLength = 2000;
			notesInput.value = draft.notes;
			notesInput.addEventListener("input", () => { draft.notes = notesInput.value; });

			const coInput = document.createElement("input");
			coInput.type = "text";
			coInput.maxLength = 190;
			coInput.value = draft.circuitOverseerName;
			coInput.addEventListener("input", () => { draft.circuitOverseerName = coInput.value; });

			const talkInput = document.createElement("input");
			talkInput.type = "text";
			talkInput.maxLength = 500;
			talkInput.placeholder = "Leave blank until known";
			talkInput.value = draft.serviceTalkTitle;
			talkInput.addEventListener("input", () => { draft.serviceTalkTitle = talkInput.value; });

			const songInput = document.createElement("input");
			songInput.type = "number";
			songInput.min = "1";
			songInput.max = "999";
			songInput.placeholder = "TBD";
			songInput.value = draft.closingSongNumber;
			songInput.addEventListener("input", () => { draft.closingSongNumber = songInput.value; });

			const circuitWrap = element("div", "clm-dialog-stack");
			circuitWrap.append(
				labeledControl("Circuit overseer", coInput),
				...(original ? [] : [describedHint(coInput, "clm-special-event-co-hint", "Leave blank to use the name saved in WordPress Settings.")]),
				labeledControl("Service talk title (optional)", talkInput),
				labeledControl("Closing song number (optional)", songInput)
			);
			if (weekendProgramme) {
				const bound = (key, attributes) => {
					const input = Object.assign(document.createElement("input"), attributes);
					input.value = draft[key];
					input.addEventListener("input", () => { draft[key] = input.value; });
					return input;
				};
				const talkTitle = { type: "text", maxLength: 500, placeholder: "Leave blank until known" };
				const publicTalkInput = bound("publicTalkTitle", talkTitle);
				circuitWrap.append(
					element("h3", "clm-section-title", "Weekend meeting of the visit"),
					labeledControl("Public talk title (optional)", publicTalkInput),
					describedHint(publicTalkInput, "clm-special-event-weekend-hint", "Until a title is entered, everybody sees \u201CTitle to be announced\u201D."),
					labeledControl("Concluding talk title (optional)", bound("concludingTalkTitle", talkTitle)),
					labeledControl("Weekend closing song number (optional)", bound("weekendClosingSongNumber", { type: "number", min: "1", max: "999", placeholder: "TBD" }))
				);
			}
			const cancelsWrap = element("fieldset", "clm-app-fieldset");
			cancelsWrap.append(element("legend", "", "Which meetings does this event cancel?"));
			const cancelBoxes = [["cancelsMidweek", "Midweek meeting"], ["cancelsWeekend", "Weekend meeting"]].map(([key, text]) => {
				const box = document.createElement("input");
				box.type = "checkbox";
				box.name = key;
				box.checked = draft[key] === true;
				box.addEventListener("change", () => { draft[key] = box.checked; });
				const row = element("label", "clm-talk-outline-item", text);
				row.prepend(box);
				cancelsWrap.append(row);
				return [key, box];
			});
			cancelsWrap.append(element("p", "clm-help", "A cancelled meeting is left out of schedules, support duties, reminders and attendance. The other one goes on as usual."));
			const syncCircuitVisibility = () => {
				circuitWrap.hidden = draft.type !== "circuit-visit";
				// A visit moves the midweek meeting and never cancels one.
				cancelsWrap.hidden = !cancellingTypes || draft.type === "circuit-visit";
			};
			syncCircuitVisibility();

			typeSelect.addEventListener("change", () => {
				draft.type = typeSelect.value;
				if (!original && !labelEdited) {
					draft.label = typeLabelFn(draft.type);
					titleInput.value = draft.label;
				}
				if (cancellingTypes) {
					// Another type starts from what that type usually cancels.
					for (const [key, box] of cancelBoxes) {
						draft[key] = cancellingTypes.includes(draft.type);
						box.checked = draft[key];
					}
				}
				syncCircuitVisibility();
			});

			const previewNote = element("p", "clm-help", "");
			const updatePreview = () => {
				previewNote.textContent = draft.startDate && draft.endDate
					? `Shown on Overview and Schedule for ${rangeLabelFn(draft.startDate, draft.endDate)}.`
					: "";
			};
			startInput.addEventListener("input", updatePreview);
			endInput.addEventListener("input", updatePreview);
			updatePreview();

			const saveBtn = element("button", "clm-button clm-button--primary", original ? "Update event" : "Add event");
			saveBtn.type = "button";
			saveBtn.addEventListener("click", () => {
				const check = buildPayload ? buildPayload(draft, original) : { error: "Special events helper unavailable." };
				if (check.error) {
					message(check.error, "error", true);
					return;
				}
				const path = original ? `special-events/${encodeURIComponent(original.id)}` : "special-events";
				const method = original ? "PUT" : "POST";
				sendListChange({
					send: () => client.request(method, path, { body: check.payload }),
					// WordPress adds a sentence when a public talk is planned for a weekend the event cancels.
					note: (saved) => [original ? "Special event updated." : "Special event added.", typeof saved?.talkNotice === "string" ? saved.talkNotice.trim() : ""].filter(Boolean).join(" "),
					kind: (saved) => (typeof saved?.talkNotice === "string" && saved.talkNotice.trim() !== "" ? "warning" : "success"),
					section: specialEventsChangeList(),
					failure: "The special event could not be saved.",
				}).catch(() => {});
			});

			form.append(
				labeledControl("Event type", typeSelect),
				labeledControl("Title", titleInput),
				describedHint(titleInput, "clm-special-event-title-hint", "Titles are shown to all publishers."),
				labeledControl("Start date", startInput),
				labeledControl("End date", endInput),
				previewNote,
				cancelsWrap,
				labeledControl("Notes (optional)", notesInput),
				describedHint(notesInput, "clm-special-event-notes-hint", "Notes are never shown to publishers."),
				circuitWrap,
				saveBtn
			);
		});
	}

	async function renderSpecialEventsTab(keepData = false) {
		if (!canManageSpecialEvents()) {
			if (sectionShown("special-events")) {
				content.replaceChildren(element("p", "clm-empty-state", "Only the Coordinator can manage special events."));
			}
			return;
		}
		const draw = () => {
			if (!sectionShown("special-events")) return;
			const focusedChoice = captureFocusedChoice(content);
			try {
				content.replaceChildren();
			const bundle = state.specialEventsBundle;
			if (!bundle) {
				content.append(element("p", "clm-empty-state", "Special events aren\u2019t available yet."));
				return;
			}
			const typeLabelFn = coreFn("specialEventTypeLabel") || ((t) => t);
			const filterFn = coreFn("filterSpecialEvents");
			const rangeLabelFn = coreFn("groupVisitDateRangeText") || ((s, e) => (s === e ? s : `${s} – ${e}`));

			const intro = element("section", "clm-app-card");
			intro.append(
				element("h2", "clm-section-title", "Special events & weeks"),
				element("p", "clm-help", "Publishers see upcoming special events on Overview and as banners on overlapping Schedule weeks. Notes are never shown to publishers.")
			);
			const actions = element("div", "clm-overview-actions");
			const addBtn = element("button", "clm-button clm-button--primary", "Add special event");
			addBtn.type = "button";
			addBtn.addEventListener("click", () => openSpecialEventDialog(null));
			actions.append(addBtn);
			intro.append(actions);
			content.append(intro);

			const filterOptions = [
				{ id: "upcoming", label: "Upcoming" },
				{ id: "past", label: "Past" },
				{ id: "all", label: "All" },
			];
			content.append(pressedChoiceBar("Special events to show", filterOptions, state.specialEventsFilter, (id) => {
				state.specialEventsFilter = id;
				draw();
			}, "clm-ops-segmented"));

			const shown = filterFn ? filterFn(bundle.events, bundle.today, state.specialEventsFilter) : bundle.events;
			if (shown.length === 0) {
				content.append(element(
					"p",
					"clm-empty-state",
					state.specialEventsFilter === "past"
						? "No special events in the last year."
						: (state.specialEventsFilter === "all" ? "No special events have been added." : "No upcoming special events.")
				));
				return;
			}
			for (const event of shown) {
				const card = element("article", "clm-app-card");
				card.dataset.clmSpecialEventCard = event.id;
				card.append(
					element("p", "clm-assignment-category", typeLabelFn(event.type)),
					element("h3", "clm-assignment-title", event.label),
					element("p", "", rangeLabelFn(event.startDate, event.endDate))
				);
				const cancels = coreFn("specialEventCancelsText")?.(event);
				if (cancels) card.append(element("p", "clm-help", cancels));
				if (event.circuitOverseerName) {
					card.append(element("p", "clm-help", `Circuit overseer: ${event.circuitOverseerName}`));
				}
				if (event.serviceTalkTitle) {
					card.append(element("p", "clm-help", `Service talk: ${event.serviceTalkTitle}`));
				}
				if (bundle.weekendProgramme === true && event.type === "circuit-visit") {
					card.append(
						element("p", "clm-help", `Weekend public talk: ${event.publicTalkTitle || "Title to be announced"}`),
						element("p", "clm-help", `Weekend concluding talk: ${event.concludingTalkTitle || "Title to be announced"}`),
						element("p", "clm-help", `Weekend closing song: ${event.weekendClosingSongNumber ?? "To be announced"}`)
					);
				}
				if (event.notes) {
					card.append(element("p", "clm-help", event.notes));
				}
				const rowBtns = element("div", "clm-overview-actions");
				const editBtn = element("button", "clm-button", "Edit");
				editBtn.type = "button";
				editBtn.addEventListener("click", () => openSpecialEventDialog(event));
				if (event.readOnly === true) {
					// This app cannot read all of it: editing it here could lose what it cannot show.
					card.append(element("p", "clm-help", "Edit this event in WordPress."));
				}
				const deleteBtn = element("button", "clm-app-button--danger", "Delete");
				deleteBtn.type = "button";
				deleteBtn.addEventListener("click", () => {
					openConfirmDialog({
						title: "Delete this special event?",
						body: `Delete ${event.label} (${rangeLabelFn(event.startDate, event.endDate)})?`,
						confirmLabel: "Delete event",
						danger: true,
						onConfirm: () => sendListChange({
							send: () => client.request("POST", `special-events/${encodeURIComponent(event.id)}/delete`, { body: {} }),
							note: "Special event deleted.",
							section: specialEventsChangeList(),
							failure: "The special event could not be deleted.",
						}),
					});
				});
				if (event.readOnly === true) rowBtns.append(deleteBtn);
				else rowBtns.append(editBtn, deleteBtn);
				card.append(rowBtns);
				content.append(card);
			}
			} finally {
				restoreFocusedChoice(content, focusedChoice);
			}
		};

		if (keepData && state.specialEventsBundle) {
			draw();
			return;
		}
		setLocalBusy(true);
		sectionMessage("special-events", "Loading special events…", "info", false, { passive: true });
		try {
			await reloadSpecialEventsBundle();
			draw();
			sectionMessage("special-events", "Special events updated.", "success", false, { passive: true });
			renderStatus();
		} catch (error) {
			const code = serverErrorCode(error);
			if (endSpecialEventsAccess(code)) return;
			if (sectionShown("special-events")) content.replaceChildren();
			if (isScopeError(error)) await handleScopeError(error);
			else sectionMessage("special-events", error instanceof Error ? error.message : "Couldn\u2019t load special events.", "error", true);
		} finally {
			setLocalBusy(false);
		}
	}

	/* ---------------- Public Witnessing (the person's own shifts) ----- */

	/** The person's own shifts as the page has them now, for More and the Overview: either may be open by the time they come. */
	function takeOwnShifts(witnessingShifts) {
		if (state.overviewRaw === null || ownWeekIsSaved()) return;
		if (JSON.stringify(witnessingShifts) === JSON.stringify(state.overviewRaw.witnessingShifts ?? [])) return;
		state.overviewRaw = { ...state.overviewRaw, witnessingShifts };
		if (state.moreOpen) drawMore();
		else if (sectionShown("overview")) redrawOverview();
	}

	/** The shifts the linked publisher may book, built by ./core as the participant app shows them. */
	async function renderPublicWitnessingTab() {
		const container = element("div", "clm-public-witnessing");
		content.replaceChildren(container);
		const shown = () => sectionShown("public-witnessing") && container.isConnected;
		const view = newerCoreFunction("createPublicWitnessingView")({
			doc: document,
			container,
			request: (method, route, body) => client.request(method, route, method === "GET" ? { timeoutMs: READ_TIMEOUT_MS } : { body }),
			confirm: ({ title, body, confirmLabel }, proceed) => openConfirmDialog({
				title,
				body,
				confirmLabel,
				onConfirm: () => {
					closeDialog();
					proceed();
				},
			}),
			say: (text, kind, focus) => sectionMessage("public-witnessing", text, kind, focus),
			failed: async (error) => {
				if (!isScopeError(error)) return false;
				if (shown()) container.replaceChildren();
				await handleScopeError(error);
				return true;
			},
			notApproved: (text) => {
				state.profile = { ...state.profile, publicWitnessing: false };
				computeTabs();
				takeOwnShifts([]);
				// More may be open by now, also for somebody without a booking: its row goes.
				drawMore();
				const here = shown();
				(here ? showTab(state.tabs[0].id) : Promise.resolve(renderNav())).then(() => message(text, "error", true)).catch(() => {});
			},
			ownShifts: takeOwnShifts,
		});
		setLocalBusy(true);
		try {
			if (await view.load()) sectionMessage("public-witnessing", "Public witnessing shifts updated.", "success", false, { passive: true });
		} finally {
			setLocalBusy(false);
		}
	}

	let maintenanceView = null;

	/** The access or the connection ended: the task cards go, with what was typed on them. */
	function endMaintenanceView() {
		maintenanceView?.view.clear();
		maintenanceView = null;
	}

	/**
	 * Maintenance, built by ./core as the participant app shows it. One view for as long as it may
	 * be seen, so that what is typed on a task card outlives a Refresh and a look at another section.
	 */
	async function renderMaintenanceTab() {
		maintenanceView ??= makeMaintenanceView();
		const { view, container } = maintenanceView;
		content.replaceChildren(container);
		setLocalBusy(true);
		try {
			if (await view.load()) sectionMessage("maintenance", "Task cards updated.", "success", false, { passive: true });
		} finally {
			setLocalBusy(false);
		}
	}

	/** Maintenance opens on the task card the message is about; on the list without one (also over an older ./core). */
	function openTaskCardNext(item) {
		if (!item.assignmentId) return;
		maintenanceView ??= makeMaintenanceView();
		maintenanceView.view.openNext?.(item.assignmentId);
	}

	function makeMaintenanceView() {
		const container = element("div", "clm-maintenance");
		const view = newerCoreFunction("createMaintenanceView")({
			doc: document,
			container,
			request: (method, route, body, query = {}) => client.request(method, route, method === "GET" ? { query, timeoutMs: READ_TIMEOUT_MS } : { body }),
			confirm: ({ title, body, confirmLabel, danger }, proceed) => openConfirmDialog({
				title,
				body,
				confirmLabel,
				danger,
				onConfirm: () => {
					closeDialog();
					proceed();
				},
			}),
			fetchPdf: (route, fallbackName) => client.requestPdf(route, { fallbackName, asStored: true }),
			say: (text, kind, focus) => sectionMessage("maintenance", text, kind, focus),
			shown: () => sectionShown("maintenance") && container.isConnected,
			requestsAnswered: () => {
				rereadInboxWithRequests().catch(() => {});
			},
			failed: async (error) => {
				if (!isScopeError(error)) return false;
				await handleScopeError(error);
				return true;
			},
		});
		return { view, container };
	}

	/* ---------------- Connect links ----------------------------------- */

	/**
	 * Whether the list came from a plugin that decides the kind from the person and takes
	 * clientType (0.1.230 and later: it says webCodes, true or false), and this page's core reads
	 * those answers. Otherwise everything works as before: {participantId} alone, links only.
	 */
	function connectCombined(overview) {
		return overview?.decidesKind === true &&
			coreFn("parseCreatedPublisherLink") !== null &&
			coreFn("parseCreatedWebCode") !== null &&
			coreFn("webCodeShareText") !== null;
	}

	/** Whether iPhone/iPad codes are offered: only once the list says the site can serve the web app. */
	function connectOffersCodes(overview) {
		return connectCombined(overview) && overview.webCodes === true;
	}

	/**
	 * Whether this web app may make a link or code for [person]. WordPress decides the kind; this
	 * web app makes publishers' only (an administrator's needs an Android administrator phone or
	 * WordPress), and never one WordPress listed as unavailable. WordPress refuses either way.
	 */
	function connectPersonAvailable(person) {
		return person.available !== false && (person.kind === undefined || person.kind === "publisher");
	}

	/** Why [person] can't be chosen here, in WordPress's words where it gave some. */
	function connectPersonReason(person) {
		if (typeof person.reason === "string" && person.reason !== "") return person.reason;
		return person.kind === "administrator" ? CONNECT_ADMINISTRATOR_FROM_WEB : CONNECT_PERSON_UNAVAILABLE;
	}

	/** "Administrator · Secretary" for someone WordPress lists as an administrator; null for anyone else. */
	function connectPersonKindLine(person) {
		if (person.kind !== "administrator") return null;
		return ["Administrator", person.roleLabel].filter((part) => typeof part === "string" && part !== "").join(" · ");
	}

	/**
	 * A link or code WordPress made but this page won't show: revoked when its ID can be read,
	 * rather than left live with nobody holding it. True once WordPress revoked it.
	 */
	async function revokeUnheldConnect(id) {
		if (typeof id !== "string" || !ID_PATTERN.test(id)) return false;
		try {
			await client.request("POST", `connect-links/${encodeURIComponent(id)}/revoke`, { body: {} });
			return true;
		} catch {
			// It still expires by itself, and the list shows it for revoking.
			return false;
		}
	}

	/** A link or code that was made but is not shown, with why. */
	function connectNotShown(text) {
		return Object.assign(new Error(text), { code: "local_connect_not_shown" });
	}

	/**
	 * Ask WordPress for one person's link or code and read its answer as Android does: exactly the
	 * contract's keys, a link that leads back to this site, a web app address on this site. One
	 * that can't be shown is revoked. With a plugin before 0.1.230 the body is {participantId}.
	 */
	async function createConnect(participantId, clientType) {
		const combined = connectCombined(state.connectLinksOverview);
		const web = combined && clientType === "web";
		const noun = web ? "code" : "link";
		const body = combined ? { participantId, clientType: web ? "web" : "android" } : { participantId };
		const raw = await client.request("POST", "connect-links", { body });
		const read = combined
			? coreFn(web ? "parseCreatedWebCode" : "parseCreatedPublisherLink")
			: coreFn("parseCreatedConnectLink");
		let made = null;
		try {
			made = read ? read(raw) : raw;
		} catch {
			made = null;
		}
		if (made === null) {
			const revoked = await revokeUnheldConnect(raw && typeof raw === "object" ? raw.id : null);
			throw connectNotShown(revoked
				? `WordPress’s answer couldn’t be read, so the new ${noun} was revoked. Try again.`
				: `WordPress’s answer couldn’t be read. If the new ${noun} is listed as waiting, revoke it, then try again.`);
		}
		const onSite = coreFn(web ? "webAppAddressOnSite" : "connectLinkOnSite");
		if (onSite !== null && !onSite(web ? made.appUrl : made.url, restRoot)) {
			await revokeUnheldConnect(made.id);
			throw connectNotShown(web
				? "The server returned a web app address for another website."
				: "The server returned a connect link for another website.");
		}
		return made;
	}

	/**
	 * After a refusal: whether the list may have changed under it (the person became another
	 * administrator, WordPress was updated, the publisher left, or something was made that isn't
	 * shown), so it is read again and shows what became of it.
	 */
	function connectListChangedBy(error) {
		const code = serverErrorCode(error);
		return code === "local_connect_not_shown" ||
			(error?.status === 403 && (code === "connect_administrator_forbidden" || code === "forbidden")) ||
			(error?.status === 426 && code === "administrator_needs_new_app") ||
			(error?.status === 404 && code === "not_found");
	}

	function openCreateConnectLinkDialog() {
		const SEARCH_STATUS_DEBOUNCE_MS = 275;
		let query = "";
		let selectedId = null;
		let deviceStep = false;
		let clientType = "android";
		let searchStatusTimer = null;
		const cancelSearchStatus = () => {
			if (searchStatusTimer !== null) {
				clearTimeout(searchStatusTimer);
				searchStatusTimer = null;
			}
		};
		openDialog((overlay) => {
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);
			const searchInput = document.createElement("input");
			searchInput.type = "text";
			searchInput.maxLength = 80;
			searchInput.placeholder = "Search by name";
			const listContainer = element("div", "clm-dialog-stack");
			let createBtn = null;
			let searchStatus = null;
			let lastAnnouncedSearchStatus = "";

			const formatSearchStatus = (count) => {
				if (count === 0) return "No one matches.";
				if (count === 1) return "1 person matches.";
				return `${count} people match.`;
			};

			const scheduleSearchStatus = (count) => {
				cancelSearchStatus();
				const statusNode = searchStatus;
				if (!statusNode || !statusNode.isConnected) return;
				const nextText = formatSearchStatus(count);
				searchStatusTimer = setTimeout(() => {
					searchStatusTimer = null;
					if (!statusNode.isConnected) return;
					if (nextText === lastAnnouncedSearchStatus) return;
					lastAnnouncedSearchStatus = nextText;
					statusNode.textContent = nextText;
				}, SEARCH_STATUS_DEBOUNCE_MS);
			};

			const overview = () => state.connectLinksOverview;
			const people = () => overview()?.people ?? [];
			const shownPeople = () => {
				const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean);
				return words.length === 0
					? people()
					: people().filter((p) => words.every((w) => `${p.displayName} ${p.groupLabel}`.toLowerCase().includes(w)));
			};
			// Only someone still shown under the search, whom this web app may connect, can be chosen.
			const chosen = () => shownPeople().find((p) => p.id === selectedId && connectPersonAvailable(p)) ?? null;

			const focusHeading = () => {
				const heading = body.querySelector("h2");
				if (heading instanceof HTMLElement) {
					heading.setAttribute("tabindex", "-1");
					heading.focus({ preventScroll: true });
				}
			};

			const drawPeople = (announce = false) => {
				listContainer.replaceChildren();
				const shown = shownPeople();
				if (!shown.some((p) => p.id === selectedId && connectPersonAvailable(p))) selectedId = null;
				if (createBtn) setBoundaryDisabled(createBtn, selectedId === null);
				if (announce) scheduleSearchStatus(shown.length);
				if (shown.length === 0) {
					listContainer.append(element("p", "clm-empty-state", "No one matches."));
					return;
				}
				for (const person of shown) {
					const available = connectPersonAvailable(person);
					const row = element("label", available ? "clm-checkbox-row" : "clm-checkbox-row clm-connect-person--unavailable");
					const radio = document.createElement("input");
					radio.type = "radio";
					radio.name = "clm-connect-link-person";
					radio.value = person.id;
					radio.checked = available && selectedId === person.id;
					radio.disabled = !available;
					radio.addEventListener("change", () => {
						selectedId = person.id;
						if (createBtn) setBoundaryDisabled(createBtn, false);
					});
					const text = person.groupLabel ? `${person.displayName} (${person.groupLabel})` : person.displayName;
					row.append(radio, element("span", "", text));
					const kindLine = connectPersonKindLine(person);
					if (kindLine) row.append(element("span", "clm-help clm-connect-person-detail", kindLine));
					if (!available) row.append(element("span", "clm-help clm-connect-person-detail", connectPersonReason(person)));
					listContainer.append(row);
				}
			};

			const drawPersonStep = () => {
				const offerCodes = connectOffersCodes(overview());
				const promptText = offerCodes ? "Who is it for?" : "Who is the link for?";
				body.append(element("h2", "clm-section-title", promptText));
				const peopleGroup = element("fieldset", "clm-connect-device-choice");
				peopleGroup.append(element("legend", "clm-sr-only", promptText), listContainer);
				searchStatus = element("p", "clm-sr-only", "");
				searchStatus.setAttribute("role", "status");
				searchStatus.setAttribute("aria-live", "polite");
				searchStatus.setAttribute("aria-atomic", "true");
				lastAnnouncedSearchStatus = "";
				createBtn = element("button", "clm-button clm-button--primary", offerCodes ? "Next" : "Create link");
				createBtn.type = "button";
				createBtn.addEventListener("click", () => {
					const person = chosen();
					if (!person) return;
					if (connectOffersCodes(overview())) {
						// The device comes next; it starts at Android each time.
						clientType = "android";
						deviceStep = true;
						draw(true);
						return;
					}
					void create(person, "android");
				});
				body.append(labeledControl("Search by name", searchInput), searchStatus, peopleGroup, createBtn);
				drawPeople();
			};

			const drawDeviceStep = (person) => {
				body.append(element("h2", "clm-section-title", `Connect ${person.displayName}`));
				if (person.groupLabel) body.append(element("p", "clm-help", person.groupLabel));
				const choices = element("fieldset", "clm-connect-device-choice");
				choices.append(element("legend", "", CONNECT_DEVICE_HEADING));
				const note = element("p", "", "");
				note.setAttribute("aria-live", "polite");
				const confirmBtn = element("button", "clm-button clm-button--primary", "");
				confirmBtn.type = "button";
				const describe = () => {
					note.textContent = clientType === "web"
						? "A code to enter in the web app on their iPhone or iPad."
						: "A link to open on their Android phone.";
					confirmBtn.textContent = `Create ${connectNoun(clientType, "publisher")}`;
				};
				for (const choice of CONNECT_DEVICE_CHOICES) {
					const row = element("label", "clm-checkbox-row");
					const radio = document.createElement("input");
					radio.type = "radio";
					radio.name = "clm-connect-device";
					radio.value = choice.clientType;
					radio.checked = clientType === choice.clientType;
					radio.addEventListener("change", () => {
						clientType = choice.clientType;
						describe();
					});
					row.append(radio, element("span", "", choice.label));
					choices.append(row);
				}
				describe();
				confirmBtn.addEventListener("click", () => {
					void create(person, clientType);
				});
				const backBtn = element("button", "clm-button", "Back");
				backBtn.type = "button";
				backBtn.addEventListener("click", () => {
					deviceStep = false;
					draw(true);
				});
				body.append(choices, note, confirmBtn, backBtn);
			};

			const draw = (focus = false) => {
				cancelSearchStatus();
				body.replaceChildren();
				createBtn = null;
				searchStatus = null;
				const person = chosen();
				// The device step, for that person while they are still listed and codes are offered.
				if (deviceStep && (person === null || !connectOffersCodes(overview()))) deviceStep = false;
				if (deviceStep) drawDeviceStep(person);
				else drawPersonStep();
				if (focus) focusHeading();
			};

			const create = async (person, device) => {
				const dialog = state.dialog;
				const web = device === "web" && connectOffersCodes(overview());
				setLocalBusy(true);
				try {
					state.createdConnectLink = await createConnect(person.id, web ? "web" : "android");
					await reloadConnectLinks();
					closeIfStillOpen(dialog);
					renderConnectTab(true);
					toast(web ? "Code created." : "Connect link created.");
				} catch (error) {
					const text = connectCreateFailureMessage(error) ??
						(error instanceof Error && error.message ? error.message : `The connect ${web ? "code" : "link"} could not be created.`);
					const listed = overview();
					if (error?.status === 409 && serverErrorCode(error) === "participant_web_configuration_required" && listed) {
						// Codes are no longer offered until the list says they are.
						state.connectLinksOverview = Object.freeze({ ...listed, webCodes: false });
					} else if (connectListChangedBy(error)) {
						await reloadConnectLinks();
					}
					renderConnectTab(true);
					if (state.dialog !== dialog) {
						changeListNote({ tabId: "connect" }, text, "error");
						return;
					}
					// The person, now perhaps unavailable, or the device step without codes: as the list is now.
					draw();
					message(text, "error", true);
				} finally {
					setLocalBusy(false);
				}
			};

			searchInput.addEventListener("input", () => {
				query = searchInput.value;
				drawPeople(true);
			});
			draw();
		}, cancelSearchStatus);
	}

	/** Loads the connect links again; false (the list as shown stays) when that fails. */
	async function reloadConnectLinks() {
		const parseOverview = coreFn("parseConnectLinksOverview");
		if (!parseOverview) return false;
		try {
			const raw = await client.request("GET", "connect-links", { timeoutMs: READ_TIMEOUT_MS });
			state.connectLinksOverview = parseOverview(raw);
			return true;
		} catch {
			return false;
		}
	}

	function openRevokeConnectLinkDialog(link) {
		const formatTime = coreFn("formatWordPressUtcTime");
		const nameMatches = coreFn("revokeNameMatches") || ((a, b) => a.trim().toLowerCase() === b.trim().toLowerCase());
		const parseOverview = coreFn("parseConnectLinksOverview");
		const expires = formatTime ? formatTime(link.expiresAt) : link.expiresAt;
		const statusDetail = [link.groupLabel, `Not used yet. Works until ${expires}.`].filter(Boolean).join(". ");
		// "link", "code", "administrator link" or "administrator code", as its card names it.
		const noun = connectNoun(link.clientType, link.kind);
		const web = link.clientType === "web";
		const nounTitle = noun.charAt(0).toUpperCase() + noun.slice(1);
		const revokeLabel = `Revoke ${noun}`;
		let step = 1;

		/**
		 * A refused revoke (the link was used meanwhile, say): the list is loaded again and shows
		 * it as it is now, as on Android. A link that is no longer waiting has nothing left to
		 * revoke, so the dialog closes and the page says why, and when it is the link just made,
		 * its card goes too, so it isn't shared any more; one still waiting keeps the dialog
		 * open, to try again. A dialog that went meanwhile (an alert opened the Inbox) leaves the
		 * page to say that the link was not revoked.
		 */
		async function revokeRefused(error, dialog) {
			if (isScopeError(error)) {
				closeIfStillOpen(dialog);
				await handleScopeError(error);
				return;
			}
			const failure = noun === "link" ? "The connect link could not be revoked." : `The ${noun} could not be revoked.`;
			const text = error instanceof Error && error.message ? error.message : failure;
			await reloadConnectLinks();
			const waiting = state.connectLinksOverview?.links.some((entry) => entry.id === link.id && entry.status === "waiting") === true;
			if (!waiting && state.createdConnectLink?.id === link.id) state.createdConnectLink = null;
			renderConnectTab(true);
			if (state.dialog !== dialog) {
				changeListNote({ tabId: "connect" }, text === failure ? failure : `${failure} ${text}`, "error");
				return;
			}
			if (waiting) {
				message(text, "error", true);
				return;
			}
			closeDialog();
			changeListNote({ tabId: "connect" }, text, "error");
		}

		openDialog((overlay) => {
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);

			const drawStep = () => {
				body.replaceChildren();
				if (step === 1) {
					body.append(
						element("h2", "clm-section-title", `Revoke the ${noun} for ${link.participantName}?`),
						...(statusDetail ? [element("p", "clm-help", statusDetail)] : []),
						element("p", "", `It stops working at once: ${link.participantName} can’t connect with it. ${web
							? "To connect, they will need a new code."
							: "To connect, they will need a new connect link or one-time code."}`)
					);
					const continueBtn = element("button", "clm-button clm-button--primary", "Continue");
					continueBtn.type = "button";
					continueBtn.addEventListener("click", () => {
						step = 2;
						drawStep();
					});
					body.append(continueBtn);
					return;
				}
				body.append(
					element("h2", "clm-section-title", "Are you sure?"),
					...(statusDetail ? [element("p", "clm-help", statusDetail)] : []),
					element("p", "", `This can’t be undone. To revoke the ${noun}, type “${link.participantName}” below.`)
				);
				const nameInput = document.createElement("input");
				nameInput.type = "text";
				nameInput.maxLength = 250;
				nameInput.autocomplete = "off";
				const waitHint = `${revokeLabel} stays off until the name matches.`;
				const statusHint = element("p", "clm-help", waitHint);
				// A screen reader says the hint when it changes, without the focus leaving the name field.
				statusHint.setAttribute("role", "status");
				statusHint.setAttribute("aria-live", "polite");
				statusHint.setAttribute("aria-atomic", "true");
				const confirmBtn = element("button", "clm-app-button--danger", revokeLabel);
				confirmBtn.type = "button";
				setBoundaryDisabled(confirmBtn, true);

				let lastMatched = false;
				nameInput.addEventListener("input", () => {
					const matched = nameMatches(nameInput.value, link.participantName);
					setBoundaryDisabled(confirmBtn, !matched);
					if (matched !== lastMatched) {
						lastMatched = matched;
						statusHint.textContent = matched ? "That’s the name." : waitHint;
					}
				});

				confirmBtn.addEventListener("click", async () => {
					if (!nameMatches(nameInput.value, link.participantName)) return;
					const dialog = state.dialog;
					confirmBtn.disabled = true;
					setLocalBusy(true);
					try {
						let updatedRaw;
						try {
							updatedRaw = await client.request("POST", `connect-links/${encodeURIComponent(link.id)}/revoke`, { body: {} });
						} catch (error) {
							await revokeRefused(error, dialog);
							return;
						}
						// The link just made, when it is this one, no longer works: its card goes too
						// (as on Android), so it can't be shared any more.
						if (state.createdConnectLink?.id === link.id) state.createdConnectLink = null;
						try {
							if (parseOverview) state.connectLinksOverview = parseOverview(updatedRaw);
						} catch {
							await reloadConnectLinks();
						}
						closeIfStillOpen(dialog);
						renderConnectTab(true);
						toast(noun === "link" ? "Connect link revoked." : `${nounTitle} revoked.`);
					} finally {
						setBoundaryDisabled(confirmBtn, !nameMatches(nameInput.value, link.participantName));
						setLocalBusy(false);
					}
				});

				body.append(labeledControl("Type the name", nameInput), statusHint, confirmBtn);
			};

			drawStep();
		});
	}

	/** The card of a link just made: its address, who it may go to, Share, Copy and Done. */
	function createdConnectLinkCard(link, expires, onDone) {
		const createdCard = element("article", "clm-app-card clm-connect-created-card");
		const urlInput = document.createElement("input");
		urlInput.type = "text";
		urlInput.readOnly = true;
		urlInput.value = link.url;
		// A name for screen readers; the heading just above already says it on screen.
		urlInput.setAttribute("aria-label", `Link for ${link.participantName}`);
		createdCard.append(
			element("h3", "clm-assignment-title", `Link for ${link.participantName} is ready`),
			element("p", "", `Send it only to ${link.participantName}. Whoever opens it first connects as them. Works once, until ${expires}.`),
			urlInput
		);
		const linkActions = element("div", "clm-overview-actions");
		if (typeof navigator !== "undefined" && typeof navigator.share === "function") {
			const shareBtn = element("button", "clm-button clm-button--primary", "Share link");
			shareBtn.type = "button";
			shareBtn.addEventListener("click", () => {
				navigator.share({
					title: "Connect Congregation Assistant",
					text: `${link.url}\n\nIt expires in 24 hours.`,
				}).catch(() => {});
			});
			linkActions.append(shareBtn);
		}
		if (typeof navigator !== "undefined" && navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
			const copyBtn = element("button", "clm-button", "Copy link");
			copyBtn.type = "button";
			copyBtn.addEventListener("click", () => {
				navigator.clipboard.writeText(link.url).then(
					() => toast("Connect link copied."),
					() => message("Could not copy the link automatically.", "error", true)
				);
			});
			linkActions.append(copyBtn);
		}
		const doneBtn = element("button", "clm-button", "Done");
		doneBtn.type = "button";
		doneBtn.addEventListener("click", onDone);
		linkActions.append(doneBtn);
		createdCard.append(linkActions);
		return createdCard;
	}

	/**
	 * The card of an iPhone/iPad code just made, as on Android: the web app's address, the code as
	 * XXXX-XXXX-XXXX, how the person connects, who it may go to, and Share or Copy for one message
	 * holding all of it (pasted into the web app's code box, the code is read from it), then Done.
	 */
	function createdWebCodeCard(code, expires, onDone) {
		const shareText = coreFn("webCodeShareText");
		const grouped = coreFn("groupedWebCode");
		const text = shareText ? shareText(code) : "";
		const shownCode = grouped ? grouped(code.code) : code.code;
		const card = element("article", "clm-app-card clm-connect-created-card clm-connect-code-card");
		const addressInput = document.createElement("input");
		addressInput.type = "text";
		addressInput.readOnly = true;
		addressInput.value = code.appUrl;
		// VoiceOver reads the code a character at a time, as it is typed, not as a word. A
		// paragraph may not carry an aria-label, so the spelled-out code is hidden text beside
		// the shown code, which screen readers skip; the "Connection code" line above names it.
		const codeText = element("p", "clm-connect-code");
		const shownCodeText = element("span", "", shownCode);
		shownCodeText.setAttribute("aria-hidden", "true");
		codeText.append(
			shownCodeText,
			element("span", "clm-sr-only", shownCode.split("-").map((group) => [...group].join(" ")).join(", "))
		);
		const steps = document.createElement("ol");
		steps.className = "clm-connect-code-steps";
		for (const step of WEB_CODE_STEPS) steps.append(element("li", "", step));
		card.append(
			element("h3", "clm-assignment-title", `Code for ${code.participantName} is ready`),
			labeledControl("Web app address", addressInput),
			element("p", "clm-help", "Connection code"),
			codeText,
			steps,
			element("p", "clm-help", WEB_CODE_IOS_NOTE),
			element("p", "", `Send it only to ${code.participantName}. Whoever enters it first connects as them. Works once, until ${expires}.`)
		);
		const actions = element("div", "clm-overview-actions");
		if (text && typeof navigator !== "undefined" && typeof navigator.share === "function") {
			const shareBtn = element("button", "clm-button clm-button--primary", "Share");
			shareBtn.type = "button";
			shareBtn.addEventListener("click", () => {
				navigator.share({ title: "Connect Congregation Assistant", text }).catch(() => {});
			});
			actions.append(shareBtn);
		}
		if (text && typeof navigator !== "undefined" && navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
			const copyBtn = element("button", "clm-button", "Copy address and code");
			copyBtn.type = "button";
			copyBtn.addEventListener("click", () => {
				navigator.clipboard.writeText(text).then(
					() => toast("Copied the address and code."),
					() => message("Could not copy the address and code.", "error", true)
				);
			});
			actions.append(copyBtn);
		}
		const doneBtn = element("button", "clm-button", "Done");
		doneBtn.type = "button";
		doneBtn.addEventListener("click", onDone);
		actions.append(doneBtn);
		card.append(actions);
		return card;
	}

	/** Who a connection is for, as on Android: an administrator's by its account, a publisher's by the publisher. */
	function appConnectionPerson(device) {
		const candidates = device.mode === "admin"
			? [device.ownerName, device.participantName, device.deviceName]
			: [device.participantName, device.deviceName];
		// A name with nothing visible in it can't be read, or typed to confirm.
		const nameMatches = coreFn("revokeNameMatches");
		for (const value of candidates) {
			if (typeof value === "string" && value.trim() !== "" && (!nameMatches || nameMatches(value, value))) return value.trim();
		}
		return device.mode === "admin" ? "An administrator" : "A publisher";
	}

	function appConnectionApp(device) {
		return device.platform === "web" ? "web app" : "phone";
	}

	function appConnectionKind(device) {
		return [
			device.mode === "admin" ? "Administrator" : "Publisher",
			device.platform === "web" ? "web app" : "Android app",
			device.deviceName || null,
		].filter(Boolean).join(" · ");
	}

	function appConnectionLinkedTo(device) {
		if (device.mode !== "admin" || !device.ownerName || !device.participantName) return null;
		return device.participantName === device.ownerName ? null : `Linked to ${device.participantName}`;
	}

	function appConnectionStatusLabel(status) {
		if (status === "connected") return "Connected";
		if (status === "inactive") return "Needs attention";
		if (status === "expired") return "Expired";
		return "Disconnected";
	}

	function appConnectionLastUsed(device, formatTime) {
		if (!device.lastSeenAt) return "Not used yet";
		return `Last used ${formatTime?.(device.lastSeenAt) || device.lastSeenAt}`;
	}

	function appConnectionReconnectHow(device) {
		if (device.mode !== "admin" && device.platform !== "web") {
			return "a new connect link or one-time code";
		}
		return "a new one-time code from WordPress";
	}

	function appConnectionsErrorMessage(error) {
		if (isMissingRoute(error)) {
			return "Ask an administrator to update the WordPress plugin to see connected devices here. WordPress lists them on its Mobile App page.";
		}
		if (error?.status === 403) {
			return "WordPress doesn’t let this account manage connected devices.";
		}
		return error instanceof Error && error.message ? error.message : "Connected devices could not be loaded.";
	}

	function appConnectionRevokeErrorMessage(error) {
		if (error?.status === 409 && serverErrorCode(error) === "current_device") {
			return THIS_DEVICE_TEXT;
		}
		if (isMissingRoute(error)) {
			return "Ask an administrator to update the WordPress plugin to disconnect devices here.";
		}
		if (error?.status === 404) {
			return "That device is no longer listed.";
		}
		if (error?.status === 403) {
			return "WordPress doesn’t let this account disconnect that device.";
		}
		return error instanceof Error && error.message ? error.message : "The device could not be disconnected.";
	}

	/**
	 * Reads the connected devices. When that fails the list as shown stays, except after a refusal
	 * or with an older plugin. An answer that comes after the connection ended or was reset is
	 * dropped, as the names in it were cleared then.
	 *
	 * @returns {Promise<unknown>} An ended session or a withdrawn scope, for handleScopeError; otherwise null.
	 */
	async function loadAppConnections() {
		const parseConnections = coreFn("parseAppConnections");
		if (!parseConnections) {
			state.appConnectionsError = "Close this web app completely and open it again to see connected devices here.";
			return null;
		}
		try {
			const devices = parseConnections(await client.request("GET", "devices", { timeoutMs: READ_TIMEOUT_MS }));
			if (!state.mounted) return null;
			state.appConnections = devices;
			state.appConnectionsError = null;
		} catch (error) {
			if (!state.mounted) return null;
			if (isMissingRoute(error) || error?.status === 403) state.appConnections = null;
			state.appConnectionsError = appConnectionsErrorMessage(error);
			if (error?.status === 401 || error?.code === "clm_mobile_scope_forbidden") return error;
		}
		return null;
	}

	function openRevokeDeviceDialog(device) {
		if (!device || device.thisDevice || device.connectionStatus === "revoked") return;
		const formatTime = coreFn("formatWordPressUtcTime");
		const nameMatches = coreFn("revokeNameMatches") || ((a, b) => a.trim().toLowerCase() === b.trim().toLowerCase());
		const parseConnections = coreFn("parseAppConnections");
		const person = appConnectionPerson(device);
		const app = appConnectionApp(device);
		const detail = [appConnectionKind(device), appConnectionLastUsed(device, formatTime)].filter(Boolean).join(". ");
		const reconnectHow = appConnectionReconnectHow(device);
		// The page is drawn again under the dialog or after it: its button there is a new one.
		const focusCard = () => focusDrawnAgain("connect", "clmDisconnectDevice", device.id);
		let step = 1;

		/**
		 * A refused or unanswered disconnect: the list is read again and shows the device as it is
		 * now, as on Android. The dialog stays open, to try again, only while there is still
		 * something to disconnect.
		 */
		async function revokeRefused(error, dialog) {
			if (error?.status === 401 || error?.code === "clm_mobile_scope_forbidden") {
				closeIfStillOpen(dialog);
				await handleScopeError(error);
				return;
			}
			const scopeError = await loadAppConnections();
			if (!state.mounted) return;
			if (scopeError) {
				closeIfStillOpen(dialog);
				await handleScopeError(scopeError);
				return;
			}
			const now = state.appConnections?.devices.find((entry) => entry.id === device.id);
			renderConnectTab(true);
			// The answer was lost, not the change (or somebody else disconnected it meanwhile).
			if (now?.connectionStatus === "revoked") {
				closeIfStillOpen(dialog);
				changeListNote({ tabId: "connect" }, `${person}’s ${app} is disconnected.`, "success");
				return;
			}
			const text = appConnectionRevokeErrorMessage(error);
			if (state.dialog === dialog && now && !now.thisDevice) {
				message(text, "error", true);
				return;
			}
			closeIfStillOpen(dialog);
			changeListNote({ tabId: "connect" }, text, "error");
		}

		openDialog((overlay) => {
			overlay.clmReturnFocus = focusCard;
			const body = element("div", "clm-dialog-stack");
			overlay.append(body);

			const drawStep = () => {
				body.replaceChildren();
				if (step === 1) {
					body.append(
						element("h2", "clm-section-title", `Disconnect ${person}’s ${app}?`),
						...(detail ? [element("p", "clm-help", detail)] : []),
						element("p", "", `${person} is signed out on that ${app} at once. To use Congregation Assistant there again, they will need ${reconnectHow}. WordPress’s Audit Log keeps a record.`)
					);
					const continueBtn = element("button", "clm-button clm-button--primary", "Continue");
					continueBtn.type = "button";
					continueBtn.addEventListener("click", () => {
						step = 2;
						drawStep();
						// Continue, which had the focus, is gone.
						adminFocusSectionHeading(body.querySelector("h2"));
					});
					body.append(continueBtn);
					return;
				}
				body.append(
					element("h2", "clm-section-title", "Are you sure?"),
					...(detail ? [element("p", "clm-help", detail)] : []),
					element("p", "", `This can’t be undone. To disconnect it, type “${person}” below.`)
				);
				const nameInput = document.createElement("input");
				nameInput.type = "text";
				nameInput.maxLength = 250;
				nameInput.autocomplete = "off";
				const waitHint = "Disconnect stays off until the name matches.";
				const statusHint = element("p", "clm-help", waitHint);
				statusHint.setAttribute("role", "status");
				statusHint.setAttribute("aria-live", "polite");
				statusHint.setAttribute("aria-atomic", "true");
				const confirmBtn = element("button", "clm-app-button--danger", "Disconnect");
				confirmBtn.type = "button";
				setBoundaryDisabled(confirmBtn, true);

				let lastMatched = false;
				nameInput.addEventListener("input", () => {
					const matched = nameMatches(nameInput.value, person);
					setBoundaryDisabled(confirmBtn, !matched);
					if (matched !== lastMatched) {
						lastMatched = matched;
						statusHint.textContent = matched ? "That’s the name." : waitHint;
					}
				});

				confirmBtn.addEventListener("click", async () => {
					if (!nameMatches(nameInput.value, person)) return;
					const dialog = state.dialog;
					confirmBtn.disabled = true;
					setLocalBusy(true);
					try {
						let updatedRaw;
						try {
							updatedRaw = await client.request("POST", `devices/${encodeURIComponent(device.id)}/revoke`, { body: {} });
						} catch (error) {
							await revokeRefused(error, dialog);
							return;
						}
						if (!state.mounted) return;
						try {
							state.appConnections = parseConnections(updatedRaw);
							state.appConnectionsError = null;
						} catch {
							await loadAppConnections();
						}
						closeIfStillOpen(dialog);
						renderConnectTab(true);
						changeListNote({ tabId: "connect" }, `Disconnected ${person}’s ${app}. To use it again they need ${reconnectHow}.`, "success");
					} finally {
						setBoundaryDisabled(confirmBtn, !nameMatches(nameInput.value, person));
						setLocalBusy(false);
						focusCard();
					}
				});

				body.append(labeledControl("Type the name", nameInput), statusHint, confirmBtn);
			};

			drawStep();
		});
	}

	function renderDeviceCard(device, formatTime) {
		const card = element("article", "clm-app-card");
		card.dataset.clmDeviceId = device.id;
		const linkedTo = appConnectionLinkedTo(device);
		card.append(
			element("h3", "clm-assignment-title", appConnectionPerson(device)),
			element("p", "clm-help", appConnectionKind(device)),
			...(linkedTo ? [element("p", "clm-help", linkedTo)] : []),
			...(device.pairedByName ? [element("p", "clm-help", `Paired by ${device.pairedByName}`)] : []),
			element("p", "", appConnectionLastUsed(device, formatTime)),
			element("p", "clm-help", appConnectionStatusLabel(device.connectionStatus))
		);
		if (device.thisDevice) {
			card.append(element("p", "clm-help", THIS_DEVICE_TEXT));
		} else if (device.connectionStatus !== "revoked") {
			const disconnectBtn = element("button", "clm-app-button--danger", "Disconnect");
			disconnectBtn.type = "button";
			disconnectBtn.dataset.clmDisconnectDevice = device.id;
			// Every card has this button, so a screen reader hears whose it is.
			disconnectBtn.setAttribute("aria-label", `Disconnect ${appConnectionPerson(device)}’s ${appConnectionApp(device)}`);
			disconnectBtn.addEventListener("click", () => openRevokeDeviceDialog(device));
			card.append(disconnectBtn);
		}
		return card;
	}

	async function renderConnectTab(keepData = false) {
		const formatTime = coreFn("formatWordPressUtcTime");
		const parseOverview = coreFn("parseConnectLinksOverview");
		const showLinks = canManageConnectLinks();
		const draw = () => {
			if (!sectionShown("connect")) return;
			const overview = state.connectLinksOverview;
			const combined = connectCombined(overview);
			const offerCodes = connectOffersCodes(overview);
			content.replaceChildren();

			if (showLinks) {
				const intro = element("section", "clm-app-card");
				if (combined) {
					intro.append(
						element("h3", "clm-assignment-title", offerCodes ? "Send a connect link or code" : "Send a connect link"),
						...(offerCodes
							? [
								element("p", "", "Make a link or a code for one person and send it by WhatsApp, SMS or email."),
								element("p", "", "A link is for an Android phone: when they open it and confirm, the app connects as them."),
								element("p", "", "A code is for an iPhone or iPad: they open the web app’s address and enter the code there. A publisher can also paste a link there."),
							]
							: [element("p", "", "Make a link for one person and send it by WhatsApp, SMS or email. When they open it on their Android phone and confirm, the app connects as them.")]),
						element("p", "clm-help", `An administrator’s ${offerCodes ? "link or code" : "link"} (the Coordinator, the Secretary, the Service Overseer or a Group Overseer who coordinates public talks) is made on an Android administrator phone or on the Mobile App page in WordPress.`),
						element("p", "clm-help", offerCodes ? "Each works once and stops working after 24 hours." : "Each link works once and stops working after 24 hours.")
					);
				} else {
					intro.append(
						element("h3", "clm-assignment-title", "Send a connect link"),
						element("p", "", "Make a link for one person and send it by WhatsApp, SMS or email. When they open it and confirm, the app connects as them."),
						element("p", "clm-help", "Each link works once and stops working after 24 hours.")
					);
				}
				const createBtn = element("button", "clm-button clm-button--primary", combined ? CONNECT_SOMEONE : "Create a link");
				createBtn.type = "button";
				setBoundaryDisabled(createBtn, !overview || overview.people.length === 0);
				createBtn.addEventListener("click", () => {
					if (state.connectLinksOverview) openCreateConnectLinkDialog();
				});
				intro.append(createBtn);
				content.append(intro);

				if (state.createdConnectLink) {
					const created = state.createdConnectLink;
					const expires = formatTime ? formatTime(created.expiresAt) : created.expiresAt;
					const done = () => {
						state.createdConnectLink = null;
						draw();
					};
					content.append(created.clientType === "web"
						? createdWebCodeCard(created, expires, done)
						: createdConnectLinkCard(created, expires, done));
				}

				const links = overview?.links ?? [];
				// Codes are named once the site offers them, or once one is listed.
				const withCodes = offerCodes || links.some((link) => link.clientType === "web");
				content.append(element("h3", "clm-section-title", withCodes ? "Recent links and codes" : "Recent links"));
				if (state.connectLinksError && !overview) {
					content.append(element("p", "clm-app-notice clm-app-notice--error", state.connectLinksError));
				} else if (!overview) {
					content.append(element("p", "clm-empty-state", "Connect links aren’t available yet."));
				} else if (links.length === 0) {
					content.append(element("p", "clm-empty-state", withCodes ? "No links or codes in the last day." : "No links in the last day."));
				} else {
					for (const link of links) {
						const card = element("article", "clm-app-card");
						const statusLine = (() => {
							if (link.status === "waiting") {
								return `Not used yet. Works until ${formatTime ? formatTime(link.expiresAt) : link.expiresAt}.`;
							}
							if (link.status === "used") {
								const when = link.usedAt ? (formatTime ? formatTime(link.usedAt) : link.usedAt) : "already";
								return `Used ${when}. ${link.clientType === "web" ? "The web app is connected." : "The device is connected."}`;
							}
							if (link.status === "revoked") {
								return `Revoked${link.revokedByName ? ` by ${link.revokedByName}` : ""}. It no longer works.`;
							}
							return "Expired without being used.";
						})();
						// What it is ("Connect link", "Connection code", "Administrator Android link (Secretary)"),
						// once the plugin says so.
						const kindLabel = combined || withCodes ? connectLinkKindLabel(link) : null;
						card.append(
							element("h3", "clm-assignment-title", link.participantName),
							...(kindLabel ? [element("p", "clm-help", kindLabel)] : []),
							...(link.groupLabel ? [element("p", "clm-help", link.groupLabel)] : []),
							element("p", "", statusLine),
							...(link.createdByName ? [element("p", "clm-help", `Made by ${link.createdByName}`)] : [])
						);
						if (link.status === "waiting") {
							const revokeBtn = element("button", "clm-app-button--danger", "Revoke");
							revokeBtn.type = "button";
							revokeBtn.addEventListener("click", () => openRevokeConnectLinkDialog(link));
							card.append(revokeBtn);
						}
						content.append(card);
					}
				}
			}

			content.append(
				element("h3", "clm-section-title", "Connected devices"),
				element("p", "clm-help", "Every phone and web app connected as someone your WordPress account looks after. Disconnecting one signs it out at once.")
			);
			if (state.appConnectionsError && !state.appConnections) {
				content.append(element("p", "clm-app-notice clm-app-notice--error", state.appConnectionsError));
				return;
			}
			if (!state.appConnections) {
				content.append(element("p", "clm-empty-state", "Connected devices aren’t available yet."));
				return;
			}
			if (state.appConnectionsError) {
				content.append(element("p", "clm-app-notice clm-app-notice--error", state.appConnectionsError));
			}
			const allDevices = state.appConnections.devices;
			const activeDevices = allDevices.filter((device) => device.connectionStatus === "connected");
			const inactiveDevices = allDevices.filter((device) => device.connectionStatus !== "connected");

			if (activeDevices.length === 0) {
				content.append(element("p", "clm-empty-state", "No connected devices."));
			} else {
				for (const device of activeDevices) {
					content.append(renderDeviceCard(device, formatTime));
				}
			}

			if (inactiveDevices.length > 0) {
				const toggleBtn = element(
					"button",
					"clm-button",
					state.showDisconnectedDevices
						? `Hide disconnected (${inactiveDevices.length})`
						: `Show disconnected (${inactiveDevices.length})`
				);
				toggleBtn.type = "button";
				toggleBtn.dataset.clmDevicesToggle = "disconnected";
				toggleBtn.setAttribute("aria-expanded", String(state.showDisconnectedDevices));
				toggleBtn.addEventListener("click", () => {
					state.showDisconnectedDevices = !state.showDisconnectedDevices;
					draw();
					adminFocusElement(content.querySelector("[data-clm-devices-toggle]"));
				});
				content.append(toggleBtn);

				if (state.showDisconnectedDevices) {
					for (const device of inactiveDevices) {
						content.append(renderDeviceCard(device, formatTime));
					}
				}
			}
		};

		const hasExistingData = (showLinks ? (state.connectLinksOverview !== null || state.connectLinksError !== null) : true)
			&& (state.appConnections !== null || state.appConnectionsError !== null);
		if (keepData && hasExistingData) {
			draw();
			return;
		}
		setLocalBusy(true);
		sectionMessage("connect", showLinks ? "Loading connect links and devices…" : "Loading connected devices…", "info", false, { passive: true });
		try {
			let scopeError = null;

			const loadLinks = async () => {
				if (!showLinks) {
					state.connectLinksError = null;
					return;
				}
				if (!parseOverview) {
					state.connectLinksError = "Connect links are not available yet.";
					return;
				}
				try {
					const raw = await client.request("GET", "connect-links", { timeoutMs: READ_TIMEOUT_MS });
					const overview = parseOverview(raw);
					if (!state.mounted) return;
					state.connectLinksOverview = overview;
					state.connectLinksError = null;
				} catch (error) {
					if (!state.mounted) return;
					if (isScopeError(error)) {
						scopeError = scopeError || error;
						return;
					}
					state.connectLinksOverview = null;
					state.connectLinksError = error instanceof Error && error.message
						? error.message
						: "Connect links could not be loaded.";
				}
			};

			const loadDevices = async () => {
				const refused = await loadAppConnections();
				scopeError = scopeError || refused;
			};

			await Promise.all([loadLinks(), loadDevices()]);
			if (!state.mounted) return;

			if (scopeError) {
				if (sectionShown("connect")) content.replaceChildren();
				await handleScopeError(scopeError);
				return;
			}

			draw();
			renderStatus();
			// Each part shows its own error; the page says them once, in place of "Loading…".
			const errors = [showLinks && state.connectLinksError, state.appConnectionsError].filter(Boolean);
			if (errors.length > 0) {
				sectionMessage("connect", [...new Set(errors)].join(" "), "error", false, { passive: true });
			} else {
				sectionMessage("connect", showLinks ? "Connect links and devices updated." : "Connected devices updated.", "success", false, { passive: true });
			}
		} finally {
			setLocalBusy(false);
		}
	}

	/* ---------------- Delegated ops tabs ------------------------------ */

	// Counts renderOpsTab calls, so a section asked for again meanwhile draws only once.
	let opsRenders = 0;
	// Counts in-place reloads of an ops section, so a stale reload never overwrites a newer one.
	let opsReloads = 0;
	// The shown ops section's registered in-place reload handle, or null.
	let activeOpsReload = null;

	function canReloadOpsTabInPlace(tab) {
		return Boolean(
			tab?.ops
			&& !state.offlineMode
			&& !state.needsOnlineBoot
			&& state.opsLoaded?.tabId === tab.id
			&& activeOpsReload?.tabId === tab.id
			// A section drawn with other permissions is drawn again, not only its list.
			&& activeOpsReload.scopes === state.scopes.join(" ")
			&& (tab.id !== "ops:attendance" || activeOpsReload.attendance === attendanceAccessKind(state.scopes, state.profile))
			&& typeof activeOpsReload.reload === "function"
		);
	}

	async function reloadOpsTabInPlace(tab) {
		const handle = activeOpsReload;
		if (!handle || handle.tabId !== tab.id || typeof handle.reload !== "function") {
			await showTab(tab.id, { trail: state.screenTrail });
			return;
		}
		const expectedRender = handle.render;
		const reloadGen = ++opsReloads;
		setLocalBusy(true);
		handle.beginReload();
		try {
			const reloadResult = await handle.reload({ preserveOnNetworkError: true });
			const reloadFailure = handle.consumeReloadFailure();
			if (expectedRender !== opsRenders || reloadGen !== opsReloads || !sectionShown(tab.id) || ownSectionCovers()) return;
			const sectionFailed = reloadFailure !== null && [...content.querySelectorAll(".clm-ops-error")]
				.some((node) => node instanceof HTMLElement && !node.hidden && node.textContent !== "");
			if (reloadFailure === null && !sectionFailed) {
				state.opsLoaded = { tabId: tab.id, nodes: [...content.childNodes], reload: handle, dirtyGuard: activeDirtyGuard };
				const statusText = typeof reloadResult === "string" && reloadResult.trim() !== ""
					? reloadResult.trim()
					: `${tab.label} updated.`;
				// Said once, without a note: the top bar shows when, as after any other load.
				message(statusText, "success", false, { passive: true });
			} else if (reloadFailure !== null && isNetworkFailure(reloadFailure) && !sectionFailed) {
				state.opsLoaded = { tabId: tab.id, nodes: [...content.childNodes], reload: handle, dirtyGuard: activeDirtyGuard, fromEarlier: true };
				const offlineText = `This device is offline or could not reach WordPress, so ${tab.label} shows what was loaded earlier. Changes need a connection.`;
				// Stays until it is dismissed or a load succeeds.
				message(offlineText, "warning");
			} else if (reloadFailure !== null && isScopeError(reloadFailure)) {
				await handleScopeError(reloadFailure);
			}
			// Otherwise the section's own error line says what went wrong, and its note is by the bottom bar.
			placeNotificationOffer();
		} catch (error) {
			handle.consumeReloadFailure();
			if (expectedRender !== opsRenders || reloadGen !== opsReloads || !sectionShown(tab.id) || ownSectionCovers()) return;
			if (isScopeError(error)) {
				await handleScopeError(error);
			} else {
				const errText = error instanceof Error ? error.message : `${tab.label} could not be updated.`;
				sectionMessage(tab.id, errText, "error", true);
			}
		} finally {
			handle.endReload();
			if (expectedRender === opsRenders && reloadGen === opsReloads) setLocalBusy(false);
		}
	}
	// The shown ops section's dirty guard (registerDirtyGuard), or null.
	let activeDirtyGuard = null;
	let dirtyPromptOpen = false;

	function activeDirtyCount() {
		if (!activeDirtyGuard || typeof activeDirtyGuard.getDirtyCount !== "function") return 0;
		const count = Number(activeDirtyGuard.getDirtyCount());
		return Number.isFinite(count) && count > 0 ? count : 0;
	}

	function clearActiveDirtyGuard() {
		if (activeDirtyGuard && typeof activeDirtyGuard.cleanup === "function") {
			activeDirtyGuard.cleanup();
		}
		activeDirtyGuard = null;
	}

	function activeSaveRunning() {
		return Boolean(activeDirtyGuard?.isSaving?.());
	}

	/** Whether leaving the section shown could lose something: changes, or a save not yet answered. */
	function leavingNeedsQuestion() {
		return activeDirtyCount() > 0 || activeSaveRunning();
	}

	function confirmBeforeLeavingDirtySection() {
		const guard = activeDirtyGuard;
		const count = activeDirtyCount();
		const running = activeSaveRunning();
		if (!guard || (count === 0 && !running)) return Promise.resolve(true);
		if (dirtyPromptOpen) return Promise.resolve(false);
		dirtyPromptOpen = true;
		return new Promise((resolve) => {
			let settled = false;
			let saving = false;
			const finish = (allow) => {
				if (settled) return;
				settled = true;
				dirtyPromptOpen = false;
				resolve(allow);
			};

			const opener = document.activeElement && typeof document.activeElement.focus === "function"
				? document.activeElement
				: null;
			const overlay = element("div", "clm-ops-dialog-overlay");
			const dialog = element("div", "clm-app-card clm-admin-dialog");
			dialog.setAttribute("role", "dialog");
			dialog.setAttribute("aria-modal", "true");
			const counted = count === 1 ? "1 unsaved change" : `${count} unsaved changes`;
			const canSave = typeof guard.save === "function" && (guard.canSave ? guard.canSave() : true);
			const description = element("p", "clm-ops-dialog-sub", running
				? "Your changes are still being saved."
				: canSave
					? `You have ${counted}. Save before leaving?`
					: `You have ${counted}. Leaving loses what you typed.`);
			description.id = "clm-admin-unsaved-description";
			dialog.setAttribute("aria-describedby", description.id);
			dialog.append(element("h3", "clm-ops-dialog-title", "Unsaved changes"), description);

			const actions = element("div", "clm-unsaved-modal-actions");
			const saveBtn = element("button", "clm-ops-primary", running ? "Wait and continue" : "Save and continue");
			saveBtn.type = "button";
			const discardBtn = element("button", "", "Discard changes");
			discardBtn.type = "button";
			const stayBtn = element("button", "", "Stay here");
			stayBtn.type = "button";
			// A save already on its way cannot be discarded, and a send is not offered here.
			if (running || canSave) actions.append(saveBtn);
			if (!running) actions.append(discardBtn);
			actions.append(stayBtn);
			dialog.append(actions);
			overlay.append(dialog);

			const controller = mountAdminAccessibleModal({
				overlay,
				dialog,
				host: document.body,
				opener,
				initialFocus: stayBtn,
				canDismiss: () => !saving,
				restoreFocusOnDismiss: true,
				onDismiss: () => finish(false),
			});
			// The shell takes dialogs down (the privacy notice): that is "stay", or every
			// later tap would be ignored as if this question were still open.
			overlay.addEventListener("clm-ops-dialog-dismiss", () => {
				controller.close({ restoreFocus: false, reason: "dismiss-event" });
				finish(false);
			});

			stayBtn.addEventListener("click", () => {
				if (saving) return;
				controller.close({ restoreFocus: true, reason: "stay" });
				finish(false);
			});

			discardBtn.addEventListener("click", () => {
				if (saving) return;
				if (typeof guard.discard === "function") guard.discard();
				controller.close({ restoreFocus: true, reason: "discard" });
				finish(true);
			});

			saveBtn.addEventListener("click", () => {
				if (saving) return;
				saving = true;
				overlay.dataset.clmSaving = "1";
				saveBtn.disabled = true;
				discardBtn.disabled = true;
				stayBtn.disabled = true;
				saveBtn.textContent = "Saving…";
				Promise.resolve(typeof guard.save === "function" ? guard.save() : false).then((ok) => {
					saving = false;
					delete overlay.dataset.clmSaving;
					if (ok) {
						controller.close({ restoreFocus: true, reason: "save" });
						finish(true);
					} else {
						controller.close({ restoreFocus: true, reason: "save-failed" });
						finish(false);
					}
				}).catch(() => {
					saving = false;
					delete overlay.dataset.clmSaving;
					controller.close({ restoreFocus: true, reason: "save-failed" });
					finish(false);
				});
			});
		});
	}

	async function renderOpsTab(tab) {
		const render = ++opsRenders;
		activeOpsReload = null;
		clearActiveDirtyGuard();
		// This render's own reload handle (see registerReload).
		let ownReload = null;
		let ownDirtyGuard = null;
		const initialPeriod = tab.id === "ops:attendance" ? state.attendancePeriod : null;
		const initialStatusFilter = tab.id === "ops:field-service" ? state.reportsFilter : "";
		setLocalBusy(true);
		const attendance = attendanceAccessKind(state.scopes, state.profile);
		// The section as last loaded, kept for a refresh that cannot reach WordPress, with the
		// reload of its list. Not Attendance drawn for other access: an elder's months do not come
		// back for an attendant.
		const previous = state.opsLoaded?.tabId === tab.id &&
			(tab.id !== "ops:attendance" || state.opsLoaded.reload?.attendance === attendance) &&
			state.opsLoaded.nodes.every((node) => node.parentNode === content)
			? state.opsLoaded
			: null;
		state.opsLoaded = null;
		content.replaceChildren();
		// The first request that fails while the section loads: a section shows its
		// own error, so the page must not then also say it was updated.
		let loadFailure = null;
		let loading = true;
		let inPlaceReloading = false;
		let inPlaceReloadFailure = null;
		// The section is there: kept for a refresh that cannot reach WordPress, and reloaded in place.
		const sectionLoaded = () => {
			state.opsLoaded = { tabId: tab.id, nodes: [...content.childNodes], reload: ownReload, dirtyGuard: ownDirtyGuard };
			activeOpsReload = ownReload;
			// It opened on what the Overview's row named: drawn again, it stays where the person is.
			if (initialPeriod) state.attendancePeriod = { year: initialPeriod.year, month: initialPeriod.month };
			state.reportsFilter = "";
			message(`${tab.label} updated.`, "success", false, { passive: true });
		};
		const showsOwnError = () => [...content.querySelectorAll(".clm-ops-error")]
			.some((node) => node instanceof HTMLElement && !node.hidden && node.textContent !== "");
		// Reads the My report card again, on the section that has one.
		let refreshSelfSummary = () => {};
		try {
			const ops = await import("./admin-ops");
			// The Inbox (an alert) or another section took the page while the module loaded:
			// nothing of this one is drawn over it.
			if (render !== opsRenders || !sectionShown(tab.id)) return;
			if (!ops || typeof ops.renderOpsSection !== "function") {
				throw new Error("The operations section is unavailable in this web app.");
			}
			const container = element("div", "");
			const switcher = (tab.id === "ops:directory" || tab.id === "ops:families" || tab.id === "ops:emergency")
				? renderPeopleSwitcher(tab.id)
				: null;
			if (switcher) {
				// Its section is still loading: a tap now would start a second load over
				// this one. setLocalBusy(false) below turns the buttons back on.
				for (const button of switcher.querySelectorAll("button")) button.disabled = true;
				content.append(switcher);
			}
			if (tab.id === "ops:field-service" && hasScope("assignments:self") && !state.offlineMode) {
				const selfCard = element("section", "clm-app-card clm-self-report-ops-card");
				const selfHeading = element("h3", "clm-section-title", "My report");
				const selfStatus = element("p", "clm-help", "View or submit your monthly field service report.");
				const selfActions = element("div", "clm-storage-actions");
				const openSelfReportBtn = element("button", "clm-button", "Open my report");
				openSelfReportBtn.type = "button";
				openSelfReportBtn.dataset.clmOpsSelfReportOpen = "1";
				const syncSelfSummary = (raw) => {
					const parseReports = newerCoreFunction("parseSelfReportsOverview");
					if (!parseReports || !sectionShown("ops:field-service")) return;
					try {
						const parsed = parseReports(raw);
						const selfPerson = parsed.people.find((p) => p.isSelf) || parsed.people[0];
						const dueEntry = selfPerson?.reports?.find((e) => e.due || e.report) || selfPerson?.reports?.[0];
						if (!selfPerson || !dueEntry) return;
						const label = `${SELF_REPORT_MONTHS[dueEntry.month] || ""} ${dueEntry.year}`;
						if (dueEntry.report) {
							selfStatus.textContent = `${label}: ${selfReportSummaryLine(dueEntry.report)}`;
						} else if (dueEntry.due) {
							selfStatus.textContent = `${label}: Not sent yet.`;
						} else if (dueEntry.dueFrom) {
							selfStatus.textContent = `${label}: Due from ${selfReportDayLabel(dueEntry.dueFrom)}.`;
						}
					} catch {
						// Leave default helper copy if payload could not be summarized.
					}
				};
				openSelfReportBtn.addEventListener("click", () => {
					openAdminSelfReportDialog((updated) => {
						if (updated) syncSelfSummary(updated);
						// Her report is in the list below too: the section shows its month again and
						// keeps what was typed there and not saved. Not the whole section, which would
						// drop both. The answer can come after Close, or once an alert opened the
						// Inbox: the list is reloaded only while it is shown.
						if (activeOpsReload && activeOpsReload.tabId === tab.id && typeof activeOpsReload.reload === "function" && sectionShown(tab.id)) {
							Promise.resolve(activeOpsReload.reload()).catch(() => {});
						}
					});
				});
				// Pioneer hours and the application form open over this section: not while its list
				// still loads (the buttons come after setLocalBusy turned the others off), or the
				// load would finish over them. The finally below turns them on.
				const ownButtons = ownSectionButtons();
				for (const button of ownButtons) button.disabled = true;
				selfActions.append(openSelfReportBtn, ...ownButtons);
				selfCard.append(selfHeading, selfStatus, selfActions);
				content.append(selfCard);
				refreshSelfSummary = () => client.request("GET", "reports").then(syncSelfSummary).catch(() => {});
				refreshSelfSummary();
			}
			content.append(container);
			await ops.renderOpsSection(tab.ops, container, {
				scopes: [...state.scopes],
				profile: state.profile,
				currentProfile: () => state.profile,
				topbarRefresh: true,
				...(initialPeriod ? { initialPeriod } : {}),
				...(initialStatusFilter ? { initialStatusFilter } : {}),
				request: (method, path, options) => client.request(method, path, options || {}).catch((error) => {
					if (loading && loadFailure === null) loadFailure = error;
					if (inPlaceReloading && inPlaceReloadFailure === null) inPlaceReloadFailure = error;
					throw error;
				}).finally(() => {
					// Also when the section was left while this was saved, or no answer came: it may have been.
					if (method !== "GET" && state.mounted) readAgainAfterChange(CHANGED_IN[tab.id]);
				}),
				requestPdf: (path, options) => client.requestPdf(path, options || {}),
				drafts: talkDrafts(),
				...(tab.ops === "talk-details" ? { chooseConductor: (weekend) => startConductorSwap(weekend) } : {}),
				helpers: {
					element,
					showMessage: message,
					withdrawMessage: withdrawToast,
					mountAccessibleModal: mountAdminAccessibleModal,
					createValidationState: (alertEl) => createDialogValidationState(alertEl, "clm-ops-dialog-alert"),
					deliverPdf,
					createPdfShareController: createAdminPdfShareController,
					formatWordPressUtcTime: newerCoreFunction("formatWordPressUtcTime"),
					// The section's own Try again worked: from now on it is a loaded section like any other.
					sectionRetried: () => {
						if (loading || render !== opsRenders || !sectionShown(tab.id) || ownSectionCovers() || showsOwnError()) return;
						sectionLoaded();
					},
					// From one section to another (Families and Emergency), as the People switcher does.
					openSection: (name) => {
						if (state.tabs.some((item) => item.id === `ops:${name}`)) showTab(`ops:${name}`, { focusTitle: true }).catch(() => {});
					},
				},
				registerReload: (reload) => {
					if (typeof reload !== "function") return;
					const handle = {
						tabId: tab.id,
						render,
						scopes: state.scopes.join(" "),
						attendance,
						reload: (...args) => {
							if (handle.render !== opsRenders || !sectionShown(tab.id)) return Promise.resolve();
							return reload(...args);
						},
						beginReload: () => {
							inPlaceReloading = true;
							inPlaceReloadFailure = null;
							refreshSelfSummary();
						},
						endReload: () => {
							inPlaceReloading = false;
						},
						consumeReloadFailure: () => {
							const failure = inPlaceReloadFailure;
							inPlaceReloadFailure = null;
							return failure;
						},
					};
					ownReload = handle;
					if (render === opsRenders) activeOpsReload = handle;
				},
				registerDirtyGuard: (guard) => {
					ownDirtyGuard = guard;
					if (render === opsRenders) activeDirtyGuard = guard;
				},
			});
			loading = false;
			// Taken down, the Inbox opened, the section drawn again (a later render has the last
			// word) or Pioneer hours or the application form opened over it while it loaded:
			// nothing is drawn or kept.
			if (render !== opsRenders || !sectionShown(tab.id) || ownSectionCovers()) return;
			// A section that could not load says so in its own error line; one that
			// only missed an optional read loaded and is shown as it is.
			const sectionFailed = loadFailure !== null && showsOwnError();
			if (!sectionFailed) {
				sectionLoaded();
			} else if (previous && isNetworkFailure(loadFailure)) {
				// Offline: what was on screen stays, as the Overview and Schedule keep theirs, and
				// a report sent from its My report card reloads that list, not the one just failed.
				content.replaceChildren(...previous.nodes);
				if (previous.reload) previous.reload.render = render;
				activeOpsReload = previous.reload ?? null;
				activeDirtyGuard = previous.dirtyGuard ?? null;
				activeDirtyGuard?.sync?.();
				// Kept from earlier: the notifications card does not go over it.
				state.opsLoaded = { tabId: tab.id, nodes: previous.nodes, reload: previous.reload ?? null, dirtyGuard: previous.dirtyGuard ?? null, fromEarlier: true };
				message(`This device is offline or could not reach WordPress, so ${tab.label} shows what was loaded earlier. Changes need a connection.`, "warning");
			} else {
				// Initial load failed: clear activeOpsReload so the next topbar refresh remounts cleanly.
				// The section's own error line says what went wrong, and its note is by the bottom bar.
				activeOpsReload = null;
			}
		} catch (error) {
			// Pioneer hours or the application form opened over it meanwhile keeps the page and its words.
			const covered = ownSectionCovers();
			if (render === opsRenders) activeOpsReload = null;
			if (sectionShown(tab.id) && !covered) content.replaceChildren();
			if (isScopeError(error)) await handleScopeError(error);
			else if (!covered) sectionMessage(tab.id, error instanceof Error ? error.message : "This section could not be loaded.", "error", true);
		} finally {
			// A later render that took over turns the buttons back on when it is done.
			if (render === opsRenders) setLocalBusy(false);
		}
	}

	/* ---------------- Mount ------------------------------------------- */

	/**
	 * Shared startup and offline-recovery sync coordinator: pipelines GET me,
	 * GET territory-servant, and (when Overview will render for a linked publisher)
	 * GET assignments within the 4-request edge concurrency budget, while resolving
	 * GET me and any pending privacy notice first and discarding pre-notice reads.
	 */
	async function runStartupSync({
		includeAssignments = false,
		onOfflineFallback = null,
		onAuthError = null,
	} = {}) {
		const read = (route, options = {}) => {
			const sent = client.request("GET", route, { ...options, timeoutMs: READ_TIMEOUT_MS });
			// Taken up below, or never: a failure nobody waits for is not an error of its own.
			sent.catch(() => {});
			return sent;
		};
		const sentProfile = read("me");
		let sentServant = read("territory-servant");
		let sentAssignments = includeAssignments
			? read("assignments", { query: assignmentsQuery() })
			: null;

		try {
			if (await syncScopesWithServer(sentProfile)) {
				// Read before the privacy notice was: asked for again now.
				sentServant = null;
				sentAssignments = null;
			}
			state.offlineMode = false;
		} catch (error) {
			// Disconnected from the privacy notice: nothing is left to start or recover.
			if (error?.disconnectedHere === true) {
				return { status: "disconnected", servantAttempted: false, sentAssignments: null };
			}
			if (offline && offline.shouldFallbackToOffline(error)) {
				if (typeof onOfflineFallback === "function") await onOfflineFallback(error);
				return { status: "offline", servantAttempted: false, sentAssignments };
			}
			if (error?.status === 401 || error?.status === 403) {
				if (typeof onAuthError === "function") await onAuthError(error);
			}
			throw error;
		}
		state.opsSections = opsSectionsForScopes(state.scopes, state.profile);
		await loadServantState(sentServant);
		// One of the reads sent together found the connection gone: the sections are down.
		if (state.connectionEnded) {
			return { status: "ended", servantAttempted: true, sentAssignments: null };
		}
		return {
			status: "online",
			servantAttempted: true,
			sentAssignments: hasScope("assignments:self") ? sentAssignments : null,
		};
	}

	async function boot() {
		const session = getSession();
		validateAdminSession(session, deviceId);
		setLocalBusy(true);
		try {
			const sync = await runStartupSync({
				includeAssignments: session.scopes.includes("assignments:self"),
				onOfflineFallback: async () => {
					const cachedMe = await offline.loadSnapshot("participant").catch(() => null);
					if (cachedMe && cachedMe.raw && typeof cachedMe.raw === "object") {
						try {
							const restored = validateAdminProfile(cachedMe.raw, deviceId, session.scopes);
							state.profile = restored;
							state.scopes = [...restored.scopes];
						} catch {
							state.scopes = [...(session.scopes || [])];
						}
					} else {
						state.scopes = [...(session.scopes || [])];
					}
					state.offlineMode = true;
					state.needsOnlineBoot = true;
				},
				onAuthError: async () => {
					await offline?.clearAll().catch(() => {});
				},
			});
			if (sync.status === "disconnected" || sync.status === "ended") return;
			const bootedOffline = sync.status === "offline";
			if (bootedOffline) {
				state.opsSections = [];
				const cachedMaps = offline ? await offline.listMaps().catch(() => []) : [];
				// Remembered: every later computeTabs keeps Territory for them until a Refresh reaches
				// WordPress and it says whether this device's person is a territory servant.
				state.offlineHasMaps = cachedMaps.length > 0;
			}
			state.publisherRequests = !bootedOffline && canShowPublisherRequests(state.scopes);
			computeTabs();
			if (!bootedOffline && offline) {
				// Overlap IndexedDB pruning for revoked scopes with permitted reads once revoked tabs are hidden.
				// While the territory servant answer is unknown the downloaded maps are kept.
				offline.pruneForScopes(state.scopes, servantMode() || state.servantUnknown).catch(() => {});
			}
			if (state.tabs.length === 0) {
				setConnectedShell(true);
				panel.hidden = false;
				renderNav();
				content.replaceChildren(element("p", "clm-empty-state", "No administrator sections are available for this device."));
				message("This device has no administrator sections. Ask an administrator to review its responsibilities.", "error", true);
				return;
			}
			state.activeTab = state.tabs[0].id;
			setConnectedShell(true);
			panel.hidden = false;
			renderNav();
			if (!bootedOffline) markUpdated();
			focusTitleAfterNotice();
			message(
				bootedOffline
					? "Offline — showing saved sections. Refresh when you are connected again to load the rest."
					: `Administrator sections ready. ${appVersion ? `App version ${appVersion}.` : ""}`,
				// Offline, the note stays until it is dismissed or a load succeeds.
				bootedOffline ? "warning" : "info",
				false,
				{ passive: !bootedOffline }
			);
			await loadOverviewMarks();
			const bootAlert = alertKindFromHash();
			await showTab(state.activeTab, {
				sentAssignments: state.activeTab === "overview" ? sync.sentAssignments : null,
				overviewConcurrency: bootAlert ? 1 : 2,
			});
			if (!bootedOffline) offerNotifications();
			loadAdminInbox({ quiet: true }).catch(() => {});
			// Opened by a tap on an alert: its screen.
			await openFromAlert(bootAlert, { readAgain: false });
			clearAlertHash();
		} catch (error) {
			if (isScopeError(error)) await handleScopeError(error);
			else message(error instanceof Error ? error.message : "The administrator shell could not start.", "error", true);
			throw error;
		} finally {
			setLocalBusy(false);
		}
	}

	/** Refresh, or Try again on the Overview, after a start without a connection: the rest of the sections first. */
	async function connectAfterOfflineStart() {
		let recovery;
		try {
			recovery = await recoverFromOfflineBoot();
		} catch (error) {
			// Disconnected from the privacy notice: the page has said so.
			if (error?.disconnectedHere === true) return;
			message(error instanceof Error ? error.message : "The sections could not be loaded.", "error", true);
			return;
		}
		if (recovery.disconnected || !state.mounted || state.connectionEnded) return;
		// The button in the Overview's header says that it is trying until the page has its answers.
		const overview = sectionShown("overview") && !ownSectionCovers();
		let shown = null;
		if (overview) {
			shown = showTab("overview", {
				sentAssignments: recovery.sentAssignments,
				servant: !recovery.servantAttempted,
				overviewConcurrency: 2,
			}).catch((error) => message(error.message, "error", true));
		} else {
			refreshActiveSection({ skipServantRetry: recovery.servantAttempted, skipInbox: true });
		}
		// Connected at last: offered now, as on a start with a connection.
		if (state.mounted && !state.needsOnlineBoot && state.tabs.length > 0) offerNotifications();
		await shown;
		// The bell's number, dispatched once per recovery turn (and guarded by freshness).
		if (state.mounted && !state.needsOnlineBoot) {
			loadAdminInbox({ quiet: true, maxAgeMs: INBOX_FRESH_MS }).catch(() => {});
		}
		if (overview) await overviewLoad?.catch(() => {});
	}

	/**
	 * After a start without a connection, load what a normal start loads: this
	 * device's current responsibilities, the other sections and the territory
	 * servant tools. Does nothing while WordPress still cannot be reached; a
	 * refusal is thrown.
	 */
	async function recoverFromOfflineBoot() {
		if (!state.needsOnlineBoot) {
			return { recovered: false, disconnected: false, servantAttempted: false, sentAssignments: null };
		}
		setLocalBusy(true);
		try {
			const includeAssignments = sectionShown("overview") && !ownSectionCovers() && hasScope("assignments:self");
			const sync = await runStartupSync({
				includeAssignments,
				onAuthError: async () => {
					await offline?.clearAll().catch(() => {});
					clearSensitiveState();
					// Still this phone: what it marked before stays marked.
					await loadOverviewMarks();
					content.replaceChildren();
				},
			});
			if (sync.status === "disconnected") {
				return { recovered: false, disconnected: true, servantAttempted: false, sentAssignments: null };
			}
			if (sync.status === "offline") {
				return { recovered: false, disconnected: false, servantAttempted: false, sentAssignments: sync.sentAssignments };
			}
			if (sync.status === "ended") {
				return { recovered: false, disconnected: false, servantAttempted: true, sentAssignments: null };
			}
			state.needsOnlineBoot = false;
			state.offlineMode = false;
			// WordPress's answer about the territory servant decides Territory from now on. With
			// none (the request failed), the downloaded maps keep it until a Refresh gets one.
			if (!state.servantUnknown) state.offlineHasMaps = false;
			state.publisherRequests = canShowPublisherRequests(state.scopes);
			computeTabs();
			if (!state.tabs.some((tab) => tab.id === state.activeTab)) {
				state.activeTab = state.tabs.length > 0 ? state.tabs[0].id : null;
				state.moreOpen = false;
			}
			renderNav();
			if (offline) {
				// Overlap IndexedDB pruning for revoked scopes with permitted reads once revoked tabs are hidden.
				offline.pruneForScopes(state.scopes, servantMode() || state.servantUnknown).catch(() => {});
			}
			if (state.tabs.length === 0) {
				content.replaceChildren(element("p", "clm-empty-state", "No administrator sections are available for this device."));
				message("This device has no administrator sections. Ask an administrator to review its responsibilities.", "error", true);
			}
			return {
				recovered: true,
				disconnected: false,
				servantAttempted: sync.servantAttempted,
				sentAssignments: sync.sentAssignments,
			};
		} finally {
			setLocalBusy(false);
		}
	}

	/** True when it asked first about changes not saved: the section is read after the answer. */
	function refreshActiveSection({ skipServantRetry = false, skipInbox = false } = {}) {
		if (state.inboxOpen) {
			setLocalBusy(true);
			loadAdminInbox()
				.then(() => message("Inbox updated.", "success"))
				.catch((error) => message(error instanceof Error ? error.message : "Could not refresh inbox.", "error", true))
				.finally(() => setLocalBusy(false));
			return false;
		}
		// The two pages that say what waits: the bell's number is read again with the rest.
		if (!skipInbox && (state.moreOpen || state.activeTab === "overview")) loadAdminInbox({ quiet: true }).catch(() => {});
		if (state.moreOpen) {
			drawMore();
			const pioneerDispatched = newerCoreFunction("pioneerMonthText") !== null && ownSectionNames().includes("pioneer-hours");
			const inboxDispatched = state.scopes.includes("assignments:self");
			readPioneerMonth().catch(() => {});
			const said = messagesSaid;
			const own = ownWeekMissing() ? ["ownWeek"] : (canBookPublicWitnessing() ? ["ownShifts"] : []);
			const concurrency = inboxDispatched && pioneerDispatched ? 2 : 3;
			const moreFeeds = [...own, "schedule", "numbers", "hall", ...(skipServantRetry ? [] : ["servant"])];
			loadOverviewNumbers(moreFeeds, { concurrency }).then((finished) => {
				if (!finished || !state.moreOpen || state.inboxOpen || said !== messagesSaid) return;
				if (moreIsComplete()) message("More updated.", "success", false, { passive: true });
				else message("Some of More could not be loaded.", "warning");
			}).catch(() => {});
			return false;
		}
		// Pioneer hours or the application form, open over a section: it is read again in place.
		if (state.ownSection && state.ownSection.tabId === state.activeTab && content.querySelector("[data-clm-own-section-open]")) {
			openOwnSection(state.ownSection.name, { fromMore: state.ownSection.fromMore });
			return false;
		}
		const tab = state.activeTab ? state.tabs.find((entry) => entry.id === state.activeTab) : null;
		if (tab) {
			const attendanceBefore = attendanceAccessKind(state.scopes, state.profile);
			// asked: the unsaved-changes question was put, and answered with Save or Discard.
			const runRefresh = (asked) => {
				if (!state.mounted) return;
				if (tab.id === "overview") {
					// It says how many map card requests wait, so it asks for them too, with the rest it is drawn from.
					showTab(tab.id, { servant: !skipServantRetry }).catch((error) => message(error.message, "error", true));
					return;
				}
				// After a failed GET territory-servant, ask again (Territory asks itself).
				const retry = (skipServantRetry || state.activeTab === "territory") ? Promise.resolve() : retryServantState();
				if (canReloadOpsTabInPlace(tab)) {
					retry
						.catch(() => {})
						.then(() => {
							if (!sectionShown(tab.id) || ownSectionCovers()) return;
							if (canReloadOpsTabInPlace(tab)) return reloadOpsTabInPlace(tab);
							// Drawn again after all: that asks about changes nobody was asked about yet.
							return showTab(tab.id, { trail: state.screenTrail, skipDirtyGuard: asked });
						})
						.catch((error) => message(error instanceof Error ? error.message : "This section could not be refreshed.", "error", true));
					return;
				}
				// The way back stays as it was: the screen trail is kept across refresh.
				retry
					.catch(() => {})
					.then(async () => {
						// Left meanwhile, or something was opened over it: that stays, and so does what is typed there.
						if (!sectionShown(tab.id) || ownSectionCovers() || document.querySelector(".clm-ops-dialog-overlay") !== null) return;
						await showTab(tab.id, { trail: state.screenTrail, skipDirtyGuard: asked });
						// GET me answered while the question was open, and left the page to its answer.
						if (asked && tab.id === "ops:attendance" && attendanceAccessKind(state.scopes, state.profile) !== attendanceBefore) {
							message(SECTIONS_CHANGED_MESSAGE, "info");
						}
					})
					.catch((error) => message(error.message, "error", true));
			};
			// A reload in place that puts what was typed back (Field service) needs no question;
			// one that would read over it (Attendance's Record view) asks first, as drawing the
			// whole section again does.
			const keepsChanges = canReloadOpsTabInPlace(tab) && activeDirtyGuard?.reloadKeepsChanges?.() === true;
			if (leavingNeedsQuestion() && !keepsChanges) {
				confirmBeforeLeavingDirtySection().then((ok) => {
					if (ok) runRefresh(true);
				});
				return true;
			}
			runRefresh(false);
		}
		return false;
	}

	// Each listener below belongs to this shell only: after the connection ends and
	// the person pairs again, the next shell adds its own to the same buttons.
	function canShowPublisherRequests(scopes) {
		const list = Array.isArray(scopes) ? scopes : [];
		return list.includes("schedule:read") && (
			list.includes("schedule:swap")
			|| list.includes("service-schedule:swap")
			|| list.includes("support-roster:swap")
			|| list.includes("public-talks:swap")
		);
	}

	if (backButton instanceof HTMLButtonElement) {
		backButton.addEventListener("click", () => {
			if (!state.mounted) return;
			if (state.inboxOpen) {
				if (state.inboxFromMore) {
					renderMoreTab();
					return;
				}
				showTab(state.activeTab || state.tabs[0]?.id, { trail: state.screenTrail }).catch(() => {});
				return;
			}
			if (!state.moreOpen && state.ownSection?.fromMore) {
				renderMoreTab();
				return;
			}
			const openerStep = !state.moreOpen ? screenTrailOpenerStep(state.screenTrail, state.activeTab, state.tabs) : null;
			if (openerStep) {
				const nextTrail = popScreenTrail(state.screenTrail);
				showTab(openerStep.from, {
					trail: nextTrail,
					returnOverviewControl: openerStep.from === "overview" ? openerStep.controlKey : null,
					focusTitle: openerStep.from !== "overview" || !openerStep.controlKey,
				}).catch(() => {});
				return;
			}
			renderMoreTab();
		});
	}
	if (inboxButton instanceof HTMLButtonElement) {
		inboxButton.addEventListener("click", () => {
			if (!state.mounted) return;
			openInboxView().catch((error) => message(error instanceof Error ? error.message : "Could not open inbox.", "error", true));
		});
	}
	const onHashChange = () => {
		if (!state.mounted || state.privacyNoticeStep) return;
		const kind = alertKindFromHash();
		if (kind === null) return;
		const opened = openFromAlert(kind).catch(() => {});
		clearAlertHash();
		return opened;
	};
	const onSwMessage = (event) => {
		const type = event?.data?.type;
		if (state.mounted && !state.privacyNoticeStep && typeof type === "string" && Object.hasOwn(ALERT_KINDS_BY_MESSAGE, type)) {
			openFromAlert(ALERT_KINDS_BY_MESSAGE[type]).catch(() => {});
		}
	};
	if (typeof window !== "undefined" && typeof window.addEventListener === "function") {
		window.addEventListener("hashchange", onHashChange);
	}
	if (typeof navigator !== "undefined" && navigator.serviceWorker && typeof navigator.serviceWorker.addEventListener === "function") {
		navigator.serviceWorker.addEventListener("message", onSwMessage);
	}
	// unmountSections (disconnect, or the connection ended) takes these away again.
	state.detachInbox = () => {
		if (typeof window !== "undefined" && typeof window.removeEventListener === "function") {
			window.removeEventListener("hashchange", onHashChange);
		}
		if (typeof navigator !== "undefined" && navigator.serviceWorker && typeof navigator.serviceWorker.removeEventListener === "function") {
			navigator.serviceWorker.removeEventListener("message", onSwMessage);
		}
	};
	if (refreshButton instanceof HTMLButtonElement) {
		refreshButton.addEventListener("click", () => {
			// Taken down (disconnected, or the connection ended): nothing is left to load.
			if (!state.mounted) return;
			if (!state.needsOnlineBoot) {
				const asked = refreshActiveSection();
				readProfileOnRefresh({ asked }).catch(() => {});
				return;
			}
			connectAfterOfflineStart();
		});
	}
	if (disconnectButton instanceof HTMLButtonElement) {
		disconnectButton.addEventListener("click", () => {
			if (!state.mounted || typeof disconnect !== "function") return;
			setLocalBusy(true);
			disconnect().then(
				(gone) => {
					// Cancelled, or it failed with the connection still saved: stay as we are.
					if (gone === false) return;
					unmountSections();
				},
				(error) => message(error instanceof Error ? error.message : "Disconnect failed.", "error", true)
			).finally(() => setLocalBusy(false));
		});
	}

	panel.addEventListener("clm-admin-unmount", unmountSections, { once: true });
	// Back from the Settings app, perhaps with notifications allowed now.
	document.addEventListener("visibilitychange", onVisibilityForNotificationOffer);

	try {
		await boot();
	} catch (error) {
		// Its buttons would otherwise still answer once this page has a new connection. A
		// connection that ended has taken the sections down already.
		if (state.mounted) unmountSections();
		throw error;
	}
	return {
		showTab,
		refreshActiveTab: () => (state.activeTab ? showTab(state.activeTab) : Promise.resolve()),
		unmount: () => panel.dispatchEvent(new CustomEvent("clm-admin-unmount")),
		getScopes: () => [...state.scopes],
	};
}
