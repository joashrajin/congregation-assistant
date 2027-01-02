// Versioned because native module imports do not inherit the loader's cache-busting query.
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const HEX_REVISION_PATTERN = /^[0-9a-f]{64}$/;
const ID_PATTERN = /^[A-Za-z0-9:_-]{1,256}$/;
const DEVICE_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
// Support-role IDs are operator-defined and mixed case by contract:
// Support_Roles::stored_id() allows /\A[a-z][A-Za-z0-9]{0,39}\z/ and the shipped
// defaults are camelCase (hallAttendant, rovingMicLeft, soundControl1). Meeting,
// service, and public-talk roles add snake_case. Accept the full server contract.
const ROLE_PATTERN = /^[A-Za-z][A-Za-z0-9_-]{0,63}$/;
const CREDENTIAL_PATTERN = /^[A-Za-z0-9_-]{43}$/;
const CREDENTIAL_TIME_PATTERN = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/;
const RFC3339_PATTERN = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d+)?(Z|[+-](\d{2}):(\d{2}))$/;
// Assignment labels are rendered as single lines. Reject every C0/C1 control,
// Unicode line separator, and bidirectional formatting control while retaining
// ordinary international text (including naturally right-to-left scripts).
const CONTROL_PATTERN = /[\u0000-\u001f\u007f-\u009f\u061c\u200e\u200f\u2028-\u202e\u2066-\u2069]/;
// People paste invisible characters without seeing them: WhatsApp and
// right-to-left keyboards add direction marks, and some editors add line
// separators or control characters. The server removes them from new text
// (Input::without_invisible_marks); responses are cleaned too, so one name
// stored before that, or by another route, cannot fail CONTROL_PATTERN and
// take a whole screen down. Tab, line feed and carriage return stay for the
// field checks, so single-line fields still refuse them.
const INVISIBLE_MARK_PATTERN = /[\u0000-\u0008\u000e-\u001f\u007f-\u009f\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069\ufeff]/g;
const SEPARATOR_MARK_PATTERN = /[\u000b\u000c\u2028\u2029]/g;
const OVERVIEW_TYPES = new Set(["meeting_part", "support", "service", "public_talk"]);
const OVERVIEW_STATUSES = new Set(["active", "cancelled", "needs_review"]);
const OVERVIEW_BUCKETS = new Set(["past", "today", "thisWeek", "upcoming"]);
const DEFINITIVE_PAIRING_REJECTIONS = new Set([
	"400:clm_invalid_request",
	"401:clm_invalid_pairing",
	"403:clm_https_required",
	"409:clm_device_already_paired",
	"409:clm_pairing_target_inactive",
	"413:clm_too_large",
	"415:clm_unsupported_media_type",
	"426:clm_mobile_client_update_required",
	"429:clm_rate_limited",
]);
// Administrator scope contract mirrored from Mobile::admin_scope_contract_is_valid().
// The allow-list order is canonical: validation compares scope lists exactly, so
// issuance and validation must agree on it.
const ADMIN_SCOPE_ALLOW_LIST = [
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
	"attendance:read",
	"attendance:write",
	"territories:cards:read",
	"territories:request",
	"territories:complete",
	"territories:manage",
	"participants:read",
	"participants:write",
	"emergency:read",
];
// Exact scope set for a territory-authority Group Overseer device, mirrored from
// Mobile::GROUP_OVERSEER_DEVICE_SCOPES. This is the only administrator set that
// does not start with schedule:read.
const ADMIN_TERRITORY_ONLY_SCOPES = [
	"session:self",
	"territories:cards:read",
	"territories:request",
	"territories:complete",
	"field-service:read",
	"field-service:write",
];
const ADMIN_SCOPE_PAIRS = [
	["schedule:candidates", "schedule:swap"],
	["service-schedule:candidates", "service-schedule:swap"],
	["public-talks:candidates", "public-talks:swap"],
	["support-roster:candidates", "support-roster:swap"],
	["attendance:read", "attendance:write"],
];
// Plugin-owned role slugs mirrored from Capabilities::plugin_roles(). The
// WordPress core "administrator" recovery flag travels separately as
// isAdministrator and is never accepted here.
const ADMIN_ROLE_SLUGS = new Set([
	"clm_coordinator",
	"clm_service_overseer",
	"clm_secretary",
	"clm_group_overseer",
]);
const ADMIN_PARTICIPANT_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;

export function participantPairRequestBody(pairingCode, publicKey, appVersion) {
	return Object.freeze({
		pairingCode,
		pairingVersion: 2,
		mode: "participant",
		publicKey,
		deviceName: "Participant web app",
		platform: "web",
		appVersion: String(appVersion || "unknown").slice(0, 40),
	});
}

/**
 * A dispatched pairing can be settled locally only when WordPress identifies
 * an exact pre-consumption or transaction-rollback response. A bare status is
 * not enough because a proxy can synthesize an unrelated 4xx response.
 */
export function isDefinitivePairingRejection(status, code) {
	return (
		Number.isInteger(status) &&
		typeof code === "string" &&
		DEFINITIVE_PAIRING_REJECTIONS.has(`${status}:${code}`)
	);
}

export function participantWebErrorMessage(status, serverMessage = "") {
	if (status === 426) {
		return "This web app is out of date. Close it completely and reopen it, or refresh this page, then try again.";
	}
	if (status >= 500) {
		return "The congregation server could not complete the request. Try again.";
	}
	return typeof serverMessage === "string" && serverMessage
		? serverMessage
		: "The secure request could not be completed.";
}

export function encodeBase64url(bytes) {
	const source = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
	let binary = "";
	for (let offset = 0; offset < source.length; offset += 0x8000) {
		binary += String.fromCharCode(...source.subarray(offset, offset + 0x8000));
	}
	return btoa(binary).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
}

export function encodeBase64(bytes) {
	const source = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
	let binary = "";
	for (let offset = 0; offset < source.length; offset += 0x8000) {
		binary += String.fromCharCode(...source.subarray(offset, offset + 0x8000));
	}
	return btoa(binary);
}

export function decodeBase64url(value) {
	if (typeof value !== "string" || !/^[A-Za-z0-9_-]+$/.test(value)) {
		throw new Error("Invalid base64url value.");
	}
	const padded = value.replace(/-/g, "+").replace(/_/g, "/").padEnd(Math.ceil(value.length / 4) * 4, "=");
	const binary = atob(padded);
	return Uint8Array.from(binary, (character) => character.charCodeAt(0));
}

function unsignedDerInteger(raw) {
	let offset = 0;
	while (offset < raw.length - 1 && raw[offset] === 0) offset += 1;
	const value = raw.subarray(offset);
	if ((value[0] & 0x80) === 0) return value;
	const prefixed = new Uint8Array(value.length + 1);
	prefixed.set(value, 1);
	return prefixed;
}

export function rawP256SignatureToDer(signature) {
	const raw = signature instanceof Uint8Array ? signature : new Uint8Array(signature);
	if (raw.length !== 64) throw new Error("A WebCrypto P-256 signature must contain 64 bytes.");
	const r = unsignedDerInteger(raw.subarray(0, 32));
	const s = unsignedDerInteger(raw.subarray(32));
	const sequenceLength = 2 + r.length + 2 + s.length;
	const der = new Uint8Array(sequenceLength + 2);
	der[0] = 0x30;
	der[1] = sequenceLength;
	der[2] = 0x02;
	der[3] = r.length;
	der.set(r, 4);
	const sOffset = 4 + r.length;
	der[sOffset] = 0x02;
	der[sOffset + 1] = s.length;
	der.set(s, sOffset + 2);
	return der;
}

export function canonicalJson(value) {
	if (value === null || typeof value === "boolean" || typeof value === "string") {
		return JSON.stringify(value);
	}
	if (typeof value === "number" && Number.isFinite(value)) return JSON.stringify(value);
	if (Array.isArray(value)) return `[${value.map((item) => canonicalJson(item)).join(",")}]`;
	if (typeof value === "object" && value !== null) {
		const object = value;
		return `{${Object.keys(object)
			.sort()
			.map((key) => `${JSON.stringify(key)}:${canonicalJson(object[key])}`)
			.join(",")}}`;
	}
	throw new Error("Unsupported canonical JSON value.");
}

/**
 * A copy of a decoded JSON response with the invisible characters people paste
 * removed from every string (see INVISIBLE_MARK_PATTERN). Separators become a
 * space so the words on either side stay apart. Identifiers, credentials and
 * dates never contain these characters, so they pass through unchanged.
 */
export function withoutInvisibleMarks(value) {
	if (typeof value === "string") {
		return value.replace(SEPARATOR_MARK_PATTERN, " ").replace(INVISIBLE_MARK_PATTERN, "");
	}
	if (Array.isArray(value)) return value.map((item) => withoutInvisibleMarks(item));
	if (value === null || typeof value !== "object") return value;
	const copy = {};
	for (const [key, item] of Object.entries(value)) {
		// defineProperty keeps a JSON "__proto__" key as plain data.
		Object.defineProperty(copy, key, {
			value: withoutInvisibleMarks(item),
			enumerable: true,
			writable: true,
			configurable: true,
		});
	}
	return copy;
}

export function bytesToHex(bytes) {
	const source = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
	return Array.from(source, (byte) => byte.toString(16).padStart(2, "0")).join("");
}

export function ownsRefreshJournal(record, expectedVersion, owner, deviceId) {
	return Boolean(
		record &&
		typeof record === "object" &&
		!Array.isArray(record) &&
		record.state === "connected" &&
		record.sessionVersion === expectedVersion &&
		record.refreshOwner === owner &&
		record.deviceId === deviceId &&
		record.refreshStartedAt
	);
}

/** The same connection with its refresh journal cleared, ready to try again. */
export function withoutRefreshJournal(record) {
	return {
		...record,
		refreshStartedAt: null,
		refreshOwner: null,
		refreshLeaseUntil: 0,
	};
}

/**
 * How far this device's clock may be from WordPress's before a refused refresh is put down to the
 * clock. WordPress refuses a request signed more than 300 seconds off its own time
 * (Mobile::REQUEST_SKEW). The margin below that covers the time the request and its answer take,
 * and the whole seconds of the Date header. Android has the same rule.
 */
const CLOCK_SKEW_REFUSAL_MILLISECONDS = 240_000;

/**
 * Whether this device's clock is far enough from an answer's Date header for WordPress to refuse
 * what it signs, at any of these moments. False without a Date header that can be read.
 */
export function clockDisagreesWithSite(dateHeader, moments) {
	const siteTime = Date.parse(dateHeader ?? "");
	return moments.some((moment) => Math.abs(moment - siteTime) >= CLOCK_SKEW_REFUSAL_MILLISECONDS);
}

/**
 * Whether a failed refresh keeps the connection so the same refresh
 * credential can be tried again.
 *
 * Matches Android (`MobileApiClient.kt`): only WordPress's own `401`
 * `clm_mobile_auth_failed` answer with a matching clock ends the connection.
 * Every other failure keeps the saved credentials and clears the refresh
 * journal for retry: no answer, a 5xx, a rate limit, a 401, 403 or other answer
 * from something in front of WordPress, an unexpected or malformed 2xx, prior
 * credentials given back, and a refusal while this device's clock is wrong
 * (`clockWrong`, see `clockDisagreesWithSite`). WordPress may have rotated on
 * an uncertain answer, but this copy never stored the new credentials, so they
 * were never used, and WordPress accepts the previous refresh credential once
 * more while the login it issued is unused.
 */
export function refreshFailureSettlement(record, status, code, unanswered = false, clockWrong = false) {
	const endedByWordPress =
		unanswered !== true &&
		status === 401 &&
		code === "clm_mobile_auth_failed" &&
		clockWrong !== true;
	if (endedByWordPress) {
		return Object.freeze({
			retainConnection: false,
			replacement: null,
		});
	}
	return Object.freeze({
		retainConnection: true,
		replacement: withoutRefreshJournal(record),
	});
}

export function validateDisconnectConfirmation(raw) {
	if (
		!raw ||
		typeof raw !== "object" ||
		Array.isArray(raw) ||
		Object.keys(raw).length !== 1 ||
		!Object.prototype.hasOwnProperty.call(raw, "success") ||
		raw.success !== true
	) {
		throw new Error("WordPress did not confirm that this device was disconnected.");
	}
	return Object.freeze({ success: true });
}

export async function settleRefreshFailure({
	record,
	status,
	code,
	unanswered = false,
	clockWrong = false,
	expectedVersion,
	owner,
	deviceId,
	settleClaim,
	uncertainReplacement = null,
}) {
	const settlement = refreshFailureSettlement(record, status, code, unanswered, clockWrong);
	let settled = false;
	try {
		settled = Boolean(await settleClaim(
			expectedVersion,
			owner,
			deviceId,
			settlement.retainConnection
				? settlement.replacement
				: uncertainReplacement
		));
	} catch {
		settled = false;
	}
	return Object.freeze({
		retainConnection: settlement.retainConnection,
		settled,
	});
}

export function ownsEnrollmentJournal(record, expectedSchema, owner, origin) {
	return Boolean(
		record &&
		typeof record === "object" &&
		!Array.isArray(record) &&
		record.schema === expectedSchema &&
		record.state === "provisional" &&
		record.origin === origin &&
		record.deviceId === "" &&
		record.sessionVersion === 0 &&
		record.enrollmentOwner === owner &&
		record.enrollmentStartedAt &&
		Number.isFinite(record.enrollmentLeaseUntil) &&
		record.enrollmentLeaseUntil > 0
	);
}

export function validEnrollmentJournal(
	record,
	expectedSchema,
	origin,
	now,
	maximumLeaseMilliseconds
) {
	const parsedStartedAt = typeof record?.enrollmentStartedAt === "string"
		? Date.parse(record.enrollmentStartedAt)
		: Number.NaN;
	return Boolean(
		record &&
		typeof record === "object" &&
		!Array.isArray(record) &&
		Number.isFinite(now) &&
		Number.isFinite(maximumLeaseMilliseconds) &&
		maximumLeaseMilliseconds > 0 &&
		record.schema === expectedSchema &&
		record.state === "provisional" &&
		record.origin === origin &&
		record.deviceId === "" &&
		record.sessionEnvelope === null &&
		record.sessionVersion === 0 &&
		record.refreshStartedAt === null &&
		record.refreshOwner === null &&
		record.refreshLeaseUntil === 0 &&
		record.connectionOwner === null &&
		typeof record.publicKeySpki === "string" &&
		record.publicKeySpki.length > 0 &&
		record.publicKeySpki.length <= 256 &&
		/^[A-Za-z0-9+/]+={0,2}$/.test(record.publicKeySpki) &&
		typeof record.enrollmentOwner === "string" &&
		/^[A-Za-z0-9_-]{24}$/.test(record.enrollmentOwner) &&
		Number.isFinite(parsedStartedAt) &&
		new Date(parsedStartedAt).toISOString() === record.enrollmentStartedAt &&
		Number.isFinite(record.enrollmentLeaseUntil) &&
		record.enrollmentLeaseUntil >= parsedStartedAt &&
		record.enrollmentLeaseUntil <= parsedStartedAt + maximumLeaseMilliseconds &&
		record.enrollmentLeaseUntil <= now + maximumLeaseMilliseconds
	);
}

export function enrollmentClaimDecision(
	record,
	now,
	expectedSchema,
	origin,
	maximumLeaseMilliseconds
) {
	if (!record) return "claim";
	if (typeof record !== "object" || Array.isArray(record)) return "blocked";
	if (record.state === "connected") return "connected";
	if (record.state !== "provisional") return "blocked";
	if (
		!validEnrollmentJournal(
			record,
			expectedSchema,
			origin,
			now,
			maximumLeaseMilliseconds
		)
	) {
		return "blocked";
	}
	return record.enrollmentLeaseUntil > now
		? "busy"
		: "claim";
}

export function ownsConnectedRecord(record, expectedSchema, owner, origin, deviceId) {
	return Boolean(
		record &&
		typeof record === "object" &&
		!Array.isArray(record) &&
		record.schema === expectedSchema &&
		record.state === "connected" &&
		record.origin === origin &&
		record.deviceId === deviceId &&
		record.connectionOwner === owner &&
		Number.isSafeInteger(record.sessionVersion) &&
		record.sessionVersion > 0
	);
}

export function matchesConnectedDevice(record, expectedSchema, origin, deviceId) {
	return Boolean(
		record &&
		typeof record === "object" &&
		!Array.isArray(record) &&
		record.schema === expectedSchema &&
		record.state === "connected" &&
		record.origin === origin &&
		record.deviceId === deviceId
	);
}

export function matchesConnectionRecoveryCandidate(record, candidate) {
	if (record == null || candidate == null) return false;
	const recordHasSupportedState = Boolean(
		typeof record === "object" &&
		!Array.isArray(record) &&
		["connected", "provisional", "recovery-required"].includes(record.state)
	);
	const candidateHasSupportedState = Boolean(
		typeof candidate === "object" &&
		!Array.isArray(candidate) &&
		["connected", "provisional", "recovery-required"].includes(candidate.state)
	);
	if (!recordHasSupportedState || !candidateHasSupportedState) {
		// Any unsupported value is already unusable and may replace another
		// unsupported value while the recovery confirmation is open. It must
		// never authorize deletion after a valid connected/provisional record
		// appears.
		return !recordHasSupportedState && !candidateHasSupportedState;
	}
	if (record.state !== candidate.state) return false;
	if (record.state === "recovery-required") {
		return (
			Object.is(record.schema, candidate.schema) &&
			Object.is(record.origin, candidate.origin) &&
			Object.is(record.recoveryReason, candidate.recoveryReason) &&
			Object.is(record.recoveryCreatedAt, candidate.recoveryCreatedAt) &&
			Object.is(record.recoveryId, candidate.recoveryId)
		);
	}
	const fields = [
		"schema",
		"origin",
		"deviceId",
		"publicKeySpki",
		"sessionVersion",
		"refreshStartedAt",
		"refreshOwner",
		"refreshLeaseUntil",
		"connectionOwner",
		"enrollmentStartedAt",
		"enrollmentOwner",
		"enrollmentLeaseUntil",
	];
	if (!fields.every((field) => Object.is(record[field], candidate[field]))) {
		return false;
	}
	const recordEnvelope = record.sessionEnvelope;
	const candidateEnvelope = candidate.sessionEnvelope;
	const recordEnvelopeIsObject = (
		recordEnvelope !== null &&
		typeof recordEnvelope === "object" &&
		!Array.isArray(recordEnvelope)
	);
	const candidateEnvelopeIsObject = (
		candidateEnvelope !== null &&
		typeof candidateEnvelope === "object" &&
		!Array.isArray(candidateEnvelope)
	);
	if (recordEnvelopeIsObject !== candidateEnvelopeIsObject) return false;
	if (!recordEnvelopeIsObject) {
		if (Array.isArray(recordEnvelope) || Array.isArray(candidateEnvelope)) {
			return Array.isArray(recordEnvelope) && Array.isArray(candidateEnvelope);
		}
		return Object.is(recordEnvelope, candidateEnvelope);
	}
	return (
		Object.is(recordEnvelope.iv, candidateEnvelope.iv) &&
		Object.is(recordEnvelope.ciphertext, candidateEnvelope.ciphertext)
	);
}

/**
 * True when [holderParticipantId] is the same non-empty id as [ownParticipantId].
 * Schedule clients match the signed-in publisher by linked participant id, not name.
 */
export function scheduleAssignmentIsMine(ownParticipantId, holderParticipantId) {
	if (typeof ownParticipantId !== "string") return false;
	const own = ownParticipantId.trim();
	if (own === "") return false;
	if (holderParticipantId === null || holderParticipantId === undefined) return false;
	if (typeof holderParticipantId !== "string") return false;
	const holder = holderParticipantId.trim();
	return holder !== "" && own === holder;
}

export function isValidIsoDate(value) {
	if (typeof value !== "string" || !DATE_PATTERN.test(value)) return false;
	const [year, month, day] = value.split("-").map(Number);
	const date = new Date(Date.UTC(year, month - 1, day));
	return (
		date.getUTCFullYear() === year &&
		date.getUTCMonth() + 1 === month &&
		date.getUTCDate() === day
	);
}

export function shiftIsoDate(value, days) {
	if (!isValidIsoDate(value) || !Number.isInteger(days)) throw new Error("Invalid date shift.");
	const [year, month, day] = value.split("-").map(Number);
	const shifted = new Date(Date.UTC(year, month - 1, day + days));
	return [
		shifted.getUTCFullYear(),
		String(shifted.getUTCMonth() + 1).padStart(2, "0"),
		String(shifted.getUTCDate()).padStart(2, "0"),
	].join("-");
}

export function deviceIsoDate(now = new Date()) {
	return [
		now.getFullYear(),
		String(now.getMonth() + 1).padStart(2, "0"),
		String(now.getDate()).padStart(2, "0"),
	].join("-");
}

function boundedText(value, field, maximum, allowNull = false) {
	if (allowNull && value === null) return null;
	if (
		typeof value !== "string" ||
		value.length === 0 ||
		value.length > maximum ||
		CONTROL_PATTERN.test(value)
	) {
		throw new Error(`Invalid assignment overview ${field}.`);
	}
	return value;
}

function expectedBucket(date, today, weekEnd) {
	if (date < today) return "past";
	if (date === today) return "today";
	if (date <= weekEnd) return "thisWeek";
	return "upcoming";
}

function normalizedOverviewItem(raw, from, to, today, weekEnd) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid assignment overview item.");
	}
	const id = boundedText(raw.id, "ID", 256);
	if (!ID_PATTERN.test(id)) throw new Error("Invalid assignment overview ID.");
	const occurrenceDate = boundedText(raw.occurrenceDate, "date", 10);
	if (!isValidIsoDate(occurrenceDate)) throw new Error("Invalid assignment overview date.");
	if (occurrenceDate < from || occurrenceDate > to) {
		throw new Error("An assignment occurrence is outside the response range.");
	}
	const type = boundedText(raw.type, "type", 40);
	const status = boundedText(raw.status, "status", 32);
	const bucket = boundedText(raw.bucket, "bucket", 20);
	if (!OVERVIEW_TYPES.has(type) || !OVERVIEW_STATUSES.has(status) || !OVERVIEW_BUCKETS.has(bucket)) {
		throw new Error("Unsupported assignment overview value.");
	}
	if (bucket !== expectedBucket(occurrenceDate, today, weekEnd)) {
		throw new Error("Assignment overview bucket does not match its date.");
	}
	const previousDate = raw.previousDate === null
		? null
		: boundedText(raw.previousDate, "previous date", 10);
	if (previousDate !== null && !isValidIsoDate(previousDate)) {
		throw new Error("Invalid assignment overview previous date.");
	}
	const revision = boundedText(raw.revision, "revision", 64);
	if (!HEX_REVISION_PATTERN.test(revision)) throw new Error("Invalid assignment overview revision.");
	const role = boundedText(raw.role, "role", 64);
	if (!ROLE_PATTERN.test(role)) throw new Error("Invalid assignment overview role.");
	if (typeof raw.rescheduled !== "boolean" || typeof raw.circuitVisit !== "boolean") {
		throw new Error("Invalid assignment overview event state.");
	}
	return Object.freeze({
		id,
		occurrenceDate,
		type,
		title: boundedText(raw.title, "title", 500),
		role,
		roleLabel: boundedText(raw.roleLabel, "role label", 500),
		status,
		contextLabel: raw.contextLabel === null ? null : boundedText(raw.contextLabel, "context", 500),
		previousDate,
		rescheduled: raw.rescheduled,
		circuitVisit: raw.circuitVisit,
		bucket,
		revision,
		studyPoint: studyPointText(raw.studyPoint),
	});
}

/**
 * What the student works on, as the workbook prints it ("th study 10"), or null. Extra (older
 * servers leave it out): one that can't be read is left out, never the Overview.
 */
function studyPointText(value) {
	const text = typeof value === "string" ? value.trim() : "";
	return text.length >= 1 && text.length <= 120 ? text : null;
}

function credentialTimestamp(value, field) {
	const timestamp = boundedText(value, field, 19);
	if (!CREDENTIAL_TIME_PATTERN.test(timestamp)) {
		throw new Error(`Invalid connection ${field}.`);
	}
	const [datePart, timePart] = timestamp.split(" ");
	const [year, month, day] = datePart.split("-").map(Number);
	const [hour, minute, second] = timePart.split(":").map(Number);
	const instant = new Date(Date.UTC(year, month - 1, day, hour, minute, second));
	if (
		instant.getUTCFullYear() !== year ||
		instant.getUTCMonth() + 1 !== month ||
		instant.getUTCDate() !== day ||
		instant.getUTCHours() !== hour ||
		instant.getUTCMinutes() !== minute ||
		instant.getUTCSeconds() !== second
	) {
		throw new Error(`Invalid connection ${field}.`);
	}
	return instant.getTime();
}

function rfc3339Instant(value) {
	const match = RFC3339_PATTERN.exec(value);
	if (!match) return null;
	const [, yearText, monthText, dayText, hourText, minuteText, secondText, offset, offsetHourText, offsetMinuteText] = match;
	const hour = Number(hourText);
	const minute = Number(minuteText);
	const second = Number(secondText);
	if (
		!isValidIsoDate(`${yearText}-${monthText}-${dayText}`) ||
		hour > 23 ||
		minute > 59 ||
		second > 59
	) {
		return null;
	}
	if (offset !== "Z") {
		const offsetHour = Number(offsetHourText);
		const offsetMinute = Number(offsetMinuteText);
		if (
			offsetHour > 14 ||
			offsetMinute > 59 ||
			(offsetHour === 14 && offsetMinute !== 0)
		) {
			return null;
		}
	}
	const timestamp = Date.parse(value);
	return Number.isFinite(timestamp) ? new Date(timestamp) : null;
}

function dateAtInstantInZone(instant, timezone) {
	const fixedOffset = /^([+-])(\d{2}):(\d{2})$/.exec(timezone);
	if (fixedOffset) {
		const hours = Number(fixedOffset[2]);
		const minutes = Number(fixedOffset[3]);
		if (minutes > 59 || hours > 14 || (hours === 14 && minutes !== 0)) {
			throw new RangeError("Invalid fixed timezone offset.");
		}
		const direction = fixedOffset[1] === "-" ? -1 : 1;
		const shifted = new Date(instant.getTime() + direction * ((hours * 60) + minutes) * 60_000);
		return [
			shifted.getUTCFullYear(),
			String(shifted.getUTCMonth() + 1).padStart(2, "0"),
			String(shifted.getUTCDate()).padStart(2, "0"),
		].join("-");
	}
	const parts = new Intl.DateTimeFormat("en-US-u-ca-iso8601", {
		timeZone: timezone,
		year: "numeric",
		month: "2-digit",
		day: "2-digit",
	}).formatToParts(instant);
	const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));
	return `${values.year}-${values.month}-${values.day}`;
}

function overviewCounts(items) {
	const active = items.filter((item) => item.status === "active");
	return Object.freeze({
		today: active.filter((item) => item.bucket === "today").length,
		restOfWeek: active.filter((item) => item.bucket === "thisWeek").length,
		thisWeek: active.filter((item) => item.bucket === "today" || item.bucket === "thisWeek").length,
		upcoming: active.filter((item) => item.bucket === "upcoming").length,
		past: active.filter((item) => item.bucket === "past").length,
		cancelled: items.filter((item) => item.status === "cancelled").length,
		needsReview: items.filter((item) => item.status === "needs_review").length,
		total: items.length,
	});
}

/**
 * A saved Overview as it reads on a later day. WordPress sorted each item into
 * today, this week, later or past on the day the copy was saved, and a copy is
 * kept for up to 30 days. This sorts them again for the congregation's date
 * now, so "today" is today and earlier items are past. The same day, or a
 * device clock that is behind the copy, leaves it as it was saved.
 */
export function rebaseAssignmentOverview(overview, nowMs = Date.now()) {
	if (!overview || typeof overview !== "object" || !Array.isArray(overview.items)) return overview;
	let today;
	try {
		today = dateAtInstantInZone(new Date(nowMs), overview.timezone);
	} catch {
		return overview;
	}
	if (!isValidIsoDate(today) || !isValidIsoDate(overview.today) || today <= overview.today) return overview;
	// Weeks run Monday to Sunday, as WordPress sends them.
	const weekStart = shiftIsoDate(today, -((new Date(`${today}T00:00:00Z`).getUTCDay() + 6) % 7));
	const weekEnd = shiftIsoDate(weekStart, 6);
	const items = overview.items.map((item) => Object.freeze({
		...item,
		bucket: expectedBucket(item.occurrenceDate, today, weekEnd),
	}));
	return Object.freeze({
		...overview,
		today,
		weekStart,
		weekEnd,
		counts: overviewCounts(items),
		items: Object.freeze(items),
	});
}

export function parseAssignmentOverview(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The assignments response is invalid.");
	}
	const overview = response.overview;
	if (!overview || typeof overview !== "object" || Array.isArray(overview)) {
		throw new Error("This WordPress plugin does not provide the participant overview yet.");
	}
	if (overview.contractVersion !== 1) {
		throw new Error("This participant overview version is not supported.");
	}
	const from = boundedText(overview.from, "range start", 10);
	const to = boundedText(overview.to, "range end", 10);
	const today = boundedText(overview.today, "today date", 10);
	const weekStart = boundedText(overview.weekStart, "week start", 10);
	const weekEnd = boundedText(overview.weekEnd, "week end", 10);
	if (![from, to, today, weekStart, weekEnd].every(isValidIsoDate) || from > to) {
		throw new Error("The assignment overview date range is invalid.");
	}
	if (response.from !== from || response.to !== to || today < weekStart || today > weekEnd) {
		throw new Error("The assignment overview dates are inconsistent.");
	}
	if (shiftIsoDate(weekStart, 6) !== weekEnd) {
		throw new Error("The assignment overview week is invalid.");
	}
	const weekStartDay = new Date(`${weekStart}T00:00:00Z`).getUTCDay();
	const weekEndDay = new Date(`${weekEnd}T00:00:00Z`).getUTCDay();
	if (weekStartDay !== 1 || weekEndDay !== 0) {
		throw new Error("The assignment overview week boundary is invalid.");
	}
	const generatedAt = boundedText(overview.generatedAt, "generation time", 64);
	const generatedInstant = rfc3339Instant(generatedAt);
	if (generatedInstant === null) {
		throw new Error("The assignment overview generation time is invalid.");
	}
	const timezone = boundedText(overview.timezone, "timezone", 100);
	try {
		if (dateAtInstantInZone(generatedInstant, timezone) !== today) {
			throw new Error("The assignment overview date does not match its timezone.");
		}
	} catch (error) {
		if (error instanceof Error && error.message.includes("does not match")) throw error;
		throw new Error("The assignment overview timezone is invalid.");
	}
	const revision = boundedText(overview.revision, "revision", 64);
	if (!HEX_REVISION_PATTERN.test(revision)) throw new Error("The assignment overview revision is invalid.");
	if (!Array.isArray(overview.items) || overview.items.length > 1000) {
		throw new Error("The assignment overview is too large.");
	}
	const seen = new Set();
	const items = overview.items.map((item) => {
		const normalized = normalizedOverviewItem(item, from, to, today, weekEnd);
		if (seen.has(normalized.id)) throw new Error("The assignment overview contains a duplicate.");
		seen.add(normalized.id);
		return normalized;
	});
	const counts = overviewCounts(items);
	return Object.freeze({
		contractVersion: 1,
		generatedAt,
		timezone,
		from,
		to,
		today,
		weekStart,
		weekEnd,
		revision,
		counts,
		items: Object.freeze(items),
	});
}

/*
 * Meetings for field service and shepherding visits on the Overview (since
 * plugin 0.1.204; contracts/fixtures/mobile-field-service-meetings-v1.json and
 * mobile-shepherding-v1.json, "assignments"). GET /assignments carries them in
 * two extra arrays that older servers leave out. They are extra: each item
 * stands alone, and one that breaks the contract is left out, never the rest
 * of the list and never the Overview.
 */
const OVERVIEW_FIELD_SERVICE_MEETINGS_MAX = 8;
const OVERVIEW_SHEPHERDING_VISITS_MAX = 20;
const OVERVIEW_GROUP_VISITS_MAX = 12;
const OVERVIEW_GROUP_VISITS_DAYS = 180;
const GROUP_VISIT_REMINDER_ROLES = new Set(["group_overseer", "secretary"]);
// At most this many entries are looked at, so a runaway answer costs little.
const OVERVIEW_EXTRA_SCAN_LIMIT = 200;
const FIELD_SERVICE_MEETING_STATUSES = new Set(["scheduled", "cancelled"]);
// The meeting types (since plugin 0.1.219; the contract's types.labels), by the
// heading each is shown under. A type this file does not know is shown as none.
const FIELD_SERVICE_MEETING_TYPE_LABELS = Object.freeze({
	midweek: "Midweek",
	cart_witnessing: "Cart Witnessing",
	afternoon_witnessing: "Afternoon Witnessing",
});
// The visitor's own planned and postponed visits; done and cancelled ones are not his to do.
const SHEPHERDING_VISIT_STATUSES = new Set(["planned", "postponed"]);
// A visit has at most six visitors, the person reading it among them.
const SHEPHERDING_OTHER_VISITORS_MAX = 5;
const FIELD_SERVICE_MEETING_LOCATION_LIMIT = 120;
const FIELD_SERVICE_MEETING_ZOOM_LIMIT = 500;
const FIELD_SERVICE_MEETING_NOTES_LIMIT = 1000;
const OVERVIEW_GROUP_NAME_LIMIT = 120;
// Generous for a person's name: a longer one only hides that item.
const OVERVIEW_PERSON_NAME_LIMIT = 255;
const SHEPHERDING_HOUSEHOLD_SUMMARY_LIMIT = 1000;
// "{arrangementId}|{date}" for a weekly meeting, or a stored change's id.
const FIELD_SERVICE_MEETING_KEY_PATTERN = /^[A-Za-z0-9:_|-]{1,300}$/;
const START_TIME_PATTERN = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
// "fsm:{repeating meeting, or one-off}:{date}" (the contract's cannotMakeIt).
const FIELD_SERVICE_NOTICE_TARGET_PATTERN = /^fsm:([A-Za-z0-9_-]{1,64}):(\d{4}-\d{2}-\d{2})$/;

/**
 * Text from an Overview extra. Single-line text refuses line breaks; notes
 * (and the Zoom text, which people paste from an invitation) keep them. An
 * optional value that is null, absent or blank is null.
 */
function overviewExtraText(value, maximum, { optional = false, multiline = false } = {}) {
	if (optional && (value === null || value === undefined)) return null;
	if (typeof value !== "string") throw new Error("Invalid Overview text.");
	const text = multiline ? value.replace(/\r\n?/g, "\n") : value;
	if (text.trim() === "") {
		if (optional) return null;
		throw new Error("Invalid Overview text.");
	}
	const checked = multiline ? text.replace(/[\n\t]/g, "") : text;
	if (Array.from(text).length > maximum || CONTROL_PATTERN.test(checked)) {
		throw new Error("Invalid Overview text.");
	}
	return text;
}

function overviewExtraDate(value, today, to) {
	if (!isValidIsoDate(value) || value < today || value > to) {
		throw new Error("Invalid Overview date.");
	}
	return value;
}

function overviewFieldServiceMeeting(raw, today, to) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid field service meeting.");
	if (typeof raw.key !== "string" || !FIELD_SERVICE_MEETING_KEY_PATTERN.test(raw.key)) {
		throw new Error("Invalid field service meeting.");
	}
	if (!FIELD_SERVICE_MEETING_STATUSES.has(raw.status)) throw new Error("Invalid field service meeting.");
	if (typeof raw.startTime !== "string" || !START_TIME_PATTERN.test(raw.startTime)) {
		throw new Error("Invalid field service meeting.");
	}
	return Object.freeze({
		key: raw.key,
		date: overviewExtraDate(raw.date, today, to),
		status: raw.status,
		groupName: overviewExtraText(raw.groupName, OVERVIEW_GROUP_NAME_LIMIT, { optional: true }),
		startTime: raw.startTime,
		locationLabel: overviewExtraText(raw.locationLabel, FIELD_SERVICE_MEETING_LOCATION_LIMIT),
		conductorName: overviewExtraText(raw.conductorName, OVERVIEW_PERSON_NAME_LIMIT, { optional: true }),
		zoomUrl: overviewExtraText(raw.zoomUrl, FIELD_SERVICE_MEETING_ZOOM_LIMIT, { optional: true, multiline: true }),
		locationNotes: overviewExtraText(raw.locationNotes, FIELD_SERVICE_MEETING_NOTES_LIMIT, { optional: true, multiline: true }),
		// Absent before plugin 0.1.219, and a later plugin may know more types:
		// neither ever costs the meeting itself, it is only shown without a type.
		type: typeof raw.type === "string" && Object.hasOwn(FIELD_SERVICE_MEETING_TYPE_LABELS, raw.type) ? raw.type : null,
		// Since plugin 0.1.310: whether the person conducts it.
		youConduct: raw.youConduct === true,
		// What "I can't make it" is about, on a meeting the person conducts (since plugin 0.1.312).
		noticeTarget: typeof raw.noticeTarget === "string" && FIELD_SERVICE_NOTICE_TARGET_PATTERN.test(raw.noticeTarget) ? raw.noticeTarget : null,
	});
}

function overviewShepherdingVisit(raw, today, to) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid shepherding visit.");
	if (typeof raw.id !== "string" || !ID_PATTERN.test(raw.id)) throw new Error("Invalid shepherding visit.");
	if (!SHEPHERDING_VISIT_STATUSES.has(raw.status)) throw new Error("Invalid shepherding visit.");
	// "Just you" must be true: a visit without a list of the others is left out.
	if (!Array.isArray(raw.otherVisitors) || raw.otherVisitors.length > SHEPHERDING_OTHER_VISITORS_MAX) {
		throw new Error("Invalid shepherding visit.");
	}
	const visitDate = raw.visitDate === null ? null : overviewExtraDate(raw.visitDate, today, to);
	return Object.freeze({
		id: raw.id,
		visitDate,
		status: raw.status,
		householdName: overviewExtraText(raw.householdName, SHEPHERDING_HOUSEHOLD_SUMMARY_LIMIT),
		otherVisitors: Object.freeze(raw.otherVisitors.map((name) => overviewExtraText(name, OVERVIEW_PERSON_NAME_LIMIT))),
	});
}

/** The well-formed items of an Overview extra, first by date, without repeats. */
function overviewExtraItems(raw, parse, identity, dateOf, compareSameDate, maximum) {
	if (!Array.isArray(raw)) return Object.freeze([]);
	const seen = new Set();
	const items = [];
	for (const entry of raw.slice(0, OVERVIEW_EXTRA_SCAN_LIMIT)) {
		let parsed;
		try {
			parsed = parse(entry);
		} catch {
			continue;
		}
		if (seen.has(identity(parsed))) continue;
		seen.add(identity(parsed));
		items.push(parsed);
	}
	items.sort((left, right) => dateOf(left).localeCompare(dateOf(right)) || compareSameDate(left, right));
	return Object.freeze(items.slice(0, maximum));
}

/**
 * The person's own group's meetings for field service from GET /assignments
 * (fieldServiceMeetings), from the congregation's today to the end of the
 * Overview's range, by date and time. Absent before plugin 0.1.204: none.
 * Each has its type (midweek, cart_witnessing or afternoon_witnessing), or
 * null when the server sends none or one this file does not know.
 */
export function parseOverviewFieldServiceMeetings(response, today, to) {
	if (!isValidIsoDate(today) || !isValidIsoDate(to)) return Object.freeze([]);
	const raw = response && typeof response === "object" ? response.fieldServiceMeetings : undefined;
	return overviewExtraItems(
		raw,
		(entry) => overviewFieldServiceMeeting(entry, today, to),
		(meeting) => meeting.key,
		(meeting) => meeting.date,
		(left, right) => left.startTime.localeCompare(right.startTime),
		OVERVIEW_FIELD_SERVICE_MEETINGS_MAX
	);
}

/**
 * The shepherding visits the person goes on, from GET /assignments
 * (shepherdingVisits): planned or postponed, from the congregation's today to
 * the end of the Overview's range, by date. Never the notes; the visited
 * household never sees them. Absent before plugin 0.1.204: none.
 */
export function parseOverviewShepherdingVisits(response, today, to) {
	if (!isValidIsoDate(today) || !isValidIsoDate(to)) return Object.freeze([]);
	const raw = response && typeof response === "object" ? response.shepherdingVisits : undefined;
	return overviewExtraItems(
		raw,
		(entry) => overviewShepherdingVisit(entry, today, to),
		(visit) => visit.id,
		(visit) => (visit.visitDate ? `1:${visit.visitDate}` : "0:"),
		() => 0,
		OVERVIEW_SHEPHERDING_VISITS_MAX
	);
}

/**
 * Where a meeting's Zoom text may link to: only when it is one https address
 * with no user name or password in it (so "https://zoom.us@elsewhere" never
 * becomes a link). Anything else is shown as plain text.
 */
export function zoomLinkHref(value) {
	if (typeof value !== "string") return null;
	const text = value.trim();
	if (text === "" || /\s/.test(text)) return null;
	let url;
	try {
		url = new URL(text);
	} catch {
		return null;
	}
	if (url.protocol !== "https:" || url.hostname === "" || url.username !== "" || url.password !== "") return null;
	return url.href;
}

/** Who else goes on a shepherding visit: "With Ben Servant", "With Ben and Carl", or "Just you". */
export function shepherdingCompanionsText(otherVisitors) {
	if (!Array.isArray(otherVisitors) || otherVisitors.length === 0) return "Just you";
	const names = otherVisitors.length === 1
		? otherVisitors[0]
		: `${otherVisitors.slice(0, -1).join(", ")} and ${otherVisitors.at(-1)}`;
	return `With ${names}`;
}

/** A site-local "HH:MM" in the reader's own clock style ("8:30 AM" or "08:30"). */
export function siteTimeText(startTime) {
	if (typeof startTime !== "string" || !START_TIME_PATTERN.test(startTime)) return String(startTime ?? "");
	const [hour, minute] = startTime.split(":").map(Number);
	try {
		return new Intl.DateTimeFormat(undefined, { hour: "numeric", minute: "2-digit", timeZone: "UTC" })
			.format(new Date(Date.UTC(2000, 0, 1, hour, minute)));
	} catch {
		return startTime;
	}
}

/** A site date as "Saturday, 16 January", as the Overview's assignment cards show it. */
function overviewSiteDate(value) {
	try {
		return new Intl.DateTimeFormat(undefined, { weekday: "long", day: "numeric", month: "long", timeZone: "UTC" })
			.format(new Date(`${value}T12:00:00Z`));
	} catch {
		return value;
	}
}

function overviewNode(doc, tag, className = "", text = "") {
	const node = doc.createElement(tag);
	if (className) node.className = className;
	if (text) node.textContent = text;
	return node;
}

/** A day beside its month, as the Overview writes them: "9–10 January", or "January 9" elsewhere. */
const OVERVIEW_DAY_AND_MONTH = (() => {
	try {
		const name = new Intl.DateTimeFormat(undefined, { month: "long", timeZone: "UTC" });
		const month = `(?:${Array.from({ length: 12 }, (_, index) => name.format(new Date(Date.UTC(2000, index, 15)))).join("|")})`;
		const day = "\\d{1,2}(?:–\\d{1,2})?";
		return new RegExp(`(${day} ${month}|${month} ${day})(?![\\p{L}\\d])`, "u");
	} catch {
		return null;
	}
})();

/**
 * A line of the Overview's header or rows, where a day and its month ("9–10 January") stay
 * together. Only the drawing does it: the text keeps its ordinary space.
 */
function overviewLine(doc, tag, className, text) {
	// Every second piece is a day with its month; a line of nothing else needs no help.
	const pieces = OVERVIEW_DAY_AND_MONTH === null ? [text] : text.split(OVERVIEW_DAY_AND_MONTH);
	if (pieces.filter(Boolean).length < 2) return overviewNode(doc, tag, className, text);
	const line = overviewNode(doc, tag, className);
	line.append(...pieces.map((piece, index) => (index % 2 === 0 ? piece : overviewNode(doc, "span", "clm-nowrap", piece))));
	return line;
}

function overviewExtraSection(doc, id, title, cards) {
	const section = overviewNode(doc, "section", "clm-assignment-section");
	section.setAttribute("aria-labelledby", id);
	const heading = overviewNode(doc, "h2", "clm-section-title", title);
	heading.id = id;
	const list = overviewNode(doc, "div", "clm-assignment-list");
	list.append(...cards);
	section.append(heading, list);
	return section;
}

function fieldServiceMeetingZoom(doc, value) {
	const line = overviewNode(doc, "p", "clm-assignment-zoom");
	const href = zoomLinkHref(value);
	if (href === null) {
		line.textContent = `Zoom: ${value}`;
		return line;
	}
	const link = overviewNode(doc, "a", "clm-assignment-link", value.trim());
	link.href = href;
	link.target = "_blank";
	link.rel = "noopener noreferrer";
	line.append(overviewNode(doc, "span", "", "Zoom: "), link);
	return line;
}

function fieldServiceMeetingCard(doc, meeting, index) {
	const cancelled = meeting.status === "cancelled";
	const article = overviewNode(doc, "article", `clm-assignment-card clm-assignment-card--${cancelled ? "cancelled" : "active"}`);
	const titleId = `clm-field-service-meeting-${index}`;
	article.setAttribute("aria-labelledby", titleId);
	const title = overviewNode(doc, "h3", "clm-assignment-title", meeting.locationLabel);
	title.id = titleId;
	article.append(overviewNode(doc, "p", "clm-assignment-date", `${overviewSiteDate(meeting.date)} at ${siteTimeText(meeting.startTime)}`));
	// "Cart Witnessing · Group 1": the type, then the group; either alone when the other is missing.
	// The ordinary meeting ("midweek", on a Saturday too) has no type to name, as in its row.
	const typeLabel = typeof meeting.type === "string" && meeting.type !== "midweek" && Object.hasOwn(FIELD_SERVICE_MEETING_TYPE_LABELS, meeting.type)
		? FIELD_SERVICE_MEETING_TYPE_LABELS[meeting.type]
		: null;
	const category = [typeLabel, meeting.groupName].filter(Boolean).join(" · ");
	if (category) article.append(overviewNode(doc, "p", "clm-assignment-category", category));
	article.append(title);
	if (cancelled) {
		// Nobody should set out for, or join, a cancelled meeting.
		article.append(overviewNode(doc, "p", "clm-assignment-status clm-assignment-status--cancelled", "Cancelled"));
		return article;
	}
	// A line only when there is a name: Cart Witnessing has no conductor, and a
	// meeting with none chosen, or whose brother is away, comes without one.
	if (meeting.youConduct) article.append(overviewNode(doc, "p", "clm-assignment-role", "You conduct"));
	else if (meeting.conductorName) article.append(overviewNode(doc, "p", "clm-assignment-role", `Conductor: ${meeting.conductorName}`));
	if (meeting.zoomUrl) article.append(fieldServiceMeetingZoom(doc, meeting.zoomUrl));
	if (meeting.locationNotes) article.append(overviewNode(doc, "p", "clm-assignment-notes", meeting.locationNotes));
	return article;
}

function shepherdingVisitCard(doc, visit, index) {
	const article = overviewNode(doc, "article", "clm-assignment-card clm-assignment-card--active");
	const titleId = `clm-shepherding-visit-${index}`;
	article.setAttribute("aria-labelledby", titleId);
	const title = overviewNode(doc, "h3", "clm-assignment-title", `Visit to ${visit.householdName}`);
	title.id = titleId;
	article.append(
		overviewNode(doc, "p", "clm-assignment-date", visit.visitDate ? overviewSiteDate(visit.visitDate) : "Date TBD"),
		title,
		overviewNode(doc, "p", "clm-assignment-role", shepherdingCompanionsText(visit.otherVisitors))
	);
	if (visit.status === "postponed") {
		article.append(overviewNode(doc, "p", "clm-assignment-status", "Postponed"));
	}
	return article;
}

/**
 * A meeting the person conducts, as the "can't do this part" dialogs take a part; null for any
 * other meeting, one that is cancelled, and one from a plugin before 0.1.312.
 */
export function fieldServiceMeetingNoticeItem(meeting) {
	if (!meeting?.noticeTarget || meeting.status === "cancelled") return null;
	return Object.freeze({
		id: meeting.noticeTarget,
		type: "field_service",
		title: "Field service meeting",
		roleLabel: [meeting.groupName, meeting.startTime].filter(Boolean).join(", "),
		occurrenceDate: meeting.date,
		status: "active",
		askLabel: "Can\u2019t make it?",
	});
}

/**
 * The Overview's "Field service meetings" section, or null when there are
 * none. Every value goes in as text; the only link is a checked https one.
 */
export function fieldServiceMeetingsSection(doc, meetings) {
	if (!Array.isArray(meetings) || meetings.length === 0) return null;
	return overviewExtraSection(
		doc,
		"clm-field-service-meetings-title",
		"Field service meetings",
		meetings.map((meeting, index) => fieldServiceMeetingCard(doc, meeting, index))
	);
}

function overviewGroupVisit(raw, today, horizon) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid group visit.");
	if (typeof raw.id !== "string" || !ID_PATTERN.test(raw.id)) throw new Error("Invalid group visit.");
	if (!Number.isInteger(raw.groupId) || raw.groupId < 1) throw new Error("Invalid group visit.");
	if (!SHEPHERDING_VISIT_STATUSES.has(raw.status)) throw new Error("Invalid group visit.");
	if (!isValidIsoDate(raw.startDate) || !isValidIsoDate(raw.endDate) || raw.endDate < raw.startDate) {
		throw new Error("Invalid group visit.");
	}
	if (raw.endDate < today || raw.startDate > horizon) throw new Error("Invalid group visit.");
	const reminders = Array.isArray(raw.reminders)
		? Array.from(new Set(raw.reminders.filter((role) => GROUP_VISIT_REMINDER_ROLES.has(role))))
		: [];
	return Object.freeze({
		id: raw.id,
		groupId: raw.groupId,
		groupName: overviewExtraText(raw.groupName, OVERVIEW_GROUP_NAME_LIMIT),
		startDate: raw.startDate,
		endDate: raw.endDate,
		status: raw.status,
		forOwnGroup: raw.forOwnGroup === true,
		reminders: Object.freeze(reminders),
	});
}

/**
 * Upcoming Service Overseer group visits from GET /assignments (groupVisits):
 * planned or postponed, ending on or after today and starting within 180 days.
 * Never includes private notes. Absent before plugin 0.1.206: none.
 */
export function parseOverviewGroupVisits(response, today) {
	if (!isValidIsoDate(today)) return Object.freeze([]);
	const horizon = shiftIsoDate(today, OVERVIEW_GROUP_VISITS_DAYS);
	const raw = response && typeof response === "object" ? response.groupVisits : undefined;
	return overviewExtraItems(
		raw,
		(entry) => overviewGroupVisit(entry, today, horizon),
		(visit) => visit.id,
		(visit) => visit.startDate,
		(left, right) => left.id.localeCompare(right.id),
		OVERVIEW_GROUP_VISITS_MAX
	);
}

/**
 * The days of a visit or an event in a row, which like every other row has no year: "9–10 January"
 * or "30 January – 1 February". Its dialog and its card have the year (groupVisitDateRangeText).
 */
function overviewRangeWithoutYear(startDate, endDate) {
	if (startDate.slice(0, 7) !== endDate.slice(0, 7)) return `${overviewDayAndMonth(startDate)} – ${overviewDayAndMonth(endDate)}`;
	try {
		const month = new Intl.DateTimeFormat(undefined, { month: "long", timeZone: "UTC" }).format(new Date(`${endDate}T12:00:00Z`));
		return `${Number(startDate.slice(8, 10))}–${Number(endDate.slice(8, 10))} ${month}`;
	} catch {
		return `${startDate} – ${endDate}`;
	}
}

/** Format a group visit date range: "5–6 December 2026" or "5 December 2026". */
export function groupVisitDateRangeText(startDate, endDate) {
	if (!isValidIsoDate(startDate)) return String(startDate ?? "");
	if (!isValidIsoDate(endDate) || startDate === endDate) {
		try {
			return new Intl.DateTimeFormat(undefined, { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" })
				.format(new Date(`${startDate}T12:00:00Z`));
		} catch {
			return startDate;
		}
	}
	try {
		const start = new Date(`${startDate}T12:00:00Z`);
		const end = new Date(`${endDate}T12:00:00Z`);
		if (startDate.slice(0, 7) === endDate.slice(0, 7)) {
			const monthYear = new Intl.DateTimeFormat(undefined, { month: "long", year: "numeric", timeZone: "UTC" }).format(end);
			return `${start.getUTCDate()}–${end.getUTCDate()} ${monthYear}`;
		}
		const startOpts = startDate.slice(0, 4) === endDate.slice(0, 4)
			? { day: "numeric", month: "long", timeZone: "UTC" }
			: { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" };
		const startText = new Intl.DateTimeFormat(undefined, startOpts).format(start);
		const endText = new Intl.DateTimeFormat(undefined, { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" }).format(end);
		return `${startText} – ${endText}`;
	} catch {
		return `${startDate} – ${endDate}`;
	}
}

/** Pre-visit reminder wording for Group Overseers and the Secretary. */
export function groupVisitReminderText(role) {
	if (role === "group_overseer") {
		return "Group Overseer: the week before the visit, meet with the Service Overseer to discuss publishers who need help in the ministry and review service records.";
	}
	if (role === "secretary") {
		return "Secretary: please make the service records available for this visit.";
	}
	return "";
}

function groupVisitCard(doc, visit, index) {
	const article = overviewNode(doc, "article", "clm-assignment-card clm-assignment-card--active");
	const titleId = `clm-group-visit-${index}`;
	article.setAttribute("aria-labelledby", titleId);
	const title = overviewNode(doc, "h3", "clm-assignment-title", `Service Overseer visit · ${visit.groupName}`);
	title.id = titleId;
	article.append(
		overviewNode(doc, "p", "clm-assignment-date", groupVisitDateRangeText(visit.startDate, visit.endDate)),
		title
	);
	if (visit.status === "postponed") {
		article.append(overviewNode(doc, "p", "clm-assignment-status", "Postponed"));
	}
	for (const role of visit.reminders) {
		const text = groupVisitReminderText(role);
		if (text) article.append(overviewNode(doc, "p", "clm-assignment-notes", text));
	}
	return article;
}

/** The Overview's "Service Overseer group visits" section, or null when there are none. */
export function groupVisitsSection(doc, visits) {
	if (!Array.isArray(visits) || visits.length === 0) return null;
	return overviewExtraSection(
		doc,
		"clm-group-visits-title",
		"Service Overseer group visits",
		visits.map((visit, index) => groupVisitCard(doc, visit, index))
	);
}

/** The Overview's "Shepherding visits" section, or null when there are none. */
export function shepherdingVisitsSection(doc, visits) {
	if (!Array.isArray(visits) || visits.length === 0) return null;
	return overviewExtraSection(
		doc,
		"clm-shepherding-visits-title",
		"Shepherding visits",
		visits.map((visit, index) => shepherdingVisitCard(doc, visit, index))
	);
}

/*
 * Public witnessing shifts (since plugin 0.1.308;
 * contracts/fixtures/mobile-public-witnessing-v1.json): places a publisher
 * approved for it books for themselves. WordPress decides who may book, and
 * whose names are sent; both shells show what it sends, built here.
 */
const WITNESSING_NAME_LIMIT = 120;
const WITNESSING_ADDRESS_LIMIT = 200;
const WITNESSING_NOTES_LIMIT = 1000;
const WITNESSING_SHIFTS_MAX = 1000;
const WITNESSING_PEOPLE_MAX = 50;

function witnessingOwnShift(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid public witnessing shift.");
	if (typeof raw.shiftId !== "string" || !ID_PATTERN.test(raw.shiftId) || !isValidIsoDate(raw.date)) {
		throw new Error("Invalid public witnessing shift.");
	}
	for (const time of [raw.startTime, raw.endTime]) {
		if (typeof time !== "string" || !START_TIME_PATTERN.test(time)) throw new Error("Invalid public witnessing shift.");
	}
	return {
		shiftId: raw.shiftId,
		date: raw.date,
		startTime: raw.startTime,
		endTime: raw.endTime,
		locationName: overviewExtraText(raw.locationName, WITNESSING_NAME_LIMIT),
		locationAddress: overviewExtraText(raw.locationAddress, WITNESSING_ADDRESS_LIMIT, { optional: true }),
		away: raw.away === true,
	};
}

/** One shift on one date from GET public-witnessing, or from the answer to booking or cancelling it. */
export function parsePublicWitnessingShift(raw) {
	const shift = witnessingOwnShift(raw);
	if (!Number.isSafeInteger(raw.freePlaces) || raw.freePlaces < 0) throw new Error("Invalid public witnessing shift.");
	if (raw.names !== null && (!Array.isArray(raw.names) || raw.names.length > WITNESSING_PEOPLE_MAX)) {
		throw new Error("Invalid public witnessing shift.");
	}
	return Object.freeze({
		...shift,
		locationNotes: overviewExtraText(raw.locationNotes, WITNESSING_NOTES_LIMIT, { optional: true, multiline: true }),
		shiftNotes: overviewExtraText(raw.shiftNotes, WITNESSING_NOTES_LIMIT, { optional: true, multiline: true }),
		groupName: overviewExtraText(raw.groupName, OVERVIEW_GROUP_NAME_LIMIT, { optional: true }),
		freePlaces: raw.freePlaces,
		booked: raw.booked === true,
		// null: WordPress keeps the names to itself. A list, also an empty one, may be shown.
		names: raw.names === null ? null : Object.freeze(raw.names.map((name) => overviewExtraText(name, OVERVIEW_PERSON_NAME_LIMIT))),
		overlapsOwn: raw.overlapsOwn === true,
		canBook: raw.canBook === true,
		canCancel: raw.canCancel === true,
		lateToCancel: raw.lateToCancel === true,
	});
}

const witnessingKey = (shift) => `${shift.shiftId}|${shift.date}`;

/** GET public-witnessing, in the order WordPress sends. A shift this file cannot read is left out on its own. */
export function parsePublicWitnessing(response) {
	if (!response || typeof response !== "object" || !isValidIsoDate(response.today) || !Array.isArray(response.shifts)) {
		throw new Error("The public witnessing answer is invalid.");
	}
	const seen = new Set();
	const shifts = [];
	for (const raw of response.shifts.slice(0, WITNESSING_SHIFTS_MAX)) {
		let shift;
		try {
			shift = parsePublicWitnessingShift(raw);
		} catch {
			continue;
		}
		if (seen.has(witnessingKey(shift))) continue;
		seen.add(witnessingKey(shift));
		shifts.push(shift);
	}
	return Object.freeze({
		today: response.today,
		lateNoticeHours: Number.isSafeInteger(response.lateNoticeHours) && response.lateNoticeHours > 0 ? response.lateNoticeHours : 48,
		shifts: Object.freeze(shifts),
	});
}

/**
 * The person's own shifts from GET /assignments (witnessingShifts), from the
 * congregation's today, by date and time. Absent before plugin 0.1.308: none.
 */
export function parseOverviewWitnessingShifts(response, today) {
	if (!isValidIsoDate(today)) return Object.freeze([]);
	return overviewExtraItems(
		response && typeof response === "object" ? response.witnessingShifts : undefined,
		(entry) => {
			const shift = witnessingOwnShift(entry);
			if (shift.date < today) throw new Error("Out of range public witnessing shift.");
			return Object.freeze(shift);
		},
		witnessingKey,
		(shift) => shift.date,
		(left, right) => left.startTime.localeCompare(right.startTime),
		OVERVIEW_EXTRA_SCAN_LIMIT
	);
}

function witnessingTimesText(shift) {
	return `${siteTimeText(shift.startTime)}–${siteTimeText(shift.endTime)}`;
}

const WITNESSING_AWAY_TEXT = "Your away dates include this day.";

/** The person's own shifts as cards, or null when there are none: the Overview's dialog about one shows its card. */
export function witnessingShiftsSection(doc, shifts) {
	if (!Array.isArray(shifts) || shifts.length === 0) return null;
	const nodes = shifts.map((shift, index) => {
		const article = overviewNode(doc, "article", "clm-assignment-card clm-assignment-card--active");
		const title = overviewNode(doc, "h3", "clm-assignment-title", shift.locationName);
		title.id = `clm-witnessing-shift-${index}`;
		article.setAttribute("aria-labelledby", title.id);
		const when = overviewNode(doc, "p", "clm-assignment-date", `${overviewSiteDate(shift.date)}, `);
		// Both times stay on one line.
		when.append(overviewNode(doc, "span", "clm-nowrap", witnessingTimesText(shift)));
		article.append(when, title);
		if (shift.locationAddress) article.append(overviewNode(doc, "p", "clm-assignment-notes", shift.locationAddress));
		if (shift.away) article.append(overviewNode(doc, "p", "clm-assignment-status", WITNESSING_AWAY_TEXT));
		return article;
	});
	return overviewExtraSection(doc, "clm-witnessing-shifts-title", "Your public witnessing shifts", nodes);
}

/** How many coming shifts the person has, for the row on More: "1 shift booked", or "" without one. */
export function witnessingShiftsStatus(shifts, today) {
	const coming = shifts.filter((shift) => shift.date >= today).length;
	if (coming === 0) return "";
	return coming === 1 ? "1 shift booked" : `${coming} shifts booked`;
}

/** "2 free places", "1 free place" or "Full". */
export function witnessingPlacesText(freePlaces) {
	if (freePlaces <= 0) return "Full";
	return freePlaces === 1 ? "1 free place" : `${freePlaces} free places`;
}

/** Who else is on a shift, when WordPress sends the names; otherwise nothing. */
export function witnessingNamesText(shift) {
	if (shift.names === null) return "";
	if (shift.names.length === 0) return shift.booked ? "Nobody else is booked yet." : "";
	return `${shift.booked ? "With" : "Booked:"} ${shift.names.join(", ")}`;
}

/** Why there is no Book button, or nothing when the shift is full (its places say so). */
function witnessingBlockedText(shift) {
	if (shift.booked) return shift.canCancel ? "" : "This shift has started.";
	if (shift.canBook) return "";
	if (shift.overlapsOwn) return "You have another shift at this time.";
	return shift.freePlaces > 0 ? "This shift has started." : "";
}

/** Said above every Book button: the names on a shift are shown to the others who may book it. */
export const WITNESSING_NAME_SEEN_TEXT = "Other approved publishers will see your name.";

const WITNESSING_FILTERS = Object.freeze([
	["all", "All"],
	["free", "Free places"],
	["mine", "My shifts"],
]);

/**
 * The Public Witnessing view of both shells, drawn into container.
 *
 * request(method, route, body) signs one request; confirm(question, proceed)
 * asks { title, body, confirmLabel, danger, opener } and calls proceed after a
 * yes; say(text, kind, focus) shows a message; failed(error) resolves true when
 * the shell has dealt with an ended connection; notApproved(text) is called
 * when WordPress no longer counts the person as approved; ownShifts(list) gets
 * the person's own shifts, as GET /assignments has them, each time they are known.
 *
 * @param {{ doc: Document, container: HTMLElement, request: Function, confirm: Function, say: Function, failed: Function, notApproved: Function, ownShifts?: Function }} options
 */
export function createPublicWitnessingView({ doc, container, request, confirm, say, failed, notApproved, ownShifts = () => {} }) {
	let bundle = null;
	let filter = "all";
	let busy = false;
	let generation = 0;
	let buttons = [];
	const filterStatus = createFilterStatusRegion(doc);

	const what = (shift) => `${shift.locationName}, ${overviewSiteDate(shift.date)}, ${witnessingTimesText(shift)}`;

	function take(next) {
		bundle = next;
		// As GET /assignments has them, whose saved copy they can go into: no notes, and nobody else's name.
		ownShifts(bundle.shifts.filter((shift) => shift.booked).map(witnessingOwnShift));
	}

	function shiftCard(shift) {
		const card = overviewNode(doc, "article", `clm-app-card clm-pw-card${shift.booked ? " clm-pw-card--mine" : ""}`);
		const head = overviewNode(doc, "div", "clm-pw-card-header");
		head.append(
			overviewNode(doc, "h3", "clm-assignment-title", shift.locationName),
			overviewNode(doc, "span", `clm-badge${shift.booked || shift.freePlaces > 0 ? " clm-badge--info" : ""}`, shift.booked ? "You are booked" : witnessingPlacesText(shift.freePlaces))
		);
		card.append(overviewNode(doc, "p", "clm-assignment-date", witnessingTimesText(shift)), head);
		const line = (text, className = "clm-pw-detail") => {
			if (text) card.append(overviewNode(doc, "p", className, text));
		};
		line(shift.locationAddress);
		line(shift.groupName ? `Only for ${shift.groupName}` : "");
		line(shift.locationNotes, "clm-assignment-notes");
		line(shift.shiftNotes, "clm-assignment-notes");
		line(witnessingNamesText(shift));
		if (shift.booked) line(shift.freePlaces > 0 ? witnessingPlacesText(shift.freePlaces) : "");
		line(shift.away ? WITNESSING_AWAY_TEXT : "", "clm-assignment-status");
		line(witnessingBlockedText(shift), "clm-help");
		const action = shift.canCancel ? "cancel" : (shift.canBook && !shift.booked ? "book" : null);
		if (action) {
			line(action === "book" ? WITNESSING_NAME_SEEN_TEXT : "", "clm-help");
			const label = action === "book" ? "Book this shift" : "Cancel my booking";
			const control = overviewNode(doc, "button", action === "book" ? "clm-button clm-button--primary" : "clm-button", label);
			control.type = "button";
			control.dataset.clmPwShift = witnessingKey(shift);
			control.setAttribute("aria-label", accessibleLabel(label, what(shift)));
			control.addEventListener("click", () => (action === "book" ? askToBook(shift, control) : askToCancel(shift, control)));
			buttons.push(control);
			card.append(control);
		}
		return card;
	}

	/** Draws what is known. focusKey: the shift whose button takes the focus, as the pressed one is drawn anew. */
	function draw(focusKey = null, { announce = false } = {}) {
		if (bundle === null) return;
		buttons = [];
		const bar = overviewNode(doc, "div", "clm-ops-segmented clm-ops-segmented--fit");
		bar.setAttribute("role", "group");
		bar.setAttribute("aria-label", "Shifts to show");
		for (const [id, label] of WITNESSING_FILTERS) {
			const choice = overviewNode(doc, "button", "", label);
			choice.type = "button";
			choice.dataset.clmPwFilter = id;
			choice.setAttribute("aria-pressed", id === filter ? "true" : "false");
			choice.addEventListener("click", () => {
				if (id === filter || busy) return;
				filter = id;
				draw(id, { announce: true });
			});
			buttons.push(choice);
			bar.append(choice);
		}
		const shown = bundle.shifts.filter((shift) => filter === "all" || (filter === "mine" ? shift.booked : shift.canBook));
		const nodes = [bar];
		let date = "";
		for (const shift of shown) {
			if (shift.date !== date) {
				date = shift.date;
				nodes.push(overviewNode(doc, "h2", "clm-section-title clm-pw-day", overviewSiteDate(date)));
			}
			nodes.push(shiftCard(shift));
		}
		const emptyText = {
			all: "There are no shifts in the next four weeks.",
			free: "There is no shift with a free place you can book.",
			mine: "You have not booked a shift.",
		}[filter];
		if (shown.length === 0) {
			nodes.push(overviewNode(doc, "p", "clm-empty-state", emptyText));
		}
		filterStatus.replaceContent(container, ...nodes);
		if (announce) filterStatus.announceCount(shown.length, "shift", "shifts", emptyText);
		else filterStatus.clear();
		if (focusKey === null) return;
		const same = buttons.find((control) => control.dataset.clmPwShift === focusKey || control.dataset.clmPwFilter === focusKey);
		(same || buttons.find((control) => control.dataset.clmPwFilter === filter))?.focus?.({ preventScroll: true });
	}

	/** True when the refusal ended this view or the connection; it has been said then. */
	async function ended(error) {
		if (typeof error?.code === "string" && error.code.replace(/^clm_/, "") === "public_witnessing_not_approved") {
			clear();
			notApproved(error.serverMessage || "You are no longer approved for public witnessing.");
			return true;
		}
		return failed(error);
	}

	async function load({ quiet = false } = {}) {
		// A booking on its way reads the list again itself.
		if (busy) return false;
		const asked = ++generation;
		if (bundle === null) container.replaceChildren(overviewNode(doc, "p", "clm-empty-state", "Loading public witnessing shifts…"));
		try {
			const answer = parsePublicWitnessing(await request("GET", "public-witnessing", null));
			if (asked !== generation) return false;
			const active = doc.activeElement;
			const pressed = buttons.find((control) => control === active);
			take(answer);
			draw(pressed ? pressed.dataset.clmPwShift || pressed.dataset.clmPwFilter : null);
			return true;
		} catch (error) {
			if (asked !== generation || await ended(error) || asked !== generation) return false;
			const text = "The public witnessing shifts could not be loaded. Check your connection and try again.";
			if (bundle === null) renderLoadErrorState(container, text, () => load(), { doc, focusAlert: !quiet });
			else if (!quiet) say(text, "error", true);
			return false;
		}
	}

	async function send(shift, action, body, opener) {
		if (busy) return;
		busy = true;
		const asked = ++generation;
		for (const control of buttons) control.disabled = true;
		opener.textContent = action === "book" ? "Booking…" : "Cancelling…";
		let refused = null;
		try {
			const answer = await request("POST", `public-witnessing/shifts/${encodeURIComponent(shift.shiftId)}/${action}`, { date: shift.date, ...body });
			if (asked !== generation) return;
			const updated = answer?.shift ? parsePublicWitnessingShift(answer.shift) : null;
			// The other shifts at that time change with it, so the list is read again below.
			take({ ...bundle, shifts: bundle.shifts.flatMap((item) => (witnessingKey(item) !== witnessingKey(shift) ? [item] : (updated === null ? [] : [updated]))) });
			say(action === "book" ? `You are booked: ${what(shift)}.` : `Your booking is cancelled: ${what(shift)}.`, "success");
		} catch (error) {
			if (asked !== generation) return;
			refused = error;
		} finally {
			busy = false;
		}
		if (refused !== null) {
			if (await ended(refused) || asked !== generation) return;
			draw(witnessingKey(shift));
			if (typeof refused.code === "string" && refused.code.replace(/^clm_/, "") === "public_witnessing_away") {
				askAboutAway(shift, buttons.find((control) => control.dataset.clmPwShift === witnessingKey(shift)) || opener);
				return;
			}
			say(refused instanceof Error && refused.message ? refused.message : "The change could not be saved.", "error", true);
			if (refused.status === 409) await load({ quiet: true });
			return;
		}
		draw(witnessingKey(shift));
		await load({ quiet: true });
	}

	function askAboutAway(shift, opener) {
		confirm({
			title: "Book during your away dates?",
			body: `${what(shift)}.\n\n${WITNESSING_AWAY_TEXT} You can still book the shift.`,
			confirmLabel: "Book anyway",
			danger: false,
			opener,
		}, () => send(shift, "book", { awayConfirmed: true }, opener));
	}

	function askToBook(shift, opener) {
		if (busy) return;
		if (shift.away) askAboutAway(shift, opener);
		else send(shift, "book", {}, opener);
	}

	function askToCancel(shift, opener) {
		if (busy) return;
		const late = shift.lateToCancel
			? `\n\nThe shift starts in less than ${bundle.lateNoticeHours} hours. The Service Overseer and the Coordinator will be told that your place is free.`
			: "";
		confirm({
			title: "Cancel your booking?",
			body: `${what(shift)}.${late}`,
			confirmLabel: "Cancel my booking",
			danger: true,
			opener,
		}, () => send(shift, "cancel", {}, opener));
	}

	/** Takes everything off the page; an answer still on its way is not drawn. */
	function clear() {
		generation += 1;
		busy = false;
		bundle = null;
		filter = "all";
		buttons = [];
		filterStatus.clear();
		container.replaceChildren();
	}

	return Object.freeze({ load, clear });
}

export const SPECIAL_EVENT_TYPES = Object.freeze([
	"assembly",
	"convention",
	"circuit-visit",
	"memorial",
	"branch-visit",
	"other",
]);
export const SPECIAL_EVENT_LABELS = Object.freeze({
	assembly: "Assembly",
	convention: "Convention",
	"circuit-visit": "Circuit Overseer visit",
	memorial: "Memorial",
	"branch-visit": "Special branch visit streaming",
	other: "Special event",
});
export const SPECIAL_EVENT_MAX_EVENTS = 200;
export const SPECIAL_EVENT_OVERVIEW_DAYS = 180;
export const SPECIAL_EVENT_OVERVIEW_MAX = 24;
export const SPECIAL_EVENT_SCHEDULE_MAX = 60;
export const SPECIAL_EVENT_LABEL_LIMIT = 190;
// Events::NOTES_MAX: what a save allows and what the Pi import may have stored.
export const SPECIAL_EVENT_NOTES_LIMIT = 2000;
export const SPECIAL_EVENT_CIRCUIT_OVERSEER_LIMIT = 190;
export const SPECIAL_EVENT_SERVICE_TALK_LIMIT = 500;
export const SPECIAL_EVENT_CLOSING_SONG_MAX = 999;

export function specialEventTypeLabel(type) {
	return Object.prototype.hasOwnProperty.call(SPECIAL_EVENT_LABELS, type)
		? SPECIAL_EVENT_LABELS[type]
		: "Special event";
}

function publicSpecialEvent(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid special event.");
	if (typeof raw.id !== "string" || !ID_PATTERN.test(raw.id)) throw new Error("Invalid special event.");
	if (!isValidIsoDate(raw.startDate) || !isValidIsoDate(raw.endDate) || raw.endDate < raw.startDate) {
		throw new Error("Invalid special event dates.");
	}
	const type = typeof raw.type === "string" && SPECIAL_EVENT_TYPES.includes(raw.type) ? raw.type : "other";
	return Object.freeze({
		id: raw.id,
		type,
		label: overviewExtraText(raw.label, SPECIAL_EVENT_LABEL_LIMIT),
		startDate: raw.startDate,
		endDate: raw.endDate,
		...specialEventCancels(raw),
	});
}

/** Which meetings an event cancels; null from a plugin that leaves it to the event's type (before schema 1.0.85). */
function specialEventCancels(raw) {
	const flag = (value) => (typeof value === "boolean" ? value : null);
	return { cancelsMidweek: flag(raw.cancelsMidweek), cancelsWeekend: flag(raw.cancelsWeekend) };
}

/** "Cancels both meetings", "Cancels the midweek meeting", or "" for an event that cancels none or does not say. */
export function specialEventCancelsText(event) {
	if (event?.cancelsMidweek === true && event.cancelsWeekend === true) return "Cancels both meetings";
	if (event?.cancelsMidweek === true) return "Cancels the midweek meeting";
	return event?.cancelsWeekend === true ? "Cancels the weekend meeting" : "";
}

/** The line of an event's card that says which meetings it cancels, or none. */
function specialEventCancelsLines(doc, event) {
	const text = specialEventCancelsText(event);
	return text ? [overviewNode(doc, "p", "clm-help", text)] : [];
}

/**
 * Upcoming congregation special events from GET /assignments (specialEvents):
 * overlapping [today, today + 180 days], without private notes. Absent before plugin 0.1.234: none.
 */
export function parseOverviewSpecialEvents(response, today) {
	if (!isValidIsoDate(today)) return Object.freeze([]);
	const horizon = shiftIsoDate(today, SPECIAL_EVENT_OVERVIEW_DAYS);
	const raw = response && typeof response === "object" ? response.specialEvents : undefined;
	return overviewExtraItems(
		raw,
		(entry) => {
			const parsed = publicSpecialEvent(entry);
			if (parsed.endDate < today || parsed.startDate > horizon) throw new Error("Out of range special event.");
			return parsed;
		},
		(event) => event.id,
		(event) => event.startDate,
		(left, right) => left.endDate.localeCompare(right.endDate) || left.id.localeCompare(right.id),
		SPECIAL_EVENT_OVERVIEW_MAX
	);
}

/** The Overview's "Special events" section, or null when there are none. */
export function specialEventsSection(doc, events) {
	if (!Array.isArray(events) || events.length === 0) return null;
	return overviewExtraSection(
		doc,
		"clm-special-events-title",
		"Special events",
		events.map((event, index) => {
			const article = overviewNode(doc, "article", "clm-assignment-card clm-assignment-card--active");
			const titleId = `clm-special-event-${index}`;
			article.setAttribute("aria-labelledby", titleId);
			const title = overviewNode(doc, "h3", "clm-assignment-title", event.label);
			title.id = titleId;
			article.append(
				overviewNode(doc, "p", "clm-assignment-date", groupVisitDateRangeText(event.startDate, event.endDate)),
				overviewNode(doc, "p", "clm-assignment-category", specialEventTypeLabel(event.type)),
				title,
				...specialEventCancelsLines(doc, event)
			);
			return article;
		})
	);
}

/** Public special events from GET /schedule (specialEvents), never carrying notes. */
export function parseScheduleSpecialEvents(raw) {
	if (!Array.isArray(raw)) return Object.freeze([]);
	const seen = new Set();
	const items = [];
	for (const entry of raw.slice(0, OVERVIEW_EXTRA_SCAN_LIMIT)) {
		let parsed;
		try {
			parsed = publicSpecialEvent(entry);
		} catch {
			continue;
		}
		if (seen.has(parsed.id)) continue;
		seen.add(parsed.id);
		items.push(parsed);
	}
	items.sort((a, b) => a.startDate.localeCompare(b.startDate) || a.endDate.localeCompare(b.endDate) || a.id.localeCompare(b.id));
	return Object.freeze(items.slice(0, SPECIAL_EVENT_SCHEDULE_MAX));
}

/** Special events overlapping one Monday–Sunday week, or all loaded events when weekStart is null. */
export function specialEventsForWeek(scheduleOrEvents, weekStart = null) {
	const events = Array.isArray(scheduleOrEvents)
		? scheduleOrEvents
		: (Array.isArray(scheduleOrEvents?.specialEvents) ? scheduleOrEvents.specialEvents : []);
	if (weekStart === null) return Object.freeze([...events]);
	const start = scheduleWeekStart(weekStart);
	const end = shiftIsoDate(start, 6);
	return Object.freeze(events.filter((event) => event.endDate >= start && event.startDate <= end));
}

/**
 * Inline Schedule banners for special events overlapping the displayed week(s):
 * each a section named by its h2 title, at the level of the Schedule's own sections.
 */
export function specialEventsWeekBanners(doc, events) {
	if (!Array.isArray(events) || events.length === 0) return [];
	return events.map((event, index) => {
		const banner = doc.createElement("section");
		banner.className = "clm-app-card clm-special-event-banner";
		banner.dataset.clmSpecialEventId = event.id;
		const titleId = `clm-special-event-banner-${index}`;
		banner.setAttribute("aria-labelledby", titleId);
		const title = overviewNode(doc, "h2", "clm-assignment-title", event.label);
		title.id = titleId;
		banner.append(
			overviewNode(doc, "p", "clm-assignment-category", specialEventTypeLabel(event.type)),
			title,
			overviewNode(doc, "p", "clm-help", groupVisitDateRangeText(event.startDate, event.endDate)),
			...specialEventCancelsLines(doc, event)
		);
		return banner;
	});
}

/*
 * The Overview as one look at what is next: a navy header with the person's next
 * part, what is still to be done, and one list of everything coming up. Android
 * has the same (OverviewTimeline.kt), with the same words.
 */

/**
 * The person's next part: the first one from today on that still goes ahead, or null. Of two on
 * one day it is the one WordPress lists first, as on Android.
 */
export function overviewNextPart(overview) {
	const items = Array.isArray(overview?.items) ? overview.items : [];
	return items
		.filter((item) => item.status === "active" && item.bucket !== "past")
		.sort((left, right) => left.occurrenceDate.localeCompare(right.occurrenceDate))[0] ?? null;
}

/** How far off a day is: "today", "tomorrow" or "in 2 days". Nothing for a day that has gone. */
export function daysAwayText(today, date) {
	if (!isValidIsoDate(today) || !isValidIsoDate(date) || date < today) return "";
	const days = Math.round((Date.parse(`${date}T00:00:00Z`) - Date.parse(`${today}T00:00:00Z`)) / 86_400_000);
	if (days === 0) return "today";
	return days === 1 ? "tomorrow" : `in ${days} days`;
}

/** "Thursday 14 January, in 2 days". */
export function overviewDateLine(today, date) {
	return [overviewSiteDate(date), daysAwayText(today, date)].filter(Boolean).join(", ");
}

function overviewDayAndMonth(value) {
	try {
		return new Intl.DateTimeFormat(undefined, { day: "numeric", month: "long", timeZone: "UTC" })
			.format(new Date(`${value}T12:00:00Z`));
	} catch {
		return value;
	}
}

/** The talk of a person's own talk item ("talk:{talk}:{role}"), or null for any other item. */
function overviewOwnTalkId(item) {
	return /^(?:public_)?talk:([A-Za-z0-9_-]{1,64}):[A-Za-z0-9_-]+$/.exec(item.id)?.[1] ?? null;
}

/** The title WordPress gives a part in a public talk while the talk itself has none. */
const PUBLIC_TALK_WITHOUT_TITLE = "Public talk";

/** The roles that only a livestream from the branch office has: how one of the person's own parts is known to be in one. */
const LIVESTREAM_ITEM_ROLES = Object.freeze(["opening_prayer", "closing_prayer"]);

/**
 * The words a part of the person's own is called by on the Overview: the item with its title and
 * roleLabel as they are to be read. A part in a public talk that somebody else gives (chairman,
 * Watchtower reader, hospitality host) is called by what the person does, because the talk's title
 * would read as a talk of their own: the role is the title, and "Public talk: Why Pray?" stands
 * where the role stood. While the talk has no title, that is the role as well, which every place
 * leaves out beside the same title. A prayer of a livestream says "Livestream: Special program"
 * there, since nobody gives a talk that day. The speaker's own talk, one he gives in another congregation,
 * the Watchtower study somebody conducts and every other part stay as WordPress sends them.
 */
export function overviewOwnPart(item) {
	const byRole = item.type === "public_talk" && !["speaker", "away_speaker", "watchtower_conductor"].includes(item.role) && !item.id.startsWith("away-talk:");
	if (!byRole) return item;
	const talkTitle = item.title.trim();
	const about = LIVESTREAM_ITEM_ROLES.includes(item.role) ? "Branch programme" : "Public talk";
	return Object.freeze({
		...item,
		title: item.roleLabel,
		roleLabel: talkTitle === "" || talkTitle === PUBLIC_TALK_WITHOUT_TITLE ? item.roleLabel : `${about}: ${talkTitle}`,
	});
}

/** Whether hospitality for the speaker is something to show: an offer to make, or an answer. */
function overviewHasHospitality(talk) {
	const hospitality = talk?.hospitality;
	return Boolean(hospitality)
		&& (hospitality.mine || hospitality.arranged || hospitality.canOffer || hospitality.groups.length > 0);
}

// On one day: a week that begins with it, what the whole congregation goes to, then the meetings
// for field service, the shifts the person booked, and their own parts.
const COMING_UP_ORDER = Object.freeze(["hallDuty", "event", "meeting", "witnessing", "part", "talk", "groupVisit", "visit"]);

/** How many rows Coming up shows at first; the person's own ones can make it more (overviewFirstRows). */
export const COMING_UP_FIRST = 5;

/**
 * Everything coming up for this person, by date and each thing once:
 *
 *  - the next part is in the header, so it is not here;
 *  - the person's own part in the congregation's next public talk is that talk's row (ownParts).
 *    When it is the next part, the talk stays only for its hospitality;
 *  - what lasts several days, a week of hall cleaning too, counts from its first day still to
 *    come, and a shepherding visit without a date comes last.
 *
 * Each entry has a kind, a key that lasts from one drawing to the next, its date (null without
 * one) and what it is about (source; a part as overviewOwnPart words it). hallDutyWeeks are
 * ownHallDutyWeeks'.
 */
export function overviewComingUp({
	overview,
	nextPart = overviewNextPart(overview),
	nextPublicTalk = null,
	fieldServiceMeetings = [],
	groupVisits = [],
	specialEvents = [],
	shepherdingVisits = [],
	hallDutyWeeks = [],
	witnessingShifts = [],
} = {}) {
	const today = overview?.today ?? "";
	const entries = [];
	const add = (kind, id, date, source, ownParts = []) => {
		entries.push(Object.freeze({ kind, key: `${kind}:${id}`, date, source, ownParts: Object.freeze(ownParts) }));
	};
	const items = (Array.isArray(overview?.items) ? overview.items : [])
		.filter((item) => item.bucket !== "past" && item.id !== nextPart?.id);
	const talk = nextPublicTalk && nextPublicTalk.date >= today ? nextPublicTalk : null;
	const inTalk = (item) => talk !== null && overviewOwnTalkId(item) === talk.id && item.occurrenceDate === talk.date;
	for (const item of items) {
		if (!inTalk(item)) add("part", item.id, item.occurrenceDate, overviewOwnPart(item));
	}
	if (talk) {
		const ownParts = items.filter(inTalk);
		if (ownParts.length > 0 || !nextPart || !inTalk(nextPart) || overviewHasHospitality(talk)) {
			add("talk", talk.id, talk.date, talk, ownParts);
		}
	}
	for (const meeting of fieldServiceMeetings) {
		if (meeting.date >= today) add("meeting", meeting.key, meeting.date, meeting);
	}
	// By date and time, as parseOverviewWitnessingShifts sorts them.
	for (const shift of witnessingShifts) {
		if (shift.date >= today) add("witnessing", witnessingKey(shift), shift.date, shift);
	}
	for (const [kind, ranges] of [["groupVisit", groupVisits], ["event", specialEvents]]) {
		for (const range of ranges) {
			if (range.endDate >= today) add(kind, range.id, range.startDate > today ? range.startDate : today, range);
		}
	}
	for (const visit of shepherdingVisits) {
		if (visit.visitDate === null || visit.visitDate >= today) add("visit", visit.id, visit.visitDate, visit);
	}
	for (const week of hallDutyWeeks) add("hallDuty", week.weekStart, week.weekStart > today ? week.weekStart : today, week);
	return Object.freeze(entries.sort((left, right) => (
		(left.date ?? "9999-12-31").localeCompare(right.date ?? "9999-12-31")
		|| COMING_UP_ORDER.indexOf(left.kind) - COMING_UP_ORDER.indexOf(right.kind)
	)));
}

/** Whether an entry of overviewComingUp has a part of the person's own in it. */
function comingUpHasOwnPart({ kind, ownParts }) {
	return kind === "part" || ownParts.length > 0;
}

/** Whether an entry of overviewComingUp is a field service meeting the person conducts, and it takes place. */
function comingUpIsConducted({ kind, source }) {
	return kind === "meeting" && source.youConduct === true && source.status !== "cancelled";
}

/** Whether its day has the dark tile: a part of the person's own, a meeting they conduct, or a shift they booked. */
function comingUpIsTheirs(entry) {
	return comingUpHasOwnPart(entry) || comingUpIsConducted(entry) || entry.kind === "witnessing";
}

/**
 * Whether an entry of overviewComingUp is something the person has to do or be at: a part,
 * hospitality that is theirs, their group's week of hall cleaning, a field service meeting they
 * conduct, a public witnessing shift they booked, or a visit with a date.
 */
function isOwnComingUp(entry) {
	const { kind, date, source } = entry;
	return comingUpIsTheirs(entry)
		|| kind === "hallDuty"
		|| (kind === "talk" && source.hospitality?.mine === true)
		|| (kind === "visit" && date !== null);
}

/**
 * What Coming up shows before "See all" is pressed, from the entries of overviewComingUp and in
 * their order: the first five, and never without the person's own (isOwnComingUp): all of it up to
 * the end of this week, and the next part where no header has it (on an administrator's Overview).
 * leftOut says whether "See all" has anything to add.
 */
export function overviewFirstRows(entries, overview) {
	const weekEnd = isValidIsoDate(overview?.today) ? shiftIsoDate(scheduleWeekStart(overview.today), 6) : "";
	const nextPart = overviewNextPart(overview);
	const rows = entries.filter((entry, index) => {
		if (index < COMING_UP_FIRST) return true;
		if (!isOwnComingUp(entry)) return false;
		if (entry.date <= weekEnd) return true;
		return nextPart !== null && [entry.source, ...entry.ownParts].some((part) => part.id === nextPart.id);
	});
	return Object.freeze({ rows: Object.freeze(rows), leftOut: rows.length < entries.length });
}

/**
 * The words of the header when the person has no next part, from the entries of overviewComingUp:
 * { eyebrow, title, line }. A week of hall cleaning stands there instead, because a reminder may
 * have brought them here for it. That nothing is assigned is said only when nothing is: a part
 * that was cancelled is still in the list, a field service meeting may be theirs to conduct, and
 * they may have booked a public witnessing shift.
 */
export function overviewHeaderWithoutPart(entries) {
	const duty = entries.find((entry) => entry.kind === "hallDuty");
	if (duty) {
		const { title, line } = overviewRowText(duty);
		return Object.freeze({ eyebrow: "Coming up for you", title, line });
	}
	return Object.freeze({
		eyebrow: "Your next part",
		title: "Nothing coming up",
		line: entries.some(comingUpIsTheirs)
			? ""
			: "Nothing is assigned to you so far. Later weeks may not be scheduled yet.",
	});
}

/** What a part's title leaves out: the role, the group of a service assignment, the classroom, the student's study point. */
export function overviewPartDetails(item) {
	const details = [];
	if (item.roleLabel.trim().toLowerCase() !== item.title.trim().toLowerCase()) details.push(item.roleLabel);
	if (item.contextLabel) {
		if (item.type === "service") details.push(item.contextLabel);
		// "Midweek meeting · Auxiliary classroom 1"
		else if (item.contextLabel.includes(" · ")) details.push(item.contextLabel.slice(item.contextLabel.indexOf(" · ") + 3));
	}
	if (item.studyPoint) details.push(`Study point: ${item.studyPoint}`);
	return details;
}

/** What is different about a part: "Cancelled", "Moved from 7 January", "Needs review". */
export function overviewPartFlags(item) {
	const flags = [];
	if (item.status === "cancelled") flags.push("Cancelled");
	if (item.status === "needs_review") flags.push("Needs review");
	if (item.rescheduled) flags.push(item.previousDate ? `Moved from ${overviewDayAndMonth(item.previousDate)}` : "Moved");
	if (item.circuitVisit) flags.push("Circuit overseer visit");
	return flags;
}

/**
 * The line of the public talk's row. With a part of the person's own in it the talk's title comes
 * last, since the row's title names only the speaker: "Your part, Speaker · Why Pray?". So does a
 * livestream's: "Your part, Opening prayer · Special program".
 */
function overviewTalkLine(entry, offline) {
	const talk = entry.source;
	const hospitality = talk.hospitality;
	const talkTitle = talk.title.trim();
	let answer = "";
	if (hospitality?.mine) {
		// A host's own part says it already.
		if (!entry.ownParts.some((item) => item.role === "hospitality_host")) answer = "You are providing hospitality";
	} else if (!offline && hospitality?.canOffer && !hospitality.arranged) {
		// Only WordPress can take an offer, so a saved copy does not ask for one.
		answer = "Offer hospitality";
	}
	if (entry.ownParts.length === 0) return answer || talkTitle || "Title to be announced";
	const own = ["Your part", ...new Set(entry.ownParts.map((item) => item.roleLabel)), answer].filter(Boolean).join(", ");
	return talkTitle ? `${own} · ${talkTitle}` : own;
}

/**
 * The words of one Coming up row: its title, the line under it, what is different about it
 * (flags), whether it is the person's own part, and its tile: a day ({ weekday, day }) or an
 * icon ({ icon: "cleaning" | "gardening" | "visit" }). label is the whole row for a screen reader, and starts
 * with the words on it. A day in another month says so, since the tile has no month.
 */
export function overviewRowText(entry, { today = "", offline = false } = {}) {
	const { kind, date, source } = entry;
	let title;
	let line;
	let flags = [];
	let icon = "";
	if (kind === "part") {
		title = source.title;
		line = ["Your part", ...overviewPartDetails(source)].join(", ");
		flags = overviewPartFlags(source);
	} else if (kind === "talk") {
		const speaker = source.speakerName.trim();
		title = source.livestream ? "Branch programme" : speaker ? `Public talk: ${speaker}` : "Public talk";
		line = overviewTalkLine(entry, offline);
		flags = [...new Set(entry.ownParts.flatMap(overviewPartFlags))];
	} else if (kind === "meeting") {
		title = "Field service meeting";
		const type = source.type && source.type !== "midweek" ? FIELD_SERVICE_MEETING_TYPE_LABELS[source.type] : null;
		line = [comingUpIsConducted(entry) ? "You conduct" : "", siteTimeText(source.startTime), type, source.groupName].filter(Boolean).join(", ");
		if (source.status === "cancelled") flags = ["Cancelled"];
	} else if (kind === "witnessing") {
		title = "Public witnessing";
		line = `${witnessingTimesText(source)}, ${source.locationName}`;
		if (source.away) flags = ["During your away dates"];
	} else if (kind === "groupVisit") {
		title = "Service Overseer visit";
		line = [source.groupName, source.startDate === source.endDate ? "" : overviewRangeWithoutYear(source.startDate, source.endDate)]
			.filter(Boolean).join(", ");
		if (source.status === "postponed") flags = ["Postponed"];
	} else if (kind === "event") {
		title = source.label;
		const type = specialEventTypeLabel(source.type);
		const about = [
			type.toLowerCase() === source.label.trim().toLowerCase() ? "" : type,
			source.startDate === source.endDate ? "" : overviewRangeWithoutYear(source.startDate, source.endDate),
		].filter(Boolean).join(", ");
		line = [about, specialEventCancelsText(source)].filter(Boolean).join(" · ");
	} else if (kind === "visit") {
		title = `Visit to ${source.householdName}`;
		line = [source.visitDate ? "" : "No date yet", shepherdingCompanionsText(source.otherVisitors)].filter(Boolean).join(", ");
		if (source.status === "postponed") flags = ["Postponed"];
		if (!source.visitDate) icon = "visit";
	} else {
		title = source.duties.length > 1
			? "Hall cleaning and gardening"
			: source.duties[0] === "gardening" ? "Gardening" : "Hall cleaning";
		line = `Your group, ${source.nextWeek ? "next week" : "this week"}`;
		icon = source.duties.length === 1 && source.duties[0] === "gardening" ? "gardening" : "cleaning";
	}
	const isRange = (kind === "event" || kind === "groupVisit") && source.startDate !== source.endDate;
	// The label ends in the whole date, so it does not say the day of another month too.
	const label = [title, line, ...flags, icon ? "" : overviewSiteDate(date)].filter(Boolean).join(", ");
	if (!icon && !isRange && isValidIsoDate(today) && date.slice(0, 7) !== today.slice(0, 7)) {
		line = [line, overviewDayAndMonth(date)].filter(Boolean).join(", ");
	}
	return Object.freeze({
		title,
		line,
		flags: Object.freeze(flags),
		own: comingUpIsTheirs(entry),
		tile: Object.freeze(icon ? { icon } : overviewDayTile(date)),
		label,
	});
}

function overviewDayTile(date) {
	let weekday = "";
	try {
		weekday = new Intl.DateTimeFormat(undefined, { weekday: "short", timeZone: "UTC" }).format(new Date(`${date}T12:00:00Z`));
	} catch {
		// The day of the month alone.
	}
	return { weekday, day: String(Number(date.slice(8, 10))) };
}

/** The months still to be reported in GET reports' answer, for the person and those he sends for. */
function reportsNotSent(reports) {
	const people = Array.isArray(reports?.people) ? reports.people : [];
	return people.flatMap((person) => person.reports
		.filter((entry) => entry.report === null && entry.due)
		.map((entry) => ({ person, year: entry.year, month: entry.month })))
		.sort((left, right) => left.year - right.year || left.month - right.month);
}

/** The reports still to be sent as a sentence, as on Android, or null when there are none. */
export function monthlyReportPromptText(reports) {
	const asked = reportsNotSent(reports);
	if (asked.length === 0) return null;
	const months = [...new Set(asked.map(({ year, month }) => `${SCHEDULE_MONTHS[month - 1]} ${year}`))].join(" and ");
	if (asked.every(({ person }) => person.isSelf)) {
		return asked.length === 1
			? `Your report for ${months} has not been sent yet.`
			: `Your reports for ${months} have not been sent yet.`;
	}
	return asked.length === 1
		? `${asked[0].person.displayName}’s report for ${months} has not been sent yet.`
		: `${asked.length} reports for ${months} have not been sent yet.`;
}

/**
 * The same as a row: { title: "December report", line: "Not sent yet", label }, or null. The line
 * names the person when it is somebody else's report, and counts when there are several.
 */
export function monthlyReportRow(reports) {
	const asked = reportsNotSent(reports);
	const sentence = monthlyReportPromptText(reports);
	if (sentence === null) return null;
	const months = [...new Set(asked.map(({ month }) => SCHEDULE_MONTHS[month - 1]))].join(" and ");
	const title = `${months} ${asked.length === 1 ? "report" : "reports"}`;
	const own = asked.every(({ person }) => person.isSelf);
	const line = own
		? "Not sent yet"
		: asked.length === 1 ? `${asked[0].person.displayName}, not sent yet` : `${asked.length} not sent yet`;
	return Object.freeze({ title, line, label: accessibleLabel(title, sentence) });
}

/**
 * A pioneer's hours this month for their row on More ("32 of 50"), from GET pioneer-hours as
 * WordPress sent it and counted as on Android's goal card: a regular pioneer's time with the
 * credit time that counts, an auxiliary pioneer's time in the ministry against the hours chosen
 * for the month. A special pioneer or field missionary has no goal: "32 h", or "32 h, credit 8 h".
 * "" when the answer does not say, or an auxiliary pioneer has no approved month now.
 */
export function pioneerMonthText(raw) {
	const auxiliary = raw?.mode === "auxiliary";
	const totals = raw?.mode === "totals";
	if (raw?.contractVersion !== 1 || raw.eligible !== true || !isValidIsoDate(raw.today) || !Array.isArray(raw.months)) return "";
	if (!auxiliary && !totals && raw.mode !== undefined && raw.mode !== "regular") return "";
	const month = raw.months.find((entry) => entry?.year === Number(raw.today.slice(0, 4)) && entry.month === Number(raw.today.slice(5, 7)));
	if (!month || (auxiliary && month.approved !== true)) return "";
	if (totals) {
		if (![month.minutes, month.creditMinutes].every((value) => Number.isInteger(value) && value >= 0)) return "";
		const credit = month.creditMinutes >= 60 ? `, credit ${Math.floor(month.creditMinutes / 60)} h` : "";
		return `${Math.floor(month.minutes / 60)} h${credit}`;
	}
	const goal = auxiliary ? month.goalHours ?? raw.monthGoalHours : raw.monthGoalHours;
	const minutes = auxiliary || raw.allowCredit === false ? month.minutes : month.minutes + month.creditMinutes;
	if (!Number.isInteger(goal) || goal < 1 || !Number.isInteger(minutes) || minutes < 0) return "";
	return `${Math.floor(minutes / 60)} of ${goal}`;
}

/*
 * The parts the Overview and More are drawn with, for the participant and the
 * administrator web app (styled in participant-web-app.css). The header must be
 * a direct child of the page's content, and first in it: the top bar is navy
 * only then.
 */
const OVERVIEW_ICON_PATHS = Object.freeze({
	report: "M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2M9 5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2M9 5h6M9 12h6M9 16h4",
	notice: "M5 4h14a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H8l-4 4V5a1 1 0 0 1 1-1ZM8 9h8M8 13h5",
	cleaning: "m20 4-6.5 6.5M9.5 8.5l6 6M8.5 9.5 3 13c1 4.5 3.5 7 8 8l3.5-5.5ZM7 17l2.5-2.5",
	gardening: "M20 4C9 4 5 8.5 5 13.5A5.5 5.5 0 0 0 10.5 19C16.5 19 20 14 20 4ZM4 21c2-5 5.5-8.5 10-10.5",
	visit: "M3 11 12 4l9 7M5.5 9.5V20h13V9.5M10 20v-5.5h4V20",
	document: "M14 3H7a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h10a1 1 0 0 0 1-1V7ZM14 3v4h4M9 12h6M9 16h6",
	picture: "M5 4h14a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1ZM4 17l5-5 4 4 2.5-2.5L20 18M15.5 8.5h.01",
});

/** One of the line icons of the rows, or an empty text where there are none (a test's document). */
export function overviewIcon(doc, name, className = "clm-row-icon") {
	const path = OVERVIEW_ICON_PATHS[name];
	if (!path || typeof doc.createElementNS !== "function") return "";
	const svg = doc.createElementNS("http://www.w3.org/2000/svg", "svg");
	svg.setAttribute("class", className);
	svg.setAttribute("viewBox", "0 0 24 24");
	svg.setAttribute("aria-hidden", "true");
	const line = doc.createElementNS("http://www.w3.org/2000/svg", "path");
	for (const [key, value] of [["fill", "none"], ["stroke", "currentColor"], ["stroke-width", "2"], ["stroke-linecap", "round"], ["stroke-linejoin", "round"], ["d", path]]) {
		line.setAttribute(key, value);
	}
	svg.appendChild(line);
	return svg;
}

/** The navy header: a few words, one title, the lines under it and its buttons. */
export function overviewHero(doc, { eyebrow, title, lines = [], actions = [] }) {
	const hero = overviewNode(doc, "section", "clm-hero");
	hero.setAttribute("aria-labelledby", "clm-hero-eyebrow");
	const heading = overviewNode(doc, "h2", "clm-hero-eyebrow", eyebrow);
	heading.id = "clm-hero-eyebrow";
	hero.append(heading, overviewNode(doc, "p", "clm-hero-title", title));
	for (const line of lines) hero.append(overviewLine(doc, "p", "clm-hero-line", line));
	if (actions.length > 0) {
		const row = overviewNode(doc, "div", "clm-hero-actions");
		row.append(...actions);
		hero.append(row);
	}
	return hero;
}

/** A section of the Overview: its heading, what stands beside it (a button or a few words), and the rest. */
export function overviewSection(doc, { id, title, beside = null, children = [] }) {
	const section = overviewNode(doc, "section", "clm-overview-section");
	section.setAttribute("aria-labelledby", id);
	const heading = overviewNode(doc, "h2", "clm-overview-heading", title);
	heading.id = id;
	const head = overviewNode(doc, "div", "clm-overview-head");
	head.append(heading, ...(beside ? [beside] : []));
	section.append(head, ...children);
	return section;
}

/**
 * One row of a card: a button with its tile (an icon, a day or a number), its title, the line
 * under it and what is different about it. tone is "own" (navy), "amber" or nothing. label is read
 * instead of the words, so it must start with the title.
 */
export function overviewRow(doc, { title, line = "", flags = [], tile = {}, tone = "", label = "", onClick = null }) {
	const button = overviewNode(doc, "button", "clm-row");
	button.type = "button";
	const front = overviewNode(doc, "span", `clm-row-tile${tone ? ` clm-row-tile--${tone}` : ""}`);
	front.setAttribute("aria-hidden", "true");
	if (tile.icon) {
		front.append(overviewIcon(doc, tile.icon));
	} else if (tile.day !== undefined) {
		front.append(
			overviewNode(doc, "span", "clm-row-tile-weekday", tile.weekday),
			overviewNode(doc, "span", "clm-row-tile-day", tile.day)
		);
	} else {
		front.textContent = String(tile.count ?? "");
	}
	const words = overviewNode(doc, "span", "clm-row-text");
	words.append(overviewNode(doc, "span", "clm-row-title", title));
	if (line) words.append(overviewLine(doc, "span", "clm-row-line", line));
	for (const flag of flags) words.append(overviewLine(doc, "span", "clm-row-flag", flag));
	button.append(front, words);
	button.setAttribute("aria-label", label || [title, tile.count, line, ...flags].filter((part) => part !== undefined && part !== "").join(", "));
	if (onClick) button.addEventListener("click", () => onClick(button));
	return button;
}

/** The card the rows stand in. */
export function overviewRowList(doc, rows) {
	const list = overviewNode(doc, "ul", "clm-row-list");
	// Safari drops a list without bullets from VoiceOver unless it says it is one.
	list.setAttribute("role", "list");
	for (const row of rows) {
		const item = overviewNode(doc, "li");
		item.append(...(Array.isArray(row) ? row : [row]));
		list.append(item);
	}
	return list;
}

/**
 * The More page: headings over cards of rows. Each group is { title, rows }; each row is
 * { target, label, status, amber, icon, onClick }. A status is only given when it is known, and
 * never holds a name. icon is a node, or nothing.
 */
export function moreMenuGroups(doc, groups) {
	const menu = overviewNode(doc, "div", "clm-more-groups");
	for (const [index, group] of groups.filter(({ rows }) => rows.length > 0).entries()) {
		const section = overviewNode(doc, "section", "clm-more-group");
		const heading = overviewNode(doc, "h2", "clm-more-heading", group.title);
		heading.id = `clm-more-group-${index}`;
		section.setAttribute("aria-labelledby", heading.id);
		const card = overviewNode(doc, "div", "clm-more-card");
		for (const row of group.rows) {
			const item = overviewNode(doc, "button", "clm-more-item");
			item.type = "button";
			item.dataset.clmMoreTarget = row.target;
			if (row.icon) item.append(row.icon);
			const words = overviewNode(doc, "span", "clm-more-item-text");
			words.append(overviewNode(doc, "span", "clm-more-item-label", row.label));
			if (row.status) {
				words.append(overviewNode(doc, "span", `clm-more-status${row.amber ? " clm-more-status--amber" : ""}`, row.status));
				item.setAttribute("aria-label", `${row.label}, ${row.status}`);
			}
			// The arrow is drawn by the stylesheet, as the one of the Overview's rows is.
			const chevron = overviewNode(doc, "span", "clm-more-item-chevron");
			chevron.setAttribute("aria-hidden", "true");
			item.append(words, chevron);
			item.addEventListener("click", () => row.onClick(item));
			card.append(item);
		}
		section.append(heading, card);
		menu.append(section);
	}
	return menu;
}

// The colours of the bar at the top of the page (participant-web-app.css), for the phone's own bar over it.
const BROWSER_BAR_COLOURS = Object.freeze({
	navy: Object.freeze({ light: "#0e4c8a", dark: "#0d3b60" }),
	bar: Object.freeze({ light: "#e4ebf4", dark: "#22303f" }),
});

/**
 * Gives the phone's own bar the colour of the page's top bar: "navy" over the Overview's header,
 * "bar" on the other pages, and "" for the colour the page came with (not connected).
 */
export function matchBrowserBar(doc, header) {
	for (const meta of doc.querySelectorAll?.('meta[name="theme-color"]') ?? []) {
		if (!meta.dataset) continue;
		meta.dataset.clmPageColour ??= meta.getAttribute("content") ?? "";
		const mode = (meta.getAttribute("media") ?? "").includes("dark") ? "dark" : "light";
		meta.setAttribute("content", BROWSER_BAR_COLOURS[header]?.[mode] ?? meta.dataset.clmPageColour);
	}
}

const MESSAGE_LIMIT = 50;
const MESSAGE_TITLE_LIMIT = 120;
const MESSAGE_BODY_LIMIT = 4000;
const MESSAGE_AUTHOR_LIMIT = 190;
const MESSAGE_ATTACHMENT_LIMIT = 3;
const MESSAGE_ATTACHMENT_NAME_LIMIT = 200;
const MESSAGE_CATEGORIES = new Set(["general", "letters", "accounts", "schedules", "field_service"]);
const MESSAGE_AUDIENCE_TYPES = new Set(["all", "elders", "ministerial_servants", "pioneers", "group"]);
const MESSAGE_ATTACHMENT_MIMES = new Set(["application/pdf", "image/jpeg", "image/png", "image/webp"]);

function messageText(value, field, maximum, multiline) {
	if (typeof value !== "string" || value.trim().length === 0 || Array.from(value).length > maximum) {
		throw new Error(`Invalid congregation message ${field}.`);
	}
	if (CONTROL_PATTERN.test(multiline ? value.replaceAll("\n", "") : value)) {
		throw new Error(`Invalid congregation message ${field}.`);
	}
	return value;
}

/** "" for a notice that is only a title and a document. For older apps its `body` then says where to look; nobody wrote that. */
function noticeText(raw) {
	const body = messageText(raw.body, "text", MESSAGE_BODY_LIMIT, true);
	return raw.noText === true ? "" : body;
}

function optionalMessageText(value, field, maximum) {
	if (value === undefined || value === null || value === "") return "";
	if (typeof value !== "string" || Array.from(value).length > maximum || CONTROL_PATTERN.test(value)) {
		throw new Error(`Invalid congregation message ${field}.`);
	}
	return value;
}

function parseMessageAttachments(rawAttachments) {
	if (rawAttachments === undefined || rawAttachments === null) return Object.freeze([]);
	if (!Array.isArray(rawAttachments) || rawAttachments.length > MESSAGE_ATTACHMENT_LIMIT) {
		throw new Error("Invalid congregation message attachments.");
	}
	const seen = new Set();
	return Object.freeze(rawAttachments.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid congregation message attachment.");
		}
		if (typeof raw.id !== "string" || !DEVICE_ID_PATTERN.test(raw.id) || seen.has(raw.id)) {
			throw new Error("Invalid congregation message attachment ID.");
		}
		seen.add(raw.id);
		const mimeType = typeof raw.mimeType === "string" ? raw.mimeType.trim().toLowerCase() : "";
		if (!MESSAGE_ATTACHMENT_MIMES.has(mimeType)) {
			throw new Error("Invalid congregation message attachment type.");
		}
		if (!Number.isInteger(raw.byteSize) || raw.byteSize < 1 || raw.byteSize > 8 * 1024 * 1024) {
			throw new Error("Invalid congregation message attachment size.");
		}
		const createdAt = typeof raw.createdAt === "string" && CREDENTIAL_TIME_PATTERN.test(raw.createdAt)
			? raw.createdAt
			: "";
		// How wide and high a picture is when it is drawn; WordPress does not know it of older ones.
		const sized = [raw.width, raw.height].every((side) => Number.isInteger(side) && side > 0 && side <= 100000);
		return Object.freeze({
			id: raw.id,
			fileName: messageText(raw.fileName, "attachment name", MESSAGE_ATTACHMENT_NAME_LIMIT, false),
			mimeType,
			byteSize: raw.byteSize,
			createdAt,
			...(sized ? { width: raw.width, height: raw.height } : {}),
		});
	}));
}

/**
 * The part of a GET messages answer that may be kept on the device: never a
 * notice for the elders, nor one for an audience this version does not know.
 */
export function messagesForSavedCopy(response) {
	const messages = Array.isArray(response?.messages) ? response.messages : [];
	return {
		messages: messages.filter((raw) => {
			const audience = raw?.audienceType ?? "all";
			return audience !== "elders" && MESSAGE_AUDIENCE_TYPES.has(audience);
		}),
	};
}

/** The categories of the notice board, in the order they are offered. */
export const NOTICE_CATEGORY_LABELS = Object.freeze({
	general: "General",
	letters: "Letters",
	accounts: "Accounts",
	schedules: "Schedules",
	field_service: "Field service",
});

export function fileSizeText(bytes) {
	const size = Number(bytes) || 0;
	if (size >= 1024 * 1024) return `${(size / (1024 * 1024)).toFixed(1)} MB`;
	if (size >= 1024) return `${Math.round(size / 1024)} KB`;
	return `${size} B`;
}

/**
 * Opens one file of a notice: the share sheet where there is one, else a
 * download. Answers as deliverPdf does, or "stale" when isCurrent() says the
 * notice was closed meanwhile. After "needs-tap" (iPhones ask for a fresh tap
 * once the file has come) the next call uses the file already here.
 */
export function noticeFileOpener({ fetchBytes, fileName, mimeType, isCurrent = () => true, deliver = deliverPdf }) {
	let ready = null;
	return async () => {
		const fetched = ready === null;
		if (fetched) {
			const bytes = await fetchBytes();
			try {
				if (!isCurrent()) return "stale";
				ready = new File([bytes], fileName, { type: mimeType });
			} finally {
				bytes.fill(0);
			}
		}
		let outcome = "";
		try {
			outcome = await deliver(ready, null, fetched);
		} finally {
			if (outcome !== "needs-tap") ready = null;
		}
		return outcome;
	};
}

const isPdf = (file) => file.mimeType === "application/pdf";

/** What each file of a notice is, for who reads it: never what it is called. "Picture", or with more of them "Picture 1" and "Picture 2". */
export function noticeFileLabels(files) {
	const seen = { true: 0, false: 0 };
	return files.map((file) => {
		const pdf = isPdf(file);
		seen[pdf] += 1;
		const name = pdf ? "PDF document" : "Picture";
		return files.filter((other) => isPdf(other) === pdf).length === 1 ? name : `${name} ${seen[pdf]}`;
	});
}

/** Whether the browser shows the file as a picture: for a PDF only Apple's do. */
const isDrawn = (file) => !isPdf(file) || /^Apple/.test(globalThis.navigator?.vendor ?? "");

/** The largest file that is read only to show it, and how many of those are kept: Android has the same limits. */
const NOTICE_PREVIEW_BYTES = 2 * 1024 * 1024;
const NOTICE_PREVIEWS_KEPT = 6;

/** Where a file of a notice on the board is read. */
export function noticeFileRoute(noticeId, fileId) {
	return `messages/${encodeURIComponent(noticeId)}/attachments/${encodeURIComponent(fileId)}`;
}

/**
 * The files that the Overview shows as soon as the app opens, as { route, file }: those of the pinned
 * notice that stands open there, where the browser draws them. They are the only ones that are saved
 * on the device, and never one for the elders alone.
 */
export function pinnedNoticeFiles(messages) {
	const pinned = messages.find(standsOpen);
	return (pinned?.attachments ?? [])
		.filter((file) => file.byteSize <= NOTICE_PREVIEW_BYTES && isDrawn(file))
		.map((file) => ({ route: noticeFileRoute(pinned.id, file.id), file }));
}

/**
 * The files that open notices show, kept in memory here: the shell clears them when the connection
 * ends, and saves those of the pinned notice itself (pinnedNoticeFiles). They are read one after the other, because WordPress.com refuses many requests
 * at once. fetchBytes(route, file) reads one.
 */
export function createNoticePreviews({ fetchBytes }) {
	// The promise of each file, by its route, and which of them have come.
	const kept = new Map();
	const read = new Set();
	let turn = Promise.resolve();
	return Object.freeze({
		/** The file at this route, as a Blob. */
		read(route, file) {
			if (kept.has(route)) return kept.get(route);
			const reading = turn.then(async () => {
				if (kept.get(route) !== reading) throw new Error("The connection ended before the file was read.");
				const bytes = await fetchBytes(route, file);
				try {
					return new Blob([bytes], { type: file.mimeType });
				} finally {
					bytes.fill(0);
				}
			});
			kept.set(route, reading);
			turn = reading.then(() => {
				if (kept.get(route) !== reading) return;
				// The last one read goes to the end, and the oldest ones make room for it.
				kept.delete(route);
				kept.set(route, reading);
				read.add(route);
				for (const old of kept.keys()) {
					if (read.size <= NOTICE_PREVIEWS_KEPT) break;
					if (read.delete(old)) kept.delete(old);
				}
			}, () => {
				if (kept.get(route) === reading) kept.delete(route);
			});
			return reading;
		},
		/** Its bytes, to open it: from here once it has come, else from WordPress, without waiting for its turn. */
		async bytes(route, file) {
			const shown = read.has(route) ? await kept.get(route) : null;
			return shown ? new Uint8Array(await shown.arrayBuffer()) : fetchBytes(route, file);
		},
		clear() {
			kept.clear();
			read.clear();
			turn = Promise.resolve();
		},
	});
}

/** The file as a picture on the page. Safari draws the first page of a PDF this way. */
function previewImage(doc, blob, label) {
	return new Promise((resolve, reject) => {
		const url = URL.createObjectURL(blob);
		const image = overviewNode(doc, "img", "");
		image.alt = label;
		image.onload = () => {
			URL.revokeObjectURL(url);
			resolve(image);
		};
		image.onerror = () => {
			URL.revokeObjectURL(url);
			reject(new Error("The file could not be shown."));
		};
		image.src = url;
	});
}

/** Calls act() once the node is nearly on the screen, so that a long list does not read all its files at once. */
function whenNearlySeen(node, act) {
	if (typeof IntersectionObserver !== "function") {
		act();
		return;
	}
	const observer = new IntersectionObserver((entries) => {
		if (!entries.some((entry) => entry.isIntersecting)) return;
		observer.disconnect();
		act();
	}, { rootMargin: "300px" });
	observer.observe(node);
}

/** The room a file takes once it is drawn, so that the page does not move then; null when nobody can tell. Nearly every PDF is an upright A4 page. */
function previewRoom(doc, file) {
	const [width, height] = isPdf(file) ? [794, 1123] : [file.width, file.height];
	if (!width || !height) return null;
	const room = overviewNode(doc, "div", "clm-notice-preview clm-notice-preview--waiting");
	const box = overviewNode(doc, "div", "");
	// As wide as the picture will be: never wider than it is, nor higher than the screen (see the stylesheet).
	box.style.setProperty("--clm-preview-width", String(width));
	box.style.setProperty("--clm-preview-height", String(height));
	room.append(box);
	return room;
}

/**
 * A file of a notice, for who reads it: the picture itself, or the first page of a PDF where the browser
 * can draw one (Apple's can), and until then, and for a large file, a row that says what it is. `button`
 * opens it and takes the whole of it; it is null, and nothing is shown, when files can't be read now.
 * readPreview() resolves to the file as a Blob. `more` are the buttons beside it.
 */
export function noticeFileView(doc, { file, label, button = null, readPreview = null, more = [] }) {
	const row = overviewNode(doc, "div", "clm-notice-attachment-row clm-notice-file");
	const name = overviewNode(doc, "span", "clm-notice-attachment-name");
	name.append(overviewIcon(doc, isPdf(file) ? "document" : "picture"), overviewNode(doc, "span", "", `${label} (${fileSizeText(file.byteSize)})`));
	row.append(name, ...[button, ...more].filter(Boolean));
	if (button && readPreview && isDrawn(file) && file.byteSize <= NOTICE_PREVIEW_BYTES) {
		const room = previewRoom(doc, file);
		if (room) row.prepend(room);
		// A picture has no words under it once it is there, so until then they stand in its room.
		if (room && !isPdf(file) && more.length === 0) room.classList.add("clm-notice-preview--alone");
		whenNearlySeen(row, async () => {
			try {
				const blob = await readPreview();
				// Safari draws an empty page for a PDF that asks for a password.
				if (isPdf(file) && new TextDecoder("latin1").decode(await blob.arrayBuffer()).includes("/Encrypt")) return;
				const image = await previewImage(doc, blob, label);
				const preview = overviewNode(doc, "div", "clm-notice-preview");
				preview.append(image);
				room?.remove();
				row.prepend(preview);
				// A picture says it all. A PDF can have more pages than the one that is shown.
				name.hidden = !isPdf(file);
			} catch {
				// The row says what it is, and a tap says what is wrong with it.
			} finally {
				room?.remove();
			}
		});
	}
	return row;
}

/** What a file field offers for a notice. */
export const NOTICE_FILE_TYPES = [...MESSAGE_ATTACHMENT_MIMES].join(",");

/** Which files WordPress takes with a notice, from an answer for who posts one or sends one for approval. */
export function noticeFileLimits(response) {
	const limit = (value, otherwise) => (Number.isSafeInteger(value) ? value : otherwise);
	return Object.freeze({
		filesEnabled: response.attachmentsEnabled === true,
		filesSetupMessage: typeof response.attachmentsSetupMessage === "string" ? response.attachmentsSetupMessage : "",
		maxFiles: limit(response.maxAttachments, MESSAGE_ATTACHMENT_LIMIT),
		maxFileBytes: limit(response.attachmentMaxBytes, 8 * 1024 * 1024),
		maxTotalBytes: limit(response.attachmentMaxTotalBytes, 11 * 1024 * 1024),
	});
}

/** Reads a chosen file as { fileName, mimeType, contentBase64 }, or throws what is wrong with it. [sizes] are those of the notice's other files. */
export async function readNoticeFile(file, limits, sizes) {
	if (sizes.length >= limits.maxFiles) throw new Error(`A notice can have up to ${limits.maxFiles} files.`);
	if (!MESSAGE_ATTACHMENT_MIMES.has(file.type)) throw new Error(`${file.name} can\u2019t be added. A file can be a PDF, JPEG, PNG or WebP.`);
	if (file.size <= 0) throw new Error(`${file.name} is empty.`);
	if (file.size > limits.maxFileBytes) throw new Error(`${file.name} is larger than ${fileSizeText(limits.maxFileBytes)}.`);
	if (sizes.reduce((sum, size) => sum + size, 0) + file.size > limits.maxTotalBytes) {
		throw new Error(`The files of one notice can be up to ${fileSizeText(limits.maxTotalBytes)} together.`);
	}
	const contentBase64 = await new Promise((resolve, reject) => {
		const reader = new FileReader();
		reader.onload = () => resolve(String(reader.result).replace(/^[^,]*,/, ""));
		reader.onerror = () => reject(new Error(`${file.name} could not be read.`));
		reader.readAsDataURL(file);
	});
	return { fileName: file.name, mimeType: file.type, contentBase64 };
}

/** A file in a list, with its buttons. */
function noticeFileRow(doc, file, ...buttons) {
	const row = overviewNode(doc, "div", "clm-notice-attachment-row");
	row.append(overviewNode(doc, "span", "clm-notice-attachment-name", `${file.fileName} (${fileSizeText(file.byteSize)})`), ...buttons);
	return row;
}

/**
 * The files of a notice that is being written, for who posts it and for who sends it for approval:
 * the field to choose them with, what can be chosen, and each file with "Remove". The caller puts
 * `nodes` after the title. Where WordPress takes no files there is no field, only the list.
 *
 * limits is what noticeFileLimits() gave. files are the ones to begin with, and files() those there
 * are now: { fileName, byteSize }, with what else the caller has in them; a chosen one also has what
 * readNoticeFile() gives. It is another array after every change, which changed(files) hears of.
 * reading(on) says that a file is being read, and failed(text) what is wrong with it. openButton(file)
 * is the button that opens one, or null; focusAfter() gets the focus when there is no file and no field left.
 *
 * @param {Document} doc
 * @param {{ limits: object, files?: ReadonlyArray<object>, textOptional: boolean, reading: (on: boolean) => void, failed: (text: string) => void, changed: (files: ReadonlyArray<object>) => void, openButton?: (file: object) => HTMLElement|null, focusAfter: () => HTMLElement }} options
 */
export function noticeFileField(doc, { limits, files: first = [], textOptional, reading, failed, changed, openButton = () => null, focusAfter }) {
	let files = first;
	let picker = null;
	const list = overviewNode(doc, "div", "clm-notice-attachments");
	// Each file keeps its row, so that one that is being opened stays as it is.
	const rows = new Map();
	const rowOf = (file) => {
		const remove = overviewNode(doc, "button", "clm-button", "Remove");
		remove.type = "button";
		remove.setAttribute("aria-label", `Remove ${file.fileName}`);
		remove.addEventListener("click", () => setFiles(files.filter((other) => other !== file)));
		return noticeFileRow(doc, file, ...[openButton(file), remove].filter(Boolean));
	};
	const draw = () => {
		const focused = [...list.children].findIndex((row) => row.contains(doc.activeElement));
		list.hidden = files.length === 0;
		list.replaceChildren(...files.map((file) => {
			if (!rows.has(file)) rows.set(file, rowOf(file));
			return rows.get(file);
		}));
		if (focused >= 0) focusElement(list.children[Math.min(focused, files.length - 1)]?.lastElementChild ?? picker ?? focusAfter());
	};
	const setFiles = (next) => {
		files = next;
		draw();
		changed(files);
	};
	draw();
	const nodes = [list];
	if (limits.filesEnabled) {
		picker = doc.createElement("input");
		picker.type = "file";
		picker.accept = NOTICE_FILE_TYPES;
		picker.multiple = true;
		picker.addEventListener("change", async () => {
			const chosen = [...picker.files];
			picker.value = "";
			reading(true);
			const errors = [];
			try {
				for (const file of chosen) {
					try {
						const read = await readNoticeFile(file, limits, files.map(({ byteSize }) => byteSize));
						setFiles([...files, { ...read, byteSize: file.size }]);
					} catch (error) {
						const text = error instanceof Error ? error.message : "The file could not be read.";
						if (!errors.includes(text)) errors.push(text);
					}
				}
				if (errors.length > 0) failed(errors.join(" "));
			} finally {
				reading(false);
			}
		});
		const help = overviewNode(doc, "p", "clm-help", [
			"A PDF or a picture.",
			...(textOptional ? ["With a file, the text is optional."] : []),
			`Up to ${limits.maxFiles} files, ${fileSizeText(limits.maxTotalBytes)} together.`,
		].join(" "));
		help.id = "clm-notice-document-help";
		picker.setAttribute("aria-describedby", help.id);
		nodes.unshift(coreLabeledControl(doc, "Document or picture", picker), help);
	}
	return Object.freeze({ nodes, files: () => files, setFiles });
}

/** Parsed notices without those whose last day has passed since they were saved. */
export function messagesStillShowing(messages, now = Date.now()) {
	return messages.filter((message) => (
		message.isStanding || message.expiresAt === null || Date.parse(`${message.expiresAt.replace(" ", "T")}Z`) > now
	));
}

/** The congregation Notice Board notices showing now, pinned first then newest first, from GET messages. */
export function parseCongregationMessages(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The congregation messages response is invalid.");
	}
	if (!Array.isArray(response.messages) || response.messages.length > MESSAGE_LIMIT) {
		throw new Error("The congregation messages response is invalid.");
	}
	const seen = new Set();
	return Object.freeze(response.messages.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid congregation message.");
		}
		if (typeof raw.id !== "string" || !DEVICE_ID_PATTERN.test(raw.id) || seen.has(raw.id)) {
			throw new Error("Invalid congregation message ID.");
		}
		seen.add(raw.id);
		if (typeof raw.createdAt !== "string" || !CREDENTIAL_TIME_PATTERN.test(raw.createdAt)) {
			throw new Error("Invalid congregation message time.");
		}
		const category = typeof raw.category === "string" && MESSAGE_CATEGORIES.has(raw.category)
			? raw.category
			: "general";
		// An audience this version does not know is a limited one, never everyone.
		const audienceType = raw.audienceType === undefined || raw.audienceType === null
			? "all"
			: MESSAGE_AUDIENCE_TYPES.has(raw.audienceType) ? raw.audienceType : "elders";
		const audienceGroupId = Number.isInteger(raw.audienceGroupId) && raw.audienceGroupId > 0
			? raw.audienceGroupId
			: null;
		const expiresAt = typeof raw.expiresAt === "string" && CREDENTIAL_TIME_PATTERN.test(raw.expiresAt)
			? raw.expiresAt
			: null;
		const updatedAt = typeof raw.updatedAt === "string" && CREDENTIAL_TIME_PATTERN.test(raw.updatedAt)
			? raw.updatedAt
			: null;
		return Object.freeze({
			id: raw.id,
			title: optionalMessageText(raw.title, "title", MESSAGE_TITLE_LIMIT),
			body: noticeText(raw),
			category,
			isPinned: raw.isPinned === true,
			isStanding: raw.isStanding === true,
			audienceType,
			audienceGroupId,
			audienceLabel: optionalMessageText(raw.audienceLabel, "audience", MESSAGE_TITLE_LIMIT),
			authorName: messageText(raw.authorName, "sender", MESSAGE_AUTHOR_LIMIT, false),
			// Written with the WordPress account this device belongs to.
			mine: raw.mine === true,
			createdAt: raw.createdAt,
			updatedAt,
			expiresAt,
			attachments: parseMessageAttachments(raw.attachments),
		});
	}));
}

/*
 * The notices opened on this device, which are not new any more: a Map of each one's id to what it
 * said then (noticeFingerprint), so a notice that is corrected afterwards is new again. Android has
 * the same rule, and both test it against contracts/fixtures/mobile-overview-notices-v1.json.
 * [...map] is what to save.
 */

/**
 * A short code for what a person reads of a notice: its title, its text and its files in their
 * order. Not when it was changed, whether it is pinned, its category or its dates: those also
 * change without a word of it being different.
 */
export function noticeFingerprint(message) {
	const read = JSON.stringify([message.title ?? "", message.body, message.attachments.map((file) => file.id)]);
	// FNV-1a: only told apart from its own earlier text, never kept secret by this.
	let hash = 0x811c9dc5;
	for (let index = 0; index < read.length; index += 1) hash = Math.imul(hash ^ read.charCodeAt(index), 0x01000193);
	return (hash >>> 0).toString(16).padStart(8, "0");
}

/** The opened notices as they were saved. An id on its own, without what it said, is kept as "". */
export function readOpenedNotices(saved) {
	const opened = new Map();
	for (const entry of Array.isArray(saved) ? saved : []) {
		const [id, fingerprint] = Array.isArray(entry) ? entry : [entry, ""];
		if (typeof id === "string" && typeof fingerprint === "string") opened.set(id, fingerprint);
	}
	return opened;
}

/** Whether a notice was opened here as it is now. */
export function isNoticeOpened(opened, message) {
	const fingerprint = opened.get(message.id);
	return fingerprint === "" || fingerprint === noticeFingerprint(message);
}

/**
 * The opened notices brought up to date with the ones showing now: a notice that has gone is
 * forgotten, and an id on its own is taken as opened with what the notice says now. The same Map
 * when nothing changed, so there is nothing to save.
 */
export function openedNoticesNow(opened, messages) {
	const showing = new Map(messages.map((message) => [message.id, message]));
	if ([...opened].every(([id, fingerprint]) => showing.has(id) && fingerprint !== "")) return opened;
	return new Map([...opened]
		.filter(([id]) => showing.has(id))
		.map(([id, fingerprint]) => [id, fingerprint || noticeFingerprint(showing.get(id))]));
}

/** How many notices stand at the top of the Overview; the others are on the Notice board. */
export const TOP_NOTICES = 3;

/** After this long in the background, coming back to the Overview is a new visit. Android has the same rule. */
export const NEW_VISIT_MINUTES = 30;

/**
 * Whether a notice stands open at the top of the Overview without a tap: the pinned one does (since
 * plugin 0.1.329, where one is pinned at a time). One for the elders alone shows its words only when
 * somebody opens it: others may be looking at the screen.
 */
export function standsOpen(message) {
	return message.isPinned === true && message.audienceType !== "elders";
}

/**
 * The notices at the top of the Overview: the new ones, then the pinned one, which stays until it is
 * unpinned or ends, also when there are more new ones than fit. (Before plugin 0.1.329 several could
 * be pinned.) A notice is new until it was opened on this device ([opened], see above), but never to
 * who wrote it. One of [openedHere], which was new when it was opened on this visit, keeps its
 * place, and the one the person is [reading] stays when newer notices come in: nothing moves away
 * while it is read. Android has the same rule (see the fixture).
 */
export function topNotices(messages, opened, openedHere = [], reading = null) {
	const board = [...messages].sort((a, b) => Number(b.isPinned === true) - Number(a.isPinned === true));
	const keepsPlace = (message) => openedHere.includes(message.id) || !(message.mine === true || isNoticeOpened(opened, message));
	const all = [
		...board.filter(keepsPlace),
		...board.filter((message) => !keepsPlace(message) && message.isPinned === true),
	];
	const stays = [all.find((message) => message.isPinned === true)?.id, reading];
	let room = TOP_NOTICES - all.filter((message) => stays.includes(message.id)).length;
	return all.filter((message) => {
		if (stays.includes(message.id)) return true;
		room -= 1;
		return room >= 0;
	});
}

/** What a closed notice without a text says instead: "PDF document", "2 pictures", or "1 PDF document and 1 picture". */
export function noticeFilesText(attachments) {
	if (attachments.length <= 1) return noticeFileLabels(attachments).join("");
	const pdfs = attachments.filter(isPdf).length;
	return [[pdfs, "PDF document"], [attachments.length - pdfs, "picture"]]
		.filter(([count]) => count > 0)
		.map(([count, name]) => `${count} ${name}${count === 1 ? "" : "s"}`)
		.join(" and ");
}

/** What a closed notice says of its text: none of it for one that is for the elders alone. */
export function topNoticeSnippet(message) {
	if (message.audienceType === "elders") return message.audienceLabel || "For the elders";
	const words = message.body.replace(/\s+/g, " ").trim() || noticeFilesText(message.attachments);
	const characters = Array.from(words);
	return characters.length > 200 ? `${characters.slice(0, 200).join("").trimEnd()}\u2026` : words;
}

/**
 * The notices at the top of the Overview, right under its header, for both shells. Each one is a
 * card with its title and first words, amber while it is new; a tap opens it where it stands. The
 * pinned one stands open already, on every visit, and a tap closes it until the next one. It is read
 * by being shown, so it counts as opened then, and is amber for that visit alone. A page that is
 * drawn and left again at once, as when the person tapped an alert, showed nothing.
 *
 * opened() is the Map of what was opened on this device and markOpened(message) adds to it;
 * details(message, isOpen) is what an open notice says before its text, if it has one (who it is
 * from, its files), as nodes, with isOpen() true for as long as those are the ones on the page;
 * redraw() draws the Overview again, and seeAll() opens the Notice board.
 */
export function overviewTopNotices(doc, { opened, markOpened, details, redraw, seeAll }) {
	let openedHere = [];
	let expanded = [];
	// Of the ones that stand open: those closed again by a tap, and those that were new on this visit.
	let closed = [];
	let shownNew = [];
	let shown = [];
	let reading = null;
	let hiddenAt = null;
	let drawn = { key: "", node: null };
	// The cards on the page, by the notice's id, each with what it was drawn from. One that says
	// nothing new is used again: a file that is loading in it, or waits for a tap, stays there.
	let cards = new Map();

	const isNewHere = (message) => !(message.mine === true || isNoticeOpened(opened(), message));
	const isOpen = (message) => expanded.includes(message.id)
		|| (standsOpen(message) && (isNewHere(message) || !closed.includes(message.id)));
	const without = (ids, id) => ids.filter((entry) => entry !== id);

	const read = (message) => {
		// A pinned one that was read before has its place already, after the new ones.
		if (isNewHere(message)) openedHere = [...without(openedHere, message.id), message.id];
		markOpened(message);
	};

	// By its id: the page may have had another answer since this button was drawn.
	const toggle = (id) => {
		const message = shown.find((entry) => entry.id === id);
		if (!message) return;
		showStanding();
		shownNew = without(shownNew, id);
		if (isOpen(message)) {
			expanded = without(expanded, id);
			closed = [...closed, id];
		} else {
			expanded = [...expanded, id];
			closed = without(closed, id);
			read(message);
		}
		redraw();
	};

	const stopReading = () => {
		clearTimeout(reading);
		reading = null;
	};

	/** What stands open is read. When its words are corrected it is new again, and open again. */
	const showStanding = () => {
		stopReading();
		for (const message of shown) {
			if (!standsOpen(message) || !isNewHere(message)) continue;
			closed = without(closed, message.id);
			shownNew = [...without(shownNew, message.id), message.id];
			read(message);
		}
	};

	const card = (message, isNew, open) => {
		const kind = [isNew ? "New notice" : "", message.isPinned ? (isNew ? "Pinned" : "Pinned notice") : ""].filter(Boolean).join(" \u00B7 ") || "Notice";
		const title = message.title || `Notice from ${message.authorName}`;
		// Read already: its title is enough to find it again.
		const snippet = open || !isNew ? "" : topNoticeSnippet(message);
		const article = overviewNode(doc, "article", `clm-top-notice${isNew ? " clm-top-notice--new" : ""}`);
		const heading = overviewNode(doc, "h2", "clm-top-notice-heading");
		const button = overviewNode(doc, "button", "clm-top-notice-button");
		button.type = "button";
		button.dataset.clmOverviewControl = `notice-${message.id}`;
		button.setAttribute("aria-expanded", open ? "true" : "false");
		button.setAttribute("aria-label", [kind, title, snippet].filter(Boolean).join(", "));
		button.addEventListener("click", () => {
			// Safari gives a tapped button no focus, and what is drawn next goes by it.
			button.focus({ preventScroll: true });
			toggle(message.id);
		});
		const top = overviewNode(doc, "span", "clm-top-notice-kind");
		top.append(overviewIcon(doc, "notice"), overviewNode(doc, "span", "", kind));
		button.append(top, overviewNode(doc, "span", "clm-top-notice-title", title));
		if (snippet) button.append(overviewNode(doc, "span", "clm-top-notice-snippet", snippet));
		heading.append(button);
		article.append(heading);
		if (open) {
			const text = overviewNode(doc, "div", "clm-top-notice-text");
			text.append(...details(message, () => cards.get(message.id)?.node === article));
			if (message.body) text.append(overviewNode(doc, "p", "clm-notice-detail-body", message.body));
			article.append(text);
		}
		return article;
	};

	return {
		/**
		 * The section, or null when there is none. The same node while nothing in it changed. [variant] is
		 * whatever else details() goes by; [visible] is false while the person is on another page (see seen()).
		 */
		draw(messages, variant = "", visible = true) {
			shown = topNotices(messages, opened(), openedHere, expanded.at(-1) ?? null);
			if (shown.length === 0) {
				drawn = { key: "", node: null };
				cards = new Map();
				return null;
			}
			// Once it is really there: until then it is new, and drawn like that.
			if (visible) reading ??= setTimeout(showStanding, 0);
			const notices = shown.map((message) => ({
				message,
				isNew: isNewHere(message) || shownNew.includes(message.id),
				open: isOpen(message),
			}));
			const more = messages.length > shown.length;
			const key = JSON.stringify([variant, more, notices]);
			if (drawn.node && drawn.key === key) return drawn.node;
			const section = overviewNode(doc, "section", "clm-top-notices");
			section.setAttribute("aria-label", "Notices");
			const before = cards;
			cards = new Map(notices.map((entry) => {
				const says = JSON.stringify([variant, entry]);
				const old = before.get(entry.message.id);
				return [entry.message.id, old?.says === says ? old : { says, node: card(entry.message, entry.isNew, entry.open) }];
			}));
			section.append(...[...cards.values()].map(({ node }) => node));
			if (more) {
				const all = overviewNode(doc, "button", "clm-overview-link clm-overview-link--below", "See all notices");
				all.type = "button";
				all.dataset.clmOverviewControl = "notices-all";
				all.addEventListener("click", () => seeAll());
				section.append(all);
			}
			drawn = { key, node: section };
			return section;
		},
		/** The person came to the Overview, which was drawn while they were on another page. */
		seen: showStanding,
		/**
		 * The page went to the background ([onShow] false) or came back. True when it was away so long
		 * that this is a new visit: on the Overview, leave() and draw again.
		 */
		newVisit(onShow, now = Date.now()) {
			const away = onShow && hiddenAt !== null ? now - hiddenAt : 0;
			hiddenAt = onShow ? null : now;
			return away >= NEW_VISIT_MINUTES * 60_000;
		},
		/** The person left the Overview: the next time, only new and pinned notices are there, and only the pinned one is open. */
		leave() {
			stopReading();
			shown = [];
			openedHere = [];
			expanded = [];
			closed = [];
			shownNew = [];
			drawn = { key: "", node: null };
			cards = new Map();
		},
	};
}

/** "Saved copy from 25 Dec 2026, 10:21", one slim line in the middle, at the top of the Overview's header. */
export function overviewSavedCopyNote(doc, when) {
	const note = overviewNode(doc, "p", "clm-offline-banner clm-offline-banner--hero", when ? `Saved copy from ${when}` : "Saved copy");
	note.setAttribute("role", "status");
	return note;
}

/* ------------------------------------------------------------------ */
/* Notices that elders write and the Coordinator or Secretary approves */
/* (since plugin 0.1.322; contract:                                    */
/* contracts/fixtures/mobile-notice-proposals-v1.json). They are kept  */
/* in memory only: never in the saved copy, and gone when the          */
/* connection ends.                                                    */
/* ------------------------------------------------------------------ */

const PROPOSAL_LIST_LIMIT = 200;
const PROPOSAL_REVISION_PATTERN = /^[0-9a-f-]{32,512}$/;
const PROPOSAL_ANSWERS = Object.freeze({ approved: "Approved", declined: "Not approved" });
const PROPOSAL_DAYS = Object.freeze([7, 14, 30, 60, 90, 180, 365]);
const DEFAULT_PROPOSAL_DAYS = 30;
const PROPOSAL_AUDIENCES = Object.freeze([
	["all", "All publishers"],
	["elders", "Elders"],
	["ministerial_servants", "Ministerial servants"],
	["pioneers", "Pioneers"],
	["group", "One field service group"],
]);
const PROPOSAL_STANDING_TEXT = "Until it is turned off";
const PROPOSAL_OUTDATED_TEXT = "The notice was changed or taken down after this was written, so it can’t be approved any more.";
const PROPOSAL_CHANGE_TEXT = "The notice stays as it is until your change is approved.";
const PROPOSAL_UNSENT_TEXT = "You wrote this before and have not sent it.";
const PROPOSAL_COMPARE_TEXT = "The notice was changed after you wrote this. Compare the two before you send it.";
const PROPOSAL_WAITS_TEXT = "Your change waits for approval.";
const PROPOSAL_NO_TEXT = "Only the file, no text";
/** What WordPress answers when a notice sent for approval cannot use its identifier again. */
const PROPOSAL_ID_USED_CODES = new Set(["proposal_exists", "proposal_not_open"]);

/**
 * What this device may do with elders' notices, from GET /messages?board=1: send them for approval,
 * or approve them. Both are false when WordPress does not say so, as a plugin before 0.1.322 never does.
 *
 * @returns {{canPropose: boolean, canApprove: boolean}}
 */
export function noticeBoardRights(response) {
	return Object.freeze({ canPropose: response?.canPropose === true, canApprove: response?.canApprove === true });
}

/** What a notice says and who sees it: of one that waits, and of the notice a change is for. */
function parseProposedNotice(raw, titleOf) {
	return {
		title: titleOf(raw.title),
		body: noticeText(raw),
		category: MESSAGE_CATEGORIES.has(raw.category) ? raw.category : "general",
		// An audience this version does not know is a limited one, never everyone.
		audienceType: MESSAGE_AUDIENCE_TYPES.has(raw.audienceType) ? raw.audienceType : "elders",
		audienceGroupId: Number.isSafeInteger(raw.audienceGroupId) && raw.audienceGroupId > 0 ? raw.audienceGroupId : null,
		audienceLabel: optionalMessageText(raw.audienceLabel, "audience", MESSAGE_TITLE_LIMIT),
		isStanding: raw.isStanding === true,
	};
}

function proposalTime(value) {
	if (typeof value !== "string" || !CREDENTIAL_TIME_PATTERN.test(value)) throw new Error("Invalid time of a notice for approval.");
	return value;
}

/** What one that waits and one that was answered both say. */
function parseProposalHead(raw) {
	if (typeof raw.id !== "string" || !DEVICE_ID_PATTERN.test(raw.id) || (raw.kind !== "new" && raw.kind !== "change")) {
		throw new Error("Invalid notice for approval.");
	}
	return {
		id: raw.id,
		kind: raw.kind,
		title: messageText(raw.title, "title", MESSAGE_TITLE_LIMIT, false),
		authorName: messageText(raw.authorName, "sender", MESSAGE_AUTHOR_LIMIT, false),
		mine: raw.mine === true,
		createdAt: proposalTime(raw.createdAt),
	};
}

function parseWaitingProposal(raw) {
	const head = parseProposalHead(raw);
	const change = head.kind === "change";
	if (change && (typeof raw.noticeId !== "string" || !DEVICE_ID_PATTERN.test(raw.noticeId))) {
		throw new Error("Invalid notice for approval.");
	}
	if (raw.expiryDays !== null && (!Number.isSafeInteger(raw.expiryDays) || raw.expiryDays < 1)) {
		throw new Error("Invalid days of a notice for approval.");
	}
	return {
		...head,
		noticeId: change ? raw.noticeId : null,
		...parseProposedNotice(raw, () => head.title),
		// Null for a notice without an end, and for a change that keeps the end date.
		expiryDays: raw.expiryDays,
		// Of a new notice; none from a plugin before 0.1.330.
		attachments: parseMessageAttachments(raw.attachments),
		outdated: raw.outdated === true,
		// The one that was not approved whose text this is.
		revises: typeof raw.revises === "string" && DEVICE_ID_PATTERN.test(raw.revises) ? raw.revises : null,
		current: change && raw.current ? Object.freeze({
			// A notice from before titles has none.
			...parseProposedNotice(raw.current, (title) => optionalMessageText(title, "title", MESSAGE_TITLE_LIMIT)),
			expiresAt: raw.current.expiresAt === null || raw.current.expiresAt === undefined ? null : proposalTime(raw.current.expiresAt),
		}) : null,
	};
}

/** One that was not approved still has its text and the reason, if any; from a plugin before 0.1.328 it has neither. */
function parseAnsweredProposal(raw) {
	if (!Object.hasOwn(PROPOSAL_ANSWERS, raw.status)) throw new Error("Invalid answer to a notice for approval.");
	return {
		...(raw.status === "declined" && typeof raw.body === "string" ? {
			...parseWaitingProposal(raw),
			decisionNote: optionalMessageText(raw.decisionNote, "reason", MESSAGE_BODY_LIMIT) || null,
			// Whether its text was sent again. Null from a plugin that does not say, and does not take `revises`.
			resent: typeof raw.resent === "boolean" ? raw.resent : null,
		} : parseProposalHead(raw)),
		status: raw.status,
		resolvedAt: proposalTime(raw.resolvedAt),
		resolvedByName: optionalMessageText(raw.resolvedByName, "answering account", MESSAGE_AUTHOR_LIMIT),
	};
}

/**
 * The answer of every /messages/proposals route: what waits, oldest first, what was answered
 * lately, and what the form needs. An entry this page cannot read is left out on its own.
 *
 * @returns {{canPropose: boolean, canApprove: boolean, waiting: ReadonlyArray<object>, answeredDays: number, answered: ReadonlyArray<object>, decisionNoteMaxChars: number|null, fileLimits: object|null, groups: ReadonlyArray<{id: number, label: string}>, notices: ReadonlyArray<{id: string, revision: string}>}}
 */
export function parseNoticeProposals(response) {
	const invalid = () => new Error("The list of notices for approval is invalid.");
	if (!response || typeof response !== "object" || response.contractVersion !== 1) throw invalid();
	if (!Number.isSafeInteger(response.answeredDays) || response.answeredDays < 1 || response.answeredDays > 366) throw invalid();
	const list = (rows, parse) => {
		if (!Array.isArray(rows) || rows.length > PROPOSAL_LIST_LIMIT) throw invalid();
		const parsed = new Map();
		for (const raw of rows) {
			try {
				const entry = parse(raw);
				if (!parsed.has(entry.id)) parsed.set(entry.id, Object.freeze(entry));
			} catch {
				// Left out.
			}
		}
		return Object.freeze([...parsed.values()]);
	};
	return Object.freeze({
		...noticeBoardRights(response),
		waiting: list(response.waiting, parseWaitingProposal),
		answeredDays: response.answeredDays,
		answered: list(response.answered, parseAnsweredProposal),
		// Null for who does not approve, and beside an older plugin, which would lose the reason without a word.
		decisionNoteMaxChars: Number.isSafeInteger(response.decisionNoteMaxChars) && response.decisionNoteMaxChars > 0 ? response.decisionNoteMaxChars : null,
		// Null for who does not send, and beside an older plugin, which takes no files with a new notice.
		fileLimits: response.maxAttachments === undefined ? null : noticeFileLimits(response),
		groups: list(response.groups, ({ id, label }) => {
			if (!Number.isSafeInteger(id) || id < 1) throw invalid();
			return { id, label: messageText(label, "group", MESSAGE_TITLE_LIMIT, false) };
		}),
		notices: list(response.notices, ({ id, revision }) => {
			if (!DEVICE_ID_PATTERN.test(id) || !PROPOSAL_REVISION_PATTERN.test(revision)) throw invalid();
			return { id, revision };
		}),
	});
}

/**
 * The requests about notices for approval. request(method, route, body) signs one and resolves to
 * the JSON of its answer; each of these resolves to the whole list after it (parseNoticeProposals).
 *
 * @param {(method: string, route: string, body: object|null) => Promise<unknown>} request
 */
export function noticeProposalRequests(request) {
	const route = "messages/proposals";
	const ask = async (method, path, body) => parseNoticeProposals(await request(method, path, body));
	const answer = (action, id, body = null) => ask("POST", `${route}/${encodeURIComponent(id)}/${action}`, body);
	return Object.freeze({
		list: () => ask("GET", route, null),
		send: (proposal) => ask("POST", route, proposal),
		withdraw: (id) => answer("withdraw", id),
		/** With the ids of the files that were shown with it. */
		approve: (id, attachmentIds) => answer("approve", id, attachmentIds.length > 0 ? { attachmentIds } : null),
		/** With the reason, or "" for none. */
		decline: (id, note) => answer("decline", id, note ? { note } : null),
	});
}

function proposalDaysText(days) {
	return `${days} days from the day it is approved`;
}

/** What an elder can write of a notice, as WordPress takes it, from a notice or from what was sent before. */
function proposalValues(notice, expiryDays) {
	const audienceType = MESSAGE_AUDIENCE_TYPES.has(notice.audienceType) ? notice.audienceType : "elders";
	return {
		title: notice.title,
		body: notice.body,
		category: MESSAGE_CATEGORIES.has(notice.category) ? notice.category : "general",
		audienceType,
		audienceGroupId: audienceType === "group" ? notice.audienceGroupId : null,
		isStanding: notice.isStanding === true,
		expiryDays: notice.isStanding === true ? null : expiryDays,
	};
}

/**
 * The fields of an elder's notice, filled in with [values] (see proposalValues). It has no pin: that
 * belongs to who approves. [groups] are the groups to choose from, with the one the notice has now,
 * which may have been closed since. [keepsEnd] says that this is a change to a notice with an end
 * date, which can stay as it is, [textOptional] that the notice has a file, so that it needs no text,
 * and [takesFiles] that one can be added here: its field goes after titleField, and setTextOptional()
 * hears of it.
 *
 * values() is what is in it now, sent() the same as WordPress gets it, and payload() that too, after
 * a check: it throws what is missing.
 */
function noticeProposalForm(doc, { values, groups, keepsEnd, textOptional, takesFiles }) {
	const node = overviewNode(doc, "div", "clm-notice-form");
	const picker = (options, value) => {
		const select = doc.createElement("select");
		for (const [key, label] of options) {
			const option = overviewNode(doc, "option", "", label);
			option.value = String(key);
			select.append(option);
		}
		select.value = String(value);
		return select;
	};
	const length = (text) => Array.from(text.trim()).length;
	const limit = MESSAGE_BODY_LIMIT.toLocaleString("en");

	const title = doc.createElement("input");
	title.type = "text";
	title.maxLength = MESSAGE_TITLE_LIMIT;
	title.value = values.title;
	const body = doc.createElement("textarea");
	body.rows = 6;
	body.value = values.body;
	const count = overviewNode(doc, "p", "clm-help");
	const showCount = () => { count.textContent = `${length(body.value)} / ${MESSAGE_BODY_LIMIT}`; };
	body.addEventListener("input", showCount);
	showCount();
	const titleField = coreLabeledControl(doc, `Title (up to ${MESSAGE_TITLE_LIMIT} characters)`, title);
	const bodyField = coreLabeledControl(doc, "", body);
	let textMayBeEmpty = false;
	const setTextOptional = (on) => {
		textMayBeEmpty = on;
		bodyField.firstElementChild.textContent = on ? "Text (optional)" : `Text (up to ${limit} characters)`;
	};
	setTextOptional(textOptional);

	const category = picker(Object.entries(NOTICE_CATEGORY_LABELS), values.category);
	const audience = picker(PROPOSAL_AUDIENCES, values.audienceType);
	const group = picker(groups.map(({ id, label }) => [id, label]), values.audienceGroupId ?? groups[0]?.id ?? "");
	const groupField = coreLabeledControl(doc, "Group", group);
	const showGroup = () => { groupField.hidden = audience.value !== "group"; };
	audience.addEventListener("change", showGroup);
	showGroup();

	// Android may have sent another number of days.
	const days = [...new Set([...PROPOSAL_DAYS, ...(values.expiryDays === null ? [] : [values.expiryDays])])].sort((a, b) => a - b);
	const until = picker([
		...(keepsEnd ? [["keep", "Keep the end date"]] : []),
		...days.map((number) => [number, proposalDaysText(number)]),
		["standing", PROPOSAL_STANDING_TEXT],
	], values.isStanding || (values.expiryDays === null && !keepsEnd) ? "standing" : values.expiryDays ?? "keep");

	node.append(
		titleField,
		bodyField,
		count,
		coreLabeledControl(doc, "Category", category),
		coreLabeledControl(doc, "Who sees it", audience),
		groupField,
		coreLabeledControl(doc, "Show it", until)
	);

	const now = () => ({
		title: title.value,
		body: body.value,
		category: category.value,
		audienceType: audience.value,
		audienceGroupId: audience.value === "group" && group.value !== "" ? Number(group.value) : null,
		isStanding: until.value === "standing",
		expiryDays: ["standing", "keep"].includes(until.value) ? null : Number(until.value),
	});
	const sent = () => ({ ...now(), title: title.value.trim(), body: body.value.trim() });
	return Object.freeze({
		node,
		titleField,
		setTextOptional,
		values: now,
		sent,
		payload() {
			const invalid = (text, control) => Object.assign(new Error(text), { control });
			if (length(title.value) < 1) throw invalid("Write a title first.", title);
			if (length(body.value) < 1 && !textMayBeEmpty) throw invalid(takesFiles ? "Write the text, or add a document or picture." : "Write the text first.", body);
			if (length(body.value) > MESSAGE_BODY_LIMIT) throw invalid(`The text can be up to ${limit} characters.`, body);
			if (audience.value === "group" && group.value === "") throw invalid("There is no active group to choose.", group);
			return sent();
		},
	});
}

/** What a notice says, or would say, as [label, words] in the order they are read. */
function proposalFields(notice, shown) {
	return [
		["Title", notice.title || "No title"],
		["Text", notice.body || PROPOSAL_NO_TEXT],
		["Category", NOTICE_CATEGORY_LABELS[notice.category]],
		["Who sees it", notice.audienceLabel || PROPOSAL_AUDIENCES.find(([type]) => type === notice.audienceType)[1]],
		["Shown", shown],
	];
}

/** How long a notice that is up shows. */
function proposalCurrentEnd(notice) {
	return notice.isStanding || !notice.expiresAt ? PROPOSAL_STANDING_TEXT : `Until ${formatWordPressUtcTime(notice.expiresAt)}`;
}

/** How long one that waits is meant to show. Its days count from the day it is approved. */
function proposalEnd(item) {
	if (item.isStanding) return PROPOSAL_STANDING_TEXT;
	if (item.expiryDays !== null) return proposalDaysText(item.expiryDays);
	return item.current && !item.current.isStanding ? proposalCurrentEnd(item.current) : "Keeps its end date";
}

/** Of what a notice says now, only what a change would make different, so that the rest is read once. */
function proposalReplaced(now, next) {
	const replaced = now.filter(([, words], index) => next[index][1] !== words);
	return replaced.length > 0 ? replaced : now;
}

/** One version of a notice, field by field. The fields that are not as in [other] say so. */
function proposalVersion(doc, tag, title, fields, other = null) {
	const box = overviewNode(doc, "div", "clm-proposal-version");
	const list = overviewNode(doc, "dl");
	list.append(...fields.map(([label, words], index) => {
		const isChanged = other !== null && other[index][1] !== words;
		const field = overviewNode(doc, "div", `clm-proposal-field${isChanged ? " is-changed" : ""}`);
		field.append(overviewNode(doc, "dt", "", isChanged ? `${label} (changed)` : label), overviewNode(doc, "dd", "", words));
		return field;
	}));
	box.append(overviewNode(doc, tag, "clm-proposal-version-title", title), list);
	return box;
}

/**
 * Notices for approval on the Notice Board of both shells: "Write a notice" and "Change" for an
 * elder; what waits, with "Take back" for its author, or "Approve" and "Not approved" for the
 * Coordinator and Secretary; and what was answered lately, with the reason, the text and "Revise
 * and resend" of what was not approved.
 *
 * The view draws itself into `node`, which the shell puts above the notices and keeps. It is hidden
 * while there is nothing in it. It reads what waits only when the shell calls load().
 *
 * What the shell gives:
 * - request(method, route, body): signs one request, and resolves to the JSON of its answer.
 * - fileButton(route, file, isOpen, say): the button that opens the file at this route, as for a file
 *   of a notice on the board. isOpen() is false once it is not on the page any more. say(text, kind)
 *   is there for one in a dialog; the others use the page's own message. file.label is what a reader
 *   is told instead of its name, which a form shows.
 * - readPreview(route, file): resolves to the file as a Blob, to show it (see noticeFileView).
 * - openDialog(build, opener): opens the shell's dialog, with its Close button, unless the person
 *   has left the Notice Board. build(overlay, dialog) fills it. dialog has say(text, kind), a
 *   message inside it ("" for none); isOpen(); and saving(on), which keeps it open meanwhile.
 * - closeDialog(): closes it, with the focus back on its opener.
 * - confirm({ title, body, confirmLabel, danger, opener }, proceed): asks, and calls proceed after a yes.
 * - say(text, kind, focus): the page's own message.
 * - failed(error): resolves true when the shell has dealt with an ended connection.
 * - readBoard(): reads GET /messages?board=1 again, gives the answer to take(), draws the board, and
 *   resolves to its notices as the shell has them; or to null when it failed and the page says so.
 * - changed(list): something was sent, taken back or answered. The list after it, or null when no
 *   answer came and it may have been.
 *
 * @param {{ doc: Document, headingLevel?: number, request: Function, fileButton: Function, readPreview?: Function|null, openDialog: Function, closeDialog: Function, confirm: Function, say: Function, failed: Function, readBoard: Function, changed?: Function }} options
 */
export function createNoticeProposalsView({
	doc, headingLevel = 2, request, fileButton, readPreview = null, openDialog, closeDialog, confirm, say, failed, readBoard, changed = () => {},
}) {
	const requests = noticeProposalRequests(request);
	const node = overviewNode(doc, "div", "clm-notice-proposals");
	node.hidden = true;
	let rights = noticeBoardRights(null);
	// Whether WordPress takes a notice that is only a title and a file; an older plugin does not.
	let textOptional = false;
	let list = null;
	let unread = false;
	// How somebody folded "Answered", and the unsentAnswers() there were then. Null until they do.
	let answersFold = null;
	// Of what was not approved: whose text is folded out.
	const textsOpen = new Set();
	// The reasons an approver typed and has not sent, by what they are for.
	const reasons = new Map();
	let busy = false;
	// Counted up when an answer still on its way is too old to use, and when the connection ends.
	let generation = 0;
	let session = 0;
	// What can take the focus here: the buttons, and the line that opens what was answered.
	let controls = [];
	// The files on the page, each in its row, by the key of its button.
	const fileRows = new Map();
	// Existing files of notices currently on the board, by notice id (from GET /messages?board=1).
	const boardFiles = new Map();
	// The "Change" button each notice has on the page now.
	// "Change" of each notice on the board, with what stands there while the person's own change waits.
	const changeControls = new Map();
	// What was written and not sent, the latest last. Closing its form keeps it.
	let drafts = [];
	// The names of the groups notices are for: one that is closed is not among the groups to choose from.
	const groupLabels = new Map();

	const codeOf = (error) => (typeof error?.code === "string" ? error.code.replace(/^clm_/, "") : "");
	const messageOf = (error, otherwise) => (error instanceof Error && error.message ? error.message : otherwise);
	// "Only elders can ..." is about the notice board. Any other 401 or 403 is about the connection.
	const isForbidden = (error) => error?.status === 403 && codeOf(error) === "forbidden";
	// WordPress refused. Without that it may have been saved, although no answer came.
	const isRefusal = (error) => Number.isInteger(error?.status) && error.status >= 400 && error.status < 500;

	function button(key, className, label, about, onClick) {
		const control = overviewNode(doc, "button", className, label);
		control.type = "button";
		control.dataset.clmOverviewControl = key;
		if (about) control.setAttribute("aria-label", accessibleLabel(label, about));
		control.addEventListener("click", () => {
			if (!busy) onClick(control);
		});
		return control;
	}

	const write = button("notice-write", "clm-button clm-button--primary", "Write a notice", "", () => openNew());

	/* The page. */

	/** An approver knows the notice a change is for by what it is called now. */
	const nameOf = (item) => (rights.canApprove && item.current?.title) || item.title;

	/** The button that opens a file of the one with this identifier. */
	const fileRoute = (id, file) => `messages/proposals/${encodeURIComponent(id)}/attachments/${encodeURIComponent(file.id)}`;
	const openButton = (id, file, isOpen, sayThere) => fileButton(fileRoute(id, file), file, isOpen, sayThere);

	/** The button that opens an existing file of a notice on the board. */
	const noticeFileRoute = (noticeId, file) => `messages/${encodeURIComponent(noticeId)}/attachments/${encodeURIComponent(file.id)}`;
	const noticeOpenButton = (noticeId, file, isOpen, sayThere) => fileButton(noticeFileRoute(noticeId, file), file, isOpen, sayThere);

	/** The files of a new notice. One that is being opened stays as it is when the page is drawn again. */
	function fileList(item) {
		const box = overviewNode(doc, "div", "clm-notice-attachments");
		const labels = noticeFileLabels(item.attachments);
		box.append(...item.attachments.map((file, index) => {
			const key = `notice-file-${item.id}-${file.id}`;
			if (!fileRows.has(key)) {
				const label = labels[index];
				const open = openButton(item.id, { ...file, label }, () => fileRows.get(key) === row);
				open.dataset.clmOverviewControl = key;
				const row = noticeFileView(doc, {
					file,
					label,
					button: open,
					readPreview: readPreview && (() => readPreview(fileRoute(item.id, file), file)),
				});
				fileRows.set(key, row);
			}
			return fileRows.get(key);
		}));
		return box;
	}

	/** Existing files on the target notice of a change proposal (read-only). */
	function existingFileList(proposalId, noticeId, files) {
		const box = overviewNode(doc, "div", "clm-notice-attachments");
		box.append(overviewNode(doc, "p", "clm-board-att-heading", "Existing files"));
		const labels = noticeFileLabels(files);
		box.append(...files.map((file, index) => {
			const key = `notice-existing-file-${proposalId}-${noticeId}-${file.id}`;
			if (!fileRows.has(key)) {
				const label = labels[index];
				const open = noticeOpenButton(noticeId, { ...file, label }, () => fileRows.get(key) === row);
				if (open) open.dataset.clmOverviewControl = key;
				const row = noticeFileView(doc, {
					file,
					label,
					button: open,
					readPreview: readPreview && (() => readPreview(noticeFileRoute(noticeId, file), file)),
				});
				fileRows.set(key, row);
			}
			return fileRows.get(key);
		}));
		return box;
	}

	function waitingCard(item) {
		const isChange = item.kind === "change";
		const name = nameOf(item);
		const existingFiles = isChange && item.noticeId ? (boardFiles.get(item.noticeId) ?? []) : [];
		const card = overviewNode(doc, "article", "clm-message-card");
		const badges = overviewNode(doc, "div", "clm-board-badges");
		badges.append(overviewNode(doc, "span", "clm-board-badge", isChange ? "Change" : "New notice"));
		card.append(badges, overviewNode(doc, `h${headingLevel + 1}`, "clm-message-title", name));
		if (rights.canApprove) card.append(overviewNode(doc, "p", "clm-message-from", `From ${item.authorName}`));
		card.append(overviewNode(doc, "p", "clm-message-time", `Sent ${formatWordPressUtcTime(item.createdAt)}`));
		if (rights.canApprove && item.current !== null) {
			if (existingFiles.length > 0) card.append(existingFileList(item.id, item.noticeId, existingFiles));
			const versions = overviewNode(doc, "div", "clm-proposal-versions");
			const now = proposalFields(item.current, proposalCurrentEnd(item.current));
			const next = proposalFields(item, proposalEnd(item));
			const tag = `h${headingLevel + 2}`;
			versions.append(
				proposalVersion(doc, tag, "Now", proposalReplaced(now, next)),
				proposalVersion(doc, tag, "After the change", next, now)
			);
			card.append(versions);
		} else {
			badges.append(overviewNode(doc, "span", "clm-board-badge", NOTICE_CATEGORY_LABELS[item.category]));
			if (isChange) {
				if (existingFiles.length > 0) card.append(existingFileList(item.id, item.noticeId, existingFiles));
			} else if (item.attachments.length > 0) {
				card.append(fileList(item));
			}
			card.append(
				overviewNode(doc, "p", "clm-message-body", item.body || PROPOSAL_NO_TEXT),
				overviewNode(doc, "p", "clm-message-time", [item.audienceLabel ? `For: ${item.audienceLabel}` : "", proposalEnd(item)].filter(Boolean).join(" · "))
			);
		}
		if (item.outdated) card.append(overviewNode(doc, "p", "clm-proposal-outdated", PROPOSAL_OUTDATED_TEXT));
		else if (isChange && !rights.canApprove) card.append(overviewNode(doc, "p", "clm-help", PROPOSAL_CHANGE_TEXT));

		const actions = [];
		if (rights.canApprove) {
			if (!item.outdated) actions.push(button(`notice-approve-${item.id}`, "clm-button clm-button--primary", "Approve", name, (control) => askAbout(item, control)));
			actions.push(button(`notice-decline-${item.id}`, "clm-button", "Not approved", name, (control) => askWhyNot(item, control)));
		} else if (item.mine) {
			actions.push(button(`notice-withdraw-${item.id}`, "clm-button", "Take back", name, (control) => takeBack(item, control)));
		}
		controls.push(...actions);
		const row = overviewNode(doc, "div", "clm-notice-actions");
		row.append(...actions);
		card.append(row);
		return card;
	}

	function waitingSection() {
		const section = overviewNode(doc, "section", "clm-messages");
		const heading = overviewNode(doc, `h${headingLevel}`, "clm-section-title", "Waiting for approval");
		heading.id = "clm-notice-proposals-title";
		section.setAttribute("aria-labelledby", heading.id);
		section.append(heading, ...list.waiting.map(waitingCard));
		return section;
	}

	/** The person's own that were not approved, and that they have not sent again. */
	const unsentAnswers = () => (rights.canPropose ? list.answered.filter((item) => item.mine && item.resent === false).map(({ id }) => id) : []);

	function answeredList() {
		const details = overviewNode(doc, "details", "clm-proposal-answers");
		const unsent = unsentAnswers();
		// Whoever comes from the alert sees the answer. As they folded it, until there is another one.
		let shown = answersFold !== null && unsent.every((id) => answersFold.unsent.includes(id)) ? answersFold.open : unsent.length > 0;
		details.open = shown;
		// The event also comes, later, for how it was drawn.
		details.addEventListener("toggle", () => {
			if (details.open === shown) return;
			shown = details.open;
			answersFold = { open: shown, unsent };
		});
		const summary = overviewNode(doc, "summary", "", `Answered in the last ${list.answeredDays} days`);
		summary.dataset.clmOverviewControl = "notice-answers";
		controls.push(summary);
		const rows = overviewNode(doc, "ul");
		rows.append(...list.answered.map((item) => {
			const row = overviewNode(doc, "li");
			const what = item.kind === "change" ? "Change" : "Notice";
			row.append(
				overviewNode(doc, "p", "clm-proposal-answer-title", item.title),
				overviewNode(doc, "p", "clm-help", rights.canApprove ? `${what} from ${item.authorName}` : what),
				overviewNode(doc, "p", "clm-help", `${PROPOSAL_ANSWERS[item.status]}${item.resolvedByName ? ` by ${item.resolvedByName}` : ""}, ${formatWordPressUtcTime(item.resolvedAt)}`)
			);
			if (item.decisionNote) row.append(overviewNode(doc, "p", "clm-proposal-reason", `Reason: ${item.decisionNote}`));
			// "" is one with only a document. One that was approved comes without its text.
			const hasText = item.body !== undefined;
			if (hasText) row.append(declinedText(item));
			if (hasText && item.mine && rights.canPropose) {
				if (item.resent) {
					row.append(overviewNode(doc, "p", "clm-help", "Sent again"));
				} else if (ownChangeWaits(item.noticeId)) {
					row.append(overviewNode(doc, "p", "clm-help", PROPOSAL_WAITS_TEXT));
				} else {
					const revise = button(`notice-revise-${item.id}`, "clm-button", "Revise and resend", item.title, (control) => openRevision(item, control));
					controls.push(revise);
					row.append(revise);
				}
			}
			return row;
		}));
		details.append(summary, rows);
		return details;
	}

	/** The text and the files of one that was not approved. The board shows an approved one itself. */
	function declinedText(item) {
		const details = overviewNode(doc, "details", "clm-proposal-text");
		details.open = textsOpen.has(item.id);
		details.addEventListener("toggle", () => {
			if (details.open) textsOpen.add(item.id);
			else textsOpen.delete(item.id);
		});
		const summary = overviewNode(doc, "summary", "", "What was sent");
		summary.setAttribute("aria-label", accessibleLabel("What was sent", item.title));
		summary.dataset.clmOverviewControl = `notice-text-${item.id}`;
		controls.push(summary);
		details.append(summary);
		if (item.attachments.length > 0) details.append(fileList(item));
		details.append(overviewNode(doc, "p", "clm-message-body", item.body || PROPOSAL_NO_TEXT));
		return details;
	}

	/** Whether the person's own change to this notice waits; false for a new notice (null). */
	function ownChangeWaits(noticeId) {
		return noticeId !== null && list !== null && list.waiting.some((item) => item.mine && item.noticeId === noticeId);
	}

	function draw() {
		const restoreFocus = preserveContainedFocus(
			node,
			(active) => active.dataset?.clmOverviewControl ?? null,
			(key) => controls.find((control) => control.dataset.clmOverviewControl === key) ?? fileRows.get(key)?.lastElementChild ?? null
		);
		controls = [];
		const parts = [];
		if (rights.canPropose) {
			controls.push(write);
			parts.push(write);
		}
		if (unread) {
			parts.push(renderLoadErrorState(
				null,
				"The notices waiting for approval could not be loaded. Check your connection and try again.",
				() => load(),
				{ doc, focusAlert: false, focusTarget: () => controls[0] ?? null }
			).card);
		}
		if (list?.waiting.length) parts.push(waitingSection());
		if (list?.answered.length) parts.push(answeredList());
		node.replaceChildren(...parts);
		node.hidden = parts.length === 0;
		for (const [key, row] of fileRows) {
			if (!node.contains(row)) fileRows.delete(key);
		}
		for (const id of changeControls.keys()) showChangeControl(id);
		hold(busy);
		restoreFocus();
	}

	/** A second change to the same notice is refused while the first waits, which stands above with "Take back". */
	function showChangeControl(noticeId) {
		const { control, waits } = changeControls.get(noticeId);
		const isWaiting = ownChangeWaits(noticeId);
		control.hidden = !rights.canPropose || isWaiting;
		waits.hidden = !rights.canPropose || !isWaiting;
	}

	/** One thing at a time: while it is on its way, nothing else here can be pressed. */
	function hold(on) {
		busy = on;
		for (const control of controls) control.disabled = on;
	}

	/* Reading. */

	/** Takes in a list. A draft whose answer was lost, and that waits there word for word with its files, was sent. */
	function accept(next) {
		// WordPress may list the files in another order, and has names of its own for some.
		const sizes = (files) => files.map(({ byteSize }) => byteSize).sort();
		list = next;
		unread = false;
		drafts = drafts.filter(({ sent, form, files }) => !next.waiting.some((item) => (
			item.id === sent?.id && JSON.stringify([proposalValues(item, item.expiryDays), sizes(item.attachments)]) === JSON.stringify([form.sent(), sizes(files)])
		)));
	}

	/** Takes everything off the page. What the person wrote and did not send stays in memory. */
	function hide() {
		generation += 1;
		rights = noticeBoardRights(null);
		list = null;
		unread = false;
		draw();
	}

	/**
	 * Reads what waits. "read"; "failed", which the page says; "ended" when the shell has dealt with
	 * an ended connection; or "gone" when this device may not read it (any more).
	 */
	async function read() {
		if (!rights.canPropose && !rights.canApprove) return "gone";
		generation += 1;
		const asked = generation;
		try {
			const next = await requests.list();
			if (asked !== generation) return "gone";
			accept(next);
			draw();
			return "read";
		} catch (error) {
			if (asked !== generation) return "gone";
			if (error?.status === 404 || isForbidden(error)) {
				// An older plugin again, or not an elder any more: the board is as it is without this.
				hide();
				return "gone";
			}
			if (await failed(error)) return "ended";
			if (asked !== generation) return "gone";
			unread = true;
			draw();
			return "failed";
		}
	}

	/** The board read again, for something here: the shell's own load() after it is not needed then. */
	async function boardAgain() {
		const before = busy;
		const begun = session;
		hold(true);
		try {
			return await readBoard();
		} catch {
			return null;
		} finally {
			if (begun === session) hold(before);
		}
	}

	/**
	 * Sends one change, and takes in the list it is answered with. Resolves to { ended, error }: ended
	 * when the connection has ended and there is nothing left to say, else error is null once the
	 * change is made. When WordPress refuses because something is not as it is on this page, the board
	 * and the list are read again first.
	 */
	async function change(send) {
		const begun = session;
		generation += 1;
		const asked = generation;
		hold(true);
		let error = null;
		try {
			const next = await send();
			if (asked === generation) accept(next);
		} catch (problem) {
			error = problem;
		}
		let ended = begun !== session || (error !== null && !isForbidden(error) && await failed(error));
		if (!ended && error !== null && [403, 404, 409].includes(error.status)) {
			await boardAgain();
			ended = begun !== session || await read() === "ended";
		}
		if (!ended && error !== null && !isRefusal(error)) changed(null);
		if (begun === session) hold(false);
		return { ended, error };
	}

	/* Approving. */

	const aboutOf = (item) => `“${nameOf(item)}”, from ${item.authorName}.`;

	function askAbout(item, opener) {
		const isChange = item.kind === "change";
		const then = isChange
			? "The notice on the board is changed now. Phones are not told again."
			: "It goes on the notice board now, and the phones of those who see it are told there is a new notice.";
		const files = noticeFilesText(item.attachments);
		confirm({
			title: `Approve this ${isChange ? "change" : "notice"}?`,
			body: `${aboutOf(item)}${item.audienceLabel ? ` For: ${item.audienceLabel}.` : ""}${files ? ` Attached: ${files}.` : ""}\n\n${then} You can’t change your answer afterwards.`,
			confirmLabel: "Approve",
			danger: false,
			opener,
		}, () => approve(item, opener));
	}

	async function approve(item, control) {
		if (busy) return;
		const said = `Approved: ${nameOf(item)}.`;
		control.textContent = "Approving…";
		const { ended, error } = await change(() => requests.approve(item.id, item.attachments.map(({ id }) => id)));
		if (ended) return;
		draw();
		if (error !== null) {
			say(messageOf(error, "The answer could not be saved."), "error", true);
			return;
		}
		changed(list);
		await boardAgain();
		say(said, "success", true);
	}

	/** Asks once before "Not approved", with room for a reason. What was typed stays when it is closed. */
	function askWhyNot(item, opener) {
		const isChange = item.kind === "change";
		openDialog((overlay, dialog) => {
			overlay.append(
				overviewNode(doc, "h2", "clm-section-title", "Answer “Not approved”?"),
				overviewNode(doc, "p", "", aboutOf(item)),
				overviewNode(doc, "p", "", `${isChange
					? `The notice stays as it is, and ${item.authorName} can see that the change was not approved.`
					: `It does not go on the notice board, and ${item.authorName} can see that it was not approved.`} You can’t change your answer afterwards.`)
			);
			let reason = null;
			const most = list?.decisionNoteMaxChars ?? null;
			if (most !== null) {
				reason = doc.createElement("textarea");
				reason.rows = 3;
				reason.value = reasons.get(item.id) ?? "";
				reason.addEventListener("input", () => reasons.set(item.id, reason.value));
				const field = overviewNode(doc, "div", "clm-notice-form");
				field.append(
					coreLabeledControl(doc, `Reason (optional, up to ${most} characters)`, reason),
					overviewNode(doc, "p", "clm-help", item.outdated
						? `Without a reason, ${item.authorName} reads that the notice was changed or taken down meanwhile.`
						: `${item.authorName} reads it with your answer, and can correct the text and send it again.`)
				);
				overlay.append(field);
			}
			const control = overviewNode(doc, "button", "clm-button clm-button--primary", "Not approved");
			control.type = "button";
			control.addEventListener("click", () => {
				const note = reason?.value.trim() ?? "";
				if (most !== null && Array.from(note).length > most) dialog.say(`The reason can be up to ${most} characters.`, "error");
				else decline(item, note, dialog, control);
			});
			overlay.append(control);
		}, opener);
	}

	async function decline(item, note, dialog, control) {
		if (busy) return;
		dialog.say("", "error");
		dialog.saving(true);
		control.disabled = true;
		control.textContent = "Saving…";
		const { ended, error } = await change(() => requests.decline(item.id, note));
		dialog.saving(false);
		control.disabled = false;
		control.textContent = "Not approved";
		if (ended) return;
		draw();
		if (error !== null) {
			const text = messageOf(error, "The answer could not be saved.");
			// Somebody else may have answered it, or its author took it back: nothing is left to ask then.
			if (dialog.isOpen() && list?.waiting.some(({ id }) => id === item.id)) {
				dialog.say(text, "error");
				return;
			}
			if (dialog.isOpen()) closeDialog();
			say(text, "error", true);
			return;
		}
		reasons.delete(item.id);
		if (dialog.isOpen()) closeDialog();
		changed(list);
		say(`Not approved: ${nameOf(item)}.`, "success", true);
	}

	/* Writing. */

	/** The draft of a notice nothing is written of yet, or the change of one that is as it is. */
	function newDraft(noticeId = null, revision = null, start = proposalValues({ title: "", body: "", category: "general", audienceType: "all" }, DEFAULT_PROPOSAL_DAYS)) {
		// now: what the notice says, when that is not what this was written on. sent: the last try.
		// files: those of a new notice, in fileField while its form is there. One that was sent before has
		// an id, and sentWith is the one it was sent with.
		// revises: what was not approved, when this is its text; opened: what such a form began with.
		// resends: its identifier, for WordPress, which takes the text once.
		return { noticeId, revision, start, values: start, files: [], fileField: null, now: null, notes: [], sent: null, isReopened: false, form: null, revises: null, opened: null, resends: null };
	}

	/** Puts what was written in [earlier] in place of what [draft] has. A change has no files of its own. */
	function takeOver(draft, earlier) {
		draft.values = earlier.form.values();
		if (draft.noticeId === null) draft.files = earlier.files;
	}

	/**
	 * What was written for this notice, or for a new one (null), and not sent. The text of one that was
	 * not approved has its own button: see openRevision().
	 */
	function unsentDraft(noticeId) {
		drafts = drafts.filter(({ start, form, files }) => files.length > 0 || JSON.stringify(form.values()) !== JSON.stringify(start));
		const draft = drafts.filter((other) => other.noticeId === noticeId && other.revises === null).at(-1);
		return draft ? Object.assign(draft, { values: draft.form.values(), notes: [PROPOSAL_UNSENT_TEXT], isReopened: true }) : null;
	}

	/** What a notice says, to start a form with. */
	function startValues(notice, expiryDays) {
		if (notice.audienceGroupId) groupLabels.set(notice.audienceGroupId, notice.audienceLabel || "Group");
		return proposalValues(notice, expiryDays);
	}

	function formOf(draft) {
		const groups = [...(list?.groups ?? [])];
		for (const { audienceGroupId: id } of [draft.start, draft.values]) {
			if (id !== null && !groups.some((group) => group.id === id)) groups.push({ id, label: groupLabels.get(id) });
		}
		const isChange = draft.noticeId !== null;
		return noticeProposalForm(doc, {
			values: draft.values,
			groups,
			keepsEnd: isChange && !draft.start.isStanding,
			// A revision has a mark for each file of its notice after a dash.
			textOptional: isChange ? textOptional && draft.revision.includes("-") : draft.files.length > 0,
			takesFiles: !isChange && list?.fileLimits?.filesEnabled === true,
		});
	}

	/** Puts the files of a new notice in its form. [control] sends it, and waits while a file is read. */
	function addFileField(draft, limits, dialog, control) {
		draft.fileField = noticeFileField(doc, {
			limits,
			files: draft.files,
			textOptional: true,
			reading: (on) => {
				if (on) dialog.say("", "error");
				dialog.saving(on);
				control.disabled = on;
			},
			failed: (text) => dialog.say(text, "error"),
			changed: (files) => {
				draft.files = files;
				draft.form.setTextOptional(files.length > 0);
			},
			openButton: (file) => {
				if (!file.id) return null;
				const open = openButton(file.sentWith, file, dialog.isOpen, (text, kind) => {
					dialog.say(text, kind);
					// The message is at the end of the form, and it says to tap this button.
					if (kind === "success") open.focus();
				});
				return open;
			},
			focusAfter: () => control,
		});
		draft.form.titleField.after(...draft.fileField.nodes);
	}

	function openForm(draft, opener) {
		if (!drafts.includes(draft)) drafts.push(draft);
		draft.form = formOf(draft);
		const isChange = draft.noticeId !== null;
		openDialog((overlay, dialog) => {
			overlay.append(
				overviewNode(doc, "h2", "clm-section-title", isChange ? "Change this notice" : "Write a notice"),
				...[...draft.notes, ...(draft.now === null ? [] : [PROPOSAL_COMPARE_TEXT])].map((note) => overviewNode(doc, "p", "clm-help", note))
			);
			if (draft.isReopened) {
				const again = overviewNode(doc, "button", "clm-button", "Start again");
				again.type = "button";
				again.addEventListener("click", () => {
					if (busy || control.disabled) return;
					drafts = drafts.filter((other) => other !== draft);
					openForm(draft.revises === null ? newDraft(draft.noticeId, draft.revision, draft.start) : revisionDraft(draft.revises), opener);
				});
				overlay.append(again);
			}
			if (draft.now !== null) overlay.append(proposalVersion(doc, "h3", "The notice now", proposalFields(draft.now, proposalCurrentEnd(draft.now))));
			const control = overviewNode(doc, "button", "clm-button clm-button--primary", "Send for approval");
			control.type = "button";
			control.addEventListener("click", () => send(draft, dialog, control));
			const limits = isChange ? null : list?.fileLimits ?? null;
			if (limits !== null) addFileField(draft, limits, dialog, control);
			overlay.append(
				draft.form.node,
				...(limits !== null && !limits.filesEnabled && limits.filesSetupMessage ? [overviewNode(doc, "p", "clm-help", limits.filesSetupMessage)] : []),
				overviewNode(doc, "p", "clm-help", "The coordinator or secretary reads it first. Until then only you and they can see it."),
				...(isChange ? [overviewNode(doc, "p", "clm-help", PROPOSAL_CHANGE_TEXT)] : []),
				control
			);
		}, opener);
	}

	async function openNew() {
		// The form needs the groups to choose from.
		if (list === null) {
			write.textContent = "Opening…";
			hold(true);
			const outcome = await read();
			hold(false);
			write.textContent = "Write a notice";
			if (outcome === "failed") say("The form could not be opened. Check your connection and try again.", "error", true);
			if (outcome !== "read") return;
		}
		// Safari does not focus a button that is pressed, and a disabled one has lost the focus.
		focusElement(write);
		openForm(unsentDraft(null) ?? newDraft(), write);
	}

	/**
	 * The notice to change and its revision; null when there is none to change, which is said. The list
	 * is read first and the board after it: the text in the form is then never older than its
	 * revision, and WordPress refuses the change when the notice says something else by now.
	 */
	async function readForChange(noticeId) {
		const outcome = await read();
		if (outcome === "failed") say("The notice could not be opened. Check your connection and try again.", "error", true);
		if (outcome !== "read") return null;
		if (ownChangeWaits(noticeId)) {
			say("Your earlier change to this notice still waits for approval. Take it back first.", "error", true);
			return null;
		}
		const revision = list.notices.find(({ id }) => id === noticeId)?.revision ?? null;
		const notices = await boardAgain();
		if (notices === null || !rights.canPropose) return null;
		const notice = notices.find(({ id }) => id === noticeId) ?? null;
		if (notice === null || revision === null) {
			say("That notice is no longer showing.", "error", true);
			return null;
		}
		return { notice, revision };
	}

	async function openChange(noticeId, control) {
		control.textContent = "Opening…";
		control.disabled = true;
		hold(true);
		const found = await readForChange(noticeId);
		hold(false);
		control.textContent = "Change";
		control.disabled = false;
		if (found === null) return;
		const { notice, revision } = found;
		// The board was drawn again, with another button in place of the one that was pressed.
		const opener = changeControls.get(noticeId)?.control ?? control;
		focusElement(opener);
		const start = startValues(notice, null);
		const draft = unsentDraft(noticeId);
		if (draft !== null && draft.revision !== revision) {
			Object.assign(draft, { revision, start, now: { ...notice, ...start } });
		}
		openForm(draft ?? newDraft(noticeId, revision, start), opener);
	}

	/**
	 * A draft with the words and the files of one that was sent before, on the notice as this list has
	 * it: what was changed since is then refused, not written over.
	 */
	function draftFrom(item, note) {
		const revision = list?.notices.find(({ id }) => id === item.noticeId)?.revision ?? null;
		const isNew = item.current === null || revision === null;
		const draft = isNew ? newDraft() : newDraft(item.noticeId, revision, startValues(item.current, null));
		draft.values = startValues(item, item.expiryDays ?? (isNew ? DEFAULT_PROPOSAL_DAYS : null));
		draft.files = item.attachments.map((file) => ({ ...file, sentWith: item.id }));
		draft.notes = note ? [note] : [];
		if (isNew && item.kind === "change") draft.notes.push("The notice you changed is no longer on the board, so this is a new notice now.");
		if (!isNew && item.outdated) draft.now = item.current;
		return draft;
	}

	/** The draft with the words of one that is taken back. [list] is still the one it is taken from. */
	function takenBackDraft(item) {
		return Object.assign(draftFrom(item, "It does not wait for approval any more. Send it again when it is ready."), { resends: item.revises });
	}

	/** The draft with the words of one that was not approved. */
	function revisionDraft(item) {
		const draft = draftFrom(item, item.decisionNote ? `Not approved. Reason: ${item.decisionNote}` : "Not approved. Correct it, then send it again.");
		return Object.assign(draft, { revises: item, opened: { words: JSON.stringify(draft.values), files: draft.files }, resends: item.resent === null ? null : item.id });
	}

	/** Opens the text of one that was not approved, or what was made of it before and not sent yet. */
	function openRevision(item, opener) {
		const draft = revisionDraft(item);
		// Also what was sent again and taken back since.
		const isOfIt = ({ revises, resends }) => revises?.id === item.id || resends === item.id;
		const earlier = drafts.filter(isOfIt).at(-1);
		drafts = drafts.filter((other) => !isOfIt(other));
		if (earlier && (earlier.files !== earlier.opened?.files || JSON.stringify(earlier.form.values()) !== earlier.opened.words)) {
			takeOver(draft, earlier);
			const keepsEnd = !draft.values.isStanding && draft.values.expiryDays === null;
			// The end date to keep has gone with the notice.
			if (keepsEnd && draft.noticeId === null) draft.values.expiryDays = DEFAULT_PROPOSAL_DAYS;
			draft.notes.push(PROPOSAL_UNSENT_TEXT);
			Object.assign(draft, { sent: earlier.sent, isReopened: true });
		}
		focusElement(opener);
		openForm(draft, opener);
	}

	/** Takes back the person's own, and opens the form with its text and files, so that nothing of it is lost. */
	async function takeBack(item, control) {
		control.textContent = "Taking back…";
		const draft = takenBackDraft(item);
		const { ended, error } = await change(() => requests.withdraw(item.id));
		if (ended) return;
		draw();
		if (error !== null) {
			if (!isRefusal(error)) {
				// It may be taken back, and then no list has its text any more. When it still waits in the
				// next one, accept() drops this.
				draft.sent = { id: item.id, words: "", isLost: false, isUsed: true };
				draft.form = formOf(draft);
				drafts.push(draft);
			}
			say(messageOf(error, "The notice could not be taken back."), "error", true);
			return;
		}
		changed(list);
		// Other words for it, refused because this one waited, are the newer ones.
		const newer = drafts.filter(({ sent }) => sent?.id === item.id).at(-1);
		if (newer) takeOver(draft, newer);
		drafts = drafts.filter(({ sent }) => sent?.id !== item.id);
		focusElement(write);
		openForm(draft, write);
	}

	/**
	 * The identifier to send a draft with. It stays the same until WordPress has answered, so that a
	 * notice whose answer was lost is never there twice. After an answer other words or files are another
	 * notice; and one whose identifier is used up gets another as soon as that one does not wait.
	 */
	function identifierFor(sent, words, files) {
		const isSame = sent !== null && (sent.isUsed
			? list !== null && list.waiting.some(({ id }) => id === sent.id)
			: sent.isLost || (sent.words === words && sent.files === files));
		return isSame ? sent.id : globalThis.crypto.randomUUID();
	}

	async function send(draft, dialog, control) {
		if (busy) return;
		let payload;
		try {
			payload = draft.form.payload();
		} catch (error) {
			dialog.say(error.message, "error", error.control ?? null);
			return;
		}
		if (!drafts.includes(draft)) drafts.push(draft);
		const words = JSON.stringify(payload);
		const { files } = draft;
		const id = identifierFor(draft.sent, words, files);
		const wasLost = draft.sent?.id === id && draft.sent.isLost;
		dialog.say("", "error");
		dialog.saving(true);
		control.disabled = true;
		control.textContent = "Sending…";
		const { ended, error } = await change(() => requests.send({
			id,
			...(draft.noticeId === null ? {} : { noticeId: draft.noticeId, revision: draft.revision }),
			...payload,
			...(files.length === 0 ? {} : {
				attachments: files.map((file) => (file.id ? { id: file.id } : { fileName: file.fileName, mimeType: file.mimeType, contentBase64: file.contentBase64 })),
			}),
			...(draft.resends === null ? {} : { revises: draft.resends }),
		}));
		draft.sent = { id, words, files, isLost: wasLost || (error !== null && !isRefusal(error)), isUsed: PROPOSAL_ID_USED_CODES.has(codeOf(error)) };
		dialog.saving(false);
		control.disabled = false;
		control.textContent = "Send for approval";
		if (ended) return;
		draw();
		if (error !== null) {
			// WordPress keeps the files of what was taken back for a day or so.
			if (codeOf(error) === "attachment_gone") draft.fileField.setFiles(draft.files.filter((file) => !file.id));
			const still = `Your ${files.length > 0 ? "notice" : "text"} is still here. You can send it again: it will be there only once.`;
			const text = messageOf(error, "The notice could not be sent.") + (isRefusal(error) ? "" : ` ${still}`);
			if (dialog.isOpen()) dialog.say(text, "error");
			else say(text, "error", true);
			return;
		}
		drafts = drafts.filter((other) => other !== draft);
		if (dialog.isOpen()) {
			closeDialog();
			// "Change", where the focus goes back to, has just made way for the words that it waits.
			const waits = draft.noticeId === null ? null : changeControls.get(draft.noticeId)?.waits ?? null;
			if (waits !== null && !waits.hidden) focusElement(waits);
		}
		changed(list);
		say("Sent for approval.", "success");
	}

	/* For the shell. */

	/**
	 * Takes in an answer of GET /messages?board=1, which says what this device may do; or null while a
	 * saved copy is on the page. Without either right nothing is shown and nothing is read.
	 */
	function take(response) {
		textOptional = response?.textOptional === true;
		let filesChanged = false;
		if (response === null || response === undefined) {
			if (boardFiles.size > 0) {
				boardFiles.clear();
				filesChanged = true;
			}
		} else if (Array.isArray(response.messages)) {
			const before = JSON.stringify([...boardFiles.entries()]);
			boardFiles.clear();
			for (const entry of response.messages) {
				if (typeof entry?.id !== "string") continue;
				const rawAttachments = Array.isArray(entry.attachments) ? entry.attachments : (Array.isArray(entry.files) ? entry.files : []);
				if (rawAttachments.length === 0) continue;
				const normalized = rawAttachments
					.filter((file) => file && typeof file.id === "string" && typeof (file.fileName ?? file.name) === "string")
					.map((file) => ({
						id: file.id,
						fileName: file.fileName ?? file.name,
						mimeType: file.mimeType ?? "",
						byteSize: Number(file.byteSize) || 0,
					}));
				if (normalized.length > 0) boardFiles.set(entry.id, normalized);
			}
			filesChanged = JSON.stringify([...boardFiles.entries()]) !== before;
		}
		const next = noticeBoardRights(response);
		if (next.canPropose === rights.canPropose && next.canApprove === rights.canApprove) {
			if (filesChanged && list !== null && list.waiting.some((item) => item.kind === "change")) draw();
			return;
		}
		hide();
		rights = next;
		draw();
	}

	/** Reads what waits, and draws it. Resolves true when it did; not while something is being sent. */
	async function load() {
		return !busy && await read() === "read";
	}

	/**
	 * "Change" for one notice on the board, or null for who does not send notices for approval. While
	 * their own change to it waits, it says so instead.
	 */
	function changeButton(notice) {
		if (!rights.canPropose) return null;
		const about = notice.title || `Notice from ${notice.authorName}`;
		const control = button(`notice-change-${notice.id}`, "clm-board-open-btn", "Change", about, () => openChange(notice.id, control));
		const waits = overviewNode(doc, "span", "clm-help", PROPOSAL_WAITS_TEXT);
		waits.tabIndex = -1;
		waits.dataset.clmOverviewControl = `notice-change-waits-${notice.id}`;
		changeControls.set(notice.id, { control, waits });
		showChangeControl(notice.id);
		const place = overviewNode(doc, "div", "clm-notice-change");
		place.append(control, waits);
		return place;
	}

	/** The connection has ended: nothing of this stays, on the page or in memory. */
	function clear() {
		session += 1;
		busy = false;
		drafts = [];
		reasons.clear();
		textsOpen.clear();
		answersFold = null;
		groupLabels.clear();
		boardFiles.clear();
		hide();
		changeControls.clear();
	}

	return Object.freeze({ node, take, load, changeButton, clear });
}

// The longest values WordPress sends: a 200-character title, and a speaker's
// name (a local first and last name of up to 100 each, or a visiting name of
// up to 120).
const PUBLIC_TALK_TITLE_LIMIT = 200;
const PUBLIC_TALK_SPEAKER_LIMIT = 201;

function publicTalkText(value, field, maximum) {
	if (typeof value !== "string" || Array.from(value).length > maximum || CONTROL_PATTERN.test(value)) {
		throw new Error(`Invalid public talk ${field}.`);
	}
	return value;
}

// Group labels are up to 120 characters in WordPress; a congregation has at most 200 groups.
const HOSPITALITY_GROUP_LABEL_LIMIT = 120;
const HOSPITALITY_MAX_GROUPS = 200;

/**
 * A talk's hospitality as this person sees it. groups (since plugin 0.1.192)
 * lists the groups whose publishers may offer, as {id, label}; it is empty
 * when anyone may.
 */
export function parsePublicTalkHospitality(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid public talk hospitality.");
	}
	const { canOffer, arranged, mine } = raw;
	if (typeof canOffer !== "boolean" || typeof arranged !== "boolean" || typeof mine !== "boolean" || (mine && !arranged)) {
		throw new Error("Invalid public talk hospitality.");
	}
	const groups = raw.groups === undefined ? [] : raw.groups;
	if (!Array.isArray(groups) || groups.length > HOSPITALITY_MAX_GROUPS) {
		throw new Error("Invalid public talk hospitality.");
	}
	const parsed = groups.map((group) => {
		if (!group || typeof group !== "object" || !Number.isInteger(group.id) || group.id < 1 || group.id > 65535) {
			throw new Error("Invalid public talk hospitality.");
		}
		return Object.freeze({ id: group.id, label: publicTalkText(group.label, "hospitality group", HOSPITALITY_GROUP_LABEL_LIMIT) });
	});
	return Object.freeze({ canOffer, arranged, mine, groups: Object.freeze(parsed) });
}

/**
 * Who looks after a speaker's hospitality, for a publisher of another group:
 * "Group 2 is looking after hospitality for this speaker." Groups are named
 * by their WordPress labels, in display order.
 */
export function hospitalityGroupsText(groups) {
	const labels = groups.map((group) => group.label);
	const named = labels.length === 1 ? labels[0] : `${labels.slice(0, -1).join(", ")} and ${labels.at(-1)}`;
	return `${named} ${labels.length === 1 ? "is" : "are"} looking after hospitality for this speaker.`;
}

/** What a publisher of a named group is told above the offer. */
export const OWN_GROUP_HOSPITALITY_TEXT = "Your group is looking after hospitality for this speaker.";

/** Added when a host withdrawing could not offer again (they offered before the groups were named). */
export const NO_OFFER_AFTER_WITHDRAW_TEXT = "If you withdraw, you can't offer again.";

/**
 * A weekend with a livestream from the branch office instead of a public talk and the Watchtower
 * study (since plugin 0.1.337): its title and who prays, a name null while nobody is chosen or
 * while it waits to be published. Null for a talk, and for a livestream this app cannot read, which
 * then shows as the talk WordPress words it as for older apps.
 */
export function parseTalkLivestream(raw) {
	try {
		scheduleObject(raw, "livestream");
		const title = scheduleText(raw.title, "livestream title", PUBLIC_TALK_TITLE_LIMIT).trim();
		if (title === "") return null;
		return Object.freeze({
			title,
			openingPrayerParticipantId: scheduleParticipantId(raw.openingPrayerParticipantId, "opening prayer"),
			openingPrayerName: scheduleText(raw.openingPrayerName, "opening prayer") || null,
			closingPrayerParticipantId: scheduleParticipantId(raw.closingPrayerParticipantId, "closing prayer"),
			closingPrayerName: scheduleText(raw.closingPrayerName, "closing prayer") || null,
		});
	} catch {
		return null;
	}
}

/**
 * A livestream's row without the words it has for apps that show it as a talk (its title with the
 * names in it, "Branch programme" as the speaker, "Not needed" for the others), so that none of them is
 * shown, however long they are. A talk's row stays as it is.
 */
export function talkRowWithoutLegacyWords(raw, livestream) {
	if (!livestream) return raw;
	return { ...raw, title: livestream.title, speakerName: "", chairmanName: null, watchtowerReaderName: null, hospitality: null };
}

/** The congregation's next public talk, or the livestream in its place, from GET assignments; null when none is scheduled. */
export function parseNextPublicTalk(raw) {
	if (raw === null || raw === undefined) return null;
	if (typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid next public talk.");
	}
	if (typeof raw.id !== "string" || !DEVICE_ID_PATTERN.test(raw.id) || !isValidIsoDate(raw.date)) {
		throw new Error("Invalid next public talk.");
	}
	const talkNumber = raw.talkNumber;
	if (talkNumber !== null && !(Number.isInteger(talkNumber) && talkNumber >= 1 && talkNumber <= 999)) {
		throw new Error("Invalid public talk number.");
	}
	if (typeof raw.isLocal !== "boolean") {
		throw new Error("Invalid next public talk.");
	}
	const livestream = parseTalkLivestream(raw.livestream);
	const row = talkRowWithoutLegacyWords(raw, livestream);
	return Object.freeze({
		id: raw.id,
		date: raw.date,
		talkNumber,
		title: publicTalkText(row.title, "title", PUBLIC_TALK_TITLE_LIMIT),
		speakerName: publicTalkText(row.speakerName, "speaker", PUBLIC_TALK_SPEAKER_LIMIT),
		isLocal: raw.isLocal,
		// There is nobody to be a host for.
		hospitality: livestream ? null : parsePublicTalkHospitality(raw.hospitality),
		livestream,
	});
}

/*
 * The read-only congregation schedule (GET /schedule) for the participant web
 * app, since plugin 0.1.221: the view an Android participant phone has. Only
 * what that view shows is kept; the answer's change policies, row versions,
 * state tokens and any manager fields are ignored, so nothing here can offer
 * a change even if the server said one was allowed.
 */
const SCHEDULE_MAX_WEEKS = 1000;
const SCHEDULE_MAX_PARTS = 3000;
const SCHEDULE_MAX_SLOTS = 5000;
const SCHEDULE_MAX_SUPPORT = 3000;
const SCHEDULE_MAX_SERVICE = 1000;
const SCHEDULE_MAX_TALKS = 1000;
const SCHEDULE_MAX_WEEKENDS = 400;
const SCHEDULE_MAX_SUPPORT_ROLES = 200;
const SCHEDULE_ID_PATTERN = /^[A-Za-z0-9:_-]{1,64}$/;
const SCHEDULE_KEY_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
const SCHEDULE_MONTH_PATTERN = /^\d{4}-(?:0[1-9]|1[0-2])$/;
const SCHEDULE_MONTHS = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

function scheduleObject(value, what) {
	if (!value || typeof value !== "object" || Array.isArray(value)) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

function scheduleList(value, what, maximum) {
	if (value === undefined || value === null) return [];
	if (!Array.isArray(value) || value.length > maximum) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

/** Text of up to [maximum] characters with no control marks; empty when absent. */
function scheduleText(value, what, maximum = 500) {
	if (value === undefined || value === null) return "";
	if (typeof value !== "string" || Array.from(value).length > maximum || CONTROL_PATTERN.test(value)) {
		throw new Error(`Invalid schedule ${what}.`);
	}
	return value;
}

function scheduleId(value, what) {
	if (typeof value !== "string" || !SCHEDULE_ID_PATTERN.test(value)) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

/** A linked participant id, or null when nobody is linked. */
function scheduleParticipantId(value, what) {
	if (value === undefined || value === null || value === "") return null;
	return scheduleId(value, what);
}

function scheduleDate(value, what) {
	if (!isValidIsoDate(value)) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

function scheduleOptionalDate(value, fallback, what) {
	if (value === undefined || value === null || value === "") return fallback;
	return scheduleDate(value, what);
}

function scheduleNumber(value, what, maximum) {
	if (value === undefined || value === null) return null;
	if (!Number.isSafeInteger(value) || value < 0 || value > maximum) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

function scheduleFlag(value) {
	return value === true;
}

function scheduleAssignment(raw) {
	if (raw === undefined || raw === null) return null;
	scheduleObject(raw, "assignment");
	return Object.freeze({
		id: scheduleId(raw.id, "assignment"),
		role: scheduleText(raw.role, "assignment role", 64),
		participantId: scheduleParticipantId(raw.participantId, "assignment participant"),
		displayName: scheduleText(raw.displayName, "assignment name"),
	});
}

/**
 * One week's parts. The slots are the server's assignmentSlots (a role and
 * who holds it); a server that sends none has them made from the assignments.
 */
function scheduleParts(raw, counts) {
	return scheduleList(raw, "parts", SCHEDULE_MAX_PARTS).map((part) => {
		scheduleObject(part, "part");
		counts.parts += 1;
		if (counts.parts > SCHEDULE_MAX_PARTS) throw new Error("The schedule is too large.");
		const assignments = scheduleList(part.assignments, "assignments", 100).map(scheduleAssignment);
		const slots = Array.isArray(part.assignmentSlots)
			? scheduleList(part.assignmentSlots, "slots", 100).map((slot) => {
				scheduleObject(slot, "slot");
				return Object.freeze({
					role: scheduleText(slot.role, "slot role", 64),
					classroom: scheduleText(slot.classroom, "slot classroom", 32) || "main",
					assignment: scheduleAssignment(slot.assignment),
				});
			})
			: assignments.map((assignment) => Object.freeze({ role: assignment.role, classroom: "main", assignment }));
		counts.slots += slots.length;
		if (counts.slots > SCHEDULE_MAX_SLOTS) throw new Error("The schedule is too large.");
		return Object.freeze({
			id: scheduleId(part.id, "part"),
			section: scheduleText(part.section, "part section", 64),
			partNumber: scheduleNumber(part.partNumber, "part number", 1000) ?? 0,
			title: scheduleText(part.title, "part title"),
			duration: scheduleNumber(part.duration, "part duration", 1000),
			partType: scheduleText(part.partType, "part type", 64),
			songNumber: scheduleNumber(part.songNumber, "song number", 1000),
			startTimeOverride: scheduleText(part.startTimeOverride, "part start time", 16) || null,
			circuitVisitRole: scheduleText(part.circuitVisitRole, "circuit visit role", 64) || null,
			externalSpeakerName: scheduleText(part.externalSpeakerName, "visiting speaker", 190) || null,
			slots: Object.freeze(slots),
		});
	});
}

function scheduleSupportAssignments(raw, counts) {
	return scheduleList(raw, "support team", 100).map((row) => {
		scheduleObject(row, "support assignment");
		counts.support += 1;
		if (counts.support > SCHEDULE_MAX_SUPPORT) throw new Error("The schedule is too large.");
		const role = scheduleText(row.role, "support role", 64);
		const meetingScope = scheduleText(row.meetingScope, "support meetings", 16);
		return Object.freeze({
			id: scheduleId(row.id, "support assignment"),
			role,
			roleLabel: scheduleText(row.roleLabel, "support role label", 200) || role,
			meetingScope: ["midweek", "weekend"].includes(meetingScope) ? meetingScope : "both",
			participantId: scheduleParticipantId(row.participantId, "support participant"),
			displayName: scheduleText(row.displayName, "support name"),
		});
	});
}

function scheduleWeek(raw, counts) {
	scheduleObject(raw, "week");
	const meetingDate = scheduleDate(raw.meetingDate, "meeting date");
	return Object.freeze({
		id: scheduleId(raw.id, "week"),
		bibleReading: scheduleText(raw.bibleReading, "Bible reading"),
		meetingDate,
		nominalMeetingDate: scheduleOptionalDate(raw.nominalMeetingDate, meetingDate, "meeting date"),
		weekendDate: scheduleOptionalDate(raw.weekendDate, scheduleOptionalDate(raw.sundayDate, meetingDate, "weekend date"), "weekend date"),
		// The month its midweek meeting and support team are published with.
		scheduleMonth: SCHEDULE_MONTH_PATTERN.test(raw.scheduleMonth) ? raw.scheduleMonth : scheduleOwnerMonth(meetingDate),
		// Both meetings, and since schema 1.0.85 each of them.
		cancelled: scheduleFlag(raw.cancelled),
		midweekCancelled: scheduleFlag(raw.cancelled) || scheduleFlag(raw.midweekCancelled),
		weekendCancelled: scheduleFlag(raw.cancelled) || scheduleFlag(raw.weekendCancelled),
		circuitVisit: scheduleFlag(raw.circuitVisit),
		rescheduled: scheduleFlag(raw.rescheduled),
		parts: Object.freeze(scheduleParts(raw.parts, counts)),
		supportAssignments: Object.freeze(scheduleSupportAssignments(raw.supportAssignments, counts)),
	});
}

function scheduleServiceAssignment(raw) {
	scheduleObject(raw, "service assignment");
	const kind = scheduleText(raw.kind, "service kind", 64);
	if (kind === "") throw new Error("Invalid schedule service kind.");
	return Object.freeze({
		id: scheduleId(raw.id, "service assignment"),
		kind,
		kindLabel: scheduleText(raw.kindLabel, "service kind label", 200) || kind,
		date: scheduleDate(raw.date, "service date"),
		groupLabel: scheduleText(raw.groupLabel, "service group", 200),
		participantId: scheduleParticipantId(raw.participantId, "service participant"),
		participantName: scheduleText(raw.participantName, "service name") || null,
		needsReview: scheduleFlag(raw.needsReview),
	});
}

const SCHEDULE_TALK_ROLES = Object.freeze(["speaker", "chairman", "watchtowerReader", "host", "openingPrayer", "closingPrayer"]);

/**
 * Which of a talk's names wait to be published (since plugin 0.1.329): speaker, which stands for the
 * talk itself (its number, title and song too) or for the livestream, chairman, watchtowerReader and host,
 * and a livestream's openingPrayer and closingPrayer. None when WordPress names none; a role a later
 * plugin adds is left out.
 */
export function parseTalkDraftRoles(raw) {
	const roles = scheduleList(raw, "draft roles", 20).map((role) => {
		if (typeof role !== "string") throw new Error("Invalid schedule draft roles.");
		return role;
	});
	return Object.freeze(SCHEDULE_TALK_ROLES.filter((role) => roles.includes(role)));
}

function schedulePublicTalk(raw) {
	scheduleObject(raw, "public talk");
	const talkNumber = scheduleNumber(raw.talkNumber, "talk number", 999);
	const livestream = parseTalkLivestream(raw.livestream);
	const row = talkRowWithoutLegacyWords(raw, livestream);
	return Object.freeze({
		id: scheduleId(raw.id, "public talk"),
		date: scheduleDate(raw.date, "talk date"),
		talkNumber,
		title: scheduleText(row.title, "talk title", PUBLIC_TALK_TITLE_LIMIT),
		speakerName: scheduleText(row.speakerName, "speaker", PUBLIC_TALK_SPEAKER_LIMIT),
		isLocal: scheduleFlag(raw.isLocal),
		speakerParticipantId: scheduleParticipantId(raw.speakerParticipantId, "speaker"),
		chairmanParticipantId: scheduleParticipantId(raw.chairmanParticipantId, "chairman"),
		chairmanName: scheduleText(row.chairmanName, "chairman") || null,
		watchtowerReaderParticipantId: scheduleParticipantId(raw.watchtowerReaderParticipantId, "Watchtower reader"),
		watchtowerReaderName: scheduleText(row.watchtowerReaderName, "Watchtower reader") || null,
		songNumber: scheduleNumber(raw.songNumber, "song number", 1000),
		cancelled: raw.status === "cancelled",
		// Absent from servers before hospitality (plugin 0.1.177): nothing to offer.
		hospitality: row.hospitality === undefined || row.hospitality === null ? null : parsePublicTalkHospitality(row.hospitality),
		// The two prayers of a livestream from the branch office, or null for a talk.
		livestream,
		// The names this device does not get, because they wait to be published.
		draftRoles: parseTalkDraftRoles(raw.draftRoles),
	});
}

/** What every surface shows for a talk whose title is not known yet. */
export const TITLE_TO_BE_ANNOUNCED = "Title to be announced";

function scheduleWeekend(raw) {
	scheduleObject(raw, "weekend");
	const visit = raw.circuitVisit === undefined || raw.circuitVisit === null
		? null
		: scheduleObject(raw.circuitVisit, "circuit overseer visit");
	const conductor = raw.conductor === undefined || raw.conductor === null
		? null
		: scheduleObject(raw.conductor, "Watchtower conductor");
	return Object.freeze({
		date: scheduleDate(raw.date, "weekend date"),
		circuitVisit: visit && Object.freeze({
			overseerName: scheduleText(visit.overseerName, "circuit overseer") || null,
			publicTalkTitle: scheduleText(visit.publicTalkTitle, "talk title", PUBLIC_TALK_TITLE_LIMIT) || null,
			concludingTalkTitle: scheduleText(visit.concludingTalkTitle, "talk title", PUBLIC_TALK_TITLE_LIMIT) || null,
			closingSongNumber: scheduleNumber(visit.closingSongNumber, "song number", 1000),
			watchtowerMinutes: scheduleNumber(visit.watchtowerMinutes, "study length", 600),
			// The planned talk that is the circuit overseer's own, or null.
			talkId: scheduleText(visit.talkId, "talk", 64) || null,
		}),
		// `needed`, `reason` and `version` only come to a device that manages public talks.
		conductor: conductor && Object.freeze({
			participantId: scheduleParticipantId(conductor.participantId, "Watchtower conductor"),
			name: scheduleText(conductor.name, "Watchtower conductor") || null,
			regular: conductor.regular !== false,
			needed: conductor.needed === true,
			reason: scheduleText(conductor.reason, "reason") || null,
			version: scheduleText(conductor.version, "version", 64) || null,
			// Chosen for this week and not published yet; only whoever plans a schedule gets it.
			...(conductor.draft === true ? { draft: true } : {}),
		}),
	});
}

/**
 * What the weekends of a GET /schedule answer have besides their public talk, soonest first: the
 * circuit overseer's programme, and who conducts the Watchtower study. None from a plugin before
 * 0.1.325.
 */
export function parseScheduleWeekends(raw) {
	if (raw === undefined || raw === null) return Object.freeze([]);
	return Object.freeze(scheduleList(raw, "weekends", SCHEDULE_MAX_WEEKENDS).map(scheduleWeekend));
}

/**
 * Which talk's card each weekend belongs on: `byTalk`, by the talk's id, and `alone` for the
 * weekends whose date has no talk that is held. A talk that has to be moved for a visit is not held.
 */
export function weekendsByTalk(weekends, talks) {
	const byTalk = new Map();
	const alone = [];
	for (const weekend of weekends ?? []) {
		const talk = talks.find((entry) => (
			entry.date === weekend.date && entry.cancelled !== true && entry.status !== "cancelled"
			&& entry.weekendCancelled !== true && entry.displacedByVisit !== true
		));
		if (talk) byTalk.set(talk.id, weekend);
		else alone.push(weekend);
	}
	return Object.freeze({ byTalk, alone: Object.freeze(alone) });
}

/** The id a conductor's part has on the Overview, in a notice and on his Schedule row. The date is not a talk's id. */
export function conductorAnchor(date) {
	return `talk:${date}:watchtower_conductor`;
}

/** The circuit overseer's weekend in words, the same on both web apps: what he gives, how long the study is, and the song. */
export function visitWeekendWords(visit) {
	const speaker = visit.overseerName ?? "Circuit overseer";
	return Object.freeze({
		speaker,
		publicTalk: visit.publicTalkTitle ?? TITLE_TO_BE_ANNOUNCED,
		study: `${visit.watchtowerMinutes ?? 30} minutes`,
		concludingTalk: `${visit.concludingTalkTitle ?? TITLE_TO_BE_ANNOUNCED} — ${speaker}`,
		closingSong: visit.closingSongNumber === null ? "To be announced" : `Song ${visit.closingSongNumber}`,
	});
}

function scheduleSupportRoles(raw) {
	if (raw === undefined || raw === null) return Object.freeze({});
	scheduleObject(raw, "support roles");
	const entries = Object.entries(raw);
	if (entries.length > SCHEDULE_MAX_SUPPORT_ROLES) throw new Error("Invalid schedule support roles.");
	const roles = {};
	for (const [role, definition] of entries) {
		if (!SCHEDULE_KEY_PATTERN.test(role)) throw new Error("Invalid schedule support roles.");
		scheduleObject(definition, "support role");
		const meetingScope = scheduleText(definition.meetingScope, "support meetings", 16);
		Object.defineProperty(roles, role, {
			value: Object.freeze({
				label: scheduleText(definition.label, "support role label", 200) || role,
				enabled: definition.enabled === true,
				meetingScope: ["midweek", "weekend"].includes(meetingScope) ? meetingScope : "both",
			}),
			enumerable: true,
		});
	}
	return Object.freeze(roles);
}

/*
 * Schedules that stay a draft until they are published (since plugin 0.1.329): the midweek meeting,
 * the support roster, the field service schedule and the public talks, each published one month at a
 * time. In a month that is not published every name waits, and what auto-fill chose waits in a published
 * month too. Publishers get no name that waits; whoever plans one of the four gets the names, marked,
 * with a summary of each month (parseScheduleDrafts). The rules and the words are those of the shared
 * fixture mobile-schedule-drafts-v1.json, the same on WordPress and Android.
 */
export const SCHEDULE_DRAFT_KINDS = Object.freeze(["midweek", "support", "service", "publicTalks"]);
/** What each schedule is called where it is published. */
export const SCHEDULE_DRAFT_NAMES = Object.freeze({
	midweek: "midweek schedule",
	support: "support roster",
	service: "field service schedule",
	publicTalks: "public talks",
});
/** The badge beside a name that waits. */
export const DRAFT_BADGE = "Draft";
/** What a publisher reads where a name would be, in a month that is not published. */
export const NOT_PUBLISHED_YET = "Not published yet";
const SCHEDULE_DRAFT_MAX = 400;
const SCHEDULE_DRAFT_MAX_PICKS = 5000;
const SCHEDULE_DRAFT_NOT_HELD = "No meeting on this date: nobody is told.";
const SCHEDULE_DRAFT_PROBLEMS = Object.freeze({
	away: "Away on this date",
	left: "No longer in the congregation",
});

function scheduleMonthKey(value, what) {
	if (typeof value !== "string" || !SCHEDULE_MONTH_PATTERN.test(value)) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

/**
 * The month (YYYY-MM) something on [date] is published with: the month of the Monday of its week. Only
 * the first-week afternoon lead of the field service schedule belongs to the month of its own date.
 */
export function scheduleOwnerMonth(date, serviceKind = "") {
	return (serviceKind === "first_week_afternoon_lead" ? scheduleDate(date, "date") : scheduleWeekStart(date)).slice(0, 7);
}

/** "2030-01" as "January 2030", or as "January" without its year. */
export function scheduleMonthLabel(month, withYear = true) {
	const [year, number] = scheduleMonthKey(month, "month").split("-").map(Number);
	return withYear ? `${SCHEDULE_MONTHS[number - 1]} ${year}` : SCHEDULE_MONTHS[number - 1];
}

/** The months of each schedule that are not published. None from a plugin before 0.1.329, or in a copy saved before it. */
export function parseUnpublishedMonths(raw) {
	const months = raw === undefined || raw === null ? {} : scheduleObject(raw, "unpublished months");
	return Object.freeze(Object.fromEntries(SCHEDULE_DRAFT_KINDS.map((kind) => [
		kind,
		Object.freeze(scheduleList(months[kind], "unpublished months", SCHEDULE_DRAFT_MAX).map((month) => scheduleMonthKey(month, "unpublished month"))),
	])));
}

/** Whether [month] of one of the four schedules is not published yet. */
export function scheduleNotPublished(schedule, kind, month) {
	return schedule?.unpublishedMonths?.[kind]?.includes(month) === true;
}

/**
 * The schedules a week has nothing of because they are not published for its month. A schedule with
 * nothing in all the loaded dates is left out: a congregation that does not use it here has no month
 * published either, and is not told every week that something is still to come.
 */
export function unpublishedScheduleKinds(schedule, weekStart) {
	const month = scheduleOwnerMonth(weekStart);
	const start = scheduleWeekStart(weekStart);
	const meetings = schedule.weeks.find((week) => scheduleWeekStart(week.nominalMeetingDate) === start);
	const inUse = {
		midweek: schedule.weeks.some((week) => week.parts.length > 0),
		// In a week without meetings no support team is still to come, and without its weekend meeting no talk.
		support: !(meetings?.midweekCancelled && meetings.weekendCancelled) && schedule.weeks.some((week) => week.supportAssignments.length > 0),
		service: schedule.serviceAssignments.length > 0,
		publicTalks: !meetings?.weekendCancelled && schedule.publicTalks.length > 0,
	};
	return SCHEDULE_DRAFT_KINDS.filter((kind) => inUse[kind] && scheduleNotPublished(schedule, kind, month));
}

function scheduleServiceHasHolder(assignment) {
	const holder = assignment.kind === "cart_group" ? assignment.groupLabel : assignment.participantName;
	return typeof holder === "string" && holder.trim() !== "";
}

/**
 * The unpublished months of each active schedule kind that have no visible rows in view, either for
 * one week or across all loaded dates ([weekStart] null). Matches Android's ScheduleDraftBar rules:
 * unused schedules are omitted, and months that already have visible rows (or named rows for the
 * service schedule) do not get a duplicate month-level notice.
 */
export function unpublishedScheduleMonths(schedule, weekStart = null) {
	if (!schedule?.unpublishedMonths) {
		return Object.freeze(Object.fromEntries(SCHEDULE_DRAFT_KINDS.map((kind) => [kind, Object.freeze([])])));
	}
	const sections = scheduleSectionsForWeek(schedule, weekStart);
	const start = weekStart === null ? null : scheduleWeekStart(weekStart);
	const weekMonth = weekStart === null ? null : scheduleOwnerMonth(weekStart);
	const meetings = start === null
		? null
		: schedule.weeks.find((week) => scheduleWeekStart(week.nominalMeetingDate) === start);
	const inUse = {
		midweek: schedule.weeks.some((week) => week.parts.length > 0),
		support: (start === null || !(meetings?.midweekCancelled && meetings.weekendCancelled))
			&& schedule.weeks.some((week) => week.supportAssignments.length > 0),
		service: schedule.serviceAssignments.length > 0,
		publicTalks: (start === null || !meetings?.weekendCancelled) && schedule.publicTalks.length > 0,
	};
	const { alone } = weekendsByTalk(sections.weekends, sections.publicTalks);
	const shownMonths = {
		midweek: new Set(sections.meetingWeeks.map((week) => week.scheduleMonth ?? scheduleOwnerMonth(week.meetingDate))),
		support: new Set(sections.supportTeams.map((team) => team.week.scheduleMonth ?? scheduleOwnerMonth(team.week.meetingDate))),
		publicTalks: new Set([
			...sections.publicTalks.map((talk) => scheduleOwnerMonth(talk.date)),
			...alone.map((weekend) => scheduleOwnerMonth(weekend.date)),
			...sections.meetingWeeks.filter((week) => week.weekendCancelled).map((week) => scheduleOwnerMonth(week.weekendDate)),
		]),
	};
	const hasNothingIn = (kind, month) => {
		if (kind === "service") {
			return !sections.serviceAssignments.some(
				(assignment) => scheduleOwnerMonth(assignment.date, assignment.kind) === month && scheduleServiceHasHolder(assignment)
			);
		}
		return !shownMonths[kind].has(month);
	};
	return Object.freeze(Object.fromEntries(SCHEDULE_DRAFT_KINDS.map((kind) => {
		if (!inUse[kind]) return [kind, Object.freeze([])];
		const candidates = weekMonth === null
			? [...new Set(schedule.unpublishedMonths[kind] ?? [])].sort()
			: (scheduleNotPublished(schedule, kind, weekMonth) ? [weekMonth] : []);
		return [kind, Object.freeze(candidates.filter((month) => hasNothingIn(kind, month)))];
	})));
}

/** What a month-level unpublished card says in a schedule section, matching Android's NotPublishedCard. */
export function scheduleNotPublishedMonthText(kind, month) {
	const what = kind === "publicTalks" ? "The public talks" : "The names";
	return `${what} for ${scheduleMonthLabel(month)} will show here once they are published.`;
}

function scheduleCount(value, what) {
	if (!Number.isSafeInteger(value) || value < 0) throw new Error(`Invalid schedule ${what}.`);
	return value;
}

function scheduleDraftSummary(raw) {
	if (typeof raw.published !== "boolean") throw new Error("Invalid schedule draft.");
	const firstDate = scheduleOptionalDate(raw.firstDate, null, "draft date");
	return {
		kind: raw.kind,
		month: scheduleMonthKey(raw.month, "draft month"),
		published: raw.published,
		/** The names nobody else can see yet. */
		waiting: scheduleCount(raw.waiting, "draft names"),
		/** How many people have a coming part among those names. */
		people: scheduleCount(raw.people, "draft people"),
		/** The first coming date with a name that waits, or null. */
		firstDate,
		urgent: raw.urgent === true && firstDate !== null,
	};
}

/**
 * The `drafts` of a GET /schedule answer: one summary for each month of the range and each schedule
 * this account plans, also when nothing waits. Null for an account that plans none of the four, and from
 * a plugin before 0.1.329. A schedule a later plugin adds is left out.
 */
export function parseScheduleDrafts(raw) {
	if (raw === undefined || raw === null) return null;
	return Object.freeze(scheduleList(raw, "drafts", SCHEDULE_DRAFT_MAX)
		.map((draft) => scheduleObject(draft, "draft"))
		.filter((draft) => SCHEDULE_DRAFT_KINDS.includes(draft.kind))
		.map((draft) => Object.freeze(scheduleDraftSummary(draft))));
}

/**
 * One month of one schedule with the names that wait, as GET schedule-drafts answers it for a kind and a
 * month. The answer to Publish is the same, with `told`: how many people get a notice.
 */
export function parseScheduleDraftDetail(raw) {
	scheduleObject(raw, "draft");
	// Without its names the month cannot be shown, so it must not be published from here either.
	if (!SCHEDULE_DRAFT_KINDS.includes(raw.kind) || !Array.isArray(raw.picks) || typeof raw.stateToken !== "string" || !HEX_REVISION_PATTERN.test(raw.stateToken)) {
		throw new Error("Invalid schedule draft.");
	}
	const parseOfflineFollowUp = (items) => {
		if (items === undefined || items === null) return Object.freeze([]);
		return Object.freeze(scheduleList(items, "draft offline follow-up", SCHEDULE_DRAFT_MAX_PICKS).map((item) => {
			scheduleObject(item, "draft offline follow-up");
			const participantId = item.participantId === undefined || item.participantId === null
				? null
				: scheduleText(item.participantId, "draft participant", 64) || null;
			return Object.freeze({
				date: scheduleDate(item.date, "draft date"),
				participantId,
				name: scheduleText(item.name, "draft name"),
				label: scheduleText(item.label, "draft label", 1000),
				context: scheduleText(item.context, "draft context", 1000),
			});
		}));
	};
	return Object.freeze({
		...scheduleDraftSummary(raw),
		archived: raw.archived === true,
		stateToken: raw.stateToken,
		/** How many of `people` have no phone or web app connected, so they get no notice. */
		withoutApp: raw.withoutApp === undefined ? 0 : scheduleCount(raw.withoutApp, "draft people"),
		picks: Object.freeze(scheduleList(raw.picks, "draft names", SCHEDULE_DRAFT_MAX_PICKS).map((pick) => {
			scheduleObject(pick, "draft name");
			const participantId = pick.participantId === undefined || pick.participantId === null
				? null
				: scheduleText(pick.participantId, "draft participant", 64) || null;
			return Object.freeze({
				date: scheduleDate(pick.date, "draft date"),
				/** False when that meeting is cancelled: nobody is told. */
				held: pick.held !== false,
				participantId,
				name: scheduleText(pick.name, "draft name"),
				// A part's own title has up to 500; the server adds the role and the classroom to it.
				label: scheduleText(pick.label, "draft label", 1000),
				context: scheduleText(pick.context, "draft context", 1000),
				problem: Object.hasOwn(SCHEDULE_DRAFT_PROBLEMS, pick.problem) ? pick.problem : null,
				noApp: pick.noApp === true,
			});
		})),
		told: raw.told === undefined || raw.told === null ? 0 : scheduleCount(raw.told, "draft people"),
		offlineFollowUp: parseOfflineFollowUp(raw.offlineFollowUp),
	});
}

/** When the first name of an urgent draft is: "today", "tomorrow" or "on Thursday 10 January"; "" while it is not near, or once it is over. */
function scheduleDraftFirst(draft, today) {
	if (!draft.urgent || (isValidIsoDate(today) && draft.firstDate < today)) return "";
	const near = daysAwayText(today, draft.firstDate);
	return near === "today" || near === "tomorrow" ? near : `on ${overviewSiteDate(draft.firstDate)}`;
}

/** "1 name" or "3 names". */
function scheduleDraftNames(waiting) {
	return waiting === 1 ? "1 name" : `${waiting} names`;
}

/** What is said of months that are not published while no name waits in them. */
export function scheduleNotPublishedText(months) {
	const labels = months.map((month) => scheduleMonthLabel(month));
	const named = labels.length === 1 ? labels[0] : `${labels.slice(0, -1).join(", ")} and ${labels.at(-1)}`;
	return `${named} ${labels.length === 1 ? "is" : "are"} not published yet. Names you choose stay hidden until you publish.`;
}

/**
 * What the bar above a schedule says about one month to whoever plans it: `text`, `first` when the first
 * name is near ("" otherwise) and `button`, null while there is nothing to publish. Null for a published
 * month in which no name waits.
 */
export function scheduleDraftWords(draft, today) {
	const { month, published, waiting } = draft;
	if (waiting === 0) return published ? null : Object.freeze({ text: scheduleNotPublishedText([month]), first: "", button: null });
	const names = scheduleDraftNames(waiting);
	const first = scheduleDraftFirst(draft, today);
	return Object.freeze({
		text: published
			? `${names} in ${scheduleMonthLabel(month)} ${waiting === 1 ? "waits" : "wait"} to be published.`
			: `${scheduleMonthLabel(month)} is not published yet. ${names} ${waiting === 1 ? "is" : "are"} hidden from publishers.`,
		first: first === "" ? "" : `The first is ${first}.`,
		button: published ? `Publish ${names}…` : `Publish ${scheduleMonthLabel(month, false)}…`,
	});
}

/** An urgent draft among the things to do on the Overview: its title and the line under it; null for any other. */
export function scheduleDraftNeed(draft, today) {
	const first = draft.waiting === 0 ? "" : scheduleDraftFirst(draft, today);
	return first === "" ? null : Object.freeze({
		title: `Publish the ${SCHEDULE_DRAFT_NAMES[draft.kind]}`,
		line: `${scheduleMonthLabel(draft.month)}: ${scheduleDraftNames(draft.waiting)}, the first is ${first}`,
	});
}

/** Compact date label for callout rows and copied offline follow-up lines, e.g. "Thu, 7 May". */
function scheduleDraftShortDate(value) {
	try {
		return new Intl.DateTimeFormat(undefined, { weekday: "short", day: "numeric", month: "short", timeZone: "UTC" })
			.format(new Date(`${value}T12:00:00Z`));
	} catch {
		return value;
	}
}

/**
 * Group non-app assignments by person (preserving first-seen chronological order) for the
 * "No app: tell them yourself" callout and post-publish handoff.
 */
export function scheduleOfflineFollowUpGroups(items) {
	const groups = new Map();
	for (const item of items ?? []) {
		const name = item.name || "Nobody chosen yet";
		const key = item.participantId ? `id:${item.participantId}` : `name:${name}`;
		const role = item.context ? `${item.label} (${item.context})` : item.label;
		const entry = Object.freeze({
			date: item.date,
			dateLabel: scheduleDraftShortDate(item.date),
			role,
		});
		const existing = groups.get(key);
		if (existing) existing.items.push(entry);
		else groups.set(key, { name, items: [entry] });
	}
	return Object.freeze([...groups.values()].map(({ name, items: entries }) => {
		const frozenItems = Object.freeze(entries);
		const summary = frozenItems.map(({ dateLabel, role }) => `${dateLabel} (${role})`).join(", ");
		return Object.freeze({
			name,
			items: frozenItems,
			line: `${name} — ${summary}`,
		});
	}));
}

/** Plain-text list of offline follow-up people, dates and roles for clipboard copy or sharing. */
export function formatOfflineFollowUpText(groups) {
	return (groups ?? []).map((group) => group.line).filter(Boolean).join("\n");
}

/**
 * What stands in the Publish dialog of a month: its title, who is told, how many people have no app and
 * how many names need a look ("" when none does), grouped conflict and offline callout data, and the names
 * by date. A line's `name`, `role`, `problem` and `noApp` ("" when there is none) stand under each other;
 * `notHeld` says once under a date that its meeting is cancelled.
 */
export function schedulePublishWords(detail) {
	const conflicts = Object.freeze(
		detail.picks
			.filter((pick) => pick.problem !== null)
			.map((pick) => {
				const name = pick.name || "Nobody chosen yet";
				const role = pick.context ? `${pick.label} (${pick.context})` : pick.label;
				const dateLabel = scheduleDraftShortDate(pick.date);
				const reason = SCHEDULE_DRAFT_PROBLEMS[pick.problem] ?? "";
				return Object.freeze({
					date: pick.date,
					dateLabel,
					name,
					role,
					reason,
					summary: `${dateLabel} · ${name} — ${role}`,
				});
			}),
	);
	const problems = conflicts.length;
	const told = Math.max(0, detail.people - detail.withoutApp);
	const offline = scheduleOfflineFollowUpGroups(detail.offlineFollowUp);
	const offlineText = formatOfflineFollowUpText(offline);
	const byDate = new Map();
	for (const pick of detail.picks) byDate.set(pick.date, [...(byDate.get(pick.date) ?? []), pick]);
	return Object.freeze({
		title: `Publish the ${SCHEDULE_DRAFT_NAMES[detail.kind]} for ${scheduleMonthLabel(detail.month)}?`,
		people: told === 0
			? "Everyone will see these names. Nobody gets a notice."
			: `${told === 1 ? "1 person" : `${told} people`} will get a notice, and everyone will see these names.`,
		withoutApp: detail.withoutApp === 0
			? ""
			: `${detail.withoutApp === 1 ? "1 person doesn’t" : `${detail.withoutApp} people don’t`} use the app: tell them yourself.`,
		problems: problems === 0 ? "" : `${scheduleDraftNames(problems)} ${problems === 1 ? "needs" : "need"} a look.`,
		conflicts,
		offline,
		offlineText,
		totalNames: detail.picks.length,
		hasCallouts: conflicts.length > 0 || detail.withoutApp > 0 || offline.length > 0,
		dates: [...byDate].sort(([left], [right]) => left.localeCompare(right)).map(([date, picks]) => {
			const noneHeld = picks.every((pick) => !pick.held);
			return {
				date,
				title: overviewSiteDate(date),
				notHeld: noneHeld ? SCHEDULE_DRAFT_NOT_HELD : "",
				lines: picks.map((pick) => ({
					name: pick.name || "Nobody chosen yet",
					role: pick.context ? `${pick.label} (${pick.context})` : pick.label,
					problem: SCHEDULE_DRAFT_PROBLEMS[pick.problem] ?? "",
					notHeld: !noneHeld && !pick.held ? SCHEDULE_DRAFT_NOT_HELD : "",
					noApp: pick.noApp ? "No app" : "",
				})),
			};
		}),
		note: "You can’t go back to a draft afterwards.",
	});
}

/** What is said once a month is published. */
export function schedulePublishedText(told) {
	if (told === 0) return "Published.";
	return `Published. ${told === 1 ? "1 person gets" : `${told} people get`} a notice.`;
}

/** What the Publish dialog says when a month is archived (matches Android DRAFT_ARCHIVED_TEXT). */
export const SCHEDULE_DRAFT_ARCHIVED_TEXT = "This month is archived. Restore it in WordPress before you publish it.";

/** What the Publish dialog says when publishing got no answer and status could not be verified (matches Android PUBLISH_UNCERTAIN_TEXT). */
export const SCHEDULE_PUBLISH_UNCERTAIN_TEXT = "WordPress did not answer, so it is not certain that this was published. Check your connection and try again.";

/**
 * Classifies a POST schedule-drafts/publish failure into one of five outcomes matching Android
 * PublishDraftFailure plus month_archived: "published_already", "draft_changed", "month_archived",
 * "uncertain", or "refused".
 */
export function classifySchedulePublishFailure(error) {
	const rawCode = error && typeof error === "object" && typeof error.code === "string" ? error.code : "";
	const code = rawCode.replace(/^clm_/, "");
	if (code === "nothing_to_publish") return "published_already";
	if (code === "draft_changed") return "draft_changed";
	if (code === "month_archived") return "month_archived";
	const status = error && typeof error === "object" ? error.status : undefined;
	if (typeof status === "number" && status >= 400 && status < 500) return "refused";
	return "uncertain";
}

/** Whether a GET schedule-drafts detail read after an unanswered Publish confirms that it went through. */
export function schedulePublishWentThrough(detail) {
	return Boolean(detail && detail.published === true && detail.waiting === 0);
}

/** A GET /schedule answer as the participant web app shows it, read-only. */
export function parseParticipantSchedule(response) {
	scheduleObject(response, "response");
	if (!Number.isSafeInteger(response.contractVersion) || response.contractVersion < 1) {
		throw new Error("Invalid schedule response.");
	}
	const from = scheduleDate(response.from, "start date");
	const to = scheduleDate(response.to, "end date");
	if (from > to) throw new Error("Invalid schedule response.");
	const counts = { parts: 0, slots: 0, support: 0 };
	const weeks = scheduleList(response.weeks, "weeks", SCHEDULE_MAX_WEEKS).map((week) => scheduleWeek(week, counts));
	const serviceAssignments = scheduleList(response.serviceAssignments, "service schedule", SCHEDULE_MAX_SERVICE).map(scheduleServiceAssignment);
	// A talk whose weekend meeting is cancelled does not take place. WordPress leaves it out; a copy saved before it did may still have it.
	const cancelledWeekends = new Set(weeks.filter((week) => week.weekendCancelled).map((week) => week.weekendDate));
	const publicTalks = scheduleList(response.publicTalks, "public talks", SCHEDULE_MAX_TALKS)
		.map(schedulePublicTalk)
		.filter((talk) => !cancelledWeekends.has(talk.date));
	const terminology = response.terminology === undefined || response.terminology === null
		? {}
		: scheduleObject(response.terminology, "terminology");
	return Object.freeze({
		contractVersion: response.contractVersion,
		congregationName: scheduleText(response.congregationName, "congregation name", 160),
		from,
		to,
		// The congregation's date; a device's own date only stands in for an older server.
		today: scheduleOptionalDate(response.today, null, "today"),
		timezone: scheduleText(response.timezone, "timezone", 64) || null,
		terminology: Object.freeze({
			midweekMeetingLabel: scheduleText(terminology.midweekMeetingLabel, "meeting label", 200) || "Midweek meeting",
			weekendMeetingLabel: scheduleText(terminology.weekendMeetingLabel, "meeting label", 200) || "Weekend meeting",
			publicTalkLabel: scheduleText(terminology.publicTalkLabel, "talk label", 200) || "Public talk",
		}),
		supportRoles: scheduleSupportRoles(response.supportRoles),
		weeks: Object.freeze(weeks),
		serviceAssignments: Object.freeze(serviceAssignments),
		publicTalks: Object.freeze(publicTalks),
		weekends: Object.freeze(parseScheduleWeekends(response.weekends).filter((weekend) => !cancelledWeekends.has(weekend.date))),
		specialEvents: parseScheduleSpecialEvents(response.specialEvents),
		unpublishedMonths: parseUnpublishedMonths(response.unpublishedMonths),
	});
}

/**
 * A saved schedule as it reads on a later day. Its "today" is the
 * congregation's date when it was saved, and a copy is kept for up to 30
 * days; this moves it to the congregation's date now, as
 * rebaseAssignmentOverview does for the Overview, so "This week" and the
 * Today mark follow the clock. The same day, a device clock behind the copy,
 * an unknown time zone or an older server's answer without a date leave it
 * as it was saved.
 */
export function rebaseScheduleToday(schedule, nowMs = Date.now()) {
	if (!schedule || typeof schedule !== "object" || !isValidIsoDate(schedule.today) || typeof schedule.timezone !== "string") {
		return schedule;
	}
	let today;
	try {
		today = dateAtInstantInZone(new Date(nowMs), schedule.timezone);
	} catch {
		return schedule;
	}
	if (!isValidIsoDate(today) || today <= schedule.today) return schedule;
	return Object.freeze({ ...schedule, today });
}

/** The Monday that starts the week of an ISO date, as Android's schedule weeks start. */
export function scheduleWeekStart(date) {
	if (!isValidIsoDate(date)) throw new Error("Invalid schedule date.");
	const [year, month, day] = date.split("-").map(Number);
	const weekday = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
	return shiftIsoDate(date, -((weekday + 6) % 7));
}

/**
 * The first and last weeks a schedule can show: its requested range, widened
 * to any week something in it falls in (a support team's weekend can fall
 * after the range). Null when the range is unusable.
 */
export function scheduleWeekBounds(schedule) {
	if (!schedule || !isValidIsoDate(schedule.from) || !isValidIsoDate(schedule.to)) return null;
	let first = scheduleWeekStart(schedule.from);
	let last = scheduleWeekStart(schedule.to);
	if (first > last) return null;
	const dates = [
		...schedule.weeks.flatMap((week) => [week.meetingDate, week.weekendDate]),
		...schedule.publicTalks.map((talk) => talk.date),
		...(schedule.weekends ?? []).map((weekend) => weekend.date),
		...schedule.serviceAssignments.map((assignment) => assignment.date),
		// Special events are left out: one may run for months, and the weeks
		// past the loaded dates have no meetings to show.
	];
	for (const date of dates) {
		if (!isValidIsoDate(date)) continue;
		const week = scheduleWeekStart(date);
		if (week < first) first = week;
		if (week > last) last = week;
	}
	return Object.freeze({ first, last });
}

/** "5–11 October 2026", "28 September – 4 October 2026" or "29 December 2025 – 4 January 2026". */
export function scheduleWeekRangeLabel(weekStart) {
	const start = scheduleWeekStart(weekStart);
	const end = shiftIsoDate(start, 6);
	const [startYear, startMonth, startDay] = start.split("-").map(Number);
	const [endYear, endMonth, endDay] = end.split("-").map(Number);
	const startMonthName = SCHEDULE_MONTHS[startMonth - 1];
	const endMonthName = SCHEDULE_MONTHS[endMonth - 1];
	if (startYear !== endYear) return `${startDay} ${startMonthName} ${startYear} – ${endDay} ${endMonthName} ${endYear}`;
	if (startMonth !== endMonth) return `${startDay} ${startMonthName} – ${endDay} ${endMonthName} ${endYear}`;
	return `${startDay}–${endDay} ${endMonthName} ${endYear}`;
}

/**
 * What one week shows (or, with no week, every loaded date): midweek meetings
 * by their meeting date; each week's support team, once, when someone holds a
 * role and either of its meetings falls in the week; talks, weekends and
 * service assignments by their dates.
 */
export function scheduleSectionsForWeek(schedule, weekStart = null) {
	const supportTeams = schedule.weeks
		.filter((week) => week.supportAssignments.length > 0)
		.map((week) => Object.freeze({ week, slots: week.supportAssignments }));
	if (weekStart === null) {
		return Object.freeze({
			meetingWeeks: schedule.weeks,
			supportTeams: Object.freeze(supportTeams),
			publicTalks: schedule.publicTalks,
			weekends: schedule.weekends ?? Object.freeze([]),
			serviceAssignments: schedule.serviceAssignments,
			specialEvents: specialEventsForWeek(schedule, null),
		});
	}
	const start = scheduleWeekStart(weekStart);
	const end = shiftIsoDate(start, 6);
	const inWeek = (date) => isValidIsoDate(date) && date >= start && date <= end;
	return Object.freeze({
		meetingWeeks: Object.freeze(schedule.weeks.filter((week) => inWeek(week.meetingDate))),
		// Either meeting brings the team, which serves at both.
		supportTeams: Object.freeze(supportTeams.filter((team) => inWeek(team.week.meetingDate) || inWeek(team.week.weekendDate))),
		publicTalks: Object.freeze(schedule.publicTalks.filter((talk) => inWeek(talk.date))),
		weekends: Object.freeze((schedule.weekends ?? []).filter((weekend) => inWeek(weekend.date))),
		serviceAssignments: Object.freeze(schedule.serviceAssignments.filter((assignment) => inWeek(assignment.date))),
		specialEvents: specialEventsForWeek(schedule, weekStart),
	});
}

function scheduleIntroPart(part) {
	return part.partType === "chairman" ||
		part.partType === "openingComments" ||
		(part.section === "treasures" && (part.partType === "song" || part.partType === "prayer"));
}

/** Whether a part shows its section's chip: not for the opening parts, nor again for the same section. */
export function scheduleShowsPartSection(parts, index) {
	const part = parts[index];
	if (!part || scheduleIntroPart(part)) return false;
	const previous = parts.slice(0, index).filter((candidate) => !scheduleIntroPart(candidate)).at(-1);
	return previous === undefined || previous.section !== part.section;
}

/** "TREASURES FROM GOD'S WORD" for a known section, as Android labels it. */
export function scheduleSectionLabel(section) {
	return {
		treasures: "TREASURES FROM GOD'S WORD",
		ministry: "APPLY YOURSELF TO THE FIELD MINISTRY",
		living: "LIVING AS CHRISTIANS",
	}[String(section).trim().toLowerCase()] || scheduleRoleLabel(section);
}

/** "watchtower_reader" as "Watchtower Reader", as Android words a stored role. */
export function scheduleRoleLabel(value) {
	return String(value)
		.replace(/[_-]/g, " ")
		.trim()
		.split(/\s+/)
		.filter((word) => word !== "")
		.map((word) => word.charAt(0).toUpperCase() + word.slice(1))
		.join(" ");
}

/*
 * What the saved copy keeps of a GET /schedule answer: the schedule itself,
 * with the special events' titles and dates (never their notes, which the
 * answer does not carry). Never a manager's notices from publishers, the weekly support message,
 * the hospitality groups an editor may choose from, or why a weekend needs a conductor.
 */
const OFFLINE_SCHEDULE_FIELDS = Object.freeze([
	"contractVersion", "congregationName", "from", "to", "today", "timezone", "terminology",
	"supportRoles", "serviceKinds", "weeks", "serviceAssignments", "publicTalks", "weekends", "specialEvents",
	"unpublishedMonths",
]);

/** The part of a GET /schedule answer that may be saved for offline viewing. */
export function offlineScheduleCopy(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) return response;
	const copy = {};
	for (const field of OFFLINE_SCHEDULE_FIELDS) {
		if (!Object.prototype.hasOwnProperty.call(response, field)) continue;
		copy[field] = field === "weeks" && Array.isArray(response.weeks)
			? response.weeks.map((week) => {
				if (!week || typeof week !== "object" || Array.isArray(week)) return week;
				const { supportCopy, studentSlips, ...kept } = week;
				void supportCopy;
				void studentSlips;
				return kept;
			})
			: field === "weekends" && Array.isArray(response.weekends)
				? response.weekends.map((weekend) => {
					if (!weekend?.conductor || typeof weekend.conductor !== "object") return weekend;
					const { reason, version, ...conductor } = weekend.conductor;
					void reason;
					void version;
					return { ...weekend, conductor };
				})
				: response[field];
	}
	return copy;
}

// Hall cleaning and gardening. Group labels and the names of the other
// congregations at the hall are each up to 120 characters in WordPress.
export const HALL_DUTIES = Object.freeze(["cleaning", "gardening"]);
const HALL_DUTY_LABEL_LIMIT = 120;
const HALL_DUTY_MAX_WEEKS = 60;
const HALL_DUTY_MAX_GROUPS = 200;
const HALL_MAX_CONGREGATIONS = 4;
export const HALL_PATTERN_MAX = 10;

function hallDutyText(value) {
	if (typeof value !== "string" || value.trim() === "" || Array.from(value).length > HALL_DUTY_LABEL_LIMIT || CONTROL_PATTERN.test(value)) {
		throw new Error("Invalid hall cleaning plan.");
	}
	return value;
}

function hallDutyGroupId(value) {
	return Number.isInteger(value) && value >= 1 && value <= 65535;
}

function hallCongregationId(value) {
	return Number.isInteger(value) && value >= 1 && value <= 255;
}

function parseHallDutyAssignee(raw) {
	if (raw === null) return null;
	if (!raw || typeof raw !== "object" || Array.isArray(raw) || typeof raw.shared !== "boolean") {
		throw new Error("Invalid hall cleaning plan.");
	}
	if (raw.shared ? raw.groupId !== null : !hallDutyGroupId(raw.groupId)) {
		throw new Error("Invalid hall cleaning plan.");
	}
	// A server before plugin 0.1.200 sends no congregationId.
	const congregationId = raw.congregationId === undefined ? null : raw.congregationId;
	if (congregationId !== null && (!raw.shared || !hallCongregationId(congregationId))) {
		throw new Error("Invalid hall cleaning plan.");
	}
	return Object.freeze({ groupId: raw.groupId, shared: raw.shared, label: hallDutyText(raw.label), congregationId });
}

function parseHallCongregations(raw) {
	// A server before plugin 0.1.200 knows one other congregation only.
	if (raw === undefined) return null;
	if (!Array.isArray(raw) || raw.length > HALL_MAX_CONGREGATIONS) throw new Error("Invalid hall cleaning plan.");
	const ids = new Set();
	const names = new Set();
	return Object.freeze(raw.map((entry) => {
		if (!entry || typeof entry !== "object" || Array.isArray(entry) || !hallCongregationId(entry.id)) {
			throw new Error("Invalid hall cleaning plan.");
		}
		const name = hallDutyText(entry.name);
		const key = name.toLocaleLowerCase();
		if (ids.has(entry.id) || names.has(key)) throw new Error("Invalid hall cleaning plan.");
		ids.add(entry.id);
		names.add(key);
		return Object.freeze({ id: entry.id, name });
	}));
}

/** The hall cleaning plan from GET or PUT hall-duties (or POST hall-duties/fill). */
export function parseHallDuties(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid hall cleaning plan.");
	}
	const { canEdit, ownGroupId, thisWeek, from, weeks, groups } = raw;
	if (
		typeof canEdit !== "boolean"
		|| (ownGroupId !== null && !hallDutyGroupId(ownGroupId))
		|| !isValidIsoDate(thisWeek)
		|| !isValidIsoDate(from)
		|| !Array.isArray(weeks)
		|| weeks.length > HALL_DUTY_MAX_WEEKS
		|| !Array.isArray(groups)
		|| groups.length > HALL_DUTY_MAX_GROUPS
	) {
		throw new Error("Invalid hall cleaning plan.");
	}
	return Object.freeze({
		canEdit,
		ownGroupId,
		thisWeek,
		from,
		sharedCongregation: hallDutyText(raw.sharedCongregation),
		congregations: parseHallCongregations(raw.congregations),
		groups: Object.freeze(groups.map((group) => {
			if (!group || typeof group !== "object" || !hallDutyGroupId(group.id)) {
				throw new Error("Invalid hall cleaning plan.");
			}
			return Object.freeze({ id: group.id, label: hallDutyText(group.label) });
		})),
		weeks: Object.freeze(weeks.map((week) => {
			if (!week || typeof week !== "object" || !isValidIsoDate(week.weekStart)) {
				throw new Error("Invalid hall cleaning plan.");
			}
			return Object.freeze({
				weekStart: week.weekStart,
				cleaning: parseHallDutyAssignee(week.cleaning),
				gardening: parseHallDutyAssignee(week.gardening),
			});
		})),
	});
}

const SUPPORT_COPY_MAX_CHARS = 20000;
// Newlines are the message's own line breaks; every other control or bidi
// formatting character is refused.
const SUPPORT_COPY_UNSAFE = /[\u0000-\u0009\u000b-\u001f\u007f-\u009f\u061c\u200e\u200f\u2028-\u202e\u2066-\u2069]/;

function supportCopyText(value) {
	if (typeof value !== "string" || value.trim() === "" || value.length > SUPPORT_COPY_MAX_CHARS || SUPPORT_COPY_UNSAFE.test(value)) {
		throw new Error("Invalid support copy text.");
	}
	return value;
}

/**
 * Parse a week's optional supportCopy block: the WordPress "Weekly assignment
 * message", one block per digest section (Security, Microphones & Sound, ...)
 * plus the combined message. Returns null when the server sent none (an older
 * plugin, or a device that may not copy it) or when the block is malformed, so
 * a bad block only hides the copy buttons. Sections without roles are dropped.
 */
export function parseSupportCopy(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	try {
		const sections = (Array.isArray(raw.sections) ? raw.sections : []).map((section) => {
			if (!section || typeof section !== "object" || Array.isArray(section)) throw new Error("Invalid support copy section.");
			const label = supportCopyText(section.label).trim();
			return Object.freeze({
				key: supportCopyText(section.key),
				label,
				message: supportCopyText(section.message),
				assigned: Number.isSafeInteger(section.assigned) ? section.assigned : 0,
				total: Number.isSafeInteger(section.total) ? section.total : 0,
			});
		}).filter((section) => section.total > 0);
		if (sections.length === 0) return null;
		return Object.freeze({
			sections: Object.freeze(sections),
			message: supportCopyText(raw.message),
			complete: raw.complete === true,
		});
	} catch {
		return null;
	}
}

/** The duties this person's own group has in one week, in a fixed order. */
function ownHallDutiesIn(plan, weekStart) {
	if (!plan || plan.ownGroupId === null) return [];
	const week = plan.weeks.find((entry) => entry.weekStart === weekStart);
	if (!week) return [];
	return HALL_DUTIES.filter((duty) => week[duty] !== null && !week[duty].shared && week[duty].groupId === plan.ownGroupId);
}

/** The duties this person's own group has this week. */
export function ownHallDutiesThisWeek(plan) {
	return plan ? ownHallDutiesIn(plan, plan.thisWeek) : [];
}

/**
 * The weeks the Overview tells this person about: this week and next week,
 * each only when their group has a duty in it. Next week's shows from this
 * week's Monday on, as on Android, because a reminder comes before the week it
 * is about (here on the Sunday): the page it opens must already have the duty.
 *
 * [today] is the congregation's date now. It moves the weeks on when the plan
 * was read in an earlier week, by a page left open since; it never moves them
 * back.
 */
export function ownHallDutyWeeks(plan, today = null) {
	if (!plan) return [];
	const now = isValidIsoDate(today) ? scheduleWeekStart(today) : plan.thisWeek;
	const thisWeek = now > plan.thisWeek ? now : plan.thisWeek;
	const nextWeek = shiftIsoDate(thisWeek, 7);
	return [
		{ weekStart: thisWeek, nextWeek: false, duties: ownHallDutiesIn(plan, thisWeek) },
		{ weekStart: nextWeek, nextWeek: true, duties: ownHallDutiesIn(plan, nextWeek) },
	].filter((week) => week.duties.length > 0);
}

/** "Your group cleans the hall this week." and the like, for one of ownHallDutyWeeks. */
export function ownHallDutySentence(week) {
	const duties = week.duties.length > 1
		? "does the hall cleaning and the gardening"
		: week.duties[0] === "gardening" ? "does the gardening" : "cleans the hall";
	return `Your group ${duties} ${week.nextWeek ? "next week" : "this week"}.`;
}

/**
 * An editor choice for one duty: "" (not planned), a group id, "c:<id>" for
 * another congregation at the hall, or "shared" when an older server knows
 * one other congregation only.
 */
export function hallDutyChoice(assignee) {
	if (assignee === null) return "";
	if (assignee.shared) return Number.isInteger(assignee.congregationId) ? `c:${assignee.congregationId}` : "shared";
	return String(assignee.groupId);
}

/** The request value for one editor choice: null, a group id, {congregationId}, or "shared". */
export function hallDutyRequestValue(choice) {
	if (choice === "") return null;
	if (choice === "shared") return "shared";
	const congregation = /^c:([1-9][0-9]{0,2})$/.exec(choice);
	if (congregation) {
		const id = Number(congregation[1]);
		if (!hallCongregationId(id)) throw new Error("Invalid hall duty choice.");
		return { congregationId: id };
	}
	const id = Number(choice);
	if (!hallDutyGroupId(id) || String(id) !== choice) throw new Error("Invalid hall duty choice.");
	return id;
}

/**
 * Every choice for one duty, as [value, label] pairs: not planned, the active
 * groups, then each other congregation at the hall (or, from an older server,
 * its single shared congregation). A group that has since closed, or a
 * congregation no longer listed, stays while it is still chosen.
 */
export function hallDutyOptions(plan, saved, notPlanned = "Not planned") {
	const options = [["", notPlanned], ...plan.groups.map((group) => [String(group.id), group.label])];
	if (saved && !saved.shared && !plan.groups.some((group) => group.id === saved.groupId)) {
		options.splice(1, 0, [String(saved.groupId), `${saved.label} (closed)`]);
	}
	if (plan.congregations === null) {
		options.push(["shared", plan.sharedCongregation]);
		return options;
	}
	for (const entry of plan.congregations) options.push([`c:${entry.id}`, entry.name]);
	if (saved && saved.shared && Number.isInteger(saved.congregationId) && !plan.congregations.some((entry) => entry.id === saved.congregationId)) {
		options.push([`c:${saved.congregationId}`, `${saved.label} (no longer listed)`]);
	}
	return options;
}

/**
 * The rotation helper's request: a run of weeks from a Monday, which duties,
 * and the groups and congregations in turn (editor choices, "" skipped).
 * Throws with a message the person can act on.
 */
export function hallFillRequest(from, weeks, duties, choices) {
	if (!isValidIsoDate(from) || new Date(`${from}T00:00:00Z`).getUTCDay() !== 1) throw new Error("Choose the first week.");
	const count = Number(weeks);
	if (!Number.isInteger(count) || count < 1 || count > HALL_DUTY_MAX_WEEKS) throw new Error(`Choose 1 to ${HALL_DUTY_MAX_WEEKS} weeks.`);
	const dutyList = duties === "both" ? [...HALL_DUTIES] : [duties];
	if (!dutyList.every((duty) => HALL_DUTIES.includes(duty))) throw new Error("Choose cleaning, gardening, or both.");
	const pattern = choices.filter((choice) => choice !== "" && choice !== "shared").map(hallDutyRequestValue);
	if (pattern.length === 0) throw new Error("Choose at least one group or congregation for the pattern.");
	if (pattern.length > HALL_PATTERN_MAX) throw new Error(`Use up to ${HALL_PATTERN_MAX} turns in the pattern.`);
	return { from, weeks: count, duties: dutyList, pattern };
}

// Read a typed or pasted one-time code exactly as WordPress hashes it
// (Mobile::pairing_code_or_null; both follow
// contracts/fixtures/mobile-web-pairing-codes-v1.json). A 43-character code,
// made before plugin 0.1.221, is used as given apart from spaces. Anything else
// is a 12-character Crockford base32 code: case does not matter, spaces,
// dashes and invisible marks (such as the direction marks a messaging app may
// add) are ignored, and O reads as 0 and I or L as 1.
export function normalizePairingCode(value) {
	const spaceless = typeof value === "string" ? value.replace(/[\s\p{Z}\p{Cf}]+/gu, "") : "";
	if (/^[A-Za-z0-9_-]{43}$/.test(spaceless)) return spaceless;
	const code = spaceless
		.replace(/[\p{Pd}\u2212]+/gu, "")
		// ASCII letters only, as WordPress's strtoupper() does.
		.replace(/[a-z]/g, (letter) => letter.toUpperCase())
		.replace(/O/g, "0")
		.replace(/[IL]/g, "1");
	if (!/^[0-9A-HJKMNP-TV-Z]{12}$/.test(code)) {
		throw new Error("Enter the 12-character code from your administrator.");
	}
	return code;
}

export function validateSession(raw, expectedDeviceId = null) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid connection response.");
	const deviceId = boundedText(raw.deviceId, "device ID", 64);
	if (!DEVICE_ID_PATTERN.test(deviceId) || (expectedDeviceId && deviceId !== expectedDeviceId)) {
		throw new Error("Invalid connection device.");
	}
	if (raw.mode !== "participant" || !Array.isArray(raw.scopes)) {
		throw new Error("Only participant connections are supported in the web app.");
	}
	const scopes = raw.scopes.map((scope) => boundedText(scope, "scope", 80));
	if (
		scopes.length !== 2 ||
		!scopes.includes("session:self") ||
		!scopes.includes("assignments:self")
	) {
		throw new Error("The pairing code was not created for the participant web app.");
	}
	const accessToken = boundedText(raw.accessToken, "access credential", 43);
	const refreshToken = boundedText(raw.refreshToken, "refresh credential", 43);
	if (
		!CREDENTIAL_PATTERN.test(accessToken) ||
		!CREDENTIAL_PATTERN.test(refreshToken) ||
		accessToken === refreshToken
	) {
		throw new Error("Invalid connection credentials.");
	}
	const accessExpiresAt = boundedText(raw.accessExpiresAt, "access expiry", 64);
	const refreshExpiresAt = boundedText(raw.refreshExpiresAt, "refresh expiry", 64);
	if (
		credentialTimestamp(refreshExpiresAt, "refresh expiry") <=
		credentialTimestamp(accessExpiresAt, "access expiry")
	) {
		throw new Error("The refresh connection must outlive the access connection.");
	}
	return Object.freeze({
		deviceId,
		mode: "participant",
		scopes: Object.freeze(scopes),
		accessToken,
		accessExpiresAt,
		refreshToken,
		refreshExpiresAt,
	});
}

export function validateRotatedSession(previous, refreshed) {
	if (
		!previous ||
		typeof previous !== "object" ||
		Array.isArray(previous) ||
		!refreshed ||
		typeof refreshed !== "object" ||
		Array.isArray(refreshed)
	) {
		throw new Error("Invalid connection rotation.");
	}
	const previousCredentials = new Set([
		previous.accessToken,
		previous.refreshToken,
	]);
	if (
		previousCredentials.has(refreshed.accessToken) ||
		previousCredentials.has(refreshed.refreshToken)
	) {
		throw new Error("The server did not rotate both connection credentials.");
	}
	return refreshed;
}

/**
 * What GET me says about attendance, which WordPress checks again on every request: an
 * active elder may see and edit it, and since plugin 0.1.307 a hall attendant or sound
 * operator without that may enter the counts of attendanceEntry's days ({from, to}).
 */
function attendanceFlags(raw) {
	const canViewAttendance = raw.canViewAttendance === true;
	const days = raw.attendanceEntry;
	const isDay = (value) => typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value);
	return {
		canViewAttendance,
		canEditAttendance: raw.canEditAttendance === true,
		attendanceEntry: !canViewAttendance && days && isDay(days.from) && isDay(days.to) && days.from <= days.to
			? Object.freeze({ from: days.from, to: days.to })
			: null,
	};
}

export function validateProfile(raw, expectedDeviceId) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid participant profile.");
	}
	const deviceId = boundedText(raw.deviceId, "profile device ID", 64);
	if (!DEVICE_ID_PATTERN.test(deviceId) || deviceId !== expectedDeviceId) {
		throw new Error("The participant profile belongs to a different device.");
	}
	if (
		raw.mode !== "participant" ||
		!Array.isArray(raw.scopes) ||
		raw.scopes.length !== 2 ||
		!raw.scopes.includes("session:self") ||
		!raw.scopes.includes("assignments:self")
	) {
		throw new Error("This connection is not a participant web-app connection.");
	}
	const participant = raw.participant;
	if (!participant || typeof participant !== "object" || Array.isArray(participant)) {
		throw new Error("Invalid participant profile.");
	}
	const participantId = participant.participantId === null
		? null
		: boundedText(participant.participantId, "participant ID", 64);
	if (participantId !== null && !/^[A-Za-z0-9_-]{1,64}$/.test(participantId)) {
		throw new Error("Invalid participant profile.");
	}
	const displayName = participant.displayName === null
		? null
		: boundedText(participant.displayName, "participant name", 500);
	return Object.freeze({
		deviceId,
		mode: "participant",
		scopes: Object.freeze([...raw.scopes]),
		participant: Object.freeze({ participantId, displayName }),
		groupLeader: parseGroupLeader(raw.groupLeader),
		canManageShepherding: raw.canManageShepherding === true,
		...attendanceFlags(raw),
		// A current regular pioneer keeps their own hours (since plugin 0.1.240). WordPress
		// leaves the key out for everyone else, and checks again on every request.
		pioneerHours: raw.pioneerHours === true,
		// An approved auxiliary pioneer keeps hours for their approved months (since plugin
		// 0.1.269): a key of its own, never sent together with pioneerHours.
		pioneerHoursAuxiliary: raw.pioneerHoursAuxiliary === true && raw.pioneerHours !== true,
		// A special pioneer or field missionary: totals and no goal, a key of its own as well.
		pioneerHoursTotals: raw.pioneerHoursTotals === true && raw.pioneerHours !== true && raw.pioneerHoursAuxiliary !== true,
		// Active publishers can view, request, and return personal S-12 cards (since plugin 0.1.290).
		personalTerritories: raw.personalTerritories === true,
		// Since plugin 0.1.308: approved for public witnessing, so they may book shifts. Left
		// out by WordPress unless true, and checked by it on every request.
		publicWitnessing: raw.publicWitnessing === true,
		// Since plugin 0.1.336: the elders ask this family to look at its emergency information.
		emergencyInfoRequest: parseEmergencyInfoRequest(raw.emergencyInfoRequest),
		// Since plugin 0.1.346: task cards to do, or to hand out.
		maintenance: raw.maintenance === true,
	});
}

/* ------------------------------------------------------------------ */
/* Emergency info request                                              */
/* (contracts/fixtures/mobile-emergency-info-request-v1.json, since    */
/* plugin 0.1.336). Both shells show the same card on the Overview,    */
/* built here.                                                         */
/* ------------------------------------------------------------------ */

const MAX_EMERGENCY_REQUEST_REVISION = 999999;
const MAX_EMERGENCY_REQUEST_MESSAGE_LENGTH = 600;
const MAX_FAMILY_NAME_LENGTH = 190;

/**
 * GET me's emergencyInfoRequest, or null for "nobody asks". WordPress sends it only while the
 * request is on and this person's family has not answered it; older plugins never send it.
 * Anything missing or not as the contract says counts as none, so a bad answer never keeps the
 * Overview from showing. Line breaks in the message are kept.
 */
export function parseEmergencyInfoRequest(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	if (!Number.isInteger(raw.revision) || raw.revision < 1 || raw.revision > MAX_EMERGENCY_REQUEST_REVISION) return null;
	if (typeof raw.message !== "string" || typeof raw.familyName !== "string" || typeof raw.hasRecord !== "boolean") return null;
	if (typeof raw.requestedAt !== "string" || !CREDENTIAL_TIME_PATTERN.test(raw.requestedAt)) return null;
	if (typeof raw.familyId !== "string" || !ID_PATTERN.test(raw.familyId)) return null;
	const message = withoutInvisibleMarks(raw.message).replace(/\r\n?/g, "\n").trim();
	if (message === "" || Array.from(message).length > MAX_EMERGENCY_REQUEST_MESSAGE_LENGTH) return null;
	const familyName = withoutInvisibleMarks(raw.familyName).trim();
	if (familyName === "" || Array.from(familyName).length > MAX_FAMILY_NAME_LENGTH || CONTROL_PATTERN.test(familyName)) return null;
	return Object.freeze({
		revision: raw.revision,
		message,
		requestedAt: raw.requestedAt,
		familyId: raw.familyId,
		familyName,
		hasRecord: raw.hasRecord,
	});
}

/** The answer to POST /self-emergency-info/confirm: the record's new version, which the next save sends. */
export function parseEmergencyInfoConfirmation(raw) {
	if (
		!raw || typeof raw !== "object" || Array.isArray(raw) || raw.confirmed !== true ||
		typeof raw.updatedAt !== "string" || !CREDENTIAL_TIME_PATTERN.test(raw.updatedAt)
	) {
		throw new Error("Invalid emergency info confirmation.");
	}
	return Object.freeze({ updatedAt: raw.updatedAt });
}

/**
 * Whether a record of this updatedAt has answered the request already, as WordPress counts it:
 * saved or confirmed at or after the request (somebody else in the family may have been first).
 * Both times are UTC, written the same way.
 */
export function emergencyInfoRequestAnswered(request, updatedAt) {
	return Boolean(request) && typeof updatedAt === "string" && updatedAt >= request.requestedAt;
}

/**
 * The Overview's card while the elders ask for this family's emergency information: their
 * message, the family, and one button that opens the person's own emergency information.
 *
 * @param {Document} doc The page.
 * @param {{ message: string, familyName: string, hasRecord: boolean }} request parseEmergencyInfoRequest's answer.
 * @param {{ onOpen: (button: HTMLButtonElement) => void }} callbacks
 * @returns {HTMLElement}
 */
export function emergencyInfoRequestCard(doc, request, { onOpen }) {
	const card = overviewNode(doc, "section", "clm-settings-card");
	card.setAttribute("aria-labelledby", "clm-emergency-request-title");
	card.dataset.clmEmergencyRequest = "1";
	const heading = overviewNode(
		doc,
		"h2",
		"clm-section-title",
		request.hasRecord ? "Review family emergency info" : "Enter family emergency info"
	);
	heading.id = "clm-emergency-request-title";
	const open = overviewNode(
		doc,
		"button",
		"clm-button clm-button--primary",
		request.hasRecord ? "Review emergency info" : "Enter emergency info"
	);
	open.type = "button";
	open.dataset.clmOverviewControl = "emergency-info-request";
	open.addEventListener("click", () => onOpen(open));
	const actions = overviewNode(doc, "div", "clm-storage-actions");
	actions.append(open);
	card.append(
		heading,
		overviewNode(doc, "p", "clm-message-body", request.message),
		overviewNode(doc, "p", "clm-help", `Family: ${request.familyName}`),
		actions
	);
	return card;
}

/* ------------------------------------------------------------------ */
/* Privacy notice (contracts/fixtures/mobile-privacy-notice-v1.json,   */
/* since plugin 0.1.239). The secretary writes it in WordPress; each   */
/* person presses its one button once to say it was read. Both shells  */
/* show the same step, built here.                                     */
/* ------------------------------------------------------------------ */

const MAX_PRIVACY_NOTICE_REVISION = 999999;
const MAX_PRIVACY_NOTICE_TEXT_LENGTH = 6000;
const MAX_PRIVACY_NOTICE_LABEL_LENGTH = 40;
export const PRIVACY_NOTICE_ACKNOWLEDGEMENT_ROUTE = "privacy-notice/acknowledgement";
const PRIVACY_NOTICE_CHANGED_TEXT = "The privacy notice has changed. Please read the new one.";
const PRIVACY_NOTICE_UNREACHABLE_TEXT = "This could not be sent. Check your connection, then try again.";

/**
 * GET me's privacyNotice, or null for "no notice". WordPress sends it only while the notice
 * is on and this person has not yet pressed its button for the current revision; older
 * plugins never send it. Anything missing or not as the contract says counts as none, so a
 * bad answer can never keep someone out of the app. Line breaks in the text are kept.
 */
export function parsePrivacyNotice(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	if (!Number.isInteger(raw.revision) || raw.revision < 1 || raw.revision > MAX_PRIVACY_NOTICE_REVISION) return null;
	if (typeof raw.text !== "string" || typeof raw.buttonLabel !== "string") return null;
	const text = withoutInvisibleMarks(raw.text).replace(/\r\n?/g, "\n").trim();
	if (text === "" || Array.from(text).length > MAX_PRIVACY_NOTICE_TEXT_LENGTH) return null;
	const buttonLabel = withoutInvisibleMarks(raw.buttonLabel).trim();
	if (
		buttonLabel === "" ||
		Array.from(buttonLabel).length > MAX_PRIVACY_NOTICE_LABEL_LENGTH ||
		CONTROL_PATTERN.test(buttonLabel)
	) {
		return null;
	}
	return Object.freeze({ revision: raw.revision, text, buttonLabel });
}

/**
 * The notice a whole GET me answer asks this device to show, or null. Only a device with a
 * person has one (an administrator's account may have none: its participant is null).
 */
export function pendingPrivacyNotice(rawProfile) {
	if (!rawProfile || typeof rawProfile !== "object" || Array.isArray(rawProfile)) return null;
	const participant = rawProfile.participant;
	if (!participant || typeof participant !== "object" || Array.isArray(participant)) return null;
	if (typeof participant.participantId !== "string" || participant.participantId === "") return null;
	return parsePrivacyNotice(rawProfile.privacyNotice);
}

/**
 * The privacy notice as a step of its own, put in `host` while the rest of the app is
 * hidden: the heading, the text (as plain text, scrolling when long), the button with
 * WordPress's words, and Disconnect. It has no Close: it goes when the button's request
 * succeeds, when the notice turns out to be gone, when the device is disconnected, or when
 * the shell takes it away with close().
 *
 * acknowledge(revision) sends the signed POST and answers WordPress's JSON. reload() reads
 * GET me again and answers the notice it now asks for, or null. disconnect() is the shell's
 * own Disconnect (it asks first) and answers false when the device stays connected. A
 * request that fails keeps the step up with a short reason; the button sends again.
 *
 * `done` settles with "acknowledged", "cleared" (WordPress no longer asks), "disconnected"
 * or the word given to close().
 */
export function openPrivacyNoticeStep({ element, host, notice, acknowledge, reload, disconnect }) {
	let current = notice;
	let busy = false;
	let finished = false;
	let settle = () => {};
	const done = new Promise((resolve) => { settle = resolve; });
	const titleId = "clm-privacy-notice-title";
	const section = element("section", "clm-app-card");
	section.setAttribute("aria-labelledby", titleId);
	if (section.dataset) section.dataset.clmPrivacyNotice = "1";
	const heading = element("h2", "clm-section-title", "Privacy notice");
	heading.id = titleId;
	heading.setAttribute("tabindex", "-1");
	// Long notices scroll inside the card, so the button stays in reach.
	const reader = element("div");
	reader.setAttribute("tabindex", "0");
	reader.setAttribute("role", "group");
	reader.setAttribute("aria-label", "Notice text");
	if (reader.style) {
		reader.style.maxHeight = "55vh";
		reader.style.overflowY = "auto";
		reader.style.overscrollBehavior = "contain";
	}
	const body = element("p", "clm-message-body");
	reader.append(body);
	const problem = element("p", "clm-app-notice clm-app-notice--error");
	problem.setAttribute("role", "alert");
	problem.setAttribute("tabindex", "-1");
	problem.hidden = true;
	const readButton = element("button", "clm-button clm-button--primary");
	readButton.type = "button";
	const disconnectButton = element("button", "clm-app-button--danger", "Disconnect this device");
	disconnectButton.type = "button";
	const actions = element("div", "clm-dialog-stack");
	actions.append(readButton, disconnectButton);
	section.append(heading, reader, problem, actions);

	const draw = (next) => {
		current = next;
		body.textContent = next.text;
		readButton.textContent = next.buttonLabel;
	};
	const say = (text, kind = "error") => {
		problem.textContent = text || "";
		problem.className = `clm-app-notice clm-app-notice--${kind}`;
		problem.setAttribute("role", kind === "error" ? "alert" : "status");
		problem.hidden = !text;
		if (text) problem.focus?.({ preventScroll: true });
	};
	const setBusy = (on) => {
		busy = on;
		readButton.disabled = on;
		disconnectButton.disabled = on;
		section.setAttribute("aria-busy", on ? "true" : "false");
	};
	const close = (outcome = "closed") => {
		if (finished) return;
		finished = true;
		if (typeof section.remove === "function") {
			section.remove();
		} else if (Array.isArray(host?.children) && typeof host.replaceChildren === "function") {
			host.replaceChildren(...host.children.filter((node) => node !== section));
		}
		settle(outcome);
	};
	// WordPress's own words when it answered; a plain line when nothing came back.
	const reason = (error) => (
		typeof error?.status === "number" && error instanceof Error && error.message
			? error.message
			: PRIVACY_NOTICE_UNREACHABLE_TEXT
	);

	readButton.addEventListener("click", async () => {
		if (busy || finished) return;
		setBusy(true);
		say("");
		try {
			const revision = current.revision;
			const answer = await acknowledge(revision);
			if (finished) return;
			if (!answer || answer.acknowledged !== true || answer.revision !== revision) {
				throw Object.assign(new Error("WordPress gave an unexpected answer. Try again."), { status: 200 });
			}
			close("acknowledged");
		} catch (error) {
			if (finished) return;
			// The notice was changed or switched off meanwhile (409), or this device has no
			// person after all: show whatever GET me asks for now.
			const changed = error?.status === 409
				|| (error?.status === 403 && /^(?:clm_)?participant_required$/.test(String(error?.code ?? "")));
			if (!changed) {
				say(reason(error));
				return;
			}
			try {
				const next = await reload();
				if (finished) return;
				if (!next) {
					close("cleared");
					return;
				}
				draw(next);
				say(PRIVACY_NOTICE_CHANGED_TEXT, "info");
			} catch (reloadError) {
				if (!finished) say(reason(reloadError));
			}
		} finally {
			if (!finished) setBusy(false);
		}
	});
	disconnectButton.addEventListener("click", async () => {
		if (busy || finished) return;
		setBusy(true);
		try {
			if (await disconnect() !== false) close("disconnected");
		} catch (error) {
			if (!finished) say(error instanceof Error && error.message ? error.message : "The disconnect could not be completed.");
		} finally {
			if (!finished) setBusy(false);
		}
	});

	draw(notice);
	host.append(section);
	heading.focus?.({ preventScroll: true });
	return { node: section, done, close };
}

// GET me's groupLeader (since plugin 0.1.226): the groups a group overseer or assistant
// overseer leads, from his ordinary publisher connection. Shape:
// contracts/fixtures/mobile-group-leader-v1.json. At most this many groups are read.
const MAX_LED_GROUPS = 50;
const MAX_GROUP_LABEL_LENGTH = 200;
const GROUP_LEADER_ROLES = new Set(["overseer", "assistant"]);
// The month's report sheets for one group are a few pages; the server renders at most one page per group.
export const MAX_GROUP_REPORT_PDF_BYTES = 8000000;

/**
 * The groups this publisher leads, or null when he leads none. WordPress leaves the key out
 * when he leads no group (and older plugins never send it), and anything malformed counts as
 * none too: the group's reports are only offered when the answer is exactly as the contract
 * says. WordPress still checks his leadership on every request, so this only decides what
 * the page offers.
 */
export function parseGroupLeader(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	if (raw.canReadReports !== true) return null;
	if (!Array.isArray(raw.groups) || raw.groups.length < 1 || raw.groups.length > MAX_LED_GROUPS) return null;
	const groups = [];
	const seen = new Set();
	for (const group of raw.groups) {
		if (!group || typeof group !== "object" || Array.isArray(group)) return null;
		if (!Number.isInteger(group.id) || group.id < 1 || group.id > 65535 || seen.has(group.id)) return null;
		if (typeof group.label !== "string" || CONTROL_PATTERN.test(group.label)) return null;
		const label = group.label.trim();
		if (label === "" || label.length > MAX_GROUP_LABEL_LENGTH) return null;
		if (!GROUP_LEADER_ROLES.has(group.role)) return null;
		seen.add(group.id);
		groups.push(Object.freeze({ id: group.id, label, role: group.role }));
	}
	return Object.freeze({
		groups: Object.freeze(groups),
		canReadReports: true,
		// Filling in a missing report is offered only when WordPress says so.
		canEnterMissingReports: raw.canEnterMissingReports === true,
	});
}

/** The Report view's card title: "Group 2 reports" for the one group he leads. */
export function groupReportsTitle(groupLeader) {
	const groups = groupLeader?.groups;
	if (!Array.isArray(groups) || groups.length === 0) return "Group reports";
	return groups.length === 1 ? `${groups[0].label} reports` : "Your groups' reports";
}

export function hasScope(scopes, scope) {
	return Array.isArray(scopes) && typeof scope === "string" && scopes.includes(scope);
}

export function isTerritoryOnlyDevice(scopes) {
	return (
		Array.isArray(scopes) &&
		scopes.length === ADMIN_TERRITORY_ONLY_SCOPES.length &&
		ADMIN_TERRITORY_ONLY_SCOPES.every((scope, index) => scopes[index] === scope)
	);
}

function normalizedAdminScopes(value) {
	if (!Array.isArray(value) || value.length === 0) {
		throw new Error("Invalid administrator scopes.");
	}
	const scopes = value.map((scope) => boundedText(scope, "scope", 80));
	if (
		scopes.length === ADMIN_TERRITORY_ONLY_SCOPES.length &&
		ADMIN_TERRITORY_ONLY_SCOPES.every((scope, index) => scopes[index] === scope)
	) {
		return Object.freeze(scopes);
	}
	if (scopes[0] !== "schedule:read") {
		throw new Error("Administrator scopes must start with schedule:read.");
	}
	if (new Set(scopes).size !== scopes.length) {
		throw new Error("Administrator scopes must not contain duplicates.");
	}
	for (const scope of scopes) {
		if (!ADMIN_SCOPE_ALLOW_LIST.includes(scope)) {
			throw new Error("Unsupported administrator scope.");
		}
	}
	for (const [candidate, swap] of ADMIN_SCOPE_PAIRS) {
		if (scopes.includes(candidate) !== scopes.includes(swap)) {
			throw new Error("Administrator candidate and swap scopes must be granted together.");
		}
	}
	const canonical = ADMIN_SCOPE_ALLOW_LIST.filter((scope) => scopes.includes(scope));
	if (
		canonical.length !== scopes.length ||
		canonical.some((scope, index) => scopes[index] !== scope)
	) {
		throw new Error("Administrator scopes are not in canonical order.");
	}
	return Object.freeze(scopes);
}

function normalizedAdminParticipant(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid administrator profile.");
	}
	const participantId = raw.participantId === null
		? null
		: boundedText(raw.participantId, "participant ID", 64);
	if (participantId !== null && !ADMIN_PARTICIPANT_ID_PATTERN.test(participantId)) {
		throw new Error("Invalid administrator profile.");
	}
	const displayName = raw.displayName === null
		? null
		: boundedText(raw.displayName, "participant name", 500);
	return Object.freeze({ participantId, displayName });
}

export function validateAdminSession(raw, expectedDeviceId = null) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid administrator connection response.");
	}
	const deviceId = boundedText(raw.deviceId, "device ID", 64);
	if (!DEVICE_ID_PATTERN.test(deviceId) || (expectedDeviceId && deviceId !== expectedDeviceId)) {
		throw new Error("Invalid connection device.");
	}
	if (raw.mode !== "admin" || !Array.isArray(raw.scopes)) {
		throw new Error("Only administrator connections are supported in the web app.");
	}
	const scopes = normalizedAdminScopes(raw.scopes);
	const accessExpiresAt = boundedText(raw.accessExpiresAt, "access expiry", 64);
	const refreshExpiresAt = boundedText(raw.refreshExpiresAt, "refresh expiry", 64);
	if (
		credentialTimestamp(refreshExpiresAt, "refresh expiry") <=
		credentialTimestamp(accessExpiresAt, "access expiry")
	) {
		throw new Error("The refresh connection must outlive the access connection.");
	}
	return Object.freeze({
		deviceId,
		mode: "admin",
		scopes,
		accessExpiresAt,
		refreshExpiresAt,
	});
}

export function validateAdminProfile(raw, expectedDeviceId) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid administrator profile.");
	}
	const deviceId = boundedText(raw.deviceId, "profile device ID", 64);
	if (!DEVICE_ID_PATTERN.test(deviceId) || deviceId !== expectedDeviceId) {
		throw new Error("The administrator profile belongs to a different device.");
	}
	if (raw.mode !== "admin") {
		throw new Error("This connection is not an administrator web-app connection.");
	}
	const scopes = normalizedAdminScopes(raw.scopes);
	const participant = raw.participant === null ? null : normalizedAdminParticipant(raw.participant);
	if (raw.wpRole !== null && (typeof raw.wpRole !== "string" || !ADMIN_ROLE_SLUGS.has(raw.wpRole))) {
		throw new Error("Invalid administrator profile.");
	}
	const wpRoleLabel = raw.wpRoleLabel === null
		? null
		: boundedText(raw.wpRoleLabel, "role label", 500);
	if (typeof raw.isAdministrator !== "boolean") {
		throw new Error("Invalid administrator profile.");
	}
	return Object.freeze({
		deviceId,
		mode: "admin",
		scopes,
		participant,
		wpRole: raw.wpRole,
		wpRoleLabel,
		isAdministrator: raw.isAdministrator,
		canManageShepherding: raw.canManageShepherding === true,
		...attendanceFlags(raw),
		// Since plugin 0.1.240, each left out by WordPress unless true and checked by it on
		// every request: the linked publisher is a current regular pioneer, and this account
		// (exactly the Coordinator, the Secretary or the Service Overseer) answers
		// applications for auxiliary pioneer service.
		pioneerHours: raw.pioneerHours === true,
		// Since plugin 0.1.269: the linked publisher is an approved auxiliary pioneer (never
		// sent together with pioneerHours).
		pioneerHoursAuxiliary: raw.pioneerHoursAuxiliary === true && raw.pioneerHours !== true,
		// A special pioneer or field missionary: totals and no goal, a key of its own as well.
		pioneerHoursTotals: raw.pioneerHoursTotals === true && raw.pioneerHours !== true && raw.pioneerHoursAuxiliary !== true,
		// Since plugin 0.1.290: the linked publisher may hold territory cards of their own.
		personalTerritories: raw.personalTerritories === true,
		// Since plugin 0.1.308: approved for public witnessing, so they may book shifts. Left
		// out by WordPress unless true, and checked by it on every request.
		publicWitnessing: raw.publicWitnessing === true,
		// Since plugin 0.1.336: the elders ask the linked publisher's family to look at its
		// emergency information, as for any other publisher.
		emergencyInfoRequest: parseEmergencyInfoRequest(raw.emergencyInfoRequest),
		maintenance: raw.maintenance === true,
		canDecideAuxiliaryPioneer: raw.canDecideAuxiliaryPioneer === true,
	});
}

/* ------------------------------------------------------------------ */
/* Territory cards and the territory servant tools                     */
/* (contracts/fixtures/mobile-territory-servant-v1.json). The          */
/* administrator shell uses the card and request parsers too.          */
/* ------------------------------------------------------------------ */

const TERRITORY_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
const MAX_TERRITORY_CARDS = 500;
const MAX_TERRITORY_GROUPS = 100;
const MAX_TERRITORY_REQUESTS = 500;
const MAX_TERRITORY_ROADS = 500;
// The server keeps at most 500 characters of a request note.
const MAX_TERRITORY_NOTE_LENGTH = 500;
// The site's time zone as wp_timezone_string() returns it: an IANA name such
// as "Africa/Johannesburg" or "UTC", or a fixed offset such as "+02:00".
const MAX_TIME_ZONE_LENGTH = 64;
const FIXED_OFFSET_TIME_ZONE_PATTERN = /^([+-])(0\d|1[0-4]):([0-5]\d)$/;
const NAMED_TIME_ZONE_PATTERN = /^[A-Za-z][A-Za-z0-9_+-]*(\/[A-Za-z0-9_+-]+)*$/;
const MAX_RECORD_SERVICE_YEARS = 12;
export const MAX_TERRITORY_MAP_CARD_BYTES = 2000000;
// One service year of S-13 pages (the server refuses more than 60 pages).
export const MAX_TERRITORY_RECORD_PDF_BYTES = 8000000;
const TERRITORY_MAP_WIDTH = 1600;
const TERRITORY_MAP_HEIGHT = 800;
const TERRITORY_HOLDER_TYPES = new Set(["group", "overseer", "circuit_overseer", "publisher"]);
// Matches territory_assignments.overseer_name, varchar(190).
export const CIRCUIT_OVERSEER_NAME_LIMIT = 190;
const S13_FILE_NAME_PATTERN = /^clm-s13-service-year-[0-9]{4}\.pdf$/;
const SHORT_MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];

// Limits count characters, as the server's columns do.
function territoryText(value, field, maximum) {
	if (typeof value !== "string" || value.length === 0 || Array.from(value).length > maximum || CONTROL_PATTERN.test(value)) {
		throw new Error(`Invalid territory response ${field}.`);
	}
	return value;
}

function territoryOptionalText(value, field, maximum) {
	if (value === null || value === undefined) return null;
	return territoryText(value, field, maximum);
}

// Request notes are typed in a multi-line box (Input::textarea on the server
// keeps line breaks), so tabs and line breaks are allowed here; every other
// control character is still refused. "\r\n" and a lone "\r" become "\n".
function territoryNoteText(value, field, maximum) {
	if (value === null || value === undefined) return null;
	if (typeof value !== "string") throw new Error(`Invalid territory response ${field}.`);
	const note = value.replace(/\r\n?/g, "\n");
	if (note.trim() === "") return null;
	if (Array.from(note).length > maximum || CONTROL_PATTERN.test(note.replace(/[\t\n]/g, ""))) {
		throw new Error(`Invalid territory response ${field}.`);
	}
	return note;
}

function territoryLooseText(value, field, maximum) {
	if (value === null || value === undefined) return "";
	if (typeof value !== "string" || Array.from(value).length > maximum || CONTROL_PATTERN.test(value)) {
		throw new Error(`Invalid territory response ${field}.`);
	}
	return value;
}

function territoryInt(value, field) {
	if (typeof value !== "number" || !Number.isSafeInteger(value)) {
		throw new Error(`Invalid territory response ${field}.`);
	}
	return value;
}

function territoryGroupId(value, field) {
	const id = territoryInt(value, field);
	if (id <= 0) throw new Error(`Invalid territory response ${field}.`);
	return id;
}

function territoryId(value, field) {
	const id = territoryText(value, field, 64);
	if (!TERRITORY_ID_PATTERN.test(id)) throw new Error(`Invalid territory response ${field}.`);
	return id;
}

function territoryDate(value, field) {
	if (!isValidIsoDate(value)) throw new Error(`Invalid territory response ${field}.`);
	return value;
}

function territoryTimestamp(value, field) {
	if (typeof value !== "string" || !CREDENTIAL_TIME_PATTERN.test(value)) {
		throw new Error(`Invalid territory response ${field}.`);
	}
	return value;
}

function territoryGroup(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid territory group.");
	}
	return Object.freeze({ id: territoryGroupId(raw.id, "group ID"), label: territoryText(raw.label, "group label", 160) });
}

const TERRITORY_DEFAULT_TYPE = "house_to_house";
const TERRITORY_TYPE_LABELS = Object.freeze({
	house_to_house: "House-to-house",
	business: "Business",
	letter_writing: "Letter writing",
});

/**
 * What a card is for. A plugin from before the types sends none, and that is house-to-house.
 * A type this page does not know yet is kept, so it never stops the list from opening.
 */
function territoryTypeOf(value) {
	return typeof value === "string" && /^[a-z][a-z0-9_]{0,31}$/.test(value) ? value : TERRITORY_DEFAULT_TYPE;
}

/** The words for a card's type; one added to WordPress later is written from its key. */
export function territoryTypeLabel(card) {
	const type = territoryTypeOf(card?.territoryType);
	if (Object.hasOwn(TERRITORY_TYPE_LABELS, type)) return TERRITORY_TYPE_LABELS[type];
	const words = type.replace(/_+/g, " ").trim();
	return words.charAt(0).toUpperCase() + words.slice(1);
}

/** The words for a card that is not house-to-house, or "": an ordinary card says nothing about its type. */
export function specialTerritoryTypeLabel(card) {
	return territoryTypeOf(card?.territoryType) === TERRITORY_DEFAULT_TYPE ? "" : territoryTypeLabel(card);
}

/** The badge of a card that is not house-to-house, or null. */
export function territoryTypeBadge(doc, card) {
	const label = specialTerritoryTypeLabel(card);
	return label ? overviewNode(doc, "span", "clm-badge clm-badge--info", label) : null;
}

/** The types these cards have: the known ones in their usual order, then any this page does not know. */
export function territoryTypesInUse(cards) {
	const counts = new Map();
	for (const card of cards) {
		const type = territoryTypeOf(card?.territoryType);
		counts.set(type, (counts.get(type) || 0) + 1);
	}
	const known = Object.keys(TERRITORY_TYPE_LABELS).filter((type) => counts.has(type));
	const others = [...counts.keys()].filter((type) => !known.includes(type)).sort();
	return [...known, ...others].map((type) => ({ type, label: territoryTypeLabel({ territoryType: type }), count: counts.get(type) }));
}

/**
 * Buttons that show the cards of one type, or null while every card has the same type.
 * They only hide and show the drawn cards, so a form open elsewhere on the page stays as it is.
 *
 * @param {Document} doc
 * @param {{ card: object, node: HTMLElement }[]} drawn The cards of the list and what shows each.
 * @param {string} selected The type chosen before, or "" for every card. One no card has is dropped.
 * @param {(type: string) => void} onSelect
 * @returns {HTMLElement|null}
 */
export function territoryTypeFilterBar(doc, drawn, selected, onSelect) {
	const types = territoryTypesInUse(drawn.map(({ card }) => card));
	const several = types.length > 1;
	let current = several && types.some(({ type }) => type === selected) ? selected : "";
	if (current !== selected) onSelect(current);
	if (!several) return null;
	const bar = overviewNode(doc, "div", "clm-board-chips clm-territory-types");
	bar.setAttribute("role", "group");
	bar.setAttribute("aria-label", "Show cards by type");
	const status = overviewNode(doc, "p", "clm-sr-only");
	status.setAttribute("role", "status");
	status.setAttribute("aria-live", "polite");
	status.setAttribute("aria-atomic", "true");
	const chips = new Map();
	const show = () => {
		for (const [type, chip] of chips) {
			chip.className = `clm-board-chip${type === current ? " is-active" : ""}`;
			chip.setAttribute("aria-pressed", type === current ? "true" : "false");
		}
		let shown = 0;
		for (const { card, node } of drawn) {
			const hide = current !== "" && territoryTypeOf(card.territoryType) !== current;
			node.hidden = hide;
			if (!hide) shown += 1;
		}
		return shown;
	};
	for (const { type, label, count } of [{ type: "", label: "All", count: drawn.length }, ...types]) {
		const chip = overviewNode(doc, "button", "clm-board-chip", `${label} ${count}`);
		chip.type = "button";
		chip.dataset.clmTerritoryControl = `type-${type || "all"}`;
		chip.addEventListener("click", () => {
			if (current === type) return;
			current = type;
			onSelect(type);
			const shown = show();
			status.textContent = "";
			status.textContent = type === ""
				? (shown === 1 ? "1 territory shown." : `${shown} territories shown.`)
				: (shown === 1 ? `1 ${label} territory shown.` : `${shown} ${label} territories shown.`);
		});
		chips.set(type, chip);
		bar.append(chip);
	}
	bar.append(status);
	show();
	return bar;
}

/** GET territory-cards and the territory servant's portfolio: the cards and the groups. */
export function parseTerritoryPortfolio(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The territory response is invalid.");
	}
	if (response.contractVersion !== 1) {
		throw new Error("This territory contract version is not supported.");
	}
	const accessMode = territoryText(response.accessMode, "access mode", 32);
	if (accessMode !== "all" && accessMode !== "allocated") {
		throw new Error("Unsupported territory access mode.");
	}
	if (!Array.isArray(response.cards) || response.cards.length > MAX_TERRITORY_CARDS) {
		throw new Error("The territory portfolio is too large.");
	}
	const seen = new Set();
	const cards = response.cards.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid territory card.");
		}
		const id = territoryId(raw.territoryId, "territory ID");
		if (seen.has(id)) throw new Error("The territory portfolio contains a duplicate.");
		seen.add(id);
		const number = territoryInt(raw.number, "territory number");
		if (typeof raw.hasPreview !== "boolean") throw new Error("Invalid territory card.");
		return Object.freeze({
			territoryId: id,
			number,
			locality: territoryLooseText(raw.locality, "territory locality", 190),
			territoryType: territoryTypeOf(raw.territoryType),
			allocationType: territoryText(raw.allocationType, "allocation type", 32),
			allocationPurpose: territoryText(raw.allocationPurpose, "allocation purpose", 32),
			responsibleLabel: territoryText(raw.responsibleLabel, "responsible label", 160),
			assignedDate: territoryOptionalText(raw.assignedDate, "assigned date", 10),
			estimatedCompletionDate: territoryOptionalText(raw.estimatedCompletionDate, "target date", 10),
			hasPreview: raw.hasPreview,
		});
	});
	const groups = Array.isArray(response.groups) ? response.groups.map(territoryGroup) : [];
	if (groups.length > MAX_TERRITORY_GROUPS) throw new Error("The territory group list is too large.");
	return Object.freeze({
		contractVersion: 1,
		congregationName: territoryOptionalText(response.congregationName, "congregation name", 160),
		accessMode,
		groups: Object.freeze(groups),
		cards: Object.freeze(cards),
	});
}

/** One card with its saved S-12 reference and highlighted roads. */
export function parseTerritoryCard(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The territory card response is invalid.");
	}
	const summary = parseTerritoryPortfolio({
		contractVersion: 1,
		accessMode: "all",
		cards: [{
			territoryId: response.territoryId,
			number: response.number,
			locality: response.locality ?? "",
			territoryType: response.territoryType,
			allocationType: response.allocationType,
			allocationPurpose: response.allocationPurpose,
			responsibleLabel: response.responsibleLabel,
			assignedDate: response.assignedDate ?? null,
			estimatedCompletionDate: response.estimatedCompletionDate ?? null,
			hasPreview: response.mapCard !== null && response.mapCard !== undefined,
		}],
	}).cards[0];
	if (!("mapCard" in response)) throw new Error("Missing territory map-card reference.");
	let mapCard = null;
	if (response.mapCard !== null && response.mapCard !== undefined) {
		const raw = response.mapCard;
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid territory map-card reference.");
		}
		const byteSize = territoryInt(raw.byteSize, "map-card size");
		if (byteSize < 1 || byteSize > MAX_TERRITORY_MAP_CARD_BYTES) {
			throw new Error("Invalid territory map-card byte size.");
		}
		if (territoryInt(raw.width, "map-card width") !== TERRITORY_MAP_WIDTH) {
			throw new Error("Invalid territory map-card width.");
		}
		if (territoryInt(raw.height, "map-card height") !== TERRITORY_MAP_HEIGHT) {
			throw new Error("Invalid territory map-card height.");
		}
		const revision = territoryText(raw.revision, "map-card revision", 64);
		if (!HEX_REVISION_PATTERN.test(revision)) throw new Error("Invalid territory map-card revision.");
		mapCard = Object.freeze({
			revision,
			byteSize,
			width: TERRITORY_MAP_WIDTH,
			height: TERRITORY_MAP_HEIGHT,
			capturedAt: territoryText(raw.capturedAt, "map-card capture time", 19),
		});
	}
	if (!Array.isArray(response.highlightedRoads) || response.highlightedRoads.length > MAX_TERRITORY_ROADS) {
		throw new Error("The territory card roads are invalid.");
	}
	const roads = response.highlightedRoads.map((road) => territoryText(road, "highlighted road", 300));
	if (new Set(roads).size !== roads.length) throw new Error("The territory card contains a duplicate road.");
	return Object.freeze({ ...summary, mapCard, highlightedRoads: Object.freeze(roads) });
}

function parseTerritoryRequest(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid territory request.");
	}
	const status = territoryText(raw.status, "request status", 32);
	if (!["open", "approved", "declined"].includes(status)) {
		throw new Error("Invalid territory request status.");
	}
	const parsedTerritoryId = raw.territoryId === null || raw.territoryId === undefined ? null : territoryId(raw.territoryId, "request territory");
	return Object.freeze({
		id: territoryId(raw.id, "request ID"),
		territoryId: parsedTerritoryId,
		territoryNumber: typeof raw.territoryNumber === "number" ? raw.territoryNumber : null,
		territoryLocality: territoryLooseText(raw.territoryLocality, "request locality", 190) || null,
		territoryType: parsedTerritoryId === null ? null : territoryTypeOf(raw.territoryType),
		groupId: territoryGroupId(raw.groupId, "request group"),
		status,
		note: territoryNoteText(raw.note, "request note", MAX_TERRITORY_NOTE_LENGTH),
		createdAt: territoryText(raw.createdAt, "request creation time", 19),
		updatedAt: territoryLooseText(raw.updatedAt, "request update time", 19),
		resolvedAt: territoryOptionalText(raw.resolvedAt, "request resolution time", 19),
		// Only on a publisher's own request (since plugin 0.1.290).
		participantId: typeof raw.participantId === "string" ? raw.participantId : null,
		requesterName: typeof raw.requesterName === "string" ? raw.requesterName.trim() : "",
	});
}

/** GET territory-requests: the groups and the card requests. */
export function parseTerritoryRequests(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("The territory request response is invalid.");
	}
	const groups = Array.isArray(response.groups) ? response.groups.map(territoryGroup) : [];
	if (!Array.isArray(response.requests) || response.requests.length > MAX_TERRITORY_REQUESTS) {
		throw new Error("The territory request list is too large.");
	}
	const seen = new Set();
	const requests = response.requests.map((raw) => {
		const request = parseTerritoryRequest(raw);
		if (seen.has(request.id)) throw new Error("The territory request list contains a duplicate.");
		seen.add(request.id);
		return request;
	});
	return Object.freeze({ groups: Object.freeze(groups), requests: Object.freeze(requests) });
}

function parseTerritoryHolder(raw) {
	if (raw === null) return null;
	if (!raw || typeof raw !== "object" || Array.isArray(raw) || !TERRITORY_HOLDER_TYPES.has(raw.type) || typeof raw.isYou !== "boolean") {
		throw new Error("Invalid territory response card holder.");
	}
	return Object.freeze({
		type: raw.type,
		name: territoryOptionalText(raw.name, "card holder name", CIRCUIT_OVERSEER_NAME_LIMIT),
		since: raw.since === null ? null : territoryDate(raw.since, "card holder date"),
		isYou: raw.isYou,
	});
}

function parseTerritoryCardState(raw, card) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw) || raw.territoryId !== card.territoryId) {
		throw new Error("Invalid territory response card state.");
	}
	const groupId = raw.groupId === null ? null : territoryGroupId(raw.groupId, "card group");
	if (typeof raw.issuable !== "boolean") throw new Error("Invalid territory response card state.");
	const holder = parseTerritoryHolder(raw.holder);
	// Only a card that is in, and belongs to a group, can be given out.
	if (raw.issuable && (holder !== null || groupId === null)) {
		throw new Error("Invalid territory response card state.");
	}
	return Object.freeze({ territoryId: card.territoryId, groupId, issuable: raw.issuable, holder });
}

function serviceYearValue(value, field) {
	const year = territoryInt(value, field);
	if (year < 1000 || year > 9999) throw new Error(`Invalid territory response ${field}.`);
	return year;
}

/**
 * GET territory-servant. Everyone who is not a territory servant gets
 * { isTerritoryServant: false } and nothing else. For a servant, cardStates
 * has one entry per portfolio card, in the same order.
 */
export function parseTerritoryServantState(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw) || raw.contractVersion !== 1 || typeof raw.isTerritoryServant !== "boolean") {
		throw new Error("Invalid territory servant response.");
	}
	if (!raw.isTerritoryServant) return Object.freeze({ contractVersion: 1, isTerritoryServant: false });
	const today = territoryDate(raw.today, "today");
	const currentServiceYear = serviceYearValue(raw.currentServiceYear, "service year");
	const timeZone = raw.timeZone;
	if (!isSiteTimeZone(timeZone)) throw new Error("Invalid territory response time zone.");
	if (!Array.isArray(raw.recordServiceYears) || raw.recordServiceYears.length < 1 || raw.recordServiceYears.length > MAX_RECORD_SERVICE_YEARS) {
		throw new Error("Invalid territory response record years.");
	}
	const recordServiceYears = raw.recordServiceYears.map((year) => serviceYearValue(year, "record year"));
	if (recordServiceYears.some((year, index) => index > 0 && year >= recordServiceYears[index - 1])) {
		throw new Error("Invalid territory response record years.");
	}
	const portfolio = parseTerritoryPortfolio(raw.portfolio);
	if (portfolio.accessMode !== "all") throw new Error("Invalid territory servant response.");
	if (!Array.isArray(raw.cardStates) || raw.cardStates.length !== portfolio.cards.length) {
		throw new Error("Invalid territory response card state.");
	}
	const cardStates = raw.cardStates.map((state, index) => parseTerritoryCardState(state, portfolio.cards[index]));
	const { requests } = parseTerritoryRequests({ requests: raw.requests });
	const publishers = Array.isArray(raw.publishers)
		? raw.publishers
			.filter((entry) => entry && typeof entry === "object" && !Array.isArray(entry) && typeof entry.id === "string" && entry.id.trim() !== "")
			.map((entry) => Object.freeze({
				id: territoryId(entry.id, "publisher ID"),
				name: territoryLooseText(entry.name, "publisher name", CIRCUIT_OVERSEER_NAME_LIMIT),
				groupId: entry.groupId === null || entry.groupId === undefined ? null : territoryGroupId(entry.groupId, "publisher group"),
			}))
		: [];
	return Object.freeze({
		contractVersion: 1,
		isTerritoryServant: true,
		today,
		currentServiceYear,
		recordServiceYears: Object.freeze(recordServiceYears),
		timeZone,
		portfolio,
		cardStates: Object.freeze(cardStates),
		requests,
		publishers: Object.freeze(publishers),
	});
}

/** The cards a request's group can be given now, in portfolio order. */
export function issuableCardsForGroup(state, groupId) {
	if (!state?.isTerritoryServant) return [];
	return state.portfolio.cards.filter((card, index) => {
		const cardState = state.cardStates[index];
		return cardState.issuable && cardState.groupId === groupId;
	});
}

/**
 * The cards a servant can choose for a request that names none, in portfolio
 * order. A group's request takes a free card of that group. A publisher's own
 * request (it has a participantId) takes any free card the servant may give
 * out, as when a card is given to that publisher directly.
 */
export function issuableCardsForRequest(state, request) {
	if (!state?.isTerritoryServant || !request || request.territoryId !== null) return [];
	if (typeof request.participantId !== "string" || request.participantId === "") {
		return issuableCardsForGroup(state, request.groupId);
	}
	return state.portfolio.cards.filter((card, index) => state.cardStates[index].issuable);
}

/**
 * Why a request cannot be approved here, or null when it can. A request for
 * any free card needs a free card (of its group, unless a publisher asked for
 * a card of their own); a request that names a card needs that card in, and
 * given out by the request's group.
 */
export function territoryApproveBlocker(state, request) {
	if (!state?.isTerritoryServant || !request) return "This request cannot be approved here.";
	if (request.territoryId === null) {
		if (issuableCardsForRequest(state, request).length > 0) return null;
		return typeof request.participantId === "string" && request.participantId !== ""
			? "No free card to give out. Choose one in WordPress."
			: "No free card for this group. Choose one in WordPress.";
	}
	const index = state.portfolio.cards.findIndex((card) => card.territoryId === request.territoryId);
	const number = index >= 0 ? state.portfolio.cards[index].number : request.territoryNumber;
	const name = number === null || number === undefined ? "This card" : `Territory ${number}`;
	if (index < 0) return `${name} is no longer in the list. Decline the request.`;
	const cardState = state.cardStates[index];
	if (cardState.holder !== null) return `${name} is out. Decline it, or mark the card returned first.`;
	if (cardState.groupId === null) return `${name} is not given out by a group. Decline it, or change that in WordPress.`;
	if (cardState.groupId !== request.groupId) return `${name} now belongs to another group. Decline it, or change that in WordPress.`;
	if (!cardState.issuable) return `${name} cannot be given out now. Decline it, or change that in WordPress.`;
	return null;
}

function isSiteTimeZone(value) {
	return typeof value === "string" && value.length > 0 && value.length <= MAX_TIME_ZONE_LENGTH &&
		(FIXED_OFFSET_TIME_ZONE_PATTERN.test(value) || NAMED_TIME_ZONE_PATTERN.test(value));
}

let siteDateFormatter = null;

/** A formatter for the calendar day in a named zone; throws RangeError when the runtime does not know the zone. */
function siteDayFormatter(timeZone) {
	if (siteDateFormatter?.timeZone !== timeZone) {
		siteDateFormatter = {
			timeZone,
			format: new Intl.DateTimeFormat("en-CA", { timeZone, year: "numeric", month: "2-digit", day: "2-digit" }),
		};
	}
	return siteDateFormatter.format;
}

function utcDayPart(date) {
	return [
		String(date.getUTCFullYear()).padStart(4, "0"),
		String(date.getUTCMonth() + 1).padStart(2, "0"),
		String(date.getUTCDate()).padStart(2, "0"),
	].join("-");
}

/**
 * The site's calendar date of a UTC "Y-m-d H:i:s" time (request times are
 * stored in UTC), in the site's time zone from GET territory-servant. A
 * named zone goes through Intl, so each time uses the offset in force on
 * its own day (daylight saving included); a fixed "+02:00" offset is added
 * directly. When this browser does not know the zone, the UTC date is
 * shown. Null when either value is not one the server sends.
 */
export function siteDateFromUtc(timestamp, timeZone) {
	if (typeof timestamp !== "string" || !CREDENTIAL_TIME_PATTERN.test(timestamp)) return null;
	if (!isSiteTimeZone(timeZone)) return null;
	const [datePart, timePart] = timestamp.split(" ");
	if (!isValidIsoDate(datePart)) return null;
	const [year, month, day] = datePart.split("-").map(Number);
	const [hour, minute, second] = timePart.split(":").map(Number);
	if (hour > 23 || minute > 59 || second > 59) return null;
	const fixed = FIXED_OFFSET_TIME_ZONE_PATTERN.exec(timeZone);
	if (fixed) {
		const offset = (fixed[1] === "-" ? -1 : 1) * ((Number(fixed[2]) * 60) + Number(fixed[3]));
		return utcDayPart(new Date(Date.UTC(year, month - 1, day, hour, minute + offset, second)));
	}
	try {
		const parts = siteDayFormatter(timeZone).formatToParts(new Date(Date.UTC(year, month - 1, day, hour, minute, second)));
		const value = (type) => parts.find((part) => part.type === type)?.value ?? "";
		const local = `${value("year").padStart(4, "0")}-${value("month")}-${value("day")}`;
		return isValidIsoDate(local) ? local : datePart;
	} catch {
		// RangeError: this browser's time zone data does not have the zone.
		return datePart;
	}
}

/** A site date as "2 Nov 2029". */
export function shortSiteDate(value) {
	if (!isValidIsoDate(value)) return String(value ?? "");
	const [year, month, day] = value.split("-").map(Number);
	return `${day} ${SHORT_MONTHS[month - 1]} ${year}`;
}

/** Who has a card now, in a line: "Out: Group 1 since 2 Nov 2029", "Available", ... */
export function territoryHolderText(cardState) {
	const holder = cardState?.holder ?? null;
	if (holder === null) return cardState?.issuable ? "Available" : "Not given out by a group";
	const since = holder.since ? ` since ${shortSiteDate(holder.since)}` : "";
	if (holder.type === "circuit_overseer") {
		return `Out: circuit overseer${holder.name ? ` ${holder.name}` : ""}${since}`;
	}
	if (holder.isYou) return `Out: you${since}`;
	const fallback = holder.type === "group" ? "a group" : holder.type === "publisher" ? "a publisher" : "an overseer";
	return `Out: ${holder.name || fallback}${since}`;
}

/** The { assignment } answer to give out, mark returned and approve. */
export function parseTerritoryAssignmentResponse(raw) {
	const assignment = raw?.assignment;
	if (!assignment || typeof assignment !== "object" || Array.isArray(assignment) || !TERRITORY_HOLDER_TYPES.has(assignment.assigneeType)) {
		throw new Error("Invalid territory assignment response.");
	}
	if (!/^[0-9]{4}$/.test(String(assignment.serviceYear ?? ""))) {
		throw new Error("Invalid territory response service year.");
	}
	return Object.freeze({
		id: territoryId(assignment.id, "assignment ID"),
		territoryId: territoryId(assignment.territoryId, "assignment territory"),
		groupId: assignment.groupId === null ? null : territoryGroupId(assignment.groupId, "assignment group"),
		allocationPurpose: territoryText(assignment.allocationPurpose, "allocation purpose", 32),
		territoryNumber: territoryInt(assignment.territoryNumber, "territory number"),
		territoryLocality: territoryLooseText(assignment.territoryLocality, "territory locality", 190) || null,
		assigneeType: assignment.assigneeType,
		overseerName: territoryLooseText(assignment.overseerName, "assignee name", CIRCUIT_OVERSEER_NAME_LIMIT),
		serviceYear: String(assignment.serviceYear),
		dateAssigned: territoryDate(assignment.dateAssigned, "date given out"),
		dateCompleted: assignment.dateCompleted === null ? null : territoryDate(assignment.dateCompleted, "date returned"),
		createdAt: territoryTimestamp(assignment.createdAt, "assignment creation time"),
		updatedAt: territoryTimestamp(assignment.updatedAt, "assignment update time"),
	});
}

/** The { request } answer to decline. */
export function parseTerritoryRequestResponse(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid territory request response.");
	}
	return parseTerritoryRequest(raw.request);
}

function territoryAssigneeFields({ assigneeType, circuitOverseerName = null, participantId = null, dateAssigned = null }) {
	if (assigneeType !== "group" && assigneeType !== "circuit_overseer" && assigneeType !== "publisher") {
		throw new Error("Choose who gets the card.");
	}
	const body = { assigneeType };
	if (assigneeType === "circuit_overseer") {
		const name = typeof circuitOverseerName === "string" ? circuitOverseerName.trim() : "";
		if (name === "" || Array.from(name).length > CIRCUIT_OVERSEER_NAME_LIMIT || CONTROL_PATTERN.test(name)) {
			throw new Error("Enter the circuit overseer's name.");
		}
		body.circuitOverseerName = name;
	}
	if (assigneeType === "publisher") {
		const pid = typeof participantId === "string" ? participantId.trim() : "";
		if (pid === "" || !TERRITORY_ID_PATTERN.test(pid)) {
			throw new Error("Choose a publisher.");
		}
		body.participantId = pid;
	}
	if (dateAssigned !== null && dateAssigned !== undefined) {
		if (!isValidIsoDate(dateAssigned)) throw new Error("Choose the date the card was given out.");
		body.dateAssigned = dateAssigned;
	}
	return body;
}

/** POST territory-servant/cards/{id}/issue. */
export function territoryIssueBody(choice) {
	return Object.freeze(territoryAssigneeFields(choice || {}));
}

/**
 * POST territory-servant/cards/{id}/return. The date is always sent: the
 * form's date, or the server's today when the form has none.
 */
export function territoryReturnBody({ dateCompleted = null, today = null } = {}) {
	const date = dateCompleted === null || dateCompleted === undefined || dateCompleted === "" ? today : dateCompleted;
	if (!isValidIsoDate(date)) throw new Error("Choose the date the card came back.");
	return Object.freeze({ dateCompleted: date });
}

/**
 * POST territory-servant/requests/{id}/approve. A request for any free card
 * needs the card chosen here; a request that names a card never sends one.
 */
export function territoryApproveBody(request, choice) {
	const body = territoryAssigneeFields(choice || {});
	if (request?.territoryId === null) {
		const card = choice?.territoryId;
		if (typeof card !== "string" || !TERRITORY_ID_PATTERN.test(card)) {
			throw new Error("Choose a card to give out.");
		}
		body.territoryId = card;
	}
	return Object.freeze(body);
}

/** Query for GET territory-servant/record: a string, as the server reads the signed query. */
export function territoryRecordQuery(serviceYear) {
	// The server accepts service years 2000 to 2200 (Mobile::territory_servant_record()).
	if (!Number.isInteger(serviceYear) || serviceYear < 2000 || serviceYear > 2200) {
		throw new Error("Choose a service year.");
	}
	return Object.freeze({ serviceYear: String(serviceYear) });
}

export function isS13FileName(name) {
	return typeof name === "string" && S13_FILE_NAME_PATTERN.test(name);
}

/** GET my-territories: open personal territory cards and requests for an active publisher. */
export function parsePersonalTerritories(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw) || raw.contractVersion !== 1) {
		throw new Error("Invalid personal territories response.");
	}
	const today = territoryDate(raw.today, "today");
	const groupId = territoryGroupId(raw.groupId, "group");
	if (!Array.isArray(raw.cards)) {
		throw new Error("Invalid personal territories response cards.");
	}
	const cards = raw.cards.map((entry) => {
		if (!entry || typeof entry !== "object" || Array.isArray(entry)) {
			throw new Error("Invalid personal territory card.");
		}
		return Object.freeze({
			assignmentId: territoryId(entry.assignmentId, "assignment ID"),
			territoryId: territoryId(entry.territoryId, "territory ID"),
			number: territoryInt(entry.number, "territory number"),
			locality: territoryLooseText(entry.locality, "territory locality", 190) || null,
			territoryType: territoryTypeOf(entry.territoryType),
			groupId: territoryGroupId(entry.groupId, "territory group"),
			groupLabel: territoryLooseText(entry.groupLabel, "territory group label", 120),
			allocationPurpose: territoryText(entry.allocationPurpose, "allocation purpose", 32),
			dateAssigned: territoryDate(entry.dateAssigned, "date assigned"),
			dueDate: territoryDate(entry.dueDate, "due date"),
			daysOut: territoryInt(entry.daysOut, "days out"),
			isDueSoon: Boolean(entry.isDueSoon),
			isOverdue: Boolean(entry.isOverdue),
			hasPreview: Boolean(entry.hasPreview),
		});
	});
	const { requests } = parseTerritoryRequests({ requests: Array.isArray(raw.requests) ? raw.requests : [] });
	return Object.freeze({
		contractVersion: 1,
		today,
		groupId,
		cards: Object.freeze(cards),
		requests,
	});
}

/** The { assignment } answer to a publisher returning their own card. */
export function parsePersonalTerritoryReturn(raw) {
	const assignment = raw && typeof raw === "object" ? raw.assignment : null;
	if (!assignment || typeof assignment !== "object" || Array.isArray(assignment)) {
		throw new Error("Invalid territory return response.");
	}
	return Object.freeze({
		territoryNumber: territoryInt(assignment.territoryNumber, "territory number"),
		dateCompleted: territoryDate(assignment.dateCompleted, "date returned"),
	});
}

/** POST my-territories/requests: optional short note. */
export function personalTerritoryRequestBody({ note = null } = {}) {
	if (note === null || note === undefined) return Object.freeze({});
	const trimmed = typeof note === "string" ? note.trim() : "";
	if (trimmed === "") return Object.freeze({});
	if (Array.from(trimmed).length > 240 || /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/.test(trimmed)) {
		throw new Error("Enter a shorter note without control characters.");
	}
	return Object.freeze({ note: trimmed });
}

/**
 * The S-13 file name to save. The server's name is used when it is an S-13
 * name; one for another service year is refused.
 */
export function s13FileName(serviceYear, serverName = null) {
	const expected = `clm-s13-service-year-${territoryRecordQuery(serviceYear).serviceYear}.pdf`;
	if (!isS13FileName(serverName)) return expected;
	if (serverName !== expected) throw new Error("The S-13 territory record was for another service year.");
	return serverName;
}

// A Uint8Array from any realm (a test window's TextEncoder makes its own).
function isByteArray(bytes) {
	return ArrayBuffer.isView(bytes) && Object.prototype.toString.call(bytes) === "[object Uint8Array]";
}

/** A PDF starts with %PDF- and ends with %%EOF (trailing whitespace allowed). */
export function isPdfBytes(bytes, maximum = MAX_TERRITORY_RECORD_PDF_BYTES) {
	if (!isByteArray(bytes) || bytes.length < 16 || bytes.length > maximum) return false;
	if (String.fromCharCode(...bytes.subarray(0, 5)) !== "%PDF-") return false;
	let tail = "";
	for (let index = Math.max(0, bytes.length - 64); index < bytes.length; index += 1) tail += String.fromCharCode(bytes[index]);
	return tail.includes("%%EOF");
}

/** A JPEG starts with FF D8 and ends with FF D9. */
export function isJpegBytes(bytes, maximum = MAX_TERRITORY_MAP_CARD_BYTES) {
	return (
		isByteArray(bytes) && bytes.length >= 4 && bytes.length <= maximum &&
		bytes[0] === 0xff && bytes[1] === 0xd8 &&
		bytes[bytes.length - 2] === 0xff && bytes[bytes.length - 1] === 0xd9
	);
}

/**
 * Hand a PDF to the share sheet, or download it where sharing files is not
 * available. Resolves "shared", "cancelled", "needs-tap" (the browser wants a
 * fresh tap first, because the download took a moment) or "downloaded".
 * Nothing is stored; the download link is revoked after 30 seconds.
 */
export async function deliverPdf(file, env = null, allowRetryPrompt = false) {
	const nav = env?.navigator ?? (typeof navigator !== "undefined" ? navigator : null);
	if (nav && typeof nav.share === "function" && typeof nav.canShare === "function" && nav.canShare({ files: [file] })) {
		try {
			await nav.share({ files: [file], title: file.name });
			return "shared";
		} catch (error) {
			if (error?.name === "AbortError") return "cancelled";
			if (error?.name === "NotAllowedError" && allowRetryPrompt) return "needs-tap";
			// Any other refusal: the file can still be downloaded.
		}
	}
	const doc = env?.document ?? document;
	const urls = env?.URL ?? URL;
	const url = urls.createObjectURL(file);
	const link = doc.createElement("a");
	link.href = url;
	link.download = file.name;
	link.rel = "noopener";
	link.hidden = true;
	if (typeof doc.body.append === "function") doc.body.append(link);
	else doc.body.appendChild(link);
	link.click();
	link.remove();
	setTimeout(() => urls.revokeObjectURL(url), 30000);
	return "downloaded";
}

/**
 * Shared PDF share controller managing button locking, pending File retry
 * (iOS Safari NotAllowedError), byte-buffer zeroing in finally, stale-generation
 * checks, needs-tap prompts, status copy mapping, and error cleanup.
 */
export function createPdfShareController(options = {}) {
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
			btn.setAttribute("aria-label", accessibleLabel(visibleText, trimmedContext));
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
		const callPreparingText = callOptions.preparingText ?? preparingText;
		const callContext = callOptions.accessibleContext ?? accessibleContext;

		const internalGen = generation;
		const externalGen = typeof getGeneration === "function" ? getGeneration() : null;
		const isStillCurrent = () => {
			if (internalGen !== generation) return false;
			if (typeof getGeneration === "function" && getGeneration() !== externalGen) return false;
			if (typeof isCurrent === "function" && !isCurrent()) return false;
			return true;
		};

		const runShare = async () => {
			try {
				let file = pending;
				let outcome;
				if (file) {
					// The earlier attempt needed a fresh tap; this tap is it.
					outcome = await callDeliver(file, callEnv, false);
				} else {
					if (statusEl) statusEl.textContent = callPreparingText;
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
					await onError(error, {
						stale,
						reset: (opts = {}) => reset({ button: btn, status: statusEl, accessibleContext: callContext, ...opts }),
						button: btn,
						status: statusEl,
					});
				}
				return "error";
			}
		};

		return btn ? runWithBusyButtonFocus(btn, runShare) : runShare();
	}

	return {
		pending: () => pending,
		generation: () => generation,
		buttonLabel: () => (pending ? `Tap to share ${pending.name}` : defaultLabel),
		reset,
		share,
	};
}

export const TEXT_SCALE_STORAGE_KEY = "clm-app-text-scale";
export const TEXT_SCALES = Object.freeze([
	Object.freeze({ id: "small", label: "Small" }),
	Object.freeze({ id: "default", label: "Default" }),
	Object.freeze({ id: "large", label: "Large" }),
	Object.freeze({ id: "extra_large", label: "Extra large" }),
]);

/** Return a known text-scale identifier, defaulting to "default". */
export function normalizeTextScale(value) {
	return TEXT_SCALES.some((entry) => entry.id === value) ? value : "default";
}

export const OFFLINE_COPY_PREF_KEY = "clm-app-keep-offline-copy";
export const OFFLINE_SNAPSHOT_MAX_AGE_MS = 30 * 24 * 60 * 60 * 1000;
export const OFFLINE_SNAPSHOT_CLOCK_SKEW_MS = 24 * 60 * 60 * 1000;
export const OFFLINE_SNAPSHOT_REWRITE_MS = 60 * 60 * 1000;
export const OFFLINE_MAP_BATCH_LIMIT = 20;
export const OFFLINE_MAP_BATCH_CONCURRENCY = 3;

/**
 * Run an async worker across items with at most `concurrency` in flight.
 * No new item starts once `shouldStop()` returns true or a worker throws;
 * the workers already running finish before this returns, so nothing is
 * still in flight afterwards. The first error is returned, not thrown.
 *
 * @template T, R
 * @param {readonly T[]} items
 * @param {(item: T, index: number) => Promise<R>} worker
 * @param {{
 *   concurrency?: number,
 *   shouldStop?: (() => boolean) | null,
 *   onItemDone?: ((info: { item: T, index: number, completed: number, total: number, result: R }) => void) | null,
 * }} [options]
 * @returns {Promise<{ completed: number, stopped: boolean, error: unknown }>}
 */
export async function runBoundedWorkerPool(items, worker, options = {}) {
	const list = Array.isArray(items) ? items : [];
	if (list.length === 0) return { completed: 0, stopped: false, error: null };
	const requested = Number.isInteger(options.concurrency) && options.concurrency > 0
		? options.concurrency
		: OFFLINE_MAP_BATCH_CONCURRENCY;
	const limit = Math.max(1, Math.min(requested, list.length));
	const shouldStop = typeof options.shouldStop === "function" ? options.shouldStop : null;
	const onItemDone = typeof options.onItemDone === "function" ? options.onItemDone : null;

	let nextIndex = 0;
	let completed = 0;
	let stopped = false;
	let fatalError = null;

	async function runWorker() {
		while (true) {
			if (!stopped && shouldStop && shouldStop()) stopped = true;
			if (stopped) return;
			const index = nextIndex;
			if (index >= list.length) return;
			nextIndex += 1;
			const item = list[index];
			try {
				const result = await worker(item, index);
				completed += 1;
				if (onItemDone) onItemDone({ item, index, completed, total: list.length, result });
			} catch (error) {
				if (!fatalError) fatalError = error;
				stopped = true;
				return;
			}
		}
	}

	await Promise.all(Array.from({ length: limit }, () => runWorker()));
	return { completed, stopped, error: fatalError };
}

// How long a read with a saved copy behind it waits for WordPress to start answering.
export const OFFLINE_READ_TIMEOUT_MS = 12_000;

/*
 * What the saved copy keeps of GET /assignments: the Overview's own items, the
 * next public talk, the person's group's meetings for field service and group
 * visits, their own public witnessing shifts, and the congregation's special events (titles and dates; the answer
 * never carries their notes). Everything else in the answer stays in memory only, the shepherding
 * visits (who is visited, and with whom) and the person's notices among it.
 */
const OFFLINE_ASSIGNMENT_FIELDS = Object.freeze(["from", "to", "overview", "nextPublicTalk", "fieldServiceMeetings", "groupVisits", "specialEvents", "witnessingShifts"]);

/** The part of a GET /assignments answer that may be saved for offline viewing. */
export function offlineAssignmentsCopy(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) return response;
	const copy = {};
	for (const field of OFFLINE_ASSIGNMENT_FIELDS) {
		if (Object.prototype.hasOwnProperty.call(response, field)) copy[field] = response[field];
	}
	return copy;
}

/**
 * fetch() that gives up when WordPress has not started answering within
 * timeoutMs. On a weak signal, or Wi-Fi with no way out, a request can hang
 * for a minute before the system gives up; this lets the saved copy show
 * sooner. Only for reads: a change or a token refresh is never cut short here.
 */
export async function fetchWithTimeout(url, options = {}, timeoutMs = 0) {
	if (!(timeoutMs > 0) || options.signal || typeof AbortController !== "function") {
		return fetch(url, options);
	}
	const controller = new AbortController();
	const timer = setTimeout(() => controller.abort(), timeoutMs);
	try {
		return await fetch(url, { ...options, signal: controller.signal });
	} catch (error) {
		if (!controller.signal.aborted) throw error;
		throw Object.assign(new Error("WordPress did not answer in time. Check your connection and try again."), {
			code: "local_read_timeout",
		});
	} finally {
		clearTimeout(timer);
	}
}

/**
 * Whether an encrypted offline snapshot timestamp is still trustworthy:
 * saved within the last 30 days and not more than 1 day in the future.
 */
export function isOfflineSnapshotFresh(savedAtMs, nowMs = Date.now()) {
	if (typeof savedAtMs !== "number" || !Number.isFinite(savedAtMs) || savedAtMs <= 0) return false;
	if (typeof nowMs !== "number" || !Number.isFinite(nowMs)) return false;
	const age = nowMs - savedAtMs;
	if (age > OFFLINE_SNAPSHOT_MAX_AGE_MS) return false;
	if (age < 0 && Math.abs(age) > OFFLINE_SNAPSHOT_CLOCK_SKEW_MS) return false;
	return true;
}

/**
 * True only for transient connectivity/server errors where a saved offline
 * copy is safe to show. HTTP 4xx refusals (especially 401/403 revocation or
 * scope loss) and recovery errors MUST NEVER fall back to cached data.
 */
export function shouldFallbackToOffline(error) {
	if (!error) return false;
	const status = typeof error === "object" ? error.status : undefined;
	if (typeof status === "number") {
		if (status >= 400 && status < 500) return false;
		if (status === 0 || status >= 500) return true;
	}
	if (error instanceof TypeError) return true;
	if (typeof error === "object" && error.name === "AbortError") return true;
	if (typeof navigator !== "undefined" && navigator.onLine === false) return true;
	const message = error instanceof Error ? error.message : String(error || "");
	return /timed out|did not answer|network|offline|fetch|could not reach/i.test(message);
}

/** Format byte sizes concisely for Settings storage summaries. */
export function formatOfflineBytes(bytes) {
	if (typeof bytes !== "number" || !Number.isFinite(bytes) || bytes <= 0) return "0 B";
	if (bytes < 1024) return `${Math.round(bytes)} B`;
	const kb = bytes / 1024;
	if (kb < 1024) return `${kb < 10 ? kb.toFixed(1) : Math.round(kb)} KB`;
	const mb = kb / 1024;
	return `${mb.toFixed(1)} MB`;
}

/** Format a snapshot timestamp for the read-only Saved copy banner. */
export function formatSavedCopyTime(savedAtMs) {
	if (typeof savedAtMs !== "number" || !Number.isFinite(savedAtMs) || savedAtMs <= 0) return "";
	try {
		return new Intl.DateTimeFormat(undefined, {
			day: "numeric",
			month: "short",
			hour: "numeric",
			minute: "2-digit",
		}).format(new Date(savedAtMs));
	} catch {
		return new Date(savedAtMs).toISOString().slice(0, 16).replace("T", " ");
	}
}

/**
 * Parse and validate GET/PUT /web-push/subscription response payloads.
 */
export function validateWebPushStatus(payload) {
	if (!payload || typeof payload !== "object" || Array.isArray(payload)) {
		throw new Error("Notification settings response is invalid.");
	}
	const vapidPublicKey = typeof payload.vapidPublicKey === "string" ? payload.vapidPublicKey.trim() : "";
	if (!/^[A-Za-z0-9_-]{40,200}$/.test(vapidPublicKey)) {
		throw new Error("Notification server key is invalid.");
	}
	return Object.freeze({
		vapidPublicKey,
		subscribed: payload.subscribed === true,
		notifyMessages: payload.notifyMessages !== false,
		notifyAssignments: payload.notifyAssignments !== false,
		notifyInbox: payload.notifyInbox !== false,
		notifyReports: payload.notifyReports !== false,
		// False only when WordPress says the congregation has not switched report reminders on.
		reportRemindersAvailable: payload.reportRemindersAvailable !== false,
	});
}

/*
 * The "Turn on notifications" card (since plugin 0.1.226), the web app's
 * nearest thing to notifications being on from the start. iOS and iPadOS ask
 * whether an app may notify only when the person taps something, so the app
 * cannot turn them on by itself: whenever a connection has loaded and this
 * device is not subscribed, it offers them at the top of the first screen (or,
 * when they are blocked, says how to allow them). Under this key, on this
 * device only, is when the person last tapped Not now or turned notifications
 * off in Settings (milliseconds since 1970, as text): the card then rests for
 * NOTIFICATION_OFFER_PAUSE_MS. Disconnect, Reset and a new connection remove it.
 */
export const NOTIFICATION_OFFER_DISMISSED_KEY = "clm-app-notification-offer-dismissed";

/** How long Not now (or Turn off in Settings) keeps the card away: 7 days. */
export const NOTIFICATION_OFFER_PAUSE_MS = 7 * 24 * 60 * 60 * 1000;

// Anything earlier than 2020 under the key is not a time this app wrote ("1" was kept before).
const NOTIFICATION_OFFER_EARLIEST_MS = Date.UTC(2020, 0, 1);

/**
 * Whether the card is resting after Not now, from the value kept under
 * NOTIFICATION_OFFER_DISMISSED_KEY. `store` is what to keep instead, or null to leave it: any
 * value that is not a time, and a time ahead of this device's clock
 * (the clock was put back) all count as Not now tapped just now, so nobody is asked again at once
 * and nobody waits longer than the pause.
 *
 * @param {string | null | undefined} stored The kept value (null when there is none).
 * @param {number} [now] Milliseconds since 1970.
 * @returns {{ dismissed: boolean, store: string | null }}
 */
export function notificationOfferPause(stored, now = Date.now()) {
	if (stored === null || stored === undefined || stored === "") return { dismissed: false, store: null };
	const text = String(stored);
	const at = /^\d{1,16}$/.test(text) ? Number(text) : Number.NaN;
	if (!Number.isSafeInteger(at) || at < NOTIFICATION_OFFER_EARLIEST_MS || at > now) {
		return { dismissed: true, store: String(Math.trunc(now)) };
	}
	return { dismissed: now - at < NOTIFICATION_OFFER_PAUSE_MS, store: null };
}

/**
 * The first step once a connection has loaded: "none" (nothing to do: no Web Push here, not
 * opened from the Home Screen icon, or the person tapped Not now or turned them off less than
 * 7 days ago), "offer" (the device has not been asked: show the card, as only a tap may ask),
 * "blocked" (the device refuses them: show how to allow them in the Settings app) or "check"
 * (allowed already: ask whether this device is subscribed).
 *
 * @param {{ supported: boolean, standalone: boolean, permission: string, dismissed: boolean }} state
 * @returns {"none" | "offer" | "blocked" | "check"}
 */
export function notificationOfferStep({ supported, standalone, permission, dismissed }) {
	if (supported !== true || standalone !== true || dismissed === true) return "none";
	if (permission === "default") return "offer";
	if (permission === "granted") return "check";
	if (permission === "denied") return "blocked";
	return "none";
}

/**
 * After the "check": "none" when this device is subscribed already (or its service worker is not
 * ready, which Settings explains), "subscribe" when the connection was made in this page just now
 * (subscribed once without a card or a question, as notifications are allowed already), and
 * "offer" otherwise: a device that had them and lost them, or whose person turned them off before
 * the app remembered that, gets the card rather than being subscribed again unasked.
 *
 * @param {{ subscribed: boolean, workerReady?: boolean, freshConnection: boolean }} status
 * @returns {"none" | "offer" | "subscribe"}
 */
export function notificationOfferAfterStatus({ subscribed, workerReady, freshConnection }) {
	if (subscribed === true || workerReady === false) return "none";
	return freshConnection === true ? "subscribe" : "offer";
}

/** Every kind of notice on, as a new connection starts on Android. */
export const NOTIFICATION_OFFER_KINDS = Object.freeze({
	notifyMessages: true,
	notifyAssignments: true,
	notifyInbox: true,
	notifyReports: true,
});

/** What the card says when turning on did not work; Settings is where to try again. */
export function notificationOfferErrorText(error) {
	if (error?.code === "notifications_not_allowed") {
		return "Notifications were not allowed. You can turn them on later in Settings.";
	}
	const text = error instanceof Error && error.message ? error.message : "";
	return text || "Notifications could not be turned on. You can try again in Settings.";
}

/**
 * The "Turn on notifications" card. Turn on notifications asks the device from the tap
 * itself (iOS refuses the question otherwise) and subscribes with every kind on; Not now, or
 * Don't Allow on the device's question, rests the card for 7 days on this device
 * (webPush.dismissOffer). Either way the card goes (onDone), and the page message
 * says what happened and takes the focus, so it does not fall to the top of the page. The card
 * never takes the focus when it appears.
 *
 * @param {Document} doc The page.
 * @param {{ enable: Function, dismissOffer?: Function }} webPush The page's Notifications helpers.
 * @param {{ onMessage: (text: string, kind: string, focus: boolean) => void, onDone: () => void }} callbacks
 * @returns {HTMLElement}
 */
export function notificationOfferCard(doc, webPush, { onMessage, onDone }) {
	const { card, actions } = notificationCardShell(doc, "offer", "clm-notification-offer-title");
	card.append(
		overviewNode(
			doc,
			"p",
			"clm-help",
			"Get an alert on this device for new notices on the notice board, upcoming assignments and inbox updates. An alert can name your new assignment, or the title of a new notice."
		),
		actions
	);
	const turnOn = overviewNode(doc, "button", "clm-button clm-button--primary", "Turn on notifications");
	turnOn.type = "button";
	turnOn.dataset.clmNotificationOfferEnable = "1";
	const notNow = notificationNotNowButton(doc);
	actions.append(turnOn, notNow);

	let settled = false;
	const finish = (message, kind) => {
		onDone();
		onMessage(message, kind, true);
	};
	turnOn.addEventListener("click", () => {
		if (settled) return;
		settled = true;
		turnOn.disabled = true;
		notNow.disabled = true;
		let enabling;
		try {
			// Called straight from the tap, as iOS requires for its question.
			enabling = webPush.enable({ ...NOTIFICATION_OFFER_KINDS });
		} catch (error) {
			enabling = Promise.reject(error);
		}
		Promise.resolve(enabling).then(
			() => finish("Notifications are on for this device. You can choose which alerts you get in Settings.", "success"),
			(error) => {
				// Don't Allow on the device's question rests the card as Not now does.
				if (error?.code === "notifications_blocked" && typeof webPush.dismissOffer === "function") {
					webPush.dismissOffer();
				}
				finish(notificationOfferErrorText(error), "error");
			}
		);
	});
	notNow.addEventListener("click", () => {
		if (settled) return;
		settled = true;
		if (typeof webPush.dismissOffer === "function") webPush.dismissOffer();
		finish("You can turn on notifications later in Settings.", "info");
	});
	return card;
}

/** The steps the blocked card gives, in the Settings app of the iPhone or iPad. */
export const NOTIFICATION_BLOCKED_STEPS = Object.freeze([
	"Open the Settings app on this iPhone or iPad.",
	"Tap Notifications, then Cong. Assistant (or the name you gave this app on your Home Screen).",
	"Turn on Allow Notifications.",
	"Come back to this app and tap Turn on notifications.",
]);

/** The steps the blocked card gives on any other device: an installed browser app (a computer, or Android). */
export const NOTIFICATION_BLOCKED_BROWSER_STEPS = Object.freeze([
	"Open this browser’s settings for this site (Site settings, or Permissions).",
	"Set Notifications to Allow.",
	"Come back to this app and tap Turn on notifications.",
]);

/**
 * The card in the same place when this device blocks notifications for the app (iOS asks only
 * once, so only the Settings app can allow them again; a browser elsewhere keeps the answer in
 * its settings for the site). It says where to allow them: in the Settings app on an iPhone or
 * iPad (webPush.isAppleDevice), in the browser's site settings anywhere else. It has no button
 * that asks the device, only Not now, which rests the card as the other one's does. Once they
 * are allowed and the person comes back, the page shows the "Turn on notifications" card.
 *
 * @param {Document} doc The page.
 * @param {{ dismissOffer?: Function, isAppleDevice?: Function }} webPush The page's Notifications helpers.
 * @param {{ onMessage: (text: string, kind: string, focus: boolean) => void, onDone: () => void }} callbacks
 * @returns {HTMLElement}
 */
export function notificationBlockedCard(doc, webPush, { onMessage, onDone }) {
	const { card, actions } = notificationCardShell(doc, "blocked", "clm-notification-blocked-title");
	// A page from before isAppleDevice was only ever an iPhone or iPad's.
	const apple = typeof webPush.isAppleDevice !== "function" || webPush.isAppleDevice() === true;
	const steps = overviewNode(doc, "ol", "clm-notification-steps");
	for (const step of apple ? NOTIFICATION_BLOCKED_STEPS : NOTIFICATION_BLOCKED_BROWSER_STEPS) {
		steps.append(overviewNode(doc, "li", "", step));
	}
	card.append(
		overviewNode(
			doc,
			"p",
			"clm-help",
			"Notifications are blocked for this app, so it cannot alert you to new notices on the notice board, upcoming assignments or inbox updates. To allow them:"
		),
		steps,
		actions
	);
	const notNow = notificationNotNowButton(doc);
	actions.append(notNow);
	let settled = false;
	notNow.addEventListener("click", () => {
		if (settled) return;
		settled = true;
		if (typeof webPush.dismissOffer === "function") webPush.dismissOffer();
		onDone();
		onMessage(apple
			? "You can allow notifications later in the Settings app on this device."
			: "You can allow notifications later in this browser’s settings for this site.", "info", true);
	});
	return card;
}

function notificationCardShell(doc, kind, headingId) {
	const card = overviewNode(doc, "section", "clm-settings-card clm-notification-offer");
	card.setAttribute("aria-labelledby", headingId);
	card.dataset.clmNotificationOffer = "1";
	card.dataset.clmNotificationOfferKind = kind;
	const heading = overviewNode(doc, "h2", "clm-section-title", "Notifications");
	heading.id = headingId;
	card.append(heading);
	return { card, actions: overviewNode(doc, "div", "clm-storage-actions") };
}

function notificationNotNowButton(doc) {
	const notNow = overviewNode(doc, "button", "clm-button", "Not now");
	notNow.type = "button";
	notNow.dataset.clmNotificationOfferLater = "1";
	return notNow;
}

const INBOX_ITEM_LIMIT = 200;
const INBOX_KINDS = new Set([
	"report_submitted",
	"report_reminder_nudge",
	"assignment_assigned",
	"assignment_removed",
	"assignment_moved",
	// Applications for auxiliary pioneer service (since plugin 0.1.240).
	"auxiliary_pioneer_application",
	"auxiliary_pioneer_approved",
	"auxiliary_pioneer_declined",
	// Personal territory card reminders (since plugin 0.1.290).
	"territory_due_soon",
	"territory_overdue",
	"territory_holder_left",
	// A request waiting for an answer, for the people who can answer it (since plugin 0.1.297).
	"publisher_request",
	"territory_request",
	// Public witnessing shifts someone else booked, moved or ended, and a place free at
	// short notice for the overseers (since plugin 0.1.308).
	"public_witnessing_assigned",
	"public_witnessing_changed",
	"public_witnessing_cancelled",
	"public_witnessing_late_cancel",
	// A notice an elder wrote, for who approves it, and the answer to it (since plugin 0.1.322).
	"notice_proposal",
	"notice_approved",
	"notice_declined",
	// Maintenance task card assignments, completions, helper requests, and monthly due nudges (since plugin 0.1.333).
	"maintenance_assigned",
	"maintenance_completed",
	"maintenance_helper_request",
	"maintenance_due",
	// A month that is not published yet, for who plans that schedule (since plugin 0.1.329).
	"schedule_draft",
	// The elders ask families to look at their emergency information (since plugin 0.1.336).
	"emergency_info_request",
]);
const INBOX_CATEGORIES = new Set([
	"field_service_report",
	"midweek_part",
	"support_duty",
	"field_service_meeting",
	"public_talk",
	"away_talk",
	"auxiliary_pioneer",
	"territory",
	"public_witnessing",
	"notice_board",
	"emergency",
	"maintenance",
]);
const INBOX_TARGET_TABS = new Set(["assignments", "field_service"]);
// A kind or category WordPress adds later is a plain "Update", never a hidden item
// the unread badge still counts.
const INBOX_CODE_PATTERN = /^[a-z_]{1,32}$/;
const INBOX_ASSIGNMENT_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
const INBOX_UNKNOWN = "update";

function inboxTimestamp(value, field, allowNull = false) {
	if (allowNull && (value === null || value === undefined)) return null;
	if (typeof value !== "string" || (!RFC3339_PATTERN.test(value) && !CREDENTIAL_TIME_PATTERN.test(value))) {
		throw new Error(`Invalid inbox ${field}.`);
	}
	return value;
}

function inboxSingleLine(value, field, maximum) {
	if (typeof value !== "string") throw new Error(`Invalid inbox ${field}.`);
	const cleaned = withoutInvisibleMarks(value).trim();
	if (cleaned === "" || Array.from(cleaned).length > maximum || CONTROL_PATTERN.test(cleaned)) {
		throw new Error(`Invalid inbox ${field}.`);
	}
	return cleaned;
}

export function inboxCategoryLabel(category) {
	switch (category) {
		case "field_service_report":
			return "Field service report";
		case "midweek_part":
			return "Midweek meeting";
		case "support_duty":
			return "Support duty";
		case "field_service_meeting":
			return "Field service meeting";
		case "public_talk":
			return "Public talk";
		case "away_talk":
			return "Talk away";
		case "auxiliary_pioneer":
			return "Auxiliary pioneer";
		case "territory":
			return "Territory";
		case "public_witnessing":
			return "Public witnessing";
		case "notice_board":
			return "Notice board";
		case "emergency":
			return "Emergency";
		case "maintenance":
			return "Maintenance";
		default:
			return "Update";
	}
}

export function formatInboxBadge(unreadCount) {
	if (!Number.isSafeInteger(unreadCount) || unreadCount <= 0) return "";
	if (unreadCount > 99) return "99+";
	return String(unreadCount);
}

/**
 * The Inbox button's name for VoiceOver, with the unread count its badge
 * shows ("Inbox, 3 unread updates"); the badge itself is hidden from it.
 */
export function inboxButtonLabel(unreadCount) {
	if (!Number.isSafeInteger(unreadCount) || unreadCount <= 0) return "Inbox";
	return unreadCount === 1 ? "Inbox, 1 unread update" : `Inbox, ${unreadCount} unread updates`;
}

/**
 * Parse GET /inbox and POST /inbox/.../read responses.
 * Kept strictly in memory (never written to offline storage).
 */
export function parseInbox(payload) {
	if (!payload || typeof payload !== "object" || Array.isArray(payload)) {
		throw new Error("The inbox response is invalid.");
	}
	if (!Array.isArray(payload.items) || payload.items.length > INBOX_ITEM_LIMIT) {
		throw new Error("The inbox response is invalid.");
	}
	if (!Number.isSafeInteger(payload.unreadCount) || payload.unreadCount < 0) {
		throw new Error("The inbox unread count is invalid.");
	}
	if (typeof payload.version !== "string" || !/^[0-9a-f]{16,128}$/.test(payload.version)) {
		throw new Error("The inbox version is invalid.");
	}
	const versionToken = payload.versionToken === null || payload.versionToken === undefined
		? null
		: typeof payload.versionToken === "string" && HEX_REVISION_PATTERN.test(payload.versionToken)
			? payload.versionToken
			: (() => {
				throw new Error("The inbox version token is invalid.");
			})();
	const seen = new Set();
	const items = [];
	for (const raw of payload.items) {
		// One item this app cannot read (too long, a broken date, a repeated
		// ID) is left out; the rest of the inbox still shows.
		try {
			items.push(parseInboxItem(raw, seen));
		} catch {
			// Skipped.
		}
	}
	return Object.freeze({
		items: Object.freeze(items),
		unreadCount: payload.unreadCount,
		version: payload.version,
		versionToken,
	});
}

/** One inbox notification; throws when this app cannot read it or its ID was already used. */
function parseInboxItem(raw, seen) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid inbox notification.");
	}
	if (typeof raw.id !== "string" || !ID_PATTERN.test(raw.id) || seen.has(raw.id)) {
		throw new Error("Invalid inbox notification ID.");
	}
	if (typeof raw.kind !== "string" || !INBOX_CODE_PATTERN.test(raw.kind)) {
		throw new Error("Invalid inbox notification kind.");
	}
	if (typeof raw.category !== "string" || !INBOX_CODE_PATTERN.test(raw.category)) {
		throw new Error("Invalid inbox notification category.");
	}
	const occurrenceDate = raw.occurrenceDate === null || raw.occurrenceDate === undefined
		? null
		: typeof raw.occurrenceDate === "string" && DATE_PATTERN.test(raw.occurrenceDate)
			? raw.occurrenceDate
			: (() => {
				throw new Error("Invalid inbox occurrence date.");
			})();
	const previousDate = raw.previousDate === null || raw.previousDate === undefined
		? null
		: typeof raw.previousDate === "string" && DATE_PATTERN.test(raw.previousDate)
			? raw.previousDate
			: (() => {
				throw new Error("Invalid inbox previous date.");
			})();
	const month = raw.month === null || raw.month === undefined
		? null
		: Number.isSafeInteger(raw.month) && raw.month >= 1 && raw.month <= 12
			? raw.month
			: (() => {
				throw new Error("Invalid inbox month.");
			})();
	const year = raw.year === null || raw.year === undefined
		? null
		: Number.isSafeInteger(raw.year) && raw.year >= 2000 && raw.year <= 2100
			? raw.year
			: (() => {
				throw new Error("Invalid inbox year.");
			})();
	// The task card it is about; one this app cannot read only means that the list opens instead.
	const assignmentId = typeof raw.assignmentId === "string" && INBOX_ASSIGNMENT_PATTERN.test(raw.assignmentId) ? raw.assignmentId : null;
	const item = Object.freeze({
		id: raw.id,
		kind: INBOX_KINDS.has(raw.kind) ? raw.kind : INBOX_UNKNOWN,
		category: INBOX_CATEGORIES.has(raw.category) ? raw.category : INBOX_UNKNOWN,
		title: inboxSingleLine(raw.title, "title", 120),
		body: inboxSingleLine(raw.body, "body", 500),
		targetTab: INBOX_TARGET_TABS.has(raw.targetTab) ? raw.targetTab : "assignments",
		occurrenceDate,
		previousDate,
		month,
		year,
		...(assignmentId === null ? {} : { assignmentId }),
		createdAt: inboxTimestamp(raw.createdAt, "createdAt", false),
		readAt: inboxTimestamp(raw.readAt, "readAt", true),
	});
	// Only a readable item claims its ID, so a later copy of a skipped one can still show.
	seen.add(raw.id);
	return item;
}

const AWAY_DAYS = new Set(["both", "midweek", "weekend"]);
const NOTICE_STATUSES = new Set(["sent", "seen"]);
const NOTICE_KINDS = new Set(["midweek", "support", "service", "public_talk", "field_service"]);
const NOTICE_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;
const NOTICE_TARGET_PATTERN = /^[A-Za-z0-9:_-]{1,128}$/;
const REVISION_ACTION_PATTERN = /^[a-z][a-z0-9_]{0,63}$/;
const MAX_NOTICES = 500;
const MAX_AWAY_PERIODS = 200;
// The longest names WordPress sends, as Android's JsonCodec takes them: a publisher's "first
// last" (100 characters each) and a WordPress account's display name (wp_users.display_name
// holds 250). A list that holds one is never refused for it.
const PERSON_NAME_LIMIT = 201;
const ACCOUNT_NAME_LIMIT = 250;

function validNoticeTarget(value) {
	return typeof value === "string" && NOTICE_TARGET_PATTERN.test(value);
}

function validNoticeId(value) {
	return typeof value === "string" && NOTICE_ID_PATTERN.test(value);
}

function boundedCleanSingleLine(value, field, maximum, allowEmpty = false) {
	if (typeof value !== "string") throw new Error(`Invalid ${field}.`);
	const cleaned = withoutInvisibleMarks(value).trim();
	if ((!allowEmpty && cleaned === "") || Array.from(cleaned).length > maximum || CONTROL_PATTERN.test(cleaned)) {
		throw new Error(`Invalid ${field}.`);
	}
	return cleaned;
}

function parseOwnNoticeItem(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	if (!validNoticeId(raw.id) || !validNoticeTarget(raw.target)) return null;
	if (typeof raw.date !== "string" || !isValidIsoDate(raw.date)) return null;
	if (typeof raw.status !== "string" || !NOTICE_STATUSES.has(raw.status)) return null;
	let sentAt = "";
	if (typeof raw.sentAt === "string" && (RFC3339_PATTERN.test(raw.sentAt) || CREDENTIAL_TIME_PATTERN.test(raw.sentAt))) {
		sentAt = raw.sentAt;
	}
	const withdrawUntil = typeof raw.withdrawUntil === "string" && isValidIsoDate(raw.withdrawUntil)
		? raw.withdrawUntil
		: (raw.status === "sent" ? shiftIsoDate(raw.date, -7) : null);
	return Object.freeze({
		id: raw.id,
		target: raw.target,
		date: raw.date,
		status: raw.status,
		seen: raw.status === "seen",
		sentAt,
		withdrawUntil,
	});
}

/** Own notices after POST /assignment-notices or POST /assignment-notices/{id}/withdraw. */
export function parseOwnNotices(response) {
	if (!response || typeof response !== "object" || Array.isArray(response) || !Array.isArray(response.notices)) {
		throw new Error("Invalid assignment notices response.");
	}
	if (response.notices.length > MAX_NOTICES) throw new Error("Too many assignment notices.");
	return Object.freeze(response.notices.map(parseOwnNoticeItem).filter(Boolean));
}

/** Optional self-service capabilities on GET /assignments (null when absent or unreadable). */
export function parseAssignmentSelfService(response) {
	const raw = response && typeof response === "object" && !Array.isArray(response) ? response.selfService : null;
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	const reasonMaxLength = raw.reasonMaxLength;
	if (!Number.isSafeInteger(reasonMaxLength) || reasonMaxLength < 1 || reasonMaxLength > 1000) {
		return null;
	}
	const today = typeof raw.today === "string" && isValidIsoDate(raw.today)
		? raw.today
		: (typeof response.overview?.today === "string" && isValidIsoDate(response.overview.today) ? response.overview.today : null);
	const targetsRaw = raw.noticeTargets && typeof raw.noticeTargets === "object" && !Array.isArray(raw.noticeTargets)
		? raw.noticeTargets
		: {};
	const entries = Object.entries(targetsRaw);
	if (entries.length > 1000) return null;
	const noticeTargets = {};
	for (const [target, info] of entries) {
		if (!validNoticeTarget(target) || !info || typeof info !== "object" || Array.isArray(info)) continue;
		if (typeof info.until !== "string" || !isValidIsoDate(info.until)) continue;
		noticeTargets[target] = Object.freeze({ until: info.until });
	}
	const rawNotices = Array.isArray(raw.notices) ? raw.notices.slice(0, MAX_NOTICES) : [];
	const notices = rawNotices.map(parseOwnNoticeItem).filter(Boolean);
	return Object.freeze({
		today,
		awayDates: raw.awayDates === true,
		noticeMinDays: Number.isSafeInteger(raw.noticeMinDays) && raw.noticeMinDays >= 1 && raw.noticeMinDays <= 60 ? raw.noticeMinDays : 3,
		reasonMaxLength,
		noticeTargets: Object.freeze(noticeTargets),
		notices: Object.freeze(notices),
	});
}

/** Away periods for GET /away-dates, POST /away-dates, and POST /away-dates/remove. */
export function parseAwayDates(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("Invalid away dates response.");
	}
	if (!Array.isArray(response.periods) || response.periods.length > MAX_AWAY_PERIODS) {
		throw new Error("Invalid away periods.");
	}
	if (typeof response.today !== "string" || !isValidIsoDate(response.today)) {
		throw new Error("Invalid away dates date.");
	}
	if (typeof response.latestStart !== "string" || !isValidIsoDate(response.latestStart)) {
		throw new Error("Invalid latest away start.");
	}
	if (!Number.isSafeInteger(response.maxLengthDays) || response.maxLengthDays < 1 || response.maxLengthDays > 3660) {
		throw new Error("Invalid away period length.");
	}
	if (!Number.isSafeInteger(response.noteMaxLength) || response.noteMaxLength < 0 || response.noteMaxLength > 500) {
		throw new Error("Invalid away note length.");
	}
	if (typeof response.canAdd !== "boolean") {
		throw new Error("Invalid away dates capability.");
	}
	const periods = response.periods.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid away period.");
		}
		if (typeof raw.start !== "string" || !isValidIsoDate(raw.start)
			|| typeof raw.end !== "string" || !isValidIsoDate(raw.end)
			|| raw.start > raw.end) {
			throw new Error("Invalid away period dates.");
		}
		if (typeof raw.days !== "string" || !AWAY_DAYS.has(raw.days)) {
			throw new Error("Invalid away period meetings.");
		}
		if (typeof raw.addedInApp !== "boolean") {
			throw new Error("Invalid away period ownership.");
		}
		let key = null;
		if (raw.addedInApp) {
			if (typeof raw.key !== "string" || !HEX_REVISION_PATTERN.test(raw.key)) {
				throw new Error("Invalid away period key.");
			}
			key = raw.key;
		}
		const note = raw.note === null || raw.note === undefined
			? ""
			: boundedCleanSingleLine(raw.note, "away note", 500, true);
		return Object.freeze({
			key,
			start: raw.start,
			end: raw.end,
			days: raw.days,
			note,
			addedInApp: raw.addedInApp,
		});
	});
	// The dates are saved when this answer comes: a part that cannot be read is left out, or shown
	// without its button, and never makes the save look failed.
	const clashes = (Array.isArray(response.clashes) ? response.clashes.slice(0, 1000) : []).flatMap((raw) => {
		const label = typeof raw?.label === "string"
			? Array.from(withoutInvisibleMarks(raw.label).replace(/\s+/gu, " ").trim()).slice(0, 500).join("")
			: "";
		if (label === "" || typeof raw.date !== "string" || !isValidIsoDate(raw.date)) return [];
		const noticeTarget = typeof raw.noticeTarget === "string" && validNoticeTarget(raw.noticeTarget) ? raw.noticeTarget : null;
		const isHospitalityHost = raw.isHospitalityHost === true;
		const alreadyNotified = raw.alreadyNotified === true;
		const canNotify = raw.canNotify === true && !isHospitalityHost && !alreadyNotified && noticeTarget !== null;
		return [Object.freeze({
			date: raw.date,
			label,
			noticeTarget,
			canNotify,
			alreadyNotified,
			isHospitalityHost,
		})];
	});
	return Object.freeze({
		today: response.today,
		periods: Object.freeze(periods),
		canAdd: response.canAdd,
		maxLengthDays: response.maxLengthDays,
		latestStart: response.latestStart,
		noteMaxLength: response.noteMaxLength,
		clashes: Object.freeze(clashes),
	});
}

function parseOnePublisherNotice(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid publisher notice.");
	}
	if (typeof raw.kind !== "string" || !NOTICE_KINDS.has(raw.kind)) {
		throw new Error("Unknown notice kind.");
	}
	if (!validNoticeId(raw.id) || !validNoticeTarget(raw.target)) {
		throw new Error("Invalid publisher notice identifier.");
	}
	if (typeof raw.date !== "string" || !isValidIsoDate(raw.date)) {
		throw new Error("Invalid publisher notice date.");
	}
	const participantId = typeof raw.participantId === "string" && DEVICE_ID_PATTERN.test(raw.participantId)
		? raw.participantId
		: (() => {
			throw new Error("Invalid publisher notice participant.");
		})();
	const participantName = raw.participantName === null || raw.participantName === undefined
		? "Unnamed publisher"
		: (boundedCleanSingleLine(raw.participantName, "participant name", PERSON_NAME_LIMIT, true) || "Unnamed publisher");
	const part = raw.part === null || raw.part === undefined
		? ""
		: boundedCleanSingleLine(raw.part, "notice part", 200, true);
	const role = raw.role === null || raw.role === undefined
		? ""
		: boundedCleanSingleLine(raw.role, "notice role", 200, true);
	const reason = raw.reason === null || raw.reason === undefined
		? ""
		: boundedCleanSingleLine(raw.reason, "notice reason", 500, true);
	return Object.freeze({
		id: raw.id,
		kind: raw.kind,
		target: raw.target,
		date: raw.date,
		participantId,
		participantName,
		part,
		role,
		reason,
		sentAt: inboxTimestamp(raw.sentAt, "notice sent time", false),
	});
}

/** Open "can't do this part" notices from GET /schedule or POST /assignment-notices/{id}/handled. */
export function parsePublisherNotices(rawList) {
	if (!Array.isArray(rawList) || rawList.length > MAX_NOTICES) {
		throw new Error("Invalid publisher notices list.");
	}
	const out = [];
	for (const item of rawList) {
		try {
			out.push(parseOnePublisherNotice(item));
		} catch {
			// Notices of a kind this client doesn't know are left out on their own.
		}
	}
	return Object.freeze(out);
}

function parseHandledNotice(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid handled notice.");
	}
	if (typeof raw.kind !== "string" || !NOTICE_KINDS.has(raw.kind)) {
		throw new Error("Unknown handled notice kind.");
	}
	if (!validNoticeId(raw.id) || !validNoticeTarget(raw.target)) {
		throw new Error("Invalid handled notice identifier.");
	}
	if (typeof raw.date !== "string" || !isValidIsoDate(raw.date)) {
		throw new Error("Invalid handled notice date.");
	}
	const participantName = raw.participantName === null || raw.participantName === undefined
		? "Unnamed publisher"
		: (boundedCleanSingleLine(raw.participantName, "participant name", PERSON_NAME_LIMIT, true) || "Unnamed publisher");
	const part = raw.part === null || raw.part === undefined
		? ""
		: boundedCleanSingleLine(raw.part, "handled notice part", 200, true);
	const role = raw.role === null || raw.role === undefined
		? ""
		: boundedCleanSingleLine(raw.role, "handled notice role", 200, true);
	const handledByName = raw.handledByName === null || raw.handledByName === undefined
		? null
		: (boundedCleanSingleLine(raw.handledByName, "handled by name", ACCOUNT_NAME_LIMIT, true) || null);
	return Object.freeze({
		id: raw.id,
		kind: raw.kind,
		target: raw.target,
		date: raw.date,
		participantName,
		part,
		role,
		sentAt: inboxTimestamp(raw.sentAt, "handled notice sent time", true),
		handledAt: inboxTimestamp(raw.handledAt, "handled time", false),
		handledByName,
	});
}

/** Full administrator Requests feed (GET /assignment-notices). */
export function parsePublisherRequests(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("Invalid requests response.");
	}
	if (response.contractVersion !== 1) {
		throw new Error("Unsupported requests contract.");
	}
	if (!Array.isArray(response.kinds) || response.kinds.length > 20) {
		throw new Error("Invalid request kinds.");
	}
	const kinds = [...new Set(response.kinds.filter((kind) => typeof kind === "string" && NOTICE_KINDS.has(kind)))];
	if (!Number.isSafeInteger(response.handledDays) || response.handledDays < 1 || response.handledDays > 90) {
		throw new Error("Invalid handled days.");
	}
	const open = parsePublisherNotices(response.publisherNotices ?? []);
	const openIds = new Set(open.map((item) => item.id));
	if (openIds.size !== open.length) {
		throw new Error("Duplicate publisher notice.");
	}
	const handledRaw = Array.isArray(response.handledNotices) ? response.handledNotices : [];
	if (handledRaw.length > 50) throw new Error("Too many handled notices.");
	const handled = [];
	const handledIds = new Set();
	for (const raw of handledRaw) {
		let parsed;
		try {
			parsed = parseHandledNotice(raw);
		} catch {
			// One this page cannot read is left out on its own, as Android leaves it out.
			continue;
		}
		if (handledIds.has(parsed.id)) throw new Error("Duplicate handled notice.");
		handledIds.add(parsed.id);
		handled.push(parsed);
	}
	return Object.freeze({
		kinds: Object.freeze(kinds),
		handledDays: response.handledDays,
		open,
		handled: Object.freeze(handled),
	});
}

/* Applications for auxiliary pioneer service, as the Coordinator, the Secretary or the
 * Service Overseer answers them under Requests (since plugin 0.1.240; contract:
 * contracts/fixtures/mobile-auxiliary-pioneer-v1.json). */

const AUXILIARY_APPLICATION_LIMIT = 500;
const AUXILIARY_RECENT_LIMIT = 50;
const AUXILIARY_DECIDED_STATUSES = new Set(["approved", "declined"]);

/** One application waiting for an answer, or (decided) one answered lately. */
function parseAuxiliaryApplication(raw, decided) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid auxiliary pioneer application.");
	}
	if (typeof raw.id !== "string" || !NOTICE_ID_PATTERN.test(raw.id)) {
		throw new Error("Invalid auxiliary pioneer application ID.");
	}
	if (typeof raw.participantId !== "string" || !ID_PATTERN.test(raw.participantId)) {
		throw new Error("Invalid auxiliary pioneer applicant.");
	}
	if (
		!Number.isSafeInteger(raw.year) || raw.year < 2000 || raw.year > 2100 ||
		!Number.isSafeInteger(raw.month) || raw.month < 1 || raw.month > 12 ||
		typeof raw.continuous !== "boolean"
	) {
		throw new Error("Invalid auxiliary pioneer application.");
	}
	const application = {
		id: raw.id,
		participantId: raw.participantId,
		displayName: boundedCleanSingleLine(raw.displayName, "applicant name", PERSON_NAME_LIMIT),
		groupName: boundedCleanSingleLine(raw.groupName ?? "", "applicant group", 200, true),
		year: raw.year,
		month: raw.month,
		continuous: raw.continuous,
		createdAt: inboxTimestamp(raw.createdAt, "application time"),
	};
	// The applicant is the publisher linked to the account reading the list: another approver
	// answers it (only WordPress says so, and only for one still waiting).
	if (!decided) return Object.freeze(raw.own === true ? { ...application, own: true } : application);
	if (typeof raw.status !== "string" || !AUXILIARY_DECIDED_STATUSES.has(raw.status)) {
		throw new Error("Invalid auxiliary pioneer answer.");
	}
	return Object.freeze({
		...application,
		status: raw.status,
		resolvedAt: inboxTimestamp(raw.resolvedAt, "answer time"),
		resolvedByName: cleanOptionalSingleLine(raw.resolvedByName, "answering account", ACCOUNT_NAME_LIMIT),
	});
}

/**
 * GET /auxiliary-pioneer/applications, and the answers to Approve and Not approved (the lists
 * after the change, plus `application` and, for one that asked to serve continuously, either
 * `continuousSet` or `continuousPending`). An application this page cannot read is left out
 * on its own.
 *
 * @returns {{recentDays: number, open: object[], recent: object[], application: object|null, continuousSet: boolean|null, continuousPending: boolean}}
 */
export function parseAuxiliaryPioneerApplications(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("Invalid auxiliary pioneer applications response.");
	}
	if (response.contractVersion !== 1) {
		throw new Error("Unsupported auxiliary pioneer applications contract.");
	}
	if (!Number.isSafeInteger(response.recentDays) || response.recentDays < 1 || response.recentDays > 366) {
		throw new Error("Invalid auxiliary pioneer answer days.");
	}
	if (
		!Array.isArray(response.open) || response.open.length > AUXILIARY_APPLICATION_LIMIT ||
		!Array.isArray(response.recent) || response.recent.length > AUXILIARY_RECENT_LIMIT
	) {
		throw new Error("Invalid auxiliary pioneer applications list.");
	}
	const seen = new Set();
	const list = (rows, decided) => {
		const parsed = [];
		for (const raw of rows) {
			let application;
			try {
				application = parseAuxiliaryApplication(raw, decided);
			} catch {
				continue;
			}
			if (seen.has(application.id)) throw new Error("Duplicate auxiliary pioneer application.");
			seen.add(application.id);
			parsed.push(application);
		}
		return Object.freeze(parsed);
	};
	const open = list(response.open, false);
	const recent = list(response.recent, true);
	let application = null;
	if (response.application !== undefined && response.application !== null) {
		try {
			application = parseAuxiliaryApplication(response.application, true);
		} catch {
			application = null;
		}
	}
	return Object.freeze({
		recentDays: response.recentDays,
		open,
		recent,
		application,
		// Only an approval of an application that asked to serve continuously says one of these:
		// ticked now (or not, when the record does not allow it), or to be ticked when the month
		// applied for starts.
		continuousSet: typeof response.continuousSet === "boolean" ? response.continuousSet : null,
		continuousPending: response.continuousPending === true,
	});
}

/** "Approved" or "Not approved", the words both apps and WordPress use for an answer. */
export function auxiliaryPioneerAnswerLabel(status) {
	if (status === "approved") return "Approved";
	if (status === "declined") return "Not approved";
	return "";
}

/** What a notice is about, by its kind. Its target tells a prayer of a livestream from a part in a public talk. */
export function publisherNoticeKindLabel(kind, target = "") {
	switch (kind) {
		case "midweek":
			return "Midweek meeting";
		case "support":
			return "Support team";
		case "service":
			return "Service schedule";
		case "field_service":
			return "Field service meeting";
		case "public_talk":
			return /^talk:.+:(?:opening|closing)_prayer$/.test(String(target)) ? "Branch programme" : "Public talk";
		default:
			return "Schedule";
	}
}

/** Parse schedule revision history (GET /weeks/{id}/revisions, service-schedule/revisions, support-roster/revisions). */
export function parseScheduleRevisionHistory(response) {
	if (!response || typeof response !== "object" || Array.isArray(response)) {
		throw new Error("Invalid schedule history response.");
	}
	if (typeof response.stateToken !== "string" || !HEX_REVISION_PATTERN.test(response.stateToken)) {
		throw new Error("Missing schedule history state.");
	}
	if (!Array.isArray(response.revisions) || response.revisions.length > 50) {
		throw new Error("Invalid schedule revision list.");
	}
	const revisions = response.revisions.map((raw) => {
		if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
			throw new Error("Invalid schedule revision.");
		}
		if (typeof raw.id !== "string" || !DEVICE_ID_PATTERN.test(raw.id)) {
			throw new Error("Invalid schedule revision ID.");
		}
		if (typeof raw.action !== "string" || !REVISION_ACTION_PATTERN.test(raw.action)) {
			throw new Error("Invalid schedule revision action.");
		}
		const actorName = boundedCleanSingleLine(raw.actorName, "schedule version author", ACCOUNT_NAME_LIMIT);
		const createdAt = inboxTimestamp(raw.createdAt, "schedule version time", false);
		if (!Number.isSafeInteger(raw.assignmentCount) || raw.assignmentCount < 0) {
			throw new Error("Invalid schedule version assignment count.");
		}
		if (typeof raw.restorable !== "boolean") {
			throw new Error("Invalid schedule version state.");
		}
		return Object.freeze({
			id: raw.id,
			action: raw.action,
			actorName,
			createdAt,
			assignmentCount: raw.assignmentCount,
			restorable: raw.restorable,
		});
	});
	return Object.freeze({
		stateToken: response.stateToken,
		revisions: Object.freeze(revisions),
		readOnly: response.readOnly === true || response.archived === true,
	});
}

/**
 * Parse a swap or restore response into an undo receipt, or null when missing/unreadable
 * (an older plugin or a no-op write simply offers no Undo banner).
 */
export function parseScheduleUndoReceipt(response, kind, weekId = null, isRestore = false) {
	try {
		if (!response || typeof response !== "object" || Array.isArray(response)) return null;
		let source = response;
		let resolvedWeekId = weekId;
		if (!isRestore) {
			if (kind === "meeting_week") {
				if (!response.undo || typeof response.undo !== "object") return null;
				source = response.undo;
				resolvedWeekId = source.weekId;
			} else if (kind === "support_month") {
				if (!response.assignment || typeof response.assignment !== "object") return null;
				source = response.assignment;
			}
		}
		const rev = isRestore ? source.checkpointRevisionId : source.revisionId;
		const token = source.stateToken;
		if (typeof rev !== "string" || !DEVICE_ID_PATTERN.test(rev)) return null;
		if (typeof token !== "string" || !HEX_REVISION_PATTERN.test(token)) return null;
		if (kind === "meeting_week" && (typeof resolvedWeekId !== "string" || !DEVICE_ID_PATTERN.test(resolvedWeekId))) {
			return null;
		}
		return Object.freeze({
			kind,
			weekId: kind === "meeting_week" ? resolvedWeekId : null,
			revisionId: rev,
			stateToken: token,
		});
	} catch {
		return null;
	}
}

/** History targets available for the selected week, mirrored from Android ScheduleHistory.kt. */
export function scheduleHistoryTargets(schedule, selectedWeekStart, scopes) {
	if (!schedule || !selectedWeekStart || !Array.isArray(scopes)) return [];
	const scopeSet = new Set(scopes);
	const start = scheduleWeekStart(selectedWeekStart);
	const weekEnd = shiftIsoDate(start, 6);
	const targets = [];
	if (scopeSet.has("schedule:swap")) {
		const weeks = Array.isArray(schedule.weeks) ? schedule.weeks : [];
		const meetingWeeks = weeks.filter(
			(week) => week && isValidIsoDate(week.meetingDate) && week.meetingDate >= start && week.meetingDate <= weekEnd
		);
		for (const week of meetingWeeks) {
			const [year, month, day] = start.split("-").map(Number);
			const monthShort = SCHEDULE_MONTHS[month - 1]?.slice(0, 3) || String(month);
			void year;
			targets.push(Object.freeze({
				kind: "meeting_week",
				title: `${schedule.midweekMeetingLabel || schedule.terminology?.midweekMeetingLabel || "Midweek meeting"} · week of ${day} ${monthShort}`,
				weekId: week.id,
				month: null,
				year: null,
			}));
		}
	}
	const spanMonths = [];
	for (const iso of [start, weekEnd]) {
		const [y, m] = iso.split("-").map(Number);
		if (!spanMonths.some((entry) => entry.year === y && entry.month === m)) {
			spanMonths.push({ year: y, month: m, label: `${SCHEDULE_MONTHS[m - 1]} ${y}` });
		}
	}
	for (const [scope, kind, label] of [
		["support-roster:swap", "support_month", "Support team"],
		["service-schedule:swap", "service_month", "Service schedule"],
	]) {
		if (!scopeSet.has(scope)) continue;
		for (const period of spanMonths) {
			targets.push(Object.freeze({
				kind,
				title: `${label} · ${period.label}`,
				weekId: null,
				month: period.month,
				year: period.year,
			}));
		}
	}
	return Object.freeze(targets);
}

export function scheduleRevisionLabel(kind, action) {
	if (kind === "meeting_week") {
		return {
			before_assign: "Before a person was assigned",
			before_reassign: "Before an assignment was changed",
			before_clear: "Before an assignment was cleared",
			before_auto_fill: "Before auto-fill",
			before_reset: "Before assignments were cleared",
			before_restore: "Before an earlier version was restored",
		}[action] || "Saved version";
	}
	if (kind === "service_month") {
		return {
			before_assign: "Before a service assignment was added",
			before_create: "Before a service assignment was added",
			before_reassign: "Before a service assignment was changed",
			before_update: "Before a service assignment was changed",
			before_assignment_change: "Before a service assignment was changed",
			before_clear: "Before a service assignment was cleared",
			before_restore: "Before an earlier version was restored",
		}[action] || "Saved service-schedule version";
	}
	if (kind === "support_month") {
		return {
			before_assign: "Before an assignment was added",
			before_reassign: "Before an assignment was changed",
			before_assignment_change: "Before an assignment was changed",
			before_clear: "Before an assignment was cleared",
			before_auto_fill: "Before auto-fill",
			before_reset_auto_fill: "Before Auto-fill was reset",
			before_restore: "Before an earlier version was restored",
		}[action] || "Saved roster version";
	}
	return "Saved version";
}

export function scheduleRestoreScope(kind) {
	if (kind === "meeting_week") return "this week\u2019s meeting assignments";
	if (kind === "service_month") return "the whole month\u2019s service schedule";
	if (kind === "support_month") return "the whole month\u2019s support team";
	return "this schedule";
}

export function formatWordPressUtcTime(raw) {
	if (typeof raw !== "string" || raw.trim() === "") return "";
	const iso = raw.includes("T") ? raw : `${raw.replace(" ", "T")}Z`;
	const parsed = new Date(iso);
	if (Number.isNaN(parsed.getTime())) return raw;
	try {
		return new Intl.DateTimeFormat(undefined, {
			day: "numeric",
			month: "short",
			year: "numeric",
			hour: "2-digit",
			minute: "2-digit",
		}).format(parsed);
	} catch {
		return raw;
	}
}

/* ------------------------------------------------------------------ */
/* Admin Ops Parity (Field Service Meetings, Shepherding & Visits,    */
/* and Connect Links) — since plugin 0.1.228.                         */
/* ------------------------------------------------------------------ */

const FSM_TIME_PATTERN = /^\d{2}:\d{2}$/;
const FSM_TIME_INPUT_PATTERN = /^\s*(\d{1,2})\s*[:.hH]?\s*(\d{2})\s*$/;
const FSM_TYPES = ["midweek", "cart_witnessing", "afternoon_witnessing"];
const FSM_TYPE_LABELS = {
	midweek: "Midweek",
	cart_witnessing: "Cart Witnessing",
	afternoon_witnessing: "Afternoon Witnessing",
};
const FSM_REPEATS = ["weekly", "monthly"];
const FSM_MEETING_REPEATS = ["once", "weekly", "monthly"];
const FSM_STATUSES = ["scheduled", "cancelled"];
const FSM_WEEKDAYS = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
const FSM_MONTH_WEEK_NAMES = ["First", "Second", "Third", "Fourth", "Last"];
const FSM_MAX_ARRANGEMENTS = 60;
const FSM_MAX_MEETINGS = 1000;
const FSM_MAX_CANDIDATES = 500;
const FSM_MAX_LOCATION_CHARS = 120;
const FSM_MAX_ZOOM_CHARS = 500;
const FSM_MAX_NOTES_CHARS = 1000;
const FSM_MIN_ROTATION = 2;
const FSM_MAX_ROTATION = 12;
const FSM_MIN_GROUP_TURNS = 2;
const FSM_MAX_GROUP_TURNS = 12;
// WordPress sends the next 13 dates, or 6 of a monthly meeting.
const FSM_MAX_TURN_DATES = 60;
const FSM_TURN_SKIPS = ["none", "cancelled", "special_week"];
// The special events of one week; an event's title is at most 190 characters in WordPress.
const FSM_MAX_WEEK_EVENTS = 50;
const FSM_MAX_EVENT_LABEL_CHARS = 190;
const MULTILINE_CONTROL_PATTERN = /[\u0000-\u0008\u000b-\u000c\u000e-\u001f\u007f-\u009f\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/;

function cleanMultilineText(value, field, maximum, allowNull = false) {
	if (allowNull && value === null) return null;
	if (typeof value !== "string") throw new Error(`Invalid ${field}.`);
	const cleaned = withoutInvisibleMarks(value).trim();
	if (Array.from(cleaned).length > maximum || MULTILINE_CONTROL_PATTERN.test(cleaned)) {
		throw new Error(`Invalid ${field}.`);
	}
	return cleaned === "" ? null : cleaned;
}

function cleanOptionalSingleLine(value, field, maximum) {
	if (value === null || value === undefined) return null;
	const cleaned = boundedCleanSingleLine(value, field, maximum, true);
	return cleaned === "" ? null : cleaned;
}

function fsmIntId(value, field) {
	if (!Number.isSafeInteger(value) || value < 0) throw new Error(`Invalid ${field}.`);
	return value;
}

function fsmRowVersion(value, field, allowNull = false) {
	if (allowNull && (value === null || value === undefined)) return null;
	if (!Number.isSafeInteger(value) || value < 1) throw new Error(`Invalid ${field}.`);
	return value;
}

function fsmAppointment(value) {
	if (value === null || value === undefined || value === "") return null;
	if (value === "elder" || value === "ministerial_servant" || value === "publisher") return value;
	throw new Error("Invalid appointment.");
}

export function fieldServiceWeekdayName(weekday) {
	if (!Number.isSafeInteger(weekday) || weekday < 1 || weekday > 7) return `Day ${weekday}`;
	return FSM_WEEKDAYS[weekday - 1];
}

export function fieldServiceMonthWeekName(position) {
	if (!Number.isSafeInteger(position) || position < 1 || position > 5) return `Week ${position}`;
	return FSM_MONTH_WEEK_NAMES[position - 1];
}

export function fieldServiceMeetingTypeLabel(type) {
	return FSM_TYPE_LABELS[type] || "Midweek";
}

export function fieldServiceRepeatLabel(repeat, weekday, monthWeek) {
	const day = fieldServiceWeekdayName(weekday);
	if (repeat === "monthly" && Number.isSafeInteger(monthWeek) && monthWeek >= 1 && monthWeek <= 5) {
		return `${fieldServiceMonthWeekName(monthWeek)} ${day} of the month`;
	}
	return `Every ${day}`;
}

export function fieldServiceWhenLabel(arrangement) {
	return `${fieldServiceRepeatLabel(arrangement.repeat, arrangement.weekday, arrangement.monthWeek)} at ${arrangement.startTime}`;
}

export function normalizeFieldServiceStartTime(raw) {
	if (typeof raw !== "string") return null;
	const match = FSM_TIME_INPUT_PATTERN.exec(raw);
	if (!match) return null;
	const hour = Number(match[1]);
	const minute = Number(match[2]);
	if (hour < 0 || hour > 23 || minute < 0 || minute > 59) return null;
	return `${String(hour).padStart(2, "0")}:${String(minute).padStart(2, "0")}`;
}

function isoWeekday(isoDate) {
	const [y, m, d] = isoDate.split("-").map(Number);
	const day = new Date(Date.UTC(y, m - 1, d)).getUTCDay();
	return day === 0 ? 7 : day;
}

function daysInUtcMonth(year, month) {
	return new Date(Date.UTC(year, month, 0)).getUTCDate();
}

export function monthlyFieldServiceDate(weekday, monthWeek, year, month) {
	if (weekday < 1 || weekday > 7 || monthWeek < 1 || monthWeek > 5) return null;
	const mm = String(month).padStart(2, "0");
	const ym = `${String(year).padStart(4, "0")}-${mm}`;
	if (monthWeek === 5) {
		const total = daysInUtcMonth(year, month);
		const lastIso = `${ym}-${String(total).padStart(2, "0")}`;
		const diff = (isoWeekday(lastIso) - weekday + 7) % 7;
		return `${ym}-${String(total - diff).padStart(2, "0")}`;
	}
	const firstIso = `${ym}-01`;
	const day = 1 + ((weekday - isoWeekday(firstIso) + 7) % 7) + 7 * (monthWeek - 1);
	if (day > daysInUtcMonth(year, month)) return null;
	return `${ym}-${String(day).padStart(2, "0")}`;
}

export function isFieldServiceOccurrence(repeat, weekday, monthWeek, dateIso) {
	if (!isValidIsoDate(dateIso)) return false;
	if (repeat === "monthly") {
		if (!Number.isSafeInteger(monthWeek) || monthWeek < 1 || monthWeek > 5) return false;
		const [y, m] = dateIso.split("-").map(Number);
		return monthlyFieldServiceDate(weekday, monthWeek, y, m) === dateIso;
	}
	return isoWeekday(dateIso) === weekday;
}

export function nextFieldServiceOccurrence(repeat, weekday, monthWeek, fromIso) {
	if (!Number.isSafeInteger(weekday) || weekday < 1 || weekday > 7 || !isValidIsoDate(fromIso)) return null;
	if (repeat === "monthly") {
		if (!Number.isSafeInteger(monthWeek) || monthWeek < 1 || monthWeek > 5) return null;
		const [y, m] = fromIso.split("-").map(Number);
		const inMonth = monthlyFieldServiceDate(weekday, monthWeek, y, m);
		if (inMonth && inMonth >= fromIso) return inMonth;
		const nextYear = m === 12 ? y + 1 : y;
		const nextMonth = m === 12 ? 1 : m + 1;
		return monthlyFieldServiceDate(weekday, monthWeek, nextYear, nextMonth);
	}
	const diff = (weekday - isoWeekday(fromIso) + 7) % 7;
	return shiftIsoDate(fromIso, diff);
}

function fsmRealGroup(id, name, field) {
	const groupId = fsmIntId(id, field);
	if (groupId === 0) throw new Error(`Invalid ${field}.`);
	return { id: groupId, name: boundedCleanSingleLine(name, `${field} name`, 120) };
}

/**
 * Whose turn a date is when groups take turns on its meeting (plugin 0.1.334); null for every
 * other date, and from a WordPress that says nothing of it.
 */
function parseFieldServiceGroupTurn(raw) {
	if (raw === null || raw === undefined) return null;
	if (typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid group turn.");
	if (!FSM_TURN_SKIPS.includes(raw.skipped)) throw new Error("Invalid group turn state.");
	if (!Array.isArray(raw.events) || raw.events.length > FSM_MAX_WEEK_EVENTS) throw new Error("Invalid group turn events.");
	const group = fsmRealGroup(raw.turnGroupId, raw.turnGroupName, "group turn group");
	return Object.freeze({
		turnGroupId: group.id,
		turnGroupName: group.name,
		chosen: raw.chosen === true,
		skipped: raw.skipped,
		movesOn: raw.movesOn === true,
		specialWeek: raw.specialWeek === true,
		events: Object.freeze(raw.events.map((event) => {
			if (!event || typeof event !== "object" || Array.isArray(event)) throw new Error("Invalid group turn event.");
			return boundedCleanSingleLine(event.label, "group turn event", FSM_MAX_EVENT_LABEL_CHARS);
		})),
	});
}

/**
 * The groups that take turns on a repeating meeting, in order from the first turn, and the
 * meeting's next dates; null when it is for one group or the whole congregation, and from a
 * WordPress that says nothing of it.
 */
function parseFieldServiceGroupTurns(raw, arrangementId) {
	if (raw === null || raw === undefined) return null;
	if (typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid group turns.");
	if (!isValidIsoDate(raw.startDate)) throw new Error("Invalid first group turn.");
	if (!Array.isArray(raw.groups) || raw.groups.length > FSM_MAX_GROUP_TURNS) throw new Error("Invalid group turns list.");
	if (!Array.isArray(raw.dates) || raw.dates.length > FSM_MAX_TURN_DATES) throw new Error("Invalid group turns dates.");
	const groups = raw.groups.map((group) => {
		if (!group || typeof group !== "object" || Array.isArray(group)) throw new Error("Invalid group turns group.");
		return Object.freeze(fsmRealGroup(group.id, group.name, "group turns group"));
	});
	if (new Set(groups.map((group) => group.id)).size !== groups.length) throw new Error("Invalid group turns list.");
	const dates = raw.dates.map(parseFieldServiceMeeting);
	if (dates.some((date) => date.groupTurn === null || date.arrangementId !== arrangementId)) throw new Error("Invalid group turns date.");
	return Object.freeze({ startDate: raw.startDate, groups: Object.freeze(groups), dates: Object.freeze(dates) });
}

/** One date of a field service meeting, or a one-off. */
function parseFieldServiceMeeting(meeting) {
	if (!meeting || typeof meeting !== "object" || Array.isArray(meeting)) throw new Error("Invalid field service meeting.");
	const key = boundedCleanSingleLine(meeting.key, "meeting key", 160);
	if (!isValidIsoDate(meeting.date)) throw new Error("Invalid meeting date.");
	if (typeof meeting.startTime !== "string" || !FSM_TIME_PATTERN.test(meeting.startTime)) throw new Error("Invalid meeting time.");
	if (!FSM_STATUSES.includes(meeting.status)) throw new Error("Invalid meeting status.");
	const type = typeof meeting.type === "string" && FSM_TYPES.includes(meeting.type) ? meeting.type : "midweek";
	const repeat = typeof meeting.repeat === "string" && FSM_MEETING_REPEATS.includes(meeting.repeat)
		? meeting.repeat
		: (meeting.arrangementId ? "weekly" : "once");
	return Object.freeze({
		key,
		arrangementId: meeting.arrangementId ? boundedCleanSingleLine(meeting.arrangementId, "meeting arrangement", 128) : null,
		overrideId: meeting.overrideId ? boundedCleanSingleLine(meeting.overrideId, "override id", 128) : null,
		rowVersion: fsmRowVersion(meeting.rowVersion ?? null, "meeting version", true),
		date: meeting.date,
		status: meeting.status,
		changed: meeting.changed === true,
		detailsChanged: meeting.detailsChanged === true,
		groupId: fsmIntId(meeting.groupId, "meeting group"),
		groupName: boundedCleanSingleLine(meeting.groupName, "meeting group name", 120),
		startTime: meeting.startTime,
		locationLabel: boundedCleanSingleLine(meeting.locationLabel, "meeting location", FSM_MAX_LOCATION_CHARS),
		conductorParticipantId: meeting.conductorParticipantId ? boundedCleanSingleLine(meeting.conductorParticipantId, "conductor id", 128) : null,
		conductorName: cleanOptionalSingleLine(meeting.conductorName, "conductor name", PERSON_NAME_LIMIT),
		conductorFromRotation: meeting.conductorFromRotation === true,
		conductorAway: meeting.conductorAway === true,
		// Since plugin 0.1.312; an older one says nothing about it.
		started: meeting.started === true,
		zoomUrl: cleanOptionalSingleLine(meeting.zoomUrl, "Zoom URL", FSM_MAX_ZOOM_CHARS),
		locationNotes: cleanMultilineText(meeting.locationNotes ?? null, "location notes", FSM_MAX_NOTES_CHARS, true),
		type,
		repeat,
		groupTurn: parseFieldServiceGroupTurn(meeting.groupTurn),
	});
}

/** Parse GET /field-service-meetings (with wholeCongregation=1&monthly=1&groupTurns=1). */
export function parseFieldServiceMeetingsBundle(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid field service meetings response.");
	}
	if (!isValidIsoDate(raw.today) || !isValidIsoDate(raw.from) || !isValidIsoDate(raw.to) || raw.from > raw.to) {
		throw new Error("Invalid field service meetings range.");
	}
	if (!Array.isArray(raw.groups) || !Array.isArray(raw.arrangements) || !Array.isArray(raw.meetings) || !Array.isArray(raw.candidates)) {
		throw new Error("Invalid field service meetings collections.");
	}
	if (raw.arrangements.length > FSM_MAX_ARRANGEMENTS) throw new Error("Too many field service arrangements.");
	if (raw.meetings.length > FSM_MAX_MEETINGS) throw new Error("Too many field service meetings.");
	if (raw.candidates.length > FSM_MAX_CANDIDATES) throw new Error("Too many conductor candidates.");

	const groups = raw.groups.map((group) => {
		if (!group || typeof group !== "object" || Array.isArray(group)) throw new Error("Invalid field service group.");
		return Object.freeze({
			id: fsmIntId(group.id, "group id"),
			name: boundedCleanSingleLine(group.name, "group name", 120),
		});
	});

	const arrangements = raw.arrangements.map((arr) => {
		if (!arr || typeof arr !== "object" || Array.isArray(arr)) throw new Error("Invalid field service arrangement.");
		const id = boundedCleanSingleLine(arr.id, "arrangement id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid arrangement ID.");
		const weekday = arr.weekday;
		if (!Number.isSafeInteger(weekday) || weekday < 1 || weekday > 7) throw new Error("Invalid arrangement weekday.");
		if (typeof arr.startTime !== "string" || !FSM_TIME_PATTERN.test(arr.startTime)) throw new Error("Invalid arrangement time.");
		const type = typeof arr.type === "string" && FSM_TYPES.includes(arr.type) ? arr.type : "midweek";
		const repeat = typeof arr.repeat === "string" && FSM_REPEATS.includes(arr.repeat) ? arr.repeat : "weekly";
		const monthWeek = repeat === "monthly" ? arr.monthWeek : null;
		if (repeat === "monthly" && (!Number.isSafeInteger(monthWeek) || monthWeek < 1 || monthWeek > 5)) {
			throw new Error("Invalid monthly week.");
		}
		const rotationRaw = Array.isArray(arr.conductorRotation) ? arr.conductorRotation : [];
		const conductorRotation = rotationRaw.map((entry) => {
			if (!entry || typeof entry !== "object" || Array.isArray(entry)) throw new Error("Invalid rotation conductor.");
			const participantId = boundedCleanSingleLine(entry.participantId, "rotation participant", 128);
			if (!ID_PATTERN.test(participantId)) throw new Error("Invalid rotation participant ID.");
			return Object.freeze({
				participantId,
				name: boundedCleanSingleLine(entry.name, "rotation conductor name", PERSON_NAME_LIMIT),
			});
		});
		const rotationStartDate = arr.rotationStartDate === null || arr.rotationStartDate === undefined
			? null
			: (isValidIsoDate(arr.rotationStartDate) ? arr.rotationStartDate : null);
		return Object.freeze({
			id,
			rowVersion: fsmRowVersion(arr.rowVersion, "arrangement version"),
			groupId: fsmIntId(arr.groupId, "arrangement group"),
			groupName: boundedCleanSingleLine(arr.groupName, "arrangement group name", 120),
			weekday,
			startTime: arr.startTime,
			locationLabel: boundedCleanSingleLine(arr.locationLabel, "location", FSM_MAX_LOCATION_CHARS),
			conductorParticipantId: arr.conductorParticipantId ? boundedCleanSingleLine(arr.conductorParticipantId, "conductor id", 128) : null,
			conductorName: cleanOptionalSingleLine(arr.conductorName, "conductor name", PERSON_NAME_LIMIT),
			conductorRotation: Object.freeze(conductorRotation),
			rotationStartDate,
			zoomUrl: cleanOptionalSingleLine(arr.zoomUrl, "Zoom URL", FSM_MAX_ZOOM_CHARS),
			locationNotes: cleanMultilineText(arr.locationNotes ?? null, "location notes", FSM_MAX_NOTES_CHARS, true),
			type,
			repeat,
			monthWeek,
			groupTurns: parseFieldServiceGroupTurns(arr.groupTurns, id),
		});
	});

	const meetings = raw.meetings.map(parseFieldServiceMeeting);

	const candidates = raw.candidates.map((cand) => {
		if (!cand || typeof cand !== "object" || Array.isArray(cand)) throw new Error("Invalid candidate.");
		const id = boundedCleanSingleLine(cand.id, "candidate id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid candidate ID.");
		const awayDates = Array.isArray(cand.awayDates)
			? [...new Set(cand.awayDates.filter((date) => typeof date === "string" && isValidIsoDate(date)))]
			: [];
		return Object.freeze({
			id,
			displayName: boundedCleanSingleLine(cand.displayName, "candidate name", PERSON_NAME_LIMIT),
			groupId: fsmIntId(cand.groupId, "candidate group"),
			appointment: fsmAppointment(cand.appointment),
			awayDates: Object.freeze(awayDates),
		});
	});

	return Object.freeze({
		today: raw.today,
		from: raw.from,
		to: raw.to,
		canManageAllGroups: raw.canManageAllGroups === true,
		// Whether groups can take turns on a Cart Witnessing meeting (plugin 0.1.334).
		groupTurnsSupported: raw.groupTurnsSupported === true,
		// The congregation's time of day ("HH:MM") when WordPress answered, sent with it.
		now: typeof raw.now === "string" && FSM_TIME_PATTERN.test(raw.now) ? raw.now : null,
		groups: Object.freeze(groups),
		arrangements: Object.freeze(arrangements),
		meetings: Object.freeze(meetings),
		candidates: Object.freeze(candidates),
	});
}

function charLength(value) {
	return Array.from(String(value || "")).length;
}

/** [groupsTurn]: groups take turns, so no one group is chosen: 0 stands for whoever's turn it is. */
function validateFieldServiceCommonFields(draft, validateSchedule = null, groupsTurn = false) {
	if (draft.groupId === null || draft.groupId === undefined || draft.groupId < 0) {
		return { error: "Choose the group." };
	}
	const type = FSM_TYPES.includes(draft.type) ? draft.type : "midweek";
	const isCart = type === "cart_witnessing";
	if (isCart && draft.groupId === 0 && !groupsTurn) {
		return { error: "Cart Witnessing is for one group. Choose a group, not the whole congregation." };
	}
	if (validateSchedule) {
		const scheduleError = validateSchedule();
		if (scheduleError) return { error: scheduleError };
	}
	const startTime = normalizeFieldServiceStartTime(draft.startTime || "");
	if (!startTime) return { error: "Choose the start time." };
	const locationLabel = (draft.locationLabel || "").trim();
	if (!locationLabel) return { error: "Enter where the meeting is." };
	if (charLength(locationLabel) > FSM_MAX_LOCATION_CHARS) {
		return { error: `The place can be up to ${FSM_MAX_LOCATION_CHARS} characters.` };
	}
	const zoomUrl = (draft.zoomUrl || "").trim();
	if (charLength(zoomUrl) > FSM_MAX_ZOOM_CHARS) {
		return { error: `The Zoom link can be up to ${FSM_MAX_ZOOM_CHARS} characters.` };
	}
	const locationNotes = (draft.locationNotes || "").trim();
	if (charLength(locationNotes) > FSM_MAX_NOTES_CHARS) {
		return { error: `The notes can be up to ${FSM_MAX_NOTES_CHARS} characters.` };
	}
	return { error: null, type, isCart, startTime, locationLabel, zoomUrl, locationNotes };
}

function applyFieldServiceCommonDiff(payload, draft, common, original) {
	let changed = false;
	if (draft.groupId !== original.groupId) {
		payload.groupId = draft.groupId;
		changed = true;
	}
	if (common.startTime !== original.startTime) {
		payload.startTime = common.startTime;
		changed = true;
	}
	if (common.locationLabel !== (original.locationLabel || "").trim()) {
		payload.locationLabel = common.locationLabel;
		changed = true;
	}
	const origZoom = (original.zoomUrl || "").trim();
	const origNotes = (original.locationNotes || "").trim();
	const detailChanged = common.zoomUrl !== origZoom || common.locationNotes !== origNotes;
	// If stored details were unreadable (both null), send both whenever either is updated.
	const sendBothDetails = original.zoomUrl === null && original.locationNotes === null && detailChanged;
	if (sendBothDetails || common.zoomUrl !== origZoom) {
		payload.zoomUrl = common.zoomUrl || null;
		changed = true;
	}
	if (sendBothDetails || common.locationNotes !== origNotes) {
		payload.locationNotes = common.locationNotes || null;
		changed = true;
	}
	return changed;
}

/** Whether [a] and [b] repeat alike: the same day, weekly or monthly, and the same week of the month. */
function sameFieldServicePattern(a, b) {
	return a.weekday === b.weekday && a.repeat === b.repeat && (a.repeat !== "monthly" || a.monthWeek === b.monthWeek);
}

/** What is wrong with a first turn that is no date of the meeting; null when it is one. */
function fieldServiceFirstTurnProblem(repeat, weekday, monthWeek, start) {
	if (isFieldServiceOccurrence(repeat, weekday, monthWeek, start)) return null;
	return repeat === "monthly"
		? `The first turn must be on the ${fieldServiceMonthWeekName(monthWeek).toLowerCase()} ${fieldServiceWeekdayName(weekday)} of a month.`
		: `The first turn must be on a ${fieldServiceWeekdayName(weekday)}.`;
}

/**
 * The day the groups' first turn counts from: today, or tomorrow once today's meeting is over. A
 * stored meeting's date today says whether it has started; without one, the form's start time does.
 *
 * @param {{ startTime: string }} draft The form.
 * @param {object|null} original The stored meeting, as parseFieldServiceMeetingsBundle gives it.
 * @param {object} bundle The bundle it is from.
 * @returns {string}
 */
export function fieldServiceGroupTurnsFrom(draft, original, bundle) {
	const { today, now, meetings } = bundle;
	const held = original ? meetings.find((meeting) => meeting.arrangementId === original.id && meeting.date === today) : null;
	const startTime = normalizeFieldServiceStartTime(draft.startTime);
	const over = held ? held.started : (startTime !== null && now !== null && startTime <= now);
	return over ? shiftIsoDate(today, 1) : today;
}

/**
 * The groups' first turn while none was chosen, which the form shows and a changed list is sent
 * with (the contract's formFirstTurn): the stored one, or on another pattern that pattern's next
 * date, as WordPress takes it when the list is not sent. A first turn later than the meeting's
 * next date was chosen to be so: then it is the new pattern's first date on or after it.
 *
 * @param {{ repeat: string, weekday: number, monthWeek: number|null, startTime: string }} draft The form.
 * @param {object|null} original The stored meeting, as parseFieldServiceMeetingsBundle gives it.
 * @param {object} bundle The bundle it is from.
 * @returns {string|null}
 */
export function fieldServiceFirstGroupTurn(draft, original, bundle) {
	const stored = original?.groupTurns?.startDate ?? null;
	if (stored !== null && sameFieldServicePattern(draft, original)) return stored;
	const next = (pattern, day) => nextFieldServiceOccurrence(pattern.repeat, pattern.weekday, pattern.monthWeek, day);
	const from = fieldServiceGroupTurnsFrom(draft, original, bundle);
	return next(draft, stored !== null && stored > next(original, from) ? stored : from);
}

/**
 * What a save says about the groups that take turns: { error }, or { keys }, which is empty when
 * neither the list nor the first turn changed. An unchanged list is never sent, so it stays as
 * it is, also when a deactivated group left only one in it. A changed one is sent whole, with
 * the first turn the form shows, because WordPress may have moved the stored one on since.
 */
function fieldServiceGroupTurnsKeys(draft, original, bundle, pattern) {
	const stored = original?.groupTurns ?? null;
	const turns = [...(draft.groupTurns || [])];
	const sameList = stored !== null
		&& turns.length === stored.groups.length
		&& stored.groups.every((group, index) => group.id === turns[index]);
	const chosen = draft.groupTurnsStartDate || null;
	const sameStart = chosen === null || (stored !== null && sameFieldServicePattern(pattern, original) && chosen === stored.startDate);
	if (sameList && sameStart) return { error: null, keys: {} };
	if (turns.length < FSM_MIN_GROUP_TURNS || turns.length > FSM_MAX_GROUP_TURNS || new Set(turns).size !== turns.length) {
		return { error: FIELD_SERVICE_GROUP_TURNS_WORDING.listProblem };
	}
	const start = chosen ?? fieldServiceFirstGroupTurn({ ...pattern, startTime: draft.startTime }, original, bundle);
	const problem = fieldServiceFirstTurnProblem(pattern.repeat, pattern.weekday, pattern.monthWeek, start);
	if (problem) return { error: problem };
	return { error: null, keys: { groupTurns: turns, groupTurnsStartDate: start } };
}

/**
 * Validate & build PUT /field-service-meetings/arrangements body; returns {error} or {payload} (payload null if unchanged).
 * [bundle] is needed when groups take turns: their first turn, while none was chosen, counts from its today and now.
 */
export function buildFieldServiceArrangementSavePayload(draft, original = null, bundle = null) {
	const repeat = FSM_REPEATS.includes(draft.repeat) ? draft.repeat : "weekly";
	const monthWeek = repeat === "monthly" ? draft.monthWeek : null;
	const groupsTakeTurns = draft.type === "cart_witnessing" && draft.groupsTakeTurns === true;
	const groupId = groupsTakeTurns ? 0 : draft.groupId;
	const common = validateFieldServiceCommonFields({ ...draft, groupId }, () => {
		if (repeat === "monthly" && (!Number.isSafeInteger(monthWeek) || monthWeek < 1 || monthWeek > 5)) {
			return "Choose the week of the month.";
		}
		if (!Number.isSafeInteger(draft.weekday) || draft.weekday < 1 || draft.weekday > 7) {
			return "Choose the day of the week.";
		}
		return null;
	}, groupsTakeTurns);
	if (common.error) return { error: common.error, payload: null };
	const { type, isCart, startTime, locationLabel, zoomUrl, locationNotes } = common;
	const groupTurns = groupsTakeTurns
		? fieldServiceGroupTurnsKeys(draft, original, bundle, { repeat, weekday: draft.weekday, monthWeek })
		: { error: null, keys: {} };
	if (groupTurns.error) return { error: groupTurns.error, payload: null };
	const takesTurns = !isCart && draft.takesTurns === true;
	const rotation = takesTurns ? [...new Set((draft.conductorRotation || []).filter(Boolean))] : [];
	if (takesTurns) {
		if (rotation.length < FSM_MIN_ROTATION) return { error: `Choose at least ${FSM_MIN_ROTATION} brothers to take turns.`, payload: null };
		if (rotation.length > FSM_MAX_ROTATION) return { error: `Up to ${FSM_MAX_ROTATION} brothers can take turns.`, payload: null };
		const problem = draft.rotationStartDate ? fieldServiceFirstTurnProblem(repeat, draft.weekday, monthWeek, draft.rotationStartDate) : null;
		if (problem) return { error: problem, payload: null };
	}

	if (!original) {
		const payload = {
			groupId,
			weekday: draft.weekday,
			startTime,
			locationLabel,
		};
		if (type !== "midweek") payload.type = type;
		if (repeat !== "weekly") {
			payload.repeat = repeat;
			payload.monthWeek = monthWeek;
		}
		if (groupsTakeTurns) Object.assign(payload, { repeat }, groupTurns.keys);
		if (!isCart) {
			if (takesTurns) {
				payload.conductorRotation = rotation;
				if (draft.rotationStartDate) payload.rotationStartDate = draft.rotationStartDate;
			} else if (draft.conductorParticipantId) {
				payload.conductorParticipantId = draft.conductorParticipantId;
			}
		}
		if (zoomUrl) payload.zoomUrl = zoomUrl;
		if (locationNotes) payload.locationNotes = locationNotes;
		return { error: null, payload };
	}

	const payload = {
		id: original.id,
		rowVersion: original.rowVersion,
	};
	let changed = applyFieldServiceCommonDiff(payload, { ...draft, groupId }, common, original);
	if (Object.keys(groupTurns.keys).length > 0) {
		Object.assign(payload, groupTurns.keys);
		changed = true;
	} else if (original.groupTurns && !groupsTakeTurns) {
		// The turns end: WordPress asks whose meeting it is from now on, also for the whole
		// congregation, whose 0 is what the meeting had while groups took turns.
		payload.groupId = groupId;
		if (isCart) payload.groupTurns = [];
		changed = true;
	}
	if (draft.weekday !== original.weekday) {
		payload.weekday = draft.weekday;
		changed = true;
	}
	if (type !== original.type) {
		payload.type = type;
		changed = true;
	}
	if (repeat !== original.repeat || (repeat === "monthly" && monthWeek !== original.monthWeek)) {
		payload.repeat = repeat;
		payload.monthWeek = repeat === "monthly" ? monthWeek : null;
		changed = true;
	}
	const origRotation = (original.conductorRotation || []).map((c) => c.participantId);
	const origTakesTurns = origRotation.length > 0;
	if (isCart) {
		if (original.conductorParticipantId || origTakesTurns) {
			if (type === original.type) {
				payload.conductorParticipantId = null;
				if (origTakesTurns) payload.conductorRotation = [];
				changed = true;
			}
		}
	} else if (takesTurns) {
		// Who takes turns, as Android's conductorKeys sends it. A list that changed is sent whole,
		// with the first turn the form shows: the stored one, when it was left as it was on the
		// same pattern, so WordPress keeps the brother who is due next. A first turn that changed
		// is sent the same way. When the day, weekly or monthly, or the week of the month changed,
		// a first turn left unchosen (null) is no change: with the same brothers nothing about the
		// turns is sent, and WordPress moves the first turn to the new pattern's next meeting
		// itself and turns the list so the brother due next stays next.
		const rotSame = rotation.length === origRotation.length && rotation.every((id, i) => id === origRotation[i]);
		const samePattern = sameFieldServicePattern({ repeat, weekday: draft.weekday, monthWeek }, original);
		const start = draft.rotationStartDate || null;
		const startChanged = samePattern ? start !== (original.rotationStartDate || null) : start !== null;
		if (!origTakesTurns || !rotSame || startChanged) {
			payload.conductorRotation = rotation;
			if (start !== null) payload.rotationStartDate = start;
			changed = true;
		}
	} else {
		const nextCond = draft.conductorParticipantId || null;
		const origCond = origTakesTurns ? null : (original.conductorParticipantId || null);
		if (origTakesTurns || nextCond !== origCond) {
			payload.conductorParticipantId = nextCond;
			if (origTakesTurns && nextCond === null) payload.conductorRotation = [];
			changed = true;
		}
	}
	return { error: null, payload: changed ? payload : null };
}

/** "Change overseer", word for word as WordPress and Android say it (the contract's wording.changeOverseer and awayBadge). */
export const FIELD_SERVICE_OVERSEER_WORDING = Object.freeze({
	button: "Change overseer",
	title: "Change overseer",
	date: "Date",
	overseer: "New overseer",
	choice: "{date} \u2014 {name}",
	choiceAway: "{date} \u2014 {name} (away)",
	choiceNone: "{date} \u2014 nobody yet",
	current: "Now: {name}",
	currentAway: "Now: {name}, who is away that day",
	currentNone: "Now: nobody yet",
	explanation: "Only this date changes. The other dates stay the same.",
	explanationRotation: "Only this date changes. The order stays the same, and nobody else\u2019s turn moves.",
	explanationOneOff: "Only the overseer changes. The time and place stay the same.",
	missing: "Choose a brother.",
	noDates: "This meeting has no dates to change in the next six weeks.",
	saved: "{name} takes the meeting on {date}.",
	awayBadge: "Away \u2014 change overseer",
});

/** One text of FIELD_SERVICE_OVERSEER_WORDING with its {date} and {name} filled in. */
export function fieldServiceOverseerText(key, values = {}) {
	return FIELD_SERVICE_OVERSEER_WORDING[key].replace(/\{(\w+)\}/g, (whole, name) => (Object.hasOwn(values, name) ? String(values[name]) : whole));
}

/** Whether another brother can be chosen for a date: not when it is cancelled, and Cart Witnessing has no conductor. */
export function fieldServiceOverseerCanChange(meeting) {
	return meeting.status !== "cancelled" && meeting.type !== "cart_witnessing";
}

/**
 * The dates "Change overseer" offers: a repeating meeting's coming ones, or a one-off alone. A
 * meeting that has started is over for this, unless it is the one it was opened from ([key]).
 */
export function fieldServiceOverseerDates(bundle, { arrangementId = null, key = null }) {
	return bundle.meetings.filter((meeting) => fieldServiceOverseerCanChange(meeting)
		&& (meeting.key === key || (arrangementId !== null && meeting.arrangementId === arrangementId && !meeting.started)));
}

/** The date a notice is about ("fsm:{meeting}:{date}"), while it is still in the bundle; else null. */
export function fieldServiceMeetingForNotice(bundle, target) {
	const [, id, date] = FIELD_SERVICE_NOTICE_TARGET_PATTERN.exec(String(target ?? "")) || [];
	if (!id) return null;
	return bundle.meetings.find((meeting) => meeting.date === date && (meeting.arrangementId || meeting.overrideId) === id) || null;
}

/**
 * PUT /field-service-meetings/dates for another brother on one date: the conductor and nothing
 * else, so the date keeps its time and place, and the repeating meeting and its order stay as
 * they are.
 */
export function buildFieldServiceOverseerPayload(meeting, conductorParticipantId) {
	if (!conductorParticipantId) return { error: FIELD_SERVICE_OVERSEER_WORDING.missing, payload: null };
	if (conductorParticipantId === meeting.conductorParticipantId) return { error: null, payload: null };
	return {
		error: null,
		payload: meeting.overrideId
			? { overrideId: meeting.overrideId, rowVersion: meeting.rowVersion, conductorParticipantId }
			: { arrangementId: meeting.arrangementId, date: meeting.date, conductorParticipantId },
	};
}

/**
 * Groups that take turns on a Cart Witnessing meeting (plugin 0.1.334), word for word as WordPress
 * and Android say it (the contract's wording.groupTurns). A page asks WordPress for these meetings
 * only when its ./core has fieldServiceGroupTurnsText, so an older one never shows them as one group's.
 */
export const FIELD_SERVICE_GROUP_TURNS_WORDING = Object.freeze({
	whoGoes: "Who goes",
	oneGroup: "One group",
	takeTurns: "Groups take turns",
	explanation: "One group each {week}, in this order. A {week} that an event such as an assembly cancels is skipped by itself. You can skip any other {week}, or hold a skipped one, under Whose turn.",
	order: "Order of the groups",
	addGroup: "Group to add",
	firstTurn: "First turn",
	firstTurnHelp: "The first group in the list goes on this date, or on the next one if that {week} is skipped. There is no meeting before it.",
	listProblem: "Choose 2 to 12 groups to take turns.",
	line: "Groups take turns: {groups}",
	next: "Next: {goes} on {date}",
	button: "Whose turn",
	title: "Whose turn",
	titleHelp: "Skipping or holding a {week} moves the turns after it. Changing one date does not.",
	none: "No turns yet. Choose the groups on the repeating meeting.",
	skippedMovesOn: "Skipped. {group} goes next time.",
	skippedMisses: "Skipped. {group} misses this turn.",
	skippedEvent: "Skipped: {events}. {group} goes next time.",
	skippedBadge: "Skipped",
	events: "This week: {events}",
	chosenNote: "It was {group}\u2019s turn. {chosen} was chosen for this date.",
	skip: "Skip this {week}",
	skipQuestion: "Skip {date}?",
	skipWho: "What happens to the turn?",
	skipMoveOn: "{group} goes next time instead. Every later turn comes one {week} later.",
	skipMiss: "{group} misses this turn. The later turns stay as they are.",
	skipChosenNext: "{chosen} was chosen for {date}, so {group} would still not go then. Change that date too if you want {group} to go.",
	skipNextMisses: "{date} is skipped as well, so {group} would miss its turn then. Undo that skip first if you want {group} to go.",
	skipSeen: "Publishers in {goes} see it as cancelled.",
	skipDone: "{date} is skipped.",
	hold: "Hold it anyway",
	holdQuestion: "Hold the meeting on {date} anyway?",
	holdExplanation: "{goes} goes on this date. Every later turn comes one {week} earlier.",
	holdDone: "{goes} goes on {date}.",
	undo: "Undo skip",
	undoQuestion: "Hold the meeting on {date} after all?",
	undoExplanation: "{goes} goes on this date. Every later turn comes one {week} earlier.",
	undoExplanationMisses: "{goes} goes on this date. The later turns stay as they are.",
	groupForDate: "Group for this date",
	whoeversTurn: "Whoever\u2019s turn it is ({group})",
	changeExplanation: "Only this date changes. The other turns stay as they are.",
	readOnly: "Groups take turns. Only the Coordinator, Service Overseer or Secretary can change it.",
});

/** One text of FIELD_SERVICE_GROUP_TURNS_WORDING with its {group}, {date} and so on filled in; {week} by [repeat]. */
export function fieldServiceGroupTurnsText(key, values = {}, repeat = "weekly") {
	const all = { week: repeat === "monthly" ? "month" : "week", ...values };
	return FIELD_SERVICE_GROUP_TURNS_WORDING[key].replace(/\{(\w+)\}/g, (whole, name) => (Object.hasOwn(all, name) ? String(all[name]) : whole));
}

/**
 * What a date of a meeting whose groups take turns is marked with, and the buttons it offers
 * someone who looks after every group, in order (the contract's groupTurns.buttons).
 *
 * @returns {{ badge: "skipped"|"changed"|null, buttons: ("change"|"skip"|"back"|"hold"|"undoSkip")[] }}
 */
export function fieldServiceTurnState(meeting) {
	const { skipped, specialWeek } = meeting.groupTurn;
	if (skipped === "special_week") return { badge: "skipped", buttons: ["hold"] };
	if (skipped === "cancelled") return { badge: "skipped", buttons: ["undoSkip"] };
	if (!meeting.detailsChanged) return { badge: null, buttons: ["change", "skip"] };
	// Taking the change away would skip a special week again, which "Back to weekly" does not say.
	return { badge: "changed", buttons: specialWeek ? ["change", "skip"] : ["change", "skip", "back"] };
}

/**
 * What the skip question says under "goes next time instead", when the group would not go then
 * either (the contract's groupTurns.skipHint): the first of [dates] after [meeting] that uses a
 * turn was given to another group, or is skipped and misses its turn.
 *
 * @returns {{ key: "skipChosenNext"|"skipNextMisses", next: object }|null} [next] is that date.
 */
export function fieldServiceSkipHint(meeting, dates) {
	const next = dates.find((entry) => entry.date > meeting.date && !entry.groupTurn.movesOn);
	if (!next) return null;
	if (next.groupTurn.skipped !== "none") return { key: "skipNextMisses", next };
	return next.groupTurn.chosen && next.groupId !== meeting.groupTurn.turnGroupId ? { key: "skipChosenNext", next } : null;
}

/**
 * What one of those buttons sends (change opens the date's own form instead). [turnMovesOn] is
 * the answer to the skip question: the group goes next time, or misses this turn. Each says whose
 * turn the person was shown (turnGroupId), so WordPress refuses it when the turns have moved since.
 *
 * @returns {{ method: string, path: string, body: object }}
 */
export function fieldServiceTurnRequest(meeting, action, turnMovesOn = true) {
	const { turnGroupId, specialWeek } = meeting.groupTurn;
	const save = (change) => ({
		method: "PUT",
		path: "field-service-meetings/dates",
		body: {
			...(meeting.overrideId
				? { overrideId: meeting.overrideId, rowVersion: meeting.rowVersion }
				: { arrangementId: meeting.arrangementId, date: meeting.date }),
			...change,
			turnGroupId,
		},
	});
	if (action === "skip") return save({ status: "cancelled", turnMovesOn });
	// Without the stored date a special week is skipped by itself, and the date's own changes are gone.
	if (action === "hold" || (action === "undoSkip" && (specialWeek || meeting.detailsChanged))) {
		return save({ status: "scheduled" });
	}
	return {
		method: "POST",
		path: `field-service-meetings/dates/${encodeURIComponent(meeting.overrideId)}/delete`,
		body: { rowVersion: meeting.rowVersion, turnGroupId },
	};
}

/** The group a date's form starts from: 0, whoever's turn it is, unless a group was chosen for the date. */
export function fieldServiceDateGroup(meeting) {
	return meeting.groupTurn && !meeting.groupTurn.chosen ? 0 : meeting.groupId;
}

/** The date with [key]: among the six weeks listed, or further on in what "Whose turn" lists; else null. */
export function fieldServiceMeetingByKey(bundle, key) {
	return [bundle.meetings, ...bundle.arrangements.map((entry) => entry.groupTurns?.dates ?? [])]
		.flat()
		.find((meeting) => meeting.key === key) || null;
}

/**
 * Validate & build PUT /field-service-meetings/dates body for one date or new one-off. On a date
 * of a meeting whose groups take turns, the draft's group is 0 while nobody was chosen for it
 * (see fieldServiceDateGroup).
 */
export function buildFieldServiceDateSavePayload(draft, original = null) {
	const common = validateFieldServiceCommonFields(draft, () => (
		!original && !isValidIsoDate(draft.date) ? "Choose the date." : null
	), Boolean(original?.groupTurn));
	if (common.error) return { error: common.error, payload: null };
	const { type, isCart, startTime, locationLabel, zoomUrl, locationNotes } = common;

	if (!original) {
		const payload = {
			date: draft.date,
			groupId: draft.groupId,
			startTime,
			locationLabel,
		};
		if (type !== "midweek") payload.type = type;
		if (!isCart && draft.conductorParticipantId) payload.conductorParticipantId = draft.conductorParticipantId;
		if (zoomUrl) payload.zoomUrl = zoomUrl;
		if (locationNotes) payload.locationNotes = locationNotes;
		return { error: null, payload };
	}

	const payload = {};
	let changed = original.status === "cancelled";
	if (original.overrideId) {
		payload.overrideId = original.overrideId;
		payload.rowVersion = original.rowVersion;
		if (original.status === "cancelled") payload.status = "scheduled";
	} else {
		payload.arrangementId = original.arrangementId;
		payload.date = original.date;
	}
	if (!original.arrangementId && type !== original.type) {
		payload.type = type;
		changed = true;
	}
	if (applyFieldServiceCommonDiff(payload, draft, common, { ...original, groupId: fieldServiceDateGroup(original) })) {
		changed = true;
	}
	const nextCond = isCart ? null : (draft.conductorParticipantId || null);
	if (nextCond !== (original.conductorParticipantId || null)) {
		payload.conductorParticipantId = nextCond;
		changed = true;
	}
	return { error: null, payload: changed ? payload : null };
}

/* ---------------- Shepherding calls & Group visits ---------------- */

const SHEPHERDING_STATUSES = ["planned", "completed", "postponed", "cancelled"];
const SHEPHERDING_STATUS_LABELS = {
	planned: "Planned",
	completed: "Completed",
	postponed: "Postponed",
	cancelled: "Cancelled",
};
const SHEPHERDING_MAX_CALLS = 800;
const SHEPHERDING_MAX_PEOPLE = 2000;
// Exactly two brothers go on a call (WordPress: visitors_required / too_many_visitors,
// "Choose two visiting brothers."). Calls saved before
// plugin 0.1.232 may still list one to six (SHEPHERDING_MAX_STORED_VISITORS).
const SHEPHERDING_VISITORS = 2;
const SHEPHERDING_MAX_STORED_VISITORS = 6;
const SHEPHERDING_MAX_HOUSEHOLDS = 20;
const SHEPHERDING_MAX_NOTES_CHARS = 4000;

function shepherdingSurname(entry) {
	const last = String(entry?.lastName || "").trim();
	if (last) return last;
	const parts = String(entry?.displayName || entry?.name || "").trim().split(/\s+/).filter(Boolean);
	return parts.length > 1 ? parts[parts.length - 1] : (parts[0] || "");
}

function shepherdingFirstName(entry) {
	const first = String(entry?.firstName || "").trim();
	return first || String(entry?.displayName || entry?.name || "").trim();
}

function shepherdingCompareHouseholds(left, right) {
	return shepherdingSurname(left).localeCompare(shepherdingSurname(right), undefined, { sensitivity: "base" })
		|| shepherdingFirstName(left).localeCompare(shepherdingFirstName(right), undefined, { sensitivity: "base" })
		|| String(left?.displayName || left?.name || "").localeCompare(String(right?.displayName || right?.name || ""), undefined, { sensitivity: "base" })
		|| String(left?.id || "").localeCompare(String(right?.id || ""));
}

/**
 * Group publishers by Emergency family (familyId) or shared unlinked surname (2+ people),
 * sorted by surname then first name.
 */
export function groupShepherdingHouseholds(offeredHouseholds, storedHouseholds = []) {
	const entries = [];
	const seen = new Set();
	for (const h of Array.isArray(offeredHouseholds) ? offeredHouseholds : []) {
		if (!h?.id || seen.has(h.id)) continue;
		seen.add(h.id);
		entries.push({
			id: h.id,
			displayName: h.displayName || "Unnamed publisher",
			firstName: h.firstName || "",
			lastName: h.lastName || "",
			groupName: h.groupName || null,
			familyId: h.familyId || null,
			familyName: h.familyName || null,
			stored: false,
		});
	}
	for (const s of Array.isArray(storedHouseholds) ? storedHouseholds : []) {
		const id = s?.participantId || s?.id;
		if (!id || seen.has(id)) continue;
		seen.add(id);
		entries.push({
			id,
			displayName: s?.name || s?.displayName || "Name not available",
			firstName: "",
			lastName: "",
			groupName: null,
			familyId: null,
			familyName: null,
			stored: true,
		});
	}
	entries.sort(shepherdingCompareHouseholds);

	const unlinkedSurnameCounts = new Map();
	for (const entry of entries) {
		if (entry.stored || entry.familyId) continue;
		const key = shepherdingSurname(entry).normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
		if (!key) continue;
		unlinkedSurnameCounts.set(key, (unlinkedSurnameCounts.get(key) || 0) + 1);
	}

	const buckets = new Map();
	const sections = [];
	for (const entry of entries) {
		const surname = shepherdingSurname(entry);
		const surnameKey = surname.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
		let groupKey = "";
		let groupLabel = "";
		if (entry.familyId) {
			groupKey = `family:${entry.familyId}`;
			groupLabel = entry.familyName || `${surname || "Family"} family`;
		} else if (!entry.stored && surnameKey && (unlinkedSurnameCounts.get(surnameKey) || 0) >= 2) {
			groupKey = `surname:${surnameKey}`;
			groupLabel = `${surname} family`;
		}
		if (groupKey) {
			if (!buckets.has(groupKey)) {
				const group = { kind: "group", key: groupKey, label: groupLabel, sortEntry: entry, members: [] };
				buckets.set(groupKey, group);
				sections.push(group);
			}
			buckets.get(groupKey).members.push(entry);
		} else {
			sections.push({ kind: "single", sortEntry: entry, entry });
		}
	}
	sections.sort((left, right) => shepherdingCompareHouseholds(left.sortEntry, right.sortEntry));
	return Object.freeze(sections.map((section) => Object.freeze(
		section.kind === "group"
			? { kind: "group", key: section.key, label: section.label, members: Object.freeze(section.members.map((m) => Object.freeze(m))) }
			: { kind: "single", entry: Object.freeze(section.entry) }
	)));
}

export function shepherdingStatusLabel(status) {
	return SHEPHERDING_STATUS_LABELS[status] || "Planned";
}

export function shepherdingVisitorsLine(visitors) {
	if (!Array.isArray(visitors) || visitors.length === 0) return "No one is going yet";
	const parts = visitors.map((v) => {
		if (v.appointment === "elder") return `${v.name} (elder)`;
		if (v.appointment === "ministerial_servant") return `${v.name} (ministerial servant)`;
		return v.name;
	});
	if (parts.length === 1) return parts[0];
	return `${parts.slice(0, -1).join(", ")} and ${parts[parts.length - 1]}`;
}

/** Parse GET /shepherding-calls response. */
export function parseShepherdingBundle(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid shepherding response.");
	if (!isValidIsoDate(raw.today) || !isValidIsoDate(raw.from) || !isValidIsoDate(raw.to) || raw.from > raw.to) {
		throw new Error("Invalid shepherding date range.");
	}
	if (!Array.isArray(raw.calls) || !Array.isArray(raw.households) || !Array.isArray(raw.visitors)) {
		throw new Error("Invalid shepherding collections.");
	}
	if (raw.calls.length > SHEPHERDING_MAX_CALLS) throw new Error("Too many shepherding calls.");
	if (raw.households.length > SHEPHERDING_MAX_PEOPLE || raw.visitors.length > SHEPHERDING_MAX_PEOPLE) {
		throw new Error("Too many people in shepherding bundle.");
	}
	const calls = raw.calls.map((call) => {
		if (!call || typeof call !== "object" || Array.isArray(call)) throw new Error("Invalid shepherding call.");
		const id = boundedCleanSingleLine(call.id, "call id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid shepherding call ID.");
		if (call.visitDate !== null && !isValidIsoDate(call.visitDate)) throw new Error("Invalid shepherding visit date.");
		if (!SHEPHERDING_STATUSES.includes(call.status)) throw new Error("Invalid shepherding status.");
		const householdParticipantId = boundedCleanSingleLine(call.householdParticipantId, "household id", 128);
		if (!ID_PATTERN.test(householdParticipantId)) throw new Error("Invalid household ID.");
		const householdName = boundedCleanSingleLine(call.householdName, "household name", SHEPHERDING_HOUSEHOLD_SUMMARY_LIMIT);
		const householdsRaw = Array.isArray(call.households) ? call.households : [];
		if (householdsRaw.length > SHEPHERDING_MAX_HOUSEHOLDS) throw new Error("Too many visited publishers.");
		const parsedHouseholds = householdsRaw.map((h) => {
			if (!h || typeof h !== "object" || Array.isArray(h)) throw new Error("Invalid visited publisher.");
			const participantId = boundedCleanSingleLine(h.participantId, "household id", 128);
			if (!ID_PATTERN.test(participantId)) throw new Error("Invalid household ID.");
			return Object.freeze({
				participantId,
				name: boundedCleanSingleLine(h.name, "household name", PERSON_NAME_LIMIT),
			});
		});
		const callHouseholds = parsedHouseholds.length > 0
			? parsedHouseholds
			: [Object.freeze({ participantId: householdParticipantId, name: householdName })];
		const visitorsRaw = Array.isArray(call.visitors) ? call.visitors : [];
		if (visitorsRaw.length > SHEPHERDING_MAX_STORED_VISITORS) throw new Error("Too many visitors on call.");
		const visitors = visitorsRaw.map((v) => {
			if (!v || typeof v !== "object" || Array.isArray(v)) throw new Error("Invalid visitor.");
			const participantId = boundedCleanSingleLine(v.participantId, "visitor id", 128);
			if (!ID_PATTERN.test(participantId)) throw new Error("Invalid visitor ID.");
			return Object.freeze({
				participantId,
				name: boundedCleanSingleLine(v.name, "visitor name", PERSON_NAME_LIMIT),
				appointment: fsmAppointment(v.appointment),
			});
		});
		return Object.freeze({
			id,
			rowVersion: fsmRowVersion(call.rowVersion, "call version"),
			visitDate: call.visitDate,
			status: call.status,
			householdParticipantId,
			householdName,
			households: Object.freeze(callHouseholds),
			visitors: Object.freeze(visitors),
			notes: cleanMultilineText(call.notes ?? null, "call notes", SHEPHERDING_MAX_NOTES_CHARS, true),
		});
	});
	const households = raw.households.map((h) => {
		if (!h || typeof h !== "object" || Array.isArray(h)) throw new Error("Invalid household.");
		const id = boundedCleanSingleLine(h.id, "household id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid household ID.");
		return Object.freeze({
			id,
			displayName: boundedCleanSingleLine(h.displayName, "household name", PERSON_NAME_LIMIT),
			firstName: cleanOptionalSingleLine(h.firstName, "first name", PERSON_NAME_LIMIT),
			lastName: cleanOptionalSingleLine(h.lastName, "last name", PERSON_NAME_LIMIT),
			groupName: cleanOptionalSingleLine(h.groupName, "group name", 120),
			familyId: h.familyId ? boundedCleanSingleLine(h.familyId, "family id", 128) : null,
			familyName: cleanOptionalSingleLine(h.familyName, "family name", PERSON_NAME_LIMIT),
		});
	});
	const visitors = raw.visitors.map((v) => {
		if (!v || typeof v !== "object" || Array.isArray(v)) throw new Error("Invalid visitor.");
		const id = boundedCleanSingleLine(v.id, "visitor id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid visitor ID.");
		return Object.freeze({
			id,
			displayName: boundedCleanSingleLine(v.displayName, "visitor name", PERSON_NAME_LIMIT),
			appointment: fsmAppointment(v.appointment),
		});
	});
	return Object.freeze({
		today: raw.today,
		from: raw.from,
		to: raw.to,
		canDelete: raw.canDelete !== false,
		calls: Object.freeze(calls),
		households: Object.freeze(households),
		visitors: Object.freeze(visitors),
	});
}

/** As WordPress says it (date_required): a call with no date can only be planned or postponed. */
const SHEPHERDING_DATE_REQUIRED_MESSAGE = "Choose the visit date before marking the call done or cancelled.";

/** Whether a call with no date (Date TBD) may have [status]: planned or postponed only. */
function shepherdingStatusAllowsTbd(status) {
	return status === "planned" || status === "postponed";
}

function compareShepherdingCalls(a, b) {
	return (a.visitDate === null ? 0 : 1) - (b.visitDate === null ? 0 : 1)
		|| String(a.visitDate || "").localeCompare(String(b.visitDate || ""))
		|| String(a.id || "").localeCompare(String(b.id || ""));
}

export function filterShepherdingCalls(calls, today, filter = "upcoming") {
	const list = Array.isArray(calls)
		? calls.filter((c) => c && (c.visitDate === null || isValidIsoDate(c.visitDate)))
		: [];
	if (filter === "completed") {
		return Object.freeze(
			list
				.filter((c) => c.status === "completed")
				.sort(
					(a, b) => String(b.visitDate || "").localeCompare(String(a.visitDate || ""))
						|| String(a.id || "").localeCompare(String(b.id || ""))
				)
		);
	}
	if (filter === "past") {
		return Object.freeze(
			list.filter((c) => c.visitDate !== null && c.visitDate < today).sort((a, b) => b.visitDate.localeCompare(a.visitDate))
		);
	}
	if (filter === "all") {
		return Object.freeze([...list].sort(compareShepherdingCalls));
	}
	return Object.freeze(
		list.filter((c) => c.status !== "completed" && (c.visitDate === null || c.visitDate >= today)).sort(compareShepherdingCalls)
	);
}

/** Validate & build PUT /shepherding-calls body. */
export function buildShepherdingCallSavePayload(draft, original = null, bundle = null) {
	const isTbd = Boolean(draft.dateTbd) || draft.visitDate === null;
	const visitDate = isTbd ? null : draft.visitDate;
	if (!isTbd && !isValidIsoDate(visitDate)) return { error: "Choose the date of the visit or tick Date TBD.", field: "visitDate", payload: null };
	const origDate = original ? (original.visitDate ?? null) : undefined;
	const dateChanged = !original || visitDate !== origDate;
	if (!isTbd && dateChanged && bundle && (visitDate < bundle.from || visitDate > bundle.to)) {
		return { error: "Choose a visit date between a year ago and 180 days ahead.", field: "visitDate", payload: null };
	}
	const rawHouseholds = Array.isArray(draft.householdIds) && draft.householdIds.length > 0
		? draft.householdIds
		: (draft.householdParticipantId ? [draft.householdParticipantId] : []);
	const householdIds = [...new Set(rawHouseholds.filter(Boolean))];
	if (householdIds.length === 0) return { error: "Choose at least one publisher or family to visit.", field: "householdIds", payload: null };
	if (householdIds.length > SHEPHERDING_MAX_HOUSEHOLDS) {
		return { error: `Choose up to ${SHEPHERDING_MAX_HOUSEHOLDS} publishers.`, field: "householdIds", payload: null };
	}
	const visitorIds = [...new Set((draft.visitorIds || []).filter(Boolean))];
	const origVisitorSet = new Set((original?.visitors || []).map((v) => v.participantId));
	const visitorListChanged = !original || visitorIds.length !== origVisitorSet.size || visitorIds.some((id) => !origVisitorSet.has(id));
	// As WordPress counts them: only when the list itself changes, so a call saved before two
	// were required (one to six brothers) can still be moved to another date or to Date TBD.
	if (visitorListChanged && visitorIds.length !== SHEPHERDING_VISITORS) return { error: "Choose two visiting brothers.", field: "visitorIds", payload: null };
	if (householdIds.some((id) => visitorIds.includes(id))) {
		return { error: "A publisher being visited can’t also be one of the brothers going.", field: "visitorIds", related: ["householdIds"], payload: null };
	}
	const appointments = new Map();
	for (const v of original?.visitors || []) appointments.set(v.participantId, v.appointment);
	for (const v of bundle?.visitors || []) appointments.set(v.id, v.appointment);
	// The elder rule, as WordPress checks it: when the visitors or the date change (to TBD too).
	if ((visitorListChanged || dateChanged) && !visitorIds.some((id) => appointments.get(id) === "elder")) {
		return { error: "At least one visiting brother must be an elder.", field: "visitorIds", payload: null };
	}
	const notes = (draft.notes || "").trim();
	if (charLength(notes) > SHEPHERDING_MAX_NOTES_CHARS) {
		return { error: `The notes can be up to ${SHEPHERDING_MAX_NOTES_CHARS} characters.`, field: "notes", payload: null };
	}
	const status = SHEPHERDING_STATUSES.includes(draft.status) ? draft.status : "planned";
	if (visitDate === null && !shepherdingStatusAllowsTbd(status)) {
		return { error: SHEPHERDING_DATE_REQUIRED_MESSAGE, field: "visitDate", related: ["status"], payload: null };
	}
	if (!original) {
		return {
			error: null,
			payload: {
				visitDate,
				householdParticipantIds: householdIds,
				status,
				visitorParticipantIds: visitorIds,
				notes,
			},
		};
	}
	const payload = { id: original.id, rowVersion: original.rowVersion };
	let changed = false;
	if (visitDate !== origDate) {
		payload.visitDate = visitDate;
		changed = true;
	}
	const origHouseholds = Array.isArray(original.households) && original.households.length > 0
		? original.households.map((h) => h.participantId)
		: (original.householdParticipantId ? [original.householdParticipantId] : []);
	const origHouseholdSet = new Set(origHouseholds);
	if (householdIds.length !== origHouseholdSet.size || householdIds.some((id) => !origHouseholdSet.has(id))) {
		payload.householdParticipantIds = householdIds;
		changed = true;
	}
	if (status !== original.status) {
		payload.status = status;
		changed = true;
	}
	if (visitorIds.length !== origVisitorSet.size || visitorIds.some((id) => !origVisitorSet.has(id))) {
		payload.visitorParticipantIds = visitorIds;
		changed = true;
	}
	if (notes !== (original.notes || "").trim()) {
		payload.notes = notes || null;
		changed = true;
	}
	return { error: null, payload: changed ? payload : null };
}

const GROUP_VISITS_MAX_SPAN_DAYS = 7;
const GROUP_VISITS_MAX_VISITS = 400;

export function suggestedGroupVisitStart(todayIso) {
	if (!isValidIsoDate(todayIso)) return todayIso;
	const diff = (6 - isoWeekday(todayIso) + 7) % 7;
	return shiftIsoDate(todayIso, diff);
}

export function suggestedGroupVisitEnd(startIso) {
	if (!isValidIsoDate(startIso)) return startIso;
	return isoWeekday(startIso) === 6 ? shiftIsoDate(startIso, 1) : startIso;
}

/** Parse GET /group-visits response. */
export function parseGroupVisitsBundle(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid group visits response.");
	if (!isValidIsoDate(raw.today) || !isValidIsoDate(raw.from) || !isValidIsoDate(raw.to) || raw.from > raw.to) {
		throw new Error("Invalid group visits date range.");
	}
	if (!Array.isArray(raw.groups) || !Array.isArray(raw.visits)) throw new Error("Invalid group visits collections.");
	if (raw.visits.length > GROUP_VISITS_MAX_VISITS) throw new Error("Too many group visits.");
	const groups = raw.groups.map((g) => {
		if (!g || typeof g !== "object" || Array.isArray(g)) throw new Error("Invalid group.");
		return Object.freeze({
			id: fsmIntId(g.id, "group id"),
			name: boundedCleanSingleLine(g.name, "group name", 120),
		});
	});
	const visits = raw.visits.map((visit) => {
		if (!visit || typeof visit !== "object" || Array.isArray(visit)) throw new Error("Invalid group visit.");
		const id = boundedCleanSingleLine(visit.id, "visit id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid group visit ID.");
		if (!isValidIsoDate(visit.startDate) || !isValidIsoDate(visit.endDate) || visit.endDate < visit.startDate) {
			throw new Error("Invalid group visit dates.");
		}
		if (!SHEPHERDING_STATUSES.includes(visit.status)) throw new Error("Invalid group visit status.");
		return Object.freeze({
			id,
			rowVersion: fsmRowVersion(visit.rowVersion, "visit version"),
			groupId: fsmIntId(visit.groupId, "visit group id"),
			groupName: boundedCleanSingleLine(visit.groupName, "visit group name", 120),
			startDate: visit.startDate,
			endDate: visit.endDate,
			status: visit.status,
			notes: cleanMultilineText(visit.notes ?? null, "visit notes", SHEPHERDING_MAX_NOTES_CHARS, true),
		});
	});
	return Object.freeze({
		today: raw.today,
		from: raw.from,
		to: raw.to,
		groups: Object.freeze(groups),
		visits: Object.freeze(visits),
	});
}

export function filterGroupVisits(visits, today, filter = "upcoming") {
	const list = Array.isArray(visits) ? visits.filter((v) => v && isValidIsoDate(v.startDate) && isValidIsoDate(v.endDate)) : [];
	if (filter === "past") {
		return Object.freeze(list.filter((v) => v.endDate < today).sort((a, b) => b.startDate.localeCompare(a.startDate)));
	}
	if (filter === "all") {
		return Object.freeze([...list].sort((a, b) => a.startDate.localeCompare(b.startDate)));
	}
	return Object.freeze(list.filter((v) => v.endDate >= today).sort((a, b) => a.startDate.localeCompare(b.startDate)));
}

/** Validate & build PUT /group-visits body. */
export function buildGroupVisitSavePayload(draft, original = null, bundle = null) {
	if (!Number.isSafeInteger(draft.groupId) || draft.groupId < 1) return { error: "Choose the field service group to visit.", payload: null };
	if (!isValidIsoDate(draft.startDate)) return { error: "Choose the start date of the visit.", payload: null };
	if (!isValidIsoDate(draft.endDate)) return { error: "Choose the end date of the visit.", payload: null };
	if (draft.endDate < draft.startDate) return { error: "The end date must not be before the start date.", payload: null };
	const [sy, sm, sd] = draft.startDate.split("-").map(Number);
	const [ey, em, ed] = draft.endDate.split("-").map(Number);
	const spanDays = Math.round((Date.UTC(ey, em - 1, ed) - Date.UTC(sy, sm - 1, sd)) / 86400000) + 1;
	if (spanDays > GROUP_VISITS_MAX_SPAN_DAYS) return { error: `A group visit can span at most ${GROUP_VISITS_MAX_SPAN_DAYS} days.`, payload: null };
	const datesChanged = !original || draft.startDate !== original.startDate || draft.endDate !== original.endDate;
	if (datesChanged && bundle && (draft.startDate < bundle.from || draft.endDate > bundle.to)) {
		return { error: "Choose dates within the allowed scheduling window.", payload: null };
	}
	const notes = (draft.notes || "").trim();
	if (charLength(notes) > SHEPHERDING_MAX_NOTES_CHARS) {
		return { error: `The notes can be up to ${SHEPHERDING_MAX_NOTES_CHARS} characters.`, payload: null };
	}
	const status = SHEPHERDING_STATUSES.includes(draft.status) ? draft.status : "planned";
	if (!original) {
		return {
			error: null,
			payload: {
				groupId: draft.groupId,
				startDate: draft.startDate,
				endDate: draft.endDate,
				status,
				notes,
			},
		};
	}
	const payload = { id: original.id, rowVersion: original.rowVersion };
	let changed = false;
	if (draft.groupId !== original.groupId) {
		payload.groupId = draft.groupId;
		changed = true;
	}
	if (draft.startDate !== original.startDate) {
		payload.startDate = draft.startDate;
		changed = true;
	}
	if (draft.endDate !== original.endDate) {
		payload.endDate = draft.endDate;
		changed = true;
	}
	if (status !== original.status) {
		payload.status = status;
		changed = true;
	}
	if (notes !== (original.notes || "").trim()) {
		payload.notes = notes || null;
		changed = true;
	}
	return { error: null, payload: changed ? payload : null };
}

/** Parse POST /group-visits/generate response. */
export function parseGroupVisitsGenerateResponse(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid group visit preview.");
	const visits = (Array.isArray(raw.visits) ? raw.visits : []).map((v) => Object.freeze({
		groupId: fsmIntId(v.groupId, "visit group"),
		groupName: boundedCleanSingleLine(v.groupName, "group name", 120),
		startDate: isValidIsoDate(v.startDate) ? v.startDate : "",
		endDate: isValidIsoDate(v.endDate) ? v.endDate : "",
		status: typeof v.status === "string" ? v.status : "planned",
	}));
	const skippedEvents = (Array.isArray(raw.skippedEvents) ? raw.skippedEvents : []).map((e) => Object.freeze({
		date: isValidIsoDate(e.date) ? e.date : "",
		label: cleanOptionalSingleLine(e.label, "event label", 200) || "Congregation event",
		type: cleanOptionalSingleLine(e.type, "event type", 60) || "event",
	}));
	const alreadyPlanned = (Array.isArray(raw.alreadyPlanned) ? raw.alreadyPlanned : []).map((v) => Object.freeze({
		groupId: fsmIntId(v.groupId, "planned group"),
		groupName: boundedCleanSingleLine(v.groupName, "group name", 120),
		startDate: isValidIsoDate(v.startDate) ? v.startDate : "",
		endDate: isValidIsoDate(v.endDate) ? v.endDate : "",
		status: typeof v.status === "string" ? v.status : "planned",
	}));
	return Object.freeze({
		saved: raw.saved === true,
		visits: Object.freeze(visits),
		skippedEvents: Object.freeze(skippedEvents),
		alreadyPlanned: Object.freeze(alreadyPlanned),
	});
}

/* ---------------- Connect links & two-step confirmation ------------ */

const CONNECT_LINK_STATUSES = new Set(["waiting", "used", "revoked", "expired"]);
const MAX_CONNECT_LINK_PEOPLE = 2000;
const MAX_CONNECT_LINKS = 200;

/** Parse GET /connect-links and POST /connect-links/{id}/revoke response. */
export function parseConnectLinksOverview(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid connect links response.");
	if (!Array.isArray(raw.people) || !Array.isArray(raw.links)) throw new Error("Invalid connect links payload.");
	if (raw.people.length > MAX_CONNECT_LINK_PEOPLE) throw new Error("Too many publishers listed.");
	if (raw.links.length > MAX_CONNECT_LINKS) throw new Error("Too many connect links.");
	const people = raw.people.map((person) => {
		if (!person || typeof person !== "object" || Array.isArray(person)) throw new Error("Invalid connect link person.");
		const id = boundedCleanSingleLine(person.id, "participant id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid participant ID.");
		const kind = connectKind(person.kind);
		// Plugin 0.1.230 says whether this device may connect each person. Missing (an older
		// plugin) is yes; anything but a plain true is no. WordPress refuses whatever is shown.
		const available = !Object.prototype.hasOwnProperty.call(person, "available") || person.available === true;
		return Object.freeze({
			id,
			displayName: boundedCleanSingleLine(person.displayName, "display name", PERSON_NAME_LIMIT),
			groupLabel: cleanOptionalSingleLine(person.groupLabel, "group label", 120) || "",
			kind,
			roleLabel: kind === "administrator" ? connectShownText(person.roleLabel, CONNECT_ROLE_LABEL_LIMIT) : null,
			available,
			reason: available ? null : connectShownText(person.reason, CONNECT_REASON_LIMIT),
		});
	});
	const links = raw.links.map((link) => {
		if (!link || typeof link !== "object" || Array.isArray(link)) throw new Error("Invalid connect link.");
		const id = boundedCleanSingleLine(link.id, "connect link id", 128);
		if (!ID_PATTERN.test(id)) throw new Error("Invalid connect link ID.");
		if (!CONNECT_LINK_STATUSES.has(link.status)) throw new Error("Invalid connect link status.");
		const participantId = link.participantId ? boundedCleanSingleLine(link.participantId, "participant id", 128) : "";
		const kind = connectKind(link.kind);
		return Object.freeze({
			id,
			participantId,
			participantName: boundedCleanSingleLine(link.participantName, "participant name", PERSON_NAME_LIMIT),
			groupLabel: cleanOptionalSingleLine(link.groupLabel, "group label", 120) || "",
			createdByName: cleanOptionalSingleLine(link.createdByName, "created by", ACCOUNT_NAME_LIMIT),
			createdAt: cleanOptionalSingleLine(link.createdAt, "created time", 32) || "",
			expiresAt: boundedCleanSingleLine(link.expiresAt, "expiry time", 32),
			usedAt: cleanOptionalSingleLine(link.usedAt, "used time", 32),
			revokedAt: cleanOptionalSingleLine(link.revokedAt, "revoked time", 32),
			revokedByName: cleanOptionalSingleLine(link.revokedByName, "revoked by", ACCOUNT_NAME_LIMIT),
			status: link.status,
			// Plugin 0.1.230 says which app each is for (a missing one is an Android link) and
			// whose it is (a missing kind is a publisher's, as older plugins make no other).
			clientType: connectClientType(link.clientType),
			kind,
			roleLabel: kind === "administrator" ? connectShownText(link.roleLabel, CONNECT_ROLE_LABEL_LIMIT) : null,
		});
	});
	return Object.freeze({
		people: Object.freeze(people),
		links: Object.freeze(links),
		// Whether the site can serve the iPhone/iPad web app: only a plain true offers codes.
		webCodes: raw.webCodes === true,
		// Saying it at all, true or false, is what tells a plugin that decides the kind from the
		// person and takes clientType (0.1.230 and later) from an older one, which refuses that key.
		decidesKind: typeof raw.webCodes === "boolean",
	});
}

const CONNECT_ROLE_LABEL_LIMIT = 64;
const CONNECT_REASON_LIMIT = 300;
const CONNECT_URL_LIMIT = 1024;
const WEB_CODE_PATTERN = /^[0-9A-HJKMNP-TV-Z]{12}$/;
const CREATED_LINK_KEYS = Object.freeze(["id", "url", "expiresAt", "participantName"]);
const CREATED_WEB_CODE_KEYS = Object.freeze(["id", "clientType", "code", "appUrl", "expiresAt", "participantName"]);

/**
 * What a person or a listed link connects as (plugin 0.1.230): a missing or null kind is a
 * publisher's, as older plugins make no other; one from a newer plugin is "other". Never fails
 * the list.
 */
function connectKind(value) {
	if (value === undefined || value === null) return "publisher";
	return value === "publisher" || value === "administrator" ? value : "other";
}

/** Which app a listed link or code is for: a missing one is an Android link, an unknown one "other". */
function connectClientType(value) {
	if (value === undefined || value === null) return "android";
	return value === "android" || value === "web" ? value : "other";
}

/**
 * A short text WordPress adds to the list for showing only (an administrator's role, why
 * someone can't be chosen). Unreadable text is left out rather than failing the list, which is
 * also the answer to a revoke.
 */
function connectShownText(value, maximum) {
	try {
		return cleanOptionalSingleLine(value, "connect text", maximum);
	} catch {
		return null;
	}
}

/** Whether [raw] holds exactly [keys], no more and no fewer. */
function hasExactlyKeys(raw, keys) {
	const present = Object.keys(raw);
	return present.length === keys.length && keys.every((key) => Object.prototype.hasOwnProperty.call(raw, key));
}

/**
 * The link POST /connect-links made for {participantId, clientType: "android"} (plugin 0.1.230),
 * read exactly as Android's JsonCodec reads it: a link's four keys, clientType "android" and
 * kind "publisher" (contracts/fixtures/mobile-connect-links-v1.json, combined.createdPublisherLink).
 * This web app makes publishers' links only, so an administrator's answer is not one it reads.
 * Its address is checked by the caller against this site (connectLinkOnSite).
 */
export function parseCreatedPublisherLink(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid created connect link.");
	if (!hasExactlyKeys(raw, [...CREATED_LINK_KEYS, "clientType", "kind"]) || raw.clientType !== "android" || raw.kind !== "publisher") {
		throw new Error("Invalid created connect link.");
	}
	if (typeof raw.expiresAt !== "string" || !CREDENTIAL_TIME_PATTERN.test(raw.expiresAt)) throw new Error("Invalid connect link expiry.");
	if (typeof raw.url !== "string" || raw.url.length > CONNECT_URL_LIMIT) throw new Error("Invalid connect link URL.");
	const link = parseCreatedConnectLink({ id: raw.id, url: raw.url, expiresAt: raw.expiresAt, participantName: raw.participantName });
	return Object.freeze({ ...link, clientType: "android", kind: "publisher", roleLabel: null });
}

/**
 * The iPhone/iPad web app code POST /connect-links made for {participantId, clientType: "web"}
 * (plugin 0.1.230), read exactly: createdWeb's keys, clientType "web" and kind "publisher".
 * The code is 12 Crockford characters. Its address is checked by the caller against this site
 * (webAppAddressOnSite).
 */
export function parseCreatedWebCode(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid one-time code.");
	if (!hasExactlyKeys(raw, [...CREATED_WEB_CODE_KEYS, "kind"]) || raw.clientType !== "web" || raw.kind !== "publisher") {
		throw new Error("Invalid one-time code.");
	}
	const id = boundedCleanSingleLine(raw.id, "one-time code id", 128);
	if (!ID_PATTERN.test(id)) throw new Error("Invalid one-time code ID.");
	if (typeof raw.code !== "string" || !WEB_CODE_PATTERN.test(raw.code)) throw new Error("Invalid one-time code.");
	if (typeof raw.appUrl !== "string" || raw.appUrl.length > CONNECT_URL_LIMIT) throw new Error("Invalid web app address.");
	let address;
	try {
		address = new URL(raw.appUrl);
	} catch {
		throw new Error("Invalid web app address.");
	}
	if (address.protocol !== "https:") throw new Error("The web app address must use HTTPS.");
	if (typeof raw.expiresAt !== "string" || !CREDENTIAL_TIME_PATTERN.test(raw.expiresAt)) throw new Error("Invalid one-time code expiry.");
	return Object.freeze({
		id,
		clientType: "web",
		kind: "publisher",
		roleLabel: null,
		code: raw.code,
		appUrl: raw.appUrl,
		expiresAt: raw.expiresAt,
		participantName: boundedCleanSingleLine(raw.participantName, "participant name", PERSON_NAME_LIMIT),
	});
}

/**
 * Whether a publisher's connect link leads back to this site, as Android checks it: an HTTPS
 * link to the connect page on the same origin as [restRoot], whose fragment holds exactly a
 * code (c) and the mobile REST path (r), and that path is [restRoot]'s. A link with any other
 * marker (an administrator's m=a among them) is not a publisher's link.
 */
export function connectLinkOnSite(url, restRoot) {
	if (typeof url !== "string" || url.length > CONNECT_URL_LIMIT || /\s/.test(url) || CONTROL_PATTERN.test(url)) return false;
	let link;
	let root;
	try {
		link = new URL(url);
		root = new URL(String(restRoot));
	} catch {
		return false;
	}
	if (link.protocol !== "https:" || root.protocol !== "https:" || link.username || link.password) return false;
	if (link.origin !== root.origin || !/\/clm\/connect\/?$/.test(link.pathname)) return false;
	const values = new Map();
	for (const part of link.hash.replace(/^#/, "").split("&")) {
		const index = part.indexOf("=");
		if (index <= 0) return false;
		const name = part.slice(0, index);
		const value = part.slice(index + 1);
		// Encoded values never carry "+", so a "+" is a changed link, not a space.
		if (values.has(name) || value.includes("+")) return false;
		try {
			values.set(name, decodeURIComponent(value));
		} catch {
			return false;
		}
	}
	if (values.size !== 2 || !values.has("c") || !values.has("r")) return false;
	if (!/^[A-Za-z0-9_-]{16,128}$/.test(values.get("c"))) return false;
	const restPath = values.get("r");
	if (!restPath.startsWith("/") || restPath.startsWith("//")) return false;
	const trimmed = (path) => path.replace(/\/+$/, "");
	return trimmed(restPath) === trimmed(root.pathname);
}

/**
 * Whether a new code's web app address is on this site: HTTPS, no user name or fragment, on the
 * same origin as [restRoot]. A code for another site is never shown.
 */
export function webAppAddressOnSite(appUrl, restRoot) {
	if (typeof appUrl !== "string" || appUrl.length > CONNECT_URL_LIMIT || /\s/.test(appUrl) || CONTROL_PATTERN.test(appUrl)) return false;
	let address;
	let root;
	try {
		address = new URL(appUrl);
		root = new URL(String(restRoot));
	} catch {
		return false;
	}
	return address.protocol === "https:" && root.protocol === "https:" && !address.username && !address.password &&
		address.hash === "" && !appUrl.includes("#") && address.origin === root.origin;
}

/** A 12-character web app code as people read and type it: "7KQ4-M9X2-B6TD". */
export function groupedWebCode(code) {
	const text = String(code || "");
	return WEB_CODE_PATTERN.test(text) ? text.match(/.{4}/g).join("-") : text;
}

/**
 * What goes with an iPhone/iPad web app code, shared or copied: how to connect, the address and
 * the code, exactly as WordPress's "Copy address and code" words it
 * (contracts/fixtures/mobile-connect-links-v1.json, iphoneShareText). The web app's code box reads
 * the code from the "Connection code:" line (as well as the "One-time code:" line of the Android
 * app's message and of older ones), which no other line has.
 */
export function webCodeShareText(created) {
	return "Open the address below in Safari on your iPhone or iPad. Tap Share, then Add to Home Screen. " +
		"Open Cong. Assistant from your Home Screen and enter the code. Or copy this message, press and hold in the code box and tap Paste." +
		`\n\nWeb app address: ${created.appUrl}\nConnection code: ${groupedWebCode(created.code)}\n\nIt works once and expires in 24 hours.`;
}

/** Parse POST /connect-links (201) response holding the one-time HTTPS URL. */
export function parseCreatedConnectLink(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid created connect link.");
	const id = boundedCleanSingleLine(raw.id, "connect link id", 128);
	if (!ID_PATTERN.test(id)) throw new Error("Invalid connect link ID.");
	const url = boundedCleanSingleLine(raw.url, "connect link url", 1000);
	let parsedUrl;
	try {
		parsedUrl = new URL(url);
	} catch {
		throw new Error("Invalid connect link URL.");
	}
	if (parsedUrl.protocol !== "https:") throw new Error("Connect link must use HTTPS.");
	return Object.freeze({
		id,
		url,
		expiresAt: boundedCleanSingleLine(raw.expiresAt, "expiry time", 32),
		participantName: boundedCleanSingleLine(raw.participantName, "participant name", PERSON_NAME_LIMIT),
	});
}

const REVOKE_APOSTROPHES = /[\u2018\u2019\u201A\u201B\u02BC\u02B9\u0060\u00B4\u2032\uFF07]/g;
const REVOKE_DASHES = /[\u2010\u2011\u2012\u2013\u2014\u2015\u2212\uFE63\uFF0D]/g;
const REVOKE_FORMAT = /[\u00AD\u200B-\u200F\u202A-\u202E\u2060\u2066-\u2069\uFEFF]/g;
const REVOKE_COMBINING = /\p{M}+/gu;

function comparableRevokeName(value) {
	if (typeof value !== "string") return "";
	return value
		.replace(REVOKE_FORMAT, "")
		.replace(REVOKE_APOSTROPHES, "'")
		.replace(REVOKE_DASHES, "-")
		.normalize("NFKD")
		.replace(REVOKE_COMBINING, "")
		.toLowerCase()
		.trim()
		.split(/[\s\u00A0\u2000-\u200A\u202F\u205F\u3000]+/)
		.filter(Boolean)
		.join(" ");
}

/** Case/accent/whitespace-insensitive name check matching Android RevokeConfirmation.kt. */
export function revokeNameMatches(typed, expected) {
	const target = comparableRevokeName(expected);
	return target !== "" && comparableRevokeName(typed) === target;
}

const APP_CONNECTIONS_CONTRACT_VERSION = 1;
const MAX_APP_CONNECTIONS = 500;
const APP_CONNECTION_STATUSES = new Set(["connected", "inactive", "expired", "revoked"]);
const APP_CONNECTION_DEVICE_NAME_LIMIT = 120;
const APP_CONNECTION_ACCOUNT_NAME_LIMIT = 250;

function parseAppConnection(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) return null;
	const id = boundedCleanSingleLine(raw.id, "device id", 128);
	if (!ID_PATTERN.test(id)) return null;
	if (raw.mode !== "admin" && raw.mode !== "participant") return null;
	const platform = boundedCleanSingleLine(raw.platform, "device platform", 32);
	const deviceName = boundedCleanSingleLine(raw.deviceName, "device name", APP_CONNECTION_DEVICE_NAME_LIMIT, true);
	const participantName = cleanOptionalSingleLine(raw.participantName, "participant name", PERSON_NAME_LIMIT);
	const ownerName = cleanOptionalSingleLine(raw.ownerName, "owner name", APP_CONNECTION_ACCOUNT_NAME_LIMIT);
	const pairedByName = cleanOptionalSingleLine(raw.pairedByName, "paired by name", APP_CONNECTION_ACCOUNT_NAME_LIMIT);
	let lastSeenAt = null;
	if (raw.lastSeenAt !== null && raw.lastSeenAt !== undefined) {
		if (typeof raw.lastSeenAt !== "string" || !CREDENTIAL_TIME_PATTERN.test(raw.lastSeenAt)) return null;
		lastSeenAt = raw.lastSeenAt;
	}
	if (typeof raw.connectionStatus !== "string" || !APP_CONNECTION_STATUSES.has(raw.connectionStatus)) return null;
	if (typeof raw.thisDevice !== "boolean") return null;
	return Object.freeze({
		id,
		mode: raw.mode,
		platform,
		deviceName,
		participantName,
		ownerName,
		pairedByName,
		lastSeenAt,
		connectionStatus: raw.connectionStatus,
		thisDevice: raw.thisDevice,
	});
}

/**
 * Parse GET /clm-mobile/v1/devices and POST /clm-mobile/v1/devices/{id}/revoke
 * responses matching contracts/fixtures/mobile-app-connections-v1.json.
 */
export function parseAppConnections(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid connected devices response.");
	}
	if (raw.contractVersion !== APP_CONNECTIONS_CONTRACT_VERSION) {
		throw new Error("Unsupported connected devices contract.");
	}
	if (!Array.isArray(raw.devices)) {
		throw new Error("Missing connected devices list.");
	}
	if (raw.devices.length > MAX_APP_CONNECTIONS) {
		throw new Error("Too many connected devices.");
	}
	const devices = [];
	const seenIds = new Set();
	let thisDeviceCount = 0;
	for (const entry of raw.devices) {
		let parsed = null;
		try {
			parsed = parseAppConnection(entry);
		} catch {
			parsed = null;
		}
		if (!parsed) continue;
		if (seenIds.has(parsed.id)) {
			throw new Error("Duplicate connected device.");
		}
		seenIds.add(parsed.id);
		if (parsed.thisDevice) thisDeviceCount += 1;
		devices.push(parsed);
	}
	if (thisDeviceCount > 1) {
		throw new Error("More than one connected device is marked as this device.");
	}
	return Object.freeze({
		contractVersion: APP_CONNECTIONS_CONTRACT_VERSION,
		devices: Object.freeze(devices),
	});
}

/* ------------------------------------------------------------------ */
/* PR 3 Parity Helpers (Self Emergency Info, Admin Self Reports,      */
/* Public Talks Programme & Autofill) — since plugin 0.1.229.         */
/* ------------------------------------------------------------------ */

/**
 * The family emergency form's boxes and WordPress's rules for them
 * (Emergency::overseer_payload): the label both web apps show, the most
 * characters WordPress keeps, and whether it must be filled in.
 */
export const SELF_EMERGENCY_FIELDS = Object.freeze({
	contactName: Object.freeze({ label: "Family contact name", max: 120, required: true }),
	contactPhone: Object.freeze({ label: "Family contact phone", max: 40, required: true }),
	contactEmail: Object.freeze({ label: "Family contact email", max: 254, email: true }),
	emergencyContactName: Object.freeze({ label: "Emergency contact name", max: 120, required: true }),
	emergencyContactRelationship: Object.freeze({ label: "Relationship", max: 80 }),
	emergencyContactPhone: Object.freeze({ label: "Emergency contact phone", max: 40, required: true }),
	emergencyContactEmail: Object.freeze({ label: "Emergency contact email", max: 254, email: true }),
	additionalNotes: Object.freeze({ label: "Additional notes", max: 2000, multiline: true }),
});

/** Each address's boxes (Current address, Emergency contact address), in the forms' order. */
export const SELF_EMERGENCY_ADDRESS_FIELDS = Object.freeze([
	Object.freeze({ key: "line1", label: "Street address", max: 160, required: true }),
	Object.freeze({ key: "line2", label: "Address line 2", max: 160 }),
	Object.freeze({ key: "unit", label: "Unit / apartment", max: 80 }),
	Object.freeze({ key: "suburb", label: "Suburb", max: 80 }),
	Object.freeze({ key: "city", label: "City / town", max: 80, required: true }),
	Object.freeze({ key: "province", label: "Province / state", max: 80 }),
	Object.freeze({ key: "postalCode", label: "Postal code", max: 20 }),
	Object.freeze({ key: "country", label: "Country", max: 80, required: true }),
]);

function parseEmergencyAddressBlock(raw, field) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error(`Invalid emergency ${field}.`);
	}
	const optText = (val, label, max) => (val === null || val === undefined ? null : cleanOptionalSingleLine(val, `${field} ${label}`, max));
	return Object.freeze({
		line1: cleanOptionalSingleLine(raw.line1, `${field} line 1`, 200) || "",
		line2: optText(raw.line2, "line 2", 200),
		unit: optText(raw.unit, "unit", 80),
		suburb: optText(raw.suburb, "suburb", 120),
		city: optText(raw.city, "city", 120),
		province: optText(raw.province, "province", 120),
		postalCode: optText(raw.postalCode, "postal code", 40),
		country: optText(raw.country, "country", 120),
		latitude: typeof raw.latitude === "number" && Number.isFinite(raw.latitude) ? raw.latitude : null,
		longitude: typeof raw.longitude === "number" && Number.isFinite(raw.longitude) ? raw.longitude : null,
	});
}

/** Parse GET/PUT /self-emergency-info response (contracts/fixtures/mobile-self-emergency-info-v1.json). */
export function parseSelfEmergencyInfo(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid self emergency info response.");
	}
	const hasFamily = raw.hasFamily === true;
	const canEdit = raw.canEdit === true;
	const hasRecord = raw.hasRecord === true;
	const familyId = raw.familyId ? boundedCleanSingleLine(raw.familyId, "family id", 128) : null;
	const familyName = cleanOptionalSingleLine(raw.familyName, "family name", 160);
	const updatedAt = cleanOptionalSingleLine(raw.updatedAt, "updated timestamp", 32);
	let payload = null;
	if (raw.payload && typeof raw.payload === "object" && !Array.isArray(raw.payload)) {
		const p = raw.payload;
		payload = Object.freeze({
			contactName: cleanOptionalSingleLine(p.contactName, "contact name", 160) || "",
			contactPhone: cleanOptionalSingleLine(p.contactPhone, "contact phone", 80) || "",
			contactEmail: cleanOptionalSingleLine(p.contactEmail, "contact email", SELF_EMERGENCY_FIELDS.contactEmail.max) || "",
			currentAddress: parseEmergencyAddressBlock(p.currentAddress || {}, "current address"),
			emergencyContactName: cleanOptionalSingleLine(p.emergencyContactName, "emergency contact name", 160) || "",
			emergencyContactRelationship: cleanOptionalSingleLine(p.emergencyContactRelationship, "emergency contact relationship", 120) || "",
			emergencyContactPhone: cleanOptionalSingleLine(p.emergencyContactPhone, "emergency contact phone", 80) || "",
			emergencyContactEmail: cleanOptionalSingleLine(p.emergencyContactEmail, "emergency contact email", SELF_EMERGENCY_FIELDS.emergencyContactEmail.max) || "",
			emergencyAddress: parseEmergencyAddressBlock(p.emergencyAddress || {}, "emergency address"),
			additionalNotes: cleanMultilineText(p.additionalNotes ?? null, "additional notes", 2000, true) || "",
		});
	}
	return Object.freeze({
		familyId,
		familyName,
		hasFamily,
		canEdit,
		hasRecord,
		payload,
		updatedAt,
	});
}

function buildEmergencyAddressInput(draftAddr, origAddr) {
	const line1 = String(draftAddr?.line1 || "").trim();
	const line2 = String(draftAddr?.line2 || "").trim() || null;
	const unit = String(draftAddr?.unit || "").trim() || null;
	const suburb = String(draftAddr?.suburb || "").trim() || null;
	const city = String(draftAddr?.city || "").trim() || null;
	const province = String(draftAddr?.province || "").trim() || null;
	const postalCode = String(draftAddr?.postalCode || "").trim() || null;
	const country = String(draftAddr?.country || "").trim() || null;
	const sameGeo = origAddr
		&& line1 === (origAddr.line1 || "")
		&& line2 === (origAddr.line2 || null)
		&& suburb === (origAddr.suburb || null)
		&& city === (origAddr.city || null)
		&& postalCode === (origAddr.postalCode || null);
	return {
		line1,
		line2,
		unit,
		suburb,
		city,
		province,
		postalCode,
		country,
		latitude: sameGeo ? (origAddr.latitude ?? null) : null,
		longitude: sameGeo ? (origAddr.longitude ?? null) : null,
	};
}

/** WordPress's is_email(), so an address it would refuse is named here, not as "Email address is invalid.". */
function isWordPressEmail(value) {
	const at = value.indexOf("@", 1);
	if (value.length < 6 || at < 0) return false;
	const domain = value.slice(at + 1);
	const subs = domain.split(".");
	return /^[a-zA-Z0-9!#$%&'*+/=?^_`{|}~.-]+$/.test(value.slice(0, at))
		&& !/\.{2,}/.test(domain)
		&& subs.length > 1
		&& subs.every((sub) => /^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/i.test(sub));
}

const WORDPRESS_HTML_ESCAPES = Object.freeze({ "&": "&amp;", "<": "&lt;", "\"": "&quot;", "'": "&#039;" });

/** PHP's trim(), for what is left once the marks are gone: spaces, tabs and line breaks. */
function phpTrim(text) {
	return text.replace(/^[\t\n\r ]+|[\t\n\r ]+$/g, "");
}

/**
 * A box's text as the builder sends it and WordPress keeps it (Input::text(), or for the notes
 * Input::textarea(), with sanitize_text_field() or sanitize_textarea_field()): without the
 * invisible marks; a "<" with no ">" before the next "<" escaped as HTML, so it becomes "&lt;"
 * and an "&" or quote after it is escaped too (an "&" always, though WordPress leaves a real
 * entity be); on one line, each run of spaces as one; and each "%" with two hex digits taken
 * out. Tags, which WordPress strips, are counted as typed: never fewer characters than it keeps.
 */
function wordPressKeptText(value, multiline) {
	const sent = String(value ?? "").trim();
	// In the notes, a line or paragraph separator becomes a line break there, not a space.
	let text = withoutInvisibleMarks(multiline ? sent.replace(SEPARATOR_MARK_PATTERN, "\n") : sent);
	if (text.includes("<")) {
		text = text
			.replace(/<[^<>]*(?=<|$)/g, (part) => part.replace(/[&<"']/g, (mark) => WORDPRESS_HTML_ESCAPES[mark]))
			.replaceAll("<\n", "&lt;\n");
	}
	text = phpTrim(multiline ? text : text.replace(/[\r\n\t ]+/g, " "));
	const octet = /%[a-f0-9]{2}/i;
	if (!octet.test(text)) return text;
	for (let match = octet.exec(text); match; match = octet.exec(text)) text = text.replaceAll(match[0], "");
	return phpTrim(text.replace(/ +/g, " "));
}

/** What WordPress would refuse in one box, in the form's words; null when it takes it. */
function selfEmergencyFieldProblem(value, rule, place = "") {
	const text = wordPressKeptText(value, rule.multiline === true);
	if (text === "") return rule.required ? `Enter the ${rule.label.toLowerCase()}${place ? ` under ${place}` : ""}.` : null;
	if (Array.from(text).length > rule.max) {
		return `${place ? `${place}: ` : ""}${rule.label} can be up to ${rule.max} characters.`;
	}
	return rule.email && !isWordPressEmail(text) ? `${rule.label} is not a valid email address.` : null;
}

/**
 * Validate & build PUT /self-emergency-info body. What WordPress would refuse in a box is said
 * here first, one box at a time in the form's order, with the text as WordPress keeps it
 * (wordPressKeptText). Only a required box that is empty once WordPress strips its HTML tags
 * is left for WordPress to refuse, in its own words.
 */
export function buildSelfEmergencyInfoPayload(draft, original = null) {
	for (const [key, place] of [
		["contactName"], ["contactPhone"], ["contactEmail"], ["currentAddress", "Current address"],
		["emergencyContactName"], ["emergencyContactRelationship"], ["emergencyContactPhone"], ["emergencyContactEmail"],
		["emergencyAddress", "Emergency contact address"], ["additionalNotes"],
	]) {
		if (place) {
			for (const rule of SELF_EMERGENCY_ADDRESS_FIELDS) {
				const problem = selfEmergencyFieldProblem(draft[key]?.[rule.key], rule, place);
				if (problem) return { error: problem, field: `${key}.${rule.key}`, payload: null };
			}
		} else {
			const problem = selfEmergencyFieldProblem(draft[key], SELF_EMERGENCY_FIELDS[key]);
			if (problem) return { error: problem, field: key, payload: null };
		}
	}
	const contactName = String(draft.contactName || "").trim();
	const contactPhone = String(draft.contactPhone || "").trim();
	const origPayload = original?.payload || null;
	return {
		error: null,
		payload: {
			contactName,
			contactPhone,
			contactEmail: String(draft.contactEmail || "").trim(),
			currentAddress: buildEmergencyAddressInput(draft.currentAddress, origPayload?.currentAddress),
			emergencyContactName: String(draft.emergencyContactName || "").trim(),
			emergencyContactRelationship: String(draft.emergencyContactRelationship || "").trim(),
			emergencyContactPhone: String(draft.emergencyContactPhone || "").trim(),
			emergencyContactEmail: String(draft.emergencyContactEmail || "").trim(),
			emergencyAddress: buildEmergencyAddressInput(draft.emergencyAddress, origPayload?.emergencyAddress),
			additionalNotes: String(draft.additionalNotes || "").trim(),
			expectedUpdatedAt: original?.updatedAt || null,
		},
	};
}

/**
 * Whether the family's saved record holds the same details as the one a form was opened with, or
 * as one it sent. Its version can be new all the same: "Still up to date" gives it one and changes
 * nothing. The order of the keys, null against "", and what WordPress itself changes in what was
 * typed (wordPressKeptText, and an email address in small letters) make no difference.
 */
export function sameSelfEmergencyRecord(known, saved) {
	if (!known.hasRecord || !saved.hasRecord || !saved.canEdit || known.familyId !== saved.familyId) return false;
	const kept = (rule, value) => {
		const text = wordPressKeptText(value, rule.multiline === true);
		return rule.email ? text.toLowerCase() : text;
	};
	const same = (rules, first, second) => rules.every(([key, rule]) => kept(rule, first?.[key]) === kept(rule, second?.[key]));
	const addressRules = [...SELF_EMERGENCY_ADDRESS_FIELDS.map((rule) => [rule.key, rule]), ["latitude", {}], ["longitude", {}]];
	return same(Object.entries(SELF_EMERGENCY_FIELDS), known.payload, saved.payload)
		&& ["currentAddress", "emergencyAddress"].every((place) => same(addressRules, known.payload?.[place], saved.payload?.[place]));
}

/**
 * Why a save of the family's emergency information was not taken, under the saved record that the
 * form shows instead of what was typed; null when that could not be read and the form is as it was.
 */
export function selfEmergencyNotSavedText(saved) {
	if (!saved) return "This save did not go through. What you typed is still here. Press Save emergency info again.";
	if (!saved.canEdit) return "What you typed was not saved.";
	return saved.hasRecord
		? "The saved details were changed meanwhile, so what you typed was not saved. The form now shows the saved details. Make your changes again if they are still needed."
		: "The saved details were deleted meanwhile, so what you typed was not saved. Enter the details again if they are still needed.";
}

/** Parse GET /reports (and PUT /reports answer) against mobile-self-reports-v1.json. */
export function parseSelfReportsOverview(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) {
		throw new Error("Invalid self reports response.");
	}
	const periodsRaw = Array.isArray(raw.periods) ? raw.periods : [];
	const periods = periodsRaw
		.filter((p) => p && typeof p === "object" && Number.isSafeInteger(p.month) && Number.isSafeInteger(p.year))
		.map((p) => Object.freeze({ month: p.month, year: p.year }));
	if (!Array.isArray(raw.people)) throw new Error("Invalid self reports people list.");
	const people = raw.people.map((person) => {
		if (!person || typeof person !== "object" || Array.isArray(person)) throw new Error("Invalid self report person.");
		const participantId = boundedCleanSingleLine(person.participantId, "participant id", 128);
		if (!ID_PATTERN.test(participantId)) throw new Error("Invalid participant ID.");
		const reportsRaw = Array.isArray(person.reports) ? person.reports : [];
		const reports = reportsRaw.map((entry) => {
			if (!entry || typeof entry !== "object" || !Number.isSafeInteger(entry.month) || !Number.isSafeInteger(entry.year)) {
				throw new Error("Invalid report period entry.");
			}
			let report = null;
			if (entry.report && typeof entry.report === "object" && !Array.isArray(entry.report)) {
				const r = entry.report;
				report = Object.freeze({
					sharedInMinistry: r.sharedInMinistry === true,
					bibleStudies: Number.isSafeInteger(r.bibleStudies) && r.bibleStudies >= 0 ? r.bibleStudies : 0,
					auxiliaryPioneer: r.auxiliaryPioneer === true,
					hours: typeof r.hours === "number" && Number.isFinite(r.hours) ? r.hours : null,
					// Beside the hours, never part of them; null for none and from an older plugin.
					creditHours: typeof r.creditHours === "number" && Number.isFinite(r.creditHours) && r.creditHours > 0 ? r.creditHours : null,
					remarks: cleanMultilineText(r.remarks ?? null, "report remarks", 1000, true),
					sentBy: cleanOptionalSingleLine(r.sentBy, "sentBy", 32) || "you",
					locked: r.locked === true,
				});
			}
			return Object.freeze({
				month: entry.month,
				year: entry.year,
				due: entry.due === true,
				dueFrom: typeof entry.dueFrom === "string" && isValidIsoDate(entry.dueFrom) ? entry.dueFrom : null,
				// An approved application for this month (since plugin 0.1.240): the form ticks
				// Auxiliary pioneer for a report not sent yet. Left out by WordPress unless true.
				auxiliaryApproved: entry.auxiliaryApproved === true,
				report,
			});
		});
		return Object.freeze({
			participantId,
			displayName: boundedCleanSingleLine(person.displayName, "display name", PERSON_NAME_LIMIT),
			isSelf: person.isSelf === true,
			pioneerStatus: cleanOptionalSingleLine(person.pioneerStatus, "pioneer status", 32) || "none",
			isContinuousAuxiliary: person.isContinuousAuxiliary === true,
			// Whether this person's report has a box for credit hours; an older plugin never says so.
			reportsCredit: person.reportsCredit === true,
			reports: Object.freeze(reports),
		});
	});
	return Object.freeze({
		periods: Object.freeze(periods),
		people: Object.freeze(people),
	});
}

/** Validate & build PUT /reports body for one person and month. */
export function buildSelfReportPayload(person, entry, draft) {
	const studiesRaw = String(draft.bibleStudies ?? "").trim();
	const studies = studiesRaw === "" ? 0 : Number(studiesRaw);
	if (!Number.isInteger(studies) || studies < 0 || studies > 999) {
		return { error: "Bible studies must be a whole number from 0 to 999.", payload: null };
	}
	const aux = Boolean(draft.auxiliaryPioneer);
	const hoursRaw = String(draft.hours ?? "").trim();
	let hours = null;
	if (hoursRaw !== "") {
		const parsed = Number(hoursRaw);
		if (!Number.isFinite(parsed) || parsed < 0 || parsed > 744) {
			return { error: "Enter hours as a number from 0 to 744, for example 12 or 12.5.", payload: null };
		}
		const pioneer = person.pioneerStatus && person.pioneerStatus !== "none";
		if (!pioneer && !aux) {
			return { error: "Only pioneers and auxiliary pioneers report hours. Clear hours or tick Auxiliary pioneer.", payload: null };
		}
		hours = Math.round(parsed * 100) / 100;
	}
	// Sent only for a person with the box, and by a page that showed it: without the key
	// WordPress leaves the credit hours the report holds as they are.
	const sendsCredit = person.reportsCredit === true && draft.creditHours !== undefined;
	const creditRaw = sendsCredit ? String(draft.creditHours ?? "").trim() : "";
	const credit = creditRaw === "" ? 0 : Number(creditRaw);
	if (!Number.isFinite(credit) || credit < 0 || credit > 744) {
		return { error: "Enter credit hours as a number from 0 to 744, for example 12 or 12.5.", payload: null };
	}
	const sharedInMinistry = Boolean(draft.sharedInMinistry) || studies > 0 || aux || (hours !== null && hours > 0);
	const remarks = String(draft.remarks ?? "").trim();
	if (charLength(remarks) > 1000) {
		return { error: "Remarks can be up to 1000 characters.", payload: null };
	}
	return {
		error: null,
		payload: {
			participantId: person.participantId,
			month: entry.month,
			year: entry.year,
			sharedInMinistry,
			bibleStudies: studies,
			auxiliaryPioneer: aux,
			hours,
			...(sendsCredit ? { creditHours: Math.round(credit * 100) / 100 || null } : {}),
			remarks: remarks || null,
		},
	};
}

/* ---------------- Special events & weeks (Coordinator) -------------- */

function specialEventDateCompare(a, b) {
	return String(a.startDate || "").localeCompare(String(b.startDate || ""))
		|| String(a.endDate || "").localeCompare(String(b.endDate || ""))
		|| String(a.id || "").localeCompare(String(b.id || ""));
}

/**
 * Parse one Coordinator special event item (GET /special-events or POST/PUT answer).
 * The id, dates and title must be readable. Anything else this app cannot read
 * (a newer event type, a field out of range) marks the event readOnly: it is
 * listed and can be deleted, but not edited, so a save cannot overwrite it.
 */
export function parseSpecialEventItem(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid special event.");
	const id = boundedCleanSingleLine(raw.id, "special event id", 128);
	if (!ID_PATTERN.test(id)) throw new Error("Invalid special event ID.");
	if (!isValidIsoDate(raw.startDate) || !isValidIsoDate(raw.endDate) || raw.endDate < raw.startDate) {
		throw new Error("Invalid special event dates.");
	}
	const label = boundedCleanSingleLine(raw.label, "special event title", SPECIAL_EVENT_LABEL_LIMIT);
	let readOnly = false;
	const lenient = (read) => {
		try {
			return read();
		} catch {
			readOnly = true;
			return null;
		}
	};
	const knownType = typeof raw.type === "string" && SPECIAL_EVENT_TYPES.includes(raw.type);
	if (!knownType) readOnly = true;
	const closingSong = raw.closingSongNumber === null || raw.closingSongNumber === undefined
		? null
		: raw.closingSongNumber;
	const closingSongValid = closingSong === null
		|| (Number.isSafeInteger(closingSong) && closingSong >= 1 && closingSong <= SPECIAL_EVENT_CLOSING_SONG_MAX);
	if (!closingSongValid) readOnly = true;
	const notes = lenient(() => cleanMultilineText(raw.notes ?? null, "notes", SPECIAL_EVENT_NOTES_LIMIT, true));
	const circuitOverseerName = lenient(() => cleanOptionalSingleLine(raw.circuitOverseerName, "circuit overseer name", SPECIAL_EVENT_CIRCUIT_OVERSEER_LIMIT));
	const serviceTalkTitle = lenient(() => cleanOptionalSingleLine(raw.serviceTalkTitle, "service talk title", SPECIAL_EVENT_SERVICE_TALK_LIMIT));
	const publicTalkTitle = lenient(() => cleanOptionalSingleLine(raw.publicTalkTitle, "public talk title", SPECIAL_EVENT_SERVICE_TALK_LIMIT));
	const concludingTalkTitle = lenient(() => cleanOptionalSingleLine(raw.concludingTalkTitle, "concluding talk title", SPECIAL_EVENT_SERVICE_TALK_LIMIT));
	const weekendSong = raw.weekendClosingSongNumber ?? null;
	const weekendSongValid = weekendSong === null
		|| (Number.isSafeInteger(weekendSong) && weekendSong >= 1 && weekendSong <= SPECIAL_EVENT_CLOSING_SONG_MAX);
	if (!weekendSongValid) readOnly = true;
	const timestamp = (value, field) => {
		try {
			return cleanOptionalSingleLine(value, field, 32);
		} catch {
			return null;
		}
	};
	return Object.freeze({
		id,
		type: knownType ? raw.type : "other",
		label,
		startDate: raw.startDate,
		endDate: raw.endDate,
		notes,
		circuitOverseerName,
		serviceTalkTitle,
		closingSongNumber: closingSongValid ? closingSong : null,
		publicTalkTitle,
		concludingTalkTitle,
		weekendClosingSongNumber: weekendSongValid ? weekendSong : null,
		...specialEventCancels(raw),
		createdAt: timestamp(raw.createdAt, "created time"),
		updatedAt: timestamp(raw.updatedAt, "updated time"),
		readOnly,
	});
}

/**
 * Parse GET /special-events response. Events are read one by one: one this
 * app cannot read at all (no id, dates or title) is left out of the list
 * rather than hiding every other event.
 */
export function parseSpecialEventsBundle(raw) {
	if (!raw || typeof raw !== "object" || Array.isArray(raw)) throw new Error("Invalid special events response.");
	if (!isValidIsoDate(raw.today)) throw new Error("Invalid special events date.");
	if (!Array.isArray(raw.events)) throw new Error("Invalid special events list.");
	if (raw.events.length > SPECIAL_EVENT_MAX_EVENTS) throw new Error("Too many special events.");
	const events = [];
	const seen = new Set();
	for (const entry of raw.events) {
		let parsed;
		try {
			parsed = parseSpecialEventItem(entry);
		} catch {
			continue;
		}
		if (seen.has(parsed.id)) continue;
		seen.add(parsed.id);
		events.push(parsed);
	}
	return Object.freeze({
		today: raw.today,
		events: Object.freeze(events),
		// The types whose new events cancel both meetings unless the person says otherwise. Null
		// from a plugin before schema 1.0.85, which refuses an event's own choice.
		cancellingTypes: Array.isArray(raw.cancellingTypes)
			? Object.freeze(raw.cancellingTypes.filter((type) => SPECIAL_EVENT_TYPES.includes(type)))
			: null,
		// Whether a circuit visit has its weekend talks and song here. A plugin before 0.1.325 refuses the three keys.
		weekendProgramme: raw.weekendProgramme === true,
	});
}

/** Filter Coordinator special events into Upcoming / Past / All. */
export function filterSpecialEvents(events, today, filter = "upcoming") {
	const list = Array.isArray(events)
		? events.filter((event) => event && isValidIsoDate(event.startDate) && isValidIsoDate(event.endDate))
		: [];
	if (filter === "past") {
		return Object.freeze(
			list
				.filter((event) => event.endDate < today)
				.sort((a, b) => b.startDate.localeCompare(a.startDate) || b.endDate.localeCompare(a.endDate) || a.id.localeCompare(b.id))
		);
	}
	if (filter === "all") {
		return Object.freeze([...list].sort(specialEventDateCompare));
	}
	return Object.freeze(list.filter((event) => event.endDate >= today).sort(specialEventDateCompare));
}

// One line of text as WordPress saves it (sanitize_text_field): a pasted tab or
// line break becomes a space instead of failing the check.
function specialEventOneLine(value) {
	return withoutInvisibleMarks(String(value ?? "")).replace(/[\t\r\n]+/g, " ").trim();
}

/**
 * Validate & build POST /special-events or PUT /special-events/{id} request body.
 * `original` is the event being edited, or null when adding one. The meetings it cancels are
 * sent only when the draft has them, as booleans: an older plugin refuses the two keys, and a
 * circuit visit moves the midweek meeting and never cancels one. The weekend talks and song of a
 * visit are sent only when the draft has them, for the same reason.
 */
export function buildSpecialEventSavePayload(draft, original = null) {
	const type = typeof draft?.type === "string" && SPECIAL_EVENT_TYPES.includes(draft.type) ? draft.type : "";
	if (!type) return { error: "Choose an event type.", payload: null };
	const label = specialEventOneLine(draft?.label);
	if (!label) return { error: "Enter a title for this special event.", payload: null };
	if (CONTROL_PATTERN.test(label)) return { error: "Remove the hidden characters from the title.", payload: null };
	if (Array.from(label).length > SPECIAL_EVENT_LABEL_LIMIT) {
		return { error: `Title must be ${SPECIAL_EVENT_LABEL_LIMIT} characters or less.`, payload: null };
	}
	const startDate = String(draft?.startDate ?? "").trim();
	const endDate = String(draft?.endDate ?? "").trim();
	if (!isValidIsoDate(startDate) || !isValidIsoDate(endDate)) {
		return { error: "Choose both a start date and an end date.", payload: null };
	}
	if (endDate < startDate) {
		return { error: "End date must be on or after the start date.", payload: null };
	}
	let notes;
	try {
		notes = cleanMultilineText(String(draft?.notes ?? ""), "notes", SPECIAL_EVENT_NOTES_LIMIT, false);
	} catch {
		return { error: `Notes must be ${SPECIAL_EVENT_NOTES_LIMIT} characters or less.`, payload: null };
	}
	let circuitOverseerName = null;
	let serviceTalkTitle = null;
	let closingSongNumber = null;
	let useSettingsOverseer = false;
	if (type === "circuit-visit") {
		// WordPress does not require the name: a new visit left blank takes the
		// name saved in Settings, and an older visit saved without one stays editable.
		const co = specialEventOneLine(draft?.circuitOverseerName);
		if (CONTROL_PATTERN.test(co)) return { error: "Remove the hidden characters from the Circuit Overseer\u2019s name.", payload: null };
		if (Array.from(co).length > SPECIAL_EVENT_CIRCUIT_OVERSEER_LIMIT) {
			return { error: `Circuit Overseer name must be ${SPECIAL_EVENT_CIRCUIT_OVERSEER_LIMIT} characters or less.`, payload: null };
		}
		circuitOverseerName = co;
		useSettingsOverseer = co === "" && !original;
		const talk = specialEventOneLine(draft?.serviceTalkTitle);
		if (talk) {
			if (CONTROL_PATTERN.test(talk)) return { error: "Remove the hidden characters from the Service Talk title.", payload: null };
			if (Array.from(talk).length > SPECIAL_EVENT_SERVICE_TALK_LIMIT) {
				return { error: `Service Talk title must be ${SPECIAL_EVENT_SERVICE_TALK_LIMIT} characters or less.`, payload: null };
			}
			serviceTalkTitle = talk;
		}
		const songRaw = String(draft?.closingSongNumber ?? "").trim();
		if (songRaw) {
			if (!/^\d+$/.test(songRaw)) return { error: "Closing song number must be a whole number.", payload: null };
			const songNum = Number(songRaw);
			if (!Number.isSafeInteger(songNum) || songNum < 1 || songNum > SPECIAL_EVENT_CLOSING_SONG_MAX) {
				return { error: `Closing song number must be between 1 and ${SPECIAL_EVENT_CLOSING_SONG_MAX}.`, payload: null };
			}
			closingSongNumber = songNum;
		}
	}
	const weekend = {};
	if (type === "circuit-visit" && typeof draft?.publicTalkTitle === "string") {
		for (const [key, name] of [["publicTalkTitle", "Public talk title"], ["concludingTalkTitle", "Concluding talk title"]]) {
			const title = specialEventOneLine(draft[key]);
			if (CONTROL_PATTERN.test(title)) return { error: `Remove the hidden characters from the ${name.toLowerCase()}.`, payload: null };
			if (Array.from(title).length > SPECIAL_EVENT_SERVICE_TALK_LIMIT) {
				return { error: `${name} must be ${SPECIAL_EVENT_SERVICE_TALK_LIMIT} characters or less.`, payload: null };
			}
			weekend[key] = title || null;
		}
		const song = String(draft.weekendClosingSongNumber ?? "").trim();
		if (song && (!/^\d+$/.test(song) || Number(song) < 1 || Number(song) > SPECIAL_EVENT_CLOSING_SONG_MAX)) {
			return { error: `Weekend closing song number must be a whole number between 1 and ${SPECIAL_EVENT_CLOSING_SONG_MAX}.`, payload: null };
		}
		weekend.weekendClosingSongNumber = song ? Number(song) : null;
	}
	const payload = {
		type,
		label,
		startDate,
		endDate,
		notes,
		circuitOverseerName,
		serviceTalkTitle,
		closingSongNumber,
		...weekend,
	};
	if (type !== "circuit-visit" && typeof draft?.cancelsMidweek === "boolean" && typeof draft?.cancelsWeekend === "boolean") {
		payload.cancelsMidweek = draft.cancelsMidweek;
		payload.cancelsWeekend = draft.cancelsWeekend;
	}
	// Left out, WordPress fills in the Circuit Overseer's name from Settings.
	if (useSettingsOverseer) delete payload.circuitOverseerName;
	return { error: null, payload };
}

const DIALOG_TABBABLE_SELECTOR = [
	"a[href]",
	"button:not([disabled])",
	'input:not([disabled]):not([type="hidden"])',
	"select:not([disabled])",
	"summary",
	"textarea:not([disabled])",
	'[contenteditable]:not([contenteditable="false"])',
	'[tabindex]:not([tabindex="-1"])',
].join(",");

let modalTitleCounter = 0;
const inertBackgroundState = new Map();
const activeModalStack = [];

function elementView(node) {
	return node?.ownerDocument?.defaultView || (typeof window !== "undefined" ? window : globalThis);
}

function isHtmlElement(node) {
	if (!node || typeof node !== "object") return false;
	const view = elementView(node);
	if (typeof view.HTMLElement === "function") {
		return node instanceof view.HTMLElement;
	}
	return typeof node.setAttribute === "function" && typeof node.getAttribute === "function";
}

function isHtmlInputElement(node) {
	if (!node || typeof node !== "object") return false;
	const view = elementView(node);
	if (typeof view.HTMLInputElement === "function") {
		return node instanceof view.HTMLInputElement;
	}
	return String(node.tagName || "").toUpperCase() === "INPUT";
}

function isElementConnected(node) {
	if (!node || typeof node !== "object") return false;
	if ("isConnected" in node) return Boolean(node.isConnected);
	return true;
}

/**
 * Whether a control can currently receive keyboard focus inside a modal dialog or on the page.
 * Mirrors dialogElementIsAvailable in admin-app.js while remaining safe under minimal fake DOMs.
 *
 * @param {unknown} element
 * @returns {boolean}
 */
export function dialogElementIsAvailable(element) {
	if (!isHtmlElement(element)) return false;
	if (element.disabled === true) return false;
	if (typeof element.matches === "function") {
		try {
			if (element.matches(":disabled")) return false;
		} catch {
			// Ignore unsupported pseudo-classes on minimal fake DOMs.
		}
	}
	if (isHtmlInputElement(element) && element.type === "hidden") return false;
	if (element.hidden === true) return false;
	if (typeof element.closest === "function" && element.closest('[hidden],[inert],[aria-hidden="true"]')) {
		return false;
	}
	if (typeof element.parentElement?.closest === "function") {
		let closedDetails = element.parentElement.closest("details:not([open])") || null;
		while (closedDetails) {
			const children = Array.from(closedDetails.children || []);
			const summary = children.find((child) => isHtmlElement(child) && typeof child.matches === "function" && child.matches("summary"));
			if (!isHtmlElement(summary) || typeof summary.contains !== "function" || !summary.contains(element)) {
				return false;
			}
			closedDetails = closedDetails.parentElement?.closest("details:not([open])") || null;
		}
	}
	const view = elementView(element);
	if (typeof view.getComputedStyle === "function") {
		let current = element;
		while (current) {
			try {
				const style = view.getComputedStyle(current);
				if (style && (style.display === "none" || style.visibility === "hidden" || style.visibility === "collapse")) {
					return false;
				}
			} catch {
				break;
			}
			current = current.parentElement || null;
		}
	}
	return true;
}

/**
 * Returns the keyboard-tabbable elements inside a dialog in DOM order, collapsing named radio
 * groups to a single tab stop (the checked radio, or the first radio when none is checked).
 * Mirrors dialogTabbableElements in admin-app.js (WCAG G59).
 *
 * @param {HTMLElement} dialog
 * @returns {HTMLElement[]}
 */
export function dialogTabbableElements(dialog) {
	if (!dialog || typeof dialog.querySelectorAll !== "function") return [];
	const candidates = Array.from(dialog.querySelectorAll(DIALOG_TABBABLE_SELECTOR)).filter((element) => {
		if (!dialogElementIsAvailable(element)) return false;
		if (typeof element.tabIndex === "number" && element.tabIndex < 0) return false;
		return true;
	});
	const namedRadioGroups = new Map();
	for (const candidate of candidates) {
		if (!isHtmlInputElement(candidate) || candidate.type !== "radio" || !candidate.name) continue;
		const formKey = candidate.form || null;
		if (!namedRadioGroups.has(formKey)) namedRadioGroups.set(formKey, new Map());
		const formGroups = namedRadioGroups.get(formKey);
		if (!formGroups.has(candidate.name)) formGroups.set(candidate.name, []);
		formGroups.get(candidate.name).push(candidate);
	}
	const radioTabStops = new Set();
	for (const formGroups of namedRadioGroups.values()) {
		for (const group of formGroups.values()) {
			radioTabStops.add(group.find((candidate) => candidate.checked) || group[0]);
		}
	}
	return candidates.filter((element) => {
		if (!isHtmlInputElement(element) || element.type !== "radio" || !element.name) return true;
		return radioTabStops.has(element);
	});
}

function findDialogHeading(dialog) {
	if (!dialog) return null;
	if (typeof dialog.querySelector === "function") {
		const heading = dialog.querySelector("h2, h3, .clm-ops-dialog-title");
		if (heading) return heading;
	}
	// Minimal fake-DOM fallback (e.g., TestElement without querySelector).
	const queue = Array.isArray(dialog.children) ? [...dialog.children] : [];
	while (queue.length > 0) {
		const node = queue.shift();
		if (!node || typeof node !== "object") continue;
		const tag = String(node.tagName || "").toLowerCase();
		const cls = String(node.className || "");
		if (tag === "h2" || tag === "h3" || cls.split(/\s+/).includes("clm-ops-dialog-title")) {
			return node;
		}
		if (Array.isArray(node.children)) queue.push(...node.children);
	}
	return null;
}

/**
 * Ensures a modal dialog has role="dialog", aria-modal="true", and a non-empty accessible name
 * via aria-labelledby (ARIA16) pointing to its heading, or fallback aria-label (ARIA14).
 *
 * @param {HTMLElement} dialog
 * @param {string} [fallbackLabel="Dialog"]
 * @returns {HTMLElement|null} The heading element linked via aria-labelledby, if any.
 */
export function nameAccessibleDialog(dialog, fallbackLabel = "Dialog") {
	if (!dialog || typeof dialog.setAttribute !== "function") return null;
	if (dialog.getAttribute?.("role") !== "dialog") dialog.setAttribute("role", "dialog");
	if (dialog.getAttribute?.("aria-modal") !== "true") dialog.setAttribute("aria-modal", "true");
	const heading = findDialogHeading(dialog);
	const existingLabelledBy = String(dialog.getAttribute?.("aria-labelledby") || "").trim();
	const existingLabel = String(dialog.getAttribute?.("aria-label") || "").trim();
	if (existingLabelledBy || existingLabel) return heading;

	const headingText = String(heading?.textContent || "").trim();
	if (heading && headingText) {
		let headingId = String(heading.id || heading.getAttribute?.("id") || "").trim();
		if (!headingId) {
			modalTitleCounter += 1;
			headingId = `clm-dialog-title-${modalTitleCounter}`;
			heading.id = headingId;
			if (typeof heading.setAttribute === "function") heading.setAttribute("id", headingId);
		}
		dialog.setAttribute("aria-labelledby", headingId);
		return heading;
	}
	const cleanFallback = String(fallbackLabel || "").trim() || "Dialog";
	dialog.setAttribute("aria-label", cleanFallback);
	return heading;
}

function browserSupportsInert(node) {
	const view = elementView(node);
	return Boolean(view?.HTMLElement?.prototype && "inert" in view.HTMLElement.prototype);
}

function collectBackgroundSiblings(overlay, host) {
	const siblings = [];
	const seen = new Set();
	if (!overlay) return siblings;
	const doc = overlay.ownerDocument || (typeof document !== "undefined" ? document : null);
	const body = doc?.body || null;
	let current = overlay;
	let parent = current.parentElement || current.parentNode || null;
	if (!parent && host && Array.isArray(host.children)) {
		for (const child of host.children) {
			if (child && child !== overlay && !seen.has(child)) {
				seen.add(child);
				siblings.push(child);
			}
		}
		return siblings;
	}
	while (parent && parent !== doc) {
		const children = parent.children ? Array.from(parent.children) : [];
		for (const child of children) {
			if (!child || child === current || seen.has(child)) continue;
			const tag = String(child.tagName || "").toUpperCase();
			if (tag === "SCRIPT" || tag === "STYLE" || tag === "TEMPLATE") continue;
			seen.add(child);
			siblings.push(child);
		}
		if (parent === body) break;
		current = parent;
		parent = current.parentElement || current.parentNode || null;
	}
	return siblings;
}

function nodeContains(container, node) {
	let current = node || null;
	while (current) {
		if (current === container) return true;
		current = current.parentElement || current.parentNode || null;
	}
	return false;
}

function lockBackgroundElement(el, nativeInert) {
	if (!el || typeof el !== "object" || inertBackgroundState.has(el)) return;
	inertBackgroundState.set(el, {
		nativeInert,
		hadInertAttr: typeof el.hasAttribute === "function" ? el.hasAttribute("inert") : el.getAttribute?.("inert") !== null,
		prevInertProp: nativeInert ? Boolean(el.inert) : false,
		prevAriaHidden: typeof el.getAttribute === "function" ? el.getAttribute("aria-hidden") : null,
	});
	if (nativeInert) {
		el.inert = true;
	} else if (typeof el.setAttribute === "function") {
		el.setAttribute("inert", "");
		el.setAttribute("aria-hidden", "true");
	}
}

function unlockBackgroundElement(el) {
	const entry = inertBackgroundState.get(el);
	if (!entry) return;
	inertBackgroundState.delete(el);
	if (entry.nativeInert) {
		el.inert = entry.prevInertProp;
		if (!entry.hadInertAttr && typeof el.removeAttribute === "function") {
			el.removeAttribute("inert");
		}
		return;
	}
	if (!entry.hadInertAttr && typeof el.removeAttribute === "function") {
		el.removeAttribute("inert");
	}
	if (entry.prevAriaHidden === null || entry.prevAriaHidden === undefined) {
		if (typeof el.removeAttribute === "function") el.removeAttribute("aria-hidden");
	} else if (typeof el.setAttribute === "function") {
		el.setAttribute("aria-hidden", entry.prevAriaHidden);
	}
}

/**
 * Works out the background again from every open modal, on each open and close: the page
 * around them is inert, and no open modal's overlay (or anything that holds one) ever is,
 * whichever host each is in and whichever was opened first.
 */
function syncModalBackground() {
	const desired = new Map();
	for (const entry of activeModalStack) {
		for (const el of collectBackgroundSiblings(entry.overlay, entry.host)) {
			if (!desired.has(el)) desired.set(el, entry.nativeInert);
		}
	}
	for (const el of [...desired.keys()]) {
		if (activeModalStack.some((entry) => nodeContains(el, entry.overlay))) desired.delete(el);
	}
	for (const el of [...inertBackgroundState.keys()]) {
		if (!desired.has(el)) unlockBackgroundElement(el);
	}
	for (const [el, nativeInert] of desired) lockBackgroundElement(el, nativeInert);
}

/**
 * Whether the element focused when a dialog opens can be taken as the control that opened it:
 * a button, link or similar. A text field or a heading that merely still had the focus (a
 * tapped button takes none on an iPhone) is not, so closing never sends the focus there.
 */
function isLikelyModalOpener(node) {
	if (!isHtmlElement(node)) return false;
	const tag = String(node.tagName || "").toUpperCase();
	if (tag === "BUTTON" || tag === "SUMMARY") return true;
	if (tag === "A") return typeof node.hasAttribute !== "function" || node.hasAttribute("href");
	if (tag === "INPUT") {
		return ["button", "submit", "reset", "image", "checkbox", "radio"].includes(String(node.type || "").toLowerCase());
	}
	const role = String(node.getAttribute?.("role") || "").toLowerCase();
	return ["button", "link", "menuitem", "tab", "switch", "checkbox", "radio", "option"].includes(role);
}

function syncDialogOpenClass(doc) {
	if (!doc?.documentElement?.classList?.toggle) return;
	const hasOpen = typeof doc.querySelector === "function"
		? doc.querySelector(".clm-ops-dialog-overlay") !== null
		: activeModalStack.length > 0;
	doc.documentElement.classList.toggle("clm-dialog-open", hasOpen);
}

function containsElement(container, target) {
	if (!container || !target) return false;
	if (container === target) return true;
	if (typeof container.contains === "function") return container.contains(target);
	if (nodeContains(container, target)) return true;
	const stack = Array.from(container.children ?? []);
	while (stack.length > 0) {
		const node = stack.pop();
		if (node === target) return true;
		if (node?.children?.length) stack.push(...node.children);
	}
	return false;
}

export function focusElement(target) {
	if (!target || typeof target.focus !== "function") return;
	try {
		target.focus({ preventScroll: true });
	} catch {
		target.focus();
	}
}

export function focusSectionHeading(heading) {
	if (!heading || typeof heading.focus !== "function") return;
	if (typeof heading.setAttribute === "function") {
		heading.setAttribute("tabindex", "-1");
	}
	focusElement(heading);
}

/**
 * Captures keyboard focus when it currently sits inside `container`, returning a
 * restore function to call after `container` is rebuilt. If focus started outside
 * `container`, the returned function is a no-op so background rebuilds never steal focus.
 *
 * @param {HTMLElement|null} container
 * @param {(active: Element) => unknown} getKey
 * @param {(key: unknown, container: HTMLElement) => HTMLElement|null} findReplacement
 * @param {HTMLElement|(() => void)|null} [fallback=null]
 * @returns {() => boolean}
 */
export function preserveContainedFocus(container, getKey, findReplacement, fallback = null) {
	const doc = container?.ownerDocument || (typeof document !== "undefined" ? document : null);
	const active = doc?.activeElement || null;
	if (!container || !active || !containsElement(container, active)) {
		return () => false;
	}
	const key = typeof getKey === "function" ? getKey(active) : null;
	return () => {
		const replacement = key !== null && key !== undefined && typeof findReplacement === "function"
			? findReplacement(key, container)
			: null;
		if (replacement && typeof replacement.focus === "function") {
			focusElement(replacement);
			return true;
		}
		if (typeof fallback === "function") {
			fallback();
			return true;
		}
		if (fallback && typeof fallback.focus === "function") {
			focusSectionHeading(fallback);
			return true;
		}
		return false;
	};
}

/**
 * Runs an async button action while disabling the button and updating its optional busy label,
 * restoring keyboard focus to the button in `finally` if it held focus beforehand, focus was
 * dropped (e.g. to `document.body` on disable), and the button remains connected, enabled, and
 * visible.
 *
 * @template T
 * @param {HTMLButtonElement|HTMLElement|null} button
 * @param {() => Promise<T>|T} task
 * @param {{ busyLabel?: string|null, idleLabel?: string|null, shouldRestore?: (() => boolean)|null }} [options]
 * @returns {Promise<T|undefined>}
 */
export async function runWithBusyButtonFocus(button, task, options = {}) {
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
				|| !isElementConnected(active);
			const canRestore = typeof shouldRestore !== "function" || shouldRestore();
			if (focusLost && canRestore && isElementConnected(button) && !button.disabled && dialogElementIsAvailable(button)) {
				focusElement(button);
			}
		}
	}
}

/**
 * Shared accessible modal controller for all participant and administrator web app dialogs.
 *
 * Handles WCAG 4.1.2 accessible naming (aria-labelledby / aria-label), 2.4.3 / 2.4.11 Tab and
 * Shift+Tab focus trapping in DOM order, background inert (with aria-hidden fallback when inert
 * is unsupported) worked out again from every open modal on each open and close, so that no open
 * modal is ever made inert by another, dirty-form backdrop guard, save-lock dismissal guard,
 * html.clm-dialog-open scroll lock, and opener focus restoration on close.
 *
 * Focus on close: the opener is taken when the dialog opens (options.opener, or the button or
 * link that has the focus then; never a text field or heading that merely still had it). It
 * gets the focus back only when it is still on the page and can take it, and only when the focus
 * is still in the dialog or nowhere: a caller that has put the focus somewhere itself keeps it
 * there, and close({ restoreFocus: false }) leaves the focus alone.
 *
 * @param {object} options
 * @param {HTMLElement} options.overlay The .clm-ops-dialog-overlay backdrop element.
 * @param {HTMLElement} [options.dialog] The [role="dialog"] element inside overlay.
 * @param {HTMLElement|null} [options.host] Optional host element (defaults to overlay.parentNode or document.body).
 * @param {HTMLElement|null} [options.opener] Opener to restore focus to; null for none. Left out: the button or link focused now.
 * @param {HTMLElement|null} [options.initialFocus] Optional element to focus on open.
 * @param {() => boolean} [options.canDismiss] Whether Escape / backdrop click may dismiss now.
 * @param {(reason: string, state: { edited: boolean }) => boolean|void} [options.onBeforeDismiss] Optional guard called before Escape or backdrop dismissal; return false to keep the modal open.
 * @param {boolean} [options.closeOnBackdrop=true] Whether clicking the backdrop dismisses when unedited.
 * @param {string} [options.fallbackLabel="Dialog"] Fallback aria-label when no heading exists.
 * @param {(reason: string) => void} [options.onDismiss] Called after Escape or backdrop dismissal.
 * @param {(info: { reason: string, restoreFocus: boolean }) => void} [options.onClose] Called once when closed.
 * @returns {{ close: (opts?: { restoreFocus?: boolean, reason?: string }) => void, isOpen: () => boolean, markEdited: () => void, opener: HTMLElement|null }}
 */
export function mountAccessibleModal(options = {}) {
	const overlay = options.overlay;
	const doc = overlay?.ownerDocument || (typeof document !== "undefined" ? document : null);
	const dialog = options.dialog
		|| overlay?.querySelector?.('[role="dialog"]')
		|| (Array.isArray(overlay?.children) ? overlay.children.find((child) => child?.getAttribute?.("role") === "dialog") : null)
		|| overlay;
	// An overlay taken off the page without close() no longer holds the page behind it.
	for (const stale of [...activeModalStack]) {
		if (!isElementConnected(stale.overlay)) stale.close({ restoreFocus: false, reason: "removed" });
	}
	// The opener is taken now, before the focus moves into the dialog. One the caller passes is
	// used as it is (null for none); otherwise only a control that can have opened the dialog.
	const activeEl = doc?.activeElement;
	const capturedOpener = options.opener !== undefined
		? options.opener
		: (isLikelyModalOpener(activeEl) && activeEl !== doc?.body && activeEl !== doc?.documentElement ? activeEl : null);

	const heading = nameAccessibleDialog(dialog, options.fallbackLabel || "Dialog");
	if (dialog && typeof dialog.getAttribute === "function" && dialog.getAttribute("tabindex") === null && typeof dialog.setAttribute === "function") {
		dialog.setAttribute("tabindex", "-1");
	}

	const host = options.host || overlay?.parentNode || doc?.body || null;
	if (overlay && !overlay.parentNode && host) {
		if (typeof host.append === "function") host.append(overlay);
		else if (typeof host.appendChild === "function") host.appendChild(overlay);
	}

	const nativeInert = browserSupportsInert(overlay || doc?.documentElement);

	let closed = false;
	let edited = false;
	const canDismiss = typeof options.canDismiss === "function" ? options.canDismiss : () => true;
	const closeOnBackdrop = options.closeOnBackdrop !== false;

	const entry = { overlay, dialog, host, nativeInert, close };
	activeModalStack.push(entry);
	syncModalBackground();

	const markEdited = () => {
		edited = true;
	};

	const onBackdropClick = (event) => {
		if (closed || !closeOnBackdrop) return;
		if (event.target === overlay && canDismiss()) {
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
		if (!isElementConnected(overlay)) {
			close({ restoreFocus: false, reason: "removed" });
			return;
		}
		if (activeModalStack[activeModalStack.length - 1] !== entry) return;
		if (event.key === "Escape") {
			if (!canDismiss()) return;
			event.preventDefault?.();
			if (typeof options.onBeforeDismiss === "function" && options.onBeforeDismiss("escape", { edited }) === false) {
				return;
			}
			close({ restoreFocus: options.restoreFocusOnDismiss !== false, reason: "escape" });
			if (typeof options.onDismiss === "function") options.onDismiss("escape");
			return;
		}
		if (event.key !== "Tab" || !dialog) return;
		const focusable = dialogTabbableElements(dialog);
		if (focusable.length === 0) {
			event.preventDefault?.();
			focusElement(dialog);
			return;
		}
		const first = focusable[0];
		const last = focusable[focusable.length - 1];
		const active = doc?.activeElement || null;
		const insideDialog = Boolean(active && typeof dialog.contains === "function" && dialog.contains(active));
		const activeIndex = focusable.indexOf(active);

		if (event.shiftKey) {
			if (!insideDialog || active === dialog || active === first) {
				event.preventDefault?.();
				focusElement(last);
			} else if (activeIndex === -1) {
				event.preventDefault?.();
				let prev = null;
				if (typeof active.compareDocumentPosition === "function") {
					for (let i = focusable.length - 1; i >= 0; i -= 1) {
						if ((active.compareDocumentPosition(focusable[i]) & 2) !== 0) {
							prev = focusable[i];
							break;
						}
					}
				}
				focusElement(prev || last);
			}
		} else {
			if (!insideDialog || active === dialog || active === last) {
				event.preventDefault?.();
				focusElement(first);
			} else if (activeIndex === -1) {
				event.preventDefault?.();
				let next = null;
				if (typeof active.compareDocumentPosition === "function") {
					for (let i = 0; i < focusable.length; i += 1) {
						if ((active.compareDocumentPosition(focusable[i]) & 4) !== 0) {
							next = focusable[i];
							break;
						}
					}
				}
				focusElement(next || first);
			}
		}
	};

	if (overlay && typeof overlay.addEventListener === "function") {
		overlay.addEventListener("input", markEdited);
		overlay.addEventListener("change", markEdited);
		overlay.addEventListener("click", onBackdropClick);
	}
	if (doc && typeof doc.addEventListener === "function") {
		doc.addEventListener("keydown", onKeyDown);
	}
	syncDialogOpenClass(doc);

	// Move initial focus inside the dialog with preventScroll.
	const preferredFocus = options.initialFocus;
	if (preferredFocus && typeof preferredFocus.focus === "function" && (!isHtmlElement(preferredFocus) || dialogElementIsAvailable(preferredFocus))) {
		focusElement(preferredFocus);
	} else if (heading && typeof heading.focus === "function") {
		if (typeof heading.setAttribute === "function") heading.setAttribute("tabindex", "-1");
		focusElement(heading);
	} else {
		const first = dialogTabbableElements(dialog)[0];
		if (first) focusElement(first);
		else focusElement(dialog);
	}

	function close({ restoreFocus = true, reason = "programmatic" } = {}) {
		if (closed) return;
		closed = true;
		const stackIndex = activeModalStack.lastIndexOf(entry);
		if (stackIndex !== -1) activeModalStack.splice(stackIndex, 1);

		if (doc && typeof doc.removeEventListener === "function") {
			doc.removeEventListener("keydown", onKeyDown);
		}
		if (overlay && typeof overlay.removeEventListener === "function") {
			overlay.removeEventListener("input", markEdited);
			overlay.removeEventListener("change", markEdited);
			overlay.removeEventListener("click", onBackdropClick);
		}

		// The focus is only brought back from the dialog itself (or from nowhere): never taken
		// from where the person or the caller has already put it.
		const activeAtClose = doc?.activeElement || null;
		const focusIsElsewhere = Boolean(
			activeAtClose
			&& activeAtClose !== doc?.body
			&& activeAtClose !== doc?.documentElement
			&& isElementConnected(activeAtClose)
			&& !nodeContains(overlay, activeAtClose)
		);

		if (overlay) {
			if (typeof overlay.remove === "function") {
				overlay.remove();
			} else if (overlay.parentNode && typeof overlay.parentNode.removeChild === "function") {
				overlay.parentNode.removeChild(overlay);
			} else if (host && Array.isArray(host.children) && typeof host.replaceChildren === "function") {
				host.replaceChildren(...host.children.filter((node) => node !== overlay));
			}
		}

		syncModalBackground();
		syncDialogOpenClass(doc);

		if (restoreFocus && !focusIsElsewhere && capturedOpener && isElementConnected(capturedOpener)) {
			if (!isHtmlElement(capturedOpener) || dialogElementIsAvailable(capturedOpener)) {
				focusElement(capturedOpener);
			}
		}

		if (typeof options.onClose === "function") {
			options.onClose({ reason, restoreFocus: Boolean(restoreFocus) });
		}
	}

	return {
		close,
		isOpen: () => !closed,
		markEdited,
		opener: capturedOpener,
	};
}

/**
 * Formats an accessible name (aria-label) for a button or control so it always
 * starts with the verbatim visible text (WCAG 2.2 SC 2.5.3 Label in Name).
 *
 * @param {string} visibleText The visible label shown on the control.
 * @param {string} [context] Additional context distinguishing repeated controls.
 * @returns {string}
 */
export function accessibleLabel(visibleText, context = "") {
	const visible = String(visibleText ?? "").trim().replace(/\s+/g, " ");
	const detail = String(context ?? "").trim().replace(/\s+/g, " ");
	if (!visible) return detail;
	if (!detail) return visible;
	return `${visible}: ${detail}`;
}

/* ---------------- Shared UI builders ------------------------------ */

const DEFAULT_SERVICE_WORKER_NOT_READY_MESSAGE =
	"Notifications are not ready on this device yet. Close this app completely (swipe it away in the app switcher), open it again from the Home Screen icon, then try again.";

const DEFAULT_NOTIFICATIONS_INTRO_TEXT =
	"Receive an alert when a new notice is posted on the notice board, an assignment is due soon, or your inbox has a new update. An alert can name your new assignment and its date, or the title of a new notice. Your device’s settings decide what shows while it is locked.";

function coreLabeledControl(doc, labelText, control) {
	const wrap = overviewNode(doc, "label", "clm-app-field");
	wrap.append(overviewNode(doc, "span", "", labelText), control);
	return wrap;
}

/**
 * Notifications settings card shared by the participant and administrator web shells.
 * Handles unavailable, unsupported (standalone vs Home Screen), denied, subscribed,
 * and unsubscribed states, serialized preference saving with rollback, and focus
 * restoration on enable/disable transitions.
 *
 * @param {Document} doc The page document.
 * @param {object|null} webPush The page's Notifications helpers.
 * @param {object} [options]
 * @returns {HTMLElement}
 */
export function notificationsSettingsCard(
	doc,
	webPush,
	{
		introText = DEFAULT_NOTIFICATIONS_INTRO_TEXT,
		linkedToPublisher = true,
		secondaryButtonClass = "",
		serviceWorkerNotReadyMessage = DEFAULT_SERVICE_WORKER_NOT_READY_MESSAGE,
		isMounted = () => true,
		onMessage = () => {},
		onRerender = () => {},
		onEnabled = () => {},
		onBlocked = () => {},
		// False when a refresh draws the card again: a check that fails leaves the focus where it is.
		focusLoadError = true,
	} = {}
) {
	const card = overviewNode(doc, "section", "clm-settings-card");
	card.append(
		overviewNode(doc, "h2", "clm-section-title", "Notifications"),
		overviewNode(doc, "p", "clm-help", introText)
	);
	if (!linkedToPublisher) {
		const unlinkedNote = overviewNode(
			doc,
			"p",
			"clm-help",
			"This device is not linked to a publisher, so it gets no assignment or report reminders, and it has no Inbox."
		);
		unlinkedNote.dataset.clmPushUnlinked = "1";
		card.append(unlinkedNote);
	}
	if (!webPush) {
		card.append(overviewNode(doc, "p", "clm-help", "Push notifications are unavailable in this web shell."));
		return card;
	}
	if (!webPush.isSupported()) {
		card.append(
			overviewNode(
				doc,
				"p",
				"",
				webPush.isStandalone()
					? "Push notifications are not available in this browser."
					: "Add Congregation Assistant to your Home Screen first (iOS/iPadOS 16.4+), then open it from the Home Screen icon to enable notifications."
			)
		);
		return card;
	}
	if (webPush.permission() === "denied") {
		card.append(
			overviewNode(
				doc,
				"p",
				"clm-app-notice clm-app-notice--error",
				// A page from before 0.1.226 has no blockedMessage: it was only ever this.
				typeof webPush.blockedMessage === "function"
					? webPush.blockedMessage()
					: "Notifications are blocked for this app. Re-enable them in your device Settings app under Notifications."
			)
		);
		return card;
	}

	const statusLine = overviewNode(doc, "p", "clm-notification-status", "Checking notification status…");
	const controls = overviewNode(doc, "div", "");
	card.append(statusLine, controls);

	// The controls are rebuilt only when notifications go on or off. moveFocus then puts the
	// keyboard and VoiceOver focus on the control that took the place of the one just used.
	const renderState = (pushStatus, moveFocus = false) => {
		if (!isMounted()) return;
		controls.replaceChildren();
		if (pushStatus.subscribed) {
			statusLine.textContent = "Notifications are on for this device.";
			const msgRow = overviewNode(doc, "label", "clm-storage-toggle");
			const msgBox = doc.createElement("input");
			msgBox.type = "checkbox";
			msgBox.checked = pushStatus.notifyMessages;
			msgBox.dataset.clmPushMessages = "1";
			msgRow.append(msgBox, doc.createTextNode(" Notice board"));

			const asgRow = overviewNode(doc, "label", "clm-storage-toggle");
			const asgBox = doc.createElement("input");
			asgBox.type = "checkbox";
			asgBox.checked = pushStatus.notifyAssignments;
			asgBox.dataset.clmPushAssignments = "1";
			asgRow.append(asgBox, doc.createTextNode(" Upcoming assignment reminders"));

			const inboxRow = overviewNode(doc, "label", "clm-storage-toggle");
			const inboxBox = doc.createElement("input");
			inboxBox.type = "checkbox";
			inboxBox.checked = pushStatus.notifyInbox !== false;
			inboxBox.dataset.clmPushInbox = "1";
			inboxRow.append(inboxBox, doc.createTextNode(" Inbox updates"));

			const reportsRow = overviewNode(doc, "label", "clm-storage-toggle");
			const reportsBox = doc.createElement("input");
			reportsBox.type = "checkbox";
			reportsBox.checked = pushStatus.notifyReports !== false;
			reportsBox.dataset.clmPushReports = "1";
			reportsRow.append(reportsBox, doc.createTextNode(" Monthly field service report reminders"));
			// The choice is kept either way; nothing is sent while the congregation switch is off.
			const reportsOffNote = pushStatus.reportRemindersAvailable === false
				? overviewNode(doc, "p", "clm-help", "Your congregation has not turned on report reminders, so none are sent for now.")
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
				webPush.updatePreferences({
					notifyMessages: msgBox.checked,
					notifyAssignments: asgBox.checked,
					notifyInbox: inboxBox.checked,
					notifyReports: reportsBox.checked,
				}).then(
					(next) => {
						saving = false;
						if (!next.subscribed) {
							renderState(next, true);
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

			const actions = overviewNode(doc, "div", "clm-storage-actions");
			const testBtn = overviewNode(doc, "button", secondaryButtonClass, "Send test notification");
			testBtn.type = "button";
			testBtn.dataset.clmPushTest = "1";
			testBtn.addEventListener("click", () => {
				webPush.sendTest().then(
					() => onMessage("Test notification sent.", "success"),
					(error) => {
						onMessage(error instanceof Error ? error.message : "Could not send test notification.", "error", true);
						// WordPress removes a subscription that stopped working: show what is true now.
						webPush.getStatus().then(
							(now) => {
								if (!now.subscribed) renderState(now);
							},
							() => {}
						);
					}
				);
			});
			const disableBtn = overviewNode(doc, "button", secondaryButtonClass, "Turn off notifications");
			disableBtn.type = "button";
			disableBtn.dataset.clmPushDisable = "1";
			disableBtn.addEventListener("click", () => {
				webPush.disable().then(
					(next) => {
						renderState(next, true);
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
			statusLine.textContent = pushStatus.workerReady === false
				? serviceWorkerNotReadyMessage
				: "Notifications are off on this device.";
			const actions = overviewNode(doc, "div", "clm-storage-actions");
			const enableBtn = overviewNode(doc, "button", "clm-button", "Enable notifications");
			enableBtn.type = "button";
			enableBtn.dataset.clmPushEnable = "1";
			enableBtn.addEventListener("click", () => {
				webPush.enable().then(
					(next) => {
						renderState(next, true);
						onEnabled();
						onMessage("Notifications enabled for this device.", "success");
					},
					(error) => {
						onMessage(error instanceof Error ? error.message : "Could not enable notifications.", "error", true);
						// Don't Allow here rests the card for 7 days, as Don't Allow on the card does.
						if (error?.code === "notifications_blocked") {
							if (typeof webPush.dismissOffer === "function") webPush.dismissOffer();
							onBlocked();
						}
						// Once the device has said no, the button can do nothing more: show how to allow notifications instead.
						if (webPush.permission() === "denied") onRerender();
					}
				);
			});
			actions.append(enableBtn);
			controls.append(actions);
			if (moveFocus) enableBtn.focus({ preventScroll: true });
		}
	};

	let statusGeneration = 0;
	const loadStatus = (isRetry = false) => {
		const gen = ++statusGeneration;
		if (isRetry) {
			statusLine.hidden = false;
			statusLine.textContent = "Checking notification status…";
		}
		return webPush.getStatus().then(
			(pushStatus) => {
				if (!isMounted() || gen !== statusGeneration) return;
				statusLine.hidden = false;
				renderState(pushStatus, isRetry);
			},
			() => {
				if (!isMounted() || gen !== statusGeneration) return;
				statusLine.hidden = true;
				statusLine.textContent = "";
				renderLoadErrorState(
					controls,
					"Notification settings are unavailable right now. Check your connection and try again.",
					() => loadStatus(true),
					{ doc, embedded: true, focusAlert: isRetry || focusLoadError }
				);
			}
		);
	};
	loadStatus(false);
	return card;
}

/**
 * Shared notification offer lifecycle controller managing startupOffer, recheck,
 * stale-response guards, generation resets, kind deduplication, and card mounting.
 *
 * @param {Document} doc The page document.
 * @param {object|null} webPush The page's Notifications helpers.
 * @param {object} [options]
 * @returns {{ offer: (key?: unknown) => void, recheck: () => void, show: (action: string) => void, hide: () => void, reset: () => void, currentCard: () => HTMLElement|null }}
 */
export function createNotificationOfferController(
	doc,
	webPush,
	{
		canStart = () => true,
		canRecheck = () => true,
		isMounted = () => true,
		canShow = () => true,
		onStart = () => {},
		onMessage = () => {},
		onCardCreated = null,
		onMount = () => {},
		onKeep = null,
		onHide = (card) => {
			card.remove();
		},
	} = {}
) {
	let card = null;
	let kind = null;
	let startedKey = null;
	let stepSeen = null;
	let checking = false;
	let generation = 0;

	const hide = () => {
		if (card) onHide(card);
		card = null;
		kind = null;
	};

	const show = (action) => {
		if (!isMounted()) return;
		if (action !== "offer" && action !== "blocked") {
			hide();
			return;
		}
		if (card && kind === action) {
			if (typeof onKeep === "function") onKeep(card);
			return;
		}
		hide();
		if (!canShow()) return;
		const buildCard = action === "blocked" ? notificationBlockedCard : notificationOfferCard;
		const nextCard = buildCard(doc, webPush, {
			onMessage: (text, msgKind, focus) => onMessage(text, msgKind, focus),
			onDone: () => hide(),
		});
		if (typeof onCardCreated === "function") onCardCreated(nextCard, action);
		card = nextCard;
		kind = action;
		onMount(card);
	};

	const look = (recheck) => {
		const gen = generation;
		const step = typeof webPush?.offerStepNow === "function" ? webPush.offerStepNow() : null;
		// A card on screen when the look began that has gone since (Not now, or turned on) was
		// answered by the person: what WordPress said before that is out of date.
		const cardAtStart = card;
		checking = true;
		webPush.startupOffer({ recheck }).then(
			(action) => {
				if (gen !== generation) return;
				if (cardAtStart !== null && card !== cardAtStart) return;
				stepSeen = step;
				show(action);
			},
			// Settings still offers them; a connection that ended is handled by the shell.
			() => {}
		).finally(() => {
			if (gen === generation) checking = false;
		});
	};

	const offer = (key = true) => {
		if (key === null || startedKey === key) return;
		if (!webPush || typeof webPush.startupOffer !== "function" || !canStart()) return;
		startedKey = key;
		onStart();
		look(false);
	};

	const recheck = () => {
		if (!isMounted() || startedKey === null || checking) return;
		if (!canRecheck() || typeof webPush?.offerStepNow !== "function") return;
		if (!card && webPush.offerStepNow() === stepSeen) return;
		look(true);
	};

	const reset = () => {
		card = null;
		kind = null;
		startedKey = null;
		stepSeen = null;
		checking = false;
		generation += 1;
	};

	return {
		offer,
		recheck,
		show,
		hide,
		reset,
		currentCard: () => card,
	};
}

/**
 * Formats a shepherding visitor's label: "Alan Elder (elder)", with ", not eligible now"
 * for a stored visitor who can no longer be chosen.
 *
 * @param {string} name
 * @param {string} appointment
 * @param {boolean} eligible
 * @returns {string}
 */
export function shepherdingVisitorText(name, appointment, eligible) {
	const role = appointment === "elder"
		? "elder"
		: (appointment === "ministerial_servant" ? "ministerial servant" : (appointment === "publisher" ? "publisher" : ""));
	const text = role ? `${name} (${role})` : name;
	return eligible ? text : `${text}, not eligible now`;
}

/**
 * Builds a native `<fieldset>` with a `<legend>` as its first child, optionally
 * applying inline reset styles so pre-update cached stylesheets do not draw
 * browser default borders or overflow narrow mobile viewports.
 *
 * @param {Document} doc The page document.
 * @param {string} legendText Group label text for the `<legend>`.
 * @param {object} [options]
 * @param {string} [options.className] Class name for the `<fieldset>` (defaults to `"clm-app-fieldset"`).
 * @param {string} [options.legendClassName] Optional class name for the `<legend>`.
 * @param {boolean} [options.inlineReset] Apply inline fieldset/legend style resets for cached stylesheets.
 * @returns {HTMLFieldSetElement}
 */
export function formFieldset(
	doc,
	legendText,
	{
		className = "clm-app-fieldset",
		legendClassName = "",
		inlineReset = false,
	} = {}
) {
	const fieldset = overviewNode(doc, "fieldset", className);
	const legend = overviewNode(doc, "legend", legendClassName, legendText);
	if (inlineReset) {
		// Also set here, not only in the stylesheet: a page that was open before an
		// update loads the shell new beside the stylesheet it already had, which has
		// no rule for the group and would draw the browser's own border around it.
		fieldset.style.cssText = "border:0;margin:0;padding:0;min-width:0";
		legend.style.cssText = "padding:0;margin:0 0 0.35rem;font:inherit";
	}
	fieldset.append(legend);
	return fieldset;
}

/**
 * Builds the shepherding household search and tri-state family group tree fieldset.
 *
 * @param {Document} doc The page document.
 * @param {object} options
 * @param {Array} options.sections Grouped household sections from groupShepherdingHouseholds.
 * @param {string[]} [options.selectedIds] Initially selected household participant IDs.
 * @param {(ids: string[]) => void} [options.onChange] Called on initial sync and whenever selection changes.
 * @param {boolean} [options.inlineReset] Apply inline fieldset/legend style resets for pre-update cached stylesheets.
 * @returns {HTMLFieldSetElement}
 */
export function shepherdingHouseholdPicker(
	doc,
	{
		sections = [],
		selectedIds = [],
		onChange = () => {},
		inlineReset = false,
	} = {}
) {
	const householdField = formFieldset(doc, "Publishers / families visited (sorted by surname)", { inlineReset });

	const householdSearch = doc.createElement("input");
	householdSearch.type = "search";
	householdSearch.placeholder = "Type a name or family";
	householdSearch.autocomplete = "off";
	const filterStatus = createFilterStatusRegion(doc);
	const householdList = overviewNode(doc, "div", "clm-household-list");
	const memberItems = [];
	const groupItems = [];
	const normSearch = (v) => String(v || "").normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
	const addHouseholdRow = (entry, className = "clm-checkbox-row") => {
		const row = overviewNode(doc, "label", className);
		const cb = doc.createElement("input");
		cb.type = "checkbox";
		cb.value = entry.id;
		cb.checked = selectedIds.includes(entry.id);
		const suffix = entry.groupName ? ` — ${entry.groupName}` : "";
		const note = entry.stored ? " (not eligible now)" : "";
		const text = `${entry.displayName}${suffix}${note}`;
		row.append(cb, overviewNode(doc, "span", "", text));
		const item = { entry, cb, row, key: normSearch(`${text} ${entry.familyName || ""} ${entry.lastName || ""}`) };
		memberItems.push(item);
		return item;
	};

	for (const section of sections) {
		if (section.kind === "single") {
			householdList.append(addHouseholdRow(section.entry).row);
			continue;
		}
		const wrap = overviewNode(doc, "div", "clm-household-group");
		const groupRow = overviewNode(doc, "label", "clm-checkbox-row clm-household-group-toggle");
		const groupCb = doc.createElement("input");
		groupCb.type = "checkbox";
		const membersWrap = overviewNode(doc, "div", "clm-household-members");
		const members = section.members.map((m) => {
			const item = addHouseholdRow(m, "clm-checkbox-row clm-household-member");
			membersWrap.append(item.row);
			return item;
		});
		groupRow.append(groupCb, overviewNode(doc, "span", "", `${section.label} (${members.length})`));
		wrap.append(groupRow, membersWrap);
		householdList.append(wrap);
		groupItems.push({ groupCb, labelKey: normSearch(section.label), members, wrap });
	}

	const syncHouseholds = (announce = false) => {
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
		if (announce) {
			// One ticked stays in sight without matching, and is not a result.
			const inFamily = new Set(groupItems.filter((group) => group.labelKey.includes(q)).flatMap((group) => group.members));
			const found = memberItems.filter((item) => item.key.includes(q) || inFamily.has(item)).length;
			filterStatus.announceCount(found, "publisher", "publishers", "No publishers or families match.", q !== "");
		}
		onChange(memberItems.filter((m) => m.cb.checked).map((m) => m.entry.id));
	};

	householdSearch.addEventListener("input", () => syncHouseholds(true));
	for (const item of memberItems) item.cb.addEventListener("change", () => syncHouseholds(false));
	for (const group of groupItems) {
		group.groupCb.addEventListener("change", () => {
			for (const m of group.members) m.cb.checked = group.groupCb.checked;
			syncHouseholds(false);
		});
	}
	syncHouseholds(false);
	householdField.append(coreLabeledControl(doc, "Filter publishers or families", householdSearch), filterStatus.node, householdList);
	householdField.clmClearFilterStatus = filterStatus.clear;
	return householdField;
}

/**
 * Builds the shepherding visiting brothers checkbox picker, prepending any stored
 * ineligible visitors before currently eligible visitors.
 *
 * @param {Document} doc The page document.
 * @param {object} options
 * @param {Array} [options.visitors] Currently eligible visitors from the bundle.
 * @param {Array} [options.storedVisitors] Visitors stored on an existing call.
 * @param {string[]} [options.selectedIds] Initially selected visitor participant IDs.
 * @param {(ids: string[]) => void} [options.onChange] Called whenever selection changes.
 * @param {boolean} [options.inlineReset] Apply inline fieldset/legend style resets for pre-update cached stylesheets.
 * @returns {HTMLFieldSetElement}
 */
export function shepherdingVisitorPicker(
	doc,
	{
		visitors = [],
		storedVisitors = [],
		selectedIds = [],
		onChange = () => {},
		inlineReset = false,
	} = {}
) {
	const visitorsField = formFieldset(doc, "Visiting brothers (2, at least one elder)", { inlineReset });
	const visitorList = overviewNode(doc, "div", "clm-visitor-list");
	// Someone the call has who can no longer be chosen (no longer an elder or ministerial
	// servant, or gone) is listed first, ticked, under the name the call has, so he can
	// be taken off; WordPress checks every visitor again when the date or the list changes.
	const listed = new Set(visitors.map((visitor) => visitor.id));
	const rows = [
		...storedVisitors
			.filter((visitor) => !listed.has(visitor.participantId))
			.map((visitor) => ({ id: visitor.participantId, text: shepherdingVisitorText(visitor.name, visitor.appointment, false) })),
		...visitors.map((visitor) => ({ id: visitor.id, text: shepherdingVisitorText(visitor.displayName, visitor.appointment, true) })),
	];
	let selected = [...selectedIds];
	for (const visitor of rows) {
		const row = overviewNode(doc, "label", "clm-checkbox-row");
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
		row.append(cb, overviewNode(doc, "span", "", visitor.text));
		visitorList.append(row);
	}
	visitorsField.append(visitorList);
	return visitorsField;
}

/**
 * Human-readable label for which meetings an away-dates period covers.
 *
 * @param {string} days
 * @returns {string}
 */
export function awayDaysLabel(days) {
	if (days === "midweek") return "Midweek meeting only";
	if (days === "weekend") return "Weekend meeting only";
	return "Both meetings";
}

let awayConfirmPromptCounter = 0;

/**
 * Renders the list of recorded away-date periods (or the empty-state paragraph).
 *
 * @param {Document} doc The page document.
 * @param {Array} periods Parsed away-date periods.
 * @param {object} [options]
 * @param {(isoDate: string) => string} [options.formatDate]
 * @param {(period: object, range: string) => void} [options.onRemove]
 * @param {boolean} [options.confirmInline]
 * @returns {HTMLElement}
 */
export function awayDatesPeriodList(
	doc,
	periods = [],
	{
		formatDate = (iso) => iso,
		onRemove = () => {},
		confirmInline = false,
	} = {}
) {
	if (periods.length === 0) {
		return overviewNode(doc, "p", "clm-empty-state", "No upcoming away dates are recorded.");
	}
	const list = overviewNode(doc, "div", "clm-away-list");
	let disarmActive = null;
	for (const period of periods) {
		const row = overviewNode(doc, "article", "clm-app-card");
		const range = period.start === period.end
			? formatDate(period.start)
			: `${formatDate(period.start)} – ${formatDate(period.end)}`;
		row.append(
			overviewNode(doc, "p", "clm-assignment-title", range),
			overviewNode(doc, "p", "clm-help", awayDaysLabel(period.days))
		);
		if (period.note) row.append(overviewNode(doc, "p", "", period.note));
		if (period.addedInApp && period.key) {
			const remove = overviewNode(doc, "button", "clm-app-button--danger", "Remove");
			remove.type = "button";
			remove.setAttribute("aria-label", accessibleLabel("Remove", range));
			if (confirmInline) {
				awayConfirmPromptCounter += 1;
				const promptId = `clm-away-confirm-prompt-${awayConfirmPromptCounter}`;
				const confirmBox = overviewNode(doc, "div", "clm-away-confirm");
				confirmBox.hidden = true;
				confirmBox.setAttribute("role", "group");
				confirmBox.setAttribute("aria-labelledby", promptId);
				const confirmPrompt = overviewNode(doc, "p", "clm-help", `Remove away dates ${range}?`);
				confirmPrompt.id = promptId;
				const confirmActions = overviewNode(doc, "div", "clm-away-confirm-actions");
				const confirmBtn = overviewNode(doc, "button", "clm-app-button--danger", "Remove away dates");
				confirmBtn.type = "button";
				confirmBtn.setAttribute("aria-label", accessibleLabel("Remove away dates", range));
				const cancelBtn = overviewNode(doc, "button", "clm-button", "Cancel");
				cancelBtn.type = "button";
				const disarm = (restoreFocus = false) => {
					confirmBox.hidden = true;
					remove.hidden = false;
					if (disarmActive === disarm) disarmActive = null;
					if (restoreFocus) remove.focus?.();
				};
				remove.addEventListener("click", () => {
					if (disarmActive && disarmActive !== disarm) disarmActive(false);
					disarmActive = disarm;
					remove.hidden = true;
					confirmBox.hidden = false;
					confirmBtn.focus?.();
				});
				cancelBtn.addEventListener("click", () => disarm(true));
				confirmBtn.addEventListener("click", () => onRemove(period, range));
				confirmActions.append(confirmBtn, cancelBtn);
				confirmBox.append(confirmPrompt, confirmActions);
				row.append(remove, confirmBox);
			} else {
				remove.addEventListener("click", () => onRemove(period, range));
				row.append(remove);
			}
		} else {
			row.append(overviewNode(doc, "p", "clm-help", "Recorded in WordPress."));
		}
		list.append(row);
	}
	return list;
}

export const AWAY_DATES_INTRO_TEXT = "Add the days you\u2019ll be away so planners avoid giving you new parts then. Any parts you already have stay yours until a planner replaces you.";
export const AWAY_DATES_SAVED_TEXT = "Away dates saved.";
export const AWAY_CLASH_TITLE = "Parts already assigned on these dates";
export const AWAY_CLASH_BODY = "You still have these parts on your away dates until a planner replaces you. Saving your dates does not tell the planner.";
export const AWAY_CLASH_ASK = "For each part you can\u2019t do, tap \u201cCan\u2019t do this part?\u201d.";
export const AWAY_CLASH_HOSPITALITY_TEXT = "If you can\u2019t host the visiting speaker, withdraw your hospitality on that talk.";
export const AWAY_CLASH_ALREADY_NOTIFIED_TEXT = "Notice already sent.";
export const AWAY_CLASH_TOO_SOON_TEXT = "This part is too soon to tell them in the app. Tell whoever schedules it directly.";
export const AWAY_CLASH_CANT_DO_LABEL = "Can\u2019t do this part?";

/**
 * Non-blocking warning panel listing parts already assigned on saved away dates.
 *
 * @param {Document} doc The page document.
 * @param {readonly {date: string, label: string, noticeTarget: string|null, canNotify: boolean, alreadyNotified: boolean, isHospitalityHost: boolean}[]} clashes
 * @param {{
 *   formatDate?: (iso: string) => string,
 *   onCantDo?: ((clash: {date: string, label: string, noticeTarget: string|null, canNotify: boolean, alreadyNotified: boolean, isHospitalityHost: boolean}) => void)|null,
 * }} [options]
 * @returns {HTMLElement|null}
 */
export function awayDatesClashWarning(
	doc,
	clashes,
	{
		formatDate = (iso) => iso,
		onCantDo = null,
	} = {}
) {
	if (!Array.isArray(clashes) || clashes.length === 0) return null;
	const panel = overviewNode(doc, "section", "clm-app-notice clm-app-notice--warning clm-away-clashes");
	panel.setAttribute("role", "status");
	panel.dataset.clmAwayClashes = "true";
	const title = overviewNode(doc, "h3", "clm-section-title", AWAY_CLASH_TITLE);
	// The dialog starts here after a save (see showAwayClashWarning).
	title.setAttribute("tabindex", "-1");
	const asks = typeof onCantDo === "function" && clashes.some((clash) => clash.canNotify && clash.noticeTarget);
	panel.append(title, overviewNode(doc, "p", "clm-help", asks ? `${AWAY_CLASH_BODY} ${AWAY_CLASH_ASK}` : AWAY_CLASH_BODY));
	const list = overviewNode(doc, "div", "clm-away-clash-list");
	for (const clash of clashes) {
		const row = overviewNode(doc, "article", "clm-app-card clm-away-clash-row");
		const dateText = formatDate(clash.date);
		row.append(overviewNode(doc, "strong", "", `${dateText} \u2014 ${clash.label}`));
		if (clash.isHospitalityHost) {
			row.append(overviewNode(doc, "p", "clm-help", AWAY_CLASH_HOSPITALITY_TEXT));
		} else if (clash.alreadyNotified) {
			row.append(overviewNode(doc, "p", "clm-help", AWAY_CLASH_ALREADY_NOTIFIED_TEXT));
		} else if (clash.canNotify && clash.noticeTarget && typeof onCantDo === "function") {
			const button = overviewNode(doc, "button", "clm-button", AWAY_CLASH_CANT_DO_LABEL);
			button.type = "button";
			button.dataset.clmAwayClashTarget = clash.noticeTarget;
			button.setAttribute("aria-label", accessibleLabel(AWAY_CLASH_CANT_DO_LABEL, `${clash.label} on ${dateText}`));
			button.addEventListener("click", () => onCantDo(clash));
			row.append(button);
		} else {
			row.append(overviewNode(doc, "p", "clm-help", AWAY_CLASH_TOO_SOON_TEXT));
		}
		list.append(row);
	}
	panel.append(list);
	return panel;
}

/**
 * Bring the warning on screen, with the focus on its heading: the dialog is long, and VoiceOver
 * does not read a live region that is put on the page already filled.
 *
 * @param {HTMLElement|null} warning From awayDatesClashWarning, on the page.
 */
export function showAwayClashWarning(warning) {
	if (!warning) return;
	warning.scrollIntoView?.({ block: "start" });
	warning.querySelector?.("h3")?.focus?.({ preventScroll: true });
}

/**
 * The clashing parts after "Can’t do this part?" was sent for one of them, refused or closed.
 *
 * @template {{noticeTarget: string|null, canNotify: boolean, alreadyNotified: boolean}} T
 * @param {readonly T[]} clashes
 * @param {{
 *   notices?: readonly {target: string}[]|null,
 *   target?: string|null,
 *   refusal?: string,
 * }} [after] The person's notices now, and the code WordPress refused [target] with.
 * @returns {T[]}
 */
export function awayClashesAfterNotice(clashes, { notices = null, target = null, refusal = "" } = {}) {
	const sent = new Set((notices ?? []).map((notice) => notice.target));
	const code = String(refusal || "").replace(/^clm_/u, "");
	return clashes.flatMap((clash) => {
		if (clash.noticeTarget === null) return [clash];
		const refused = clash.noticeTarget === target ? code : "";
		if (sent.has(clash.noticeTarget) || refused === "notice_exists") {
			return [{ ...clash, canNotify: false, alreadyNotified: true }];
		}
		// Somebody else has the part now, or its meeting was cancelled.
		if (refused === "notice_part_not_found" || refused === "notice_part_cancelled") return [];
		return [refused === "notice_too_late" ? { ...clash, canNotify: false } : clash];
	});
}

/**
 * The clashing parts after away dates were added or removed. WordPress names only the parts of the
 * dates just added, so those shown before stay while dates that are still saved cover them. A part
 * in both is as WordPress has it now.
 *
 * @template {{date: string, label: string, noticeTarget: string|null}} T
 * @param {readonly T[]} earlier The parts shown until now.
 * @param {{periods: readonly {start: string, end: string}[], clashes?: readonly T[]}} updated From parseAwayDates.
 * @returns {T[]} Soonest first.
 */
export function awayClashesAfterChange(earlier, { periods, clashes = [] }) {
	const key = (clash) => clash.noticeTarget ?? `${clash.date}|${clash.label}`;
	const named = new Set(clashes.map(key));
	return [
		...earlier.filter((clash) => !named.has(key(clash))
			&& periods.some((period) => period.start <= clash.date && clash.date <= period.end)),
		...clashes,
	].sort((a, b) => (a.date < b.date ? -1 : Number(a.date > b.date)));
}

/**
 * Builds the "Add away dates" form, or an optional explanation paragraph (or null)
 * when data.canAdd is false.
 *
 * @param {Document} doc The page document.
 * @param {object} data Parsed away-dates payload.
 * @param {object} [options]
 * @param {(payload: { start: string, end: string, days: string, note: string }) => void} [options.onSubmit]
 * @param {string} [options.cannotAddMessage]
 * @returns {HTMLElement|null}
 */
export function awayDatesAddForm(
	doc,
	data,
	{
		onSubmit = () => {},
		cannotAddMessage = "",
	} = {}
) {
	if (!data?.canAdd) {
		return cannotAddMessage ? overviewNode(doc, "p", "clm-help", cannotAddMessage) : null;
	}
	const form = overviewNode(doc, "form", "clm-app-form");
	form.append(overviewNode(doc, "h3", "clm-section-title", "Add away dates"));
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
	daysSelect.value = "both";
	const noteInput = doc.createElement("textarea");
	noteInput.rows = 2;
	noteInput.maxLength = data.noteMaxLength;
	noteInput.placeholder = "Optional note for schedulers";
	noteInput.value = "";
	const saveBtn = overviewNode(doc, "button", "clm-button clm-button--primary", "Save away dates");
	saveBtn.type = "submit";
	form.append(
		coreLabeledControl(doc, "First day away", startInput),
		coreLabeledControl(doc, "Last day away", endInput),
		coreLabeledControl(doc, "Meetings missed", daysSelect),
		coreLabeledControl(doc, `Note (optional, up to ${data.noteMaxLength} characters)`, noteInput),
		saveBtn
	);
	form.addEventListener("submit", (event) => {
		event.preventDefault();
		onSubmit({
			start: startInput.value,
			end: endInput.value,
			days: daysSelect.value,
			note: (noteInput.value || "").trim(),
		});
	});
	return form;
}

/** Whole minutes as "3 h", "30 min", or "3 h 30 min". */
function formatPioneerMinutes(minutes) {
	const wholeHours = Math.floor(minutes / 60);
	const rest = minutes % 60;
	return [...(wholeHours > 0 ? [`${wholeHours} h`] : []), ...(rest > 0 || wholeHours === 0 ? [`${rest} min`] : [])].join(" ");
}

/**
 * "Use my pioneer log" under the hours of a month's own report, the same in both web apps: it reads
 * the log at each tap, fills in the boxes, and offers to carry the minutes left over forward.
 * Nothing is sent as a report here, and nothing changes before a tap. Null for a report that is
 * not the person's own, and for someone who keeps no log: it is for a regular or special pioneer,
 * a field missionary and an approved auxiliary pioneer, as GET me said ([profile]).
 *
 * @param {Document} doc
 * @param {{
 *   profile: { pioneerHours?: boolean, pioneerHoursAuxiliary?: boolean, pioneerHoursTotals?: boolean }|null,
 *   person: { isSelf: boolean, pioneerStatus?: string, reportsCredit?: boolean },
 *   entry: { year: number, month: number, due: boolean },
 *   label: string,
 *   hours: HTMLInputElement,
 *   credit: HTMLInputElement,
 *   onFilled: () => void,
 *   request: (method: string, path: string, options: { query?: Record<string, string>, body?: object }) => Promise<any>,
 *   onError: (error: unknown, fallback: string, block: HTMLElement) => void|Promise<void>,
 * }} report `credit` is on the form only when the person reports credit hours.
 * @returns {HTMLElement|null}
 */
export function pioneerLogReportBlock(doc, { profile, person, entry, label, hours, credit, onFilled, request, onError }) {
	const auxiliary = profile?.pioneerHoursAuxiliary === true && profile.pioneerHours !== true;
	const totals = profile?.pioneerHoursTotals === true && profile.pioneerHours !== true && !auxiliary;
	const ongoing = typeof person.pioneerStatus === "string" && person.pioneerStatus !== "none";
	const available = profile?.pioneerHours === true || auxiliary || totals;
	const keepsLog = person.pioneerStatus === "regular" || (ongoing && totals) || (person.pioneerStatus === "none" && auxiliary);
	if (person.isSelf !== true || !available || !keepsLog) return null;
	const reportsCredit = person.reportsCredit === true;
	const block = overviewNode(doc, "div", "clm-report-pioneer-prefill");
	const prefillBtn = overviewNode(doc, "button", "clm-button clm-report-prefill", "Use my pioneer log");
	prefillBtn.type = "button";
	prefillBtn.dataset.clmPioneerPrefill = "true";
	prefillBtn.setAttribute("aria-label", accessibleLabel("Use my pioneer log", `for ${label}`));
	const carryBtn = overviewNode(doc, "button", "clm-button clm-report-carry-forward", "Carry forward");
	carryBtn.type = "button";
	carryBtn.dataset.clmPioneerCarryForward = "true";
	carryBtn.hidden = true;
	// On the page, empty, before its first words: VoiceOver does not read the first words
	// of a live region that was display: none until they were written (the CSS takes an
	// empty one out of sight, not out of the accessibility tree).
	const note = overviewNode(doc, "p", "clm-help clm-report-pioneer-note", "");
	note.setAttribute("role", "status");
	block.append(prefillBtn, carryBtn, note);

	prefillBtn.addEventListener("click", async () => {
		try {
			await runWithBusyButtonFocus(prefillBtn, async () => {
				carryBtn.hidden = true;
				// A service year runs from 1 September to 31 August.
				const serviceYear = String(entry.month >= 9 ? entry.year + 1 : entry.year);
				const raw = await request("GET", "pioneer-hours", {
					query: { serviceYear, ...(auxiliary ? { auxiliary: "1" } : totals ? { totals: "1" } : {}) },
				});
				const months = Array.isArray(raw?.months) ? raw.months : [];
				const match = months.find((item) => item && item.year === entry.year && item.month === entry.month);
				const loggedMinutes = Number(match?.minutes) || 0;
				// An auxiliary pioneer's report counts time in the ministry only.
				const creditMinutes = raw?.mode === "auxiliary" ? 0 : Number(match?.creditMinutes) || 0;
				if (loggedMinutes + creditMinutes === 0) {
					// Nothing logged is not a report of 0 hours: what is typed stays.
					note.textContent = `No pioneer hours are logged for ${label}.`;
					return;
				}
				// Credit time never goes into the hours: it has its own box, in hundredths of an hour.
				const wholeHours = Math.floor(loggedMinutes / 60);
				const leftoverMinutes = loggedMinutes % 60;
				const filledCredit = reportsCredit && creditMinutes > 0;
				// With the credit box both boxes become what the log holds, so a kind of time that is
				// not logged (any more) empties its box, and the note says so when it held a figure.
				const emptied = [
					...(reportsCredit && loggedMinutes === 0 && hours.value !== "" ? ["ministry"] : []),
					...(reportsCredit && creditMinutes === 0 && credit.value !== "" ? ["credit"] : []),
				].map((kind) => ` No ${kind} hours are logged, so that box was emptied.`).join("");
				if (loggedMinutes > 0 || reportsCredit) hours.value = loggedMinutes > 0 ? String(wholeHours) : "";
				if (reportsCredit) credit.value = filledCredit ? String(Math.round(creditMinutes / 0.6) / 100) : "";
				onFilled();
				const filled = [
					...(loggedMinutes > 0 ? [`${wholeHours} ${wholeHours === 1 ? "hour" : "hours"}`] : []),
					...(filledCredit ? [`${credit.value} credit ${credit.value === "1" ? "hour" : "hours"}`] : []),
				].join(" and ");
				const leftoverPart = leftoverMinutes > 0 ? ` ${leftoverMinutes} min left over.` : "";
				const creditLeftOut = creditMinutes > 0 && !filledCredit;
				const creditPart = creditLeftOut ? ` Your credit time (${formatPioneerMinutes(creditMinutes)}) is not included.` : "";
				note.textContent = `${filled ? `Filled in ${filled} from your pioneer log.` : ""}${leftoverPart}${creditPart}${emptied}`.trim();
				// An older plugin counts the credit time among what is left over, so nothing is carried there.
				if (leftoverMinutes > 0 && entry.due === true && !creditLeftOut) {
					carryBtn.hidden = false;
					carryBtn.disabled = false;
					carryBtn.setAttribute("aria-label", accessibleLabel("Carry forward", `${leftoverMinutes} min from ${label}`));
				}
			});
		} catch (error) {
			await onError(error, "Your pioneer hours could not be loaded.", block);
		}
	});

	carryBtn.addEventListener("click", async () => {
		try {
			await runWithBusyButtonFocus(carryBtn, async () => {
				const result = await request("POST", "pioneer-hours/carry-forward", {
					body: { year: entry.year, month: entry.month, ...(reportsCredit ? { separateCredit: true } : {}) },
				});
				carryBtn.hidden = true;
				const [year, month, day] = isValidIsoDate(result?.targetDate) ? result.targetDate.split("-").map(Number) : [];
				const target = year ? `${day} ${SCHEDULE_MONTHS[month - 1]} ${year}` : "the 1st of next month";
				// Said once, by the note: the button that had the focus is gone, so it goes
				// to the one beside the note.
				note.textContent = `Carried ${Number(result?.carriedMinutes) || 0} min forward to ${target}.`;
				focusElement(prefillBtn);
			});
		} catch (error) {
			await onError(error, "Leftover minutes could not be carried forward.", block);
		}
	});
	return block;
}

/**
 * Formats a personal territory card heading: "Territory 14 · Oakridge North"
 * (or "Territory 14" when locality is absent).
 *
 * @param {{ number: number, locality?: string|null }} card
 * @returns {string}
 */
export function personalTerritoryCardTitle(card) {
	return card?.locality ? `Territory ${card.number} · ${card.locality}` : `Territory ${card?.number ?? ""}`;
}

/**
 * Computes the due status badge text, semantic tone, and CSS class for a personal territory card.
 *
 * @param {{ dueDate: string, isDueSoon?: boolean, isOverdue?: boolean }} card
 * @param {(isoDate: string) => string} [formatDate]
 * @returns {{ text: string, tone: "overdue"|"due_soon"|"normal", className: string }}
 */
export function personalTerritoryDueBadge(card, formatDate = shortSiteDate) {
	const due = formatDate(card.dueDate);
	if (card.isOverdue) {
		return Object.freeze({
			text: `Overdue · due ${due}`,
			tone: "overdue",
			className: "clm-badge clm-badge--cancelled",
		});
	}
	if (card.isDueSoon) {
		return Object.freeze({
			text: `Due soon · due ${due}`,
			tone: "due_soon",
			className: "clm-badge clm-badge--review",
		});
	}
	return Object.freeze({
		text: `Due ${due}`,
		tone: "normal",
		className: "clm-badge",
	});
}

/**
 * Derives the shared personal territory view state from a parsed GET my-territories payload.
 * Suppresses new requests whenever an entry with status === "open" already exists.
 *
 * @param {{ today?: string, cards?: Array, requests?: Array }|null} personal
 */
export function personalTerritoryViewState(personal) {
	const cards = Array.isArray(personal?.cards) ? personal.cards : [];
	const requests = Array.isArray(personal?.requests) ? personal.requests : [];
	const openRequests = requests.filter((request) => request?.status === "open");
	const decidedRequests = requests.filter((request) => request?.status !== "open");
	const hasOpenRequest = openRequests.length > 0;
	return Object.freeze({
		today: typeof personal?.today === "string" ? personal.today : "",
		cards,
		requests,
		openRequests,
		decidedRequests,
		hasOpenRequest,
		canRequest: !hasOpenRequest,
	});
}

/**
 * Builds the tinted pending-request status card shown when an open personal territory
 * request is already waiting for an answer.
 *
 * @param {Document} doc
 * @param {Array<{ note?: string|null }>} openRequests
 * @returns {HTMLDivElement}
 */
export function personalTerritoryRequestStatusCard(doc, openRequests = []) {
	const box = overviewNode(doc, "div", "clm-app-notice clm-app-notice--info clm-territory-pending-card");
	box.setAttribute("role", "status");
	box.append(overviewNode(doc, "p", "clm-territory-pending-title", "Your request for a personal territory is waiting for an answer."));
	for (const request of openRequests) {
		const note = typeof request?.note === "string" ? request.note.trim() : "";
		const line = note ? `Pending — ${note}` : "Pending";
		box.append(overviewNode(doc, "p", "clm-help clm-territory-pending-detail", line));
	}
	return box;
}

/**
 * Builds the unified two-step personal territory return control:
 * Step 1 renders "Return card" (never submits on first click).
 * Step 2 reveals the inline "Return this territory card" box with Date completed
 * (min = card.dateAssigned, max = today), "Confirm return", and "Cancel".
 *
 * @param {Document} doc
 * @param {object} options
 * @param {object} options.card
 * @param {string} options.today
 * @param {(isoDate: string) => string} [options.formatDate]
 * @param {(dateCompleted: string) => (void|Promise<void>)} [options.onConfirm]
 * @param {(message: string) => void} [options.onValidationError]
 * @param {() => void} [options.onCancel] Called once Cancel has brought "Return card" back.
 * @param {string} [options.buttonClass]
 * @param {string} [options.primaryButtonClass]
 * @param {string} [options.secondaryButtonClass]
 * @param {string} [options.returnControlName]
 * @returns {HTMLDivElement}
 */
export function personalTerritoryReturnFlow(
	doc,
	{
		card,
		today,
		formatDate = shortSiteDate,
		onConfirm = () => {},
		onValidationError = () => {},
		onCancel = () => {},
		buttonClass = "clm-button",
		primaryButtonClass = "clm-button clm-button--primary",
		secondaryButtonClass = "clm-button clm-territory-secondary",
		returnControlName = "",
	} = {}
) {
	const container = overviewNode(doc, "div", "clm-territory-actions");
	const title = personalTerritoryCardTitle(card);

	const showStepOne = (restoreFocus = false) => {
		const openBtn = overviewNode(doc, "button", buttonClass, "Return card");
		openBtn.type = "button";
		openBtn.setAttribute("aria-label", accessibleLabel("Return card", title));
		if (returnControlName) openBtn.dataset.clmTerritoryControl = returnControlName;
		openBtn.addEventListener("click", () => showStepTwo());
		container.replaceChildren(openBtn);
		if (restoreFocus && typeof openBtn.focus === "function") {
			openBtn.focus({ preventScroll: true });
		}
	};

	const showStepTwo = () => {
		const form = overviewNode(doc, "div", "clm-app-form clm-territory-form");
		form.setAttribute("role", "group");
		form.setAttribute("aria-label", "Return this territory card");

		const dateInput = doc.createElement("input");
		dateInput.type = "date";
		dateInput.required = true;
		dateInput.value = today;
		dateInput.max = today;
		if (card?.dateAssigned) dateInput.min = card.dateAssigned;

		const confirmBtn = overviewNode(doc, "button", primaryButtonClass, "Confirm return");
		confirmBtn.type = "button";
		const cancelBtn = overviewNode(doc, "button", secondaryButtonClass, "Cancel");
		cancelBtn.type = "button";

		confirmBtn.addEventListener("click", () => {
			const value = dateInput.value;
			if (!isValidIsoDate(value)) {
				onValidationError("Choose a date.");
				return;
			}
			if (value > today) {
				onValidationError("The date cannot be after today.");
				return;
			}
			if (card?.dateAssigned && value < card.dateAssigned) {
				onValidationError(`This card was assigned on ${formatDate(card.dateAssigned)}. Choose that day or later.`);
				return;
			}
			confirmBtn.disabled = true;
			cancelBtn.disabled = true;
			let sent;
			try {
				sent = Promise.resolve(onConfirm(value));
			} catch (error) {
				onValidationError(error instanceof Error && error.message ? error.message : "The card could not be returned.");
				sent = Promise.resolve();
			}
			sent.finally(() => {
				confirmBtn.disabled = false;
				cancelBtn.disabled = false;
			});
		});

		cancelBtn.addEventListener("click", () => {
			showStepOne(true);
			onCancel();
		});

		form.append(
			overviewNode(doc, "p", "clm-territory-form-title", "Return this territory card"),
			coreLabeledControl(doc, "Date completed", dateInput),
			confirmBtn,
			cancelBtn
		);
		container.replaceChildren(form);
		if (typeof dateInput.focus === "function") {
			dateInput.focus({ preventScroll: true });
		}
	};

	showStepOne(false);
	return container;
}

/**
 * Builds the Map (S-12) section nodes: heading, verified map image (or loading/error/empty state),
 * and the "Roads on this card" text alternative when highlighted roads are present.
 *
 * @param {Document} doc
 * @param {{ info?: object|null, mapUrl?: string|null, loading?: boolean, error?: string }|null} detail
 * @param {number|string} cardNumber
 * @param {object} [options]
 * @param {string} [options.emptyMessage]
 * @returns {HTMLElement[]}
 */
export function personalTerritoryMapNodes(
	doc,
	detail,
	cardNumber,
	{
		emptyMessage = "This card has no map yet. Ask the territory servant.",
	} = {}
) {
	const nodes = [overviewNode(doc, "h3", "clm-territory-title", "Map (S-12)")];
	const info = detail?.info ?? null;
	if (detail?.mapUrl) {
		const image = doc.createElement("img");
		image.className = "clm-territory-map";
		image.src = detail.mapUrl;
		image.alt = `Map of territory ${cardNumber}`;
		nodes.push(image);
	} else if (detail?.error) {
		nodes.push(overviewNode(doc, "p", "clm-app-notice clm-app-notice--error", detail.error));
	} else if (detail?.loading) {
		nodes.push(overviewNode(doc, "p", "clm-help", "Loading the card…"));
	} else {
		nodes.push(overviewNode(doc, "p", "clm-empty-state", emptyMessage));
	}
	if (info && Array.isArray(info.highlightedRoads) && info.highlightedRoads.length > 0) {
		nodes.push(overviewNode(doc, "h3", "clm-territory-title", "Roads on this card"));
		const roads = overviewNode(doc, "ul", "clm-territory-roads");
		for (const road of info.highlightedRoads) {
			roads.append(overviewNode(doc, "li", "", road));
		}
		nodes.push(roads);
	}
	return nodes;
}

/**
 * Builds the unified personal territory card detail summary section:
 * card title, assigned date, due status badge pill, group label, and two-step return flow.
 *
 * @param {Document} doc
 * @param {object} options
 * @param {object} options.card
 * @param {string} options.today
 * @param {(isoDate: string) => string} [options.formatDate]
 * @param {(dateCompleted: string) => (void|Promise<void>)} [options.onConfirmReturn]
 * @param {(message: string) => void} [options.onValidationError]
 * @param {() => void} [options.onCancel] Called once Cancel has brought "Return card" back.
 * @param {string} [options.headingTag]
 * @param {string} [options.headingId]
 * @param {string} [options.sectionClass]
 * @param {string} [options.buttonClass]
 * @param {string} [options.primaryButtonClass]
 * @param {string} [options.secondaryButtonClass]
 * @param {string} [options.returnControlName]
 * @returns {HTMLElement}
 */
export function personalTerritoryDetailSection(
	doc,
	{
		card,
		today,
		formatDate = shortSiteDate,
		onConfirmReturn = () => {},
		onValidationError = () => {},
		onCancel = () => {},
		headingTag = "h2",
		headingId = "clm-territory-card-title",
		sectionClass = "clm-territory-section",
		buttonClass = "clm-button",
		primaryButtonClass = "clm-button clm-button--primary",
		secondaryButtonClass = "clm-button clm-territory-secondary",
		returnControlName = "",
	} = {}
) {
	const section = overviewNode(doc, "section", sectionClass);
	if (headingId) section.setAttribute("aria-labelledby", headingId);
	const heading = overviewNode(doc, headingTag, "clm-section-title", personalTerritoryCardTitle(card));
	if (headingId) heading.id = headingId;

	const meta = overviewNode(doc, "div", "clm-territory-meta");
	meta.append(overviewNode(doc, "p", "clm-territory-holder", `Assigned ${formatDate(card.dateAssigned)}`));
	const badge = personalTerritoryDueBadge(card, formatDate);
	const badgeWrap = overviewNode(doc, "p", "clm-territory-badge-row");
	const typeBadge = territoryTypeBadge(doc, card);
	if (typeBadge) badgeWrap.append(typeBadge);
	badgeWrap.append(overviewNode(doc, "span", badge.className, badge.text));
	meta.append(badgeWrap);
	if (card?.groupLabel) {
		meta.append(overviewNode(doc, "p", "clm-help", `Group: ${card.groupLabel}`));
	}

	section.append(
		heading,
		meta,
		personalTerritoryReturnFlow(doc, {
			card,
			today,
			formatDate,
			onConfirm: onConfirmReturn,
			onValidationError,
			onCancel,
			buttonClass,
			primaryButtonClass,
			secondaryButtonClass,
			returnControlName,
		})
	);
	return section;
}

const RETRY_FOCUSABLE_SELECTOR = 'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
const RETRY_HEADING_SELECTOR = "h1, h2, h3, h4, h5, h6";

function isNaturallyFocusableElement(el) {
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

function focusRetryRestorableTarget(target) {
	if (!target || typeof target.focus !== "function" || target.isConnected === false) return false;
	if (isNaturallyFocusableElement(target)) {
		focusElement(target);
	} else {
		focusSectionHeading(target);
	}
	return true;
}

function hasFocusDropped(doc) {
	const active = doc?.activeElement ?? null;
	if (!active) return true;
	if (active === doc?.body || active === doc?.documentElement) return true;
	if (active.isConnected === false) return true;
	return false;
}

function isErrorCardDetached(card, container) {
	if (typeof card?.isConnected === "boolean") return !card.isConnected;
	if (container && Array.isArray(container.children)) return !container.children.includes(card);
	return false;
}

/**
 * Renders a shared inline load-error state with an accessible alert message, a
 * persistent polite status live region, and a full-width primary retry button that
 * stays focusable with aria-disabled/aria-busy while a retry is in flight.
 *
 * @param {HTMLElement|null} container Host element whose children are replaced when replace is not false.
 * @param {string} message Plain-language error message shown inside the alert box.
 * @param {() => (void|Promise<unknown>)} onRetry Callback invoked when Try again is tapped.
 * @param {object} [options]
 * @param {Document|null} [options.doc] Document used to create nodes.
 * @param {string} [options.title] Optional heading displayed above the alert.
 * @param {string} [options.buttonLabel] Retry button label (default "Try again").
 * @param {string} [options.retryingLabel] Retry button label while in flight (default "Trying again…").
 * @param {string} [options.loadingText] Optional status line announced inside the card while retrying.
 * @param {boolean} [options.embedded] Omit outer card chrome when rendered inside an existing card or dialog.
 * @param {boolean} [options.disabled] Initial busy/disabled state (e.g. when a reload is already running).
 * @param {boolean} [options.focusAlert] Move focus to the heading or alert when rendered (default true).
 * @param {boolean} [options.replace] Replace container children when container is provided (default true).
 * @param {HTMLElement|(() => (HTMLElement|null|void))|null} [options.focusTarget] Element or callback resolving the focus target after the error card detaches on retry.
 * @returns {{ card: HTMLElement, alert: HTMLElement, retryButton: HTMLButtonElement, statusLine: HTMLElement }}
 */
export function renderLoadErrorState(
	container,
	message,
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
	const card = overviewNode(
		d,
		embedded ? "div" : "section",
		embedded ? "clm-load-error-card clm-load-error-card--embedded" : "clm-settings-card clm-load-error-card"
	);
	let heading = null;
	if (title) {
		heading = overviewNode(d, "h2", "clm-section-title", title);
		heading.setAttribute("tabindex", "-1");
		card.append(heading);
	}
	const alert = overviewNode(d, "p", "clm-load-error-alert", String(message || "Could not load this content. Check your connection and try again."));
	alert.setAttribute("role", "alert");
	alert.setAttribute("tabindex", "-1");

	const retryButton = overviewNode(
		d,
		"button",
		"clm-button clm-button--primary clm-load-error-retry",
		disabled ? retryingLabel : buttonLabel
	);
	retryButton.type = "button";
	retryButton.dataset.clmRetry = "1";
	retryButton.setAttribute("aria-disabled", disabled ? "true" : "false");
	retryButton.setAttribute("aria-busy", disabled ? "true" : "false");

	const statusLine = overviewNode(d, "p", "clm-help clm-load-error-loading", "");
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

			if (isErrorCardDetached(card, container)) {
				if (hasFocusDropped(d)) {
					if (focusTarget !== null && focusTarget !== undefined) {
						const resolved = typeof focusTarget === "function" ? focusTarget() : focusTarget;
						focusRetryRestorableTarget(resolved);
					} else if (container && container.isConnected !== false) {
						const fallback = container.querySelector?.(RETRY_HEADING_SELECTOR)
							|| container.querySelector?.(RETRY_FOCUSABLE_SELECTOR)
							|| container;
						focusRetryRestorableTarget(fallback);
					}
				}
			} else if (hasFocusDropped(d)) {
				focusElement(retryButton);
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

/* ---------------- When each publisher was last visited ------------ */

/**
 * Parse GET /shepherding-calls/overview (plugin 0.1.323): every publisher in the congregation
 * now with the date of the last recorded visit, in WordPress's order (those due, those skipped,
 * the rest). It holds no notes and is never saved for offline use.
 */
export function parseShepherdingOverview(raw) {
	const invalid = () => new Error("Invalid last visits response.");
	if (!raw || typeof raw !== "object" || Array.isArray(raw) || !isValidIsoDate(raw.today) || !Array.isArray(raw.publishers)) throw invalid();
	if (raw.publishers.length > SHEPHERDING_MAX_PEOPLE) throw new Error("Too many publishers in the last visits.");
	const optionalDate = (value) => {
		if (value === null || value === undefined) return null;
		if (!isValidIsoDate(value)) throw invalid();
		return value;
	};
	const publishers = raw.publishers.map((person) => {
		if (!person || typeof person !== "object" || Array.isArray(person)) throw invalid();
		const id = boundedCleanSingleLine(person.id, "publisher id", 128);
		if (!ID_PATTERN.test(id) || typeof person.due !== "boolean") throw invalid();
		return Object.freeze({
			id,
			displayName: boundedCleanSingleLine(person.displayName, "publisher name", PERSON_NAME_LIMIT),
			groupName: cleanOptionalSingleLine(person.groupName, "group name", 120) || "",
			lastVisitDate: optionalDate(person.lastVisitDate),
			due: person.due,
			skippedUntil: optionalDate(person.skippedUntil),
			visitPlanned: person.visitPlanned === true,
			plannedVisitDate: optionalDate(person.plannedVisitDate),
		});
	});
	return Object.freeze({
		today: raw.today,
		dueAfterMonths: Number.isInteger(raw.dueAfterMonths) && raw.dueAfterMonths > 0 ? raw.dueAfterMonths : 12,
		ownFamilyLeftOut: raw.ownFamilyLeftOut === true,
		skipUntil: optionalDate(raw.skipUntil),
		publishers: Object.freeze(publishers),
	});
}

/** "8 of 74 due", with how many of those have no visit recorded, and how many are skipped. */
export function shepherdingDueText(publishers) {
	const due = publishers.filter((person) => person.due);
	const unrecorded = due.filter((person) => person.lastVisitDate === null).length;
	const skipped = publishers.filter((person) => person.skippedUntil).length;
	return `${due.length} of ${publishers.length} due${unrecorded > 0 ? `, including ${unrecorded} with no visit recorded` : ""}${skipped > 0 ? `; ${skipped} skipped` : ""}`;
}

/**
 * Skipping a publisher who is due, or undoing that: what the button says, what is asked first
 * (undoing asks nothing), what is sent and what is said afterwards. Null when there is nothing
 * to skip, and from an older plugin, which does not say until when.
 */
export function shepherdingSkipChange(person, overview) {
	const name = person.displayName;
	if (person.skippedUntil) {
		return Object.freeze({
			route: `shepherding-calls/skips/${encodeURIComponent(person.id)}`,
			body: Object.freeze({ skip: false, skippedUntil: person.skippedUntil }),
			label: "Undo skip",
			title: "",
			question: "",
			saved: `${name} is no longer skipped.`,
			failure: "The skip could not be undone.",
		});
	}
	if (!person.due || !overview.skipUntil) return null;
	const until = shortSiteDate(overview.skipUntil);
	return Object.freeze({
		route: `shepherding-calls/skips/${encodeURIComponent(person.id)}`,
		body: Object.freeze({ skip: true, skippedUntil: overview.skipUntil }),
		label: `Skip for ${overview.dueAfterMonths} months`,
		title: `Skip ${name} for ${overview.dueAfterMonths} months?`,
		question: `${name} will not be due for a visit until ${until}. All elders see this, and a visit before then still counts.`,
		saved: `${name} is skipped until ${until}.`,
		failure: "The publisher could not be skipped.",
	});
}

/** The last visit in words. No record never means "never": older visits may not be recorded. */
export function shepherdingLastVisitText(person) {
	return person.lastVisitDate === null ? "No visit recorded" : `Last visit: ${shortSiteDate(person.lastVisitDate)}`;
}

/**
 * The last visits list: how many are due, the choices, and a card for each publisher.
 *
 * @param {Document} doc The page document.
 * @param {object} options
 * @param {object} options.overview From parseShepherdingOverview.
 * @param {{ view: string, group: string|null, query: string }} options.filters What is shown;
 *   changed in place, so a list drawn again keeps the choices.
 * @param {(person: object, button: HTMLButtonElement) => void} options.onAddCall
 * @param {(change: object, button: HTMLButtonElement) => void} [options.onSkip] Asks for and sends
 *   a shepherdingSkipChange; without it no publisher can be skipped here.
 * @returns {HTMLElement & { clmShowOverview: (overview: object) => void, clmFocusAfterSkip: () => void }}
 *   clmShowOverview shows a newer answer in place, so a name being typed keeps its field, its caret
 *   and the keyboard. clmFocusAfterSkip puts a focus that went with the button pressed on the same
 *   publisher's, or on the card now in that place.
 */
export function shepherdingOverviewView(doc, { overview, filters, onAddCall, onSkip = null }) {
	const root = overviewNode(doc, "div", "clm-dialog-stack clm-last-visits");
	const count = overviewNode(doc, "p", "");
	count.setAttribute("role", "status");
	const filterStatus = createFilterStatusRegion(doc);
	const list = overviewNode(doc, "div", "clm-dialog-stack");
	const emptyState = overviewNode(doc, "p", "clm-empty-state");
	emptyState.hidden = true;
	const key = (value) => String(value || "").normalize("NFD").replace(/\p{M}/gu, "").toLowerCase().trim();
	let groups = [];
	let cardEntries = [];
	let skipPressed = null;
	const cardButton = (id, action) => {
		const entry = cardEntries.find((item) => !item.card.hidden && item.id === id);
		if (!entry) return null;
		return action === "skip" ? entry.skipButton : entry.addButton;
	};

	/** True when the line says something else now; it is read out then. */
	const updateDueCount = () => {
		const inGroup = filters.group === null
			? overview.publishers
			: overview.publishers.filter((person) => person.groupName === filters.group);
		const text = shepherdingDueText(inGroup);
		if (count.textContent === text) return false;
		count.textContent = text;
		return true;
	};

	const applyFilters = ({ announce = false } = {}) => {
		const query = key(filters.query);
		const showAll = filters.view === "all";
		let visibleCount = 0;
		for (const entry of cardEntries) {
			const matches = (filters.group === null || entry.groupName === filters.group)
				&& (showAll || entry.due)
				&& (query === "" || entry.searchKey.includes(query));
			entry.card.hidden = !matches;
			if (matches) visibleCount += 1;
		}
		const hasVisible = visibleCount > 0;
		list.hidden = !hasVisible;
		emptyState.hidden = hasVisible;
		const emptyText = query === "" ? "No one is due for a visit." : "No publishers match.";
		if (!hasVisible && emptyState.textContent !== emptyText) {
			emptyState.textContent = emptyText;
		}
		if (announce) filterStatus.announceCount(visibleCount, "publisher", "publishers", emptyText, query !== "");
		else filterStatus.clear();
	};

	const rebuildCards = () => {
		cardEntries = overview.publishers.map((person) => {
			const card = overviewNode(doc, "article", "clm-app-card");
			if (person.due && person.lastVisitDate !== null) {
				const badges = overviewNode(doc, "div", "clm-assignment-badges");
				badges.append(overviewNode(doc, "span", "clm-badge clm-badge--review", "Due"));
				card.append(badges);
			}
			card.append(overviewNode(doc, "h2", "clm-assignment-title", person.displayName));
			if (person.groupName) card.append(overviewNode(doc, "p", "clm-help", person.groupName));
			card.append(overviewNode(doc, "p", "", shepherdingLastVisitText(person)));
			if (person.skippedUntil) card.append(overviewNode(doc, "p", "", `Skipped until ${shortSiteDate(person.skippedUntil)}`));
			if (person.visitPlanned) {
				card.append(overviewNode(doc, "p", "", `Visit planned: ${person.plannedVisitDate === null ? "Date TBD" : shortSiteDate(person.plannedVisitDate)}`));
			}
			const actions = overviewNode(doc, "div", "clm-overview-actions");
			const add = overviewNode(doc, "button", "clm-button", "Add call");
			add.type = "button";
			add.setAttribute("aria-label", accessibleLabel("Add call", person.displayName));
			add.dataset.clmPublisher = person.id;
			add.dataset.clmAction = "add";
			add.addEventListener("click", () => onAddCall(person, add));
			actions.append(add);
			let skip = null;
			const change = onSkip ? shepherdingSkipChange(person, overview) : null;
			if (change) {
				skip = overviewNode(doc, "button", "clm-button", change.label);
				skip.type = "button";
				skip.setAttribute("aria-label", accessibleLabel(change.label, person.displayName));
				skip.dataset.clmPublisher = person.id;
				skip.dataset.clmAction = "skip";
				skip.addEventListener("click", () => {
					let visibleIndex = 0;
					for (const item of cardEntries) {
						if (item.card === card) break;
						if (!item.card.hidden) visibleIndex += 1;
					}
					skipPressed = { id: person.id, index: visibleIndex };
					onSkip(change, skip);
				});
				actions.append(skip);
			}
			card.append(actions);
			return {
				card,
				id: person.id,
				searchKey: key(person.displayName),
				groupName: person.groupName,
				due: person.due,
				addButton: add,
				skipButton: skip,
			};
		});
		list.replaceChildren(...cardEntries.map((entry) => entry.card));
	};

	const views = overviewNode(doc, "div", "clm-ops-segmented clm-ops-segmented--secondary clm-ops-segmented--fit");
	views.setAttribute("role", "group");
	views.setAttribute("aria-label", "Publishers to show");
	const viewButtons = [["due", "Due"], ["all", "Everyone"]].map(([id, label]) => {
		const button = overviewNode(doc, "button", "", label);
		button.type = "button";
		button.addEventListener("click", () => {
			if (filters.view === id) return;
			filters.view = id;
			markView();
			applyFilters({ announce: true });
		});
		views.append(button);
		return [id, button];
	});
	const markView = () => {
		for (const [id, button] of viewButtons) button.setAttribute("aria-pressed", String(filters.view === id));
	};
	markView();

	const groupSelect = doc.createElement("select");
	const groupField = coreLabeledControl(doc, "Group", groupSelect);
	groupSelect.addEventListener("change", () => {
		const index = Number(groupSelect.value);
		filters.group = index > 0 ? groups[index - 1] : null;
		// The line above, with how many are due in the group, says it; a name typed narrows the list further.
		applyFilters({ announce: !updateDueCount() || key(filters.query) !== "" });
	});

	const search = doc.createElement("input");
	search.type = "search";
	search.autocomplete = "off";
	search.placeholder = "Type part of a name";
	search.value = filters.query;
	search.addEventListener("input", () => {
		filters.query = search.value;
		applyFilters({ announce: true });
	});

	const intro = overviewNode(doc, "p", "clm-help");
	const searchField = coreLabeledControl(doc, "Find a publisher", search);
	root.append(intro, count, views, searchField, filterStatus.node, list, emptyState);

	root.clmShowOverview = (next) => {
		const focused = list.contains(doc.activeElement) ? doc.activeElement.dataset : {};
		overview = next;
		intro.textContent = `The last completed call to each publisher. A publisher is due when that was more than ${overview.dueAfterMonths} months ago, or when no visit is recorded: an earlier visit may not have been written down here.${overview.ownFamilyLeftOut ? " You and anyone in your emergency family are not listed." : ""}`;
		const nextGroups = [...new Set(overview.publishers.map((person) => person.groupName))]
			.sort((left, right) => (left === "" ? 1 : 0) - (right === "" ? 1 : 0) || left.localeCompare(right, undefined, { numeric: true, sensitivity: "base" }));
		if (!nextGroups.includes(filters.group)) filters.group = null;
		if (JSON.stringify(nextGroups) !== JSON.stringify(groups)) {
			groups = nextGroups;
			groupSelect.replaceChildren(...["All groups", ...groups.map((group) => group || "No group")].map((label, index) => {
				const option = doc.createElement("option");
				option.value = String(index);
				option.textContent = label;
				return option;
			}));
			if (groups.length <= 1) groupField.remove();
			else if (groupField.parentNode !== root) root.insertBefore(groupField, searchField);
		}
		groupSelect.value = String(filters.group === null ? 0 : groups.indexOf(filters.group) + 1);
		rebuildCards();
		updateDueCount();
		applyFilters();
		if (focused.clmPublisher) {
			(cardButton(focused.clmPublisher, focused.clmAction) || cardButton(focused.clmPublisher, "add"))?.focus({ preventScroll: true });
		}
	};
	root.clmShowOverview(overview);
	root.clmFocusAfterSkip = () => {
		const pressed = skipPressed;
		skipPressed = null;
		const active = doc.activeElement;
		if (!pressed || (active && active !== doc.body && !list.contains(active))) return;
		const visibleCards = cardEntries.filter((entry) => !entry.card.hidden);
		const next = visibleCards[Math.min(pressed.index, visibleCards.length - 1)];
		const target = cardButton(pressed.id, "skip") || next?.addButton || null;
		if (!target) count.setAttribute("tabindex", "-1");
		(target || count).focus({ preventScroll: true });
	};
	return root;
}

/* ------------------------------------------------------------------ */
/* Maintenance task cards (contracts/fixtures/mobile-maintenance-v1)  */
/* ------------------------------------------------------------------ */

function maintenanceText(value, fallback = "") {
	return typeof value === "string" ? value.trim() : fallback;
}

function maintenancePersonList(raw) {
	if (!Array.isArray(raw)) return [];
	return raw
		.filter((item) => item && typeof item === "object" && typeof item.participantId === "string" && item.participantId)
		.map((item) => ({
			participantId: item.participantId,
			displayName: maintenanceText(item.displayName, "Publisher"),
		}));
}

export function parseMaintenanceCandidates(raw) {
	if (!raw || typeof raw !== "object" || !Array.isArray(raw.candidates)) {
		throw new Error("The publisher list could not be read.");
	}
	return maintenancePersonList(raw.candidates);
}

export function parseMaintenanceAssignment(raw) {
	if (!raw || typeof raw !== "object" || typeof raw.id !== "string" || !raw.id) {
		throw new Error("Invalid maintenance task card assignment.");
	}
	const checklist = Array.isArray(raw.checklist)
		? raw.checklist
			.filter((sec) => sec && typeof sec === "object")
			.map((sec) => ({
				heading: maintenanceText(sec.heading, "GENERAL"),
				items: Array.isArray(sec.items)
					? sec.items
						.filter((item) => item && typeof item === "object" && typeof item.id === "string" && item.id)
						.map((item) => ({ id: item.id, text: maintenanceText(item.text) }))
					: [],
				notes: Array.isArray(sec.notes) ? sec.notes.map((n) => maintenanceText(n)).filter(Boolean) : [],
			}))
		: [];
	const checklistState = raw.checklistState && typeof raw.checklistState === "object" && !Array.isArray(raw.checklistState)
		? { ...raw.checklistState }
		: {};
	const helperRequests = Array.isArray(raw.helperRequests)
		? raw.helperRequests
			.filter((req) => req && typeof req === "object" && typeof req.id === "string")
			.map((req) => parseMaintenanceRequest(req, raw.id))
		: [];
	return {
		id: raw.id,
		cardId: maintenanceText(raw.cardId),
		cardCode: maintenanceText(raw.cardCode),
		cardTitle: maintenanceText(raw.cardTitle, "Task card"),
		category: maintenanceText(raw.category, "general"),
		frequencyMonths: Number.isFinite(raw.frequencyMonths) ? Number(raw.frequencyMonths) : 12,
		isHighRisk: raw.isHighRisk === true,
		reminders: Array.isArray(raw.reminders) ? raw.reminders.map((r) => maintenanceText(r)).filter(Boolean) : [],
		checklist,
		checklistState,
		progressTicked: Number.isFinite(raw.progressTicked) ? Number(raw.progressTicked) : 0,
		progressTotal: Number.isFinite(raw.progressTotal) ? Number(raw.progressTotal) : 0,
		hasSourcePdf: raw.hasSourcePdf === true,
		mainAssigneeId: maintenanceText(raw.mainAssigneeId),
		mainAssigneeName: maintenanceText(raw.mainAssigneeName, "Publisher"),
		congregationId: Number.isInteger(raw.congregationId) && raw.congregationId > 0 ? Number(raw.congregationId) : null,
		congregationName: typeof raw.congregationName === "string" && raw.congregationName ? raw.congregationName : null,
		helpers: maintenancePersonList(raw.helpers),
		dueDate: typeof raw.dueDate === "string" && raw.dueDate ? raw.dueDate : null,
		scheduledMonth: typeof raw.scheduledMonth === "string" && raw.scheduledMonth ? raw.scheduledMonth : null,
		instructionsNote: maintenanceText(raw.instructionsNote),
		status: maintenanceText(raw.status, "assigned"),
		completedDate: typeof raw.completedDate === "string" && raw.completedDate ? raw.completedDate : null,
		durationMinutes: Number.isFinite(raw.durationMinutes) ? Number(raw.durationMinutes) : null,
		volunteerCount: Number.isFinite(raw.volunteerCount) ? Number(raw.volunteerCount) : null,
		repairNotes: maintenanceText(raw.repairNotes),
		completedAt: typeof raw.completedAt === "string" && raw.completedAt ? raw.completedAt : null,
		recordedAt: typeof raw.recordedAt === "string" && raw.recordedAt ? raw.recordedAt : null,
		canTickChecklist: raw.canTickChecklist === true,
		canComplete: raw.canComplete === true,
		canRequestHelp: raw.canRequestHelp === true,
		canRecord: raw.canRecord === true,
		helperRequests,
		rowVersion: Number.isFinite(raw.rowVersion) ? Number(raw.rowVersion) : 1,
		createdAt: maintenanceText(raw.createdAt),
		updatedAt: maintenanceText(raw.updatedAt),
	};
}

/** One helper request, of an assignment or of the managers' list. */
function parseMaintenanceRequest(raw, assignmentId = "") {
	return {
		id: raw.id,
		assignmentId: maintenanceText(raw.assignmentId, assignmentId),
		requestedById: maintenanceText(raw.requestedById),
		requestedByName: maintenanceText(raw.requestedByName, "Publisher"),
		requestedPeople: maintenancePersonList(raw.requestedPeople),
		note: maintenanceText(raw.note),
		status: maintenanceText(raw.status, "open"),
		handledAt: typeof raw.handledAt === "string" ? raw.handledAt : null,
		createdAt: maintenanceText(raw.createdAt),
	};
}

/** The Due list: each card with the oldest planned month that is not done yet. */
function parseMaintenanceDueCards(raw, cards, currentMonth) {
	return (Array.isArray(raw) ? raw : [])
		.filter((card) => card && typeof card === "object" && typeof card.cardId === "string" && card.cardId)
		.map((card) => ({
			cardId: card.cardId,
			code: maintenanceText(card.code),
			title: maintenanceText(card.title, "Task card"),
			categoryLabel: maintenanceText(card.categoryLabel),
			isHighRisk: card.isHighRisk === true,
			overdue: card.overdue === true,
			dueMonth: maintenanceText(card.dueMonth) || maintenanceText(card.scheduledMonth) || currentMonth,
			// Set when somebody has the card and has not done it yet.
			assignmentId: maintenanceText(card.assignmentId) || null,
			assignedTo: maintenanceText(card.assignedTo) || null,
			// The card's revision, which skipping a month sends back.
			rowVersion: cards.find((item) => item?.id === card.cardId)?.rowVersion ?? null,
		}));
}

export function parseMaintenanceOverview(raw) {
	if (!raw || typeof raw !== "object" || !Array.isArray(raw.myAssignments)) {
		throw new Error("The maintenance answer is invalid.");
	}
	const c = raw.contacts && typeof raw.contacts === "object" ? raw.contacts : {};
	const congregations = Array.isArray(raw.congregations)
		? raw.congregations
			.filter((entry) => entry && typeof entry === "object" && Number.isInteger(entry.id) && entry.id > 0 && typeof entry.name === "string" && entry.name.trim())
			.map((entry) => ({ id: Number(entry.id), name: entry.name.trim() }))
		: [];
	const cards = Array.isArray(raw.cards) ? raw.cards : [];
	return {
		currentMonth: maintenanceText(raw.currentMonth),
		isManager: raw.isManager === true,
		canPickHelperNames: raw.canPickHelperNames === true,
		contacts: {
			khcId: typeof c.khcId === "string" ? c.khcId : null,
			khcName: typeof c.khcName === "string" ? c.khcName : null,
			khcActive: c.khcActive === true,
			assistantId: typeof c.assistantId === "string" ? c.assistantId : null,
			assistantName: typeof c.assistantName === "string" ? c.assistantName : null,
			assistantActive: c.assistantActive === true,
		},
		categories: Array.isArray(raw.categories) ? raw.categories : [],
		congregations,
		myAssignments: raw.myAssignments.map(parseMaintenanceAssignment).filter((item) => item.status !== "cancelled"),
		dueCards: parseMaintenanceDueCards(raw.dueCards, cards, maintenanceText(raw.currentMonth)),
		managedAssignments: Array.isArray(raw.managedAssignments) ? raw.managedAssignments.map(parseMaintenanceAssignment) : [],
		openRequests: Array.isArray(raw.openRequests)
			? raw.openRequests.filter((req) => req && typeof req === "object" && typeof req.id === "string").map((req) => parseMaintenanceRequest(req))
			: [],
		cards,
	};
}

function maintenanceStatusLabel(status) {
	if (status === "recorded") return "Recorded in portal";
	if (status === "completed") return "Completed";
	if (status === "in_progress") return "In progress";
	if (status === "cancelled") return "Cancelled";
	return "Assigned";
}

function maintenanceProgressText(assignment) {
	return `${assignment.progressTicked}/${assignment.progressTotal} ${assignment.progressTotal === 1 ? "item" : "items"}`;
}

/** "2026-10" as "October 2026"; anything else as WordPress sent it. */
function maintenanceMonthLabel(month) {
	return /^\d{4}-(0[1-9]|1[0-2])$/.test(month) ? scheduleMonthLabel(month) : month;
}

/** The month a card on the Due list was planned for: "Overdue: October 2026" or "Due: December 2026". */
export function maintenanceDueText(card) {
	return `${card.overdue ? "Overdue" : "Due"}: ${maintenanceMonthLabel(card.dueMonth)}`;
}

/**
 * Maintenance, for the participant web app (also for a Kingdom Hall Contact or Assistant without
 * a WordPress login) and the administrator web app.
 *
 * request(method, route, body, query) signs one request; confirm(question, proceed) asks
 * { title, body, confirmLabel, opener } and calls proceed after a yes; say(text, kind, focus)
 * shows a message outside the container; failed(error) is true once a refusal that ended the
 * view or the connection has been dealt with; requestsAnswered() follows a change that may have
 * answered a helper request, whose messages WordPress then takes out of the Inbox.
 */
export function createMaintenanceView({
	doc,
	container,
	request,
	fetchPdf,
	confirm = (_question, proceed) => proceed(),
	say = () => {},
	failed = () => false,
	shown = () => true,
	requestsAnswered = () => {},
}) {
	let overview = null;
	let section = "mine";
	let selectedId = null;
	/** The card being handed out and what is typed for it, until it is saved or cancelled. */
	let assigning = null;
	const candidateCache = new Map();
	/** What was typed on a card and not sent yet, by assignment: ticking an item draws the card again. */
	const typedByCard = new Map();
	/** The helpers chosen for each open request. */
	const chosenByRequest = new Map();
	/** The ticks on their way: each gives its card a new revision, so completing or cancelling waits for them. */
	let ticking = Promise.resolve();
	let generation = 0;
	let life = 0;
	let fieldNumber = 0;
	/** The assignment an Inbox message is about, until the next load has it. */
	let askedFor = null;

	/** Names a control, so that the focus finds it again after the page is drawn anew. */
	function keyed(node, key) {
		node.dataset.clmMaintKey = key;
		return node;
	}

	function byKey(key) {
		return key ? Array.from(container.querySelectorAll("[data-clm-maint-key]")).find((node) => node.dataset.clmMaintKey === key) : undefined;
	}

	function activeKey() {
		const active = doc.activeElement;
		return active && container.contains(active) ? active.dataset?.clmMaintKey || null : null;
	}

	function button(label, { key, context = "", primary = false, onClick }) {
		const control = overviewNode(doc, "button", primary ? "clm-button clm-button--primary" : "clm-button", label);
		control.type = "button";
		if (context) control.setAttribute("aria-label", accessibleLabel(label, context));
		control.addEventListener("click", () => onClick(control));
		return keyed(control, key);
	}

	function heading(level, text, key) {
		const node = overviewNode(doc, level, "clm-section-title", text);
		if (key) {
			node.tabIndex = -1;
			keyed(node, key);
		}
		return node;
	}

	function box(...nodes) {
		const node = overviewNode(doc, "section", "clm-settings-card clm-maint-web-box");
		node.append(...nodes);
		return node;
	}

	function labelled(text, control, key, hint = "") {
		const label = overviewNode(doc, "label", "clm-app-field");
		label.append(overviewNode(doc, "span", "", text), keyed(control, key));
		if (hint) {
			fieldNumber += 1;
			const note = overviewNode(doc, "span", "clm-help", hint);
			note.id = `clm-maint-hint-${fieldNumber}`;
			control.setAttribute("aria-describedby", note.id);
			label.append(note);
		}
		return label;
	}

	function input(type, attributes = {}) {
		const control = doc.createElement("input");
		control.type = type;
		for (const [name, value] of Object.entries(attributes)) control.setAttribute(name, value);
		return control;
	}

	function textarea(rows) {
		const control = doc.createElement("textarea");
		control.rows = rows;
		return control;
	}

	function select(options) {
		const control = doc.createElement("select");
		for (const [value, label] of options) {
			const option = overviewNode(doc, "option", "", label);
			option.value = value;
			control.append(option);
		}
		return control;
	}

	function rememberTyped(typed, key, control) {
		if (key in typed) control.value = typed[key];
		const keep = () => {
			typed[key] = control.value;
		};
		control.addEventListener("input", keep);
		control.addEventListener("change", keep);
	}

	/**
	 * Runs one save. Whatever was typed stays when it fails. After a 409 the card has changed
	 * meanwhile, so the page is read again: trying again then starts from what is true now.
	 */
	async function run(control, fallback, work) {
		if (control.disabled) return;
		control.disabled = true;
		const now = life;
		try {
			await work(() => now === life);
		} catch (error) {
			if (now !== life || await failed(error) || now !== life) return;
			say(error?.message || fallback, "error", true);
			if (error?.status === 409) {
				requestsAnswered();
				await load({ quiet: true });
			}
		} finally {
			control.disabled = false;
		}
	}

	function replaceAssignment(updated) {
		if (!overview || !updated?.id) return;
		// Two ticks can be answered in the other order: the newer one stays.
		const swap = (list) => list.map((item) => (item.id === updated.id && updated.rowVersion >= item.rowVersion ? updated : item));
		overview = {
			...overview,
			myAssignments: swap(overview.myAssignments).filter((item) => item.status !== "cancelled"),
			managedAssignments: swap(overview.managedAssignments),
		};
	}

	/** The card's revision that is on the page now. */
	function revision(assignment) {
		return [...overview?.managedAssignments ?? [], ...overview?.myAssignments ?? []].find((item) => item.id === assignment.id)?.rowVersion ?? assignment.rowVersion;
	}

	async function changeAssignment(assignment, action, body, current) {
		const updated = parseMaintenanceAssignment(await request("POST", `maintenance/assignments/${encodeURIComponent(assignment.id)}/${action}`, body));
		if (!current()) return false;
		replaceAssignment(updated);
		return true;
	}

	function openPdf(control, route, fallbackName) {
		return run(control, "The PDF could not be loaded.", async (current) => {
			if (typeof fetchPdf !== "function") throw new Error("PDF downloads are not available in this browser.");
			const file = await fetchPdf(route, fallbackName);
			if (!current() || !file?.bytes) return;
			const blobUrl = URL.createObjectURL(new Blob([file.bytes], { type: "application/pdf" }));
			const link = doc.createElement("a");
			link.href = blobUrl;
			link.download = file.filename || fallbackName;
			link.rel = "noopener";
			doc.body.append(link);
			link.click();
			link.remove();
			setTimeout(() => URL.revokeObjectURL(blobUrl), 60000);
		});
	}

	async function loadCandidates(assignmentId = null) {
		const key = assignmentId ?? "";
		if (candidateCache.has(key)) return candidateCache.get(key);
		const now = life;
		const people = parseMaintenanceCandidates(
			await request("GET", "maintenance/candidates", null, assignmentId ? { assignmentId } : {})
		);
		if (now === life) candidateCache.set(key, people);
		return people;
	}

	/** The chosen people who are still offered: somebody can have left the list, without a box to untick. */
	async function stillOffered(chosen, assignmentId, without) {
		const people = await loadCandidates(assignmentId).catch(() => null);
		return Array.from(chosen).filter((id) => !without.includes(id) && (!people || people.some((person) => person.participantId === id)));
	}

	/** Boxes to tick with names. chosen is a Set that keeps the ticks when the page is drawn again. */
	function helperPicker(legend, key, chosen, { assignmentId = null, without = [], known = [] }) {
		const group = overviewNode(doc, "fieldset", "clm-app-fieldset");
		const list = overviewNode(doc, "div", "clm-maint-web-picker");
		group.append(overviewNode(doc, "legend", "", legend), list);
		const fill = (people) => {
			const focus = activeKey();
			list.replaceChildren();
			for (const person of people) {
				if (without.includes(person.participantId)) continue;
				const row = overviewNode(doc, "label", "clm-maint-web-pick-row");
				const tick = keyed(input("checkbox"), `${key}:${person.participantId}`);
				tick.checked = chosen.has(person.participantId);
				tick.addEventListener("change", () => {
					if (tick.checked) chosen.add(person.participantId);
					else chosen.delete(person.participantId);
				});
				row.append(tick, overviewNode(doc, "span", "", person.displayName));
				list.append(row);
			}
			if (!list.firstChild) list.append(overviewNode(doc, "p", "clm-help", "There is nobody to choose."));
			if (focus && activeKey() !== focus) byKey(focus)?.focus({ preventScroll: true });
		};
		const cached = candidateCache.get(assignmentId ?? "");
		if (cached) {
			fill(cached);
			return group;
		}
		list.append(overviewNode(doc, "p", "clm-help", "Loading names…"));
		loadCandidates(assignmentId).then((people) => {
			if (list.isConnected) fill(people);
		}).catch((error) => {
			if (!list.isConnected) return;
			if (known.length > 0) fill(known);
			else list.replaceChildren();
			list.append(overviewNode(doc, "p", "clm-help", error?.message || "The names could not be loaded."));
		});
		return group;
	}

	// Two cards can have the same title, so the code stands with it.
	const cardName = (item) => `${item.cardTitle}${item.cardCode ? ` (${item.cardCode})` : ""}`;
	const dueName = (card) => `${card.title}${card.code ? ` (${card.code})` : ""}`;

	function whoText(assignment) {
		if (assignment.congregationId !== null) {
			return `Assigned to: ${assignment.congregationName || "Other congregation"} (other congregation)`;
		}
		return `Main assignee: ${assignment.mainAssigneeName}`;
	}

	function drawChecklist(assignment) {
		const card = box(heading("h3", "Checklist"));
		// After completion only the managers can still correct a tick, until it is recorded.
		const canTick = assignment.canTickChecklist
			&& (["assigned", "in_progress"].includes(assignment.status) || (assignment.status === "completed" && overview.isManager));
		if (!canTick && assignment.status === "completed") {
			card.append(overviewNode(doc, "p", "clm-help", "This card is completed. Its ticks can no longer be changed here."));
		}
		if (assignment.checklist.length === 0) {
			card.append(overviewNode(doc, "p", "clm-help", "This card has no checklist."));
		}
		for (const part of assignment.checklist) {
			card.append(overviewNode(doc, "h4", "", part.heading));
			for (const item of part.items) {
				const now = assignment.checklistState[item.id]?.status || "";
				const row = overviewNode(doc, "div", "clm-maint-web-check");
				row.append(overviewNode(doc, "span", "clm-maint-web-check-text", item.text));
				if (!canTick) {
					row.append(overviewNode(doc, "span", "clm-help", now === "done" ? "Done" : (now === "na" ? "N/A" : "Open")));
				}
				for (const [status, label] of canTick ? [["done", "Done"], ["na", "N/A"]] : []) {
					const key = `tick:${item.id}:${status}`;
					const tick = button(now === status ? `✓ ${label}` : label, {
						key,
						primary: now === status,
						// Not disabled while it is sent: the focus stays on it.
						onClick: () => {
							const before = activeKey();
							return run({ disabled: false }, "The tick could not be saved.", async (current) => {
								const sent = changeAssignment(assignment, "checklist", { itemId: item.id, status: now === status ? "" : status }, current);
								ticking = Promise.allSettled([ticking, sent]);
								if (!await sent) return;
								// Whoever went on to something else meanwhile stays there.
								if (shown()) draw(activeKey() === before ? key : null);
							});
						},
					});
					tick.setAttribute("aria-label", accessibleLabel(label, item.text));
					tick.setAttribute("aria-pressed", String(now === status));
					row.append(tick);
				}
				card.append(row);
			}
			for (const note of part.notes) card.append(overviewNode(doc, "p", "clm-help", note));
		}
		return card;
	}

	function drawHelperRequest(assignment, typed) {
		const card = box(heading("h3", "Ask for helpers"));
		const note = textarea(3);
		rememberTyped(typed, "helperNote", note);
		const chosen = typed.helperIds ?? (typed.helperIds = new Set());
		for (const asked of assignment.helperRequests.filter((item) => item.status === "open")) {
			const what = [asked.requestedPeople.map((person) => person.displayName).join(", "), asked.note].filter(Boolean).join(" · ");
			card.append(overviewNode(doc, "p", "clm-help", `Waiting for an answer: ${what || "helpers"}`));
		}
		card.append(overviewNode(doc, "p", "clm-help", "The Kingdom Hall Contact, the Assistant, the Coordinator or the Secretary answers the request."));
		const team = [assignment.mainAssigneeId, ...assignment.helpers.map((person) => person.participantId)];
		if (overview.canPickHelperNames) {
			card.append(helperPicker("Who do you need?", "helper", chosen, { assignmentId: assignment.id, without: team }));
		}
		card.append(
			labelled(overview.canPickHelperNames ? "Note (optional)" : "Who do you need?", note, "helper-note"),
			button("Send helper request", {
				key: "helper-send",
				primary: true,
				onClick: (control) => run(control, "The helper request could not be sent.", async (current) => {
					const requestedParticipantIds = overview.canPickHelperNames ? await stillOffered(chosen, assignment.id, team) : [];
					if (!current()) return;
					if (requestedParticipantIds.length === 0 && note.value.trim() === "") {
						throw new Error(overview?.canPickHelperNames ? "Choose a helper or write a note first." : "Write who you need first.");
					}
					if (!await changeAssignment(assignment, "helper-requests", { requestedParticipantIds, note: note.value.trim() }, current)) return;
					delete typed.helperNote;
					delete typed.helperIds;
					say("Helper request sent.", "success");
					draw("helper-send");
				}),
			})
		);
		return card;
	}

	function drawCompletion(assignment, typed) {
		const now = new Date();
		const date = input("date");
		date.value = assignment.completedDate
			|| [now.getFullYear(), String(now.getMonth() + 1).padStart(2, "0"), String(now.getDate()).padStart(2, "0")].join("-");
		rememberTyped(typed, "completedDate", date);
		const minutes = input("number", { min: "1", max: "10080", inputmode: "numeric" });
		if (assignment.durationMinutes) minutes.value = String(assignment.durationMinutes);
		rememberTyped(typed, "duration", minutes);
		const volunteers = input("number", { min: "1", max: "100", inputmode: "numeric" });
		volunteers.value = String(assignment.volunteerCount || (assignment.congregationId !== null ? 1 : 1 + assignment.helpers.length));
		rememberTyped(typed, "volunteers", volunteers);
		const notes = textarea(4);
		notes.value = assignment.repairNotes;
		rememberTyped(typed, "repairNotes", notes);
		return box(
			heading("h3", assignment.status === "completed" ? "Change the completion" : "Complete this task card"),
			overviewNode(doc, "p", "clm-help", "The card’s PDF then shows these details and the ticks."),
			labelled("Date completed", date, "completed-date"),
			labelled("Time needed in minutes (optional)", minutes, "duration"),
			labelled("Number of volunteers", volunteers, "volunteers"),
			labelled("Notes and repairs still needed (optional)", notes, "repair-notes"),
			button("Save & complete card", {
				key: "complete",
				primary: true,
				onClick: (control) => {
					// A tick that is answered meanwhile draws this button again, ready to be pressed.
					if (typed.saving) return;
					typed.saving = true;
					run(control, "The task card could not be completed.", async (current) => {
						if (!date.value) throw new Error("Choose the date completed.");
						// What is no number reads as empty: say so, and do not save it as "not filled in".
						if (minutes.validity?.badInput) throw new Error("Enter the time in minutes as a whole number, or leave it empty.");
						if (volunteers.validity?.badInput) throw new Error("Enter the number of volunteers as a whole number, or leave it empty.");
						const body = {
							completedDate: date.value,
							durationMinutes: minutes.value ? Number(minutes.value) : null,
							volunteerCount: volunteers.value ? Number(volunteers.value) : null,
							repairNotes: notes.value.trim(),
						};
						await ticking;
						if (!current() || !await changeAssignment(assignment, "complete", { ...body, rowVersion: revision(assignment) }, current)) return;
						typedByCard.delete(assignment.id);
						say("Task card completed. Its PDF is ready.", "success");
						draw("title");
						requestsAnswered();
					}).finally(() => {
						typed.saving = false;
					});
				},
			})
		);
	}

	function askToCancel(assignment, opener) {
		confirm({
			title: "Cancel this task card?",
			body: assignment.congregationId !== null
				? `${assignment.congregationName || "The other congregation"} no longer has it.`
				: `${assignment.mainAssigneeName} and the helpers no longer see it.`,
			confirmLabel: "Cancel assignment",
			danger: true,
			opener,
		}, () => run(opener, "The assignment could not be cancelled.", async (current) => {
			await ticking;
			if (!current() || !await changeAssignment(assignment, "cancel", { rowVersion: revision(assignment) }, current)) return;
			typedByCard.delete(assignment.id);
			if (selectedId === assignment.id) selectedId = null;
			draw(`open:${assignment.id}`);
			say(`Assignment cancelled: ${cardName(assignment)}.`, "success");
			requestsAnswered();
			await load({ quiet: true });
		}));
	}

	function drawDetail(assignment) {
		if (!typedByCard.has(assignment.id)) typedByCard.set(assignment.id, {});
		const typed = typedByCard.get(assignment.id);
		const team = assignment.congregationId === null ? assignment.helpers.map((person) => person.displayName).join(", ") : "";
		const wrap = overviewNode(doc, "div", "clm-maint-web-detail");
		const line = (text, className = "clm-help") => wrap.append(overviewNode(doc, "p", className, text));
		const bar = overviewNode(doc, "div", "clm-maint-web-actions");
		bar.append(button("Back to list", {
			key: "back",
			onClick: () => {
				selectedId = null;
				draw(`open:${assignment.id}`);
			},
		}));
		wrap.append(bar, heading("h2", cardName(assignment), "title"));
		if (assignment.isHighRisk) line("High risk: read all reminders before you start.", "clm-maint-web-high-risk");
		line(`Status: ${maintenanceStatusLabel(assignment.status)} · ${maintenanceProgressText(assignment)}`);
		line(`${whoText(assignment)}${team ? ` · Team: ${team}` : ""}${assignment.dueDate ? ` · Due: ${shortSiteDate(assignment.dueDate)}` : ""}`);
		if (assignment.instructionsNote) line(`Note: ${assignment.instructionsNote}`, "clm-assignment-notes");

		const files = overviewNode(doc, "div", "clm-maint-web-actions");
		files.append(button("Download task card PDF", {
			key: "pdf",
			onClick: (control) => openPdf(control, `maintenance/assignments/${encodeURIComponent(assignment.id)}/pdf`, "task-card.pdf"),
		}));
		if (assignment.hasSourcePdf) {
			files.append(button("Original PDF", {
				key: "source-pdf",
				onClick: (control) => openPdf(control, `maintenance/cards/${encodeURIComponent(assignment.cardId)}/pdf`, "original-task-card.pdf"),
			}));
		}
		wrap.append(files);

		if (assignment.reminders.length > 0) {
			const list = doc.createElement("ul");
			for (const reminder of assignment.reminders) list.append(overviewNode(doc, "li", "", reminder));
			wrap.append(box(heading("h3", "Reminders"), list));
		}
		wrap.append(drawChecklist(assignment));
		if (assignment.canRequestHelp) wrap.append(drawHelperRequest(assignment, typed));
		if (assignment.canComplete) wrap.append(drawCompletion(assignment, typed));
		else if (assignment.repairNotes) {
			wrap.append(box(heading("h3", "Notes and repairs still needed"), overviewNode(doc, "p", "clm-assignment-notes", assignment.repairNotes)));
		}
		if (assignment.canRecord) {
			wrap.append(button("Mark recorded in portal", {
				key: "record",
				primary: true,
				onClick: (control) => run(control, "The task card could not be marked as recorded.", async (current) => {
					if (!await changeAssignment(assignment, "record", {}, current)) return;
					say("Marked as recorded in the portal.", "success");
					draw("title");
				}),
			}));
		}
		if (overview.isManager && !["recorded", "cancelled"].includes(assignment.status)) {
			const end = overviewNode(doc, "div", "clm-maint-web-actions");
			end.append(button("Cancel assignment", { key: "cancel-assignment", onClick: (control) => askToCancel(assignment, control) }));
			wrap.append(end);
		}
		return wrap;
	}

	function drawAssignment(assignment) {
		const card = overviewNode(doc, "article", "clm-assignment-card");
		card.append(
			overviewNode(doc, "h3", "clm-assignment-title", cardName(assignment)),
			overviewNode(doc, "p", "clm-assignment-status", `${assignment.isHighRisk ? "High risk · " : ""}${maintenanceStatusLabel(assignment.status)} · ${maintenanceProgressText(assignment)}`),
			overviewNode(doc, "p", "clm-help", `${whoText(assignment)}${assignment.dueDate ? ` · Due: ${shortSiteDate(assignment.dueDate)}` : ""}`),
			button("Open task card", {
				key: `open:${assignment.id}`,
				context: cardName(assignment),
				primary: true,
				onClick: () => {
					selectedId = assignment.id;
					draw("title");
				},
			})
		);
		return card;
	}

	/** Hands out one card of the Due list. */
	function drawAssign() {
		const { card, typed } = assigning;
		const assignee = select([["", "Choose a publisher…"]]);
		const assigneeField = labelled("Main assignee", assignee, "assign-main");
		const names = (people) => {
			for (const person of people) {
				const option = overviewNode(doc, "option", "", person.displayName);
				option.value = person.participantId;
				assignee.append(option);
			}
			rememberTyped(typed, "mainAssigneeId", assignee);
		};
		const node = box(heading("h3", `Assign: ${dueName(card)}`, "assign-title"), overviewNode(doc, "p", "clm-help", maintenanceDueText(card)));
		const cached = candidateCache.get("");
		if (cached) names(cached);
		else {
			const waiting = overviewNode(doc, "p", "clm-help", "Loading names…");
			node.append(waiting);
			loadCandidates().then((people) => {
				if (!node.isConnected) return;
				waiting.remove();
				names(people);
			}).catch((error) => {
				waiting.textContent = error?.message || "The names could not be loaded.";
			});
		}
		const congregation = select([["", "Our congregation"], ...overview.congregations.map((item) => [String(item.id), item.name])]);
		rememberTyped(typed, "congregationId", congregation);
		const showAssignee = () => {
			assigneeField.hidden = congregation.value !== "";
		};
		congregation.addEventListener("change", showAssignee);
		showAssignee();
		const due = input("date");
		rememberTyped(typed, "dueDate", due);
		const note = textarea(2);
		rememberTyped(typed, "note", note);
		const actions = overviewNode(doc, "div", "clm-maint-web-actions");
		actions.append(
			button("Assign", {
				key: "assign-save",
				context: dueName(card),
				primary: true,
				onClick: (control) => run(control, "The task card could not be assigned.", async (current) => {
					const congregationId = congregation.value ? Number(congregation.value) : null;
					if (congregationId === null && !assignee.value) throw new Error("Choose the main assignee first.");
					await request("POST", "maintenance/assignments", {
						cardId: card.cardId,
						congregationId,
						mainAssigneeId: congregationId === null ? assignee.value : "",
						helperIds: [],
						dueDate: due.value || null,
						scheduledMonth: card.dueMonth,
						instructionsNote: note.value.trim(),
					});
					if (!current()) return;
					assigning = null;
					dropDueCard(card);
					draw("due-title");
					say(`Assigned: ${dueName(card)}.`, "success");
					await load({ quiet: true });
				}),
			}),
			button("Cancel", {
				key: "assign-cancel",
				onClick: () => {
					assigning = null;
					draw(`assign:${card.cardId}`);
				},
			})
		);
		if (overview.congregations.length > 0) node.append(labelled("Assign to", congregation, "assign-congregation"));
		node.append(assigneeField, labelled("Due date (optional)", due, "assign-due"), labelled("Note (optional)", note, "assign-note"), actions);
		return node;
	}

	/** Gone from the list at once: the answer with the new list can take a moment, or fail. */
	function dropDueCard(card) {
		if (!overview) return;
		overview = { ...overview, dueCards: overview.dueCards.filter((item) => item.cardId !== card.cardId) };
	}

	function askToSkip(card, opener) {
		const month = maintenanceMonthLabel(card.dueMonth);
		confirm({
			title: `Skip ${month}?`,
			body: `“${dueName(card)}” is then not done for ${month}. It comes back in its next planned month.`,
			confirmLabel: "Skip this month",
			opener,
		}, () => run(opener, "The month could not be skipped.", async (current) => {
			await request("POST", `maintenance/cards/${encodeURIComponent(card.cardId)}/skip-month`, { month: card.dueMonth, rowVersion: card.rowVersion });
			if (!current()) return;
			if (assigning?.card.cardId === card.cardId) assigning = null;
			dropDueCard(card);
			draw("due-title");
			say(`Skipped ${month}: ${dueName(card)}.`, "success");
			await load({ quiet: true });
		}));
	}

	function drawDue() {
		const node = box(heading("h3", `Due (${overview.dueCards.length})`, "due-title"));
		if (overview.dueCards.length === 0) {
			node.append(overviewNode(doc, "p", "clm-help", "Every planned card is assigned or done."));
		}
		for (const card of overview.dueCards) {
			const row = overviewNode(doc, "div", "clm-maint-web-check");
			const text = overviewNode(doc, "div", "clm-maint-web-check-text");
			text.append(overviewNode(doc, "span", "", `${card.isHighRisk ? "High risk · " : ""}${dueName(card)}${card.categoryLabel ? ` · ${card.categoryLabel}` : ""}`));
			const when = overviewNode(doc, "span", "clm-maint-web-overdue");
			when.append(overviewNode(doc, "span", card.overdue ? "clm-badge clm-badge--review" : "clm-badge", maintenanceDueText(card)));
			text.append(when);
			const context = `${dueName(card)}, ${maintenanceMonthLabel(card.dueMonth)}`;
			row.append(text);
			if (card.assignmentId === null) {
				row.append(button("Assign", {
					key: `assign:${card.cardId}`,
					context,
					onClick: () => {
						if (assigning?.card.cardId !== card.cardId) assigning = { card, typed: {} };
						draw("assign-title");
					},
				}));
			} else {
				text.append(overviewNode(doc, "p", "clm-help", `${card.assignedTo || "Somebody"} has this card`));
				if (overview.managedAssignments.some((item) => item.id === card.assignmentId)) {
					row.append(button("Open", {
						key: `due-open:${card.cardId}`,
						context,
						onClick: () => {
							selectedId = card.assignmentId;
							draw("title");
						},
					}));
				}
			}
			row.append(button("Skip this month", { key: `skip:${card.cardId}`, context, onClick: (control) => askToSkip(card, control) }));
			node.append(row);
			if (assigning?.card.cardId === card.cardId) node.append(drawAssign());
		}
		return node;
	}

	function drawRequests() {
		const node = box(heading("h3", `Open helper requests (${overview.openRequests.length})`, "requests-title"));
		for (const asked of overview.openRequests) {
			const assignment = overview.managedAssignments.find((item) => item.id === asked.assignmentId);
			const context = `${asked.requestedByName}${assignment ? `, ${cardName(assignment)}` : ""}`;
			if (!chosenByRequest.has(asked.id)) chosenByRequest.set(asked.id, new Set(asked.requestedPeople.map((person) => person.participantId)));
			const chosen = chosenByRequest.get(asked.id);
			const row = overviewNode(doc, "div", "clm-maint-web-req");
			row.append(overviewNode(doc, "strong", "", `${asked.requestedByName}${assignment ? ` · ${cardName(assignment)}` : ""}`));
			if (asked.requestedPeople.length > 0) {
				row.append(overviewNode(doc, "p", "clm-help", `Asked for: ${asked.requestedPeople.map((person) => person.displayName).join(", ")}`));
			}
			if (asked.note) row.append(overviewNode(doc, "p", "clm-assignment-notes", asked.note));
			const without = assignment ? [assignment.mainAssigneeId] : [];
			const answer = (control, decision, done) => run(control, "The helper request could not be answered.", async (current) => {
				const addHelperIds = decision === "approve" ? await stillOffered(chosen, null, without) : [];
				if (!current()) return;
				if (decision === "approve" && addHelperIds.length === 0) throw new Error("Choose the helpers to add first.");
				await request("POST", `maintenance/helper-requests/${encodeURIComponent(asked.id)}/handle`, {
					decision,
					...(decision === "approve" ? { addHelperIds } : {}),
				});
				if (!current()) return;
				requestsAnswered();
				chosenByRequest.delete(asked.id);
				if (overview) {
					overview = { ...overview, openRequests: overview.openRequests.filter((item) => item.id !== asked.id) };
					draw(overview.openRequests.length > 0 ? "requests-title" : "due-title");
				}
				say(done, "success");
				await load({ quiet: true });
			});
			const actions = overviewNode(doc, "div", "clm-maint-web-actions");
			actions.append(
				button("Approve & add", { key: `approve:${asked.id}`, context, primary: true, onClick: (control) => answer(control, "approve", "Helpers added.") }),
				button("Decline", { key: `decline:${asked.id}`, context, onClick: (control) => answer(control, "decline", "Helper request declined.") })
			);
			row.append(helperPicker("Helpers to add", `request:${asked.id}`, chosen, {
				known: asked.requestedPeople,
				without,
			}), actions);
			node.append(row);
		}
		return node;
	}

	function drawManage() {
		const wrap = overviewNode(doc, "div", "clm-maint-web-stack");
		if (overview.openRequests.length > 0) wrap.append(drawRequests());
		if (overview.cards.length === 0 && overview.dueCards.length === 0) {
			wrap.append(box(
				heading("h3", "The yearly plan is empty", "due-title"),
				overviewNode(doc, "p", "", "Your congregation has no task cards yet. Add them in WordPress, on the Maintenance page: “Add a card”, or “Import PDF cards” for cards you have as PDF files.")
			));
		} else {
			const bar = overviewNode(doc, "div", "clm-maint-web-actions");
			bar.append(button("Download yearly plan PDF", {
				key: "plan-pdf",
				onClick: (control) => openPdf(control, "maintenance/yearly-schedule/pdf", "maintenance-yearly-plan.pdf"),
			}));
			wrap.append(drawDue(), bar);
		}
		if (overview.managedAssignments.length > 0) {
			wrap.append(heading("h3", `All assignments (${overview.managedAssignments.length})`), ...overview.managedAssignments.map(drawAssignment));
		}
		return wrap;
	}

	/** Draws what is known. focusKey: what takes the focus; without one it stays where it was. */
	function draw(focusKey = null) {
		if (!overview) return;
		const wanted = focusKey || activeKey();
		const active = doc.activeElement;
		const caret = !focusKey && typeof active?.selectionStart === "number" ? [active.selectionStart, active.selectionEnd] : null;
		const chosen = selectedId
			? [...overview.myAssignments, ...overview.managedAssignments].find((item) => item.id === selectedId)
			: null;
		if (chosen) {
			container.replaceChildren(drawDetail(chosen));
		} else {
			selectedId = null;
			const root = overviewNode(doc, "div", "clm-maint-web-stack");
			if (overview.isManager) {
				const tabs = overviewNode(doc, "div", "clm-maint-web-actions");
				tabs.setAttribute("role", "group");
				tabs.setAttribute("aria-label", "Task cards to show");
				for (const [id, label] of [["mine", `My tasks (${overview.myAssignments.length})`], ["manage", `Manage (${overview.dueCards.length} due)`]]) {
					const tab = button(label, {
						key: `tab:${id}`,
						primary: section === id,
						onClick: () => {
							section = id;
							draw(`tab:${id}`);
						},
					});
					tab.setAttribute("aria-pressed", String(section === id));
					tabs.append(tab);
				}
				root.append(tabs);
			}
			if (section === "manage" && overview.isManager) root.append(drawManage());
			else if (overview.myAssignments.length > 0) root.append(...overview.myAssignments.map(drawAssignment));
			else root.append(overviewNode(doc, "p", "clm-empty-state", "You have no task cards right now."));
			container.replaceChildren(root);
		}
		if (!wanted) return;
		const same = byKey(wanted) || byKey(chosen ? "title" : `tab:${section}`);
		same?.focus({ preventScroll: wanted !== "title" });
		if (caret && same && typeof same.selectionStart === "number") same.setSelectionRange(...caret);
	}

	/** True once the cards are read, unless the card an Inbox message is about is gone: that is then said. */
	async function load({ quiet = false } = {}) {
		const asked = ++generation;
		// Refreshed by hand or opened again: somebody can have been added, or have left.
		if (!quiet) candidateCache.clear();
		if (!overview) container.replaceChildren(overviewNode(doc, "p", "clm-empty-state", "Loading task cards…"));
		try {
			const next = parseMaintenanceOverview(await request("GET", "maintenance", null));
			if (asked !== generation) return false;
			overview = next;
			if (!overview.isManager) {
				section = "mine";
				assigning = null;
			}
			if (assigning) {
				const card = overview.dueCards.find((item) => item.cardId === assigning.card.cardId);
				// Given to somebody meanwhile: the Due list then says who has it.
				assigning = card && card.assignmentId === null ? { ...assigning, card } : null;
			}
			// With the names there, whoever was chosen stands in the form at once.
			if (assigning) await loadCandidates().catch(() => null);
			if (asked !== generation) return false;
			if (askedFor === null) {
				if (shown()) draw();
				return true;
			}
			const wanted = askedFor;
			askedFor = null;
			const mine = overview.myAssignments.some((item) => item.id === wanted);
			const found = mine || overview.managedAssignments.some((item) => item.id === wanted);
			selectedId = found ? wanted : null;
			if (found) section = mine ? "mine" : "manage";
			if (!shown()) return true;
			draw(found ? "title" : null);
			if (!found) say("That task card is not here any more. These are the task cards there are now.", "info");
			return found;
		} catch (error) {
			if (asked !== generation) return false;
			if (await failed(error)) {
				if (asked === generation && !overview) container.replaceChildren();
				return false;
			}
			if (asked !== generation) return false;
			const text = error?.message || "The task cards could not be loaded. Check your connection and try again.";
			if (!overview) renderLoadErrorState(container, text, () => load(), { doc, focusAlert: !quiet });
			else if (!quiet) say(text, "error", true);
			return false;
		}
	}

	/**
	 * The task cards leave the page while WordPress can't be reached. What was typed stays in
	 * memory, unseen, for the next load.
	 */
	function hold() {
		generation += 1;
		overview = null;
		container.replaceChildren();
	}

	/**
	 * The card an Inbox message is about: the next load opens it, or the list when it is gone. Until
	 * then no other card shows. What was typed on the cards stays.
	 */
	function openNext(assignmentId) {
		hold();
		selectedId = null;
		askedFor = assignmentId;
	}

	/** Everything goes, also what was typed: the access or the connection ended. */
	function clear() {
		hold();
		askedFor = null;
		life += 1;
		ticking = Promise.resolve();
		selectedId = null;
		assigning = null;
		section = "mine";
		candidateCache.clear();
		typedByCard.clear();
		chosenByRequest.clear();
	}

	return { load, hold, clear, openNext };
}

export const FILTER_STATUS_DEBOUNCE_MS = 275;

/**
 * The line a screen reader reads out after a filter changed what a list shows; nobody sees it.
 *
 * Put `node` on the page, inside the dialog of a picker in one, before the filter is used: words
 * are only read out from a line that was there before they came. announceCount waits until typing
 * stops and then says "1 outline matches." or "3 outlines match.", "12 outlines shown." when
 * nothing is typed, or `none`, the words the page itself has for an empty list. clear takes back
 * the words and what is still waiting: for a list drawn again without a filter being used, and for
 * a page or dialog that is left. replaceContent draws a container anew around the line, which stays.
 *
 * @param {Document} doc The page document.
 * @returns {{ node: HTMLParagraphElement, announceCount: (count: number, one: string, many: string, none: string, typed?: boolean) => void, clear: () => void, replaceContent: (container: HTMLElement, ...nodes: Node[]) => void }}
 */
export function createFilterStatusRegion(doc) {
	const node = overviewNode(doc, "p", "clm-sr-only");
	node.setAttribute("role", "status");
	node.setAttribute("aria-live", "polite");
	node.setAttribute("aria-atomic", "true");
	let timer = null;
	const clear = () => {
		clearTimeout(timer);
		timer = null;
		node.textContent = "";
	};
	const announceCount = (count, one, many, none, typed = false) => {
		// A choice made is answered also when it shows as many as the one before it.
		if (!typed) node.textContent = "";
		clearTimeout(timer);
		const verb = typed ? (count === 1 ? "matches" : "match") : "shown";
		const text = count === 0 ? none : `${count} ${count === 1 ? one : many} ${verb}.`;
		timer = setTimeout(() => {
			timer = null;
			if (node.isConnected && node.textContent !== text) node.textContent = text;
		}, FILTER_STATUS_DEBOUNCE_MS);
	};
	const replaceContent = (container, ...nodes) => {
		if (node.parentNode !== container) {
			container.replaceChildren(node, ...nodes);
			return;
		}
		for (const child of [...container.children]) {
			if (child !== node) child.remove();
		}
		container.append(...nodes);
	};
	return Object.freeze({ node, announceCount, clear, replaceContent });
}

let nextValidationAlertSeq = 0;

/**
 * Ensures an alert element has a unique, stable id so failing controls can link
 * to it via aria-describedby.
 *
 * @param {HTMLElement|null} alertEl Alert element.
 * @param {string} [prefix="clm-dialog-alert"] Prefix for generated IDs.
 * @returns {string}
 */
export function ensureAlertId(alertEl, prefix = "clm-dialog-alert") {
	if (!alertEl) return "";
	if (!alertEl.id) {
		nextValidationAlertSeq += 1;
		alertEl.id = `${prefix}-${nextValidationAlertSeq}`;
	}
	return alertEl.id;
}

function addDescribedByToken(control, token) {
	if (!control || !token || typeof control.getAttribute !== "function") return;
	const tokens = (control.getAttribute("aria-describedby") || "").split(/\s+/).filter(Boolean);
	if (!tokens.includes(token)) {
		tokens.push(token);
		control.setAttribute("aria-describedby", tokens.join(" "));
	}
}

function removeDescribedByToken(control, token) {
	if (!control || !token || typeof control.getAttribute !== "function") return;
	const tokens = (control.getAttribute("aria-describedby") || "").split(/\s+/).filter((t) => t && t !== token);
	if (tokens.length > 0) control.setAttribute("aria-describedby", tokens.join(" "));
	else control.removeAttribute("aria-describedby");
}

/**
 * Tracks a single active invalid control linked to an alert element via
 * aria-invalid="true" and aria-describedby. Preserves existing aria-describedby
 * tokens and clears automatically when replaced, cleared, or edited.
 *
 * [related] are other controls that can put the same mistake right ("Date TBD" for a
 * missing date): a change there takes the mark away too. Typing in a search box inside
 * a marked group corrects nothing, so the mark stays.
 *
 * @param {HTMLElement|null} alertEl Alert element (role="alert").
 * @param {{ prefix?: string }} [options]
 */
export function createValidationState(alertEl, { prefix = "clm-dialog-alert" } = {}) {
	const alertId = ensureAlertId(alertEl, prefix);
	let activeControl = null;
	let cleanupListeners = null;

	const clear = () => {
		if (cleanupListeners) {
			cleanupListeners();
			cleanupListeners = null;
		}
		if (activeControl) {
			activeControl.removeAttribute("aria-invalid");
			const id = alertEl?.id || alertId;
			if (id) removeDescribedByToken(activeControl, id);
			activeControl = null;
		}
	};

	const mark = (control, related = []) => {
		clear();
		if (!control || typeof control.setAttribute !== "function") return;
		const id = ensureAlertId(alertEl, prefix);
		control.setAttribute("aria-invalid", "true");
		if (id) addDescribedByToken(control, id);
		activeControl = control;
		if (typeof control.addEventListener === "function") {
			const onEdit = (event) => {
				if (event?.target?.type !== "search") clear();
			};
			const watched = [control, ...related.filter(Boolean)];
			for (const node of watched) {
				node.addEventListener("input", onEdit);
				node.addEventListener("change", onEdit);
			}
			cleanupListeners = () => {
				for (const node of watched) {
					node.removeEventListener("input", onEdit);
					node.removeEventListener("change", onEdit);
				}
			};
		}
	};

	const sync = (text, kind = "error", control = null, related = []) => {
		if (text && kind === "error" && control) mark(control, related);
		else clear();
	};

	return Object.freeze({
		mark,
		clear,
		sync,
		getAlertId: () => alertEl?.id || alertId,
	});
}

const CONNECT_LINK_TOKEN_PATTERN = /^[A-Za-z0-9_-]{43}$/;
const CONNECT_LINK_MAX_FRAGMENT = 512;

/**
 * Extract and validate a connect-link URL from pasted or scanned text.
 *
 * Returns:
 * - { status: "valid", code, host, restPath, admin } when the URL matches this
 *   site's origin and REST path and carries a valid connect-link fragment.
 * - { status: "wrong-site", host, restPath } when a connect-link URL belongs
 *   to another site or REST path.
 * - null when the text does not contain a connect-link URL.
 */
export function parseConnectLinkUrl(text, expectedOrigin, expectedRestPath) {
	const visible = String(text ?? "").replace(/\p{Cf}/gu, "").trim();
	if (!visible) return null;
	const normalizedExpectedPath = String(expectedRestPath ?? "").replace(/\/+$/, "");
	const candidates = visible.match(/https:\/\/[^\s<>"{}|\\^`[\]]+/gi) ?? [];
	let wrongSite = null;
	for (const raw of candidates) {
		const cleaned = raw.replace(/[),.;!?]+$/, "");
		let url;
		try {
			url = new URL(cleaned);
		} catch {
			continue;
		}
		if (url.protocol !== "https:" || url.username || url.password) continue;
		const hash = url.hash;
		if (!hash || hash.charAt(0) !== "#" || hash.length > CONNECT_LINK_MAX_FRAGMENT) continue;
		const params = new URLSearchParams(hash.slice(1));
		const keys = [];
		params.forEach((_value, key) => {
			keys.push(key);
		});
		const shape = keys.slice().sort().join(",");
		if (shape !== "c,r" && shape !== "c,m,r") continue;
		const admin = shape === "c,m,r";
		if (admin && params.get("m") !== "a") continue;
		const code = params.get("c") || "";
		const restPath = params.get("r") || "";
		if (!CONNECT_LINK_TOKEN_PATTERN.test(code) || !restPath.startsWith("/")) continue;
		if (
			expectedOrigin &&
			normalizedExpectedPath &&
			url.origin === expectedOrigin &&
			restPath === normalizedExpectedPath
		) {
			return {
				status: "valid",
				code,
				host: url.host,
				restPath,
				admin,
			};
		}
		wrongSite = { status: "wrong-site", host: url.host, restPath };
	}
	return wrongSite;
}

// ---------------------------------------------------------------------------
// Local, zero-telemetry ISO/IEC 18004 QR decoder (Versions 1-15, ECC L/M/Q/H).
// Used as a pure-JavaScript fallback when BarcodeDetector is unavailable
// (such as iOS/iPadOS Safari and WebKit Home Screen web apps).
// ---------------------------------------------------------------------------

// Alignment pattern center coordinates for QR versions 1..15.
const QR_ALIGNMENT_CENTERS = [
	[],
	[],
	[6, 18],
	[6, 22],
	[6, 26],
	[6, 30],
	[6, 34],
	[6, 22, 38],
	[6, 24, 42],
	[6, 26, 46],
	[6, 28, 50],
	[6, 30, 54],
	[6, 32, 58],
	[6, 34, 62],
	[6, 26, 46, 66],
	[6, 26, 48, 70],
];

// ECC block tables for Versions 1..15.
// Indexed by [version][eccFormatBits], where format ECC bits are:
// 0 = M, 1 = L, 2 = H, 3 = Q.
// Entry: [ecPerBlock, g1Count, g1Data, g2Count, g2Data].
const QR_ECC_BLOCKS = [
	null,
	// V1
	[[10, 1, 16, 0, 0], [7, 1, 19, 0, 0], [17, 1, 9, 0, 0], [13, 1, 13, 0, 0]],
	// V2
	[[16, 1, 28, 0, 0], [10, 1, 34, 0, 0], [28, 1, 16, 0, 0], [22, 1, 22, 0, 0]],
	// V3
	[[26, 1, 44, 0, 0], [15, 1, 55, 0, 0], [22, 2, 13, 0, 0], [18, 2, 17, 0, 0]],
	// V4
	[[18, 2, 32, 0, 0], [20, 1, 80, 0, 0], [16, 4, 9, 0, 0], [26, 2, 24, 0, 0]],
	// V5
	[[24, 2, 43, 0, 0], [26, 1, 108, 0, 0], [22, 2, 11, 2, 12], [18, 2, 15, 2, 16]],
	// V6
	[[16, 4, 27, 0, 0], [18, 2, 68, 0, 0], [28, 4, 15, 0, 0], [24, 4, 19, 0, 0]],
	// V7
	[[18, 4, 31, 0, 0], [20, 2, 78, 0, 0], [26, 4, 13, 1, 14], [18, 2, 14, 4, 15]],
	// V8
	[[22, 2, 38, 2, 39], [24, 2, 97, 0, 0], [26, 4, 14, 2, 15], [22, 4, 18, 2, 19]],
	// V9
	[[22, 3, 36, 2, 37], [30, 2, 116, 0, 0], [24, 4, 12, 4, 13], [20, 4, 16, 4, 17]],
	// V10
	[[26, 4, 43, 1, 44], [18, 2, 68, 2, 69], [28, 6, 15, 2, 16], [24, 6, 19, 2, 20]],
	// V11
	[[30, 1, 50, 4, 51], [20, 4, 81, 0, 0], [24, 3, 12, 8, 13], [28, 4, 22, 4, 23]],
	// V12
	[[22, 6, 36, 2, 37], [24, 2, 92, 2, 93], [28, 7, 14, 4, 15], [26, 4, 20, 6, 21]],
	// V13
	[[22, 8, 37, 1, 38], [26, 4, 107, 0, 0], [22, 12, 11, 4, 12], [24, 8, 20, 4, 21]],
	// V14
	[[24, 4, 40, 5, 41], [30, 3, 115, 1, 116], [24, 11, 12, 5, 13], [20, 11, 16, 5, 17]],
	// V15
	[[24, 5, 41, 5, 42], [22, 5, 87, 1, 88], [24, 11, 12, 7, 13], [30, 5, 24, 7, 25]],
];

const QR_FORMAT_DECODE_TABLE = (() => {
	const table = new Int32Array(32);
	for (let data = 0; data < 32; data++) {
		let rem = data;
		for (let i = 0; i < 10; i++) {
			rem = (rem << 1) ^ ((rem >> 9) * 0x537);
		}
		table[data] = ((data << 10) | rem) ^ 0x5412;
	}
	return table;
})();

const QR_GF_EXP = new Uint8Array(512);
const QR_GF_LOG = new Uint8Array(256);
(() => {
	let x = 1;
	for (let i = 0; i < 255; i++) {
		QR_GF_EXP[i] = x;
		QR_GF_LOG[x] = i;
		x <<= 1;
		if (x & 0x100) x ^= 0x11d;
	}
	for (let i = 255; i < 512; i++) {
		QR_GF_EXP[i] = QR_GF_EXP[i - 255];
	}
})();

function qrGfMul(a, b) {
	if (a === 0 || b === 0) return 0;
	return QR_GF_EXP[QR_GF_LOG[a] + QR_GF_LOG[b]];
}

function qrGfInv(a) {
	if (a === 0) throw new Error("GF(256) division by zero");
	return QR_GF_EXP[255 - QR_GF_LOG[a]];
}

function qrPolyEval(poly, x) {
	let y = poly[0];
	for (let i = 1; i < poly.length; i++) {
		y = qrGfMul(y, x) ^ poly[i];
	}
	return y;
}

function qrRsCorrect(codewords, ecCount) {
	const syndromes = new Uint8Array(ecCount);
	let hasError = false;
	for (let i = 0; i < ecCount; i++) {
		const s = qrPolyEval(codewords, QR_GF_EXP[i]);
		syndromes[i] = s;
		if (s !== 0) hasError = true;
	}
	if (!hasError) return true;

	// Berlekamp-Massey for error locator polynomial sigma (ascending powers).
	let sigma = [1];
	let prevSigma = [1];
	let l = 0;
	let shift = 1;
	let prevDiscrepancy = 1;
	for (let n = 0; n < ecCount; n++) {
		let d = syndromes[n];
		for (let i = 1; i <= l; i++) {
			d ^= qrGfMul(sigma[i] ?? 0, syndromes[n - i]);
		}
		if (d === 0) {
			shift++;
		} else {
			const factor = qrGfMul(d, qrGfInv(prevDiscrepancy));
			const nextSigma = sigma.slice();
			const needed = prevSigma.length + shift;
			while (nextSigma.length < needed) nextSigma.push(0);
			for (let i = 0; i < prevSigma.length; i++) {
				nextSigma[i + shift] ^= qrGfMul(factor, prevSigma[i]);
			}
			if (2 * l <= n) {
				prevSigma = sigma;
				prevDiscrepancy = d;
				l = n + 1 - l;
				shift = 1;
			} else {
				shift++;
			}
			sigma = nextSigma;
		}
	}

	while (sigma.length > 1 && sigma[sigma.length - 1] === 0) sigma.pop();
	const errorCount = sigma.length - 1;
	if (errorCount === 0 || errorCount * 2 > ecCount) return false;

	// Chien search for roots of sigma(x^-1) = 0.
	const errorPositions = [];
	const errorLocators = [];
	for (let i = 0; i < codewords.length; i++) {
		const xInv = QR_GF_EXP[(255 - i) % 255];
		let val = sigma[0];
		let pow = 1;
		for (let j = 1; j < sigma.length; j++) {
			pow = qrGfMul(pow, xInv);
			val ^= qrGfMul(sigma[j], pow);
		}
		if (val === 0) {
			errorPositions.push(codewords.length - 1 - i);
			errorLocators.push(QR_GF_EXP[i]);
		}
	}
	if (errorPositions.length !== errorCount) return false;

	// Error evaluator polynomial omega(x) = (S(x) * sigma(x)) mod x^ecCount.
	const omega = new Uint8Array(ecCount);
	for (let i = 0; i < ecCount; i++) {
		let sum = 0;
		for (let j = 0; j < sigma.length && j <= i; j++) {
			sum ^= qrGfMul(sigma[j], syndromes[i - j]);
		}
		omega[i] = sum;
	}

	// Forney algorithm.
	for (let k = 0; k < errorCount; k++) {
		const xk = errorLocators[k];
		const xkInv = qrGfInv(xk);
		let num = 0;
		let pow = 1;
		for (let i = 0; i < ecCount; i++) {
			num ^= qrGfMul(omega[i], pow);
			pow = qrGfMul(pow, xkInv);
		}
		let den = 0;
		pow = 1;
		for (let i = 1; i < sigma.length; i += 2) {
			den ^= qrGfMul(sigma[i], pow);
			pow = qrGfMul(pow, qrGfMul(xkInv, xkInv));
		}
		if (den === 0) return false;
		codewords[errorPositions[k]] ^= qrGfMul(xk, qrGfMul(num, qrGfInv(den)));
	}

	// Verify syndromes are now all zero.
	for (let i = 0; i < ecCount; i++) {
		if (qrPolyEval(codewords, QR_GF_EXP[i]) !== 0) return false;
	}
	return true;
}

function qrHammingDistance(a, b) {
	let v = a ^ b;
	let count = 0;
	while (v) {
		v &= v - 1;
		count++;
	}
	return count;
}

function qrDecodeFormatBits(raw1, raw2) {
	let bestDist = 4;
	let bestData = -1;
	for (let data = 0; data < 32; data++) {
		const target = QR_FORMAT_DECODE_TABLE[data];
		const d1 = qrHammingDistance(raw1, target);
		if (d1 < bestDist) {
			bestDist = d1;
			bestData = data;
		}
		const d2 = qrHammingDistance(raw2, target);
		if (d2 < bestDist) {
			bestDist = d2;
			bestData = data;
		}
	}
	if (bestData < 0) return null;
	return { ecc: (bestData >> 3) & 3, mask: bestData & 7 };
}

function qrMaskBit(mask, x, y) {
	switch (mask) {
		case 0: return ((x + y) & 1) === 0;
		case 1: return (y & 1) === 0;
		case 2: return x % 3 === 0;
		case 3: return (x + y) % 3 === 0;
		case 4: return ((Math.floor(y / 2) + Math.floor(x / 3)) & 1) === 0;
		case 5: return ((x * y) % 2) + ((x * y) % 3) === 0;
		case 6: return ((((x * y) % 2) + ((x * y) % 3)) & 1) === 0;
		case 7: return ((((x + y) % 2) + ((x * y) % 3)) & 1) === 0;
		default: return false;
	}
}

function qrDecodeMatrix(matrix, dim) {
	const version = (dim - 17) / 4;
	if (!Number.isInteger(version) || version < 1 || version > 15) return null;

	// Read both 15-bit format copies (matches ISO/IEC 18004 & connect-link.js).
	let fmt1 = 0;
	for (let j = 0; j <= 5; j++) fmt1 |= matrix[j * dim + 8] << j;
	fmt1 |= matrix[7 * dim + 8] << 6;
	fmt1 |= matrix[8 * dim + 8] << 7;
	fmt1 |= matrix[8 * dim + 7] << 8;
	for (let k = 9; k < 15; k++) fmt1 |= matrix[8 * dim + (14 - k)] << k;

	let fmt2 = 0;
	for (let p = 0; p < 8; p++) fmt2 |= matrix[8 * dim + (dim - 1 - p)] << p;
	for (let n = 8; n < 15; n++) fmt2 |= matrix[(dim - 15 + n) * dim + 8] << n;

	const fmt = qrDecodeFormatBits(fmt1, fmt2);
	if (!fmt) return null;

	// Mark function modules.
	const fn = new Uint8Array(dim * dim);
	const markRect = (x0, y0, x1, y1) => {
		for (let y = Math.max(0, y0); y <= Math.min(dim - 1, y1); y++) {
			for (let x = Math.max(0, x0); x <= Math.min(dim - 1, x1); x++) {
				fn[y * dim + x] = 1;
			}
		}
	};
	// Finders + separators + format info.
	markRect(0, 0, 8, 8);
	markRect(dim - 8, 0, dim - 1, 8);
	markRect(0, dim - 8, 8, dim - 1);
	// Timing patterns.
	for (let t = 8; t < dim - 8; t++) {
		fn[6 * dim + t] = 1;
		fn[t * dim + 6] = 1;
	}
	// Alignment patterns.
	const centers = QR_ALIGNMENT_CENTERS[version];
	for (let i = 0; i < centers.length; i++) {
		for (let j = 0; j < centers.length; j++) {
			if (
				(i === 0 && j === 0) ||
				(i === 0 && j === centers.length - 1) ||
				(i === centers.length - 1 && j === 0)
			) {
				continue;
			}
			markRect(centers[i] - 2, centers[j] - 2, centers[i] + 2, centers[j] + 2);
		}
	}
	// Version info for V7+.
	if (version >= 7) {
		markRect(dim - 11, 0, dim - 9, 5);
		markRect(0, dim - 11, 5, dim - 9);
	}

	const spec = QR_ECC_BLOCKS[version][fmt.ecc];
	const [ecPerBlock, g1Count, g1Data, g2Count, g2Data] = spec;
	const totalBlocks = g1Count + g2Count;
	const totalDataCw = g1Count * g1Data + g2Count * g2Data;
	const totalCw = totalDataCw + totalBlocks * ecPerBlock;

	// Read unmasked codewords in zigzag order.
	const rawCw = new Uint8Array(totalCw);
	let bitIdx = 0;
	for (let right = dim - 1; right >= 1; right -= 2) {
		if (right === 6) right = 5;
		for (let vert = 0; vert < dim; vert++) {
			const y = ((right + 1) & 2) === 0 ? dim - 1 - vert : vert;
			for (let col = 0; col < 2; col++) {
				const x = right - col;
				if (!fn[y * dim + x] && bitIdx < totalCw * 8) {
					let bit = matrix[y * dim + x];
					if (qrMaskBit(fmt.mask, x, y)) bit ^= 1;
					rawCw[bitIdx >> 3] |= bit << (7 - (bitIdx & 7));
					bitIdx++;
				}
			}
		}
	}

	// De-interleave blocks and run Reed-Solomon error correction.
	const blocks = [];
	for (let b = 0; b < totalBlocks; b++) {
		const dataLen = b < g1Count ? g1Data : g2Data;
		blocks.push({ dataLen, cw: new Uint8Array(dataLen + ecPerBlock) });
	}
	let cursor = 0;
	const maxDataLen = g2Count > 0 ? g2Data : g1Data;
	for (let i = 0; i < maxDataLen; i++) {
		for (let b = 0; b < totalBlocks; b++) {
			if (i < blocks[b].dataLen) blocks[b].cw[i] = rawCw[cursor++];
		}
	}
	for (let i = 0; i < ecPerBlock; i++) {
		for (let b = 0; b < totalBlocks; b++) {
			blocks[b].cw[blocks[b].dataLen + i] = rawCw[cursor++];
		}
	}

	const dataBytes = new Uint8Array(totalDataCw);
	let outOff = 0;
	for (const block of blocks) {
		if (!qrRsCorrect(block.cw, ecPerBlock)) return null;
		dataBytes.set(block.cw.subarray(0, block.dataLen), outOff);
		outOff += block.dataLen;
	}

	// Parse QR data segments.
	let bitPos = 0;
	const totalBits = dataBytes.length * 8;
	const readBits = (n) => {
		if (bitPos + n > totalBits) return -1;
		let v = 0;
		for (let i = 0; i < n; i++) {
			v = (v << 1) | ((dataBytes[bitPos >> 3] >> (7 - (bitPos & 7))) & 1);
			bitPos++;
		}
		return v;
	};

	const ALPHANUM = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:";
	const outBytes = [];
	while (bitPos + 4 <= totalBits) {
		const mode = readBits(4);
		if (mode === 0) break;
		if (mode === 4) {
			// Byte mode.
			const count = readBits(version < 10 ? 8 : 16);
			if (count < 0 || bitPos + count * 8 > totalBits) return null;
			for (let i = 0; i < count; i++) outBytes.push(readBits(8));
		} else if (mode === 2) {
			// Alphanumeric mode.
			const count = readBits(version < 10 ? 9 : 11);
			if (count < 0) return null;
			for (let i = 0; i < Math.floor(count / 2); i++) {
				const pair = readBits(11);
				if (pair < 0 || pair >= 45 * 45) return null;
				outBytes.push(ALPHANUM.charCodeAt(Math.floor(pair / 45)));
				outBytes.push(ALPHANUM.charCodeAt(pair % 45));
			}
			if (count & 1) {
				const single = readBits(6);
				if (single < 0 || single >= 45) return null;
				outBytes.push(ALPHANUM.charCodeAt(single));
			}
		} else if (mode === 1) {
			// Numeric mode.
			const count = readBits(version < 10 ? 10 : 12);
			if (count < 0) return null;
			let rem = count;
			while (rem >= 3) {
				const v = readBits(10);
				if (v < 0 || v > 999) return null;
				const s = String(v).padStart(3, "0");
				for (let i = 0; i < 3; i++) outBytes.push(s.charCodeAt(i));
				rem -= 3;
			}
			if (rem === 2) {
				const v = readBits(7);
				if (v < 0 || v > 99) return null;
				const s = String(v).padStart(2, "0");
				outBytes.push(s.charCodeAt(0), s.charCodeAt(1));
			} else if (rem === 1) {
				const v = readBits(4);
				if (v < 0 || v > 9) return null;
				outBytes.push(48 + v);
			}
		} else if (mode === 7) {
			// ECI mode: skip assignment number.
			const first = readBits(8);
			if (first < 0) return null;
			if ((first & 0x80) !== 0) {
				if ((first & 0xc0) === 0x80) readBits(8);
				else if ((first & 0xe0) === 0xc0) readBits(16);
			}
		} else {
			return null;
		}
	}
	if (outBytes.length === 0) return null;
	return new TextDecoder("utf-8", { fatal: false }).decode(new Uint8Array(outBytes));
}

function qrBinarize(rgba, width, height) {
	const gray = new Uint8Array(width * height);
	for (let i = 0, p = 0; i < gray.length; i++, p += 4) {
		gray[i] = (77 * rgba[p] + 150 * rgba[p + 1] + 29 * rgba[p + 2]) >> 8;
	}
	// Adaptive 8x8 block thresholding with 5x5 neighborhood smoothing.
	const blockSize = 8;
	const subW = Math.max(1, Math.ceil(width / blockSize));
	const subH = Math.max(1, Math.ceil(height / blockSize));
	const blackPoints = new Uint8Array(subW * subH);
	for (let by = 0; by < subH; by++) {
		const y0 = Math.min(by * blockSize, Math.max(0, height - blockSize));
		const y1 = Math.min(height, y0 + blockSize);
		for (let bx = 0; bx < subW; bx++) {
			const x0 = Math.min(bx * blockSize, Math.max(0, width - blockSize));
			const x1 = Math.min(width, x0 + blockSize);
			let sum = 0;
			let min = 255;
			let max = 0;
			let count = 0;
			for (let y = y0; y < y1; y++) {
				const row = y * width;
				for (let x = x0; x < x1; x++) {
					const v = gray[row + x];
					sum += v;
					if (v < min) min = v;
					if (v > max) max = v;
					count++;
				}
			}
			let avg = count > 0 ? Math.floor(sum / count) : 128;
			if (max - min <= 24) {
				avg = min >> 1;
				if (by > 0 && bx > 0) {
					const neighborAvg =
						(blackPoints[(by - 1) * subW + bx] +
							2 * blackPoints[by * subW + (bx - 1)] +
							blackPoints[(by - 1) * subW + (bx - 1)]) >>
						2;
					if (min < neighborAvg) avg = neighborAvg;
				}
			}
			blackPoints[by * subW + bx] = avg;
		}
	}

	const bits = new Uint8Array(width * height);
	for (let by = 0; by < subH; by++) {
		const cy = Math.min(Math.max(by, 2), Math.max(0, subH - 3));
		const y0 = by * blockSize;
		const y1 = Math.min(height, y0 + blockSize);
		for (let bx = 0; bx < subW; bx++) {
			const cx = Math.min(Math.max(bx, 2), Math.max(0, subW - 3));
			let sum = 0;
			let n = 0;
			for (let dy = -2; dy <= 2; dy++) {
				const ny = cy + dy;
				if (ny < 0 || ny >= subH) continue;
				for (let dx = -2; dx <= 2; dx++) {
					const nx = cx + dx;
					if (nx < 0 || nx >= subW) continue;
					sum += blackPoints[ny * subW + nx];
					n++;
				}
			}
			const threshold = n > 0 ? sum / n : 128;
			const x0 = bx * blockSize;
			const x1 = Math.min(width, x0 + blockSize);
			for (let y = y0; y < y1; y++) {
				const row = y * width;
				for (let x = x0; x < x1; x++) {
					bits[row + x] = gray[row + x] <= threshold ? 1 : 0;
				}
			}
		}
	}
	return bits;
}

function qrIsFinderRatio(counts) {
	const total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
	if (total < 7) return false;
	const mod = total / 7;
	const maxVar = mod * 0.55;
	return (
		Math.abs(mod - counts[0]) < maxVar &&
		Math.abs(mod - counts[1]) < maxVar &&
		Math.abs(3 * mod - counts[2]) < 3 * maxVar &&
		Math.abs(mod - counts[3]) < maxVar &&
		Math.abs(mod - counts[4]) < maxVar
	);
}

function qrCrossCheckVertical(bits, w, h, startY, centerX, maxCount, origTotal) {
	const counts = [0, 0, 0, 0, 0];
	let y = startY;
	while (y >= 0 && bits[y * w + centerX]) { counts[2]++; y--; }
	if (y < 0) return NaN;
	while (y >= 0 && !bits[y * w + centerX] && counts[1] <= maxCount) { counts[1]++; y--; }
	if (y < 0 || counts[1] > maxCount) return NaN;
	while (y >= 0 && bits[y * w + centerX] && counts[0] <= maxCount) { counts[0]++; y--; }
	if (counts[0] > maxCount) return NaN;

	y = startY + 1;
	while (y < h && bits[y * w + centerX]) { counts[2]++; y++; }
	if (y === h) return NaN;
	while (y < h && !bits[y * w + centerX] && counts[3] < maxCount) { counts[3]++; y++; }
	if (y === h || counts[3] >= maxCount) return NaN;
	while (y < h && bits[y * w + centerX] && counts[4] < maxCount) { counts[4]++; y++; }
	if (counts[4] >= maxCount) return NaN;

	const total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
	if (5 * Math.abs(total - origTotal) >= 2 * origTotal) return NaN;
	return qrIsFinderRatio(counts) ? y - counts[4] - counts[3] - counts[2] / 2 : NaN;
}

function qrCrossCheckHorizontal(bits, w, h, startX, centerY, maxCount, origTotal) {
	const counts = [0, 0, 0, 0, 0];
	const row = centerY * w;
	let x = startX;
	while (x >= 0 && bits[row + x]) { counts[2]++; x--; }
	if (x < 0) return NaN;
	while (x >= 0 && !bits[row + x] && counts[1] <= maxCount) { counts[1]++; x--; }
	if (x < 0 || counts[1] > maxCount) return NaN;
	while (x >= 0 && bits[row + x] && counts[0] <= maxCount) { counts[0]++; x--; }
	if (counts[0] > maxCount) return NaN;

	x = startX + 1;
	while (x < w && bits[row + x]) { counts[2]++; x++; }
	if (x === w) return NaN;
	while (x < w && !bits[row + x] && counts[3] < maxCount) { counts[3]++; x++; }
	if (x === w || counts[3] >= maxCount) return NaN;
	while (x < w && bits[row + x] && counts[4] < maxCount) { counts[4]++; x++; }
	if (counts[4] >= maxCount) return NaN;

	const total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
	if (5 * Math.abs(total - origTotal) >= origTotal) return NaN;
	return qrIsFinderRatio(counts) ? x - counts[4] - counts[3] - counts[2] / 2 : NaN;
}

function qrFindFinderPatterns(bits, w, h) {
	const candidates = [];
	const step = Math.max(1, Math.min(3, Math.floor(h / 100)));
	for (let y = step - 1; y < h; y += step) {
		const counts = [0, 0, 0, 0, 0];
		let state = 0;
		const row = y * w;
		for (let x = 0; x < w; x++) {
			if (bits[row + x]) {
				if ((state & 1) === 1) state++;
				counts[state]++;
			} else {
				if ((state & 1) === 0) {
					if (state === 4) {
						if (qrIsFinderRatio(counts)) {
							const total = counts[0] + counts[1] + counts[2] + counts[3] + counts[4];
							let cx = x - counts[4] - counts[3] - counts[2] / 2;
							const cy = qrCrossCheckVertical(bits, w, h, y, Math.floor(cx), counts[2], total);
							if (!Number.isNaN(cy)) {
								cx = qrCrossCheckHorizontal(bits, w, h, Math.floor(cx), Math.floor(cy), counts[2], total);
								if (!Number.isNaN(cx)) {
									const mod = total / 7;
									let merged = false;
									for (const c of candidates) {
										if (
											Math.abs(c.y - cy) <= mod &&
											Math.abs(c.x - cx) <= mod &&
											Math.abs(c.mod - mod) <= Math.max(1, c.mod)
										) {
											const n = c.count + 1;
											c.x = (c.x * c.count + cx) / n;
											c.y = (c.y * c.count + cy) / n;
											c.mod = (c.mod * c.count + mod) / n;
											c.count = n;
											merged = true;
											break;
										}
									}
									if (!merged) candidates.push({ x: cx, y: cy, mod, count: 1 });
								}
							}
							state = 0;
							counts[0] = counts[1] = counts[2] = counts[3] = counts[4] = 0;
						} else {
							counts[0] = counts[2];
							counts[1] = counts[3];
							counts[2] = counts[4];
							counts[3] = 1;
							counts[4] = 0;
							state = 3;
						}
					} else {
						state++;
						counts[state]++;
					}
				} else {
					counts[state]++;
				}
			}
		}
	}
	if (candidates.length < 3) return null;
	candidates.sort((a, b) => b.count - a.count);
	const top = candidates.slice(0, Math.min(candidates.length, 6));
	let bestTriple = null;
	let bestScore = Infinity;
	for (let i = 0; i < top.length; i++) {
		for (let j = i + 1; j < top.length; j++) {
			for (let k = j + 1; k < top.length; k++) {
				const a = top[i], b = top[j], c = top[k];
				const avgMod = (a.mod + b.mod + c.mod) / 3;
				const modVar = Math.abs(a.mod - avgMod) + Math.abs(b.mod - avgMod) + Math.abs(c.mod - avgMod);
				if (modVar > avgMod * 0.75) continue;
				const dAB = Math.hypot(a.x - b.x, a.y - b.y);
				const dBC = Math.hypot(b.x - c.x, b.y - c.y);
				const dCA = Math.hypot(c.x - a.x, c.y - a.y);
				const sides = [dAB, dBC, dCA].sort((u, v) => u - v);
				if (sides[0] < avgMod * 10) continue;
				const score = Math.abs(sides[0] - sides[1]) / sides[0] + Math.abs(sides[2] - sides[0] * Math.SQRT2) / sides[2] + modVar / avgMod;
				if (score < bestScore) {
					bestScore = score;
					bestTriple = [a, b, c];
				}
			}
		}
	}
	if (!bestTriple || bestScore > 0.8) return null;

	// Identify topLeft (opposite the longest side = hypotenuse) and orient TR/BL.
	const [p0, p1, p2] = bestTriple;
	const d01 = Math.hypot(p0.x - p1.x, p0.y - p1.y);
	const d12 = Math.hypot(p1.x - p2.x, p1.y - p2.y);
	const d20 = Math.hypot(p2.x - p0.x, p2.y - p0.y);
	let tl, a, b;
	if (d12 >= d01 && d12 >= d20) { tl = p0; a = p1; b = p2; }
	else if (d20 >= d01 && d20 >= d12) { tl = p1; a = p0; b = p2; }
	else { tl = p2; a = p0; b = p1; }
	// Cross product (a - tl) x (b - tl): in screen coords (y down), TR->BL is positive.
	const cross = (a.x - tl.x) * (b.y - tl.y) - (a.y - tl.y) * (b.x - tl.x);
	const tr = cross > 0 ? a : b;
	const bl = cross > 0 ? b : a;
	return { tl, tr, bl };
}

function qrComputeHomography(src, dst) {
	// Solve 8x8 linear system for projective transform mapping src[i] -> dst[i].
	const A = [];
	const b = [];
	for (let i = 0; i < 4; i++) {
		const [x, y] = src[i];
		const [u, v] = dst[i];
		A.push([x, y, 1, 0, 0, 0, -u * x, -u * y]);
		b.push(u);
		A.push([0, 0, 0, x, y, 1, -v * x, -v * y]);
		b.push(v);
	}
	for (let col = 0; col < 8; col++) {
		let pivot = col;
		for (let row = col + 1; row < 8; row++) {
			if (Math.abs(A[row][col]) > Math.abs(A[pivot][col])) pivot = row;
		}
		if (Math.abs(A[pivot][col]) < 1e-12) return null;
		[A[col], A[pivot]] = [A[pivot], A[col]];
		[b[col], b[pivot]] = [b[pivot], b[col]];
		const diag = A[col][col];
		for (let j = col; j < 8; j++) A[col][j] /= diag;
		b[col] /= diag;
		for (let row = 0; row < 8; row++) {
			if (row === col) continue;
			const factor = A[row][col];
			for (let j = col; j < 8; j++) A[row][j] -= factor * A[col][j];
			b[row] -= factor * b[col];
		}
	}
	return b;
}

/**
 * A finder pattern's width along the line towards another finder, in pixels: dark 1, light 1,
 * dark 3, light 1, dark 1 modules. Measured along that line, so a turned code is measured right.
 * NaN when the line doesn't cross such a pattern.
 */
function qrFinderWidthTowards(bits, w, h, from, to) {
	const distance = Math.hypot(to.x - from.x, to.y - from.y);
	const dx = (to.x - from.x) / distance;
	const dy = (to.y - from.y) / distance;
	const edge = (sign) => {
		let dark = true;
		let changes = 0;
		for (let step = 0.5; step < distance; step += 0.5) {
			const x = Math.floor(from.x + sign * step * dx);
			const y = Math.floor(from.y + sign * step * dy);
			if (x < 0 || x >= w || y < 0 || y >= h) return NaN;
			if ((bits[y * w + x] === 1) !== dark) {
				dark = !dark;
				// Out of the centre, into the ring, out of the ring.
				if (++changes === 3) return step;
			}
		}
		return NaN;
	};
	return edge(1) + edge(-1);
}

/** The modules between two finder centres, or NaN. */
function qrModulesBetween(bits, w, h, a, b) {
	const width = (qrFinderWidthTowards(bits, w, h, a, b) + qrFinderWidthTowards(bits, w, h, b, a)) / 2;
	return (Math.hypot(b.x - a.x, b.y - a.y) * 7) / width;
}

/**
 * Places near the far corner that look like the bottom-right alignment pattern (a dark ring of
 * 5x5 modules around a light one around a dark one), best first. A phone is never held quite
 * parallel to the screen, and this fourth point is what shows how far it is tilted.
 */
function qrFindAlignmentCenters(bits, w, h, dim, tl, tr, bl) {
	const across = { x: (tr.x - tl.x) / (dim - 7), y: (tr.y - tl.y) / (dim - 7) };
	const down = { x: (bl.x - tl.x) / (dim - 7), y: (bl.y - tl.y) / (dim - 7) };
	const expected = {
		x: tl.x + (dim - 10) * (across.x + down.x),
		y: tl.y + (dim - 10) * (across.y + down.y),
	};
	const moduleSize = (Math.hypot(across.x, across.y) + Math.hypot(down.x, down.y)) / 2;
	const template = [];
	for (let row = -2; row <= 2; row++) {
		for (let col = -2; col <= 2; col++) {
			template.push({
				x: col * across.x + row * down.x,
				y: col * across.y + row * down.y,
				dark: Math.max(Math.abs(row), Math.abs(col)) === 1 ? 0 : 1,
			});
		}
	}
	const reach = Math.min(8, (dim - 7) / 3) * moduleSize;
	const stride = Math.max(1, moduleSize / 4);
	const spots = [];
	for (let y = expected.y - reach; y <= expected.y + reach; y += stride) {
		for (let x = expected.x - reach; x <= expected.x + reach; x += stride) {
			let wrong = 0;
			for (const point of template) {
				const px = Math.floor(x + point.x);
				const py = Math.floor(y + point.y);
				if (px < 0 || px >= w || py < 0 || py >= h || bits[py * w + px] !== point.dark) {
					if (++wrong > 5) break;
				}
			}
			if (wrong <= 5) spots.push({ x, y, wrong });
		}
	}
	spots.sort((a, b) => a.wrong - b.wrong);
	const centers = [];
	while (spots.length > 0 && centers.length < 4) {
		const best = spots[0];
		const near = spots.filter((spot) => spot.wrong === best.wrong && Math.hypot(spot.x - best.x, spot.y - best.y) <= moduleSize);
		centers.push({
			x: near.reduce((sum, spot) => sum + spot.x, 0) / near.length,
			y: near.reduce((sum, spot) => sum + spot.y, 0) / near.length,
		});
		for (let i = spots.length - 1; i >= 0; i--) {
			if (Math.hypot(spots[i].x - best.x, spots[i].y - best.y) <= 2 * moduleSize) spots.splice(i, 1);
		}
	}
	return centers;
}

/** Read the modules, with the fourth point [far] lying [farInset] modules in from the far corner. */
function qrSampleGrid(bits, w, h, dim, tl, tr, bl, far, farInset) {
	const src = [
		[3.5, 3.5],
		[dim - 3.5, 3.5],
		[3.5, dim - 3.5],
		[dim - farInset, dim - farInset],
	];
	const dst = [
		[tl.x, tl.y],
		[tr.x, tr.y],
		[bl.x, bl.y],
		[far.x, far.y],
	];
	const H = qrComputeHomography(src, dst);
	if (!H) return null;
	const matrix = new Uint8Array(dim * dim);
	for (let y = 0; y < dim; y++) {
		const my = y + 0.5;
		for (let x = 0; x < dim; x++) {
			const mx = x + 0.5;
			const denom = H[6] * mx + H[7] * my + 1;
			const px = Math.floor((H[0] * mx + H[1] * my + H[2]) / denom);
			const py = Math.floor((H[3] * mx + H[4] * my + H[5]) / denom);
			if (px < 0 || px >= w || py < 0 || py >= h) return null;
			matrix[y * dim + x] = bits[py * w + px];
		}
	}
	return matrix;
}

/**
 * Decode a QR code from an RGBA pixel buffer (e.g., Canvas ImageData).
 * Returns the decoded UTF-8 string, or null if no valid QR code was found.
 * Runs 100% locally with zero network calls or external dependencies.
 */
export function decodeQrFromImageData(rgba, width, height) {
	if (!rgba || width < 21 || height < 21 || rgba.length < width * height * 4) return null;
	const bits = qrBinarize(rgba, width, height);
	const finders = qrFindFinderPatterns(bits, width, height);
	if (!finders) return null;

	const { tl, tr, bl } = finders;
	const modules = [
		qrModulesBetween(bits, width, height, tl, tr),
		qrModulesBetween(bits, width, height, tl, bl),
	].filter(Number.isFinite);
	if (modules.length === 0) return null;
	const rawDim = modules.reduce((sum, count) => sum + count, 0) / modules.length + 7;
	const snapped = Math.min(77, Math.max(21, Math.round((rawDim - 17) / 4) * 4 + 17));
	const parallelogram = { x: tr.x + bl.x - tl.x, y: tr.y + bl.y - tl.y };

	// A wrong size or fourth point never decodes: the error correction refuses it.
	for (const dim of [snapped, snapped - 4, snapped + 4, snapped - 8, snapped + 8]) {
		if (dim < 21 || dim > 77) continue;
		const corners = dim >= 25
			? qrFindAlignmentCenters(bits, width, height, dim, tl, tr, bl).map((far) => [far, 6.5])
			: [];
		corners.push([parallelogram, 3.5]);
		for (const [far, farInset] of corners) {
			const matrix = qrSampleGrid(bits, width, height, dim, tl, tr, bl, far, farInset);
			const decoded = matrix && qrDecodeMatrix(matrix, dim);
			if (decoded) return decoded;
		}
	}
	return null;
}
