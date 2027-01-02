/**
 * Administrator ops sections for the iPhone/iPad web app (mode=admin, platform=web).
 *
 * Owned exclusively by the iOS-admin-parity workstream. The sibling shell
 * (admin-web-app.mjs) imports exactly two symbols from this file:
 *   - opsSectionsForScopes(scopes)
 *   - renderOpsSection(name, container, ctx)
 * Both shells also draw a person's own "pioneer-hours" and "auxiliary-pioneer" sections
 * through renderOpsSection (section 8 below); they belong to no device scope.
 *
 * Contract notes (verified against server + Android sources):
 * - Routes/scopes: wordpress-plugin/clm-overseer-suite/includes/Rest/Mobile_Routes.php
 *   GET+PUT /field-service (field-service:read/write), GET /participants
 *   (participants:read), POST /participants (participants:write, exact keys
 *   firstName/lastName/groupId/gender) and PATCH /participants/{id}
 *   (participants:write; this app sends exactly firstName/lastName/groupId),
 *   GET /emergency-families (emergency:read), GET /assignments (assignments:self).
 * - Families (since plugin 0.1.336; contracts/fixtures/mobile-families-v1.json) uses only the
 *   /families routes, and GET /emergency-participants for who can be a member: never an
 *   emergency record or an invitation, which stay on Emergency (/emergency-families). Its
 *   notes come only with one family, so that one is read before it is changed.
 * - GET /field-service with no month and year answers the latest month whose reports
 *   are due (last month, in the site's time zone; its month and year say
 *   which). The Field service section opens on it, then asks for the month shown.
 *   Every read sends includeInactive=1 so inactive publishers who have not reported
 *   are listed (with an Inactive label) as in WordPress.
 * - GET /field-service/report (field-service:read, no new scope) returns the month's
 *   saved reports as a PDF, one page per group; the Field service section hands it
 *   to the share sheet (navigator.share with files) and falls back to a download.
 * - Field-service save body mirrors Android MobileApiClient.saveFieldService:
 *   {month, year, reports:[{participantId, groupId, ministry, bibleStudies,
 *   hours, pioneerAux, remarks, clear}]}. Only rows that changed are sent, as
 *   the console and Android do: a saved row becomes the congregation's, so an
 *   untouched report a publisher sent stays theirs. Clearing every field on a
 *   saved report (clear:true) removes it. creditHours (since schema 1.0.86) is
 *   never part of hours: a row carries it from a plugin that keeps it, its box is
 *   shown only to those who report it or where the report holds some, and it is sent
 *   only from a card with the box. Without the key WordPress keeps what it holds.
 *   expectedUpdatedAt is the updatedAt the card was loaded with (null: no report): when a
 *   report was sent, changed or cleared since, nothing is saved (409 report_changed).
 * - The Field service section is also shown on a publisher connection, for a group
 *   overseer or assistant overseer (plugin 0.1.226; contract: contracts/fixtures/
 *   mobile-group-leader-v1.json). That connection holds no field-service scope, so the
 *   participant shell passes ctx.groupLeader = true, ctx.title, and ctx.canRead and
 *   ctx.canWrite functions that answer from its live GET me state. WordPress serves him
 *   his own groups only, and every row says whether he may fill it in (canEdit, true only
 *   for a publisher with no saved report in last month or this month): saved rows are
 *   read-only, a missing report of an older month reads "Not sent.", only the rows he
 *   filled in are sent (no groupId, never a clear), and they follow the rules a report
 *   sent from an app follows (Shared in the ministry is ticked for studies, hours or
 *   auxiliary pioneering; hours only for a pioneer or an auxiliary month; at most 744).
 *   A row he fills in has no Remarks box and is sent with remarks "" (WordPress refuses
 *   any other with 400 remarks_not_allowed, whose message is shown); saved rows show
 *   the remarks WordPress sends. With nothing left to fill in, a month from this
 *   device's month on reads as not started and an earlier one as closed, as Android
 *   says. 409 report_already_sent or 403 group_leader_outside_group loads the month
 *   again and says why. What he typed for publishers still missing is kept across every reload of
 *   the section (as Android's carryTypedGroupReports does). The shell may pass
 *   ctx.initialPeriod ({year, month}) to open on a month, ctx.registerReload(fn) to be
 *   handed the section's reload (fn(period) shows that month unless typed rows hold the
 *   shown one), and ctx.onReportsSent(participantIds, {year, month}) to hear which reports were
 *   sent, and for which month. The administrator's list opens on the reports that
 *   ctx.initialStatusFilter ('missing' or 'reported') names, with that filter in view, and
 *   Attendance at the meeting of ctx.initialPeriod.date: both once, when the section first
 *   shows its data. The administrator shell passes ctx.registerReload too: there
 *   the reload shows the shown month again and keeps what was typed and not saved on each
 *   report WordPress has not changed since (it is called when a report is sent from My report).
 *   A missing canEdit (an older plugin, or the administrator path) reads as true, and
 *   without ctx.groupLeader the section behaves exactly as before.
 * - The roster mirrors the Android app: adding a publisher takes names, group
 *   and brother or sister (M/F), which must be chosen (nothing is preselected);
 *   editing changes names and group only, as brother or sister is changed only
 *   in WordPress (the server refuses a change from a phone: 403
 *   gender_wordpress_only).
 * - My Assignments renders the overview.contractVersion:1 shape documented in
 *   docs/MOBILE-API.md ("Participant assignment overview"), grouped the way
 *   Android's AssignmentsScreen groups occurrences (Today / rest of week /
 *   later), implemented locally without touching participant-web-app.mjs.
 * - Attendance mirrors Android AttendanceScreen + MobileApiClient.saveAttendance:
 *   GET /attendance?month&year via Mobile::attendance (Meeting_Attendance::month
 *   shape: {month, year, meetings:[{kind, weekStart, date, attendance|null,
 *   inPersonAttendance|null, onlineAttendance|null, skipped, manualSkip,
 *   skipReason|null, automaticSkip, automaticReason|null, circuitVisit,
 *   onlineExpected}]}), PUT body exactly {month, year, meetings:[{kind,
 *   weekStart, attendance|null, inPersonAttendance|null, onlineAttendance|null,
 *   skipped, skipReason, expected}]} (20-entry cap, exact keys per entry;
 *   expected is what the card showed, so nobody's count is overwritten unseen).
 *   The total is always the sum of the two; an old one without them stays until
 *   a count replaces it. Only changed meetings are sent; a changed meeting with
 *   no count and no skip clears its entry. Counts 0..9999, together too, skip
 *   reason 200 code points, skipped+count is rejected. Month defaults to the
 *   device month/year (no site-clock endpoint); the server validates the range.
 *   A hall attendant or sound operator (GET /me's attendanceEntry) sees only this
 *   week's and last week's meetings, with a lock on every count somebody else
 *   saved, and no months, reasons or graphs. Shape: contracts/fixtures/
 *   mobile-attendance-entry-v1.json.
 * - The Memorial (since schema 1.0.85) has its own record a year, never among a month's
 *   meetings: the month it falls in has `memorial` {year, date} from the Monday of its week
 *   (since plugin 0.1.327), and without it there is nothing to open. GET /attendance/memorial?year is asked when it is opened, PUT
 *   sends all three figures with what the dialog showed. Only `canWritePartakers` (the
 *   Coordinator and the Secretary) offers a box for the partakers; other elders read the
 *   number, and an attendant's answer has none. Shape: contracts/fixtures/
 *   mobile-memorial-attendance-v1.json.
 * - Attendance graphs (Record | Graph, then Monthly averages | Every meeting) use
 *   the same attendance:read scope, no new one. GET /attendance/service-year
 *   [?serviceYear=YYYY] answers Meeting_Attendance::summary {serviceYear,
 *   months:[12 × {month, year, midweek:{meetings, total, average|null},
 *   weekend:{…}}] September..August, averageAttendanceMonth:{midweek|null,
 *   weekend|null}} plus currentServiceYear (site time zone); with no serviceYear
 *   the server picks its current one. GET /attendance/recent (no parameters)
 *   answers {today, from, to, meetings:[{kind, weekStart, date, attendance|null,
 *   skipped, circuitVisit}]} for the last 12 months; 3 and 6 months are cut from
 *   it here by the server's rule (date >= today minus N months, day clamped, plus
 *   one day). Each view asks once, when first shown; query values are strings
 *   (the server signs them as strings). Shape: contracts/fixtures/
 *   mobile-attendance-graphs-v1.json. Since plugin 0.1.311 every kind of a month
 *   also has inPerson and online {meetings, total, average|null}, and every meeting
 *   inPersonAttendance|null and onlineAttendance|null. With any such count in the
 *   shown period there are two graphs, Midweek and Weekend, on one scale, each with
 *   Total, In person and Online; without one (an older plugin leaves the keys out)
 *   the single graph of the totals. Charts are inline SVG made with
 *   createElementNS, coloured by participant-web-app.css classes and SVG
 *   presentation attributes only (the app's CSP is style-src 'self').
 * - Talk details reuses GET /schedule (default today..+90d window) and filters
 *   its publicTalks projection (Public_Talks::mobile_projection: id, date,
 *   talkNumber|null, title, speakerName, isLocal, speakerParticipantId|null,
 *   chairmanParticipantId, chairmanName, watchtowerReaderParticipantId,
 *   watchtowerReaderName, songNumber|null, status, rowVersion, hospitality
 *   {canOffer, arranged, mine, hostName?}, plus speakerCongregation/hasMedia/
 *   speakerStays for managers). Edit mirrors Android PublicTalkEditDialog:
 *   PUT /public-talks/{id}/details with exactly PUBLIC_TALK_DETAIL_KEYS
 *   (talkNumber, title, songNumber, speaker, hasMedia, speakerStays,
 *   expectedVersion); speaker is null or exactly {name, congregation}. Create
 *   mirrors the Android create dialog: POST /public-talks with exactly
 *   PUBLIC_TALK_CREATE_KEYS; speaker picker via GET /public-talks/speakers
 *   ?date= ({candidates, chairmen, readers} of {id, displayName,
 *   workedPreviousWeek, onSupportRoster}). Hospitality mirrors Android
 *   PublicTalkHospitalitySection: POST /public-talks/{id}/hospitality with
 *   exactly {offer:boolean}, offered only when the device carries
 *   assignments:self (the server 403s unlinked devices with
 *   participant_required). A row with livestream (since plugin 0.1.337) is a livestream from
 *   the branch office in place of the talk and the study: {title, openingPrayerParticipantId,
 *   openingPrayerName, closingPrayerParticipantId, closingPrayerName} is all of it, and the
 *   talk's fields only say it to older apps. Both dialogs can choose it once GET
 *   /public-talks/speakers sends prayers (who may pray that day); it is saved with exactly
 *   {kind: 'livestream', title, openingPrayerParticipantId, closingPrayerParticipantId} and
 *   date or expectedVersion, and deleted with POST /public-talks/{id}/delete and exactly
 *   {expectedVersion}. Shape: contracts/fixtures/mobile-livestream-weekend-v1.json.
 *   Both talk dialogs read GET /public-talk-programme when they
 *   open: outlines[].uses and repeatWeeks (since plugin 0.1.316) say when an outline was
 *   last given here and when it comes again too soon. Shape and words:
 *   contracts/fixtures/mobile-outline-and-part-history-v1.json.
 * - The Away talks and Programme views (public-talks:swap, since plugin 0.1.229) read
 *   GET /public-talk-programme and mirror Android's PublicTalkProgrammeScreen: a local
 *   speaker's dialog changes only his outlines (PUT /public-talk-speakers/{id} with exactly
 *   {outlineIds}), as approving a public speaker stays in WordPress; outline checklists offer
 *   the active outlines and those the speaker has, a retired one marked "(retired)"; an away
 *   talk keeps its outline when that outline has been retired since; the CSV import takes
 *   Public_Talk_Import's header and names each line WordPress did not take.
 *
 * Rules enforced here:
 * - Two-step confirm before every mutation (no destructive request fires on a
 *   single tap).
 * - Exact server errors are surfaced (message + status/code when present).
 * - Fail closed when a write scope is absent (controls disabled AND the
 *   handler re-checks before requesting).
 * - Memory-only: no localStorage/IndexedDB/Cache writes anywhere.
 * - All server text is rendered via helpers.element(tag, className, text)
 *   (textContent path). innerHTML is never used.
 */

/** Read scope gating per section. Roster reads via participants:read. */
const SECTION_READ_SCOPE = {
  'field-service': 'field-service:read',
  directory: 'participants:read',
  families: 'emergency:read',
  emergency: 'emergency:read',
  roster: 'participants:read',
  attendance: 'attendance:read',
  'talk-details': 'public-talks:candidates',
};

const SCOPE_FIELD_SERVICE_WRITE = 'field-service:write';
const SCOPE_PARTICIPANTS_WRITE = 'participants:write';
// What this app may set about a publisher, and what is done in WordPress.
const EDIT_NAMES_AND_GROUP =
  'Names and group only. Whether they are a brother or sister is changed in WordPress, ' +
  'like appointments, ratings, dates, and private details.';
const ADD_PUBLISHER_FIELDS =
  'Names, group, and whether they are a brother or sister. Once added, brother or sister is changed ' +
  'only in WordPress. Appointments, ratings, dates, and private details stay in WordPress.';
const ROSTER_DESCRIPTION =
  'Add publishers, and change their names and group. Whether a publisher is a brother or sister is chosen ' +
  'when adding and changed only in WordPress, like appointments, ratings, dates, and private details.';
const SCOPE_ASSIGNMENTS_SELF = 'assignments:self';
const SCOPE_ATTENDANCE_WRITE = 'attendance:write';
const SCOPE_PUBLIC_TALKS_SWAP = 'public-talks:swap';
const SCOPE_PUBLIC_TALKS_CANDIDATES = 'public-talks:candidates';
const SCOPE_SCHEDULE_READ = 'schedule:read';

const HOURS_PATTERN = /^\d{1,6}(\.\d{1,2})?$/;
// The most hours a report sent from an app may hold (a month's hours; Field_Service::app_report_hours).
const MAX_APP_REPORT_HOURS = 744;
// Whose reports have a box for credit hours (Field_Service::CREDIT_PIONEER_STATUSES).
const CREDIT_PIONEER_STATUSES = ['regular', 'special', 'field_missionary'];
const MAX_REMARKS = 1000;
const MAX_BATCH = 250;
const MAX_NAME = 100;
const MIN_YEAR = 2000;
const MAX_YEAR = 2200;

const MONTH_NAMES = [
  'January', 'February', 'March', 'April', 'May', 'June',
  'July', 'August', 'September', 'October', 'November', 'December',
];
// Field service shows this until WordPress names the month it opens on.
const LATEST_DUE_MONTH_LABEL = 'Latest month due';

/**
 * Return the ops sections visible for the given scope list.
 * Each section appears only when its read scope is present, and attendance also for an
 * elder, a hall attendant or a sound operator (GET /me's canViewAttendance and
 * attendanceEntry). Families also needs the right to change them, which the Coordinator
 * and the Secretary have (WordPress checks it on every request).
 *
 * @param {string[]} scopes Granted device scopes.
 * @param {object|null} profile The validated GET /me answer.
 * @returns {string[]} Subset of ['field-service','directory','families','emergency','attendance','talk-details'].
 */
export function opsSectionsForScopes(scopes, profile = null) {
  const set = new Set(Array.isArray(scopes) ? scopes : []);
  const out = [];
  if (set.has('field-service:read')) out.push('field-service');
  if (set.has('participants:read')) out.push('directory');
  if (set.has('emergency:read')) {
    if (profile && (profile.wpRole === 'clm_coordinator' || profile.wpRole === 'clm_secretary')) out.push('families');
    out.push('emergency');
  }
  if (set.has('attendance:read') || (profile && (profile.canViewAttendance === true || profile.attendanceEntry))) out.push('attendance');
  if (set.has('public-talks:candidates')) out.push('talk-details');
  return out;
}

/** True when the host shell provides a topbar refresh control and owns section refresh. */
function hasTopbarRefresh(ctx) {
  return Boolean(ctx && ctx.topbarRefresh === true);
}

/** True when a request failed because the device is offline or could not reach WordPress. */
function isOpsNetworkFailure(err) {
  if (!err || typeof err !== 'object') return false;
  if (typeof err.status === 'number') return false;
  return err instanceof TypeError ||
    err.code === 'local_network_unavailable' ||
    err.code === 'local_read_timeout' ||
    err.name === 'AbortError' ||
    (typeof navigator !== 'undefined' && navigator.onLine === false);
}

/**
 * Render one ops section into container.
 *
 * @param {string} name Section name.
 * @param {HTMLElement} container Host element (cleared first).
 * @param {object} ctx { scopes, profile, request, helpers:{ element, showMessage } }.
 */
export async function renderOpsSection(name, container, ctx) {
  disarmActiveConfirmButton();
  container.innerHTML = '';
  const modalHelper = (ctx && ctx.helpers && typeof ctx.helpers.mountAccessibleModal === 'function')
    ? ctx.helpers.mountAccessibleModal
    : (ctx && typeof ctx.mountAccessibleModal === 'function' ? ctx.mountAccessibleModal : null);
  activeOpsModalController = modalHelper;
  const h = makeHelpers(ctx);
  if (name === 'field-service') {
    await renderFieldService(container, ctx, h);
    return;
  }
  if (name === 'directory') {
    await renderDirectory(container, ctx, h);
    return;
  }
  if (name === 'families') {
    await renderFamilies(container, ctx, h);
    return;
  }
  if (name === 'emergency') {
    await renderEmergency(container, ctx, h);
    return;
  }
  if (name === 'roster') {
    await renderRoster(container, ctx, h);
    return;
  }
  if (name === 'assignments' || name === 'my-assignments') {
    await renderMyAssignments(container, ctx, h);
    return;
  }
  if (name === 'attendance') {
    await renderAttendance(container, ctx, h);
    return;
  }
  if (name === 'talk-details') {
    await renderTalkDetails(container, ctx, h);
    return;
  }
  // A person's own: the shells open these from My report, by no scope of the device's.
  if (name === 'pioneer-hours') {
    await renderPioneerHours(container, ctx, h);
    return;
  }
  if (name === 'auxiliary-pioneer') {
    await renderAuxiliaryPioneer(container, ctx, h);
    return;
  }
  container.appendChild(h.text('p', 'clm-ops-message', 'Unknown section.'));
}

/* ------------------------------------------------------------------ */
/* Shared helpers                                                      */
/* ------------------------------------------------------------------ */

const STATUS_DEBOUNCE_MS = 275;

function setStatusRole(node) {
  if (node && typeof node.setAttribute === 'function') {
    node.setAttribute('role', 'status');
    node.setAttribute('aria-live', 'polite');
    node.setAttribute('aria-atomic', 'true');
  }
  return node;
}

function createStatusAnnouncer(node, delayMs) {
  let timer = null;
  const wait = typeof delayMs === 'number' && delayMs >= 0 ? delayMs : STATUS_DEBOUNCE_MS;
  function cancel() {
    if (timer !== null) {
      clearTimeout(timer);
      timer = null;
    }
  }
  function write(text) {
    cancel();
    if (!node) return;
    node.textContent = text;
  }
  function schedule(text) {
    cancel();
    if (!node || node.isConnected === false) return;
    timer = setTimeout(function () {
      timer = null;
      if (!node || node.isConnected === false || node.textContent === text) return;
      node.textContent = text;
    }, wait);
  }
  return {
    cancel: cancel,
    write: write,
    schedule: schedule,
  };
}

/**
 * The line a screen reader reads out after a filter changed what a list shows; nobody sees it. The
 * same as createFilterStatusRegion in ./core, which this file cannot count on (see
 * newerCoreFunction in admin-web-app.mjs).
 */
function createFilterStatus(h) {
  const node = h.status('p', 'clm-sr-only', '');
  const announcer = createStatusAnnouncer(node);
  return {
    node: node,
    clear: function () { announcer.write(''); },
    announceCount: function (count, one, many, none, typed) {
      // A choice made is answered also when it shows as many as the one before it.
      if (!typed) node.textContent = '';
      const verb = typed ? (count === 1 ? 'matches' : 'match') : 'shown';
      announcer.schedule(count === 0 ? none : count + ' ' + (count === 1 ? one : many) + ' ' + verb + '.');
    },
  };
}

function makeHelpers(ctx) {
  const external = (ctx && ctx.helpers) || {};
  function element(tag, className, text) {
    if (typeof external.element === 'function') {
      return external.element(tag, className, text);
    }
    const node = document.createElement(tag || 'div');
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
  }
  function status(tag, className, text) {
    return setStatusRole(element(tag || 'p', className, text));
  }
  function showMessage(text, kind, options) {
    if (typeof external.showMessage === 'function') {
      external.showMessage(text, kind, false, options);
      return;
    }
    const announcer = typeof document !== 'undefined' ? document.querySelector('#clm-app-announcer') : null;
    if (announcer && text) {
      announcer.textContent = '';
      announcer.textContent = String(text);
    }
  }
  // Takes the note down only while it still says text (an older page has no way to: it stays).
  function withdrawMessage(text) {
    if (typeof external.withdrawMessage === 'function') external.withdrawMessage(text);
  }
  // For the shell (an older one has no such thing): a section that could not load is there after Try again.
  function sectionRetried() {
    if (typeof external.sectionRetried === 'function') external.sectionRetried();
  }
  function formatWordPressUtcTime(raw) {
    if (typeof external.formatWordPressUtcTime === 'function') {
      return external.formatWordPressUtcTime(raw);
    }
    return raw !== undefined && raw !== null ? String(raw) : '';
  }
  // Marks the field a dialog's error is about (see createValidationState in ./core). A page opened
  // before an update has none to give: the error is said all the same.
  function validationState(alertEl) {
    if (typeof external.createValidationState === 'function') return external.createValidationState(alertEl);
    return { sync: function () {}, clear: function () {} };
  }
  return {
    text: function (tag, className, text) {
      return element(tag, className, text);
    },
    status: status,
    showMessage: showMessage,
    withdrawMessage: withdrawMessage,
    sectionRetried: sectionRetried,
    formatWordPressUtcTime: formatWordPressUtcTime,
    validationState: validationState,
  };
}

function hasScope(ctx, scope) {
  return !!ctx && Array.isArray(ctx.scopes) && ctx.scopes.indexOf(scope) !== -1;
}

/**
 * Whether this device may read (canRead) or save (canWrite) field-service reports. The
 * administrator shell answers by scope. The publisher shell of a group overseer holds no
 * field-service scope, so it passes canRead and canWrite functions; they are asked every
 * time, so the section fails closed as soon as he no longer leads a group.
 */
function fieldServiceAllowed(ctx, scope, check) {
  if (ctx && typeof ctx[check] === 'function') return ctx[check]() === true;
  return hasScope(ctx, scope);
}

/** A group overseer's view of his group's reports, on his publisher connection. */
function isGroupLeaderView(ctx) {
  return !!ctx && ctx.groupLeader === true;
}

/** A refusal's code without the clm_ prefix WordPress's REST routes add. */
function plainErrorCode(err) {
  return err && typeof err.code === 'string' ? err.code.replace(/^clm_/, '') : '';
}

/** WordPress refused a report because one is already saved for that publisher and month. */
function isReportAlreadySent(err) {
  return !!err && err.status === 409 && plainErrorCode(err) === 'report_already_sent';
}

/** WordPress refused a save because one of its reports was sent, changed or cleared since the month was loaded. */
function isReportChanged(err) {
  return !!err && err.status === 409 && plainErrorCode(err) === 'report_changed';
}

/** WordPress refused a save because somebody changed the same thing after it was opened here. */
function isStaleRow(err) {
  return !!err && err.status === 409 && plainErrorCode(err) === 'stale_row';
}

/** WordPress refused a group overseer's report because the publisher is no longer in a group he leads. */
function isOutsideLeaderGroups(err) {
  return !!err && err.status === 403 && plainErrorCode(err) === 'group_leader_outside_group';
}

/** WordPress could not answer just now (500 clm_internal_error, such as a database error): try again. */
function isServerFailure(err) {
  return !!err && typeof err.status === 'number' && err.status >= 500;
}

/** Exact server error surface: message plus status/code when the transport provides them. */
function errorText(err) {
  const message = (err && err.message) ? String(err.message) : 'The request failed.';
  const extra = [];
  if (err && err.status !== undefined && err.status !== null) extra.push('status ' + err.status);
  // WordPress's codes help when reporting a problem; this app's own (local_*, such as
  // being offline) are already said in plain words by the message.
  if (err && err.code && !/^local_/.test(String(err.code))) extra.push(String(err.code));
  if (extra.length > 0) return message + ' (' + extra.join(', ') + ')';
  return message;
}

function sectionShell(h, title, description) {
  const wrap = document.createElement('section');
  wrap.className = 'clm-ops-section';
  wrap.appendChild(h.text('h2', 'clm-ops-heading', title));
  if (description) {
    wrap.appendChild(h.text('p', 'clm-ops-description', description));
  }
  const alert = h.text('p', 'clm-ops-error', '');
  alert.setAttribute('role', 'alert');
  alert.hidden = true;
  wrap.appendChild(alert);
  const body = document.createElement('div');
  body.className = 'clm-ops-body';
  wrap.appendChild(body);
  let noted = null;
  let wasOnPage = false;
  function showError(err) {
    const text = errorText(err);
    alert.hidden = false;
    alert.textContent = '';
    alert.appendChild(document.createTextNode(text));
    // The line above announces it; the note by the bottom bar only shows it.
    h.showMessage(text, 'error', { quiet: true });
    noted = text;
  }
  return {
    wrap: wrap,
    body: body,
    showError: showError,
    /** The same for a load: when the section was left meanwhile, the page shown now has nothing to do with it. */
    showLoadError: function (err) {
      if (!wasOnPage || wrap.isConnected) showError(err);
    },
    clearError: function () {
      wasOnPage = wasOnPage || wrap.isConnected;
      alert.hidden = true;
      alert.textContent = '';
      // The note goes with the line it repeats, unless it says something else by now.
      if (noted !== null && typeof h.withdrawMessage === 'function') h.withdrawMessage(noted);
      noted = null;
    },
  };
}

function readOnlyPanel(h, title, message) {
  const panel = document.createElement('div');
  panel.className = 'clm-ops-readonly';
  panel.appendChild(h.text('p', 'clm-ops-readonly-title', title));
  panel.appendChild(h.text('p', 'clm-ops-readonly-message', message));
  return panel;
}

function loadingRow(h, message) {
  const row = h.text('p', 'clm-ops-message', message);
  if (row && typeof row.setAttribute === 'function') row.setAttribute('data-clm-loading', '');
  return row;
}

/** True while list only says that it is loading, or that it could not be: a filter has nothing to draw there. */
function awaitsLoad(list) {
  return typeof list.querySelector === 'function' && list.querySelector('[data-clm-loading], .clm-load-error-card') !== null;
}

/**
 * Says in container that a load failed with err, with a Try again button that runs onRetry
 * once per tap. Not after a 403: WordPress would refuse it again. The section's own alert,
 * which says why, is the caller's. The focus the button takes with it when it goes is given
 * to the section's heading, and the shell hears when the section is there after all.
 */
function renderOpsLoadError(h, shell, container, message, err, onRetry) {
  const wrap = document.createElement('div');
  wrap.className = 'clm-load-error-card clm-load-error-card--embedded';
  wrap.appendChild(h.text('p', 'clm-ops-message', message));
  container.replaceChildren(wrap);
  if (err && err.status === 403) return;
  const retryButton = document.createElement('button');
  retryButton.type = 'button';
  retryButton.className = 'clm-button clm-button--primary clm-load-error-retry';
  retryButton.textContent = 'Try again';
  retryButton.dataset.clmRetry = '1';
  retryButton.setAttribute('aria-disabled', 'false');
  retryButton.setAttribute('aria-busy', 'false');
  function keepFocus() {
    const active = document.activeElement;
    const lost = !active || active === document.body || active === document.documentElement;
    if (lost && !retryButton.isConnected && shell.wrap.isConnected) focusSectionHeading(shell.wrap);
  }
  let retrying = false;
  retryButton.addEventListener('click', function () {
    if (retrying || retryButton.disabled) return;
    retrying = true;
    retryButton.setAttribute('aria-disabled', 'true');
    retryButton.setAttribute('aria-busy', 'true');
    retryButton.textContent = 'Trying again\u2026';
    const tried = Promise.resolve(onRetry());
    keepFocus();
    tried.catch(function () {}).then(function () {
      retrying = false;
      retryButton.setAttribute('aria-disabled', 'false');
      retryButton.setAttribute('aria-busy', 'false');
      retryButton.textContent = 'Try again';
      keepFocus();
      if (!awaitsLoad(container)) h.sectionRetried();
    });
  });
  wrap.appendChild(retryButton);
}

/** What a list shows now, to put back after a reload that fails offline; null while it only says it is loading. */
function paintedNodes(list) {
  if (typeof list.querySelector === 'function' && list.querySelector('[data-clm-loading]')) return null;
  return Array.prototype.slice.call(list.childNodes);
}

/** The page behind does not scroll while any dialog is open. */
function syncDialogOpen() {
  document.documentElement.classList.toggle('clm-dialog-open', document.querySelector('.clm-ops-dialog-overlay') !== null);
}

/**
 * Mount a modal overlay on document.body. Escape closes it, and so does a tap on
 * the backdrop until something has been typed or chosen in it (a stray tap must
 * not throw a filled form away). Neither closes it while canDismiss() says no:
 * a save in progress reports its failure inside the dialog. While one is in
 * progress the dialog carries data-clm-saving, so the shell's Inbox leaves it be.
 * Returns a close() callback that also cleans up the key listener. The shell takes
 * a section's dialogs down (an alert opening the Inbox, the connection ending) with a
 * clm-ops-dialog-dismiss event, so close() runs then too and nothing the dialog
 * held stays reachable through the key listener. onDismissed, when given, runs after the
 * person closed it with Escape or a tap outside (not after close() or the shell's event),
 * so callers can settle state or run custom dismiss cleanup.
 *
 * The focus when it closes: by default (options.callerPlacesFocus omitted or falsy), the
 * dialog gives the focus back to the button or link that opened it when that is still on
 * the page, including on Escape and backdrop dismiss; close({ restoreFocus: false }) does
 * not. Pass { callerPlacesFocus: true } in the fifth options argument when the caller
 * places focus itself on every close (the pioneer hours day dialogs: the day saved or
 * removed, or the control that opened it), so nothing else moves it.
 */
let activeOpsModalController = null;
let fallbackOpsTitleCounter = 0;

function fallbackOpsModalController(options) {
  const overlay = options.overlay;
  const dialog = options.dialog || (overlay && overlay.querySelector ? overlay.querySelector('[role="dialog"]') : null) || overlay;
  // Only a button or link can have opened it: a text field that merely still had the focus is
  // not given it back (the keyboard would open over the page).
  const activeNow = document.activeElement;
  const opener = options.opener !== undefined
    ? options.opener
    : (activeNow && typeof activeNow.focus === 'function' && /^(BUTTON|A|SUMMARY)$/.test(String(activeNow.tagName || '').toUpperCase()) ? activeNow : null);
  if (dialog && typeof dialog.setAttribute === 'function') {
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    if (!dialog.getAttribute('aria-labelledby') && !dialog.getAttribute('aria-label')) {
      const heading = dialog.querySelector ? dialog.querySelector('h2, h3, .clm-ops-dialog-title') : null;
      if (heading && heading.textContent && heading.textContent.trim()) {
        if (!heading.id) {
          fallbackOpsTitleCounter += 1;
          heading.id = 'clm-ops-dialog-title-' + fallbackOpsTitleCounter;
        }
        dialog.setAttribute('aria-labelledby', heading.id);
      } else {
        dialog.setAttribute('aria-label', options.fallbackLabel || 'Dialog');
      }
    }
    if (dialog.getAttribute('tabindex') === null) dialog.setAttribute('tabindex', '-1');
  }
  const host = options.host || (overlay && overlay.parentNode) || document.body;
  if (overlay && !overlay.parentNode && host) host.appendChild(overlay);
  let closed = false;
  let edited = false;
  const canDismissFn = typeof options.canDismiss === 'function' ? options.canDismiss : function () { return true; };
  function markEdited() {
    edited = true;
  }
  function onClick(event) {
    if (!closed && event.target === overlay && !edited && canDismissFn()) {
      close({ restoreFocus: options.restoreFocusOnDismiss !== false, reason: 'backdrop' });
      if (typeof options.onDismiss === 'function') options.onDismiss('backdrop');
    }
  }
  function onKeyDown(event) {
    if (closed) return;
    if (event.key === 'Escape' && canDismissFn()) {
      if (typeof event.preventDefault === 'function') event.preventDefault();
      close({ restoreFocus: options.restoreFocusOnDismiss !== false, reason: 'escape' });
      if (typeof options.onDismiss === 'function') options.onDismiss('escape');
    }
  }
  overlay.addEventListener('input', markEdited);
  overlay.addEventListener('change', markEdited);
  overlay.addEventListener('click', onClick);
  document.addEventListener('keydown', onKeyDown);
  syncDialogOpen();
  const target = options.initialFocus;
  if (target && typeof target.focus === 'function') {
    try { target.focus({ preventScroll: true }); } catch { target.focus(); }
  } else if (dialog && typeof dialog.focus === 'function') {
    try { dialog.focus({ preventScroll: true }); } catch { dialog.focus(); }
  }
  function close(opts) {
    if (closed) return;
    closed = true;
    // Before the opener takes the focus back: that would take the first tap back aloud.
    disarmConfirmInside(overlay);
    const shouldRestore = !(opts && opts.restoreFocus === false);
    document.removeEventListener('keydown', onKeyDown);
    overlay.removeEventListener('input', markEdited);
    overlay.removeEventListener('change', markEdited);
    overlay.removeEventListener('click', onClick);
    if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
    syncDialogOpen();
    const activeAtClose = document.activeElement;
    const focusIsElsewhere = !!activeAtClose && activeAtClose !== document.body && activeAtClose !== document.documentElement
      && !(overlay && typeof overlay.contains === 'function' && overlay.contains(activeAtClose));
    if (shouldRestore && !focusIsElsewhere && opener && opener.isConnected && typeof opener.focus === 'function') {
      try { opener.focus({ preventScroll: true }); } catch { opener.focus(); }
    }
    if (typeof options.onClose === 'function') {
      options.onClose({ reason: (opts && opts.reason) || 'programmatic', restoreFocus: shouldRestore });
    }
  }
  return { close: close, isOpen: function () { return !closed; }, markEdited: markEdited, opener: opener };
}

function mountOverlayModal(overlay, focusTarget, canDismiss, onDismissed, options) {
  const mountFn = typeof activeOpsModalController === 'function'
    ? activeOpsModalController
    : fallbackOpsModalController;
  const dialog = overlay && overlay.querySelector ? overlay.querySelector('[role="dialog"]') : overlay;
  let controller = null;
  const callerPlacesFocus = Boolean(options && options.callerPlacesFocus);
  function onDismissEvent() {
    disarmConfirmInside(overlay);
    if (controller) controller.close({ restoreFocus: false, reason: 'dismiss-event' });
  }
  overlay.addEventListener('clm-ops-dialog-dismiss', onDismissEvent);
  const mountOptions = {
    overlay: overlay,
    dialog: dialog,
    host: document.body,
    initialFocus: focusTarget || null,
    canDismiss: typeof canDismiss === 'function' ? canDismiss : function () { return true; },
    restoreFocusOnDismiss: !callerPlacesFocus,
    onDismiss: function () {
      if (typeof onDismissed === 'function') onDismissed();
    },
    onClose: function () {
      // Every way a dialog closes ends here, on the shared controller and on the older one
      // above (also an overlay the controller found taken off the page).
      disarmConfirmInside(overlay);
      overlay.removeEventListener('clm-ops-dialog-dismiss', onDismissEvent);
      syncDialogOpen();
      if (options && typeof options.onClose === 'function') options.onClose();
    },
  };
  if (callerPlacesFocus) mountOptions.opener = null;
  controller = mountFn(mountOptions);
  // A live region is only read out when it was there before its words changed. The
  // controller has marked the dialog aria-modal by now.
  let modal = null;
  if (dialog && dialog.getAttribute('aria-modal') === 'true') modal = dialog;
  else if (overlay.getAttribute('aria-modal') === 'true') modal = overlay;
  else modal = overlay.querySelector('[aria-modal="true"]');
  if (modal) dialogConfirmStatus(modal);
  return function close(opts) {
    // Before the controller gives the focus back to the opener: no first tap is left
    // waiting in a dialog that is gone, and taking it back says nothing.
    disarmConfirmInside(overlay);
    if (controller) {
      controller.close({
        restoreFocus: !callerPlacesFocus && !(opts && opts.restoreFocus === false),
        reason: (opts && opts.reason) || 'programmatic',
      });
    }
  };
}

function unsavedCountLabel(count) {
  return count === 1 ? '1 unsaved change' : count + ' unsaved changes';
}

function createUnsavedBadge() {
  const badge = document.createElement('span');
  badge.className = 'clm-ops-unsaved-badge';
  badge.hidden = true;
  const dot = document.createElement('span');
  dot.className = 'clm-ops-unsaved-dot';
  dot.setAttribute('aria-hidden', 'true');
  badge.appendChild(dot);
  badge.appendChild(document.createTextNode('Unsaved'));
  return badge;
}

function createBeforeUnloadController(node) {
  let attached = false;
  function onBeforeUnload(event) {
    event.preventDefault();
    event.returnValue = '';
  }
  function setDirty(dirty) {
    if (typeof window === 'undefined' || typeof window.addEventListener !== 'function') return;
    // A save answering after its section was left must not warn about cards nobody can see.
    if (dirty && node && node.isConnected === false) dirty = false;
    if (dirty && !attached) {
      window.addEventListener('beforeunload', onBeforeUnload);
      attached = true;
    } else if (!dirty && attached) {
      window.removeEventListener('beforeunload', onBeforeUnload);
      attached = false;
    }
  }
  function cleanup() {
    setDirty(false);
  }
  return { setDirty: setDirty, cleanup: cleanup };
}

function syncBottomNavHeightVar() {
  if (typeof document === 'undefined' || !document.documentElement) return;
  // The page holds a bar for publishers and one for administrators; the hidden one has no height.
  const navs = document.querySelectorAll('.clm-bottom-nav');
  for (let i = 0; i < navs.length; i += 1) {
    const nav = navs[i];
    if (!nav || typeof nav.offsetHeight !== 'number' || nav.offsetHeight <= 0) continue;
    if (typeof nav.closest === 'function' && nav.closest('[hidden]')) continue;
    if (typeof window !== 'undefined' && typeof window.getComputedStyle === 'function') {
      const style = window.getComputedStyle(nav);
      if (style && (style.display === 'none' || style.visibility === 'hidden')) continue;
    }
    document.documentElement.style.setProperty('--clm-bottom-nav-height', nav.offsetHeight + 'px');
    return;
  }
}

/** Bring [block] to the top of the page, under the top bar, with the focus on [target] in it. */
function openAt(target, block) {
  if (!target) return;
  if (!target.matches('button')) target.setAttribute('tabindex', '-1');
  target.focus({ preventScroll: true });
  block.scrollIntoView({ block: 'start' });
}

function focusSectionHeading(root, options) {
  if (typeof document === 'undefined') return false;
  const section = root && typeof root.closest === 'function' ? root.closest('.clm-ops-section') : null;
  const heading = (section && section.querySelector('.clm-ops-heading, h1, h2, h3'))
    || (root && typeof root.querySelector === 'function' ? root.querySelector('.clm-ops-heading, h1, h2, h3') : null)
    || document.querySelector('#clm-admin-title');
  if (!heading || !heading.isConnected || typeof heading.focus !== 'function') return false;
  if (typeof heading.closest === 'function' && heading.closest('[hidden]')) return false;
  if (!heading.hasAttribute('tabindex')) heading.setAttribute('tabindex', '-1');
  heading.focus(options);
  return true;
}

function createStickySaveBar(host, options) {
  const opts = options || {};
  const bar = document.createElement('div');
  bar.className = 'clm-ops-sticky-bar';
  bar.setAttribute('role', 'region');
  bar.setAttribute('aria-label', 'Unsaved changes');

  const inner = document.createElement('div');
  inner.className = 'clm-ops-sticky-bar-inner';

  const status = document.createElement('div');
  status.className = 'clm-ops-sticky-bar-status';
  const dot = document.createElement('span');
  dot.className = 'clm-ops-unsaved-dot';
  dot.setAttribute('aria-hidden', 'true');
  const countEl = document.createElement('span');
  countEl.className = 'clm-ops-sticky-bar-count';
  status.appendChild(dot);
  status.appendChild(countEl);

  const actions = document.createElement('div');
  actions.className = 'clm-ops-sticky-bar-actions';

  // Both take two taps, as the list's own button does: sending is final for a group
  // overseer, and one stray tap must not throw away a month of typing.
  const discardBtn = confirmButton('Discard', 'Confirm discard', function () {
    if (typeof opts.onDiscard === 'function') opts.onDiscard();
  });
  discardBtn.classList.add('clm-ops-sticky-discard');

  const saveBtn = confirmButton(opts.saveLabel, opts.confirmLabel, function () {
    if (typeof opts.onSave === 'function') opts.onSave(saveBtn);
  });
  saveBtn.classList.add('clm-ops-primary', 'clm-ops-sticky-save');
  let wasBusy = false;
  let lastFocused = null;

  function onHostFocusIn(event) {
    const target = event && event.target;
    if (!target || typeof target.focus !== 'function') return;
    if (bar.contains(target)) return;
    if (host && typeof host.contains === 'function' && !host.contains(target)) return;
    lastFocused = target;
  }

  if (host && typeof host.addEventListener === 'function') {
    host.addEventListener('focusin', onHostFocusIn);
  }

  function isBusyAction(target) {
    if (!target || typeof target.closest !== 'function') return false;
    const btn = target.closest('button');
    return Boolean(btn && bar.contains(btn) && (wasBusy || btn.getAttribute('aria-disabled') === 'true'));
  }

  bar.addEventListener('click', function (event) {
    if (!isBusyAction(event.target)) return;
    event.preventDefault();
    event.stopPropagation();
  }, true);

  bar.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter' && event.key !== ' ' && event.key !== 'Spacebar') return;
    if (!isBusyAction(event.target)) return;
    event.preventDefault();
    event.stopPropagation();
  }, true);

  function isUsableFocusTarget(el) {
    if (!el || typeof el.focus !== 'function') return false;
    if (!el.isConnected) return false;
    if (bar.contains(el)) return false;
    if (el.disabled) return false;
    if (typeof el.closest === 'function' && el.closest('[hidden]')) return false;
    return true;
  }

  function restoreFocusBeforeDetach() {
    const customTarget = typeof opts.getFocusTarget === 'function' ? opts.getFocusTarget() : null;
    if (isUsableFocusTarget(customTarget)) {
      if (/^H[1-6]$/.test(String(customTarget.tagName || '')) && !customTarget.hasAttribute('tabindex')) {
        customTarget.setAttribute('tabindex', '-1');
      }
      customTarget.focus();
      return;
    }
    if (isUsableFocusTarget(lastFocused)) {
      lastFocused.focus();
      return;
    }
    focusSectionHeading(host);
  }

  function setButtonBusy(btn, isBusy) {
    if (isBusy) {
      btn.setAttribute('aria-disabled', 'true');
      btn.setAttribute('aria-busy', 'true');
    } else {
      btn.removeAttribute('aria-disabled');
      btn.removeAttribute('aria-busy');
      // A Refresh disables every button on the page and later enables those still on it. The
      // bar may have left the page by then, so its buttons are enabled here.
      btn.disabled = false;
    }
  }

  actions.appendChild(discardBtn);
  actions.appendChild(saveBtn);
  inner.appendChild(status);
  inner.appendChild(actions);
  bar.appendChild(inner);

  function setState(next) {
    const count = Number(next && next.count) || 0;
    const busy = Boolean(next && next.busy);
    const forceHidden = Boolean(next && next.hidden);
    const visible = count > 0 && !forceHidden;
    const hadFocus = Boolean(typeof document !== 'undefined' && bar.contains(document.activeElement));
    if (!visible || busy) disarmConfirmInside(bar);
    if (visible) {
      if (bar.parentNode !== host && host) host.appendChild(bar);
      syncBottomNavHeightVar();
      countEl.textContent = unsavedCountLabel(count);
    } else if (bar.parentNode) {
      if (hadFocus || (typeof document !== 'undefined' && bar.contains(document.activeElement))) {
        restoreFocusBeforeDetach();
      }
      bar.parentNode.removeChild(bar);
    }
    setButtonBusy(discardBtn, busy);
    setButtonBusy(saveBtn, busy);
    // Only as it changes: an armed button keeps its "Confirm" words.
    if (busy !== wasBusy) saveBtn.textContent = busy ? 'Saving…' : opts.saveLabel;
    wasBusy = busy;
    return visible;
  }

  return { node: bar, saveButton: saveBtn, discardButton: discardBtn, setState: setState };
}

function confirmUnsavedChangesModal(h, options) {
  return new Promise(function (resolve) {
    let settled = false;
    function finish(outcome) {
      if (settled) return;
      settled = true;
      if (typeof options.onSettle === 'function') options.onSettle(outcome);
      resolve(outcome);
    }

    const box = openOpsModalShell(h, 'Unsaved changes', { savingValue: '1' });
    const description = h.text(
      'p',
      'clm-ops-dialog-sub',
      'You have ' + unsavedCountLabel(options.count) + (typeof options.save === 'function'
        ? '. Save before leaving?'
        : '. They cannot be saved until this month has loaded.')
    );
    unsavedDialogCounter += 1;
    description.id = 'clm-ops-unsaved-description-' + unsavedDialogCounter;
    box.dialog.setAttribute('aria-describedby', description.id);
    box.dialog.appendChild(description);

    const actions = document.createElement('div');
    actions.className = 'clm-unsaved-modal-actions';

    const saveBtn = document.createElement('button');
    saveBtn.type = 'button';
    saveBtn.className = 'clm-ops-primary';
    saveBtn.textContent = 'Save and continue';

    const discardBtn = document.createElement('button');
    discardBtn.type = 'button';
    discardBtn.textContent = 'Discard changes';

    const stayBtn = document.createElement('button');
    stayBtn.type = 'button';
    stayBtn.textContent = 'Stay here';

    box.lockWhileSaving(saveBtn);
    box.lockWhileSaving(discardBtn);
    box.lockWhileSaving(stayBtn);

    if (typeof options.save === 'function') actions.appendChild(saveBtn);
    actions.appendChild(discardBtn);
    actions.appendChild(stayBtn);
    box.dialog.appendChild(actions);

    const closeModal = mountOverlayModal(box.overlay, stayBtn, function () { return !box.isSaving(); }, function () {
      finish('stay');
    });
    // The shell takes dialogs down (an alert, the privacy notice): that is "stay", or the
    // section would go on believing the question is still open and ignore every button.
    box.overlay.addEventListener('clm-ops-dialog-dismiss', function () {
      finish('stay');
    });

    // The opener gets the focus back however the question is answered: it stays on the page.
    stayBtn.addEventListener('click', function () {
      if (box.isSaving()) return;
      closeModal({ restoreFocus: true, reason: 'stay' });
      finish('stay');
    });

    discardBtn.addEventListener('click', function () {
      if (box.isSaving()) return;
      if (typeof options.discard === 'function') options.discard();
      closeModal({ restoreFocus: true, reason: 'discard' });
      finish('discard');
    });

    saveBtn.addEventListener('click', function () {
      if (box.isSaving()) return;
      box.setSaving(true);
      saveBtn.textContent = 'Saving…';
      Promise.resolve(typeof options.save === 'function' ? options.save() : false).then(function (ok) {
        box.setSaving(false);
        if (ok) {
          closeModal({ restoreFocus: true, reason: 'save' });
          finish('save');
        } else {
          closeModal({ restoreFocus: true, reason: 'save-failed' });
          finish('stay');
        }
      }).catch(function () {
        box.setSaving(false);
        closeModal({ restoreFocus: true, reason: 'save-failed' });
        finish('stay');
      });
    });
  });
}

/** Numbers the unsaved-changes dialogs, for their description ids. */
let unsavedDialogCounter = 0;

/** Currently armed confirmButton entry ({ button, disarm }) or null. */
let activeArmedConfirm = null;

/**
 * Take the first tap back, saying nothing and moving no focus, when the armed button is in
 * this overlay: its dialog is closing. The first Escape never gets this far: the armed
 * button's own listener (document, capture) takes it and stops it before the dialog's
 * listener (document, bubble) on either controller, so one Escape is never handled twice.
 */
function disarmConfirmInside(overlay) {
  if (activeArmedConfirm && overlay && typeof overlay.contains === 'function' && overlay.contains(activeArmedConfirm.button)) {
    activeArmedConfirm.disarm({ restoreFocus: false, announce: false });
  }
}

/** Polite live region on document.body for confirmButton instances outside a dialog. */
let sharedConfirmStatus = null;

function disarmActiveConfirmButton() {
  if (!activeArmedConfirm) return;
  const current = activeArmedConfirm;
  activeArmedConfirm = null;
  current.disarm({ restoreFocus: false, announce: false });
}

function newConfirmStatus(doc) {
  const line = doc.createElement('p');
  line.className = 'clm-sr-only';
  line.setAttribute('role', 'status');
  line.setAttribute('aria-live', 'polite');
  line.setAttribute('aria-atomic', 'true');
  line.setAttribute('data-clm-confirm-status', '1');
  return line;
}

function getSharedConfirmStatus(doc) {
  const targetDoc = doc || document;
  if (
    sharedConfirmStatus &&
    sharedConfirmStatus.ownerDocument === targetDoc &&
    sharedConfirmStatus.isConnected
  ) {
    return sharedConfirmStatus;
  }
  sharedConfirmStatus = newConfirmStatus(targetDoc);
  if (targetDoc.body) {
    targetDoc.body.appendChild(sharedConfirmStatus);
  }
  return sharedConfirmStatus;
}

/**
 * The live region of one modal dialog. A screen reader leaves out what is outside an
 * aria-modal dialog, so a button inside one is announced from inside it.
 */
function dialogConfirmStatus(dialog) {
  for (let i = 0; i < dialog.children.length; i += 1) {
    if (dialog.children[i].getAttribute('data-clm-confirm-status') === '1') return dialog.children[i];
  }
  const line = newConfirmStatus(dialog.ownerDocument);
  dialog.appendChild(line);
  return line;
}

/** The modal dialog an element is in, or null. */
function modalDialogOf(element) {
  return element && typeof element.closest === 'function' ? element.closest('[aria-modal="true"]') : null;
}

/** Controls a tap on which always sends a click, also in iOS Safari. */
const CONFIRM_INTERACTIVE = 'button, a[href], input, select, textarea, label, summary, [role="button"], [tabindex]';

/**
 * The control a press landed on, or null for plain text or background. A dialog and its
 * heading carry tabindex="-1" only so the modal controller can put the focus there when
 * the dialog opens: a tap on them sends no click, so they are not controls.
 */
function pressedControl(target) {
  let node = target && typeof target.closest === 'function' ? target.closest(CONFIRM_INTERACTIVE) : null;
  while (
    node &&
    node.getAttribute('tabindex') === '-1' &&
    node.matches('[role="dialog"], [aria-modal="true"], .clm-ops-dialog-overlay, h1, h2, h3, .clm-ops-dialog-title')
  ) {
    node = node.parentElement ? node.parentElement.closest(CONFIRM_INTERACTIVE) : null;
  }
  return node;
}

/**
 * What the control that takes the first tap back is called: "Don’t save" beside
 * "Confirm save". An armed name that is not "Confirm <action>" gets "Go back".
 */
function confirmBackLabel(armedText) {
  const match = /^Confirm\s+(\S.*)$/.exec(String(armedText || ''));
  return match ? 'Don’t ' + match[1] : 'Go back';
}

/**
 * Button that requires two taps: first tap arms ("Confirm …"), second tap fires.
 * Every mutation uses this. No timer takes the first tap back. It is taken back by the
 * control shown right after the armed button ("Don’t save" beside "Confirm save";
 * never "Cancel", which in a dialog closes the dialog), by Escape, by a tap or click
 * anywhere else, when the focus moves to anything else, when another button is armed,
 * and when the page is hidden or left (the phone locks, another app or tab comes to
 * the front), so nothing stays armed while the person is away.
 * spoken is optional. { back } names the control that takes the first tap back, for an
 * armed name that is only "Confirm". A button whose name is an aria-label (the words that
 * show do not say what it acts on) passes { name, armedName }, its names before and after
 * the first tap, so a screen reader hears that a second tap is needed, and
 * { status, armedStatus }, a role="status" line that says so aloud. Without spoken.status
 * the announcements go to a polite role="status" line: inside the button's dialog when it
 * is in one, on document.body otherwise.
 */
function confirmButton(label, armedLabel, onFire, spoken) {
  let currentLabel = label;
  let currentArmedLabel = armedLabel;
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'clm-ops-confirm';
  button.textContent = currentLabel;
  const doc = button.ownerDocument || document;
  let armed = false;
  let backBtn = null;
  let usedStatus = null;

  function statusElement() {
    if (spoken && spoken.status) return spoken.status;
    const dialog = modalDialogOf(button);
    return dialog ? dialogConfirmStatus(dialog) : getSharedConfirmStatus(doc);
  }

  function applySpokenName() {
    if (!spoken || !spoken.name) return;
    button.setAttribute('aria-label', armed ? spoken.armedName : spoken.name);
  }

  function announceStatus(message) {
    // The line that said it was armed is the one that says it no longer is.
    const el = usedStatus && usedStatus.isConnected ? usedStatus : statusElement();
    usedStatus = el;
    if (el) el.textContent = message;
  }

  applySpokenName();
  if (spoken && spoken.status) {
    spoken.status.textContent = '';
  } else {
    getSharedConfirmStatus(doc);
  }

  function inPair(node) {
    if (!node || typeof node.nodeType !== 'number') return false;
    return node === button || button.contains(node) || (!!backBtn && (node === backBtn || backBtn.contains(node)));
  }

  function setAwayListeners(on) {
    const method = on ? 'addEventListener' : 'removeEventListener';
    const view = doc.defaultView;
    doc[method]('keydown', onDocumentKeyDown, true);
    doc[method]('click', onDocumentClick, true);
    doc[method]('pointerdown', onDocumentPress, true);
    doc[method]('touchstart', onDocumentPress, true);
    doc[method]('focusin', onDocumentFocusIn, true);
    doc[method]('focusout', onDocumentFocusOut, true);
    doc[method]('visibilitychange', onVisibilityChange);
    if (view) {
      view[method]('pagehide', onAway);
      view[method]('blur', onWindowBlur);
    }
  }

  function removeBackButton() {
    if (backBtn && backBtn.parentNode) {
      backBtn.parentNode.removeChild(backBtn);
    }
    backBtn = null;
  }

  function disarm(options) {
    const opts = options || {};
    const wasArmed = armed;
    armed = false;
    setAwayListeners(false);
    removeBackButton();
    if (activeArmedConfirm && activeArmedConfirm.button === button) {
      activeArmedConfirm = null;
    }
    button.textContent = currentLabel;
    button.classList.remove('clm-ops-confirm-armed');
    applySpokenName();
    if (wasArmed && opts.announce) {
      announceStatus(
        spoken && spoken.disarmedStatus ? spoken.disarmedStatus : currentLabel + ' not confirmed.'
      );
    } else if (wasArmed || (spoken && spoken.status)) {
      announceStatus('');
    }
    if (wasArmed && opts.restoreFocus && button.isConnected && typeof button.focus === 'function') {
      button.focus();
    }
  }

  function onDocumentKeyDown(event) {
    if (!armed || event.key !== 'Escape') return;
    if (!button.isConnected) {
      disarm({ restoreFocus: false, announce: false });
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    disarm({ restoreFocus: true, announce: true });
  }

  function disarmFor(target) {
    const isConfirmTarget = !!(
      target &&
      typeof target.closest === 'function' &&
      target.closest('.clm-ops-confirm')
    );
    disarm({ restoreFocus: false, announce: !isConfirmTarget });
  }

  function onDocumentClick(event) {
    if (!armed || inPair(event.target)) return;
    disarmFor(event.target);
  }

  // iOS Safari sends no click for a tap on plain text or background, so the press itself
  // counts there. A press on a control is left to its click (and to the focus it takes):
  // taking the first tap back redraws the row, and that must not move the control away
  // from under the finger before its own click lands.
  function onDocumentPress(event) {
    if (!armed || inPair(event.target)) return;
    const target = event.target;
    if (pressedControl(target)) return;
    disarmFor(target);
  }

  function onDocumentFocusIn(event) {
    if (!armed || inPair(event.target)) return;
    disarmFor(event.target);
  }

  // Focus that leaves for nothing (no relatedTarget) is followed by a press, a focusin or
  // the window's blur, which decide; it also happens when Safari is clicked on the control
  // that takes the first tap back, and that click must still land.
  function onDocumentFocusOut(event) {
    if (!armed || !inPair(event.target)) return;
    const next = event.relatedTarget;
    if (!next || inPair(next)) return;
    disarmFor(next);
  }

  function onAway() {
    if (armed) disarm({ restoreFocus: false, announce: false });
  }

  function onVisibilityChange() {
    if (doc.visibilityState === 'hidden') onAway();
  }

  function onWindowBlur(event) {
    // Only the window's own blur: another window or app came to the front.
    if (event.target === doc.defaultView) onAway();
  }

  function arm() {
    if (activeArmedConfirm && activeArmedConfirm.button !== button) {
      activeArmedConfirm.disarm({ restoreFocus: false, announce: false });
    }
    armed = true;
    const armedText = typeof currentArmedLabel === 'function' ? currentArmedLabel() : currentArmedLabel;
    button.textContent = armedText;
    button.classList.add('clm-ops-confirm-armed');
    applySpokenName();

    removeBackButton();
    const backText = spoken && spoken.back ? spoken.back : confirmBackLabel(armedText);
    backBtn = doc.createElement('button');
    backBtn.type = 'button';
    backBtn.className = 'clm-ops-confirm-back';
    backBtn.textContent = backText;
    backBtn.addEventListener('click', function (event) {
      event.stopPropagation();
      disarm({ restoreFocus: true, announce: true });
    });
    if (button.parentNode) {
      button.insertAdjacentElement('afterend', backBtn);
    }

    activeArmedConfirm = { button: button, disarm: disarm };
    setAwayListeners(true);

    usedStatus = null;
    if (spoken && spoken.status) {
      announceStatus(spoken.armedStatus);
    } else {
      announceStatus(
        armedText + '. Activate again to confirm, or activate ' + backText + ' or press Escape to go back.'
      );
    }
  }

  button.addEventListener('click', function () {
    if (button.disabled) return;
    if (!armed) {
      arm();
      return;
    }
    disarm({ restoreFocus: false, announce: false });
    onFire(function () {
      disarm({ restoreFocus: false, announce: false });
    });
  });

  button._disarm = function () {
    disarm({ restoreFocus: false, announce: false });
  };
  button._setLabels = function (nextLabel, nextArmedLabel) {
    currentLabel = nextLabel;
    currentArmedLabel = nextArmedLabel;
    if (armed) {
      disarm({ restoreFocus: false, announce: false });
    } else {
      button.textContent = currentLabel;
      applySpokenName();
    }
  };
  return button;
}

function groupLabel(groups, groupId) {
  for (let i = 0; i < groups.length; i += 1) {
    if (groups[i].id === groupId) return groups[i].label;
  }
  return 'Group ' + groupId;
}

function publisherName(entry) {
  if (entry.displayName) return String(entry.displayName);
  const first = entry.firstName ? String(entry.firstName).trim() : '';
  const last = entry.lastName ? String(entry.lastName).trim() : '';
  const full = (first + ' ' + last).trim();
  return full || 'Unnamed publisher';
}

/* ------------------------------------------------------------------ */
/* 1. Field service                                                    */
/* ------------------------------------------------------------------ */

async function renderFieldService(container, ctx, h) {
  const leader = isGroupLeaderView(ctx);
  const shell = sectionShell(
    h,
    leader ? (typeof ctx.title === 'string' && ctx.title ? ctx.title : 'Group reports') : 'Field service',
    leader
      ? 'Your group\'s reports for the shown month. Saved reports are read-only here; ask the secretary to change one. ' +
        'For a publisher who has not reported, you can fill in the report: it is recorded as sent by you. ' +
        'Comments can\'t be added to a report you fill in. Tell the secretary directly.'
      : 'Reports are saved per publisher for the shown month. Clearing every field on a saved report removes it.'
  );
  container.appendChild(shell.wrap);

  if (!fieldServiceAllowed(ctx, SECTION_READ_SCOPE['field-service'], 'canRead')) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'This device may not view field-service reports.'));
    return;
  }
  const canWrite = fieldServiceAllowed(ctx, SCOPE_FIELD_SERVICE_WRITE, 'canWrite');

  // No month until WordPress names one: the first load asks for the latest month whose
  // reports are due (last month, in the site's time zone) and shows the month the answer
  // is for. Until then Previous and Next step from this device's own idea of that month
  // (the shell re-enables every button after a render, so they cannot wait disabled).
  const state = { year: 0, month: 0, groupId: 0, statusFilter: 'all', searchQuery: '' };
  // Whom he reminded, and when: WordPress sends one reminder in 24 hours, and this page can stay open for days.
  const remindedAt = new Map();
  // The Overview's "Reports missing" opens the list on those, until the first list is shown.
  let askedFilter = !leader && ['missing', 'reported'].indexOf(ctx.initialStatusFilter) !== -1 ? ctx.initialStatusFilter : '';
  if (askedFilter) state.statusFilter = askedFilter;
  let loadedData = null;
  // The publisher shell opens a group overseer's card on a report alert's month.
  if (leader && validPeriod(ctx.initialPeriod)) {
    state.year = ctx.initialPeriod.year;
    state.month = ctx.initialPeriod.month;
  }
  // Counts loads, so an answer for a month no longer asked for is never painted (or saved).
  let loads = 0;
  // A group overseer's reports typed but not sent yet (only in memory, never stored), and the
  // cards on screen with the month they show: every reload puts what he typed back on the rows
  // still missing, as Android's carryTypedGroupReports does.
  const typed = leader ? new Map() : null;
  let shown = { editors: [], period: '' };
  // What the administrator typed and has not saved when her own report reloads the month
  // (reloadFor; see editedReports). It is kept until a load paints that month again, so a
  // reload that fails (a network blip) loses none of it: the Refresh after it puts it back.
  // Moving to another month (step) forgets it, as it forgets what is typed on the cards.
  const carried = leader ? null : new Map();

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const prevButton = document.createElement('button');
  prevButton.type = 'button';
  prevButton.textContent = 'Previous';
  const nextButton = document.createElement('button');
  nextButton.type = 'button';
  nextButton.textContent = 'Next';
  const periodLabel = h.text('p', 'clm-ops-period', '');
  toolbar.appendChild(prevButton);
  toolbar.appendChild(periodLabel);
  toolbar.appendChild(nextButton);
  let refreshButton = null;
  if (!hasTopbarRefresh(ctx)) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  shell.body.appendChild(toolbar);

  const share = createReportShare(h, ctx, shell, state);
  shell.body.appendChild(share.node);

  const filtersBar = document.createElement('div');
  filtersBar.className = 'clm-ops-toolbar clm-fs-filters-bar';
  filtersBar.hidden = true;
  let searchInput = null;
  let clearSearchBtn = null;
  if (!leader) {
    const searchBox = document.createElement('div');
    searchBox.className = 'clm-fs-search-box';
    const searchIcon = document.createElement('span');
    searchIcon.className = 'clm-fs-search-icon';
    searchIcon.setAttribute('aria-hidden', 'true');
    if (typeof document.createElementNS === 'function') {
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('width', '18');
      svg.setAttribute('height', '18');
      svg.setAttribute('viewBox', '0 0 24 24');
      svg.setAttribute('fill', 'none');
      svg.setAttribute('stroke', 'currentColor');
      svg.setAttribute('stroke-width', '2');
      svg.setAttribute('stroke-linecap', 'round');
      svg.setAttribute('stroke-linejoin', 'round');
      svg.setAttribute('aria-hidden', 'true');
      svg.setAttribute('focusable', 'false');
      const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
      circle.setAttribute('cx', '11');
      circle.setAttribute('cy', '11');
      circle.setAttribute('r', '8');
      const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', 'm21 21-4.3-4.3');
      svg.appendChild(circle);
      svg.appendChild(path);
      searchIcon.appendChild(svg);
    } else {
      searchIcon.textContent = '🔍';
    }
    searchInput = document.createElement('input');
    searchInput.type = 'search';
    searchInput.className = 'clm-fs-search-input';
    searchInput.placeholder = 'Search publishers';
    searchInput.setAttribute('aria-label', 'Search publishers');
    searchInput.autocomplete = 'off';
    searchInput.dataset.clmFsFilter = 'search';
    clearSearchBtn = document.createElement('button');
    clearSearchBtn.type = 'button';
    clearSearchBtn.className = 'clm-fs-search-clear';
    clearSearchBtn.setAttribute('aria-label', 'Clear search');
    clearSearchBtn.dataset.clmFsClearSearch = '1';
    clearSearchBtn.hidden = true;
    const clearIcon = document.createElement('span');
    clearIcon.setAttribute('aria-hidden', 'true');
    clearIcon.textContent = '×';
    clearSearchBtn.appendChild(clearIcon);
    searchBox.appendChild(searchIcon);
    searchBox.appendChild(searchInput);
    searchBox.appendChild(clearSearchBtn);
    filtersBar.appendChild(searchBox);
  }
  const dynamicFilters = document.createElement('div');
  dynamicFilters.className = 'clm-fs-dynamic-filters';
  filtersBar.appendChild(dynamicFilters);
  shell.body.appendChild(filtersBar);

  const countLine = h.status('p', 'clm-ops-message clm-fs-count', '');
  countLine.hidden = true;
  shell.body.appendChild(countLine);
  const countAnnouncer = createStatusAnnouncer(countLine, STATUS_DEBOUNCE_MS);

  const summaryWrap = document.createElement('div');
  summaryWrap.hidden = true;
  shell.body.appendChild(summaryWrap);

  let bulkRemindBusy = false;
  const bulkRemindBar = document.createElement('div');
  bulkRemindBar.className = 'clm-ops-toolbar clm-ops-bulk-remind-bar';
  bulkRemindBar.hidden = true;
  const bulkRemindBtn = document.createElement('button');
  bulkRemindBtn.type = 'button';
  bulkRemindBtn.className = 'clm-ops-remind-btn clm-ops-bulk-remind-btn';
  bulkRemindBtn.dataset.clmBulkRemind = '1';
  bulkRemindBtn.hidden = true;
  bulkRemindBtn.textContent = 'Remind all missing (0)';
  const copyNoAppBtn = document.createElement('button');
  copyNoAppBtn.type = 'button';
  copyNoAppBtn.className = 'clm-ops-copy-no-app-btn';
  copyNoAppBtn.dataset.clmCopyNoApp = '1';
  copyNoAppBtn.hidden = true;
  copyNoAppBtn.textContent = 'Copy no-app list (0)';
  bulkRemindBar.appendChild(bulkRemindBtn);
  bulkRemindBar.appendChild(copyNoAppBtn);
  shell.body.appendChild(bulkRemindBar);

  const manualCopyPanel = document.createElement('div');
  manualCopyPanel.className = 'clm-ops-manual-copy';
  manualCopyPanel.dataset.clmNoAppFallback = '1';
  manualCopyPanel.hidden = true;
  const manualCopyHeader = document.createElement('div');
  manualCopyHeader.className = 'clm-ops-manual-copy-header';
  manualCopyHeader.appendChild(h.text('strong', '', 'Copy no-app list manually'));
  const manualCopyCloseBtn = document.createElement('button');
  manualCopyCloseBtn.type = 'button';
  manualCopyCloseBtn.className = 'clm-ops-manual-copy-close';
  manualCopyCloseBtn.textContent = 'Close';
  manualCopyCloseBtn.addEventListener('click', function () {
    manualCopyPanel.hidden = true;
    if (!bulkRemindBar.hidden && !copyNoAppBtn.hidden && !copyNoAppBtn.disabled) copyNoAppBtn.focus({ preventScroll: true });
    else focusSectionHeading(shell.wrap, { preventScroll: true });
  });
  manualCopyHeader.appendChild(manualCopyCloseBtn);
  const manualCopyTextarea = document.createElement('textarea');
  manualCopyTextarea.className = 'clm-ops-manual-copy-text';
  manualCopyTextarea.readOnly = true;
  manualCopyTextarea.rows = 6;
  manualCopyTextarea.setAttribute('aria-label', 'No-app publisher reminder list');
  manualCopyPanel.appendChild(manualCopyHeader);
  manualCopyPanel.appendChild(manualCopyTextarea);
  shell.body.appendChild(manualCopyPanel);

  const refreshNotice = document.createElement('div');
  refreshNotice.className = 'clm-ops-refresh-notice';
  refreshNotice.hidden = true;
  refreshNotice.setAttribute('role', 'status');
  refreshNotice.setAttribute('aria-live', 'polite');
  const refreshNoticeText = h.text('p', 'clm-ops-refresh-notice-text', '');
  const refreshNoticeBtn = document.createElement('button');
  refreshNoticeBtn.type = 'button';
  refreshNoticeBtn.className = 'clm-ops-refresh-notice-action';
  refreshNoticeBtn.textContent = 'Refresh list';
  refreshNotice.appendChild(refreshNoticeText);
  refreshNotice.appendChild(refreshNoticeBtn);
  shell.body.appendChild(refreshNotice);

  function showRefreshNotice(message) {
    refreshNoticeText.textContent = message;
    refreshNotice.hidden = false;
  }

  function clearRefreshNotice() {
    refreshNotice.hidden = true;
    refreshNoticeText.textContent = '';
  }

  refreshNoticeBtn.addEventListener('click', function () {
    guardNavigation(function () {
      // Nothing is asked while a save is on its way: keep what was typed meanwhile.
      if (saving) captureAdminEdits();
      load();
    }, true);
  });

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);

  let saving = false;
  let dirtyPromptOpen = false;
  let activeSave = null;
  let inFlight = null;
  let mounted = null;
  const beforeUnload = createBeforeUnloadController(shell.body);
  const stickyBar = createStickySaveBar(shell.body, {
    saveLabel: leader ? 'Send reports' : 'Save reports',
    confirmLabel: leader ? 'Confirm send' : 'Confirm save',
    onSave: function (btn) {
      if (typeof activeSave === 'function') activeSave(btn, { skipReload: false });
    },
    onDiscard: function () {
      discardShown();
    },
  });

  function editorDirty(editor) {
    return editor.enabled && editor.report.canEdit && !editor.sent
      && !reportUnchanged(editor.report, editor.read());
  }

  /**
   * The changes not saved. Cards off the screen count too: hidden by a filter, or not
   * painted while a month loads or after it failed to. allMonths adds what a group
   * overseer typed for other months, which is lost when the section is left.
   */
  function countDirty(allMonths) {
    if (!canWrite) return 0;
    const keys = new Set();
    const onScreen = new Set();
    shown.editors.forEach(function (editor) {
      const key = typedReportKey(shown.period, editor.report);
      onScreen.add(key);
      if (editorDirty(editor)) keys.add(key);
    });
    const prefix = periodKey(state) + '|';
    function add(key) {
      if (!onScreen.has(key) && (allMonths || key.indexOf(prefix) === 0)) keys.add(key);
    }
    if (carried) {
      carried.forEach(function (entry, key) {
        if (!reportUnchanged(entry.report, entry.values)) add(key);
      });
    }
    if (typed) {
      typed.forEach(function (values, key) {
        add(key);
      });
    }
    return keys.size;
  }

  function getDirtyCount() {
    return countDirty(true);
  }

  function syncDirtyState() {
    // The bar is about the cards its Save button would send, so it waits for them.
    const count = loadedData ? countDirty(false) : 0;
    const visible = stickyBar.setState({ count: count, busy: saving });
    list.classList.toggle('clm-ops-list--has-sticky-bar', visible);
    beforeUnload.setDirty(countDirty(true) > 0);
    syncBulkRemindBar();
  }

  function discardShown() {
    shown.editors.forEach(function (editor) {
      if (typeof editor.reset === 'function') editor.reset();
    });
    const prefix = periodKey(state) + '|';
    [carried, typed].forEach(function (kept) {
      if (!kept) return;
      Array.from(kept.keys()).forEach(function (key) {
        if (key.indexOf(prefix) === 0) kept.delete(key);
      });
    });
    shell.clearError();
    syncDirtyState();
    h.showMessage('Unsaved changes discarded.', 'info');
  }

  /** Leaving the section without saving: every month's typing goes with it. */
  function discardAll() {
    discardShown();
    if (carried) carried.clear();
    if (typed) typed.clear();
    syncDirtyState();
  }

  function saveForGuard() {
    if (saving && inFlight) return inFlight;
    if (typeof activeSave !== 'function') return Promise.resolve(false);
    return activeSave(stickyBar.saveButton, { skipReload: true });
  }

  function guardNavigation(action, reloadOnly) {
    if (dirtyPromptOpen) return;
    // Refresh with no cards on screen (the load failed) loses nothing: what was typed
    // is put back once the month loads.
    if (reloadOnly && !loadedData) {
      action();
      return;
    }
    // A group overseer's typing is kept across months and Refresh, so nothing to ask; and
    // his Save is a send, which a month button must never offer. While a save is on its way
    // the month buttons stay usable.
    const count = leader || saving ? 0 : getDirtyCount();
    if (count === 0) {
      action();
      return;
    }
    dirtyPromptOpen = true;
    confirmUnsavedChangesModal(h, {
      count: count,
      save: activeSave ? saveForGuard : null,
      discard: discardAll,
      onSettle: function () {
        dirtyPromptOpen = false;
      },
    }).then(function (outcome) {
      dirtyPromptOpen = false;
      if (outcome === 'save' || outcome === 'discard') {
        action();
      }
    });
  }

  function captureAdminEdits() {
    if (!carried) return;
    shown.editors.forEach(function (editor) {
      if (!editor.enabled) return;
      const key = typedReportKey(shown.period, editor.report);
      const values = editor.read();
      if (reportUnchanged(editor.report, values)) carried.delete(key);
      else carried.set(key, { report: editor.report, values: values });
    });
  }

  function syncClearSearchButton() {
    if (!clearSearchBtn || !searchInput) return;
    clearSearchBtn.hidden = searchInput.value === '';
  }

  function clearSearch(focusInput) {
    state.searchQuery = '';
    if (searchInput) searchInput.value = '';
    syncClearSearchButton();
    drawFiltered(true, { skipFiltersRebuild: true });
    if (focusInput && searchInput && typeof searchInput.focus === 'function') {
      searchInput.focus({ preventScroll: true });
    }
  }

  function resetAllFilters(focusInput) {
    state.searchQuery = '';
    state.groupId = 0;
    state.statusFilter = 'all';
    if (searchInput) searchInput.value = '';
    syncClearSearchButton();
    drawFiltered(true);
    if (focusInput && searchInput && typeof searchInput.focus === 'function') {
      searchInput.focus({ preventScroll: true });
    }
  }

  if (searchInput) {
    searchInput.addEventListener('input', function () {
      state.searchQuery = searchInput.value;
      syncClearSearchButton();
      drawFiltered(true, { debounceCount: true, skipFiltersRebuild: true });
    });
  }
  if (clearSearchBtn) {
    clearSearchBtn.addEventListener('click', function () {
      clearSearch(true);
    });
  }

  function renderAdminFiltersAndSummary() {
    const active = typeof document !== 'undefined' ? document.activeElement : null;
    let focusedFilter = null;
    if (active && typeof dynamicFilters.contains === 'function' && dynamicFilters.contains(active)) {
      if (active.dataset && active.dataset.clmFsFilter === 'group') {
        focusedFilter = { kind: 'group' };
      } else if (active.dataset && active.dataset.clmFsStatus) {
        focusedFilter = { kind: 'status', id: active.dataset.clmFsStatus };
      }
    }
    dynamicFilters.replaceChildren();
    summaryWrap.replaceChildren();
    if (leader || !loadedData) {
      filtersBar.hidden = true;
      countLine.hidden = true;
      countAnnouncer.cancel();
      summaryWrap.hidden = true;
      return;
    }
    const groups = Array.isArray(loadedData.groups) ? loadedData.groups : [];
    const allReports = Array.isArray(loadedData.reports) ? loadedData.reports.map(normalizeReport) : [];
    if (allReports.length === 0) {
      filtersBar.hidden = true;
      countLine.hidden = true;
      countAnnouncer.cancel();
      summaryWrap.hidden = true;
      return;
    }
    if (state.groupId > 0 && !groups.some(function (g) { return Number(g.id) === state.groupId; })) {
      state.groupId = 0;
    }
    const inGroup = state.groupId > 0
      ? allReports.filter(function (r) { return r.groupId === state.groupId; })
      : allReports;

    if (groups.length > 1) {
      const groupSelect = document.createElement('select');
      groupSelect.dataset.clmFsFilter = 'group';
      groupSelect.setAttribute('aria-label', 'Filter field-service reports by group');
      const allOpt = document.createElement('option');
      allOpt.value = '0';
      allOpt.textContent = 'All groups (' + groups.length + ')';
      groupSelect.appendChild(allOpt);
      groups.forEach(function (g) {
        const opt = document.createElement('option');
        opt.value = String(g.id);
        opt.textContent = g.label ? String(g.label) : 'Group ' + g.id;
        groupSelect.appendChild(opt);
      });
      groupSelect.value = String(state.groupId);
      groupSelect.addEventListener('change', function () {
        state.groupId = Number(groupSelect.value) || 0;
        drawFiltered(true);
      });
      dynamicFilters.appendChild(groupSelect);
    }

    const missingCount = inGroup.filter(function (r) { return r.id === null && r.participantActive; }).length;
    const reportedCount = inGroup.filter(function (r) { return r.id !== null; }).length;
    const statusBar = document.createElement('div');
    statusBar.className = 'clm-ops-segmented clm-ops-segmented--secondary clm-ops-segmented--fit';
    statusBar.setAttribute('role', 'group');
    statusBar.setAttribute('aria-label', 'Field-service report status filter');
    [
      { id: 'all', label: 'All (' + inGroup.length + ')' },
      { id: 'missing', label: 'Missing (' + missingCount + ')' },
      { id: 'reported', label: 'Reported (' + reportedCount + ')' },
    ].forEach(function (choice) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.dataset.clmFsStatus = choice.id;
      btn.textContent = choice.label;
      btn.setAttribute('aria-pressed', state.statusFilter === choice.id ? 'true' : 'false');
      btn.addEventListener('click', function () {
        if (state.statusFilter === choice.id) return;
        state.statusFilter = choice.id;
        drawFiltered(true);
      });
      statusBar.appendChild(btn);
    });
    dynamicFilters.appendChild(statusBar);
    if (searchInput && searchInput.value !== state.searchQuery) {
      searchInput.value = state.searchQuery;
    }
    syncClearSearchButton();
    filtersBar.hidden = false;
    if (focusedFilter) {
      let target = null;
      if (focusedFilter.kind === 'group') {
        target = dynamicFilters.querySelector('[data-clm-fs-filter="group"]')
          || dynamicFilters.querySelector('button');
      } else if (focusedFilter.kind === 'status') {
        target = dynamicFilters.querySelector('[data-clm-fs-status="' + focusedFilter.id + '"]')
          || dynamicFilters.querySelector('button');
      }
      if (target && typeof target.focus === 'function') {
        target.focus({ preventScroll: true });
      }
    }

    const totals = summarizeFieldServiceReports(inGroup);
    const groupTitle = state.groupId > 0 ? groupLabel(groups, state.groupId) : 'All groups';
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    card.appendChild(h.text('h3', 'clm-ops-card-title', 'Monthly summary (S-1) — ' + groupTitle));
    const inactiveNote = totals.inactiveReportedCount > 0
      ? ', ' + totals.inactiveReportedCount + ' inactive reported'
      : '';
    const notSharedNote = totals.notSharedCount > 0
      ? ', ' + totals.notSharedCount + ' did not share'
      : '';
    card.appendChild(h.text(
      'p',
      'clm-ops-card-sub',
      'Active publishers reported: ' + totals.reportedCount + ' of ' + totals.activeTotal +
        ' (' + totals.missingCount + ' missing' + inactiveNote + notSharedNote + ')'
    ));
    card.appendChild(h.text(
      'p',
      'clm-ops-card-sub',
      'Regular / special pioneers: ' + totals.regularPioneers.count + ' · ' +
        totals.regularPioneers.hours + ' hrs · ' + totals.regularPioneers.studies + ' studies'
    ));
    card.appendChild(h.text(
      'p',
      'clm-ops-card-sub',
      'Auxiliary pioneers: ' + totals.auxiliaryPioneers.count + ' · ' +
        totals.auxiliaryPioneers.hours + ' hrs · ' + totals.auxiliaryPioneers.studies + ' studies'
    ));
    card.appendChild(h.text(
      'p',
      'clm-ops-card-sub',
      'Publishers: ' + totals.publishers.count + ' · ' + totals.publishers.studies + ' studies'
    ));
    card.appendChild(h.text(
      'p',
      'clm-ops-card-sub',
      'Total hours: ' + totals.totalHours + ' · Total Bible studies: ' + totals.totalStudies
    ));
    if (totals.totalCredit > 0) {
      card.appendChild(h.text(
        'p',
        'clm-ops-card-sub',
        'Credit hours, not in the hours above: ' + totals.totalCredit
      ));
    }
    // WordPress's own sentence about the congregation's S-1: the late reports it also counts,
    // or that it was sent. An older plugin sends none; it says nothing about one group.
    const branchNote = loadedData.branchReport ? loadedData.branchReport.note : null;
    if (state.groupId === 0 && typeof branchNote === 'string' && branchNote !== '') {
      card.appendChild(h.text('p', 'clm-ops-card-sub', branchNote));
    }
    summaryWrap.appendChild(card);
    summaryWrap.hidden = false;
  }

  function drawFiltered(preserveHiddenCarried, options) {
    if (!loadedData) return;
    const opts = options || {};
    if (!opts.skipFiltersRebuild) {
      renderAdminFiltersAndSummary();
    }
    const period = periodKey(state);
    if (!mounted || mounted.period !== period) {
      const painted = paintReports(
        list,
        loadedData,
        state,
        canWrite,
        ctx,
        h,
        shell,
        load,
        typed,
        period,
        carried,
        {
          onDirtyChange: syncDirtyState,
          onSavingChange: function (isSaving, request) {
            saving = isSaving;
            inFlight = isSaving ? request : null;
            syncDirtyState();
          },
          shownPeriodKey: function () {
            return periodKey(state);
          },
          remindedAt: remindedAt,
          // The sent cards say what was saved once they are loaded again.
          onKeepTyped: function (sentIds) {
            shown.editors.forEach(function (editor) {
              if (!editor.enabled || sentIds.indexOf(editor.report.participantId) !== -1) return;
              const key = typedReportKey(shown.period, editor.report);
              const values = editor.read();
              if (reportUnchanged(editor.report, values)) carried.delete(key);
              else carried.set(key, { report: editor.report, values: values });
            });
          },
          onReportChanged: loadChangedReports,
          hasDirty: function () {
            return countDirty(false) > 0;
          },
          onStatusUpdate: function (participantId, nextStatus) {
            if (!loadedData || !Array.isArray(loadedData.reports)) return;
            loadedData.reports.forEach(function (raw) {
              if (raw && String(raw.participantId) === String(participantId)) {
                if (nextStatus) raw.remindStatus = nextStatus;
                else delete raw.remindStatus;
                if (nextStatus === 'ready') raw.canRemind = true;
                else delete raw.canRemind;
              }
            });
            syncBulkRemindBar();
          },
          onRemindStatusApplied: function () {
            syncBulkRemindBar();
          },
          onAlreadyReported: function (targetReport) {
            if (countDirty(false) === 0 && !saving) {
              load();
            } else {
              showRefreshNotice(targetReport.displayName + "'s report is already in. Your unsaved edits on other rows are kept.");
            }
          },
          onClearSearch: function () {
            clearSearch(true);
          },
          onResetFilters: function () {
            resetAllFilters(true);
          },
        }
      );
      mounted = {
        period: period,
        editors: painted.editors,
        save: painted.save,
        updateFilterView: painted.updateFilterView,
      };
      shown = {
        editors: painted.editors,
        period: period,
      };
      activeSave = painted.save;
      if (carried) keepEdited(carried, period, shown.editors, preserveHiddenCarried === true);
    }

    const query = !leader ? String(state.searchQuery || '').trim().toLowerCase() : '';
    const groups = Array.isArray(loadedData.groups) ? loadedData.groups : [];
    const showGroupBadges = !leader && groups.length > 1 && state.groupId === 0;
    let inGroupCount = 0;
    let visibleCount = 0;
    mounted.editors.forEach(function (editor) {
      const report = editor.report;
      const inGroup = leader || state.groupId === 0 || report.groupId === state.groupId;
      if (inGroup) inGroupCount += 1;
      let visible = inGroup;
      if (visible && !leader) {
        if (state.statusFilter === 'missing' && !(report.id === null && report.participantActive)) visible = false;
        else if (state.statusFilter === 'reported' && report.id === null) visible = false;
        else if (query && editor.displayNameLower.indexOf(query) === -1) visible = false;
      }
      const shouldHide = !visible;
      if (editor.node.hidden !== shouldHide) editor.node.hidden = shouldHide;
      if (editor.groupBadge && editor.groupBadge.hidden !== !showGroupBadges) {
        editor.groupBadge.hidden = !showGroupBadges;
      }
      if (visible) visibleCount += 1;
    });

    if (!leader && mounted.editors.length > 0) {
      const countText = 'Showing ' + visibleCount + ' of ' + inGroupCount + ' ' + (inGroupCount === 1 ? 'publisher' : 'publishers');
      countLine.hidden = false;
      if (opts.debounceCount) countAnnouncer.schedule(countText);
      else countAnnouncer.write(countText);
    } else {
      countLine.hidden = true;
      countAnnouncer.cancel();
    }
    mounted.updateFilterView(visibleCount, state);
    syncDirtyState();
  }

  function editorEffectiveRemindStatus(editor) {
    if (!editor || typeof editor.getRemindStatus !== 'function') return null;
    const status = editor.getRemindStatus();
    if (status === 'ready') {
      const remindKey = String(state.year) + '-' + String(state.month) + ':' + editor.report.participantId;
      if (remindedToday(remindedAt.get(remindKey), Date.now())) return 'reminded';
    }
    return status;
  }

  /** Whom the two buttons are for; not who has a report typed here or just sent: it was handed in. */
  function visibleBulkRemindEditors() {
    if (!canWrite || !mounted || !Array.isArray(mounted.editors)) return { ready: [], noApp: [] };
    const ready = [];
    const noApp = [];
    mounted.editors.forEach(function (editor) {
      if (editor.node.hidden || editor.sent || editorDirty(editor)) return;
      const status = editorEffectiveRemindStatus(editor);
      if (status === 'ready') ready.push(editor);
      else if (status === 'no_app') noApp.push(editor);
    });
    return { ready: ready, noApp: noApp };
  }

  function syncBulkRemindBar() {
    const groups = visibleBulkRemindEditors();
    const readyCount = groups.ready.length;
    const noAppCount = groups.noApp.length;
    bulkRemindBtn.hidden = readyCount === 0;
    bulkRemindBtn.textContent = bulkRemindBusy ? 'Sending…' : 'Remind all missing (' + readyCount + ')';
    bulkRemindBtn.disabled = bulkRemindBusy;
    copyNoAppBtn.hidden = noAppCount === 0;
    copyNoAppBtn.textContent = 'Copy no-app list (' + noAppCount + ')';
    copyNoAppBtn.disabled = bulkRemindBusy;
    bulkRemindBar.hidden = readyCount === 0 && noAppCount === 0;
  }

  function updateRawRemindStatus(participantId, nextStatus) {
    if (!loadedData || !Array.isArray(loadedData.reports)) return;
    loadedData.reports.forEach(function (raw) {
      if (raw && String(raw.participantId) === String(participantId)) {
        if (nextStatus) raw.remindStatus = nextStatus;
        else delete raw.remindStatus;
        if (nextStatus === 'ready') raw.canRemind = true;
        else delete raw.canRemind;
      }
    });
  }

  async function runBulkRemind() {
    if (bulkRemindBusy) return;
    if (!fieldServiceAllowed(ctx, SCOPE_FIELD_SERVICE_WRITE, 'canWrite')) {
      shell.showError(new Error('This device is no longer allowed to send field-service reminders.'));
      return;
    }
    const targets = visibleBulkRemindEditors().ready;
    if (targets.length === 0) {
      syncBulkRemindBar();
      return;
    }
    bulkRemindBusy = true;
    targets.forEach(function (editor) {
      if (typeof editor.setRemindBusy === 'function') editor.setRemindBusy(true);
    });
    syncBulkRemindBar();
    const targetMonth = state.month;
    const targetYear = state.year;
    const targetKey = periodKey(state);
    const targetText = periodText(targetYear, targetMonth);
    // Another month may be picked while the reminders are on their way, or this one loaded again.
    function targetShown() {
      return shell.wrap.isConnected && periodKey(state) === targetKey;
    }
    function applyStatus(pid, status) {
      if (!mounted || mounted.period !== targetKey) return;
      updateRawRemindStatus(pid, status === 'reminded' || status === 'no_app' ? status : null);
      mounted.editors.forEach(function (editor) {
        if (String(editor.report.participantId) === pid && typeof editor.applyRemindStatus === 'function') {
          editor.applyRemindStatus(status, false);
        }
      });
    }
    let totalSent = 0;
    let totalRateLimited = 0;
    let totalAlreadyReported = 0;
    let totalNoApp = 0;
    function summary() {
      return formatBulkRemindSummary({
        sent: totalSent,
        rateLimited: totalRateLimited,
        alreadyReported: totalAlreadyReported,
        noApp: totalNoApp,
      });
    }
    // Loads the month again for the reports that came in meanwhile, unless something is typed.
    function showReportedOnes() {
      if (countDirty(false) === 0 && !saving) {
        load();
        return;
      }
      const reportedLabel = totalAlreadyReported === 1
        ? "1 publisher's report is already in."
        : totalAlreadyReported + " publishers' reports are already in.";
      showRefreshNotice(reportedLabel + ' Your unsaved edits on other rows are kept.');
    }
    try {
      const chunks = chunkRemindIds(targets.map(function (editor) { return editor.report.participantId; }));
      for (let i = 0; i < chunks.length; i += 1) {
        const chunk = chunks[i];
        const result = await ctx.request('POST', '/field-service/remind', {
          body: {
            month: targetMonth,
            year: targetYear,
            participantIds: chunk,
          },
        });
        const results = result && Array.isArray(result.results) ? result.results : [];
        if (results.length > 0) {
          results.forEach(function (entry) {
            const pid = entry && entry.participantId ? String(entry.participantId) : '';
            const status = entry && entry.status ? String(entry.status) : '';
            const remindKey = String(targetYear) + '-' + String(targetMonth) + ':' + pid;
            if (status === 'sent') {
              totalSent += 1;
              remindedAt.set(remindKey, Date.now());
              applyStatus(pid, 'reminded');
            } else if (status === 'rate_limited') {
              totalRateLimited += 1;
              remindedAt.set(remindKey, Date.now());
              applyStatus(pid, 'reminded');
            } else if (status === 'already_reported') {
              totalAlreadyReported += 1;
              applyStatus(pid, 'already_reported');
            } else if (status === 'no_app') {
              totalNoApp += 1;
              applyStatus(pid, 'no_app');
            } else if (status === 'self' || status === 'inactive') {
              applyStatus(pid, status);
            }
          });
        } else {
          const sent = Number(result && result.sent) || 0;
          const rateLimited = Number(result && result.rateLimited) || 0;
          totalSent += sent;
          totalRateLimited += rateLimited;
          if (sent > 0 || rateLimited > 0) {
            chunk.forEach(function (pid) {
              const remindKey = String(targetYear) + '-' + String(targetMonth) + ':' + pid;
              remindedAt.set(remindKey, Date.now());
              applyStatus(String(pid), 'reminded');
            });
          }
        }
      }
      const kind = totalSent > 0 ? 'success' : 'info';
      if (!targetShown()) {
        h.showMessage(targetText + ': ' + summary(), kind);
      } else {
        h.showMessage(summary(), kind);
        if (totalAlreadyReported > 0) showReportedOnes();
      }
    } catch (err) {
      // What an earlier part of a long list did, if there was one.
      const earlier = totalSent + totalRateLimited + totalAlreadyReported + totalNoApp > 0 ? summary() : '';
      const failure = remindFailure(err, earlier);
      if (!targetShown()) {
        h.showMessage(targetText + ': ' + failure.message, 'error');
      } else if (remindListChanged(err)) {
        // The same publishers would be refused again: the list shows who is there now.
        captureAdminEdits();
        await load();
        if (loadedData && targetShown()) {
          shell.showError(new Error((earlier
            ? earlier + ' The list has changed, so the others were not reminded.'
            : 'The list has changed, so no reminder was sent.') + ' Check it and try again.'));
        }
      } else {
        if (totalAlreadyReported > 0) showReportedOnes();
        shell.showError(failure);
      }
    } finally {
      bulkRemindBusy = false;
      targets.forEach(function (editor) {
        if (typeof editor.setRemindBusy === 'function') editor.setRemindBusy(false);
      });
      syncBulkRemindBar();
      keepBulkRemindFocus();
    }
  }

  /** The button that was tapped is gone or was switched off for a while: the focus stays near it. */
  function keepBulkRemindFocus() {
    const active = document.activeElement;
    if (!shell.wrap.isConnected || (active && active !== document.body && active !== bulkRemindBtn)) return;
    const next = [bulkRemindBtn, copyNoAppBtn].find(function (button) {
      return !bulkRemindBar.hidden && !button.hidden && !button.disabled;
    });
    if (next) next.focus({ preventScroll: true });
    else focusSectionHeading(shell.wrap, { preventScroll: true });
  }

  bulkRemindBtn.addEventListener('click', function () {
    if (bulkRemindBusy) return;
    if (!fieldServiceAllowed(ctx, SCOPE_FIELD_SERVICE_WRITE, 'canWrite')) {
      shell.showError(new Error('This device is no longer allowed to send field-service reminders.'));
      return;
    }
    const targets = visibleBulkRemindEditors().ready;
    if (targets.length === 0) return;
    const count = targets.length;
    const box = openOpsModalShell(h, 'Remind all missing?');
    box.dialog.appendChild(h.text(
      'p',
      'clm-ops-message',
      'Send a field-service report reminder to ' + count + ' ' + (count === 1 ? 'publisher' : 'publishers') + ' for ' + periodText(state.year, state.month) + '?'
    ));
    const confirmBtn = document.createElement('button');
    confirmBtn.type = 'button';
    confirmBtn.dataset.clmBulkRemindConfirm = '1';
    confirmBtn.textContent = 'Send reminders';
    const cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.textContent = 'Cancel';
    box.dialog.appendChild(confirmBtn);
    box.dialog.appendChild(cancelBtn);
    const closeModal = mountOverlayModal(box.overlay, cancelBtn, function () { return true; });
    cancelBtn.addEventListener('click', function () { closeModal(); });
    confirmBtn.addEventListener('click', function () {
      closeModal();
      runBulkRemind();
    });
  });

  copyNoAppBtn.addEventListener('click', async function () {
    if (bulkRemindBusy) return;
    const targets = visibleBulkRemindEditors().noApp;
    if (targets.length === 0) return;
    const names = targets.map(function (editor) { return editor.report.displayName; });
    const copyText = formatNoAppReminderList(names, state.year, state.month);
    if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      try {
        await navigator.clipboard.writeText(copyText);
        manualCopyPanel.hidden = true;
        h.showMessage('Copied no-app list (' + names.length + ').', 'success');
        return;
      } catch {
        // Fall through to manual copy fallback.
      }
    }
    manualCopyTextarea.value = copyText;
    manualCopyPanel.hidden = false;
    if (typeof manualCopyTextarea.focus === 'function') manualCopyTextarea.focus();
    if (typeof manualCopyTextarea.select === 'function') manualCopyTextarea.select();
    h.showMessage('Automatic copying is unavailable. Copy the list manually.', 'info');
  });

  function paintPeriod() {
    periodLabel.textContent = '';
    periodLabel.appendChild(document.createTextNode(state.month ? periodText(state.year, state.month) : LATEST_DUE_MONTH_LABEL));
  }

  /**
   * Load and paint the shown month. What the administrator's reload carried (see reloadFor)
   * goes back on the same rows once that month is painted.
   */
  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previous = preserve && loadedData !== null ? {
      loadedData: loadedData,
      shown: shown,
      mounted: mounted,
      filtersHidden: filtersBar.hidden,
      countHidden: countLine.hidden,
      summaryHidden: summaryWrap.hidden,
      listNodes: Array.prototype.slice.call(list.childNodes),
      activeSave: activeSave,
    } : null;
    const current = ++loads;
    clearRefreshNotice();
    if (typed) rememberTyped(typed, shown);
    shown = { editors: [], period: '' };
    mounted = null;
    activeSave = null;
    loadedData = null;
    syncDirtyState();
    filtersBar.hidden = true;
    countLine.hidden = true;
    countAnnouncer.cancel();
    summaryWrap.hidden = true;
    bulkRemindBar.hidden = true;
    manualCopyPanel.hidden = true;
    shell.clearError();
    if (typeof document !== 'undefined' && list.contains(document.activeElement)) {
      focusSectionHeading(shell.wrap);
    }
    list.innerHTML = '';
    list.appendChild(loadingRow(h, 'Loading field-service reports…'));
    // A PDF prepared for another month must not be shared as this month's.
    share.reset();
    paintPeriod();
    let data;
    try {
      data = await ctx.request('GET', '/field-service', fieldServiceQuery(state));
    } catch (err) {
      if (current !== loads) return;
      if (state.month === 0 && needsMonth(err)) {
        // A plugin before 0.1.186 (a page left open across a rollback) needs a month:
        // open on this device's month, as earlier versions did.
        const today = new Date();
        state.year = today.getFullYear();
        state.month = today.getMonth() + 1;
        return load(reloadOptions);
      }
      if (previous && isOpsNetworkFailure(err)) {
        loadedData = previous.loadedData;
        shown = previous.shown;
        mounted = previous.mounted;
        filtersBar.hidden = previous.filtersHidden;
        countLine.hidden = previous.countHidden;
        summaryWrap.hidden = previous.summaryHidden;
        list.replaceChildren.apply(list, previous.listNodes);
        shell.clearError();
        // The cards are back with what was typed on them: they alone hold it, so a value
        // taken back now is not brought back by a later reload.
        if (carried) {
          shown.editors.forEach(function (editor) {
            carried.delete(typedReportKey(shown.period, editor.report));
          });
        }
        // Their Save button, the bar and the reminder buttons work on these cards again.
        activeSave = previous.activeSave;
        syncDirtyState();
        return;
      }
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Reports unavailable.', err, function () {
        return load();
      });
      return;
    }
    if (current !== loads) return;
    if (state.month === 0) {
      const answered = answeredPeriod(data);
      if (!answered) {
        list.innerHTML = '';
        shell.showError(new Error('WordPress did not say which month these reports are for. Refresh to try again.'));
        return;
      }
      state.year = answered.year;
      state.month = answered.month;
      paintPeriod();
    }
    loadedData = data;
    share.setGroups(data && data.groups);
    // What was typed on a card a filter hides stays kept (the bar still counts it and Save
    // still sends it), unless WordPress has that report differently now.
    if (carried) forgetChangedSince(carried, periodKey(state), data);
    drawFiltered(true);
    if (askedFilter) {
      // Under My report and the PDF card, the list is further down than the page shows.
      openAt(filtersBar.querySelector('[data-clm-fs-status="' + askedFilter + '"]'), filtersBar);
      askedFilter = '';
    }
    return state.month ? periodText(state.year, state.month) + ' updated.' : null;
  }

  /**
   * A save was refused because a report had been sent or changed meanwhile: the month is loaded
   * again. Those reports show what WordPress has now; what was typed for the others stays.
   */
  async function loadChangedReports(monthText) {
    captureAdminEdits();
    const prefix = periodKey(state) + '|';
    const typedOver = Array.from(carried.entries()).filter(function (entry) { return entry[0].indexOf(prefix) === 0; });
    await load();
    if (!loadedData || prefix !== periodKey(state) + '|') return;
    const now = new Map();
    (Array.isArray(loadedData.reports) ? loadedData.reports : []).forEach(function (raw) {
      const report = normalizeReport(raw);
      now.set(typedReportKey(periodKey(state), report), report);
    });
    const changed = typedOver.filter(function (entry) {
      const current = now.get(entry[0]);
      return !current || !sameSavedReport(entry[1].report, current);
    }).map(function (entry) { return entry[1].report.displayName; });
    shell.showError(new Error(
      'Nothing was saved. Meanwhile a report for ' + monthText + ' was sent or changed' +
        (changed.length > 0 ? ' for ' + changed.join(', ') : '') + ', and it is shown now.' +
        (typedOver.length > changed.length ? ' What you typed for the others is kept: check it, then save again.' : '')
    ));
  }

  /** Whether the shown month holds reports he typed and has not sent. */
  function holdsTypedReports() {
    if (!typed || !state.month) return false;
    rememberTyped(typed, shown);
    const prefix = periodKey(state) + '|';
    let found = false;
    typed.forEach(function (values, key) {
      if (key.indexOf(prefix) === 0) found = true;
    });
    return found;
  }

  /**
   * The shell's reload: the month again, or the given one (a report alert's), unless he has
   * typed reports for the shown month that are not sent yet; then that month stays, with them.
   * On the administrator's list it is the shown month again, and what was typed and not saved
   * stays on its row (the administrator shell calls it when her own report is sent from My
   * report, as that report is in this list too), even when this load of it fails.
   */
  function reloadFor(periodOrOptions) {
    const reloadOptions = periodOrOptions && typeof periodOrOptions === 'object' && periodOrOptions.preserveOnNetworkError === true
      ? periodOrOptions
      : null;
    const period = reloadOptions ? null : periodOrOptions;
    if (!leader) {
      // Added to what an earlier reload carried: one still on its way, or one that failed,
      // left no cards to read it from again.
      editedReports(shown).forEach(function (entry, key) {
        carried.set(key, entry);
      });
      return load(reloadOptions);
    }
    if (validPeriod(period) && !holdsTypedReports()) {
      state.year = period.year;
      state.month = period.month;
    }
    return load(reloadOptions);
  }

  function step(delta) {
    if (!state.month) {
      // WordPress has not named a month yet (or could not): step from this device's estimate.
      const estimate = estimatedLatestDuePeriod(new Date());
      state.year = estimate.year;
      state.month = estimate.month;
    }
    stepPeriod(state, delta);
    state.searchQuery = '';
    if (searchInput) searchInput.value = '';
    syncClearSearchButton();
    // Another month forgets what was typed, as Android does: what a failed reload carried too.
    if (carried) carried.clear();
    load();
  }

  prevButton.addEventListener('click', function () {
    guardNavigation(function () {
      step(-1);
    });
  });
  nextButton.addEventListener('click', function () {
    guardNavigation(function () {
      step(1);
    });
  });
  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      guardNavigation(function () {
        if (saving) captureAdminEdits();
        load();
      }, true);
    });
  }

  // The shell reloads the month when something outside the section changed it: a report
  // alert was opened (its month), or a report was sent from My report above.
  if (typeof ctx.registerReload === 'function') ctx.registerReload(reloadFor);
  if (typeof ctx.registerDirtyGuard === 'function') {
    ctx.registerDirtyGuard({
      getDirtyCount: getDirtyCount,
      isSaving: function () {
        return saving;
      },
      // Sending is final for a group overseer: the leaving question does not offer it.
      save: leader ? null : saveForGuard,
      canSave: function () {
        return activeSave !== null;
      },
      discard: discardAll,
      // The shell's reload of the month (reloadFor) puts what was typed back on its rows.
      reloadKeepsChanges: function () {
        return true;
      },
      sync: syncDirtyState,
      cleanup: beforeUnload.cleanup,
    });
  }

  await load();
}

/**
 * This device's estimate of the latest month whose reports are due: the month before the
 * one it is now. Used only to step with Previous and Next before WordPress names the month.
 */
export function estimatedLatestDuePeriod(date) {
  const month = date.getMonth(); // 0-based, so it is already the 1-based number of the month before.
  return month === 0 ? { year: date.getFullYear() - 1, month: 12 } : { year: date.getFullYear(), month: month };
}

/** A refusal from a plugin before 0.1.186, which needs a month to answer GET /field-service. */
function needsMonth(err) {
  return !!err && err.status === 400 && err.code === 'clm_invalid_request';
}

/**
 * Options for GET /field-service: the shown month, or none before a month is shown, which
 * asks WordPress for the latest month whose reports are due. Always includeInactive=1: this
 * page labels inactive publishers, and WordPress (plugin 0.1.223) sends the ones who have not
 * reported only to a client that asks, as apps before 0.61.0 show no label.
 */
export function fieldServiceQuery(state) {
  if (!state || !state.month) return { query: { includeInactive: '1' } };
  return { query: { month: String(state.month), year: String(state.year), includeInactive: '1' } };
}

/** The month a GET /field-service answer is for, or null when it names no valid month. */
export function answeredPeriod(data) {
  if (!isRecord(data) || !isWhole(data.month, 1, 12) || !isWhole(data.year, MIN_YEAR, MAX_YEAR)) return null;
  return { year: data.year, month: data.month };
}

/** Query for GET /field-service/report: the shown month, and one group or (omitted) every group. */
export function reportPdfQuery(year, month, groupId) {
  const query = { month: String(month), year: String(year) };
  if (groupId !== '' && groupId !== null && groupId !== undefined) query.groupId = String(groupId);
  return query;
}

/**
 * Hand a PDF to the system share sheet, or download it where sharing files is unavailable.
 *
 * Resolves 'shared', 'cancelled' (the person closed the sheet), 'needs-tap' (the browser
 * wants a fresh tap before it will open the sheet: the download took a moment), or
 * 'downloaded'. Nothing is stored: the file lives in memory and the blob link is revoked.
 *
 * @param {File} file The PDF.
 * @param {{navigator?: object, document?: Document, URL?: object}} [env] Browser pieces, injectable for tests.
 * @param {boolean} [allowRetryPrompt] When true, a refused share reports 'needs-tap' instead of downloading.
 */
export async function deliverPdf(file, env, allowRetryPrompt) {
  const nav = (env && env.navigator) || (typeof navigator !== 'undefined' ? navigator : null);
  if (nav && typeof nav.share === 'function' && typeof nav.canShare === 'function' && nav.canShare({ files: [file] })) {
    try {
      await nav.share({ files: [file], title: file.name });
      return 'shared';
    } catch (err) {
      if (err && err.name === 'AbortError') return 'cancelled';
      if (err && err.name === 'NotAllowedError' && allowRetryPrompt) return 'needs-tap';
      // Any other refusal: the file is still ours to hand over by download.
    }
  }
  downloadFile(file, env);
  return 'downloaded';
}

function downloadFile(file, env) {
  const doc = (env && env.document) || document;
  const urls = (env && env.URL) || URL;
  const url = urls.createObjectURL(file);
  const link = doc.createElement('a');
  link.href = url;
  link.download = file.name;
  link.rel = 'noopener';
  link.hidden = true;
  doc.body.appendChild(link);
  link.click();
  link.remove();
  // Give the browser a moment to start the download before the link goes away.
  setTimeout(function () {
    urls.revokeObjectURL(url);
  }, 30000);
}

function resolveDeliverPdf(ctx) {
  if (ctx && ctx.helpers && typeof ctx.helpers.deliverPdf === 'function') {
    return ctx.helpers.deliverPdf;
  }
  return deliverPdf;
}

async function fallbackRunWithBusyButtonFocus(button, task) {
  if (!button || button.disabled) return undefined;
  const doc = button.ownerDocument || (typeof document !== 'undefined' ? document : null);
  const hadFocus = Boolean(doc && doc.activeElement === button);
  button.disabled = true;
  try {
    return await task();
  } finally {
    button.disabled = false;
    if (hadFocus) {
      const active = doc ? doc.activeElement : null;
      const focusLost = !active
        || active === doc.body
        || active === doc.documentElement
        || ('isConnected' in active && !active.isConnected);
      const connected = !('isConnected' in button) || Boolean(button.isConnected);
      let available = !button.disabled && !button.hidden
        && !(typeof button.closest === 'function' && button.closest('[hidden],[inert],[aria-hidden="true"]'));
      if (available) {
        const view = doc && doc.defaultView ? doc.defaultView : (typeof window !== 'undefined' ? window : null);
        if (view && typeof view.getComputedStyle === 'function') {
          let current = button;
          while (current) {
            try {
              const style = view.getComputedStyle(current);
              if (style && (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse')) {
                available = false;
                break;
              }
            } catch {
              break;
            }
            current = current.parentElement || null;
          }
        }
      }
      if (focusLost && connected && available && typeof button.focus === 'function') {
        try { button.focus({ preventScroll: true }); } catch { button.focus(); }
      }
    }
  }
}

function fallbackPdfShareController(options) {
  const opts = options || {};
  const defaultLabel = opts.defaultLabel !== undefined ? opts.defaultLabel : 'Share PDF';
  const preparingText = opts.preparingText !== undefined ? opts.preparingText : 'Preparing PDF…';
  const needsTapText = opts.needsTapText !== undefined
    ? opts.needsTapText
    : 'The PDF is ready. Tap again to choose where to send it.';
  const sharedText = opts.sharedText !== undefined ? opts.sharedText : 'The PDF was handed to the share sheet.';
  const cancelledText = opts.cancelledText !== undefined ? opts.cancelledText : 'Sharing was cancelled.';
  const downloadedText = opts.downloadedText !== undefined
    ? opts.downloadedText
    : 'The PDF was downloaded. Open it from your Files or Downloads.';
  const deliver = typeof opts.deliver === 'function' ? opts.deliver : deliverPdf;
  const runBusy = typeof opts.runWithBusyButtonFocus === 'function'
    ? opts.runWithBusyButtonFocus
    : fallbackRunWithBusyButtonFocus;
  const env = opts.env !== undefined ? opts.env : null;
  const resetOnSettle = Boolean(opts.resetOnSettle);
  let pending = null;
  let generation = 0;

  function reset(resetOptions) {
    const ro = resetOptions || {};
    generation += 1;
    pending = null;
    const btn = ro.button !== undefined ? ro.button : (opts.button || null);
    const statusEl = ro.status !== undefined ? ro.status : (opts.status || null);
    if (btn) btn.textContent = defaultLabel;
    if (statusEl && ro.clearStatus !== false) statusEl.textContent = '';
  }

  async function share(callOptions) {
    const co = callOptions || {};
    const btn = co.button !== undefined ? co.button : (opts.button || null);
    const statusEl = co.status !== undefined ? co.status : (opts.status || null);
    const canShare = co.canShare || opts.canShare;
    if (typeof canShare === 'function' && canShare() === false) return null;
    if (btn && btn.disabled) return null;
    const fetchPdf = co.fetchPdf || opts.fetchPdf;
    const resolveFilename = co.resolveFilename || opts.resolveFilename;
    const isCurrent = co.isCurrent || opts.isCurrent;
    const onStale = co.onStale || opts.onStale;
    const onError = co.onError || opts.onError;
    const internalGen = generation;
    const isStillCurrent = function () {
      return internalGen === generation && (typeof isCurrent !== 'function' || Boolean(isCurrent()));
    };
    const runShare = async function () {
      try {
        let file = pending;
        let outcome;
        if (file) {
          outcome = await deliver(file, env, false);
        } else {
          if (statusEl) statusEl.textContent = co.preparingText !== undefined ? co.preparingText : preparingText;
          const result = await fetchPdf();
          if (result && result.bytes) {
            try {
              if (!isStillCurrent()) {
                if (typeof onStale === 'function') onStale({ button: btn, status: statusEl });
                return 'stale';
              }
              const name = typeof resolveFilename === 'function' ? resolveFilename(result) : result.filename;
              file = new File([result.bytes], name, { type: 'application/pdf' });
            } finally {
              if (typeof result.bytes.fill === 'function') result.bytes.fill(0);
            }
          } else {
            if (!isStillCurrent()) {
              if (typeof onStale === 'function') onStale({ button: btn, status: statusEl });
              return 'stale';
            }
            file = result;
          }
          outcome = await deliver(file, env, true);
        }
        if (!isStillCurrent()) {
          if (typeof onStale === 'function') onStale({ button: btn, status: statusEl });
          return 'stale';
        }
        if (outcome === 'needs-tap') {
          pending = file;
          if (btn) btn.textContent = 'Tap to share ' + file.name;
          if (statusEl) statusEl.textContent = needsTapText;
          return 'needs-tap';
        }
        if (resetOnSettle) generation += 1;
        pending = null;
        if (btn) btn.textContent = defaultLabel;
        if (statusEl) {
          statusEl.textContent = outcome === 'downloaded'
            ? downloadedText
            : (outcome === 'cancelled' ? cancelledText : sharedText);
        }
        return outcome;
      } catch (err) {
        const stale = !isStillCurrent();
        if (!stale) {
          pending = null;
          if (btn) btn.textContent = defaultLabel;
          if (statusEl) statusEl.textContent = '';
        }
        if (typeof onError === 'function') {
          await onError(err, {
            stale: stale,
            reset: function (ro) { reset(Object.assign({ button: btn, status: statusEl }, ro || {})); },
            button: btn,
            status: statusEl,
          });
        }
        return 'error';
      }
    };
    return btn ? runBusy(btn, runShare) : runShare();
  }

  return {
    pending: function () { return pending; },
    generation: function () { return generation; },
    buttonLabel: function () { return pending ? 'Tap to share ' + pending.name : defaultLabel; },
    reset: reset,
    share: share,
  };
}

function resolvePdfShareController(ctx, options) {
  const merged = Object.assign({}, options || {}, { deliver: resolveDeliverPdf(ctx) });
  if (ctx && ctx.helpers && typeof ctx.helpers.createPdfShareController === 'function') {
    return ctx.helpers.createPdfShareController(merged);
  }
  if (ctx && ctx.helpers && typeof ctx.helpers.runWithBusyButtonFocus === 'function' && typeof merged.runWithBusyButtonFocus !== 'function') {
    merged.runWithBusyButtonFocus = ctx.helpers.runWithBusyButtonFocus;
  }
  return fallbackPdfShareController(merged);
}

/**
 * The "Share PDF" controls: a group choice (all groups, or one) and one button that
 * downloads the month's report sheets and offers them to the share sheet.
 */
function createReportShare(h, ctx, shell, state) {
  const leader = isGroupLeaderView(ctx);
  const node = document.createElement('div');
  node.className = 'clm-ops-card';
  node.appendChild(h.text('h3', 'clm-ops-card-title', 'Report PDF for the secretary'));
  node.appendChild(h.text('p', 'clm-ops-description',
    'A sheet per group with ministry, Bible studies, hours and pioneer status. It lists the reports saved for the shown month and includes publisher names and remarks, so send it only to the secretary.'));

  const groupWrap = document.createElement('label');
  groupWrap.className = 'clm-ops-field';
  groupWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Group'));
  const groupSelect = document.createElement('select');
  groupSelect.name = 'reportGroup';
  groupWrap.appendChild(groupSelect);
  node.appendChild(groupWrap);
  fillGroups(groupSelect, [], '', leader);

  const shareButton = document.createElement('button');
  shareButton.type = 'button';
  shareButton.className = 'clm-ops-primary';
  shareButton.textContent = 'Share PDF';
  node.appendChild(shareButton);
  const status = h.text('p', 'clm-ops-message', '');
  status.setAttribute('role', 'status');
  node.appendChild(status);

  const share = resolvePdfShareController(ctx, {
    button: shareButton,
    status: status,
    defaultLabel: 'Share PDF',
    preparingText: 'Preparing the PDF…',
    downloadedText: 'The PDF was downloaded. Open it from your Files or Downloads.',
    resetOnSettle: true,
  });
  function reset() {
    share.reset({ clearStatus: false });
  }
  groupSelect.addEventListener('change', reset);

  shareButton.addEventListener('click', function () {
    shell.clearError();
    share.share({
      canShare: function () {
        // Fail closed: the device must still hold the read scope when the button is tapped.
        if (!fieldServiceAllowed(ctx, SECTION_READ_SCOPE['field-service'], 'canRead') || typeof ctx.requestPdf !== 'function') {
          shell.showError(new Error('This device is no longer allowed to export field-service reports.'));
          return false;
        }
        // Until WordPress names the month the section opens on, there is no month to share.
        if (!state.month) {
          shell.showError(new Error('The month has not loaded yet. Refresh, then share it.'));
          return false;
        }
        // A group overseer shares one of his groups: there is no "All groups" for him.
        if (leader && groupSelect.value === '') {
          shell.showError(new Error('Your groups have not loaded yet. Refresh, then share the PDF.'));
          return false;
        }
        return true;
      },
      fetchPdf: function () {
        return ctx.requestPdf('/field-service/report', { query: reportPdfQuery(state.year, state.month, groupSelect.value) });
      },
      onStale: function () {
        status.textContent = '';
      },
      onError: function (err, info) {
        if (info.stale) return;
        info.reset();
        shell.showError(err);
      },
    }).catch(function () {});
  });

  return {
    node: node,
    reset: reset,
    setGroups: function (groups) {
      fillGroups(groupSelect, Array.isArray(groups) ? groups : [], groupSelect.value, leader);
    },
  };
}

function fillGroups(select, groups, current, onlyGroups) {
  select.innerHTML = '';
  // A group overseer chooses one of his own groups (the first until he picks another).
  if (!onlyGroups) {
    const all = document.createElement('option');
    all.value = '';
    all.textContent = 'All groups (one page each)';
    select.appendChild(all);
  }
  let first = '';
  let known = false;
  groups.forEach(function (group) {
    const id = group && Number(group.id);
    if (!Number.isInteger(id) || id < 1) return;
    const option = document.createElement('option');
    option.value = String(id);
    option.textContent = group.label ? String(group.label) : 'Group ' + id;
    if (String(id) === String(current)) known = true;
    if (first === '') first = String(id);
    select.appendChild(option);
  });
  select.value = known ? String(current) : (onlyGroups ? first : '');
}

function periodText(year, month) {
  if (year < MIN_YEAR || year > MAX_YEAR || month < 1 || month > 12) return 'Select a month';
  return MONTH_NAMES[month - 1] + ' ' + year;
}

function stepPeriod(state, delta) {
  let month = state.month + delta;
  let year = state.year;
  if (month < 1) {
    month = 12;
    year -= 1;
  } else if (month > 12) {
    month = 1;
    year += 1;
  }
  if (year < MIN_YEAR) {
    year = MIN_YEAR;
    month = 1;
  }
  if (year > MAX_YEAR) {
    year = MAX_YEAR;
    month = 12;
  }
  state.year = year;
  state.month = month;
}

/** A {year, month} this section can show. */
function validPeriod(period) {
  return isRecord(period) && isWhole(period.month, 1, 12) && isWhole(period.year, MIN_YEAR, MAX_YEAR);
}

function periodKey(state) {
  return state.year + '-' + state.month;
}

/** Where a typed report is kept: the month, the publisher and his group. */
function typedReportKey(period, report) {
  return period + '|' + report.participantId + '|' + report.groupId;
}

/**
 * Keep what a group overseer typed on the cards on screen for publishers who have no report
 * yet (forgetting a card he emptied again), so the next paint can put it back.
 */
function rememberTyped(typed, shown) {
  shown.editors.forEach(function (editor) {
    const report = editor.report;
    if (!editor.enabled || editor.sent || report.id !== null || !report.canEdit) return;
    const key = typedReportKey(shown.period, report);
    const values = editor.read();
    if (reportUnchanged(report, values)) typed.delete(key);
    else typed.set(key, values);
  });
}

/**
 * Forget what was typed for publishers whose reports for this month (period) were just sent,
 * and mark their cards sent, so a reload (even one that fails) never keeps them as unsent.
 */
function forgetSentTyped(typed, period, editors, sentIds) {
  const sent = new Set(sentIds);
  editors.forEach(function (editor) {
    if (sent.has(editor.report.participantId)) editor.sent = true;
  });
  Array.from(typed.keys()).forEach(function (key) {
    const parts = key.split('|');
    if (parts[0] === period && sent.has(parts[1])) typed.delete(key);
  });
}

/**
 * Put typed reports back on the rows of this month that are still missing and can be filled
 * in. A row saved since (or one he may no longer fill in, or a publisher who has left the
 * group) shows what WordPress says, and what was typed for it is forgotten.
 */
function restoreTyped(typed, period, editors) {
  const prefix = period + '|';
  const restored = new Set();
  editors.forEach(function (editor) {
    const report = editor.report;
    const key = typedReportKey(period, report);
    const values = typed.get(key);
    if (!values) return;
    if (editor.enabled && report.id === null && report.canEdit) {
      editor.write(values);
      restored.add(key);
    }
  });
  Array.from(typed.keys()).forEach(function (key) {
    if (key.indexOf(prefix) === 0 && !restored.has(key)) typed.delete(key);
  });
}

/**
 * What the administrator typed on the cards shown and has not saved: each changed card's
 * report as it was loaded, and the values typed, so a reload can put them back (keepEdited).
 */
function editedReports(shown) {
  const edited = new Map();
  shown.editors.forEach(function (editor) {
    if (!editor.enabled) return;
    const values = editor.read();
    if (reportUnchanged(editor.report, values)) return;
    edited.set(typedReportKey(shown.period, editor.report), { report: editor.report, values: values });
  });
  return edited;
}

/**
 * Put what was typed back on its card once the same month (period) is painted again, while
 * WordPress still has that report as it was when it was typed. A report changed since (such as
 * her own, just sent from My report) shows what WordPress has now. What was kept for that month
 * is then forgotten, except (preserveHidden) for the cards a filter keeps off the screen.
 * (Moving to another month forgets all of it; see step.)
 */
function keepEdited(edited, period, editors, preserveHidden) {
  editors.forEach(function (editor) {
    const key = typedReportKey(period, editor.report);
    const kept = edited.get(key);
    if (preserveHidden) edited.delete(key);
    if (!kept || !editor.enabled || !sameSavedReport(kept.report, editor.report)) return;
    editor.write(kept.values);
  });
  if (!preserveHidden) {
    Array.from(edited.keys()).forEach(function (key) {
      if (key.indexOf(period + '|') === 0) edited.delete(key);
    });
  }
}

/**
 * Forget what was kept for a month (period) whose report WordPress now has differently, or
 * no longer lists: it was typed over the report as it was, and must not be saved over this one.
 */
function forgetChangedSince(edited, period, data) {
  const now = new Map();
  (Array.isArray(data && data.reports) ? data.reports : []).forEach(function (raw) {
    const report = normalizeReport(raw);
    now.set(typedReportKey(period, report), report);
  });
  Array.from(edited.keys()).forEach(function (key) {
    if (key.indexOf(period + '|') !== 0) return;
    const current = now.get(key);
    if (!current || !sameSavedReport(edited.get(key).report, current)) edited.delete(key);
  });
}

/** Whether two loads of a report card hold the same saved report. */
function sameSavedReport(a, b) {
  return a.id === b.id
    && a.ministry === b.ministry
    && a.pioneerAux === b.pioneerAux
    && a.bibleStudies === b.bibleStudies
    && String(a.hours) === String(b.hours)
    && String(a.creditHours) === String(b.creditHours)
    && String(a.remarks) === String(b.remarks);
}

function normalizeReport(raw) {
  const participant = (raw && raw.participant) || {};
  const first = participant.firstName !== undefined && participant.firstName !== null
    ? String(participant.firstName).trim() : '';
  const last = participant.lastName !== undefined && participant.lastName !== null
    ? String(participant.lastName).trim() : '';
  const display = (first + ' ' + last).trim() || 'Unnamed publisher';
  let studies = Number(raw.bibleStudies);
  if (!Number.isFinite(studies)) studies = 0;
  const hours = raw.hours === undefined || raw.hours === null ? '' : String(raw.hours);
  const remarks = raw.remarks === undefined || raw.remarks === null ? '' : String(raw.remarks);
  const approvedAuxiliary = raw.auxiliaryApproved === true
    && (raw.id === undefined || raw.id === null)
    && raw.pioneerStatus === 'none';
  return {
    id: raw.id === undefined || raw.id === null ? null : String(raw.id),
    participantId: String(raw.participantId || ''),
    groupId: Number(raw.groupId) || 0,
    displayName: display,
    ministry: raw.ministry === true,
    // An approved application for this month (auxiliaryApproved, since plugin 0.1.240) ticks
    // Auxiliary pioneer on a row with no saved report, as the publisher's own form does. It
    // is the row as loaded, so a row nobody touched is still not sent.
    pioneerAux: raw.pioneerAux === true || approvedAuxiliary,
    auxiliaryApproved: approvedAuxiliary,
    // Null when the server did not say (an older plugin): Hours stays offered.
    pioneerStatus: typeof raw.pioneerStatus === 'string' ? raw.pioneerStatus : null,
    participantActive: raw.participantActive !== false,
    bibleStudies: studies,
    hours: hours,
    // An older plugin sends no creditHours key: then there is no box, and nothing is sent.
    creditHours: Number(raw.creditHours) > 0 ? String(raw.creditHours) : '',
    reportsCredit: raw.creditHours !== undefined
      && (CREDIT_PIONEER_STATUSES.indexOf(raw.pioneerStatus) !== -1 || Number(raw.creditHours) > 0),
    remarks: remarks,
    // Whether this device may fill in or change this row (since plugin 0.1.226). On a group
    // overseer's connection only a row with no saved report is; anything but false (an older
    // plugin, or the administrator path, where it is always true) reads as true.
    canEdit: raw.canEdit !== false,
    // Whether POST /field-service/remind may remind this publisher (since plugin 0.1.333),
    // and server-authoritative status (since plugin 0.1.344): 'ready', 'reminded', 'no_app', or null.
    canRemind: raw.canRemind === true,
    // The saved report's version, null for none; undefined when WordPress did not say.
    updatedAt: raw.updatedAt === undefined || raw.updatedAt === null ? raw.updatedAt : String(raw.updatedAt),
    remindStatus: raw.remindStatus === 'ready' || raw.remindStatus === 'reminded' || raw.remindStatus === 'no_app'
      ? raw.remindStatus
      : (raw.canRemind === true ? 'ready' : null),
    submittedBy: typeof raw.submittedBy === 'string' && raw.submittedBy.trim() !== '' ? raw.submittedBy.trim() : null,
  };
}

/**
 * Paint the month's report cards into list and answer the cards (editors). On a group
 * overseer's card, typed (see rememberTyped) holds what he typed and has not sent, which is
 * put back on the rows of this month (period) still missing.
 */
/**
 * Summarize monthly field-service reports into S-1 totals. Takes normalized reports (see
 * normalizeReport). reportedCount, missingCount and inactiveReportedCount are about whether a
 * report was saved. Like WordPress, only a report that says the publisher shared in the
 * ministry (ministry === true) is counted in a category and adds hours and studies; a saved
 * report that does not is counted in notSharedCount. Credit hours are added up apart, from
 * every saved report, and are part of no other total.
 */
export function summarizeFieldServiceReports(reports) {
  const summary = {
    activeTotal: 0,
    reportedCount: 0,
    missingCount: 0,
    inactiveReportedCount: 0,
    notSharedCount: 0,
    regularPioneers: { count: 0, hours: 0, studies: 0 },
    auxiliaryPioneers: { count: 0, hours: 0, studies: 0 },
    publishers: { count: 0, studies: 0 },
    totalHours: 0,
    totalStudies: 0,
    totalCredit: 0,
  };
  (Array.isArray(reports) ? reports : []).forEach(function (report) {
    if (!report) return;
    const active = report.participantActive !== false;
    const hasReport = report.id !== null && report.id !== undefined;
    if (active) {
      summary.activeTotal += 1;
      if (hasReport) summary.reportedCount += 1;
      else summary.missingCount += 1;
    } else if (hasReport) {
      summary.inactiveReportedCount += 1;
    }
    if (!hasReport) return;
    const credit = Number(report.creditHours);
    if (credit > 0) summary.totalCredit = Math.round((summary.totalCredit + credit) * 100) / 100;
    if (report.ministry !== true) {
      summary.notSharedCount += 1;
      return;
    }
    let hours = report.hours !== '' && report.hours !== null && report.hours !== undefined ? Number(report.hours) : 0;
    if (!Number.isFinite(hours) || hours < 0) hours = 0;
    let studies = Number(report.bibleStudies);
    if (!Number.isFinite(studies) || studies < 0) studies = 0;
    summary.totalHours += hours;
    summary.totalStudies += studies;
    const regular = report.pioneerStatus === 'regular' || report.pioneerStatus === 'special';
    if (regular) {
      summary.regularPioneers.count += 1;
      summary.regularPioneers.hours += hours;
      summary.regularPioneers.studies += studies;
    } else if (report.pioneerAux === true) {
      summary.auxiliaryPioneers.count += 1;
      summary.auxiliaryPioneers.hours += hours;
      summary.auxiliaryPioneers.studies += studies;
    } else {
      summary.publishers.count += 1;
      summary.publishers.studies += studies;
    }
  });
  summary.totalHours = Math.round(summary.totalHours * 100) / 100;
  summary.regularPioneers.hours = Math.round(summary.regularPioneers.hours * 100) / 100;
  summary.auxiliaryPioneers.hours = Math.round(summary.auxiliaryPioneers.hours * 100) / 100;
  return summary;
}

/** Closes every box of these cards while they are being saved; the answer opens the same ones again. */
function lockCards(editors) {
  const closed = [];
  editors.forEach(function (editor) {
    Array.prototype.forEach.call(editor.node ? editor.node.querySelectorAll('input, textarea, select') : [], function (control) {
      if (control.disabled) return;
      control.disabled = true;
      closed.push(control);
    });
  });
  return function () {
    closed.splice(0).forEach(function (control) {
      control.disabled = false;
    });
  };
}

function paintReports(list, data, state, canWrite, ctx, h, shell, reload, typed, period, carried, hooks) {
  const leader = isGroupLeaderView(ctx);
  const onDirtyChange = hooks && typeof hooks.onDirtyChange === 'function' ? hooks.onDirtyChange : function () {};
  const onSavingChange = hooks && typeof hooks.onSavingChange === 'function' ? hooks.onSavingChange : function () {};
  const shownPeriodKey = hooks && typeof hooks.shownPeriodKey === 'function' ? hooks.shownPeriodKey : function () { return period; };
  const onKeepTyped = hooks && typeof hooks.onKeepTyped === 'function' ? hooks.onKeepTyped : function () {};
  const onReportChanged = hooks && typeof hooks.onReportChanged === 'function' ? hooks.onReportChanged : function () {};
  let saveButton = null;
  let editors = [];
  list.innerHTML = '';
  const reports = Array.isArray(data && data.reports) ? data.reports.map(normalizeReport) : [];
  reports.sort(function (a, b) {
    return Number(b.participantActive) - Number(a.participantActive);
  });
  if (reports.length === 0) {
    list.appendChild(h.text(
      'p',
      'clm-ops-message',
      'No publishers were found in your groups for ' + periodText(state.year, state.month) + '.'
    ));
    // No one left to put typed reports back on: forget this month's.
    if (typed) restoreTyped(typed, period, []);
    // What was typed before the list came back empty can still be saved.
    return {
      editors: [],
      save: canWrite && carried && carried.size > 0 ? doSave : null,
      updateFilterView: function () {},
    };
  }

  const groups = Array.isArray(data && data.groups) ? data.groups : [];
  const hasGroupBadges = !leader && groups.length > 1;
  const remindedAt = hooks && hooks.remindedAt instanceof Map ? hooks.remindedAt : new Map();
  const onStatusUpdate = hooks && typeof hooks.onStatusUpdate === 'function' ? hooks.onStatusUpdate : function () {};
  const onRemindStatusApplied = hooks && typeof hooks.onRemindStatusApplied === 'function' ? hooks.onRemindStatusApplied : function () {};
  const onAlreadyReported = hooks && typeof hooks.onAlreadyReported === 'function' ? hooks.onAlreadyReported : function () {};
  const fragment = document.createDocumentFragment();
  const emptyMessage = h.text('p', 'clm-ops-message', '');
  emptyMessage.hidden = true;
  fragment.appendChild(emptyMessage);
  const emptyActions = document.createElement('div');
  emptyActions.className = 'clm-fs-empty-actions';
  emptyActions.hidden = true;
  let emptyClearBtn = null;
  if (hooks && typeof hooks.onClearSearch === 'function') {
    emptyClearBtn = document.createElement('button');
    emptyClearBtn.type = 'button';
    emptyClearBtn.textContent = 'Clear search';
    emptyClearBtn.dataset.clmFsEmptyClear = '1';
    emptyClearBtn.hidden = true;
    emptyClearBtn.addEventListener('click', function () {
      hooks.onClearSearch();
    });
    emptyActions.appendChild(emptyClearBtn);
  }
  let emptyResetBtn = null;
  if (hooks && typeof hooks.onResetFilters === 'function') {
    emptyResetBtn = document.createElement('button');
    emptyResetBtn.type = 'button';
    emptyResetBtn.textContent = 'Reset filters';
    emptyResetBtn.dataset.clmFsEmptyReset = '1';
    emptyResetBtn.hidden = true;
    emptyResetBtn.addEventListener('click', function () {
      hooks.onResetFilters();
    });
    emptyActions.appendChild(emptyResetBtn);
  }
  if (emptyActions.childNodes.length > 0) {
    fragment.appendChild(emptyActions);
  }

  editors = reports.map(function (report) {
    const badgeLabel = hasGroupBadges ? groupLabel(groups, report.groupId) : '';
    const remindKey = String(state.year) + '-' + String(state.month) + ':' + report.participantId;
    let initialRemindStatus = null;
    if (canWrite && report.canEdit && report.remindStatus) {
      if (report.remindStatus === 'no_app') {
        initialRemindStatus = 'no_app';
      } else if (report.remindStatus === 'reminded' || remindedToday(remindedAt.get(remindKey), Date.now())) {
        initialRemindStatus = 'reminded';
      } else if (report.remindStatus === 'ready') {
        initialRemindStatus = 'ready';
      }
    }
    const editor = renderReportCard(h, report, canWrite && report.canEdit, leader, badgeLabel, onDirtyChange, {
      remindStatus: initialRemindStatus,
      onRemindStatusApplied: onRemindStatusApplied,
      onRemind: async function (targetReport) {
        if (!fieldServiceAllowed(ctx, SCOPE_FIELD_SERVICE_WRITE, 'canWrite')) {
          shell.showError(new Error('This device is no longer allowed to send field-service reminders.'));
          return { ok: false };
        }
        try {
          const result = await ctx.request('POST', '/field-service/remind', {
            body: {
              month: state.month,
              year: state.year,
              participantIds: [targetReport.participantId],
            },
          });
          const sent = Number(result && result.sent) || 0;
          const rateLimited = Number(result && result.rateLimited) || 0;
          if (sent > 0) {
            remindedAt.set(remindKey, Date.now());
            onStatusUpdate(targetReport.participantId, 'reminded');
            h.showMessage('Reminder sent to ' + targetReport.displayName + '.', 'success');
            return { ok: true, status: 'reminded' };
          }
          if (rateLimited > 0) {
            remindedAt.set(remindKey, Date.now());
            onStatusUpdate(targetReport.participantId, 'reminded');
            h.showMessage(targetReport.displayName + ' was already reminded in the last 24 hours.', 'info');
            return { ok: true, status: 'reminded' };
          }
          const results = result && Array.isArray(result.results) ? result.results : [];
          const status = results.length > 0 && results[0] ? results[0].status : '';
          h.showMessage(reportNotRemindedMessage(result, targetReport.displayName), 'info');
          if (status === 'already_reported') {
            onAlreadyReported(targetReport);
            return { ok: true, status: 'already_reported' };
          }
          if (status === 'no_app') {
            onStatusUpdate(targetReport.participantId, 'no_app');
            return { ok: true, status: 'no_app' };
          }
          if (status === 'self') {
            onStatusUpdate(targetReport.participantId, null);
            return { ok: true, status: 'self' };
          }
          return { ok: true, status: 'other' };
        } catch (err) {
          shell.showError(err);
          return { ok: false };
        }
      },
    });
    fragment.appendChild(editor.node);
    return editor;
  });
  if (typed) restoreTyped(typed, period, editors);

  let footerPanel = null;
  let saveFn = null;
  if (!canWrite) {
    footerPanel = readOnlyPanel(
      h,
      'Read-only',
      'This device may view field-service reports but not change them.'
    );
    fragment.appendChild(footerPanel);
  } else if (!reports.some(function (report) { return report.canEdit; })) {
    // On a group overseer's card: every report is saved, or the month is not open for
    // reports (only last month and this month are; WordPress says so with canEdit).
    const missing = reports.some(function (report) { return report.id === null; });
    if (!missing) {
      footerPanel = readOnlyPanel(
        h,
        'All reports sent',
        'Every publisher listed has a report for ' + periodText(state.year, state.month) + '.'
      );
    } else {
      const foot = groupLeaderMonthFoot(state, new Date());
      footerPanel = readOnlyPanel(h, foot.title, foot.message);
    }
    fragment.appendChild(footerPanel);
  } else {
    saveButton = confirmButton(leader ? 'Send reports' : 'Save reports', leader ? 'Confirm send' : 'Confirm save', function () {
      doSave(saveButton, { skipReload: false });
    });
    saveButton.classList.add('clm-ops-primary');
    fragment.appendChild(saveButton);
    saveFn = doSave;
  }

  list.appendChild(fragment);

  function updateFilterView(visibleCount, currentState) {
    const isEmpty = visibleCount === 0;
    if (isEmpty) {
      const trimmedQuery = !leader ? String(currentState.searchQuery || '').trim() : '';
      const hasOtherFilters = !leader && (currentState.statusFilter !== 'all' || currentState.groupId > 0);
      if (trimmedQuery !== '') {
        emptyMessage.textContent = hasOtherFilters
          ? 'No publishers match "' + trimmedQuery + '" with the active filters.'
          : 'No publishers match "' + trimmedQuery + '".';
        if (emptyClearBtn) emptyClearBtn.hidden = false;
        if (emptyResetBtn) emptyResetBtn.hidden = !hasOtherFilters;
        emptyActions.hidden = (!emptyClearBtn || emptyClearBtn.hidden) && (!emptyResetBtn || emptyResetBtn.hidden);
      } else {
        emptyMessage.textContent = !leader && currentState.statusFilter === 'missing'
          ? 'No missing active-publisher reports for ' + periodText(currentState.year, currentState.month) + '.'
          : !leader && currentState.statusFilter === 'reported'
            ? 'No submitted reports match this filter for ' + periodText(currentState.year, currentState.month) + '.'
            : 'No publishers were found in your groups for ' + periodText(currentState.year, currentState.month) + '.';
        if (emptyClearBtn) emptyClearBtn.hidden = true;
        if (emptyResetBtn) emptyResetBtn.hidden = true;
        emptyActions.hidden = true;
      }
      emptyMessage.hidden = false;
    } else {
      emptyMessage.hidden = true;
      emptyMessage.textContent = '';
      if (emptyClearBtn) emptyClearBtn.hidden = true;
      if (emptyResetBtn) emptyResetBtn.hidden = true;
      emptyActions.hidden = true;
    }
    if (saveButton) saveButton.hidden = isEmpty;
    if (footerPanel) footerPanel.hidden = isEmpty;
  }

  function doSave(button, opts) {
    const skipReload = Boolean(opts && opts.skipReload);
    shell.clearError();
    const allEditors = editors.slice();
    if (!leader && carried) {
      const prefix = period + '|';
      const visibleIds = new Set(editors.map(function (ed) { return String(ed.report.participantId); }));
      carried.forEach(function (entry, key) {
        if (key.indexOf(prefix) !== 0 || !entry || !entry.report) return;
        if (visibleIds.has(String(entry.report.participantId))) return;
        allEditors.push({
          report: entry.report,
          enabled: true,
          read: function () { return entry.values; },
        });
      });
    }
    const validation = validateReports(allEditors, leader);
    if (validation.error) {
      shell.showError(new Error(validation.error));
      return Promise.resolve(false);
    }
    if (validation.inputs.length === 0) {
      shell.showError(new Error(leader ? 'Nothing to send: no report was filled in.' : 'Nothing to save: no report was changed.'));
      return Promise.resolve(false);
    }
    if (validation.inputs.length > MAX_BATCH) {
      shell.showError(new Error('Too many reports changed at once. Save in smaller batches.'));
      return Promise.resolve(false);
    }
    // Fail closed: re-check the write scope at fire time.
    if (!fieldServiceAllowed(ctx, SCOPE_FIELD_SERVICE_WRITE, 'canWrite')) {
      shell.showError(new Error('This device is no longer allowed to save field-service reports.'));
      return Promise.resolve(false);
    }
    const isStickyButton = Boolean(button && button.classList && button.classList.contains('clm-ops-sticky-save'));
    if (button && !isStickyButton) button.disabled = true;
    if (saveButton) saveButton.disabled = true;
    // The month these reports are for: Previous and Next stay usable while they are sent,
    // so the answer's message names this month, not whichever is shown by then.
    const sentMonth = periodText(state.year, state.month);
    const sentPeriod = { year: state.year, month: state.month };
    const sentIds = validation.inputs.map(function (input) { return input.participantId; });
    const sentKey = period;
    // An administrator can go on with the other cards while these are on their way.
    const unlock = leader ? function () {} : lockCards(editors.filter(function (editor) {
      return sentIds.indexOf(editor.report.participantId) !== -1;
    }));
    const request = ctx.request('PUT', '/field-service', {
      body: { month: state.month, year: state.year, reports: validation.inputs },
    }).then(function (result) {
      const saved = result && result.saved !== undefined ? result.saved : '?';
      const cleared = result && result.cleared !== undefined ? result.cleared : '?';
      h.showMessage(leader
        ? 'Sent ' + saved + ' report' + (saved === 1 ? '' : 's') + ' for ' + sentMonth + '.'
        : 'Saved ' + saved + ', cleared ' + cleared + '.', 'success');
      if (typed) forgetSentTyped(typed, period, editors, sentIds);
      editors.forEach(function (editor) {
        if (sentIds.indexOf(editor.report.participantId) !== -1) editor.sent = true;
      });
      if (carried) {
        // Only what was sent: a search may have put away a card that was typed on meanwhile.
        Array.from(carried.entries()).forEach(function (pair) {
          if (pair[0].indexOf(sentKey + '|') === 0 && sentIds.indexOf(pair[1].report.participantId) !== -1) carried.delete(pair[0]);
        });
      }
      unlock();
      onSavingChange(false);
      // After Previous or Next the other month is on screen already: reading it again
      // would wipe what the administrator has typed there since.
      if (!skipReload && (leader || shownPeriodKey() === sentKey)) {
        // What was typed on the other cards meanwhile goes back on them.
        if (!leader) onKeepTyped(sentIds);
        reload();
      }
      // His own report, or one he may send for someone else, may be among them: the shell shows those too.
      if (leader && typeof ctx.onReportsSent === 'function') ctx.onReportsSent(sentIds, sentPeriod);
      return true;
    }).catch(function (err) {
      if (button && !isStickyButton) button.disabled = false;
      if (saveButton) saveButton.disabled = false;
      unlock();
      onSavingChange(false);
      if (!leader && isReportChanged(err) && shownPeriodKey() === sentKey) {
        onReportChanged(sentMonth);
        return false;
      }
      if (leader && (isReportAlreadySent(err) || isOutsideLeaderGroups(err))) {
        // Someone (the publisher, the other overseer or the secretary) saved one of these
        // reports first, or a publisher has moved out of his groups: show the month as it
        // is now, with what he typed for those still missing, then say why.
        const reason = isReportAlreadySent(err)
          ? 'A report for ' + sentMonth + ' was already sent for one of these publishers, ' +
            'so nothing was sent. The month was loaded again, and what you typed for the others is kept: check it, then send again.'
          : 'A publisher is no longer in your group, so nothing was sent. ' +
            'The month was loaded again, and what you typed for the others is kept: check it, then send again.';
        Promise.resolve(reload()).then(function () {
          shell.showError(new Error(reason));
        });
        return false;
      }
      if (leader && isServerFailure(err)) {
        // Nothing was saved (the batch is one transaction), and the cards keep what he typed.
        shell.showError(new Error('WordPress could not take the reports just now, so nothing was sent. What you typed is kept: try again.'));
        return false;
      }
      // Any other refusal (such as 409 report_month_closed, or a report that breaks the
      // rules of one sent from an app) says why in WordPress's words; nothing typed is lost.
      shell.showError(err);
      return false;
    });
    onSavingChange(true, request);
    return request;
  }

  return { editors: editors, save: saveFn, updateFilterView: updateFilterView };
}

/**
 * What a group overseer's card says when some reports are missing but none can be filled in,
 * in Android's words (FieldServiceScreen.kt groupLeaderPageFoot): a month from this device's
 * month on (today) has not started yet, and an earlier one is closed. Near midnight on the 1st
 * the site's day may differ from this device's: a month WordPress has not opened yet still
 * reads as not started, and one it has closed as closed.
 */
export function groupLeaderMonthFoot(period, today) {
  const known = validPeriod(period);
  if (known && period.year * 12 + period.month >= today.getFullYear() * 12 + (today.getMonth() + 1)) {
    return { kind: 'not-started', title: GROUP_LEADER_MONTH_NOT_STARTED_TITLE, message: GROUP_LEADER_MONTH_NOT_STARTED_MESSAGE };
  }
  return { kind: 'closed', title: GROUP_LEADER_MONTH_CLOSED_TITLE, message: GROUP_LEADER_MONTH_CLOSED_MESSAGE };
}

// Android's words for a group overseer's month he can no longer, or cannot yet, fill in.
const GROUP_LEADER_MONTH_CLOSED_TITLE = 'This month is closed';
const GROUP_LEADER_MONTH_CLOSED_MESSAGE =
  'Only last month\'s and this month\'s reports can be filled in here. Ask the secretary about any still missing.';
const GROUP_LEADER_MONTH_NOT_STARTED_TITLE = 'This month has not started';
const GROUP_LEADER_MONTH_NOT_STARTED_MESSAGE = 'Reports for this month can be filled in from the 1st.';

/** Whether a reminder sent at `at` (milliseconds) is less than 24 hours old, so that WordPress would send no other. */
export function remindedToday(at, now) {
  return typeof at === 'number' && now >= at && now - at < 24 * 60 * 60 * 1000;
}

const FIELD_SERVICE_REMIND_BATCH_LIMIT = 250;

/** Splits participant IDs into batches of at most `max` items for POST /field-service/remind. */
export function chunkRemindIds(ids, max = FIELD_SERVICE_REMIND_BATCH_LIMIT) {
  const chunks = [];
  for (let i = 0; i < ids.length; i += max) {
    chunks.push(ids.slice(i, i + max));
  }
  return chunks;
}

/** Aggregated feedback sentence after a bulk field-service reminder request. */
export function formatBulkRemindSummary(counts) {
  const sent = Number(counts && counts.sent) || 0;
  const rateLimited = Number(counts && counts.rateLimited) || 0;
  const alreadyReported = Number(counts && counts.alreadyReported) || 0;
  const noApp = Number(counts && counts.noApp) || 0;
  const parts = [];
  if (sent > 0) parts.push(sent === 1 ? 'Reminder sent to 1 publisher' : 'Reminders sent to ' + sent + ' publishers');
  if (rateLimited > 0) parts.push(rateLimited + ' already reminded in the last 24 hours');
  if (alreadyReported > 0) parts.push(alreadyReported + ' already reported');
  if (noApp > 0) parts.push(noApp + ' without the app');
  return parts.length > 0 ? parts.join(', ') + '.' : 'No reminders were sent.';
}

/** The overseer's own list of whom to ask himself; the same words in WordPress and the Android app. */
export function formatNoAppReminderList(names, year, month) {
  return ['No report yet for ' + periodText(year, month) + ', and no app: ask them yourself.']
    .concat(names.map(function (name) { return '- ' + name; }))
    .join('\n');
}

/** Somebody on the list was deleted or moved to another group since it was loaded. */
function remindListChanged(err) {
  return ['participant_not_found', 'group_forbidden', 'group_leader_outside_group'].indexOf(plainErrorCode(err)) !== -1;
}

/**
 * The error of a bulk reminder to show, after what an earlier part of the list did (earlier, or
 * ''). It says that nobody was reminded only when WordPress itself refused it: a lost answer or
 * a gateway's error says nothing about that.
 */
function remindFailure(err, earlier) {
  const message = (err && err.message) ? String(err.message) : 'Could not send reminders.';
  const status = err && typeof err.status === 'number' ? err.status : 0;
  const start = earlier || (status >= 400 && status <= 500 ? 'No reminder was sent.' : '');
  const failure = new Error(start ? start + ' ' + message : message);
  if (err) {
    failure.status = err.status;
    failure.code = err.code;
  }
  return failure;
}

/** Why WordPress reminded nobody, from the answer of POST /field-service/remind for one publisher. */
export function reportNotRemindedMessage(result, name) {
  const results = result && Array.isArray(result.results) ? result.results : [];
  const status = results.length > 0 && results[0] ? results[0].status : '';
  if (status === 'already_reported') return name + "'s report is already in.";
  if (status === 'no_app') return name + ' does not use the app, so no reminder was sent.';
  return 'No reminder was sent to ' + name + '.';
}

function renderReportCard(h, report, enabled, leader, groupBadgeLabel, onDirtyChange, remindOptions) {
  const notifyDirty = typeof onDirtyChange === 'function' ? onDirtyChange : function () {};
  const node = document.createElement('div');
  node.className = 'clm-ops-card';
  const head = document.createElement('div');
  head.className = 'clm-ops-card-head';
  head.appendChild(h.text('h3', 'clm-ops-card-title', report.displayName));
  const unsavedBadge = createUnsavedBadge();
  const remindStatus = remindOptions ? remindOptions.remindStatus : null;
  let currentRemindStatus = remindStatus || null;
  let remindControl = null;
  const createRemindedPill = function () {
    const pill = document.createElement('span');
    pill.className = 'clm-ops-reminded-pill';
    pill.setAttribute('data-clm-reminded', report.participantId);
    pill.setAttribute('data-clm-remind-status', 'reminded');
    pill.textContent = 'Reminded';
    return pill;
  };
  const createNoAppLabel = function () {
    const label = document.createElement('span');
    label.className = 'clm-ops-remind-no-app';
    label.setAttribute('data-clm-remind-status', 'no_app');
    label.setAttribute('data-clm-remind-participant', report.participantId);
    label.textContent = 'No app';
    return label;
  };
  const createReportReceivedPill = function () {
    const pill = document.createElement('span');
    pill.className = 'clm-ops-remind-received-pill';
    pill.setAttribute('data-clm-remind-status', 'already_reported');
    pill.setAttribute('data-clm-remind-participant', report.participantId);
    pill.textContent = 'Report received';
    return pill;
  };
  const replaceRemindControl = function (replacement, preserveFocus) {
    if (!remindControl) return;
    const focused = preserveFocus && (document.activeElement === remindControl || document.activeElement === document.body);
    if (replacement) {
      remindControl.replaceWith(replacement);
      remindControl = replacement;
      if (focused) {
        replacement.tabIndex = -1;
        replacement.focus({ preventScroll: true });
      }
    } else {
      remindControl.remove();
      remindControl = null;
    }
  };
  const applyRemindStatus = function (nextStatus, preserveFocus) {
    if (nextStatus === 'reminded') {
      currentRemindStatus = 'reminded';
      replaceRemindControl(createRemindedPill(), preserveFocus);
    } else if (nextStatus === 'no_app') {
      currentRemindStatus = 'no_app';
      replaceRemindControl(createNoAppLabel(), preserveFocus);
    } else if (nextStatus === 'already_reported') {
      currentRemindStatus = 'already_reported';
      replaceRemindControl(createReportReceivedPill(), preserveFocus);
    } else if (nextStatus === 'self' || nextStatus === 'inactive' || nextStatus === null) {
      currentRemindStatus = null;
      replaceRemindControl(null, preserveFocus);
    }
  };
  const setRemindBusy = function (busy) {
    if (currentRemindStatus === 'ready' && remindControl && remindControl.tagName === 'BUTTON') {
      remindControl.disabled = busy;
      remindControl.textContent = busy ? 'Sending…' : 'Remind';
    }
  };
  if (remindStatus) {
    if (remindStatus === 'reminded') {
      remindControl = createRemindedPill();
      head.appendChild(remindControl);
    } else if (remindStatus === 'no_app') {
      remindControl = createNoAppLabel();
      head.appendChild(remindControl);
    } else if (remindStatus === 'ready') {
      const remindBtn = document.createElement('button');
      remindBtn.type = 'button';
      remindBtn.className = 'clm-ops-remind-btn';
      remindBtn.setAttribute('data-clm-remind', report.participantId);
      remindBtn.setAttribute('aria-label', 'Remind ' + report.displayName);
      remindBtn.textContent = 'Remind';
      remindControl = remindBtn;
      remindBtn.addEventListener('click', async function () {
        if (remindBtn.disabled) return;
        remindBtn.disabled = true;
        remindBtn.textContent = 'Sending…';
        const outcome = await remindOptions.onRemind(report);
        if (outcome && outcome.status === 'reminded') {
          applyRemindStatus('reminded', true);
          if (typeof remindOptions.onRemindStatusApplied === 'function') remindOptions.onRemindStatusApplied();
        } else if (outcome && outcome.status === 'no_app') {
          applyRemindStatus('no_app', true);
          if (typeof remindOptions.onRemindStatusApplied === 'function') remindOptions.onRemindStatusApplied();
        } else if (outcome && outcome.status === 'already_reported') {
          applyRemindStatus('already_reported', true);
          if (typeof remindOptions.onRemindStatusApplied === 'function') remindOptions.onRemindStatusApplied();
        } else if (outcome && outcome.status === 'self') {
          applyRemindStatus('self', true);
          if (typeof remindOptions.onRemindStatusApplied === 'function') remindOptions.onRemindStatusApplied();
        } else {
          remindBtn.disabled = false;
          remindBtn.textContent = 'Remind';
        }
      });
      head.appendChild(remindBtn);
    }
  }
  node.appendChild(head);
  let groupBadge = null;
  if (groupBadgeLabel) {
    groupBadge = h.text('p', 'clm-ops-badge', groupBadgeLabel);
    node.appendChild(groupBadge);
  }
  const displayNameLower = report.displayName.toLowerCase();
  if (report.participantActive === false) {
    node.appendChild(h.text('p', 'clm-ops-badge', 'Inactive'));
  }
  if (!report.canEdit && report.id === null) {
    // A missing report this device may not fill in (on a group overseer's card, a month
    // other than last month or this month): nothing to show but that.
    node.setAttribute('data-clm-report-readonly', '1');
    node.appendChild(h.text('p', 'clm-ops-card-sub', 'Not sent.'));
    return {
      node: node,
      report: report,
      enabled: false,
      groupBadge: groupBadge,
      displayNameLower: displayNameLower,
      read: function () {
        return {
          ministry: report.ministry,
          pioneerAux: report.pioneerAux,
          hours: report.hours,
          creditHours: report.creditHours,
          bibleStudies: report.bibleStudies === 0 ? '' : String(report.bibleStudies),
          remarks: report.remarks,
        };
      },
      write: function () {},
      reset: function () {},
      getRemindStatus: function () { return currentRemindStatus; },
      applyRemindStatus: applyRemindStatus,
      setRemindBusy: setRemindBusy,
    };
  }
  if (!report.canEdit) {
    // A saved report this device may only read (a group overseer's view).
    node.setAttribute('data-clm-report-readonly', '1');
    node.appendChild(h.text('p', 'clm-ops-badge', 'Saved'));
    // submittedBy is 'self' (the publisher's own app), 'someone-else' (sent for them
    // from another publisher's app, his own fill-in included, so the words stay neutral)
    // or null (saved by the congregation).
    const sentBy = report.submittedBy === 'self'
      ? 'Sent by ' + report.displayName + '.'
      : report.submittedBy === 'someone-else'
        ? 'Sent for ' + report.displayName + '.'
        : 'Saved by the congregation.';
    node.appendChild(h.text('p', 'clm-ops-card-sub', sentBy + ' Ask the secretary to change it.'));
  }

  const ministry = labeledCheckbox(h, 'Shared in the ministry', report.ministry, enabled);
  const aux = labeledCheckbox(h, 'Auxiliary pioneer', report.pioneerAux, enabled);
  node.appendChild(ministry.wrap);
  node.appendChild(aux.wrap);
  if (report.auxiliaryApproved) {
    node.appendChild(h.text('p', 'clm-ops-card-sub', 'Approved as an auxiliary pioneer for this month.'));
  }

  const hoursWrap = document.createElement('label');
  hoursWrap.className = 'clm-ops-field';
  hoursWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Hours (optional)'));
  const hoursInput = document.createElement('input');
  hoursInput.type = 'text';
  hoursInput.inputMode = 'decimal';
  hoursInput.placeholder = 'Optional';
  hoursInput.value = report.hours;
  hoursInput.disabled = !enabled;
  hoursWrap.appendChild(hoursInput);
  node.appendChild(hoursWrap);

  let creditInput = null;
  if (report.reportsCredit) {
    const creditWrap = document.createElement('label');
    creditWrap.className = 'clm-ops-field';
    creditWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Credit hours, not part of the hours (optional)'));
    creditInput = document.createElement('input');
    creditInput.type = 'text';
    creditInput.inputMode = 'decimal';
    creditInput.placeholder = 'Optional';
    creditInput.value = report.creditHours;
    creditInput.disabled = !enabled;
    creditWrap.appendChild(creditInput);
    node.appendChild(creditWrap);
  }

  const studiesWrap = document.createElement('label');
  studiesWrap.className = 'clm-ops-field';
  studiesWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Bible studies'));
  const studiesInput = document.createElement('input');
  studiesInput.type = 'text';
  studiesInput.inputMode = 'numeric';
  studiesInput.value = report.bibleStudies === 0 ? '' : String(report.bibleStudies);
  studiesInput.disabled = !enabled;
  studiesWrap.appendChild(studiesInput);
  node.appendChild(studiesWrap);

  // A group overseer's fill-in is a report sent from an app, so it follows the same rules as
  // the publisher's own report form: hours only from a pioneer, or in an auxiliary month (a
  // box hidden for another publisher is emptied), and Bible studies, hours or auxiliary
  // pioneering mean the publisher shared in the ministry. Elsewhere a box that already holds
  // hours stays.
  const fillIn = leader === true && enabled;
  const syncHours = function () {
    const offered = report.pioneerStatus !== 'none' || aux.input.checked;
    hoursWrap.hidden = fillIn ? !offered : !(offered || hoursInput.value !== '');
    if (fillIn && hoursWrap.hidden) hoursInput.value = '';
  };
  const syncMinistry = function () {
    if (!fillIn) return;
    if (Number(studiesInput.value) > 0 || Number(hoursInput.value) > 0 || aux.input.checked) ministry.input.checked = true;
  };

  // A report a group overseer fills in carries no remarks (WordPress refuses any with 400
  // remarks_not_allowed): no box, and it is sent with remarks "". A saved row he may only
  // read still shows the remarks WordPress sends for it.
  let remarksInput = null;
  if (!(leader === true && report.canEdit)) {
    const remarksWrap = document.createElement('label');
    remarksWrap.className = 'clm-ops-field';
    remarksWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Remarks (optional)'));
    remarksInput = document.createElement('textarea');
    remarksInput.rows = 2;
    remarksInput.placeholder = 'Optional';
    remarksInput.value = report.remarks;
    remarksInput.disabled = !enabled;
    remarksWrap.appendChild(remarksInput);
    node.appendChild(remarksWrap);
  }

  function readValues() {
    return {
      ministry: ministry.input.checked,
      pioneerAux: aux.input.checked,
      hours: hoursInput.value,
      creditHours: creditInput ? creditInput.value : '',
      bibleStudies: studiesInput.value,
      remarks: remarksInput ? remarksInput.value : '',
    };
  }

  function syncUnsaved() {
    const isDirty = enabled && report.canEdit && !reportUnchanged(report, readValues());
    unsavedBadge.hidden = !isDirty;
    if (isDirty) {
      if (unsavedBadge.parentNode !== head) head.appendChild(unsavedBadge);
    } else if (unsavedBadge.parentNode) {
      unsavedBadge.parentNode.removeChild(unsavedBadge);
    }
    node.classList.toggle('clm-ops-card--dirty', isDirty);
  }

  function onFieldChange() {
    syncUnsaved();
    notifyDirty();
  }

  ministry.input.addEventListener('change', onFieldChange);
  aux.input.addEventListener('change', function () {
    syncHours();
    syncMinistry();
    onFieldChange();
  });
  studiesInput.addEventListener('input', function () {
    studiesInput.value = studiesInput.value.replace(/[^0-9]/g, '');
    syncMinistry();
    onFieldChange();
  });
  studiesInput.addEventListener('change', onFieldChange);
  hoursInput.addEventListener('input', function () {
    syncMinistry();
    onFieldChange();
  });
  hoursInput.addEventListener('change', onFieldChange);
  if (creditInput) {
    creditInput.addEventListener('input', onFieldChange);
    creditInput.addEventListener('change', onFieldChange);
  }
  if (remarksInput) {
    remarksInput.addEventListener('input', onFieldChange);
    remarksInput.addEventListener('change', onFieldChange);
  }
  syncHours();
  syncUnsaved();

  return {
    node: node,
    report: report,
    enabled: enabled,
    groupBadge: groupBadge,
    displayNameLower: displayNameLower,
    getRemindStatus: function () { return currentRemindStatus; },
    applyRemindStatus: applyRemindStatus,
    setRemindBusy: setRemindBusy,
    read: readValues,
    // Put back what was typed before a reload (see restoreTyped).
    write: function (values) {
      ministry.input.checked = values.ministry === true;
      aux.input.checked = values.pioneerAux === true;
      hoursInput.value = String(values.hours);
      if (creditInput) creditInput.value = String(values.creditHours ?? '');
      studiesInput.value = String(values.bibleStudies);
      if (remarksInput) remarksInput.value = String(values.remarks);
      syncHours();
      syncUnsaved();
    },
    reset: function () {
      ministry.input.checked = report.ministry === true;
      aux.input.checked = report.pioneerAux === true;
      hoursInput.value = String(report.hours);
      if (creditInput) creditInput.value = report.creditHours;
      studiesInput.value = report.bibleStudies === 0 ? '' : String(report.bibleStudies);
      if (remarksInput) remarksInput.value = String(report.remarks);
      syncHours();
      syncUnsaved();
    },
  };
}

function labeledCheckbox(h, label, checked, enabled) {
  const wrap = document.createElement('label');
  wrap.className = 'clm-ops-check';
  const input = document.createElement('input');
  input.type = 'checkbox';
  input.checked = checked === true;
  input.disabled = !enabled;
  wrap.appendChild(input);
  wrap.appendChild(h.text('span', 'clm-ops-check-label', label));
  return { wrap: wrap, input: input };
}

function validateReports(editors, leader) {
  const inputs = [];
  for (let i = 0; i < editors.length; i += 1) {
    const editor = editors[i];
    const report = editor.report;
    // A row this device may not change is never sent.
    if (!report.canEdit) continue;
    const values = editor.read();
    if (!report.participantId || !(report.groupId > 0)) {
      return { inputs: [], error: 'A report for ' + report.displayName + ' is missing its publisher reference. Refresh and try again.' };
    }
    // Only rows that changed are sent, as the WordPress console and Android do: a saved row
    // becomes the congregation's (Field_Service::put), so an untouched report a publisher
    // sent from their own app stays theirs, and an untouched empty one is not cleared.
    if (reportUnchanged(report, values)) continue;
    let studies;
    if (values.bibleStudies.trim() === '') {
      studies = 0;
    } else {
      studies = Number(values.bibleStudies);
      if (!Number.isInteger(studies) || studies < 0 || studies > 999) {
        return { inputs: [], error: 'Check the Bible study count for ' + report.displayName + '.' };
      }
    }
    const hoursText = values.hours.trim();
    const hours = hoursText === '' ? null : hoursText;
    if (hours !== null && !HOURS_PATTERN.test(hours)) {
      return { inputs: [], error: 'Check the hours for ' + report.displayName + '.' };
    }
    const creditText = report.reportsCredit ? String(values.creditHours ?? '').trim() : '';
    if (creditText !== '' && (!HOURS_PATTERN.test(creditText) || Number(creditText) > MAX_APP_REPORT_HOURS)) {
      return { inputs: [], error: 'Check the credit hours for ' + report.displayName + '. They can be at most ' + MAX_APP_REPORT_HOURS + '.' };
    }
    // 0 is no credit hours, as WordPress keeps it.
    const credit = Number(creditText) > 0 ? creditText : null;
    const creditPart = report.reportsCredit ? { creditHours: credit } : {};
    const remarks = values.remarks.trim();
    if (remarks.length > MAX_REMARKS) {
      return { inputs: [], error: 'Remarks are too long for ' + report.displayName + '.' };
    }
    const empty = !values.ministry && !values.pioneerAux && studies === 0 && hours === null && credit === null && remarks === '';
    if (empty && report.id === null) continue;
    if (leader) {
      // A group overseer sends only the reports he filled in, in the contract's shape
      // (mobile-group-leader-v1.json leaderSave): never a groupId, never a clear.
      if (empty) continue;
      // WordPress refuses the whole batch when one row breaks the rules a report sent from
      // an app follows (Field_Service::put), so each row is checked here, by name.
      const hoursCount = hours === null ? 0 : Number(hours);
      if (hoursCount > MAX_APP_REPORT_HOURS) {
        return { inputs: [], error: 'The hours for ' + report.displayName + ' can be at most ' + MAX_APP_REPORT_HOURS + '.' };
      }
      if (hours !== null && report.pioneerStatus === 'none' && !values.pioneerAux) {
        return { inputs: [], error: 'Only pioneers and auxiliary pioneers report hours. Check the hours for ' + report.displayName + '.' };
      }
      if (!values.ministry && (studies > 0 || values.pioneerAux || hoursCount > 0)) {
        return {
          inputs: [],
          error: 'Tick “Shared in the ministry” for ' + report.displayName + ' when reporting Bible studies, hours, or auxiliary pioneering.',
        };
      }
      inputs.push({
        participantId: report.participantId,
        ministry: values.ministry,
        bibleStudies: studies,
        hours: hours,
        ...creditPart,
        pioneerAux: values.pioneerAux,
        // A fill-in carries no remarks (mobile-group-leader-v1.json leaderSave).
        remarks: '',
      });
      continue;
    }
    inputs.push({
      participantId: report.participantId,
      groupId: report.groupId,
      ministry: values.ministry,
      bibleStudies: studies,
      hours: hours,
      ...creditPart,
      pioneerAux: values.pioneerAux,
      remarks: remarks,
      clear: empty,
      ...(report.updatedAt === undefined ? {} : { expectedUpdatedAt: report.updatedAt }),
    });
  }
  return { inputs: inputs, error: null };
}

/** Remarks as a text box gives them back: it turns the console's CRLF into LF. */
function remarksText(value) {
  return String(value).replace(/\r\n?/g, '\n').trim();
}

/** True when a report card still holds exactly the values that were loaded for it. */
export function reportUnchanged(report, values) {
  const studiesText = String(values.bibleStudies).trim();
  const studies = studiesText === '' ? 0 : Number(studiesText);
  const sameNumber = function (typed, loaded) {
    const typedText = String(typed ?? '').trim();
    const loadedText = String(loaded ?? '').trim();
    return typedText === '' || loadedText === ''
      ? typedText === loadedText
      : Number(typedText) === Number(loadedText);
  };
  return values.ministry === report.ministry
    && values.pioneerAux === report.pioneerAux
    && studies === report.bibleStudies
    && sameNumber(values.hours, report.hours)
    && (report.reportsCredit !== true || sameNumber(values.creditHours, report.creditHours))
    && remarksText(values.remarks) === remarksText(report.remarks);
}

/* ------------------------------------------------------------------ */
/* 2. Directory (+ add, and edit names and group)                     */
/* ------------------------------------------------------------------ */

async function renderDirectory(container, ctx, h) {
  const canWrite = hasScope(ctx, SCOPE_PARTICIPANTS_WRITE);
  const shell = sectionShell(
    h,
    'Directory',
    canWrite
      ? 'Active publishers in your groups. Add publishers or edit names and group here; contact details and history stay in WordPress.'
      : 'Active publishers in your groups. Contact details and history stay in WordPress.'
  );
  container.appendChild(shell.wrap);

  if (!hasScope(ctx, SECTION_READ_SCOPE.directory)) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'This device may not view the publisher directory.'));
    return;
  }

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const searchInput = document.createElement('input');
  searchInput.type = 'search';
  searchInput.placeholder = 'Search publishers';
  searchInput.setAttribute('aria-label', 'Search publishers');
  toolbar.appendChild(searchInput);
  let refreshButton = null;
  if (!hasTopbarRefresh(ctx)) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  shell.body.appendChild(toolbar);

  const groupFilter = document.createElement('select');
  groupFilter.setAttribute('aria-label', 'Filter by group');
  groupFilter.hidden = true;
  shell.body.appendChild(groupFilter);

  const countLine = h.status('p', 'clm-ops-message', '');
  shell.body.appendChild(countLine);
  const countAnnouncer = createStatusAnnouncer(countLine, STATUS_DEBOUNCE_MS);

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);

  let data = { groups: [], entries: [] };
  let hasLoaded = false;
  let loads = 0;
  let mounted = null;

  function buildList() {
    list.innerHTML = '';
    const fragment = document.createDocumentFragment();
    const emptyMessage = h.text('p', 'clm-ops-message', '');
    emptyMessage.hidden = true;
    fragment.appendChild(emptyMessage);
    const items = data.entries.map(function (entry) {
      const name = publisherName(entry);
      const card = document.createElement('div');
      card.className = 'clm-ops-card clm-ops-row';
      const info = document.createElement('div');
      info.className = 'clm-ops-row-info';
      info.appendChild(h.text('h3', 'clm-ops-card-title', name));
      info.appendChild(h.text('p', 'clm-ops-card-sub', groupLabel(data.groups, entry.groupId)));
      card.appendChild(info);
      if (canWrite) {
        const editButton = document.createElement('button');
        editButton.type = 'button';
        editButton.textContent = 'Edit';
        // Starts with the visible word; the name tells the buttons apart for VoiceOver.
        editButton.setAttribute('aria-label', 'Edit ' + name);
        editButton.addEventListener('click', function () {
          openParticipantDialog(h, ctx, shell, data.groups, entry, function () {
            load();
          });
        });
        card.appendChild(editButton);
      }
      fragment.appendChild(card);
      return {
        groupId: entry.groupId,
        nameLower: name.toLowerCase(),
        node: card,
      };
    });
    if (canWrite) {
      const addButton = document.createElement('button');
      addButton.type = 'button';
      addButton.textContent = 'Add publisher';
      addButton.className = 'clm-ops-primary';
      addButton.disabled = data.groups.length === 0;
      addButton.addEventListener('click', function () {
        openParticipantDialog(h, ctx, shell, data.groups, null, function () {
          load();
        });
      });
      fragment.appendChild(addButton);
    }
    list.appendChild(fragment);
    mounted = {
      items: items,
      emptyMessage: emptyMessage,
    };
  }

  function applyFilter(options) {
    if (!mounted) return;
    const query = searchInput.value.trim().toLowerCase();
    const groupId = groupFilter.hidden ? 0 : Number(groupFilter.value) || 0;
    let visibleCount = 0;
    mounted.items.forEach(function (item) {
      const visible = (groupId === 0 || item.groupId === groupId)
        && (!query || item.nameLower.indexOf(query) !== -1);
      const shouldHide = !visible;
      if (item.node.hidden !== shouldHide) item.node.hidden = shouldHide;
      if (visible) visibleCount += 1;
    });
    const countText = visibleCount === 1 ? '1 publisher' : visibleCount + ' publishers';
    if (options && options.debounceCount) {
      countAnnouncer.schedule(countText);
    } else {
      countAnnouncer.write(countText);
    }
    if (visibleCount === 0) {
      mounted.emptyMessage.textContent = 'Nobody matches. Try a different search or group filter.';
      mounted.emptyMessage.hidden = false;
    } else {
      mounted.emptyMessage.hidden = true;
      mounted.emptyMessage.textContent = '';
    }
  }

  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoaded ? paintedNodes(list) : null;
    const previousMounted = preserve && hasLoaded ? mounted : null;
    const selectedGroupId = groupFilter.hidden ? '0' : (groupFilter.value || '0');
    const current = ++loads;
    mounted = null;
    shell.clearError();
    list.innerHTML = '';
    list.appendChild(loadingRow(h, 'Loading directory…'));
    let raw;
    try {
      raw = await ctx.request('GET', '/participants', {});
    } catch (err) {
      if (current !== loads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        mounted = previousMounted;
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return;
      }
      countAnnouncer.cancel();
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Directory unavailable.', err, function () {
        return load();
      });
      return;
    }
    if (current !== loads) return;
    hasLoaded = true;
    data = normalizeDirectory(raw);
    groupFilter.innerHTML = '';
    if (data.groups.length > 1) {
      groupFilter.hidden = false;
      const allOption = document.createElement('option');
      allOption.value = '0';
      allOption.textContent = 'All groups';
      groupFilter.appendChild(allOption);
      data.groups.forEach(function (group) {
        const option = document.createElement('option');
        option.value = String(group.id);
        option.textContent = group.label;
        groupFilter.appendChild(option);
      });
      if (selectedGroupId !== '0' && data.groups.some(function (g) { return String(g.id) === selectedGroupId; })) {
        groupFilter.value = selectedGroupId;
      }
    } else {
      groupFilter.hidden = true;
    }
    buildList();
    applyFilter();
  }

  searchInput.addEventListener('input', function () {
    if (mounted) applyFilter({ debounceCount: true });
  });
  groupFilter.addEventListener('change', function () {
    if (mounted) applyFilter();
  });
  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      load();
    });
  }

  if (typeof ctx.registerReload === 'function') ctx.registerReload(load);

  await load();
}

function normalizeDirectory(raw) {
  const groups = [];
  if (raw && Array.isArray(raw.groups)) {
    raw.groups.forEach(function (group) {
      const id = Number(group && group.id);
      if (id > 0 && group.label !== undefined) {
        groups.push({ id: id, label: String(group.label) });
      }
    });
  }
  const entries = [];
  const rows = raw && Array.isArray(raw.participants) ? raw.participants : [];
  rows.forEach(function (row) {
    if (!row || !row.id) return;
    const groupId = Number(row.groupId);
    if (!(groupId > 0)) return;
    entries.push({
      id: String(row.id),
      groupId: groupId,
      firstName: row.firstName !== undefined && row.firstName !== null ? String(row.firstName) : '',
      lastName: row.lastName !== undefined && row.lastName !== null ? String(row.lastName) : '',
      displayName: row.displayName !== undefined && row.displayName !== null ? String(row.displayName) : '',
    });
  });
  return { groups: groups, entries: entries };
}

/**
 * Add or edit dialog. Adding sends exactly firstName, lastName, groupId and
 * gender (M/F, which must be chosen); editing sends exactly firstName, lastName
 * and groupId, as brother or sister is changed only in WordPress. Gated by
 * participants:write with a fail-closed re-check and a two-step confirm before
 * the request fires.
 */
function openParticipantDialog(h, ctx, shell, groups, entry, onSaved) {
  if (!hasScope(ctx, SCOPE_PARTICIPANTS_WRITE)) {
    shell.showError(new Error('This device may not change publishers.'));
    return;
  }
  const box = openOpsModalShell(h, entry ? 'Edit publisher' : 'Add publisher');
  const dialog = box.dialog;
  dialog.appendChild(h.text(
    'p',
    'clm-ops-description',
    entry ? EDIT_NAMES_AND_GROUP : ADD_PUBLISHER_FIELDS
  ));

  function splitName(display) {
    const parts = String(display || '').trim().split(/\s+/).filter(function (part) { return part !== ''; });
    if (parts.length === 0) return { first: '', last: '' };
    if (parts.length === 1) return { first: parts[0], last: '' };
    return { first: parts[0], last: parts.slice(1).join(' ') };
  }
  const initial = entry
    ? {
      first: entry.firstName.trim() || splitName(entry.displayName).first,
      last: entry.lastName.trim() || splitName(entry.displayName).last,
    }
    : { first: '', last: '' };

  const firstWrap = document.createElement('label');
  firstWrap.className = 'clm-ops-field';
  firstWrap.appendChild(h.text('span', 'clm-ops-field-label', 'First name'));
  const firstInput = document.createElement('input');
  firstInput.type = 'text';
  firstInput.value = initial.first;
  firstInput.maxLength = MAX_NAME;
  firstWrap.appendChild(firstInput);
  dialog.appendChild(firstWrap);

  const lastWrap = document.createElement('label');
  lastWrap.className = 'clm-ops-field';
  lastWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Last name'));
  const lastInput = document.createElement('input');
  lastInput.type = 'text';
  lastInput.value = initial.last;
  lastInput.maxLength = MAX_NAME;
  lastWrap.appendChild(lastInput);
  dialog.appendChild(lastWrap);

  const groupSelect = document.createElement('select');
  groups.forEach(function (group) {
    const option = document.createElement('option');
    option.value = String(group.id);
    option.textContent = group.label;
    groupSelect.appendChild(option);
  });
  if (entry) {
    groupSelect.value = String(entry.groupId);
  }
  dialog.appendChild(makeOpsField(h, 'Group', groupSelect));

  // Only when adding: brother or sister, with nothing preselected. Afterwards it
  // is changed only in WordPress.
  let brotherInput = null;
  let sisterInput = null;
  let genderGroup = null;
  if (!entry) {
    genderGroup = makeOpsFieldset(h, 'Brother or sister', {
      legendClassName: 'clm-ops-dialog-sub',
    });
    const choices = [
      ['M', 'Brother \u2014 can be given every kind of part'],
      ['F', 'Sister \u2014 not given parts for brothers only'],
    ].map(function (choice) {
      const wrap = document.createElement('label');
      wrap.className = 'clm-ops-check';
      const radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'clm-ops-gender-new';
      radio.value = choice[0];
      wrap.appendChild(radio);
      wrap.appendChild(h.text('span', 'clm-ops-check-label', choice[1]));
      genderGroup.appendChild(wrap);
      return radio;
    });
    dialog.appendChild(genderGroup);
    brotherInput = choices[0];
    sisterInput = choices[1];
  }

  dialog.appendChild(box.errBox);

  let closeModal = null;
  function close() {
    if (closeModal) closeModal();
  }

  const saveButton = confirmButton(entry ? 'Save changes' : 'Add publisher', 'Confirm', function () {
    submit();
  }, { back: entry ? 'Don’t save' : 'Don’t add' });
  saveButton.classList.add('clm-ops-primary');
  const cancelButton = document.createElement('button');
  cancelButton.type = 'button';
  cancelButton.textContent = 'Cancel';
  cancelButton.addEventListener('click', close);
  box.lockWhileSaving(saveButton);
  box.lockWhileSaving(cancelButton);
  dialog.appendChild(saveButton);
  dialog.appendChild(cancelButton);

  function submit() {
    box.showError('');
    const firstName = firstInput.value.trim();
    const lastName = lastInput.value.trim();
    const groupId = Number(groupSelect.value);
    const gender = brotherInput && brotherInput.checked ? 'M' : (sisterInput && sisterInput.checked ? 'F' : '');
    if (firstName === '' || firstName.length > MAX_NAME) {
      box.showError('Enter a first name.', firstInput);
      return;
    }
    if (lastName === '' || lastName.length > MAX_NAME) {
      box.showError('Enter a last name.', lastInput);
      return;
    }
    if (!(groupId > 0)) {
      box.showError('Choose the publisher\u2019s group.', groupSelect);
      return;
    }
    if (!entry && gender === '') {
      box.showError('Choose brother or sister.', genderGroup);
      return;
    }
    if (!hasScope(ctx, SCOPE_PARTICIPANTS_WRITE)) {
      box.showError('This device is no longer allowed to change publishers.');
      return;
    }
    box.setSaving(true);
    // An edit never sends gender, so brother or sister can't be changed here.
    const promise = entry
      ? ctx.request('PATCH', '/participants/' + encodeURIComponent(entry.id), {
        body: { firstName: firstName, lastName: lastName, groupId: groupId },
      })
      : ctx.request('POST', '/participants', {
        body: { firstName: firstName, lastName: lastName, groupId: groupId, gender: gender },
      });
    promise.then(function (result) {
      const saved = result && result.participant ? result.participant : null;
      const label = saved && saved.displayName ? String(saved.displayName) : (firstName + ' ' + lastName);
      close();
      h.showMessage(entry ? ('Saved ' + label + '.') : ('Added ' + label + '.'), 'success');
      onSaved();
    }).catch(function (err) {
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  closeModal = mountOverlayModal(box.overlay, firstInput, function () { return !box.isSaving(); });
}

/* ------------------------------------------------------------------ */
/* 3. Emergency info                                                   */
/* ------------------------------------------------------------------ */

function emergencyGroupLabel(groups, groupId) {
  const id = Number(groupId);
  for (let i = 0; i < groups.length; i += 1) {
    if (Number(groups[i].id) === id) {
      return groups[i].label ? String(groups[i].label) : 'Group ' + id;
    }
  }
  return id > 0 ? 'Group ' + id : '';
}

function emergencyAddressEmpty() {
  return {
    line1: '',
    line2: '',
    unit: '',
    suburb: '',
    city: '',
    province: '',
    postalCode: '',
    country: '',
    latitude: null,
    longitude: null,
  };
}

// The server's limits (contracts/fixtures/mobile-emergency-management-v1.json, "limits").
const EMERGENCY_FAMILY_NAME_MAX = 140;
const EMERGENCY_FAMILY_NOTES_MAX = 1000;
const EMERGENCY_RELATIONSHIP_MAX = 80;
const EMERGENCY_INVITE_LABEL_MAX = 120;
const EMERGENCY_INVITE_MAX_USES = 10;

const EMERGENCY_ADDRESS_TEXT_KEYS = ['line1', 'line2', 'unit', 'suburb', 'city', 'province', 'postalCode', 'country'];

function emergencyCoordinate(value) {
  if (typeof value === 'number') return Number.isFinite(value) ? value : null;
  if (typeof value === 'string' && value.trim() !== '') {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
  }
  return null;
}

function normalizeEmergencyAddress(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  // The server takes latitude and longitude only as a pair: both numbers, or both null.
  let latitude = emergencyCoordinate(src.latitude);
  let longitude = emergencyCoordinate(src.longitude);
  if (latitude === null || longitude === null) {
    latitude = null;
    longitude = null;
  }
  return {
    line1: src.line1 ? String(src.line1) : '',
    line2: src.line2 ? String(src.line2) : '',
    unit: src.unit ? String(src.unit) : '',
    suburb: src.suburb ? String(src.suburb) : '',
    city: src.city ? String(src.city) : '',
    province: src.province ? String(src.province) : '',
    postalCode: src.postalCode ? String(src.postalCode) : '',
    country: src.country ? String(src.country) : '',
    latitude: latitude,
    longitude: longitude,
  };
}

function emergencyText(value) {
  return value === undefined || value === null ? '' : String(value).trim();
}

/**
 * Build the "payload" of PUT /emergency-families/{id}/record from what was typed (values, in
 * the same shape as the payload) and the record as it was revealed (revealedPayload, or null
 * for a new record). The editor has no fields for an address's latitude and longitude, so
 * they are sent back as revealed. Leaving them out would make the server erase them.
 */
export function emergencyRecordPayload(values, revealedPayload) {
  const typed = values && typeof values === 'object' ? values : {};
  const revealed = revealedPayload && typeof revealedPayload === 'object' ? revealedPayload : {};
  function address(key) {
    const typedAddress = typed[key] && typeof typed[key] === 'object' ? typed[key] : {};
    const kept = normalizeEmergencyAddress(revealed[key]);
    const out = {};
    EMERGENCY_ADDRESS_TEXT_KEYS.forEach(function (name) {
      out[name] = emergencyText(typedAddress[name]);
    });
    out.latitude = kept.latitude;
    out.longitude = kept.longitude;
    return out;
  }
  return {
    contactName: emergencyText(typed.contactName),
    contactPhone: emergencyText(typed.contactPhone),
    contactEmail: emergencyText(typed.contactEmail),
    currentAddress: address('currentAddress'),
    emergencyContactName: emergencyText(typed.emergencyContactName),
    emergencyContactRelationship: emergencyText(typed.emergencyContactRelationship),
    emergencyContactPhone: emergencyText(typed.emergencyContactPhone),
    emergencyContactEmail: emergencyText(typed.emergencyContactEmail),
    emergencyAddress: address('emergencyAddress'),
    additionalNotes: emergencyText(typed.additionalNotes),
  };
}

/**
 * Build the body of POST /emergency-families/{id}/invites. expiresOn is a date input's value
 * (YYYY-MM-DD, or empty for the server's default) and maxUses is kept within the server's 1-10.
 */
export function emergencyInviteBody(label, expiresOn, maxUses) {
  let uses = Math.floor(Number(maxUses));
  if (!Number.isFinite(uses) || uses < 1) uses = 1;
  if (uses > EMERGENCY_INVITE_MAX_USES) uses = EMERGENCY_INVITE_MAX_USES;
  const body = { label: emergencyText(label), maxUses: uses };
  const expires = emergencyText(expiresOn);
  if (/^\d{4}-\d{2}-\d{2}$/.test(expires)) body.expiresAt = expires;
  return body;
}

/** Today's date on this device as YYYY-MM-DD, for a date input's min. */
function emergencyTodayIso() {
  const now = new Date();
  const month = String(now.getMonth() + 1);
  const day = String(now.getDate());
  return now.getFullYear() + '-' + (month.length < 2 ? '0' + month : month) + '-' + (day.length < 2 ? '0' + day : day);
}

/** The title of a deletion request: its family's name, or "Family" when it has none. */
export function emergencyDeletionRequestTitle(families, familyId) {
  if (familyId === null || familyId === undefined || familyId === '') return 'Family';
  const match = (Array.isArray(families) ? families : []).find(function (f) {
    return f && String(f.id) === String(familyId);
  });
  return match && match.name ? String(match.name) : 'Family';
}

function emergencyFieldInput(h, labelText, initialValue, options) {
  const opts = options || {};
  const wrap = document.createElement('label');
  wrap.className = 'clm-ops-field';
  wrap.appendChild(h.text('span', 'clm-ops-field-label', labelText));
  const control = document.createElement(opts.multiline ? 'textarea' : 'input');
  if (!opts.multiline) {
    control.type = opts.type || 'text';
  } else {
    control.rows = opts.rows || 3;
  }
  control.value = initialValue !== undefined && initialValue !== null ? String(initialValue) : '';
  if (opts.placeholder) control.placeholder = opts.placeholder;
  if (opts.maxLength) control.maxLength = opts.maxLength;
  if (opts.min !== undefined) control.min = String(opts.min);
  if (opts.max !== undefined) control.max = String(opts.max);
  wrap.appendChild(control);
  return { wrap: wrap, control: control };
}

const EMERGENCY_PHONE_NUMBER_RUN = /\+?[0-9][0-9 \u00A0().-]*/g;
const EMERGENCY_MIN_PHONE_DIGITS = 3;
const EMERGENCY_MAX_PHONE_DIGITS = 20;

/**
 * Extracts the first dialable phone number from free-form text using the same
 * digit and leading-+ rules as Android's EmergencyScreen.dialableNumber.
 */
export function dialableNumber(typed) {
  if (typeof typed !== 'string' || !typed) return null;
  const matches = typed.match(EMERGENCY_PHONE_NUMBER_RUN);
  if (!matches) return null;
  for (let i = 0; i < matches.length; i += 1) {
    const cleaned = matches[i].replace(/[^+0-9]/g, '');
    const digitCount = cleaned.replace(/[^0-9]/g, '').length;
    if (digitCount >= EMERGENCY_MIN_PHONE_DIGITS && digitCount <= EMERGENCY_MAX_PHONE_DIGITS) {
      return cleaned;
    }
  }
  return null;
}

function renderEmergencyContactBlock(h, heading, contact) {
  const block = document.createElement('div');
  block.className = 'clm-ops-contact-block';
  block.appendChild(h.text('h4', 'clm-ops-dialog-sub', heading));

  const nameText = contact && contact.name ? String(contact.name).trim() : '';
  const relText = contact && contact.relationship ? String(contact.relationship).trim() : '';
  const phoneText = contact && contact.phone ? String(contact.phone).trim() : '';

  if (nameText) {
    block.appendChild(h.text('p', 'clm-ops-message', relText ? (nameText + ' (' + relText + ')') : nameText));
  } else if (relText) {
    block.appendChild(h.text('p', 'clm-ops-message', relText));
  }

  if (phoneText) {
    block.appendChild(h.text('p', 'clm-ops-message', phoneText));
    const dialable = dialableNumber(phoneText);
    if (dialable) {
      const callLink = document.createElement('a');
      callLink.className = 'clm-button clm-ops-call-button';
      callLink.setAttribute('href', 'tel:' + dialable);
      callLink.textContent = 'Call ' + (nameText || phoneText);
      block.appendChild(callLink);
    }
  }
  return block;
}

function openEmergencyContactsDialog(h, ctx, family) {
  const title = family && family.name ? String(family.name) : 'Family';
  const box = openOpsModalShell(h, title + ' \u2014 Contacts');
  const body = document.createElement('div');
  body.className = 'clm-ops-contact-body';
  box.dialog.appendChild(body);

  const closeButton = document.createElement('button');
  closeButton.type = 'button';
  closeButton.textContent = 'Close';
  let closeModal = null;
  let closed = false;
  let loading = false;
  let requestGeneration = 0;

  function close() {
    closed = true;
    if (closeModal) closeModal();
  }
  closeButton.addEventListener('click', close);
  box.dialog.appendChild(closeButton);

  closeModal = mountOverlayModal(
    box.overlay,
    closeButton,
    function () { return true; },
    function () { closed = true; }
  );

  function renderContacts(data) {
    body.replaceChildren();
    const hh = data && data.household;
    const ec = data && data.emergency;
    if (!hh && !ec) {
      body.appendChild(h.text('p', 'clm-ops-message', 'No emergency contacts are on file for this family.'));
      return;
    }
    if (hh) {
      body.appendChild(renderEmergencyContactBlock(h, 'Family contact', hh));
    }
    if (ec) {
      body.appendChild(renderEmergencyContactBlock(h, 'Emergency contact', ec));
    }
    if (data && data.updatedAt) {
      const rawUpdated = String(data.updatedAt);
      const formattedUpdated = h.formatWordPressUtcTime(rawUpdated) || rawUpdated;
      body.appendChild(h.text('p', 'clm-ops-note', 'Updated ' + formattedUpdated));
    }
  }

  function loadContacts() {
    if (closed || loading) return;
    loading = true;
    requestGeneration += 1;
    const gen = requestGeneration;
    body.replaceChildren();
    body.appendChild(loadingRow(h, 'Loading emergency contacts\u2026'));

    ctx.request('GET', '/emergency-families/' + encodeURIComponent(family.id) + '/contacts', {})
      .then(function (data) {
        if (closed || !box.overlay.isConnected || gen !== requestGeneration) return;
        loading = false;
        renderContacts(data);
      })
      .catch(function (err) {
        if (closed || !box.overlay.isConnected || gen !== requestGeneration) return;
        loading = false;
        body.replaceChildren();
        const errEl = h.text('p', 'clm-ops-error', errorText(err));
        errEl.setAttribute('role', 'alert');
        body.appendChild(errEl);

        const retryButton = document.createElement('button');
        retryButton.type = 'button';
        retryButton.className = 'clm-load-error-retry';
        retryButton.textContent = 'Try again';
        retryButton.addEventListener('click', function () {
          if (closed || loading || retryButton.disabled) return;
          retryButton.disabled = true;
          if (document.activeElement === retryButton && typeof closeButton.focus === 'function') {
            closeButton.focus();
          }
          loadContacts();
        });
        body.appendChild(retryButton);
      });
  }

  loadContacts();
}

/**
 * Adds a family or changes one (existingDetail, with its notes). It saves to the routes under
 * basePath: /families from the Families section, /emergency-families from Emergency.
 * onNewer: the editor was closed after WordPress said that the family was changed since.
 */
function openFamilyEditor(h, ctx, basePath, groups, loadParticipants, existingDetail, onSaved, onNewer) {
  const isEdit = Boolean(existingDetail && existingDetail.id);
  const box = openOpsModalShell(h, isEdit ? 'Edit family' : 'Add family');
  const dialog = box.dialog;

  const nameField = emergencyFieldInput(h, 'Family name', isEdit ? existingDetail.name : '', { maxLength: EMERGENCY_FAMILY_NAME_MAX });
  dialog.appendChild(nameField.wrap);

  const initialGroupId = isEdit ? Number(existingDetail.groupId) : (groups.length > 0 ? Number(groups[0].id) : 0);
  const groupWrap = document.createElement('label');
  groupWrap.className = 'clm-ops-field';
  groupWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Field service group'));
  const groupSelect = document.createElement('select');
  groups.forEach(function (g) {
    const opt = document.createElement('option');
    opt.value = String(g.id);
    opt.textContent = g.label ? String(g.label) : 'Group ' + g.id;
    groupSelect.appendChild(opt);
  });
  if (initialGroupId > 0) {
    groupSelect.value = String(initialGroupId);
  }
  groupWrap.appendChild(groupSelect);
  dialog.appendChild(groupWrap);

  const notesField = emergencyFieldInput(h, 'Notes (optional)', isEdit ? (existingDetail.notes || '') : '', { multiline: true, rows: 2, maxLength: EMERGENCY_FAMILY_NOTES_MAX });
  dialog.appendChild(notesField.wrap);

  const membersFieldset = makeOpsFieldset(h, 'Family members', {
    legendClassName: 'clm-ops-dialog-sub',
  });
  const membersWrap = document.createElement('div');
  membersWrap.appendChild(loadingRow(h, 'Loading publishers\u2026'));
  membersFieldset.appendChild(membersWrap);
  dialog.appendChild(membersFieldset);

  const memberState = new Map();
  // Members of this family who have left or are no longer active (current is false).
  const notCurrent = new Set();
  if (isEdit && Array.isArray(existingDetail.members)) {
    existingDetail.members.forEach(function (m) {
      if (m.current === false) notCurrent.add(String(m.participantId));
      memberState.set(String(m.participantId), {
        checked: true,
        relationship: m.relationship ? String(m.relationship) : 'member',
        isPrimaryContact: m.isPrimaryContact === true,
        canReportForFamily: m.canReportForFamily === true,
      });
    });
  }

  let loadedParticipants = [];
  function renderMembersForGroup() {
    membersWrap.replaceChildren();
    const gid = Number(groupSelect.value) || 0;
    const matching = loadedParticipants.filter(function (p) {
      return gid <= 0 || Number(p.groupId) === gid || memberState.has(String(p.id));
    });
    if (matching.length === 0) {
      membersWrap.appendChild(h.text('p', 'clm-ops-note', 'No publishers in this group.'));
      return;
    }
    const primaryCheckboxes = new Map();
    matching.forEach(function (p) {
      const pid = String(p.id);
      const current = memberState.get(pid) || {
        checked: false,
        relationship: 'member',
        isPrimaryContact: false,
        canReportForFamily: false,
      };
      const row = document.createElement('div');
      row.className = 'clm-ops-card';

      const checkWrap = document.createElement('label');
      checkWrap.className = 'clm-ops-check';
      const cb = document.createElement('input');
      cb.type = 'checkbox';
      cb.checked = current.checked;
      checkWrap.appendChild(cb);
      const memberName = String(p.lastName || '') + (p.firstName ? ', ' + String(p.firstName) : '');
      let labelName = memberName;
      if (notCurrent.has(pid)) labelName += ' (no longer current)';
      else if (p.active === false) labelName += ' (Inactive)';
      checkWrap.appendChild(h.text('span', 'clm-ops-check-label', labelName));
      row.appendChild(checkWrap);

      const detailBox = makeOpsFieldset(h, memberName.trim() || 'Member', {
        className: 'clm-ops-member-details',
        // His name stands right above, beside the tick box.
        legendClassName: 'clm-sr-only',
      });
      detailBox.hidden = !current.checked;

      const relField = emergencyFieldInput(h, 'Relationship', current.relationship || 'member', { maxLength: EMERGENCY_RELATIONSHIP_MAX });
      relField.control.addEventListener('input', function () {
        const entry = memberState.get(pid) || current;
        entry.relationship = relField.control.value;
        memberState.set(pid, entry);
      });
      detailBox.appendChild(relField.wrap);

      const primaryWrap = document.createElement('label');
      primaryWrap.className = 'clm-ops-check';
      const primaryCb = document.createElement('input');
      primaryCb.type = 'checkbox';
      primaryCb.checked = current.isPrimaryContact;
      primaryCheckboxes.set(pid, primaryCb);
      primaryCb.addEventListener('change', function () {
        if (primaryCb.checked) {
          memberState.forEach(function (st, otherId) {
            if (otherId !== pid) st.isPrimaryContact = false;
          });
          primaryCheckboxes.forEach(function (otherCb, otherId) {
            if (otherId !== pid) otherCb.checked = false;
          });
        }
        const entry = memberState.get(pid) || current;
        entry.isPrimaryContact = primaryCb.checked;
        memberState.set(pid, entry);
      });
      primaryWrap.appendChild(primaryCb);
      primaryWrap.appendChild(h.text('span', 'clm-ops-check-label', 'Primary contact'));
      detailBox.appendChild(primaryWrap);

      const reportWrap = document.createElement('label');
      reportWrap.className = 'clm-ops-check';
      const reportCb = document.createElement('input');
      reportCb.type = 'checkbox';
      reportCb.checked = current.canReportForFamily;
      reportCb.addEventListener('change', function () {
        const entry = memberState.get(pid) || current;
        entry.canReportForFamily = reportCb.checked;
        memberState.set(pid, entry);
      });
      reportWrap.appendChild(reportCb);
      reportWrap.appendChild(h.text('span', 'clm-ops-check-label', 'Can send reports'));
      detailBox.appendChild(reportWrap);

      cb.addEventListener('change', function () {
        const entry = memberState.get(pid) || current;
        entry.checked = cb.checked;
        if (!cb.checked) {
          entry.isPrimaryContact = false;
          primaryCb.checked = false;
        }
        memberState.set(pid, entry);
        detailBox.hidden = !cb.checked;
      });

      row.appendChild(detailBox);
      membersWrap.appendChild(row);
    });
  }

  groupSelect.addEventListener('change', renderMembersForGroup);

  dialog.appendChild(box.errBox);

  let closeModal = null;
  // WordPress has a newer version than the one shown here, so what is behind must be read again.
  let newer = false;
  function closed() {
    if (newer && onNewer) onNewer();
    newer = false;
  }
  function close() {
    if (closeModal) closeModal();
    closed();
  }

  const saveButton = confirmButton(isEdit ? 'Save family' : 'Create family', 'Confirm', submit, { back: isEdit ? 'Don’t save' : 'Don’t create' });
  saveButton.classList.add('clm-ops-primary');
  const cancelButton = document.createElement('button');
  cancelButton.type = 'button';
  cancelButton.textContent = 'Cancel';
  cancelButton.addEventListener('click', close);
  box.lockWhileSaving(saveButton);
  box.lockWhileSaving(cancelButton);
  dialog.appendChild(saveButton);
  dialog.appendChild(cancelButton);

  function submit() {
    box.showError('');
    const name = nameField.control.value.trim();
    const groupId = Number(groupSelect.value) || 0;
    if (name === '') {
      box.showError('Enter a family name.', nameField.control);
      return;
    }
    if (!(groupId > 0)) {
      box.showError('Choose a group.', groupSelect);
      return;
    }
    const members = [];
    memberState.forEach(function (st, pid) {
      if (st.checked) {
        members.push({
          participantId: pid,
          relationship: (st.relationship || '').trim() || 'member',
          isPrimaryContact: st.isPrimaryContact === true,
          canReportForFamily: st.canReportForFamily === true,
        });
      }
    });
    box.setSaving(true);
    const path = isEdit ? basePath + '/' + encodeURIComponent(existingDetail.id) : basePath;
    const method = isEdit ? 'PATCH' : 'POST';
    ctx.request(method, path, {
      body: {
        groupId: groupId,
        name: name,
        notes: notesField.control.value.trim(),
        members: members,
        ...(isEdit ? { expectedUpdatedAt: existingDetail.updatedAt } : {}),
      },
    }).then(function (saved) {
      close();
      h.showMessage(isEdit ? 'Updated ' + name + '.' : 'Created ' + name + '.', 'success');
      onSaved(saved);
    }).catch(function (err) {
      box.setSaving(false);
      newer = isStaleRow(err);
      box.showError(errorText(err));
    });
  }

  closeModal = mountOverlayModal(box.overlay, nameField.control, function () { return !box.isSaving(); }, closed);

  loadParticipants().then(function (list) {
    loadedParticipants = list.slice();
    // A member the list leaves out stays in view, or saving would keep them unseen.
    const listed = new Set(list.map(function (p) { return String(p.id); }));
    (isEdit && Array.isArray(existingDetail.members) ? existingDetail.members : []).forEach(function (m) {
      if (listed.has(String(m.participantId))) return;
      loadedParticipants.push({
        id: m.participantId,
        groupId: existingDetail.groupId,
        firstName: m.firstName,
        lastName: m.lastName,
      });
    });
    renderMembersForGroup();
  }).catch(function (err) {
    membersWrap.replaceChildren();
    membersWrap.appendChild(h.text('p', 'clm-ops-error', errorText(err)));
  });
}

/** onNewer: the editor was closed after WordPress said that the details were changed since. */
function openEmergencyRecordEditor(h, ctx, familyId, existingRevealed, onSaved, onNewer) {
  const box = openOpsModalShell(h, existingRevealed ? 'Emergency record' : 'Add emergency record');
  const dialog = box.dialog;

  const payload = existingRevealed && existingRevealed.payload ? existingRevealed.payload : {};
  const curAddr = normalizeEmergencyAddress(payload.currentAddress || emergencyAddressEmpty());
  const emgAddr = normalizeEmergencyAddress(payload.emergencyAddress || emergencyAddressEmpty());
  const immutableConsent = Boolean(
    existingRevealed &&
    (existingRevealed.source === 'public_form' || (existingRevealed.consentHash !== null && existingRevealed.consentHash !== undefined))
  );

  if (immutableConsent) {
    dialog.appendChild(h.text(
      'p',
      'clm-ops-note',
      'The family submitted this record itself, with its consent, so it cannot be changed here. Delete it first, or send a new family invite for corrections.'
    ));
  }

  dialog.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Family contact'));
  const contactName = emergencyFieldInput(h, 'Contact name *', payload.contactName || '');
  const contactPhone = emergencyFieldInput(h, 'Contact phone *', payload.contactPhone || '');
  const contactEmail = emergencyFieldInput(h, 'Contact email', payload.contactEmail || '');
  dialog.appendChild(contactName.wrap);
  dialog.appendChild(contactPhone.wrap);
  dialog.appendChild(contactEmail.wrap);

  dialog.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Current address'));
  const curFields = {
    line1: emergencyFieldInput(h, 'Street address *', curAddr.line1),
    line2: emergencyFieldInput(h, 'Address line 2', curAddr.line2),
    unit: emergencyFieldInput(h, 'Unit / complex', curAddr.unit),
    suburb: emergencyFieldInput(h, 'Suburb', curAddr.suburb),
    city: emergencyFieldInput(h, 'City *', curAddr.city),
    province: emergencyFieldInput(h, 'Province / state', curAddr.province),
    postalCode: emergencyFieldInput(h, 'Postal code', curAddr.postalCode),
    country: emergencyFieldInput(h, 'Country *', curAddr.country),
  };
  Object.keys(curFields).forEach(function (k) { dialog.appendChild(curFields[k].wrap); });

  dialog.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Emergency contact'));
  const emgName = emergencyFieldInput(h, 'Emergency contact name *', payload.emergencyContactName || '');
  const emgRel = emergencyFieldInput(h, 'Relationship', payload.emergencyContactRelationship || '');
  const emgPhone = emergencyFieldInput(h, 'Emergency contact phone *', payload.emergencyContactPhone || '');
  const emgEmail = emergencyFieldInput(h, 'Emergency contact email', payload.emergencyContactEmail || '');
  dialog.appendChild(emgName.wrap);
  dialog.appendChild(emgRel.wrap);
  dialog.appendChild(emgPhone.wrap);
  dialog.appendChild(emgEmail.wrap);

  dialog.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Emergency contact address'));
  const emgFields = {
    line1: emergencyFieldInput(h, 'Emergency street address *', emgAddr.line1),
    line2: emergencyFieldInput(h, 'Emergency address line 2', emgAddr.line2),
    unit: emergencyFieldInput(h, 'Emergency unit / complex', emgAddr.unit),
    suburb: emergencyFieldInput(h, 'Emergency suburb', emgAddr.suburb),
    city: emergencyFieldInput(h, 'Emergency city *', emgAddr.city),
    province: emergencyFieldInput(h, 'Emergency province / state', emgAddr.province),
    postalCode: emergencyFieldInput(h, 'Emergency postal code', emgAddr.postalCode),
    country: emergencyFieldInput(h, 'Emergency country *', emgAddr.country),
  };
  Object.keys(emgFields).forEach(function (k) { dialog.appendChild(emgFields[k].wrap); });

  const notes = emergencyFieldInput(h, 'Additional notes', payload.additionalNotes || '', { multiline: true, rows: 3 });
  dialog.appendChild(notes.wrap);

  dialog.appendChild(box.errBox);

  let closeModal = null;
  // WordPress has a newer version than the one shown here, so what is behind must be read again.
  let newer = false;
  function closed() {
    if (newer && onNewer) onNewer();
    newer = false;
  }
  function close() {
    if (closeModal) closeModal();
    closed();
  }

  let saveButton = null;
  if (!immutableConsent) {
    saveButton = confirmButton('Save record', 'Confirm save', submit);
    saveButton.classList.add('clm-ops-primary');
    box.lockWhileSaving(saveButton);
    dialog.appendChild(saveButton);
  }
  const cancelButton = document.createElement('button');
  cancelButton.type = 'button';
  cancelButton.textContent = immutableConsent ? 'Close' : 'Cancel';
  cancelButton.addEventListener('click', close);
  box.lockWhileSaving(cancelButton);
  dialog.appendChild(cancelButton);

  function readAddr(fields) {
    const out = {};
    EMERGENCY_ADDRESS_TEXT_KEYS.forEach(function (name) {
      out[name] = fields[name].control.value;
    });
    return out;
  }

  function submit() {
    box.showError('');
    // Coordinates are not shown here; emergencyRecordPayload sends them back as revealed.
    const bodyPayload = emergencyRecordPayload({
      contactName: contactName.control.value,
      contactPhone: contactPhone.control.value,
      contactEmail: contactEmail.control.value,
      currentAddress: readAddr(curFields),
      emergencyContactName: emgName.control.value,
      emergencyContactRelationship: emgRel.control.value,
      emergencyContactPhone: emgPhone.control.value,
      emergencyContactEmail: emgEmail.control.value,
      emergencyAddress: readAddr(emgFields),
      additionalNotes: notes.control.value,
    }, payload);
    if (
      bodyPayload.contactName === '' ||
      bodyPayload.contactPhone === '' ||
      bodyPayload.currentAddress.line1 === '' ||
      bodyPayload.currentAddress.city === '' ||
      bodyPayload.currentAddress.country === '' ||
      bodyPayload.emergencyContactName === '' ||
      bodyPayload.emergencyContactPhone === '' ||
      bodyPayload.emergencyAddress.line1 === '' ||
      bodyPayload.emergencyAddress.city === '' ||
      bodyPayload.emergencyAddress.country === ''
    ) {
      box.showError('Fill in every required (*) contact and address field.');
      return;
    }
    box.setSaving(true);
    ctx.request('PUT', '/emergency-families/' + encodeURIComponent(familyId) + '/record', {
      // The family can have saved newer details on a phone since; WordPress then refuses this.
      body: { payload: bodyPayload, expectedUpdatedAt: existingRevealed ? existingRevealed.updatedAt : null },
    }).then(function () {
      close();
      h.showMessage('Saved emergency record.', 'success');
      onSaved();
    }).catch(function (err) {
      box.setSaving(false);
      newer = isStaleRow(err);
      box.showError(errorText(err));
    });
  }

  closeModal = mountOverlayModal(box.overlay, contactName.control, function () { return !box.isSaving(); }, closed);
}

function openEmergencyFamilyDetail(h, ctx, groups, loadParticipants, familySummary, onChanged) {
  const box = openOpsModalShell(h, familySummary.name ? String(familySummary.name) : 'Family');
  box.dialog.appendChild(box.errBox);

  const content = document.createElement('div');
  box.dialog.appendChild(content);

  const closeButton = document.createElement('button');
  closeButton.type = 'button';
  closeButton.textContent = 'Close';
  let closeModal = null;
  function close() {
    if (closeModal) closeModal();
  }
  closeButton.addEventListener('click', close);
  box.lockWhileSaving(closeButton);
  box.dialog.appendChild(closeButton);

  closeModal = mountOverlayModal(box.overlay, closeButton, function () { return !box.isSaving(); });

  let lastCreatedInvite = null;

  function renderCreatedInviteBanner(wrap) {
    wrap.replaceChildren();
    if (!lastCreatedInvite || !lastCreatedInvite.link) return;
    wrap.appendChild(h.text('p', 'clm-ops-note', 'Invite link: ' + String(lastCreatedInvite.link)));
    if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      const copyBtn = document.createElement('button');
      copyBtn.type = 'button';
      copyBtn.textContent = 'Copy link';
      copyBtn.addEventListener('click', function () {
        navigator.clipboard.writeText(String(lastCreatedInvite.link)).then(function () {
          h.showMessage('Copied invite link.', 'success');
        });
      });
      wrap.appendChild(copyBtn);
    }
  }

  function renderDetail(detail) {
    content.replaceChildren();
    const gLabel = emergencyGroupLabel(groups, detail.groupId);
    if (gLabel) {
      content.appendChild(h.text('p', 'clm-ops-badge', gLabel));
    }
    if (detail.notes) {
      content.appendChild(h.text('p', 'clm-ops-message', String(detail.notes)));
    }

    content.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Members'));
    const members = Array.isArray(detail.members) ? detail.members : [];
    if (members.length === 0) {
      content.appendChild(h.text('p', 'clm-ops-note', 'No members linked.'));
    } else {
      members.forEach(function (m) {
        let line = String(m.firstName || '') + ' ' + String(m.lastName || '');
        if (m.relationship) line += ' \u2014 ' + String(m.relationship);
        if (m.isPrimaryContact) line += ' [Primary]';
        if (m.canReportForFamily) line += ' [Can send reports]';
        content.appendChild(h.text('p', 'clm-ops-message', line.trim()));
      });
    }

    const famActions = document.createElement('div');
    famActions.className = 'clm-ops-toolbar';
    const editFamBtn = document.createElement('button');
    editFamBtn.type = 'button';
    editFamBtn.textContent = 'Edit family';
    editFamBtn.addEventListener('click', function () {
      openFamilyEditor(h, ctx, '/emergency-families', groups, loadParticipants, detail, function () {
        loadDetail();
        onChanged();
      }, loadDetail);
    });
    famActions.appendChild(editFamBtn);

    const delFamBtn = confirmButton('Delete family', 'Delete the family, its record and invitations', function () {
      box.showError('');
      box.setSaving(true);
      ctx.request('POST', '/emergency-families/' + encodeURIComponent(detail.id) + '/delete', {})
        .then(function () {
          close();
          h.showMessage('Deleted ' + String(detail.name || 'the family') + '.', 'success');
          onChanged();
        })
        .catch(function (err) {
          box.setSaving(false);
          box.showError(errorText(err));
        });
    });
    famActions.appendChild(delFamBtn);
    content.appendChild(famActions);

    content.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Encrypted record'));
    const recActions = document.createElement('div');
    recActions.className = 'clm-ops-toolbar';
    if (detail.record && detail.record.id) {
      content.appendChild(h.text(
        'p',
        'clm-ops-note',
        'On file (' + String(detail.record.source || 'record') + ', updated ' + String(detail.record.updatedAt || '') + ').'
      ));
      const viewRecBtn = document.createElement('button');
      viewRecBtn.type = 'button';
      viewRecBtn.textContent = 'View / Edit record';
      viewRecBtn.addEventListener('click', function () {
        box.showError('');
        viewRecBtn.disabled = true;
        ctx.request('GET', '/emergency-records/' + encodeURIComponent(detail.record.id), {})
          .then(function (revealed) {
            viewRecBtn.disabled = false;
            openEmergencyRecordEditor(h, ctx, detail.id, revealed, function () {
              loadDetail();
              onChanged();
            }, loadDetail);
          })
          .catch(function (err) {
            viewRecBtn.disabled = false;
            box.showError(errorText(err));
          });
      });
      recActions.appendChild(viewRecBtn);

      const delRecBtn = confirmButton('Delete record', 'Confirm delete record', function () {
        box.showError('');
        delRecBtn.disabled = true;
        ctx.request('POST', '/emergency-records/' + encodeURIComponent(detail.record.id) + '/delete', {})
          .then(function () {
            h.showMessage('Deleted emergency record.', 'success');
            loadDetail();
            onChanged();
          })
          .catch(function (err) {
            delRecBtn.disabled = false;
            box.showError(errorText(err));
          });
      });
      recActions.appendChild(delRecBtn);
    } else {
      content.appendChild(h.text('p', 'clm-ops-note', 'No emergency record on file yet.'));
      const addRecBtn = document.createElement('button');
      addRecBtn.type = 'button';
      addRecBtn.className = 'clm-ops-primary';
      addRecBtn.textContent = 'Add record';
      addRecBtn.addEventListener('click', function () {
        openEmergencyRecordEditor(h, ctx, detail.id, null, function () {
          loadDetail();
          onChanged();
        }, loadDetail);
      });
      recActions.appendChild(addRecBtn);
    }
    content.appendChild(recActions);

    content.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Family invites'));
    const invLabel = emergencyFieldInput(h, 'Invite label (optional)', '', { maxLength: EMERGENCY_INVITE_LABEL_MAX });
    // The server takes a plain date (YYYY-MM-DD), which is what a date input gives.
    const invExpires = emergencyFieldInput(h, 'Expires on (optional)', '', { type: 'date', min: emergencyTodayIso() });
    const invUses = emergencyFieldInput(h, 'Max uses (1 to ' + EMERGENCY_INVITE_MAX_USES + ')', '1', {
      type: 'number',
      min: 1,
      max: EMERGENCY_INVITE_MAX_USES,
    });
    invUses.control.step = '1';
    content.appendChild(invLabel.wrap);
    content.appendChild(invExpires.wrap);
    content.appendChild(invUses.wrap);

    const createdLinkWrap = document.createElement('div');
    content.appendChild(createdLinkWrap);
    renderCreatedInviteBanner(createdLinkWrap);

    const createInvBtn = confirmButton('Create invite', 'Confirm invite', function () {
      box.showError('');
      createInvBtn.disabled = true;
      const body = emergencyInviteBody(invLabel.control.value, invExpires.control.value, invUses.control.value);
      ctx.request('POST', '/emergency-families/' + encodeURIComponent(detail.id) + '/invites', { body: body })
        .then(function (created) {
          createInvBtn.disabled = false;
          lastCreatedInvite = created || null;
          h.showMessage('Created family invite.', 'success');
          loadDetail();
          onChanged();
        })
        .catch(function (err) {
          createInvBtn.disabled = false;
          box.showError(errorText(err));
        });
    });
    content.appendChild(createInvBtn);

    const invites = Array.isArray(detail.invites) ? detail.invites : [];
    invites.forEach(function (inv) {
      const invRow = document.createElement('div');
      invRow.className = 'clm-ops-card';
      const invTitle = inv.label ? String(inv.label) : 'Family invite';
      const invMeta = (inv.useCount || 0) + '/' + (inv.maxUses || 1) + ' uses' +
        (inv.expiresAt ? ' \u2022 expires ' + String(inv.expiresAt) : '') +
        (inv.disabled ? ' \u2022 Revoked' : '');
      invRow.appendChild(h.text('p', 'clm-ops-message', invTitle + ' \u2014 ' + invMeta));
      if (!inv.disabled) {
        const revokeBtn = confirmButton('Revoke invite', 'Confirm revoke', function () {
          box.showError('');
          revokeBtn.disabled = true;
          ctx.request('POST', '/emergency-invites/' + encodeURIComponent(inv.id) + '/revoke', {})
            .then(function () {
              h.showMessage('Invite revoked.', 'success');
              loadDetail();
              onChanged();
            })
            .catch(function (err) {
              revokeBtn.disabled = false;
              box.showError(errorText(err));
            });
        });
        invRow.appendChild(revokeBtn);
      }
      content.appendChild(invRow);
    });
  }

  function loadDetail() {
    box.showError('');
    content.replaceChildren(loadingRow(h, 'Loading family details\u2026'));
    ctx.request('GET', '/emergency-families/' + encodeURIComponent(familySummary.id), {})
      .then(renderDetail)
      .catch(function (err) {
        content.replaceChildren();
        box.showError(errorText(err));
      });
  }

  loadDetail();
}

function openDeletionRequestDetail(h, ctx, requestSummary, groups, familyTitle, onResolved) {
  const box = openOpsModalShell(h, 'Deletion request');
  box.dialog.appendChild(box.errBox);

  const body = document.createElement('div');
  body.appendChild(loadingRow(h, 'Decrypting request\u2026'));
  box.dialog.appendChild(body);

  const closeButton = document.createElement('button');
  closeButton.type = 'button';
  closeButton.textContent = 'Close';
  let closeModal = null;
  function close() {
    if (closeModal) closeModal();
  }
  closeButton.addEventListener('click', close);
  box.lockWhileSaving(closeButton);
  box.dialog.appendChild(closeButton);

  closeModal = mountOverlayModal(box.overlay, closeButton, function () { return !box.isSaving(); });

  ctx.request('GET', '/emergency-deletion-requests/' + encodeURIComponent(requestSummary.id), {})
    .then(function (detail) {
      body.replaceChildren();
      const gLabel = emergencyGroupLabel(groups, detail.groupId);
      if (gLabel) body.appendChild(h.text('p', 'clm-ops-badge', gLabel));
      body.appendChild(h.text('h4', 'clm-ops-dialog-sub', familyTitle || 'Family'));
      body.appendChild(h.text('p', 'clm-ops-message', 'Status: ' + String(detail.status || 'pending')));
      if (detail.requestedAt) {
        body.appendChild(h.text('p', 'clm-ops-note', 'Requested ' + String(detail.requestedAt)));
      }
      const reqPayload = detail.payload && typeof detail.payload === 'object' ? detail.payload : {};
      Object.keys(reqPayload).forEach(function (key) {
        const val = reqPayload[key];
        if (val !== null && val !== undefined && val !== '') {
          body.appendChild(h.text('p', 'clm-ops-message', key + ': ' + String(val)));
        }
      });

      if (detail.status !== 'resolved') {
        const actions = document.createElement('div');
        actions.className = 'clm-ops-toolbar';

        function resolveWith(deleteRecord, btn) {
          box.showError('');
          btn.disabled = true;
          box.setSaving(true);
          ctx.request('POST', '/emergency-deletion-requests/' + encodeURIComponent(detail.id) + '/resolve', {
            body: { deleteRecord: deleteRecord },
          }).then(function () {
            close();
            h.showMessage(deleteRecord ? 'Resolved request and deleted record.' : 'Resolved request and kept record.', 'success');
            onResolved();
          }).catch(function (err) {
            btn.disabled = false;
            box.setSaving(false);
            box.showError(errorText(err));
          });
        }

        const delResolveBtn = confirmButton('Delete record & resolve', 'Confirm delete & resolve', function () {
          resolveWith(true, delResolveBtn);
        }, { back: 'Go back' });
        delResolveBtn.classList.add('clm-ops-primary');
        const keepResolveBtn = confirmButton('Keep record & resolve', 'Confirm keep & resolve', function () {
          resolveWith(false, keepResolveBtn);
        }, { back: 'Go back' });
        actions.appendChild(delResolveBtn);
        actions.appendChild(keepResolveBtn);
        body.appendChild(actions);
      }
    })
    .catch(function (err) {
      body.replaceChildren();
      box.showError(errorText(err));
    });
}

const FAMILIES_SHAPE_ERROR = 'WordPress sent the families in an unexpected form.';
// What the database keeps: a name brought in from elsewhere may be longer than the form allows.
const FAMILY_NAME_STORED_MAX = 190;

function familyText(value, max) {
  if (typeof value !== 'string' || value.trim() === '' || Array.from(value).length > max) throw new Error(FAMILIES_SHAPE_ERROR);
  return value;
}

function parseFamilyMember(raw) {
  if (!isRecord(raw) || typeof raw.isPrimaryContact !== 'boolean' || typeof raw.canReportForFamily !== 'boolean'
    || typeof raw.current !== 'boolean' || typeof raw.firstName !== 'string' || typeof raw.lastName !== 'string'
    || (raw.relationship !== null && typeof raw.relationship !== 'string')) {
    throw new Error(FAMILIES_SHAPE_ERROR);
  }
  return {
    participantId: familyText(raw.participantId, 64),
    firstName: raw.firstName,
    lastName: raw.lastName,
    relationship: raw.relationship,
    isPrimaryContact: raw.isPrimaryContact,
    canReportForFamily: raw.canReportForFamily,
    current: raw.current,
  };
}

function parseFamilyEntry(raw) {
  if (!isRecord(raw) || !isWhole(raw.groupId, 1, Number.MAX_SAFE_INTEGER) || typeof raw.groupLabel !== 'string'
    || !Array.isArray(raw.members)) {
    throw new Error(FAMILIES_SHAPE_ERROR);
  }
  return {
    id: familyText(raw.id, 64),
    groupId: raw.groupId,
    groupLabel: raw.groupLabel,
    name: familyText(raw.name, FAMILY_NAME_STORED_MAX),
    members: raw.members.map(parseFamilyMember),
  };
}

/**
 * GET /families: the groups in the congregation's own order, and their families with the
 * members of each. Throws when the answer is not the contract's
 * (contracts/fixtures/mobile-families-v1.json), so that no family is shown or saved wrong.
 */
export function parseFamilies(raw) {
  if (!isRecord(raw) || !Array.isArray(raw.groups) || !Array.isArray(raw.families)) throw new Error(FAMILIES_SHAPE_ERROR);
  return {
    groups: raw.groups.map(function (group) {
      if (!isRecord(group) || !isWhole(group.id, 1, Number.MAX_SAFE_INTEGER)) throw new Error(FAMILIES_SHAPE_ERROR);
      return { id: group.id, label: familyText(group.label, 500) };
    }),
    families: raw.families.map(parseFamilyEntry),
  };
}

/** GET /families/{id}: one family with its notes (null for none), which the list leaves out. */
export function parseFamilyDetail(raw) {
  const family = parseFamilyEntry(raw);
  if (raw.notes !== null && typeof raw.notes !== 'string') throw new Error(FAMILIES_SHAPE_ERROR);
  family.notes = raw.notes;
  // Sent back with a change, so that a newer one is never replaced unseen.
  family.updatedAt = familyText(raw.updatedAt, 64);
  return family;
}

function familyMemberName(member) {
  return (member.firstName + ' ' + member.lastName).trim();
}

/** The families by service group ({label, families}), in the congregation's own order. */
function familiesByGroup(data, groupId) {
  const sections = data.groups.map(function (group) { return { id: group.id, label: group.label, families: [] }; });
  data.families.forEach(function (family) {
    let section = sections.find(function (item) { return item.id === family.groupId; });
    if (!section) {
      // A group that is no longer active is not among the groups.
      section = { id: family.groupId, label: family.groupLabel || 'Group ' + family.groupId, families: [] };
      sections.push(section);
    }
    section.families.push(family);
  });
  return sections.filter(function (section) {
    return section.families.length > 0 && (groupId <= 0 || section.id === groupId);
  });
}

/** Asks before a family is deleted. */
function openFamilyDeleteDialog(h, ctx, family, onDeleted) {
  openDeleteDialog(h, {
    title: 'Delete ' + family.name + '?',
    message: 'This also deletes the family’s emergency record and invitations. The publishers themselves stay. It cannot be undone.',
    buttonLabel: 'Delete family',
    send: function () {
      return ctx.request('POST', '/families/' + encodeURIComponent(family.id) + '/delete', {});
    },
    deletedText: 'Deleted ' + family.name + '.',
    onDeleted: onDeleted,
  });
}

/** Asks before something is deleted for good; what goes wrong is said in the dialog. */
function openDeleteDialog(h, options) {
  const box = openOpsModalShell(h, options.title);
  box.dialog.appendChild(h.text('p', 'clm-ops-message', options.message));
  box.dialog.appendChild(box.errBox);

  const deleteButton = document.createElement('button');
  deleteButton.type = 'button';
  deleteButton.className = 'clm-app-button--danger';
  deleteButton.textContent = options.buttonLabel;
  const cancelButton = document.createElement('button');
  cancelButton.type = 'button';
  cancelButton.textContent = 'Cancel';
  cancelButton.addEventListener('click', function () { closeModal(); });
  box.lockWhileSaving(deleteButton);
  box.lockWhileSaving(cancelButton);
  box.dialog.appendChild(deleteButton);
  box.dialog.appendChild(cancelButton);

  deleteButton.addEventListener('click', function () {
    box.showError('');
    box.setSaving(true);
    options.send()
      .then(function () {
        closeModal();
        h.showMessage(options.deletedText, 'success');
        options.onDeleted();
      })
      .catch(function (err) {
        box.setSaving(false);
        box.showError(errorText(err));
      });
  });

  const closeModal = mountOverlayModal(box.overlay, cancelButton, function () { return !box.isSaving(); });
}

/** Reads one family with its notes, then opens it to be changed: the list has no notes to save. */
function openFamilyChange(h, ctx, family, openEditor) {
  const box = openOpsModalShell(h, 'Edit family');
  const loading = loadingRow(h, 'Loading ' + family.name + '…');
  box.dialog.appendChild(loading);
  box.dialog.appendChild(box.errBox);
  const cancelButton = document.createElement('button');
  cancelButton.type = 'button';
  cancelButton.textContent = 'Cancel';
  cancelButton.addEventListener('click', function () { closeModal(); });
  box.dialog.appendChild(cancelButton);
  const closeModal = mountOverlayModal(box.overlay, cancelButton, function () { return true; });

  ctx.request('GET', '/families/' + encodeURIComponent(family.id), {})
    .then(parseFamilyDetail)
    .then(function (detail) {
      // Cancelled, or the page went on, while it was read.
      if (!box.overlay.isConnected) return;
      // The focus goes back to the button first, so that the editor returns it there too.
      closeModal();
      openEditor(detail);
    }, function (err) {
      loading.remove();
      box.showError(errorText(err));
      cancelButton.textContent = 'Close';
    });
}

async function renderFamilies(container, ctx, h) {
  const shell = sectionShell(
    h,
    'Families',
    'Who belongs together, by service group. A member who can send reports sends them for the rest of the family, and the primary contact looks after its emergency information.'
  );
  container.appendChild(shell.wrap);

  const profile = ctx && typeof ctx.currentProfile === 'function' ? ctx.currentProfile() : ctx && ctx.profile;
  if (!hasScope(ctx, SECTION_READ_SCOPE.families) || opsSectionsForScopes(ctx.scopes, profile).indexOf('families') === -1) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'Only the Coordinator and the Secretary can manage families.'));
    return;
  }

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  shell.body.appendChild(toolbar);

  if (!hasTopbarRefresh(ctx)) {
    const refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    refreshButton.addEventListener('click', function () { load(); });
    toolbar.appendChild(refreshButton);
  }
  const groupFilter = document.createElement('select');
  groupFilter.setAttribute('aria-label', 'Filter families by group');
  groupFilter.hidden = true;
  groupFilter.addEventListener('change', function () { if (!awaitsLoad(list)) paint({ announce: true }); });
  toolbar.appendChild(groupFilter);
  const addButton = document.createElement('button');
  addButton.type = 'button';
  addButton.className = 'clm-ops-primary';
  addButton.textContent = 'Add family';
  // Without a group there is no family to add. The mark keeps the button off when the shell turns
  // the page's buttons on again after loading.
  const allowAdding = function (on) {
    addButton.disabled = !on;
    if (on) delete addButton.dataset.clmBoundaryDisabled;
    else addButton.dataset.clmBoundaryDisabled = '1';
  };
  allowAdding(false);
  addButton.dataset.clmFamilyControl = 'add';
  addButton.addEventListener('click', function () {
    addButton.focus({ preventScroll: true });
    openEditor(null);
  });
  toolbar.appendChild(addButton);
  const emergencyLink = sectionLinkButton(ctx, 'emergency', 'Open Emergency');
  if (emergencyLink) toolbar.appendChild(emergencyLink);

  const filterStatus = createFilterStatus(h);
  shell.body.appendChild(filterStatus.node);

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);

  let data = { groups: [], families: [] };
  let participants = null;
  let hasLoaded = false;
  let loads = 0;

  function loadParticipants() {
    if (participants !== null) return Promise.resolve(participants);
    return ctx.request('GET', '/emergency-participants', {}).then(function (raw) {
      participants = Array.isArray(raw && raw.participants) ? raw.participants : [];
      return participants;
    });
  }

  function reloadAfterChange() {
    load({ afterChange: true });
  }

  function openEditor(detail) {
    openFamilyEditor(h, ctx, '/families', data.groups, loadParticipants, detail, reloadAfterChange, reloadAfterChange);
  }

  function familyButton(text, action, family, onClick) {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = text;
    // Starts with the visible word; the name tells the buttons apart for VoiceOver.
    button.setAttribute('aria-label', text + ' ' + family.name);
    button.dataset.clmFamilyControl = action + ':' + family.id;
    button.addEventListener('click', function () {
      // Safari gives a tapped button no focus, and the dialog gives it back to what had it.
      button.focus({ preventScroll: true });
      onClick();
    });
    return button;
  }

  function memberRow(member) {
    const row = document.createElement('li');
    row.appendChild(h.text('span', 'clm-family-member-name', familyMemberName(member)));
    // "member" is what the form fills in when nobody says more, so it says nothing here.
    if (member.relationship && member.relationship !== 'member') {
      row.appendChild(h.text('span', 'clm-family-member-relationship', member.relationship));
    }
    if (member.isPrimaryContact) row.appendChild(h.text('span', 'clm-ops-badge clm-ops-badge-on', 'Primary contact'));
    if (member.canReportForFamily) row.appendChild(h.text('span', 'clm-ops-badge clm-ops-badge-on', 'Can send reports'));
    if (!member.current) row.appendChild(h.text('span', 'clm-ops-badge', 'No longer current'));
    return row;
  }

  function familyCard(family) {
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    card.appendChild(h.text('h4', 'clm-ops-card-title', family.name));
    if (family.members.length === 0) {
      card.appendChild(h.text('p', 'clm-ops-message', 'No members yet.'));
    } else {
      const members = document.createElement('ul');
      members.className = 'clm-family-members';
      // Safari takes a list without markers for no list.
      members.setAttribute('role', 'list');
      family.members.forEach(function (member) { members.appendChild(memberRow(member)); });
      card.appendChild(members);
      // Nobody looks after its emergency information then, and nobody is asked for it.
      if (!family.members.some(function (member) { return member.isPrimaryContact; })) {
        card.appendChild(h.text('p', 'clm-ops-note', 'No primary contact yet.'));
      }
    }
    const actions = document.createElement('div');
    actions.className = 'clm-ops-toolbar';
    actions.appendChild(familyButton('Edit', 'edit', family, function () {
      openFamilyChange(h, ctx, family, openEditor);
    }));
    actions.appendChild(familyButton('Delete', 'delete', family, function () {
      openFamilyDeleteDialog(h, ctx, family, reloadAfterChange);
    }));
    card.appendChild(actions);
    return card;
  }

  function paint(options) {
    const announce = Boolean(options && options.announce);
    list.replaceChildren();
    if (!announce) filterStatus.clear();
    const sections = familiesByGroup(data, groupFilter.hidden ? 0 : Number(groupFilter.value) || 0);
    if (sections.length === 0) {
      const emptyText = data.families.length === 0 ? 'No families yet.' : 'No families in this group yet.';
      list.appendChild(h.text('p', 'clm-ops-message', emptyText));
      if (announce) filterStatus.announceCount(0, '', '', emptyText);
      return;
    }
    let total = 0;
    sections.forEach(function (section) {
      list.appendChild(h.text('h3', 'clm-ops-group-heading', section.label));
      section.families.forEach(function (family) {
        total += 1;
        list.appendChild(familyCard(family));
      });
    });
    if (announce) filterStatus.announceCount(total, 'family', 'families', '');
  }

  function paintGroupFilter() {
    const chosen = groupFilter.value;
    groupFilter.replaceChildren();
    [{ id: 0, label: 'All groups' }].concat(data.groups).forEach(function (group) {
      const option = document.createElement('option');
      option.value = String(group.id);
      option.textContent = group.label;
      groupFilter.appendChild(option);
    });
    groupFilter.hidden = data.groups.length < 2;
    groupFilter.value = data.groups.some(function (group) { return String(group.id) === chosen; }) ? chosen : '0';
  }

  /** The Edit, Delete or Add button that has the focus, by its name. */
  function focusedControl() {
    const active = document.activeElement;
    return active && shell.wrap.contains(active) && active.dataset ? active.dataset.clmFamilyControl || null : null;
  }

  /** The same button of the list drawn anew, or Add family when it went with its family. */
  function focusControl(name) {
    if (!name) return;
    const same = Array.prototype.find.call(shell.wrap.querySelectorAll('[data-clm-family-control]'), function (node) {
      return node.dataset.clmFamilyControl === name;
    });
    (same || addButton).focus({ preventScroll: true });
  }

  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    // After a change the list stays until the new one is there, and with it the button that has the focus.
    const afterChange = Boolean(reloadOptions && reloadOptions.afterChange);
    const previousNodes = preserve && hasLoaded ? paintedNodes(list) : null;
    const current = ++loads;
    participants = null;
    shell.clearError();
    if (!afterChange) list.replaceChildren(loadingRow(h, 'Loading families…'));
    let next;
    try {
      next = parseFamilies(await ctx.request('GET', '/families', {}));
    } catch (err) {
      if (current !== loads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return;
      }
      const lost = focusedControl();
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Families unavailable.', err, function () {
        return load();
      });
      focusControl(lost);
      return;
    }
    if (current !== loads) return;
    hasLoaded = true;
    const focused = focusedControl();
    data = next;
    allowAdding(data.groups.length > 0);
    paintGroupFilter();
    paint();
    focusControl(focused);
  }

  if (typeof ctx.registerReload === 'function') ctx.registerReload(load);

  await load();
}

/** A button that opens another section, only where the shell can and this account has it. */
function sectionLinkButton(ctx, name, text) {
  const open = ctx && ctx.helpers && ctx.helpers.openSection;
  const profile = ctx && typeof ctx.currentProfile === 'function' ? ctx.currentProfile() : ctx && ctx.profile;
  if (typeof open !== 'function' || opsSectionsForScopes(ctx.scopes, profile).indexOf(name) === -1) return null;
  const button = document.createElement('button');
  button.type = 'button';
  button.textContent = text;
  button.addEventListener('click', function () { open(name); });
  return button;
}

async function renderEmergency(container, ctx, h) {
  const shell = sectionShell(
    h,
    'Emergency info',
    'Families in your groups.'
  );
  container.appendChild(shell.wrap);
  const descEl = shell.wrap.querySelector('.clm-ops-description');

  if (!hasScope(ctx, SECTION_READ_SCOPE.emergency)) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'This device may not view emergency info.'));
    return;
  }

  const state = {
    view: 'families',
    groupId: 0,
    canManage: false,
    groups: [],
    families: [],
    requests: [],
    participantsCache: null,
  };

  function loadParticipants() {
    if (Array.isArray(state.participantsCache)) {
      return Promise.resolve(state.participantsCache);
    }
    return ctx.request('GET', '/emergency-participants', {}).then(function (res) {
      const list = Array.isArray(res && res.participants) ? res.participants : [];
      state.participantsCache = list;
      return list;
    });
  }

  const familiesLink = sectionLinkButton(ctx, 'families', 'Open Families');
  if (familiesLink) {
    const row = document.createElement('div');
    row.className = 'clm-ops-row';
    row.appendChild(h.text('p', 'clm-ops-note clm-ops-row-info', 'Who is in a family and who can send its reports is on Families.'));
    row.appendChild(familiesLink);
    shell.body.appendChild(row);
  }

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  shell.body.appendChild(toolbar);

  const filterStatus = createFilterStatus(h);
  shell.body.appendChild(filterStatus.node);

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);

  function renderToolbar() {
    toolbar.replaceChildren();
    if (!hasTopbarRefresh(ctx)) {
      const refreshButton = document.createElement('button');
      refreshButton.type = 'button';
      refreshButton.textContent = 'Refresh';
      refreshButton.addEventListener('click', function () {
        state.participantsCache = null;
        load();
      });
      toolbar.appendChild(refreshButton);
    }

    if (!state.canManage) {
      toolbar.hidden = toolbar.childNodes.length === 0;
      return;
    }
    toolbar.hidden = false;

    if (state.groups.length > 1) {
      const groupSelect = document.createElement('select');
      groupSelect.setAttribute('aria-label', 'Filter families by group');
      const allOpt = document.createElement('option');
      allOpt.value = '0';
      allOpt.textContent = 'All groups (' + state.groups.length + ')';
      groupSelect.appendChild(allOpt);
      state.groups.forEach(function (g) {
        const opt = document.createElement('option');
        opt.value = String(g.id);
        opt.textContent = g.label ? String(g.label) : 'Group ' + g.id;
        groupSelect.appendChild(opt);
      });
      groupSelect.value = String(state.groupId);
      groupSelect.addEventListener('change', function () {
        state.groupId = Number(groupSelect.value) || 0;
        if (!awaitsLoad(list)) renderCurrentView(true);
      });
      toolbar.appendChild(groupSelect);
    }

    const familiesTab = document.createElement('button');
    familiesTab.type = 'button';
    familiesTab.textContent = 'Families';
    if (state.view === 'families') familiesTab.classList.add('clm-ops-primary');
    familiesTab.addEventListener('click', function () {
      // What went wrong with the requests is not about the families.
      if (state.view === 'requests') shell.clearError();
      state.view = 'families';
      renderToolbar();
      renderCurrentView();
    });
    toolbar.appendChild(familiesTab);

    const reqTab = document.createElement('button');
    reqTab.type = 'button';
    reqTab.textContent = 'Deletion requests';
    if (state.view === 'requests') reqTab.classList.add('clm-ops-primary');
    reqTab.addEventListener('click', function () {
      state.view = 'requests';
      renderToolbar();
      loadRequests();
    });
    toolbar.appendChild(reqTab);

    if (state.view === 'families') {
      const addBtn = document.createElement('button');
      addBtn.type = 'button';
      addBtn.className = 'clm-ops-primary';
      addBtn.textContent = 'Add family';
      addBtn.addEventListener('click', function () {
        openFamilyEditor(h, ctx, '/emergency-families', state.groups, loadParticipants, null, function () {
          load();
        });
      });
      toolbar.appendChild(addBtn);
    }
  }

  function renderFamiliesList(announce) {
    list.replaceChildren();
    const filtered = state.groupId > 0
      ? state.families.filter(function (f) { return Number(f.groupId) === state.groupId; })
      : state.families;
    if (announce) filterStatus.announceCount(filtered.length, 'family', 'families', 'No families are recorded for your groups yet.');
    else filterStatus.clear();
    if (filtered.length === 0) {
      list.appendChild(h.text('p', 'clm-ops-message', 'No families are recorded for your groups yet.'));
      return;
    }
    list.appendChild(h.text(
      'p',
      'clm-ops-message',
      filtered.length === 1 ? '1 family' : filtered.length + ' families'
    ));
    filtered.forEach(function (family) {
      const card = document.createElement('div');
      card.className = 'clm-ops-card';
      const top = document.createElement('div');
      top.className = 'clm-ops-row';
      const info = document.createElement('div');
      info.className = 'clm-ops-row-info';
      info.appendChild(h.text('h3', 'clm-ops-card-title', family.name !== undefined ? String(family.name) : 'Family'));
      let count = Number(family.memberCount);
      if (!Number.isFinite(count)) count = 0;
      let subText = count === 1 ? '1 member' : count + ' members';
      if (state.groups.length > 1) {
        const gl = emergencyGroupLabel(state.groups, family.groupId);
        if (gl) subText += ' \u2022 ' + gl;
      }
      info.appendChild(h.text('p', 'clm-ops-card-sub', subText));
      top.appendChild(info);
      top.appendChild(h.text(
        'p',
        family.hasRecord === true ? 'clm-ops-badge clm-ops-badge-on' : 'clm-ops-badge',
        family.hasRecord === true ? 'On file' : 'No record'
      ));
      card.appendChild(top);
      if (family.hasActiveInvite === true) {
        card.appendChild(h.text('p', 'clm-ops-note', 'An active family invite is open.'));
      }
      const actions = document.createElement('div');
      actions.className = 'clm-ops-toolbar';
      if (family.hasRecord === true) {
        const contactsBtn = document.createElement('button');
        contactsBtn.type = 'button';
        contactsBtn.textContent = 'Contacts';
        contactsBtn.addEventListener('click', function () {
          openEmergencyContactsDialog(h, ctx, family);
        });
        actions.appendChild(contactsBtn);
      }
      if (state.canManage) {
        const manageBtn = document.createElement('button');
        manageBtn.type = 'button';
        manageBtn.className = 'clm-ops-primary';
        manageBtn.textContent = 'Manage';
        manageBtn.addEventListener('click', function () {
          openEmergencyFamilyDetail(h, ctx, state.groups, loadParticipants, family, function () {
            load();
          });
        });
        actions.appendChild(manageBtn);
      }
      if (actions.childNodes.length > 0) {
        card.appendChild(actions);
      }
      list.appendChild(card);
    });
  }

  function renderRequestsList(announce) {
    list.replaceChildren();
    const filtered = state.groupId > 0
      ? state.requests.filter(function (r) { return Number(r.groupId) === state.groupId; })
      : state.requests;
    if (announce) filterStatus.announceCount(filtered.length, 'deletion request', 'deletion requests', 'No deletion requests recorded.');
    else filterStatus.clear();
    if (filtered.length === 0) {
      list.appendChild(h.text('p', 'clm-ops-message', 'No deletion requests recorded.'));
      return;
    }
    filtered.forEach(function (req) {
      const card = document.createElement('div');
      card.className = 'clm-ops-card';
      const top = document.createElement('div');
      top.className = 'clm-ops-row';
      const info = document.createElement('div');
      info.className = 'clm-ops-row-info';
      // A request's familyId can be null (the family is gone or was never matched).
      const reqTitle = emergencyDeletionRequestTitle(state.families, req.familyId);
      info.appendChild(h.text('h3', 'clm-ops-card-title', reqTitle));
      const subParts = [];
      if (state.groups.length > 1) {
        const gl = emergencyGroupLabel(state.groups, req.groupId);
        if (gl) subParts.push(gl);
      }
      if (req.requestedAt) subParts.push('Requested ' + String(req.requestedAt));
      info.appendChild(h.text('p', 'clm-ops-card-sub', subParts.join(' \u2022 ') || 'Deletion request'));
      top.appendChild(info);
      top.appendChild(h.text(
        'p',
        req.status === 'resolved' ? 'clm-ops-badge' : 'clm-ops-badge clm-ops-badge-on',
        req.status === 'resolved' ? 'Resolved' : 'Open'
      ));
      card.appendChild(top);
      const actions = document.createElement('div');
      actions.className = 'clm-ops-toolbar';
      const revealBtn = document.createElement('button');
      revealBtn.type = 'button';
      revealBtn.textContent = 'Reveal & resolve';
      revealBtn.addEventListener('click', function () {
        openDeletionRequestDetail(h, ctx, req, state.groups, reqTitle, function () {
          loadRequests();
        });
      });
      actions.appendChild(revealBtn);
      card.appendChild(actions);
      list.appendChild(card);
    });
  }

  function renderCurrentView(announce) {
    if (state.view === 'requests' && state.canManage) {
      renderRequestsList(announce);
    } else {
      renderFamiliesList(announce);
    }
  }

  let hasLoaded = false;
  let loads = 0;

  async function loadRequests(reloadOptions, shownBefore) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoaded ? shownBefore || paintedNodes(list) : null;
    const current = ++loads;
    shell.clearError();
    list.replaceChildren(loadingRow(h, 'Loading deletion requests\u2026'));
    try {
      const res = await ctx.request('GET', '/emergency-deletion-requests', {});
      if (current !== loads) return;
      state.requests = Array.isArray(res && res.requests) ? res.requests : [];
      if (state.view === 'requests') renderRequestsList();
    } catch (err) {
      // Also when the families were chosen meanwhile: they stay.
      if (current !== loads || state.view !== 'requests') return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return;
      }
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Deletion requests unavailable.', err, function () {
        return loadRequests();
      });
    }
  }

  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoaded ? paintedNodes(list) : null;
    const current = ++loads;
    shell.clearError();
    list.replaceChildren(loadingRow(h, 'Loading emergency info\u2026'));
    let raw;
    try {
      raw = await ctx.request('GET', '/emergency-families', {});
    } catch (err) {
      if (current !== loads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return;
      }
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Emergency info unavailable.', err, function () {
        return load();
      });
      return;
    }
    if (current !== loads) return;
    hasLoaded = true;
    state.canManage = Boolean(raw && raw.canManageEmergency === true);
    state.groups = Array.isArray(raw && raw.groups) ? raw.groups : [];
    state.families = Array.isArray(raw && raw.families) ? raw.families : [];
    if (descEl) {
      descEl.textContent = state.canManage
        ? 'Manage family emergency records, contacts, invites, and deletion requests.'
        : 'Which families have emergency information on file and their emergency contacts.';
    }
    if (!state.canManage) state.view = 'families';
    renderToolbar();
    if (state.view === 'requests' && state.canManage) {
      await loadRequests(reloadOptions, previousNodes);
    } else {
      renderFamiliesList();
    }
  }

  if (typeof ctx.registerReload === 'function') {
    ctx.registerReload(function (reloadOptions) {
      state.participantsCache = null;
      return load(reloadOptions);
    });
  }

  renderToolbar();
  await load();
}

/* ------------------------------------------------------------------ */
/* 4. Publisher roster maintenance (newest roster endpoints)           */
/* ------------------------------------------------------------------ */

async function renderRoster(container, ctx, h) {
  const shell = sectionShell(
    h,
    'Publisher roster',
    ROSTER_DESCRIPTION
  );
  container.appendChild(shell.wrap);

  if (!hasScope(ctx, SECTION_READ_SCOPE.roster)) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'This device may not view the publisher roster.'));
    return;
  }
  const canWrite = hasScope(ctx, SCOPE_PARTICIPANTS_WRITE);

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  let refreshButton = null;
  if (!hasTopbarRefresh(ctx)) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  let addButton = null;
  if (canWrite) {
    addButton = document.createElement('button');
    addButton.type = 'button';
    addButton.textContent = 'Add publisher';
    addButton.className = 'clm-ops-primary';
    toolbar.appendChild(addButton);
  }
  toolbar.hidden = toolbar.childNodes.length === 0;
  shell.body.appendChild(toolbar);

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);

  let data = { groups: [], entries: [] };
  let hasLoaded = false;
  let loads = 0;

  function paint() {
    list.innerHTML = '';
    if (data.entries.length === 0) {
      list.appendChild(h.text('p', 'clm-ops-message', 'No active publishers were found in your groups.'));
      return;
    }
    // Maintenance view: publishers grouped under their group label.
    const orderedGroups = data.groups.slice();
    const seen = {};
    orderedGroups.forEach(function (group) {
      seen[group.id] = true;
    });
    data.entries.forEach(function (entry) {
      if (!seen[entry.groupId]) {
        seen[entry.groupId] = true;
        orderedGroups.push({ id: entry.groupId, label: 'Group ' + entry.groupId });
      }
    });
    orderedGroups.forEach(function (group) {
      const members = data.entries.filter(function (entry) {
        return entry.groupId === group.id;
      });
      if (members.length === 0) return;
      list.appendChild(h.text('h3', 'clm-ops-group-heading', group.label));
      members.forEach(function (entry) {
        const card = document.createElement('div');
        card.className = 'clm-ops-card clm-ops-row';
        const info = document.createElement('div');
        info.className = 'clm-ops-row-info';
        info.appendChild(h.text('h4', 'clm-ops-card-title', publisherName(entry)));
        card.appendChild(info);
        if (canWrite) {
          const editButton = document.createElement('button');
          editButton.type = 'button';
          editButton.textContent = 'Edit';
          editButton.addEventListener('click', function () {
            openParticipantDialog(h, ctx, shell, data.groups, entry, function () {
              load();
            });
          });
          card.appendChild(editButton);
        }
        list.appendChild(card);
      });
    });
    if (!canWrite) {
      list.appendChild(readOnlyPanel(
        h,
        'Read-only',
        'This device may view the publisher roster but not change it.'
      ));
    }
  }

  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoaded ? paintedNodes(list) : null;
    const current = ++loads;
    shell.clearError();
    list.innerHTML = '';
    list.appendChild(loadingRow(h, 'Loading publisher roster…'));
    let raw;
    try {
      raw = await ctx.request('GET', '/participants', {});
    } catch (err) {
      if (current !== loads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return;
      }
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Roster unavailable.', err, function () {
        return load();
      });
      return;
    }
    if (current !== loads) return;
    hasLoaded = true;
    data = normalizeDirectory(raw);
    if (addButton) addButton.disabled = data.groups.length === 0;
    paint();
  }

  if (addButton) {
    addButton.addEventListener('click', function () {
      openParticipantDialog(h, ctx, shell, data.groups, null, function () {
        load();
      });
    });
  }
  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      load();
    });
  }

  if (typeof ctx.registerReload === 'function') ctx.registerReload(load);

  await load();
}

/* ------------------------------------------------------------------ */
/* 5. My Assignments overview for linked admins                        */
/* ------------------------------------------------------------------ */

const OVERVIEW_TYPE_LABELS = {
  meeting_part: 'Meeting part',
  support: 'Support assignment',
  service: 'Service assignment',
  public_talk: 'Public talk',
};

const OVERVIEW_BUCKET_HEADINGS = [
  ['today', 'Today'],
  ['thisWeek', 'Rest of this week'],
  ['upcoming', 'Later'],
  ['past', 'Past'],
];

async function renderMyAssignments(container, ctx, h) {
  const shell = sectionShell(
    h,
    'My assignments',
    'Your own upcoming assignments. Available only when this administrator device is linked to a participant record.'
  );
  container.appendChild(shell.wrap);

  if (!hasScope(ctx, SCOPE_ASSIGNMENTS_SELF)) {
    shell.body.appendChild(readOnlyPanel(
      h,
      'Not linked',
      'This device is not linked to a participant record, or its pairing predates the link. Link the account in WordPress, then pair again.'
    ));
    return;
  }

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const rangeLine = h.text('p', 'clm-ops-message', '');
  toolbar.appendChild(rangeLine);
  let refreshButton = null;
  if (!hasTopbarRefresh(ctx)) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  shell.body.appendChild(toolbar);

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);

  let hasLoaded = false;
  let loads = 0;

  function defaultRange() {
    const today = new Date();
    return { from: isoDay(addDays(today, -7)), to: isoDay(addDays(today, 90)) };
  }

  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoaded ? paintedNodes(list) : null;
    const current = ++loads;
    shell.clearError();
    list.innerHTML = '';
    list.appendChild(loadingRow(h, 'Loading your assignments…'));
    const range = defaultRange();
    rangeLine.textContent = '';
    rangeLine.appendChild(document.createTextNode('Showing ' + range.from + ' to ' + range.to + '.'));
    let raw;
    try {
      raw = await ctx.request('GET', '/assignments', {
        query: { from: range.from, to: range.to, compact: '1' },
      });
    } catch (err) {
      if (current !== loads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return;
      }
      list.innerHTML = '';
      if (err && err.code === 'participant_required') {
        shell.body.appendChild(readOnlyPanel(
          h,
          'Not linked',
          'This device is not linked to an active participant. Link the account in WordPress, then pair again.'
        ));
        list.appendChild(h.text('p', 'clm-ops-message', 'Your assignments aren\u2019t available yet. Refresh to try again.'));
      } else {
        shell.showLoadError(err);
        renderOpsLoadError(h, shell, list, 'Your assignments aren\u2019t available yet.', err, function () {
          return load();
        });
      }
      return;
    }
    if (current !== loads) return;
    hasLoaded = true;
    paintOverview(list, raw, h);
  }

  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      load();
    });
  }

  if (typeof ctx.registerReload === 'function') ctx.registerReload(load);

  await load();
}

function paintOverview(list, raw, h) {
  list.innerHTML = '';
  const overview = raw && raw.overview ? raw.overview : null;
  if (overview && Array.isArray(overview.items)) {
    paintOverviewItems(list, overview, h);
    return;
  }
  // Legacy fallback: domain arrays without the v1 overview contract.
  const legacy = collectLegacyAssignments(raw);
  if (legacy.length === 0) {
    list.appendChild(h.text('p', 'clm-ops-message', 'You have no assignments in this range.'));
    return;
  }
  list.appendChild(h.text('h3', 'clm-ops-group-heading', 'Assignments'));
  legacy.forEach(function (item) {
    list.appendChild(overviewCard(h, item));
  });
}

function paintOverviewItems(list, overview, h) {
  const items = overview.items.filter(function (item) {
    return item && item.id && item.occurrenceDate;
  });
  if (overview.counts) {
    const counts = overview.counts;
    list.appendChild(h.text(
      'p',
      'clm-ops-message',
      countSentence(num(counts.today), 'today') + ' \u00b7 ' +
      countSentence(num(counts.restOfWeek), 'rest of week') + ' \u00b7 ' +
      countSentence(num(counts.upcoming), 'upcoming')
    ));
  }
  if (items.length === 0) {
    list.appendChild(h.text('p', 'clm-ops-message', 'You have no upcoming assignments.'));
    return;
  }
  OVERVIEW_BUCKET_HEADINGS.forEach(function (pair) {
    const bucket = pair[0];
    const heading = pair[1];
    const bucketItems = items.filter(function (item) {
      return item.bucket === bucket;
    }).sort(function (a, b) {
      if (a.occurrenceDate < b.occurrenceDate) return -1;
      if (a.occurrenceDate > b.occurrenceDate) return 1;
      return 0;
    });
    if (bucketItems.length === 0) return;
    list.appendChild(h.text('h3', 'clm-ops-group-heading', heading));
    bucketItems.forEach(function (item) {
      list.appendChild(overviewCard(h, {
        date: String(item.occurrenceDate),
        title: item.title !== undefined ? String(item.title) : '',
        kind: typeLabel(item.type),
        role: item.roleLabel !== undefined ? String(item.roleLabel) : (item.role !== undefined ? String(item.role) : ''),
        context: item.contextLabel !== undefined && item.contextLabel !== null ? String(item.contextLabel) : '',
        studyPoint: typeof item.studyPoint === 'string' ? item.studyPoint : '',
        previousDate: item.previousDate !== undefined && item.previousDate !== null ? String(item.previousDate) : null,
        circuitVisit: item.circuitVisit === true,
        status: item.status !== undefined ? String(item.status) : 'active',
      }));
    });
  });
}

function overviewCard(h, item) {
  const card = document.createElement('div');
  card.className = 'clm-ops-card';
  card.appendChild(h.text('p', 'clm-ops-card-date', item.date || ''));
  if (item.title) {
    card.appendChild(h.text('h4', 'clm-ops-card-title', item.title));
  }
  if (item.kind) {
    card.appendChild(h.text('p', 'clm-ops-card-sub', item.kind));
  }
  if (item.role && item.role.toLowerCase() !== (item.title || '').toLowerCase()) {
    card.appendChild(h.text('p', 'clm-ops-card-role', item.role));
  }
  if (item.context && item.context !== item.kind) {
    card.appendChild(h.text('p', 'clm-ops-card-sub', item.context));
  }
  if (item.studyPoint) {
    card.appendChild(h.text('p', 'clm-ops-card-sub', 'Study point: ' + item.studyPoint));
  }
  if (item.previousDate) {
    card.appendChild(h.text('p', 'clm-ops-note', 'Meeting moved from ' + item.previousDate + '.'));
  }
  if (item.circuitVisit) {
    card.appendChild(h.text('p', 'clm-ops-note', 'Circuit overseer visit this week.'));
  }
  if (item.status === 'cancelled') {
    card.appendChild(h.text('p', 'clm-ops-badge', 'Cancelled \u2014 no action is needed'));
  } else if (item.status === 'needs_review') {
    card.appendChild(h.text('p', 'clm-ops-badge', 'An administrator needs to review this assignment'));
  }
  return card;
}

function collectLegacyAssignments(raw) {
  const out = [];
  if (!raw) return out;
  function pushMeeting(row) {
    if (!row) return;
    out.push({
      date: row.meetingDate ? String(row.meetingDate) : '',
      title: row.title ? String(row.title) : '',
      kind: 'Meeting part',
      role: row.roleLabel ? String(row.roleLabel) : (row.role ? String(row.role) : ''),
      context: '',
      previousDate: row.nominalMeetingDate && row.nominalMeetingDate !== row.meetingDate
        ? String(row.nominalMeetingDate) : null,
      circuitVisit: row.circuitVisit === true,
      status: row.cancelled === true ? 'cancelled' : 'active',
    });
  }
  ['assignments', 'supportAssignments', 'serviceAssignments', 'publicTalkAssignments'].forEach(function (key) {
    const rows = raw[key];
    if (!Array.isArray(rows)) return;
    rows.forEach(function (row) {
      if (key === 'publicTalkAssignments') {
        out.push({
          date: row.date ? String(row.date) : '',
          title: row.title ? String(row.title) : '',
          kind: 'Public talk',
          role: row.roleLabel ? String(row.roleLabel) : '',
          context: '',
          previousDate: null,
          circuitVisit: false,
          status: row.status ? String(row.status) : 'active',
        });
      } else if (key === 'serviceAssignments') {
        out.push({
          date: row.date ? String(row.date) : '',
          title: row.kindLabel ? String(row.kindLabel) : (row.kind ? String(row.kind) : ''),
          kind: 'Service assignment',
          role: row.participantName ? String(row.participantName) : '',
          context: row.groupLabel ? String(row.groupLabel) : '',
          previousDate: null,
          circuitVisit: false,
          status: row.needsReview === true ? 'needs_review' : 'active',
        });
      } else {
        pushMeeting(row);
      }
    });
  });
  return out;
}

function typeLabel(type) {
  return OVERVIEW_TYPE_LABELS[type] || 'Assignment';
}

function num(value) {
  const n = Number(value);
  return Number.isFinite(n) && n >= 0 ? Math.floor(n) : 0;
}

function countSentence(count, period) {
  if (count === 0) return 'No assignments ' + period;
  if (count === 1) return '1 assignment ' + period;
  return count + ' assignments ' + period;
}

function addDays(date, delta) {
  const copy = new Date(date.getTime());
  copy.setDate(copy.getDate() + delta);
  return copy;
}

function isoDay(date) {
  const year = date.getFullYear();
  let month = String(date.getMonth() + 1);
  if (month.length < 2) month = '0' + month;
  let day = String(date.getDate());
  if (day.length < 2) day = '0' + day;
  return year + '-' + month + '-' + day;
}

/** Code-point length (server limits count code points, not UTF-16 units). */
function codePoints(text) {
  return Array.from(String(text)).length;
}

/* ------------------------------------------------------------------ */
/* 6. Meeting attendance                                               */
/* ------------------------------------------------------------------ */

const MAX_ATTENDANCE_COUNT = 9999;
const MAX_ATTENDANCE_DIGITS = 4;
const MAX_SKIP_REASON = 200;
const MAX_ATTENDANCE_BATCH = 20;

/**
 * What this device may do with attendance: read, write, and for a hall attendant or sound
 * operator `entry`, the days whose counts they may enter ({from, to}; null for everyone
 * else). WordPress lets elders and those attendants in without a scope and says so in GET
 * /me. A shell whose profile can change under the section passes currentProfile(); it is
 * asked every time, so the section fails closed as soon as the access ends.
 */
function attendanceAccess(ctx) {
  const profile = (ctx && typeof ctx.currentProfile === 'function' ? ctx.currentProfile() : ctx && ctx.profile) || {};
  const entry = profile.attendanceEntry || null;
  return {
    read: entry !== null || profile.canViewAttendance === true || hasScope(ctx, SECTION_READ_SCOPE.attendance),
    write: entry !== null || profile.canEditAttendance === true || hasScope(ctx, SCOPE_ATTENDANCE_WRITE),
    entry: entry,
  };
}

async function renderAttendance(container, ctx, h) {
  const access = attendanceAccess(ctx);
  const shell = sectionShell(
    h,
    'Meeting attendance',
    access.entry
      ? 'Enter how many people were at this week\u2019s and last week\u2019s meetings, from the day of the meeting.'
      : 'Record midweek and weekend headcounts, or see them as a graph.'
  );
  container.appendChild(shell.wrap);

  if (!access.read) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'This device may not view meeting attendance.'));
    return;
  }
  const canWrite = access.write;

  // Both views stay in the page and are only hidden, so switching to the graph never
  // drops counts typed into the Record view.
  const recordView = document.createElement('div');
  recordView.className = 'clm-ops-attendance-record';
  const graphView = document.createElement('div');
  graphView.className = 'clm-ops-attendance-graph';
  graphView.hidden = true;
  const graph = createAttendanceGraph(ctx, h, shell, graphView);
  let activeView = 'record';

  let onRecordVisibilityChange = null;
  const views = viewSwitch('Attendance view', [
    { value: 'record', label: 'Record' },
    { value: 'graph', label: 'Graph' },
  ], 'record', function (value) {
    activeView = value;
    shell.clearError();
    recordView.hidden = value !== 'record';
    graphView.hidden = value !== 'graph';
    if (typeof onRecordVisibilityChange === 'function') onRecordVisibilityChange(!recordView.hidden);
    if (value === 'graph') graph.show();
    if (value === 'record' && recordStale && !recordHasUnsaved() && recordReload) {
      recordStale = false;
      recordReload({ preserveOnNetworkError: true });
    }
  });
  // Hall attendants and sound operators have no figures to look at, only counts to enter.
  if (!access.entry) shell.body.appendChild(views.node);
  shell.body.appendChild(recordView);
  if (!access.entry) shell.body.appendChild(graphView);

  let recordReload = null;
  // Set by the top bar's Refresh on the graph; counts typed and not saved are never read over.
  let recordStale = false;
  // hasUnsaved is set by the Record view: whether it holds changes not saved, or a save on its way.
  const record = { hasUnsaved: null };
  function recordHasUnsaved() {
    return typeof record.hasUnsaved === 'function' && record.hasUnsaved();
  }
  if (typeof ctx.registerReload === 'function') {
    ctx.registerReload(function (reloadOptions) {
      if (activeView === 'graph') {
        recordStale = true;
        return graph.reload(reloadOptions);
      }
      // The shell asks before it reloads a Record view with unsaved changes (see
      // registerDirtyGuard). Anything typed after that answer is not read over either: the
      // month is read once it is saved, or when the view is next shown without changes.
      if (recordHasUnsaved()) {
        recordStale = true;
        return Promise.resolve('Attendance has unsaved changes, so it was not read again.');
      }
      graph.invalidate();
      if (typeof recordReload === 'function') return recordReload(reloadOptions);
      return Promise.resolve();
    });
  }

  recordReload = await renderAttendanceRecord(recordView, ctx, h, shell, canWrite, graph.invalidate, record, function (fn) {
    onRecordVisibilityChange = fn;
  });
}

/**
 * The Record view: one month's meetings, edited and saved. A save changes the figures
 * the graph shows, so onSaved tells the graph to load afresh when it is next shown.
 */
async function renderAttendanceRecord(view, ctx, h, shell, canWrite, onSaved, record, registerVisibilitySync) {
  const entry = attendanceAccess(ctx).entry;
  view.appendChild(h.text(
    'p',
    'clm-ops-description',
    entry
      ? 'You can fill an empty box and correct a count you entered yourself. Leave a box empty if you do not know its count.'
      : 'Midweek and weekend headcounts for the shown month. An empty box does not mean 0. A changed meeting with no count and no skip clears its entry.'
  ));

  // The month asked for (the Overview's row opens the one with a meeting to enter). Else no
  // site-clock endpoint exists; default to the device month/year and let the server validate
  // the range. An attendant's days come from WordPress instead.
  const now = new Date();
  const asked = validPeriod(ctx.initialPeriod)
    ? ctx.initialPeriod
    : { year: now.getFullYear(), month: now.getMonth() + 1 };
  const state = { year: asked.year, month: asked.month, entry: entry };

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const prevButton = document.createElement('button');
  prevButton.type = 'button';
  prevButton.textContent = 'Previous';
  const nextButton = document.createElement('button');
  nextButton.type = 'button';
  nextButton.textContent = 'Next';
  const periodLabel = h.text('p', 'clm-ops-period', '');
  if (!entry) {
    toolbar.appendChild(prevButton);
    toolbar.appendChild(periodLabel);
    toolbar.appendChild(nextButton);
  }
  let refreshButton = null;
  if (!hasTopbarRefresh(ctx)) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  if (toolbar.firstChild) view.appendChild(toolbar);

  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  view.appendChild(list);

  let hasLoaded = false;
  let loads = 0;
  // The meeting to enter that the Overview's row names, until its month is first shown.
  let askedDate = validPeriod(ctx.initialPeriod) && ISO_DATE_PATTERN.test(String(ctx.initialPeriod.date)) ? ctx.initialPeriod.date : '';

  let currentEditors = [];
  let activeSave = null;
  let saving = false;
  let inFlight = null;
  let dirtyPromptOpen = false;
  const beforeUnload = createBeforeUnloadController(view);
  const stickyBar = createStickySaveBar(view, {
    saveLabel: 'Save attendance',
    confirmLabel: 'Confirm save',
    onSave: function (btn) {
      if (typeof activeSave === 'function') activeSave(btn, { skipReload: false });
    },
    onDiscard: function () {
      discardAll();
    },
  });

  function getDirtyCount() {
    if (!canWrite) return 0;
    let count = 0;
    currentEditors.forEach(function (editor) {
      if (!attendanceUnchanged(editor.meeting, editor.read())) count += 1;
    });
    return count;
  }

  function syncDirtyState() {
    const count = getDirtyCount();
    // A shell that keeps the section while another view is open says so with isShown().
    const covered = typeof ctx.isShown === 'function' && !ctx.isShown();
    const visible = stickyBar.setState({ count: count, busy: saving, hidden: view.hidden || covered });
    list.classList.toggle('clm-ops-list--has-sticky-bar', visible);
    beforeUnload.setDirty(count > 0);
  }

  if (typeof registerVisibilitySync === 'function') {
    registerVisibilitySync(function () {
      syncDirtyState();
    });
  }
  if (record) {
    record.hasUnsaved = function () {
      return saving || getDirtyCount() > 0;
    };
  }

  function discardAll() {
    currentEditors.forEach(function (editor) {
      if (typeof editor.reset === 'function') editor.reset();
    });
    if (!view.hidden) shell.clearError();
    syncDirtyState();
    h.showMessage('Unsaved changes discarded.', 'info');
  }

  function saveForGuard() {
    if (saving && inFlight) return inFlight;
    if (typeof activeSave !== 'function') return Promise.resolve(false);
    return activeSave(stickyBar.saveButton, { skipReload: true });
  }

  function guardNavigation(action) {
    if (dirtyPromptOpen) return;
    const count = saving ? 0 : getDirtyCount();
    if (count === 0) {
      action();
      return;
    }
    dirtyPromptOpen = true;
    confirmUnsavedChangesModal(h, {
      count: count,
      save: saveForGuard,
      discard: discardAll,
      onSettle: function () {
        dirtyPromptOpen = false;
      },
    }).then(function (outcome) {
      dirtyPromptOpen = false;
      if (outcome === 'save' || outcome === 'discard') {
        action();
      }
    });
  }

  function paintPeriod() {
    periodLabel.textContent = '';
    periodLabel.appendChild(document.createTextNode(periodText(state.year, state.month)));
  }

  function reloadAfterSave() {
    onSaved();
    return load();
  }

  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoaded ? paintedNodes(list) : null;
    // The cards put back after a reload that fails offline keep their editors and their Save.
    const previousEditors = currentEditors;
    const previousSave = activeSave;
    const current = ++loads;
    currentEditors = [];
    activeSave = null;
    syncDirtyState();
    // The section's alert belongs to the view on screen: a reload after a save that
    // finishes while the graph is shown leaves the graph's own message alone.
    if (!view.hidden) shell.clearError();
    if (!view.hidden && typeof document !== 'undefined' && list.contains(document.activeElement)) {
      focusSectionHeading(shell.wrap);
    }
    list.innerHTML = '';
    list.appendChild(loadingRow(h, 'Loading meeting attendance…'));
    paintPeriod();
    let data;
    try {
      data = await readAttendance(ctx, state);
    } catch (err) {
      if (current !== loads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        currentEditors = previousEditors;
        activeSave = previousSave;
        syncDirtyState();
        if (!view.hidden) shell.clearError();
        return;
      }
      if (!view.hidden) shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Attendance unavailable.', err, function () {
        return load();
      });
      return;
    }
    if (current !== loads) return;
    hasLoaded = true;
    const painted = paintAttendance(list, data, state, canWrite, ctx, h, shell, reloadAfterSave, onSaved, {
      onDirtyChange: syncDirtyState,
      onSavingChange: function (isSaving, request) {
        saving = isSaving;
        inFlight = isSaving ? request : null;
        syncDirtyState();
      },
      shownPeriodKey: function () {
        return periodKey(state);
      },
    });
    currentEditors = painted.editors;
    activeSave = painted.save;
    syncDirtyState();
    if (askedDate) {
      const wanted = currentEditors.find(function (editor) {
        return editor.meeting.date === askedDate;
      });
      askedDate = '';
      if (wanted && !view.hidden) openAt(wanted.node.querySelector('.clm-ops-card-title'), wanted.node);
    }
  }

  prevButton.addEventListener('click', function () {
    guardNavigation(function () {
      stepPeriod(state, -1);
      load();
    });
  });
  nextButton.addEventListener('click', function () {
    guardNavigation(function () {
      stepPeriod(state, 1);
      load();
    });
  });
  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      guardNavigation(function () {
        load();
      });
    });
  }

  if (typeof ctx.registerDirtyGuard === 'function') {
    ctx.registerDirtyGuard({
      getDirtyCount: getDirtyCount,
      isSaving: function () {
        return saving;
      },
      save: saveForGuard,
      discard: discardAll,
      // For a shell without a question of its own: runs action, after Save or Discard when
      // there are changes.
      ask: guardNavigation,
      // The top bar's Refresh reads the Record view again, which would drop what was typed
      // there; while the graph is shown it leaves the Record view alone.
      reloadKeepsChanges: function () {
        return view.hidden;
      },
      sync: syncDirtyState,
      cleanup: beforeUnload.cleanup,
    });
  }

  await load();
  return load;
}

function attendanceMeetingTitle(meeting) {
  return meeting.kind === 'weekend' ? 'Weekend meeting' : 'Midweek meeting';
}

/** One count of an answer, or null for none (and for anything that is not a count). */
function attendanceCount(value) {
  return Number.isInteger(value) && value >= 0 && value <= MAX_ATTENDANCE_COUNT ? value : null;
}

function normalizeAttendanceMeeting(raw) {
  return {
    kind: raw.kind === 'weekend' ? 'weekend' : 'midweek',
    weekStart: raw.weekStart !== undefined && raw.weekStart !== null ? String(raw.weekStart) : '',
    date: raw.date !== undefined && raw.date !== null ? String(raw.date) : '',
    attendance: attendanceCount(raw.attendance),
    inPersonAttendance: attendanceCount(raw.inPersonAttendance),
    onlineAttendance: attendanceCount(raw.onlineAttendance),
    // Whether people were counted online recently, so an empty Online box is worth a word.
    onlineExpected: raw.onlineExpected === true,
    // Only in an attendant's answer: counts somebody else saved.
    inPersonLocked: raw.inPersonLocked === true,
    onlineLocked: raw.onlineLocked === true,
    skipped: raw.skipped === true,
    manualSkip: raw.manualSkip === true,
    skipReason: raw.skipReason !== undefined && raw.skipReason !== null ? String(raw.skipReason) : '',
    automaticSkip: raw.automaticSkip === true,
    automaticReason: raw.automaticReason !== undefined && raw.automaticReason !== null
      ? String(raw.automaticReason) : '',
    circuitVisit: raw.circuitVisit === true,
  };
}

/** The months (one or two) that an attendant's days, {from, to}, fall in. */
function attendanceMonths(days) {
  const months = [days.from, days.to].map(function (date) {
    return { year: Number(date.slice(0, 4)), month: Number(date.slice(5, 7)) };
  });
  return periodKey(months[0]) === periodKey(months[1]) ? [months[0]] : months;
}

/**
 * The answer to show: the month on screen, or for an attendant the meetings of their days,
 * the newest first. Their days move on at midnight in the congregation's time zone, so the
 * answer's own days have the last word (state.entry follows them).
 */
async function readAttendance(ctx, state) {
  const read = function (period) {
    return ctx.request('GET', '/attendance', {
      query: { month: String(period.month), year: String(period.year) },
    });
  };
  if (!state.entry) return read(state);
  let asked = attendanceMonths(state.entry);
  let answers = await Promise.all(asked.map(read));
  const days = answers[answers.length - 1] && answers[answers.length - 1].attendanceEntry;
  if (days && ISO_DATE_PATTERN.test(String(days.from)) && ISO_DATE_PATTERN.test(String(days.to))) {
    const months = attendanceMonths(days);
    state.entry = { from: String(days.from), to: String(days.to) };
    if (months.map(periodKey).join() !== asked.map(periodKey).join()) {
      asked = months;
      answers = await Promise.all(asked.map(read));
    }
  }
  const meetings = [].concat.apply([], answers.map(function (answer) {
    return answer && Array.isArray(answer.meetings) ? answer.meetings : [];
  })).filter(function (meeting) {
    return meeting.weekStart >= state.entry.from && meeting.date <= state.entry.to;
  });
  return {
    meetings: meetings.reverse(),
    // Only the month it falls in names the Memorial.
    memorial: answers.map(function (answer) { return answer && answer.memorial; }).find(Boolean),
  };
}

/** Whether a meeting has a total but neither count, as all did before plugin 0.1.307. */
function isTotalOnly(meeting) {
  return meeting.attendance !== null && meeting.inPersonAttendance === null && meeting.onlineAttendance === null;
}

/**
 * What a card's boxes say, as WordPress stores it. With both boxes empty an old total
 * stays: a digit typed and taken back must not delete it.
 */
function attendanceEntered(meeting, values) {
  const count = function (text) {
    return text.trim() === '' ? null : Number(text);
  };
  const inPerson = count(values.inPerson);
  const online = count(values.online);
  let attendance = null;
  if (inPerson !== null || online !== null) attendance = (inPerson || 0) + (online || 0);
  else if (!values.skipped && isTotalOnly(meeting)) attendance = meeting.attendance;
  return {
    attendance: attendance,
    inPersonAttendance: inPerson,
    onlineAttendance: online,
    skipped: values.skipped,
    // A reason left in the hidden box of a meeting that is not skipped is not a change.
    skipReason: values.skipped ? values.skipReason : '',
  };
}

/** What WordPress had when the card was painted, in the same shape. */
function attendanceShown(meeting) {
  return {
    attendance: meeting.attendance,
    inPersonAttendance: meeting.inPersonAttendance,
    onlineAttendance: meeting.onlineAttendance,
    skipped: meeting.manualSkip,
    skipReason: meeting.manualSkip ? meeting.skipReason : '',
  };
}

/**
 * The one count still missing on a card. Online is missed only where people have been counted
 * online recently; in person always, so an Online 0 on its own is not taken for a full count.
 */
function attendanceMissing(meeting, values) {
  const entered = attendanceEntered(meeting, values);
  const hasInPerson = entered.inPersonAttendance !== null;
  if (entered.skipped || hasInPerson === (entered.onlineAttendance !== null)) return '';
  if (!hasInPerson) return 'In person not entered yet';
  return meeting.onlineExpected ? 'Online not entered yet' : '';
}

function paintAttendance(list, data, state, canWrite, ctx, h, shell, reload, onSaved, hooks) {
  const onDirtyChange = hooks && typeof hooks.onDirtyChange === 'function' ? hooks.onDirtyChange : function () {};
  const onSavingChange = hooks && typeof hooks.onSavingChange === 'function' ? hooks.onSavingChange : function () {};
  list.innerHTML = '';
  const rows = Array.isArray(data && data.meetings) ? data.meetings : [];
  const meetings = rows.map(normalizeAttendanceMeeting);
  const memorial = data && data.memorial && Number.isInteger(data.memorial.year)
    ? memorialCard(h, ctx, shell, data.memorial)
    : null;
  if (meetings.length === 0) {
    list.appendChild(h.text('p', 'clm-ops-message', state.entry
      ? 'There is no meeting to enter yet. A meeting appears here on the day it is held.'
      : 'There are no meetings to record for this month.'));
    if (memorial) list.appendChild(memorial);
    return { editors: [], save: null };
  }

  const editors = meetings.map(function (meeting) {
    return renderAttendanceCard(h, meeting, canWrite, onDirtyChange, Boolean(state.entry));
  });
  editors.forEach(function (editor) {
    list.appendChild(editor.node);
  });

  if (!canWrite) {
    if (memorial) list.appendChild(memorial);
    list.appendChild(readOnlyPanel(
      h,
      'Read-only',
      'This device may view meeting attendance but not change it.'
    ));
    return { editors: editors, save: null };
  }

  const saveButton = confirmButton('Save attendance', 'Confirm save', function () {
    doSave(saveButton, { skipReload: false });
  });
  saveButton.classList.add('clm-ops-primary');
  list.appendChild(saveButton);
  // Below the month's own Save: the Memorial is saved in its dialog.
  if (memorial) list.appendChild(memorial);

  function doSave(button, opts) {
    const skipReload = Boolean(opts && opts.skipReload);
    shell.clearError();
    const validation = validateAttendance(editors);
    if (validation.error) {
      shell.showError(new Error(validation.error));
      return Promise.resolve(false);
    }
    if (validation.changes.length === 0) {
      shell.showError(new Error('No changes to save.'));
      return Promise.resolve(false);
    }
    if (validation.changes.length > MAX_ATTENDANCE_BATCH) {
      shell.showError(new Error('Too many meetings changed at once. Save in smaller batches.'));
      return Promise.resolve(false);
    }
    // Fail closed: re-check the write scope at fire time.
    if (!attendanceAccess(ctx).write) {
      shell.showError(new Error('This device is no longer allowed to save meeting attendance.'));
      return Promise.resolve(false);
    }
    const isStickyButton = Boolean(button && button.classList && button.classList.contains('clm-ops-sticky-save'));
    if (button && !isStickyButton) button.disabled = true;
    saveButton.disabled = true;
    const sentKey = periodKey(state);
    // WordPress saves one month at a time: an attendant's days can fall in two. Each month's
    // cards take the answer as soon as it comes, so a refusal of the next one undoes nothing.
    const batches = attendanceMonthBatches(validation.changes, state);
    const request = batches.reduce(function (before, batch) {
      return before.then(function () {
        return ctx.request('PUT', '/attendance', {
          body: { month: batch.month, year: batch.year, meetings: batch.changes.map(function (change) { return change.input; }) },
        });
      }).then(function (answer) {
        const stored = new Map((answer && Array.isArray(answer.meetings) ? answer.meetings : []).map(function (raw) {
          return [raw.kind + '|' + raw.weekStart, raw];
        }));
        // The cards stay when the month is not read again here (the caller leaves, or reads it
        // itself): they no longer count as unsaved, though anything typed since they were sent does.
        batch.changes.forEach(function (change) {
          change.editor.saved(change.values, stored.get(change.input.kind + '|' + change.input.weekStart) || null);
        });
      });
    }, Promise.resolve()).then(function () {
      h.showMessage('Attendance saved.', 'success');
      onSavingChange(false);
      // Another month may be on screen by now, with changes of its own: leave it be. So are counts
      // typed while these were on their way: the saved cards have their answer already, and reading
      // the month again would empty the others.
      const typedMeanwhile = editors.some(function (editor) {
        return !attendanceUnchanged(editor.meeting, editor.read());
      });
      if (skipReload || typedMeanwhile || (hooks && hooks.shownPeriodKey && hooks.shownPeriodKey() !== sentKey)) {
        if (button && !isStickyButton) button.disabled = false;
        saveButton.disabled = false;
        if (typeof onSaved === 'function') onSaved();
      } else {
        reload();
      }
      return true;
    }).catch(function (err) {
      if (button && !isStickyButton) button.disabled = false;
      saveButton.disabled = false;
      onSavingChange(false);
      onDirtyChange();
      shell.showError(err);
      return false;
    });
    onSavingChange(true, request);
    return request;
  }

  return { editors: editors, save: doSave };
}

/** Why an attendant cannot change a count, or '' when both are open to them. */
function attendanceLockText(meeting) {
  if (meeting.inPersonLocked && meeting.onlineLocked) return 'Both counts were entered by someone else, so you cannot change them.';
  if (!meeting.inPersonLocked && !meeting.onlineLocked) return '';
  return (meeting.inPersonLocked ? 'In person' : 'Online') + ' was entered by someone else, so you cannot change it.';
}

/** The changed cards by the calendar month of their meeting, the oldest first; without a date, the month on screen. */
function attendanceMonthBatches(changes, state) {
  const batches = new Map();
  changes.forEach(function (change) {
    const date = ISO_DATE_PATTERN.exec(change.editor.meeting.date);
    const period = date ? { year: Number(date[1]), month: Number(date[2]) } : { year: state.year, month: state.month };
    const key = periodKey(period);
    if (!batches.has(key)) batches.set(key, { year: period.year, month: period.month, changes: [] });
    batches.get(key).changes.push(change);
  });
  return Array.from(batches.values()).sort(function (a, b) {
    return (a.year - b.year) * 12 + a.month - b.month;
  });
}

function attendanceUnchanged(meeting, values) {
  const entered = attendanceEntered(meeting, values);
  const shown = attendanceShown(meeting);
  return Object.keys(shown).every(function (key) {
    return entered[key] === shown[key];
  });
}

function renderAttendanceCard(h, meeting, enabled, onDirtyChange, attendant) {
  const notifyDirty = typeof onDirtyChange === 'function' ? onDirtyChange : function () {};
  const node = document.createElement('div');
  node.className = 'clm-ops-card';
  const head = document.createElement('div');
  head.className = 'clm-ops-card-head';
  head.appendChild(h.text('h3', 'clm-ops-card-title', attendanceMeetingTitle(meeting)));
  const unsavedBadge = createUnsavedBadge();
  node.appendChild(head);
  if (meeting.date) {
    node.appendChild(h.text('p', 'clm-ops-card-date', friendlyDate(meeting.date)));
  }
  if (meeting.circuitVisit) {
    node.appendChild(h.text('p', 'clm-ops-note', 'Circuit overseer visit this week.'));
  }
  if (meeting.automaticSkip && meeting.attendance === null) {
    const autoReason = meeting.automaticReason ? ': ' + meeting.automaticReason : '';
    node.appendChild(h.text('p', 'clm-ops-note', 'Not held' + autoReason));
  } else if (attendant && meeting.skipped) {
    node.appendChild(h.text('p', 'clm-ops-note', 'No meeting held.'));
  }
  // The whole meeting is closed to an attendant: skipped, or only a total.
  const closed = attendant && (meeting.skipped || isTotalOnly(meeting));

  const counts = document.createElement('div');
  counts.className = 'clm-ops-attendance-counts';
  const inPersonInput = countField('In person');
  const onlineInput = countField('Online');
  if (!closed) {
    node.appendChild(counts);
    const lock = attendant ? attendanceLockText(meeting) : '';
    if (lock) node.appendChild(h.text('p', 'clm-ops-note', lock));
  }

  function countField(label) {
    const wrap = document.createElement('label');
    wrap.className = 'clm-ops-field';
    wrap.appendChild(h.text('span', 'clm-ops-field-label', label));
    const input = document.createElement('input');
    input.type = 'text';
    input.inputMode = 'numeric';
    wrap.appendChild(input);
    counts.appendChild(wrap);
    return input;
  }

  const totalLine = h.text('p', 'clm-ops-attendance-total', '');
  node.appendChild(totalLine);
  const missingLine = h.text('p', 'clm-ops-note', '');
  node.appendChild(missingLine);
  if (closed) {
    node.appendChild(h.text('p', 'clm-ops-note', 'Only an elder, the Secretary or the Coordinator can change this.'));
  }

  const skip = labeledCheckbox(h, 'No meeting held', meeting.manualSkip, enabled);
  if (!attendant) node.appendChild(skip.wrap);

  const reasonWrap = document.createElement('label');
  reasonWrap.className = 'clm-ops-field';
  reasonWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Reason (optional)'));
  const reasonInput = document.createElement('input');
  reasonInput.type = 'text';
  reasonInput.value = meeting.skipReason;
  reasonInput.disabled = !enabled;
  reasonWrap.appendChild(reasonInput);
  if (!attendant) node.appendChild(reasonWrap);

  function readValues() {
    return {
      inPerson: inPersonInput.value,
      online: onlineInput.value,
      skipped: skip.input.checked,
      skipReason: reasonInput.value,
    };
  }

  function show(count) {
    return count === null ? '' : String(count);
  }

  function syncUnsaved() {
    const values = readValues();
    const isDirty = enabled && !attendanceUnchanged(meeting, values);
    unsavedBadge.hidden = !isDirty;
    if (isDirty) {
      if (unsavedBadge.parentNode !== head) head.appendChild(unsavedBadge);
    } else if (unsavedBadge.parentNode) {
      unsavedBadge.parentNode.removeChild(unsavedBadge);
    }
    node.classList.toggle('clm-ops-card--dirty', isDirty);
    const entered = attendanceEntered(meeting, values);
    const oldTotal = entered.attendance !== null && entered.inPersonAttendance === null && entered.onlineAttendance === null;
    totalLine.hidden = entered.attendance === null;
    totalLine.textContent = 'Total: ' + show(entered.attendance)
      + (oldTotal && enabled && !attendant ? '. It was entered as one number. Counts entered here replace it.' : '');
    missingLine.textContent = attendanceMissing(meeting, values);
    missingLine.hidden = missingLine.textContent === '';
  }

  function onFieldChange() {
    syncUnsaved();
    notifyDirty();
  }

  // The counts a tick on "No meeting held" took out, for when it is taken back.
  let heldCounts = null;
  function syncReason() {
    const skipped = skip.input.checked;
    reasonWrap.style.display = skipped ? '' : 'none';
    if (skipped) {
      if (heldCounts === null) heldCounts = [inPersonInput.value, onlineInput.value];
      inPersonInput.value = '';
      onlineInput.value = '';
    } else if (heldCounts !== null) {
      inPersonInput.value = heldCounts[0];
      onlineInput.value = heldCounts[1];
      heldCounts = null;
    }
    inPersonInput.disabled = !enabled || skipped || meeting.inPersonLocked;
    onlineInput.disabled = !enabled || skipped || meeting.onlineLocked;
  }
  function paintStored() {
    heldCounts = null;
    skip.input.checked = meeting.manualSkip === true;
    reasonInput.value = meeting.skipReason;
    inPersonInput.value = show(meeting.inPersonAttendance);
    onlineInput.value = show(meeting.onlineAttendance);
    syncReason();
    syncUnsaved();
  }
  skip.input.addEventListener('change', function () {
    syncReason();
    onFieldChange();
  });
  [inPersonInput, onlineInput].forEach(function (input) {
    input.addEventListener('input', function () {
      input.value = input.value.replace(/[^0-9]/g, '').slice(0, MAX_ATTENDANCE_DIGITS);
      onFieldChange();
    });
    input.addEventListener('change', onFieldChange);
  });
  reasonInput.addEventListener('input', onFieldChange);
  reasonInput.addEventListener('change', onFieldChange);
  paintStored();

  return {
    node: node,
    meeting: meeting,
    read: readValues,
    /**
     * WordPress saved what was sent and answered the meeting as it is now, which can hold a
     * count somebody else saved meanwhile. A box not touched since it was sent shows it.
     */
    saved: function (sent, raw) {
      const typed = readValues();
      Object.assign(meeting, raw ? normalizeAttendanceMeeting(raw) : attendanceEntered(meeting, sent), raw ? {} : { manualSkip: sent.skipped });
      const skipTouched = typed.skipped !== sent.skipped;
      if (!skipTouched) paintStored();
      if (!skipTouched && !meeting.manualSkip) {
        if (typed.inPerson !== sent.inPerson) inPersonInput.value = typed.inPerson;
        if (typed.online !== sent.online) onlineInput.value = typed.online;
      }
      if (typed.skipReason !== sent.skipReason) reasonInput.value = typed.skipReason;
      syncUnsaved();
    },
    reset: paintStored,
  };
}

/** The way to the Memorial held in the month, from its week on; its figures are only read when it is opened. */
function memorialCard(h, ctx, shell, memorial) {
  const node = document.createElement('div');
  node.className = 'clm-ops-card';
  node.appendChild(h.text('h3', 'clm-ops-card-title', 'Memorial ' + memorial.year));
  if (ISO_DATE_PATTERN.test(String(memorial.date))) node.appendChild(h.text('p', 'clm-ops-card-date', friendlyDate(memorial.date)));
  const open = document.createElement('button');
  open.type = 'button';
  open.textContent = 'Memorial attendance';
  open.addEventListener('click', function () {
    open.disabled = true;
    shell.clearError();
    ctx.request('GET', '/attendance/memorial', { query: { year: String(memorial.year) } }).then(function (data) {
      open.disabled = false;
      // Another view or month may have come meanwhile.
      if (!node.isConnected || node.closest('[hidden]')) return;
      open.focus();
      openMemorialDialog(h, ctx, data);
    }).catch(function (err) {
      open.disabled = false;
      if (node.isConnected) shell.showError(err);
    });
  });
  node.appendChild(open);
  return node;
}

/** "Thursday, 2 April 2026: 149 (128 in person, 21 online), 2 partakers", as the Android app says it. */
function memorialYearText(year) {
  const inPerson = attendanceCount(year.inPersonAttendance);
  const online = attendanceCount(year.onlineAttendance);
  const total = attendanceCount(year.attendance);
  const partakers = attendanceCount(year.partakers);
  const parts = [];
  if (inPerson !== null) parts.push(inPerson + ' in person');
  if (online !== null) parts.push(online + ' online');
  return friendlyDate(year.date) + ': ' +
    (total === null ? 'attendance not recorded' : total + ' (' + parts.join(', ') + ')') + ', ' +
    (partakers === null ? 'partakers not recorded' : partakers + (partakers === 1 ? ' partaker' : ' partakers'));
}

/** Attendance and partakers at one year's Memorial, with the earlier years for whoever may see them. */
function openMemorialDialog(h, ctx, data) {
  const access = attendanceAccess(ctx);
  const shown = {
    date: ISO_DATE_PATTERN.test(String(data.date)) ? data.date : null,
    inPersonAttendance: attendanceCount(data.inPersonAttendance),
    onlineAttendance: attendanceCount(data.onlineAttendance),
    partakers: attendanceCount(data.partakers),
  };
  const box = openOpsModalShell(h, 'Memorial attendance ' + data.year);
  const dialog = box.dialog;

  function field(label, input) {
    const wrap = document.createElement('label');
    wrap.className = 'clm-ops-field';
    wrap.appendChild(h.text('span', 'clm-ops-field-label', label));
    wrap.appendChild(input);
    return wrap;
  }
  function countInput(value, locked) {
    const input = document.createElement('input');
    input.type = 'text';
    input.inputMode = 'numeric';
    input.value = value === null ? '' : String(value);
    input.disabled = !access.write || locked === true;
    input.addEventListener('input', function () {
      input.value = input.value.replace(/[^0-9]/g, '').slice(0, MAX_ATTENDANCE_DIGITS);
      showTotal();
      syncClearState();
    });
    return input;
  }

  // The event names the date; without one it is chosen with the counts.
  let dateInput = null;
  if (data.dateFromEvent === true) {
    dialog.appendChild(h.text('p', 'clm-ops-card-date', friendlyDate(shown.date)));
  } else {
    dateInput = document.createElement('input');
    dateInput.type = 'date';
    dateInput.value = shown.date || '';
    dateInput.min = data.year + '-01-01';
    dateInput.max = data.today < data.year + '-12-31' ? data.today : data.year + '-12-31';
    dateInput.disabled = !access.write;
    dateInput.addEventListener('input', function () { syncClearState(); });
    dialog.appendChild(field('Date', dateInput));
  }

  const counts = document.createElement('div');
  counts.className = 'clm-ops-attendance-counts';
  const inPerson = countInput(shown.inPersonAttendance, data.inPersonLocked);
  const online = countInput(shown.onlineAttendance, data.onlineLocked);
  const partakers = data.canWritePartakers === true ? countInput(shown.partakers, false) : null;
  counts.appendChild(field('In person', inPerson));
  counts.appendChild(field('Online', online));
  dialog.appendChild(counts);
  const total = h.text('p', 'clm-ops-attendance-total', '');
  dialog.appendChild(total);
  if (partakers) {
    dialog.appendChild(field('Partakers', partakers));
  } else if ('partakers' in data) {
    dialog.appendChild(h.text('p', 'clm-ops-attendance-total', 'Partakers: ' + (shown.partakers === null ? 'not recorded' : shown.partakers)));
    dialog.appendChild(h.text('p', 'clm-ops-note', 'Only the Coordinator or Secretary can enter the number of partakers.'));
  }
  if (data.inPersonLocked === true || data.onlineLocked === true) {
    dialog.appendChild(h.text('p', 'clm-ops-note', 'You cannot change a number that someone else entered.'));
  }
  const clearWarningText =
    // An attendant is not told the partakers, and WordPress keeps the record when there are any.
    'partakers' in data
      ? 'All counts are empty. Clearing removes the saved Memorial ' + data.year + ' record.'
      : 'All counts are empty. Clearing removes the saved attendance for the Memorial ' + data.year + '.';
  // On the page, empty, before its first words, or VoiceOver does not read them.
  const clearWarning = h.text('p', 'clm-ops-error clm-ops-memorial-clear-warning', '');
  clearWarning.setAttribute('role', 'status');
  clearWarning.setAttribute('aria-live', 'polite');
  dialog.appendChild(clearWarning);
  dialog.appendChild(h.text('p', 'clm-ops-note', 'These figures are kept apart from the midweek and weekend meetings and do not change their averages. Leave a box empty if it was not counted.'));

  function read(input) {
    return input.value.trim() === '' ? null : Number(input.value);
  }
  function hasCount(values) {
    return [values.inPersonAttendance, values.onlineAttendance, values.partakers].some(function (count) { return attendanceCount(count) !== null; });
  }
  function currentEntered() {
    return {
      date: dateInput ? (dateInput.value || null) : shown.date,
      inPersonAttendance: read(inPerson),
      onlineAttendance: read(online),
      partakers: partakers ? read(partakers) : shown.partakers,
    };
  }
  function present() {
    const typed = [read(inPerson), read(online)].filter(function (count) { return count !== null; });
    return typed.length === 0 ? null : typed.reduce(function (sum, count) { return sum + count; }, 0);
  }
  function showTotal() {
    total.hidden = present() === null;
    total.textContent = 'Total: ' + (present() === null ? '' : present());
  }
  let actions = null;
  function syncClearState() {
    const clearing = access.write && hasCount(shown) && !hasCount(currentEntered());
    const said = clearing ? clearWarningText : '';
    if (clearWarning.textContent !== said) clearWarning.textContent = said;
    if (!actions) return;
    actions.saveButton._disarm();
    actions.saveButton._setLabels(
      clearing ? 'Clear Memorial record' : 'Save Memorial attendance',
      clearing ? 'Confirm clear' : 'Confirm save'
    );
    actions.saveButton.classList.toggle('clm-app-button--danger', clearing);
    actions.saveButton.classList.toggle('clm-ops-primary', !clearing);
  }
  showTotal();

  const previous = Array.isArray(data.previous) ? data.previous : [];
  if (previous.length > 0) {
    dialog.appendChild(h.text('h4', 'clm-ops-card-title', 'Previous years'));
    const years = document.createElement('ul');
    years.className = 'clm-ops-years';
    // Without its bullets, VoiceOver only calls it a list when it is told so.
    years.setAttribute('role', 'list');
    previous.forEach(function (year) {
      years.appendChild(h.text('li', '', memorialYearText(year)));
    });
    dialog.appendChild(years);
  }
  dialog.appendChild(box.errBox);

  if (!access.write) {
    const closeButton = document.createElement('button');
    closeButton.type = 'button';
    closeButton.textContent = 'Close';
    dialog.appendChild(closeButton);
    const close = mountOverlayModal(box.overlay, closeButton);
    closeButton.addEventListener('click', function () { close(); });
    return;
  }

  actions = attachModalSaveActions(box, {
    saveLabel: 'Save Memorial attendance',
    confirmLabel: 'Confirm save',
    onConfirm: submit,
  });
  syncClearState();
  function submit() {
    box.showError('');
    const entered = currentEntered();
    // Without a count WordPress keeps nothing; emptying counts that were there clears the year.
    if (!hasCount(entered) && !hasCount(shown)) {
      box.showError('Enter at least one count.');
      return;
    }
    if (entered.partakers !== null && entered.partakers > (present() || 0)) {
      box.showError('There cannot be more partakers than people who attended.');
      return;
    }
    // Fail closed: re-check the access at fire time.
    if (!attendanceAccess(ctx).write) {
      box.showError('This device is no longer allowed to save meeting attendance.');
      return;
    }
    box.setSaving(true);
    ctx.request('PUT', '/attendance/memorial', {
      body: Object.assign({ year: data.year }, entered, { expected: shown }),
    }).then(function (saved) {
      box.setSaving(false);
      actions.close();
      // The answer decides: a number that somebody else entered meanwhile is kept.
      h.showMessage(hasCount(entered) || hasCount(saved || {}) ? 'Memorial attendance saved.' : 'Memorial attendance cleared.', 'success');
    }).catch(function (err) {
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }
  actions.mount(inPerson.disabled ? null : inPerson);
}

/** Only changed meetings are sent; a changed meeting with no count and no skip clears its entry. */
function validateAttendance(editors) {
  const changes = [];
  // No reason is null to WordPress.
  const wire = function (state) {
    return Object.assign({}, state, { skipReason: state.skipReason || null });
  };
  for (let i = 0; i < editors.length; i += 1) {
    const editor = editors[i];
    const meeting = editor.meeting;
    const values = editor.read();
    if (attendanceUnchanged(meeting, values)) {
      continue;
    }
    if (!meeting.weekStart) {
      return { changes: [], error: 'A meeting is missing its week reference. Refresh and try again.' };
    }
    const label = attendanceMeetingTitle(meeting).toLowerCase() + ' on ' + (meeting.date || meeting.weekStart);
    const entered = attendanceEntered(meeting, values);
    if ([entered.inPersonAttendance, entered.onlineAttendance].some(function (count) {
      return count !== null && (!Number.isInteger(count) || count < 0 || count > MAX_ATTENDANCE_COUNT);
    })) {
      return { changes: [], error: 'Check the attendance for the ' + label + '.' };
    }
    if (entered.attendance !== null && entered.attendance > MAX_ATTENDANCE_COUNT) {
      return { changes: [], error: 'In person and online together cannot be more than ' + MAX_ATTENDANCE_COUNT + ' for the ' + label + '.' };
    }
    entered.skipReason = entered.skipReason.trim();
    if (codePoints(entered.skipReason) > MAX_SKIP_REASON) {
      return { changes: [], error: 'The reason for the ' + label + ' is too long.' };
    }
    changes.push({
      editor: editor,
      values: values,
      // expected: what was on the card, so WordPress can tell when somebody else changed it meanwhile.
      input: Object.assign({ kind: meeting.kind, weekStart: meeting.weekStart }, wire(entered), { expected: wire(attendanceShown(meeting)) }),
    });
  }
  return { changes: changes, error: null };
}

/* ------------------------------------------------------------------ */
/* 6b. Attendance graphs                                               */
/* ------------------------------------------------------------------ */

const SVG_NS = 'http://www.w3.org/2000/svg';
// The current service year and the five before it, as WordPress offers.
const SERVICE_YEAR_CHOICES = 6;
const ATTENDANCE_RANGES = [3, 6, 12];
const DEFAULT_ATTENDANCE_RANGE = 6;
// Twelve months hold about 104 meetings; the Android app refuses more than 130 too.
const MAX_RECENT_MEETINGS = 130;
const MAX_RECENT_SPAN_DAYS = 400;
const MAX_MONTH_MEETINGS = 31;
const DAY_MS = 86400000;
const ISO_DATE_PATTERN = /^(\d{4})-(\d{2})-(\d{2})$/;
const DAY_NAMES = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const MONTH_SHORT = MONTH_NAMES.map(function (name) {
  return name.slice(0, 3);
});
const ATTENDANCE_SHAPE_ERROR = 'WordPress sent the attendance figures in an unexpected form.';
const ATTENDANCE_KINDS = [
  { kind: 'midweek', label: 'Midweek meeting', name: 'Midweek' },
  { kind: 'weekend', label: 'Weekend meeting', name: 'Weekend' },
];
// The lines of each graph once in person and online are counted apart: the total, then its two parts.
const SPLIT_LINES = [
  { kind: 'total', part: null, label: 'Total', name: 'Total' },
  { kind: 'in-person', part: 'inPerson', label: 'In person', name: 'In person' },
  { kind: 'online', part: 'online', label: 'Online', name: 'Online' },
];
// Dashes tell the lines apart without colour; a line not named here is solid.
const CHART_DASHES = { weekend: '8 5', 'in-person': '7 4', online: '2 4' };
// Where each line starts and ends in the legend of three, so that its dashes stand evenly round the marker.
const LEGEND_ENDS = { total: [5, 35], 'in-person': [5.5, 34.5], online: [7, 33] };
const S88_COLUMNS = [
  'Month', 'Midweek meetings', 'Midweek total', 'Midweek weekly average',
  'Weekend meetings', 'Weekend total', 'Weekend weekly average',
];

// Chart layout, in CSS pixels: the SVG is drawn at the width it is shown at, so these
// sizes are the sizes on screen. Text widths are estimated rather than measured (no
// getBBox), so the iPhone and the jsdom tests lay a chart out identically.
// CHART_FONT goes with the app's normal text of CHART_PAGE_FONT; larger text makes the chart's
// numbers larger with it (chartType).
const CHART_FONT = 15;
const CHART_PAGE_FONT = 18;
const CHART_FONT_MAX = 30;
const CHART_LINE_HEIGHT = 1.2;
const CHART_CHAR_WIDTH = 0.62;
const CHART_FALLBACK_WIDTH = 640;
const CHART_MIN_WIDTH = 280;
const CHART_MAX_WIDTH = 900;
const CHART_LABEL_GAP = 8;
const CHART_MARKER = 4.5;
const CHART_MARKER_ROOM = 14;
const CHART_VALUE_GAP = 9;
// A dashed line shorter than this shows too few of its dashes to be told from another.
const CHART_SHORT_STRETCH = 34;

/**
 * The Graph view: "Monthly averages" (one service year, as on the S-88) and "Every meeting"
 * (each headcount over the last 3, 6 or 12 months). Each view asks the server once, when it
 * is first shown; switching between views reuses what was loaded, and each view's Refresh
 * asks again. The figures live only in this section's memory.
 */
function createAttendanceGraph(ctx, h, shell, host) {
  const panels = {
    averages: createAveragesPanel(ctx, h, shell),
    meetings: createMeetingsPanel(ctx, h, shell),
  };
  let shown = 'averages';
  panels.meetings.node.hidden = true;
  const choice = viewSwitch('Graph', [
    { value: 'averages', label: 'Monthly averages' },
    { value: 'meetings', label: 'Every meeting' },
  ], shown, function (value) {
    shown = value;
    shell.clearError();
    panels.averages.node.hidden = value !== 'averages';
    panels.meetings.node.hidden = value !== 'meetings';
    panels[value].show();
  });
  choice.node.classList.add('clm-ops-segmented--secondary');
  host.appendChild(choice.node);
  host.appendChild(panels.averages.node);
  host.appendChild(panels.meetings.node);
  return {
    show: function () {
      panels[shown].show();
    },
    /** The view on screen loads now; the other one when it is next shown. */
    reload: function (reloadOptions) {
      panels[shown === 'averages' ? 'meetings' : 'averages'].invalidate();
      return panels[shown].load(reloadOptions);
    },
    invalidate: function () {
      panels.averages.invalidate();
      panels.meetings.invalidate();
    },
  };
}

/**
 * A row of buttons choosing one view. The chosen one carries aria-pressed="true"; nothing
 * is ever disabled for it, because the shell re-enables every button after a render.
 */
function viewSwitch(label, choices, selected, onSelect) {
  const group = document.createElement('div');
  group.className = 'clm-ops-segmented';
  group.setAttribute('role', 'group');
  group.setAttribute('aria-label', label);
  let current = selected;
  const buttons = choices.map(function (choice) {
    const button = document.createElement('button');
    button.type = 'button';
    button.textContent = choice.label;
    button.addEventListener('click', function () {
      if (current === choice.value) return;
      mark(choice.value);
      onSelect(choice.value);
    });
    group.appendChild(button);
    return button;
  });
  function mark(value) {
    current = value;
    buttons.forEach(function (button, index) {
      button.setAttribute('aria-pressed', choices[index].value === value ? 'true' : 'false');
    });
  }
  mark(selected);
  return { node: group };
}

/** True while node and every element around it are shown. */
function isOnScreen(node) {
  if (!node.isConnected) return false;
  for (let current = node; current; current = current.parentElement) {
    if (current.hidden) return false;
  }
  return true;
}

/**
 * One graph view's toolbar, status line and body, and its loading. A generation counter
 * drops an answer that arrives after a newer request (another year, a Refresh), and the
 * view's error goes to the section's alert only while the view is on screen.
 *
 * options: { loadingText, unavailableText, request(), normalize(raw), paint(body, data), redraw() }
 */
function createGraphPanel(h, shell, options) {
  const node = document.createElement('div');
  node.className = 'clm-ops-graph';
  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-graph-toolbar';
  let refreshButton = null;
  if (!options.hideInlineRefresh) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  node.appendChild(toolbar);
  const status = h.text('p', 'clm-ops-graph-status', '');
  status.setAttribute('role', 'status');
  node.appendChild(status);
  const body = document.createElement('div');
  body.className = 'clm-ops-graph-body';
  node.appendChild(body);

  const state = { data: null, error: null, loading: false, stale: false, generation: 0 };

  function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    state.generation += 1;
    const generation = state.generation;
    state.loading = true;
    state.stale = false;
    state.error = null;
    if (isOnScreen(node)) shell.clearError();
    status.textContent = options.loadingText;
    // Keep what is shown (dimmed) while it reloads, rather than letting the page jump.
    if (body.firstChild) body.setAttribute('aria-busy', 'true');
    let work;
    try {
      work = Promise.resolve(options.request());
    } catch (err) {
      work = Promise.reject(err);
    }
    return work.then(function (raw) {
      if (generation !== state.generation) return;
      state.data = options.normalize(raw);
      options.paint(body, state.data);
    }).catch(function (err) {
      if (generation !== state.generation) return;
      if (preserve && state.data !== null && isOpsNetworkFailure(err)) {
        if (isOnScreen(node)) shell.clearError();
        return;
      }
      state.data = null;
      state.error = err;
      renderOpsLoadError(h, shell, body, options.unavailableText, err, function () {
        return load();
      });
      if (isOnScreen(node)) shell.showError(err);
    }).then(function () {
      if (generation !== state.generation) return;
      state.loading = false;
      status.textContent = '';
      body.removeAttribute('aria-busy');
    });
  }

  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      load();
    });
  }

  return {
    node: node,
    toolbar: toolbar,
    load: load,
    /** Paint the loaded answer again (a new range), without asking the server. */
    repaint: function () {
      if (state.data !== null && !state.loading) options.paint(body, state.data);
    },
    show: function () {
      if (state.error) shell.showError(state.error);
      if (state.loading) return;
      if (state.stale || (state.data === null && state.error === null)) {
        // What is out of date is still better than nothing when WordPress cannot be reached.
        load({ preserveOnNetworkError: true });
        return;
      }
      if (state.data !== null) options.redraw();
    },
    /**
     * Counts were saved. A view on screen loads afresh now (the new generation also drops
     * an answer still on its way from before the save); a hidden one when next shown.
     */
    invalidate: function () {
      if (isOnScreen(node) && (state.data !== null || state.loading || state.error !== null)) {
        load();
        return;
      }
      if (state.data !== null || state.loading) state.stale = true;
    },
  };
}

function graphField(h, labelText, select) {
  const field = document.createElement('label');
  field.className = 'clm-ops-field';
  field.appendChild(h.text('span', 'clm-ops-field-label', labelText));
  field.appendChild(select);
  return field;
}

/** Monthly averages: one service year from GET /attendance/service-year, chart and S-88 table. */
function createAveragesPanel(ctx, h, shell) {
  let wanted = null; // null asks for the congregation's current service year
  let asked = null;
  let chart = null;
  const yearSelect = document.createElement('select');
  yearSelect.name = 'attendanceServiceYear';
  const yearField = graphField(h, 'Service year', yearSelect);
  // The choices come with the first answer, which names the current service year.
  yearField.hidden = true;

  const panel = createGraphPanel(h, shell, {
    hideInlineRefresh: hasTopbarRefresh(ctx),
    loadingText: 'Loading monthly averages…',
    unavailableText: 'Monthly averages unavailable.',
    request: function () {
      asked = wanted;
      return ctx.request('GET', '/attendance/service-year', { query: serviceYearQuery(asked) });
    },
    normalize: function (raw) {
      return normalizeServiceYearSummary(raw, asked);
    },
    paint: function (body, summary) {
      wanted = summary.serviceYear;
      fillServiceYears(yearSelect, summary);
      yearField.hidden = false;
      chart = paintServiceYear(body, summary, h);
    },
    redraw: function () {
      if (chart) chart.redrawIfResized();
    },
  });
  panel.toolbar.insertBefore(yearField, panel.toolbar.firstChild);
  yearSelect.addEventListener('change', function () {
    const year = Number(yearSelect.value);
    if (!Number.isInteger(year)) return;
    wanted = year;
    panel.load();
  });
  return panel;
}

/** Every meeting: GET /attendance/recent (12 months) once; 3 and 6 months are cut from it. */
function createMeetingsPanel(ctx, h, shell) {
  let months = DEFAULT_ATTENDANCE_RANGE;
  let chart = null;
  const rangeSelect = document.createElement('select');
  rangeSelect.name = 'attendanceRange';
  ATTENDANCE_RANGES.forEach(function (count) {
    const option = document.createElement('option');
    option.value = String(count);
    option.textContent = 'Last ' + count + ' months';
    rangeSelect.appendChild(option);
  });
  rangeSelect.value = String(months);

  const panel = createGraphPanel(h, shell, {
    hideInlineRefresh: hasTopbarRefresh(ctx),
    loadingText: 'Loading every meeting…',
    unavailableText: 'Meeting headcounts unavailable.',
    request: function () {
      return ctx.request('GET', '/attendance/recent', { query: {} });
    },
    normalize: normalizeRecentAttendance,
    paint: function (body, recent) {
      chart = paintRecentMeetings(body, sliceRecent(recent, months), h);
    },
    redraw: function () {
      if (chart) chart.redrawIfResized();
    },
  });
  panel.toolbar.insertBefore(graphField(h, 'Period', rangeSelect), panel.toolbar.firstChild);
  rangeSelect.addEventListener('change', function () {
    const count = Number(rangeSelect.value);
    if (ATTENDANCE_RANGES.indexOf(count) === -1) return;
    months = count;
    panel.repaint();
  });
  return panel;
}

function fillServiceYears(select, summary) {
  select.innerHTML = '';
  serviceYearChoices(summary.currentServiceYear, summary.serviceYear).forEach(function (year) {
    const option = document.createElement('option');
    option.value = String(year);
    option.textContent = serviceYearLabel(year);
    select.appendChild(option);
  });
  select.value = String(summary.serviceYear);
}

function figureText(value) {
  return value === null ? '—' : String(value);
}

function emptyGraph(h, message) {
  return h.text('p', 'clm-ops-graph-empty', message);
}

function paintServiceYear(body, summary, h) {
  body.innerHTML = '';
  let chart = null;
  const recorded = summary.months.some(function (month) {
    return month.midweek.average !== null || month.weekend.average !== null;
  });
  if (recorded) {
    const average = summary.averageAttendanceMonth;
    body.appendChild(h.text(
      'p',
      'clm-ops-graph-lead',
      'Average attendance each month: midweek ' + figureText(average.midweek) +
        ', weekend ' + figureText(average.weekend) + '.'
    ));
    if (hasSplitMonths(summary)) {
      chart = mountSplitCharts(body, serviceYearSplitModels(summary), h, 'this service year');
      body.appendChild(h.text(
        'p',
        'clm-ops-graph-note',
        'In person and Online are averages of only the meetings where that count was entered, so they may not add up to the total.'
      ));
    } else {
      chart = mountAttendanceChart(body, serviceYearChartModel(summary), h);
    }
  } else {
    body.appendChild(emptyGraph(h, 'No attendance has been recorded for this service year yet.'));
  }
  body.appendChild(serviceYearTable(summary, h));
  if (hasSplitMonths(summary)) body.appendChild(splitAveragesTable(summary, h));
  return chart;
}

function paintRecentMeetings(body, range, h) {
  body.innerHTML = '';
  body.appendChild(h.text('p', 'clm-ops-graph-lead', longDate(range.from) + ' to ' + longDate(range.to)));
  let chart = null;
  const counted = range.meetings.some(function (meeting) {
    return meeting.attendance !== null;
  });
  if (counted) {
    chart = hasSplitMeetings(range)
      ? mountSplitCharts(body, recentSplitModels(range), h, 'the last ' + range.months + ' months')
      : mountAttendanceChart(body, recentChartModel(range), h);
  } else {
    body.appendChild(emptyGraph(h, 'No meetings were counted in the last ' + range.months + ' months.'));
  }
  if (range.meetings.length > 0) body.appendChild(recentMeetingsList(range, h));
  return chart;
}

/** True when any month has a meeting counted in person or online. */
function hasSplitMonths(summary) {
  return summary.months.some(monthHasSplit);
}

function monthHasSplit(month) {
  return ATTENDANCE_KINDS.some(function (entry) {
    return month[entry.kind].inPerson.meetings > 0 || month[entry.kind].online.meetings > 0;
  });
}

/** True when any meeting of the shown period has a count in person or online. */
function hasSplitMeetings(range) {
  return range.meetings.some(isSplitMeeting);
}

function isSplitMeeting(meeting) {
  return meeting.inPerson !== null || meeting.online !== null;
}

/**
 * Two graphs, one under the other: Midweek and Weekend, each with its total and the counts in
 * person and online. A kind without any counted meeting gets a sentence instead.
 */
function mountSplitCharts(parent, models, h, period) {
  const charts = [];
  models.forEach(function (model) {
    parent.appendChild(h.text('h3', 'clm-ops-chart-title', model.title));
    if (model.empty) {
      parent.appendChild(emptyGraph(h, 'No ' + model.title.toLowerCase() + ' meetings were counted in ' + period + '.'));
      return;
    }
    charts.push(mountAttendanceChart(parent, model, h));
  });
  return {
    redrawIfResized: function () {
      charts.forEach(function (chart) {
        chart.redrawIfResized();
      });
    },
  };
}

/** Beside the S-88, which has only totals: the averages in person and online, for the months that have any. */
function splitAveragesTable(summary, h) {
  const table = document.createElement('table');
  table.className = 'clm-ops-table clm-ops-table--split';
  table.appendChild(tableCaption(h, 'In person and online averages', 'Service year ' + serviceYearLabel(summary.serviceYear)));
  table.appendChild(splitAveragesHead(h));
  const rows = document.createElement('tbody');
  summary.months.filter(monthHasSplit).forEach(function (month) {
    const row = document.createElement('tr');
    const name = h.text('th', '', MONTH_NAMES[month.month - 1].slice(0, 3) + ' ' + month.year);
    name.scope = 'row';
    row.appendChild(name);
    ATTENDANCE_KINDS.forEach(function (entry) {
      row.appendChild(h.text('td', '', figureText(month[entry.kind].inPerson.average)));
      row.appendChild(h.text('td', '', figureText(month[entry.kind].online.average)));
    });
    rows.appendChild(row);
  });
  table.appendChild(rows);
  return scrollRegion('In person and online averages', table);
}

/** Midweek and Weekend, each over its two columns, so that the table fits a phone. */
function splitAveragesHead(h) {
  const head = document.createElement('thead');
  const kinds = document.createElement('tr');
  const parts = document.createElement('tr');
  function heading(row, title, scope) {
    const cell = h.text('th', '', title);
    cell.scope = scope;
    row.appendChild(cell);
    return cell;
  }
  heading(kinds, 'Month', 'col').rowSpan = 2;
  ATTENDANCE_KINDS.forEach(function (entry) {
    heading(kinds, entry.name, 'colgroup').colSpan = 2;
    heading(parts, 'In person', 'col');
    heading(parts, 'Online', 'col');
  });
  head.appendChild(kinds);
  head.appendChild(parts);
  return head;
}

function tableHead(h, columns) {
  const head = document.createElement('thead');
  const row = document.createElement('tr');
  columns.forEach(function (column) {
    const cell = h.text('th', column[1], column[0]);
    cell.scope = 'col';
    row.appendChild(cell);
  });
  head.appendChild(row);
  return head;
}

/** The S-88 table, with WordPress's columns: '—' where no meeting was counted. */
function serviceYearTable(summary, h) {
  const table = document.createElement('table');
  table.className = 'clm-ops-table clm-ops-table--s88';
  table.appendChild(tableCaption(
    h,
    'Congregation Meeting Attendance Record (S-88)',
    'Service year ' + serviceYearLabel(summary.serviceYear)
  ));
  table.appendChild(tableHead(h, S88_COLUMNS.map(function (title) {
    return [title, ''];
  })));

  const rows = document.createElement('tbody');
  summary.months.forEach(function (month) {
    const row = document.createElement('tr');
    const name = h.text('th', '', MONTH_NAMES[month.month - 1] + ' ' + month.year);
    name.scope = 'row';
    row.appendChild(name);
    ATTENDANCE_KINDS.forEach(function (entry) {
      const totals = month[entry.kind];
      const counted = totals.meetings > 0;
      row.appendChild(h.text('td', '', counted ? String(totals.meetings) : '—'));
      row.appendChild(h.text('td', '', counted ? String(totals.total) : '—'));
      row.appendChild(h.text('td', '', figureText(totals.average)));
    });
    rows.appendChild(row);
  });
  table.appendChild(rows);

  const foot = document.createElement('tfoot');
  const footRow = document.createElement('tr');
  const footName = h.text('th', '', 'Average attendance each month');
  footName.scope = 'row';
  footRow.appendChild(footName);
  ATTENDANCE_KINDS.forEach(function (entry) {
    footRow.appendChild(h.text('td', '', ''));
    footRow.appendChild(h.text('td', '', ''));
    footRow.appendChild(h.text('td', '', figureText(summary.averageAttendanceMonth[entry.kind])));
  });
  foot.appendChild(footRow);
  table.appendChild(foot);
  return scrollRegion('S-88 attendance record', table);
}

/**
 * Every meeting in the range as a table, newest first, behind a disclosure. With any count in
 * person or online in the range, those two stand before the total.
 */
function recentMeetingsList(range, h) {
  const split = hasSplitMeetings(range);
  const details = document.createElement('details');
  details.className = 'clm-ops-details';
  details.appendChild(h.text('summary', '', 'List of meetings (' + range.meetings.length + ')'));
  const table = document.createElement('table');
  table.className = 'clm-ops-table clm-ops-table--meetings' + (split ? ' clm-ops-table--split' : '');
  table.appendChild(tableCaption(h, 'Every meeting, newest first', longDate(range.from) + ' to ' + longDate(range.to)));
  table.appendChild(tableHead(h, [['Date', ''], ['Meeting', 'clm-ops-table-text']].concat(
    split ? [['In person', ''], ['Online', ''], ['Total', '']] : [['Attendance', '']]
  )));
  const rows = document.createElement('tbody');
  range.meetings.slice().reverse().forEach(function (meeting) {
    const row = document.createElement('tr');
    // The Meeting column says which meeting, so the date leaves out the weekday to stay narrow.
    const date = h.text('th', '', split ? shortDate(meeting.date) : longDate(meeting.date));
    date.scope = 'row';
    row.appendChild(date);
    row.appendChild(h.text('td', 'clm-ops-table-text', kindName(meeting.kind) +
      (meeting.circuitVisit ? ' (circuit visit week)' : '')));
    if (split) {
      row.appendChild(h.text('td', '', figureText(meeting.inPerson)));
      row.appendChild(h.text('td', '', figureText(meeting.online)));
    }
    row.appendChild(h.text('td', '', meetingCountText(meeting)));
    rows.appendChild(row);
  });
  table.appendChild(rows);
  details.appendChild(scrollRegion('Meetings', table));
  return details;
}

/** A caption in two lines that each wrap within the screen, though a wide table scrolls sideways. */
function tableCaption(h, title, subtitle) {
  const caption = document.createElement('caption');
  caption.appendChild(h.text('span', 'clm-ops-table-title', title));
  caption.appendChild(h.text('span', 'clm-ops-table-subtitle', subtitle));
  return caption;
}

function scrollRegion(label, table) {
  const region = document.createElement('div');
  region.className = 'clm-ops-table-scroll';
  region.setAttribute('role', 'region');
  region.setAttribute('aria-label', label);
  // Focusable so the table can be scrolled sideways from a keyboard on a narrow screen.
  region.tabIndex = 0;
  region.appendChild(table);
  return region;
}

function kindName(kind) {
  return kind === 'weekend' ? 'Weekend' : 'Midweek';
}

function meetingCountText(meeting) {
  if (meeting.attendance !== null) return String(meeting.attendance);
  return meeting.skipped ? 'Not held' : 'Not recorded';
}

/** One meeting in the words the Android app uses: "Thursday, 12 November 2026 · Midweek · 101". */
function meetingLine(meeting) {
  return friendlyDate(meeting.date) + ' · ' + kindName(meeting.kind) + ' · ' + meetingCountText(meeting) +
    (meeting.circuitVisit ? ' (circuit visit week)' : '');
}

/**
 * One meeting of a graph that has all three counts, each named:
 * "Thursday, 12 November 2026 · In person 90 · Online 11 · Total 101".
 */
function splitMeetingLine(meeting) {
  const counts = meeting.attendance === null
    ? [meetingCountText(meeting)]
    : [splitCountText('In person', meeting.inPerson), splitCountText('Online', meeting.online), splitCountText('Total', meeting.attendance)];
  return [friendlyDate(meeting.date)].concat(counts).join(' · ') + (meeting.circuitVisit ? ' (circuit visit week)' : '');
}

/** A count nobody entered is said to be missing; it is never a nought. A name and its number stay on one line. */
function splitCountText(name, count) {
  return count === null ? name + ' not entered' : (name + ' ' + count).replace(/ /g, '\u00a0');
}

function averageText(totals) {
  return 'average ' + totals.average + ' · ' + totals.meetings + (totals.meetings === 1 ? ' meeting' : ' meetings');
}

function monthLine(month) {
  function kindText(totals) {
    if (totals.meetings === 0) return 'no meetings counted';
    return averageText(totals) + ' · ' + totals.total + ' in all';
  }
  return MONTH_NAMES[month.month - 1] + ' ' + month.year + '. Midweek: ' + kindText(month.midweek) +
    '. Weekend: ' + kindText(month.weekend) + '.';
}

/** "November 2026. In person: average 95 · 2 meetings. Online: … Total: …", for one kind of meeting. */
function splitMonthLine(month, kind) {
  const totals = month[kind];
  const name = MONTH_NAMES[month.month - 1] + ' ' + month.year + '. ';
  if (totals.meetings === 0) return name + 'No meetings counted.';
  function partText(label, part) {
    return label + ': ' + (part.meetings === 0 ? 'not entered' : averageText(part)) + '. ';
  }
  return name + partText('In person', totals.inPerson) + partText('Online', totals.online) + 'Total: ' + averageText(totals) + '.';
}

function rangeSentence(name, values) {
  const counted = values.filter(function (value) {
    return value !== null;
  });
  if (counted.length === 0) return name + ': none counted.';
  return name + ': lowest ' + Math.min.apply(null, counted) + ', highest ' + Math.max.apply(null, counted) + '.';
}

function seriesSentences(series) {
  return series.map(function (entry) {
    return rangeSentence(entry.name, entry.points.map(function (point) {
      return point.y;
    }));
  }).join(' ');
}

/** The highest total of either meeting, so that both graphs of a period get the same scale. */
function highestTotal(totals) {
  return Math.max.apply(null, totals.filter(function (total) {
    return total !== null;
  }));
}

/** The two chart models of a service year whose meetings were counted in person and online. */
function serviceYearSplitModels(summary) {
  const base = serviceYearChartModel(summary);
  const year = summary.serviceYear;
  const highest = highestTotal([].concat.apply([], summary.months.map(function (month) {
    return [month.midweek.average, month.weekend.average, month.midweek.inPerson.average, month.weekend.inPerson.average,
      month.midweek.online.average, month.weekend.online.average];
  })));
  return ATTENDANCE_KINDS.map(function (entry) {
    const series = SPLIT_LINES.map(function (line) {
      return Object.assign({}, line, {
        points: summary.months.map(function (month, index) {
          const totals = month[entry.kind];
          return { x: base.targets[index].x, y: (line.part === null ? totals : totals[line.part]).average };
        }),
      });
    });
    return Object.assign({}, base, {
      title: entry.name,
      empty: summary.months.every(function (month) {
        return month[entry.kind].average === null;
      }),
      highest: highest,
      ariaLabel: 'Line graph of average ' + entry.kind + ' attendance each month, September ' + (year - 1) + ' to August ' +
        year + '. ' + seriesSentences(series) + ' The numbers are listed below.',
      series: series,
      targets: summary.months.map(function (month, index) {
        return { x: base.targets[index].x, text: splitMonthLine(month, entry.kind) };
      }),
    });
  });
}

/** Chart model for a service year: 12 month slots, September to August. */
function serviceYearChartModel(summary) {
  const slots = summary.months.length;
  function slotX(index) {
    return (index + 0.5) / slots;
  }
  const series = ATTENDANCE_KINDS.map(function (entry) {
    return {
      kind: entry.kind,
      label: entry.label,
      name: entry.name,
      points: summary.months.map(function (month, index) {
        return { x: slotX(index), y: month[entry.kind].average };
      }),
    };
  });
  const year = summary.serviceYear;
  return {
    ariaLabel: 'Line graph of average attendance each month, September ' + (year - 1) + ' to August ' + year +
      '. ' + seriesSentences(series) + ' The numbers are listed below.',
    hint: 'Tap the graph to see a month’s figures. With a keyboard, use the arrow keys.',
    emptyValueText: 'No month chosen',
    series: series,
    pointSpacing: 1 / slots,
    labelSpacing: 1 / slots,
    labelAnchor: 'start',
    xLabels: summary.months.map(function (month, index) {
      return { x: slotX(index), text: MONTH_SHORT[month.month - 1], year: month.year };
    }),
    ticks: [],
    targets: summary.months.map(function (month, index) {
      return { x: slotX(index), text: monthLine(month) };
    }),
  };
}

/** The two chart models of a period whose meetings were counted in person and online. */
function recentSplitModels(range) {
  const base = recentChartModel(range);
  const highest = highestTotal(range.meetings.map(function (meeting) {
    return meeting.attendance;
  }));
  return ATTENDANCE_KINDS.map(function (entry) {
    const placed = range.meetings.map(function (meeting, index) {
      return { x: base.targets[index].x, meeting: meeting };
    }).filter(function (item) {
      return item.meeting.kind === entry.kind;
    });
    const series = SPLIT_LINES.map(function (line) {
      return Object.assign({}, line, {
        points: placed.map(function (item) {
          return { x: item.x, y: item.meeting[line.part === null ? 'attendance' : line.part] };
        }),
      });
    });
    return Object.assign({}, base, {
      title: entry.name,
      empty: placed.every(function (item) {
        return item.meeting.attendance === null;
      }),
      highest: highest,
      ariaLabel: 'Line graph of attendance at every ' + entry.kind + ' meeting, ' + longDate(range.from) + ' to ' +
        longDate(range.to) + '. ' + seriesSentences(series) + ' The meetings are listed below.',
      series: series,
      targets: placed.map(function (item) {
        return { x: item.x, text: splitMeetingLine(item.meeting) };
      }),
    });
  });
}

/** Chart model for every meeting: x is the date within the range. */
function recentChartModel(range) {
  const start = isoDayNumber(range.from);
  const end = isoDayNumber(range.to);
  const span = Math.max(1, end - start);
  function dayX(day) {
    return (day - start) / span;
  }
  const series = ATTENDANCE_KINDS.map(function (entry) {
    return {
      kind: entry.kind,
      label: entry.label,
      name: entry.name,
      points: range.meetings.filter(function (meeting) {
        return meeting.kind === entry.kind;
      }).map(function (meeting) {
        return { x: dayX(isoDayNumber(meeting.date)), y: meeting.attendance };
      }),
    };
  });
  // A tick and a label on the first of each month in the window, evenly spaced; the
  // part-month the window starts in has neither.
  const labels = [];
  const ticks = [];
  const first = new Date(start * DAY_MS);
  let cursor = Date.UTC(first.getUTCFullYear(), first.getUTCMonth(), 1) / DAY_MS;
  while (cursor <= end) {
    const month = new Date(cursor * DAY_MS);
    if (cursor >= start) {
      if (cursor > start) ticks.push(dayX(cursor));
      labels.push({ x: dayX(cursor), text: MONTH_SHORT[month.getUTCMonth()], year: month.getUTCFullYear() });
    }
    cursor = Date.UTC(month.getUTCFullYear(), month.getUTCMonth() + 1, 1) / DAY_MS;
  }
  return {
    ariaLabel: 'Line graph of attendance at every meeting, ' + longDate(range.from) + ' to ' +
      longDate(range.to) + '. ' + seriesSentences(series) + ' The meetings are listed below.',
    hint: 'Tap the graph to see a meeting’s count. With a keyboard, use the arrow keys.',
    emptyValueText: 'No meeting chosen',
    series: series,
    pointSpacing: 7 / span,
    labelSpacing: 30.44 / span,
    labelAnchor: 'end',
    xLabels: labels,
    ticks: ticks,
    targets: range.meetings.map(function (meeting) {
      return { x: dayX(isoDayNumber(meeting.date)), text: meetingLine(meeting) };
    }),
  };
}

function svgNode(tag, attributes) {
  const node = document.createElementNS(SVG_NS, tag);
  Object.keys(attributes || {}).forEach(function (name) {
    // CSP style-src 'self' blocks style attributes; colours come from the stylesheet.
    if (name === 'style') throw new Error('Charts are styled by class, not by style attributes.');
    node.setAttribute(name, String(attributes[name]));
  });
  return node;
}

function svgText(text, attributes) {
  const node = svgNode('text', attributes);
  node.textContent = String(text);
  return node;
}

function round1(value) {
  return Math.round(value * 10) / 10;
}

function clampNumber(value, min, max) {
  return Math.min(max, Math.max(min, value));
}

/**
 * The size of a chart's numbers and what is measured with it. They grow with the reader's text,
 * but not past a tenth of the chart's width: the lines need the room beside the numbers, and the
 * tables under the graph hold the same figures at the full text size.
 */
function chartType(plot, measuredWidth) {
  const view = plot.ownerDocument.defaultView;
  const pageFont = view && view.getComputedStyle ? parseFloat(view.getComputedStyle(plot).fontSize) : NaN;
  const wanted = pageFont > 0 ? CHART_FONT * pageFont / CHART_PAGE_FONT : CHART_FONT;
  const largest = clampNumber(measuredWidth / 10, CHART_FONT, CHART_FONT_MAX);
  const font = round1(clampNumber(wanted, CHART_FONT, largest));
  return {
    font: font,
    lineHeight: font * CHART_LINE_HEIGHT,
    large: font > CHART_FONT,
    widthOf: function (text) {
      return String(text).length * font * CHART_CHAR_WIDTH;
    },
  };
}

/**
 * Midweek points are circles and weekend points squares, so colour is never the only cue. In a
 * graph of all three counts the total has circles, in person squares and online diamonds.
 */
function chartMarker(kind, x, y, size) {
  const className = 'clm-ops-chart-point clm-ops-chart-point--' + kind;
  if (kind === 'online') {
    const reach = size * 1.35;
    return svgNode('path', {
      class: className, fill: 'currentColor',
      d: 'M' + round1(x) + ' ' + round1(y - reach) + 'L' + round1(x + reach) + ' ' + round1(y) +
        'L' + round1(x) + ' ' + round1(y + reach) + 'L' + round1(x - reach) + ' ' + round1(y) + 'Z',
    });
  }
  if (kind === 'weekend' || kind === 'in-person') {
    const side = round1(size * 1.8);
    return svgNode('rect', {
      class: className, x: round1(x - side / 2), y: round1(y - side / 2), width: side, height: side,
      fill: 'currentColor',
    });
  }
  return svgNode('circle', { class: className, cx: round1(x), cy: round1(y), r: size, fill: 'currentColor' });
}

function chartLine(kind, attributes) {
  const base = {
    class: 'clm-ops-chart-line clm-ops-chart-line--' + kind,
    fill: 'none',
    stroke: 'currentColor',
    'stroke-width': 2.5,
    'stroke-linejoin': 'round',
    'stroke-linecap': CHART_DASHES[kind] ? 'butt' : 'round',
  };
  if (CHART_DASHES[kind]) base['stroke-dasharray'] = CHART_DASHES[kind];
  Object.keys(attributes).forEach(function (name) {
    base[name] = attributes[name];
  });
  return base;
}

function chartLegend(h, series) {
  const list = document.createElement('ul');
  // Three entries stand closer together, so they fit beside each other on most phones.
  const three = series.length > 2;
  list.className = 'clm-ops-chart-legend' + (three ? ' clm-ops-chart-legend--three' : '');
  series.forEach(function (entry) {
    const ends = LEGEND_ENDS[entry.kind] || [2, 38];
    const item = document.createElement('li');
    const key = svgNode('svg', {
      class: 'clm-ops-chart-key', viewBox: three ? '4 0 32 16' : '0 0 40 16', width: three ? 32 : 40, height: 16,
      'aria-hidden': 'true', focusable: 'false',
    });
    key.appendChild(svgNode('line', chartLine(entry.kind, { x1: ends[0], y1: 8, x2: ends[1], y2: 8 })));
    key.appendChild(chartMarker(entry.kind, 20, 8, CHART_MARKER));
    item.appendChild(key);
    item.appendChild(h.text('span', 'clm-ops-chart-legend-label', entry.label));
    list.appendChild(item);
  });
  return list;
}

/**
 * Put the chart (legend, SVG, tap readout) into parent and draw it at the width it gets.
 * There is no resize listener (nothing would remove it when the section is replaced):
 * the chart is drawn again when its view is shown at a different width or text size.
 */
function mountAttendanceChart(parent, model, h) {
  const figure = document.createElement('figure');
  figure.className = 'clm-ops-chart';
  figure.appendChild(chartLegend(h, model.series));
  const plot = document.createElement('div');
  plot.className = 'clm-ops-chart-plot';
  figure.appendChild(plot);
  const readout = h.text('p', 'clm-ops-chart-readout', '');
  readout.setAttribute('role', 'status');
  figure.appendChild(readout);
  parent.appendChild(figure);

  let drawnWidth = -1;
  let drawnFont = -1;
  let activeIndex = -1;
  function draw() {
    const previousSvg = plot.querySelector('svg.clm-ops-chart-svg');
    const hadFocus = Boolean(previousSvg && document.activeElement === previousSvg);
    drawnWidth = Math.round(plot.clientWidth || 0);
    if (hadFocus) {
      readout.setAttribute('aria-live', 'off');
    } else {
      readout.removeAttribute('aria-live');
    }
    if (activeIndex < 0 || activeIndex >= model.targets.length) {
      activeIndex = -1;
      setChartReadout(readout, model.hint);
      readout.classList.add('clm-ops-chart-readout--hint');
    }
    plot.innerHTML = '';
    const type = chartType(plot, drawnWidth || CHART_FALLBACK_WIDTH);
    drawnFont = type.font;
    const svg = drawAttendanceChart(model, drawnWidth || CHART_FALLBACK_WIDTH, type, readout, {
      initialIndex: activeIndex,
      onSelect: function (index) {
        activeIndex = index;
      },
    });
    plot.appendChild(svg);
    if (hadFocus && typeof svg.focus === 'function') {
      // The chart is where it was: the page must not scroll back to it.
      try { svg.focus({ preventScroll: true }); } catch { svg.focus(); }
    }
  }
  draw();
  return {
    redrawIfResized: function () {
      const width = Math.round(plot.clientWidth || 0);
      if (width > 0 && (width !== drawnWidth || chartType(plot, width).font !== drawnFont)) draw();
    },
  };
}

/**
 * The readout is a status region: writing the words it already shows (a redraw that
 * restores the same choice) would have a screen reader say them again.
 */
function setChartReadout(readout, text) {
  if (readout.textContent !== text) readout.textContent = text;
}

/** The line chart itself: one zero-based scale for both meetings, gaps where nothing was counted. */
function drawAttendanceChart(model, measuredWidth, type, readout, options) {
  const opts = options || {};
  const targetCount = model.targets.length;
  // Below the least width the browser scales the drawing down to fit. With larger text the least
  // width is less, or that would take the growth of the numbers away again.
  const width = Math.round(clampNumber(measuredWidth, CHART_MIN_WIDTH * CHART_FONT / type.font, CHART_MAX_WIDTH));
  const values = [];
  model.series.forEach(function (series) {
    series.points.forEach(function (point) {
      if (point.y !== null) values.push(point.y);
    });
  });
  // The lines keep their height at every text size; the labels around them add to the chart's.
  const plotHeight = Math.round(clampNumber(width * 0.55, 220, 320)) - 60;
  // Two graphs of one period share the scale of the higher one, so they can be compared.
  const axis = attendanceAxis(
    model.highest !== undefined ? model.highest : values.length > 0 ? Math.max.apply(null, values) : 0,
    clampNumber(Math.floor(plotHeight / (type.lineHeight * 1.2)), 1, 5)
  );
  const tickTexts = axis.ticks.map(String);
  const split = model.series[0].kind === 'total';
  const pad = {
    top: Math.ceil(type.font / 2) + 6,
    // Three lines end close together, so their last values stand beside them, clear of the lines.
    right: split ? Math.ceil(type.widthOf(model.highest)) + CHART_VALUE_GAP + 2 : 14,
    // Two label lines: the month, and under it the year where the year starts or changes.
    bottom: 1 + Math.ceil(3 * type.font),
    left: Math.ceil(Math.max.apply(null, tickTexts.map(type.widthOf))) + 14,
  };
  const height = pad.top + plotHeight + pad.bottom;
  const plotWidth = width - pad.left - pad.right;
  const baseline = pad.top + plotHeight;
  function px(fraction) {
    return pad.left + fraction * plotWidth;
  }
  function py(value) {
    return baseline - (value / axis.max) * plotHeight;
  }

  const svgAttributes = {
    class: 'clm-ops-chart-svg',
    viewBox: '0 0 ' + width + ' ' + height,
    width: width,
    height: height,
    'aria-label': model.ariaLabel,
    'font-size': type.font,
  };
  if (targetCount > 0) {
    svgAttributes.role = 'slider';
    svgAttributes.tabindex = '0';
    svgAttributes['aria-valuemin'] = '1';
    svgAttributes['aria-valuemax'] = String(targetCount);
    svgAttributes['aria-valuenow'] = '1';
    svgAttributes['aria-valuetext'] = model.emptyValueText;
  } else {
    svgAttributes.role = 'img';
    svgAttributes.focusable = 'false';
  }
  const svg = svgNode('svg', svgAttributes);

  const grid = svgNode('g', { class: 'clm-ops-chart-grid' });
  axis.ticks.forEach(function (tick, index) {
    const y = round1(py(tick));
    grid.appendChild(svgNode('line', {
      class: 'clm-ops-chart-gridline' + (tick === 0 ? ' clm-ops-chart-gridline--zero' : ''),
      x1: pad.left, x2: width - pad.right, y1: y, y2: y,
      stroke: 'currentColor', 'stroke-opacity': tick === 0 ? 0.5 : 0.2, 'stroke-width': 1,
    }));
    grid.appendChild(svgText(tickTexts[index], {
      class: 'clm-ops-chart-axis', x: pad.left - 8, y: y, dy: '0.35em', 'text-anchor': 'end', fill: 'currentColor',
    }));
  });
  model.ticks.forEach(function (fraction) {
    const x = round1(px(fraction));
    grid.appendChild(svgNode('line', {
      class: 'clm-ops-chart-gridline', x1: x, x2: x, y1: baseline, y2: baseline + 6,
      stroke: 'currentColor', 'stroke-opacity': 0.5, 'stroke-width': 1,
    }));
  });
  svg.appendChild(grid);
  svg.appendChild(axisLabels(model, px, plotWidth, width, baseline, type));

  const crosshair = svgNode('line', {
    class: 'clm-ops-chart-crosshair', x1: 0, x2: 0, y1: pad.top, y2: baseline,
    stroke: 'currentColor', 'stroke-width': 1, visibility: 'hidden',
  });
  svg.appendChild(crosshair);

  // Markers when there is room for them (crowded ones only turn a line into dots); a
  // point with no neighbour always gets one, or it would not show at all. So does the end
  // of a short stretch of In person or Online, as in the first weeks these are counted.
  const markerSize = model.pointSpacing * plotWidth >= CHART_MARKER_ROOM ? CHART_MARKER : 0;
  const lasts = [];
  model.series.forEach(function (series) {
    const points = series.points.map(function (point) {
      return { x: px(point.x), y: point.y === null ? null : py(point.y), value: point.y };
    });
    const group = svgNode('g', { class: 'clm-ops-chart-series clm-ops-chart-series--' + series.kind });
    const path = attendancePath(points);
    if (path !== '') group.appendChild(svgNode('path', chartLine(series.kind, { d: path })));
    let last = null;
    let start = null;
    points.forEach(function (point, index) {
      if (point.y === null) {
        start = null;
        return;
      }
      last = point;
      if (start === null) start = point;
      const after = points[index + 1];
      const ends = !(after && after.y !== null);
      const short = split && series.kind !== 'total' && point.x - start.x < CHART_SHORT_STRETCH;
      const size = markerSize || (ends && (start === point || short) ? CHART_MARKER : 0);
      if (size > 0) group.appendChild(chartMarker(series.kind, point.x, point.y, size));
    });
    lasts.push(last);
    svg.appendChild(group);
  });
  (split ? splitValueLabels(lasts, type) : endValueLabels(lasts, width, pad, baseline, type)).forEach(function (label) {
    svg.appendChild(label);
  });

  // Tap, click, or use the keyboard to inspect a month or meeting, read out below the chart.
  const targetXs = model.targets.map(function (target) {
    return px(target.x);
  });
  let activeIndex = -1;
  const pageStep = targetCount > 0 ? Math.min(10, Math.max(2, Math.round(targetCount / 4))) : 1;

  function notifySelection(index) {
    if (typeof opts.onSelect === 'function') opts.onSelect(index);
  }

  function selectTarget(index) {
    if (targetCount === 0) return;
    const clamped = Math.round(clampNumber(index, 0, targetCount - 1));
    activeIndex = clamped;
    notifySelection(clamped);
    const x = round1(targetXs[clamped]);
    const text = model.targets[clamped].text;
    crosshair.setAttribute('x1', String(x));
    crosshair.setAttribute('x2', String(x));
    crosshair.setAttribute('visibility', 'visible');
    svg.setAttribute('aria-valuenow', String(clamped + 1));
    svg.setAttribute('aria-valuetext', text);
    readout.classList.remove('clm-ops-chart-readout--hint');
    setChartReadout(readout, text);
  }

  function clearSelection() {
    activeIndex = -1;
    notifySelection(-1);
    crosshair.setAttribute('visibility', 'hidden');
    if (targetCount > 0) {
      svg.setAttribute('aria-valuenow', '1');
      svg.setAttribute('aria-valuetext', model.emptyValueText);
    }
    readout.classList.add('clm-ops-chart-readout--hint');
    setChartReadout(readout, model.hint);
  }

  if (targetCount > 0) {
    svg.addEventListener('focus', function () {
      readout.setAttribute('aria-live', 'off');
    });
    svg.addEventListener('blur', function () {
      readout.removeAttribute('aria-live');
    });
    svg.addEventListener('click', function (event) {
      const box = svg.getBoundingClientRect();
      if (!box || !(box.width > 0)) return;
      const index = nearestIndex(targetXs, (event.clientX - box.left) * (width / box.width));
      if (index === -1) return;
      selectTarget(index);
    });
    svg.addEventListener('keydown', function (event) {
      if (event.altKey || event.ctrlKey || event.metaKey) return;
      const key = event.key;
      if (key === 'ArrowRight' || key === 'ArrowUp') {
        event.preventDefault();
        selectTarget(activeIndex === -1 ? 0 : activeIndex + 1);
      } else if (key === 'ArrowLeft' || key === 'ArrowDown') {
        event.preventDefault();
        selectTarget(activeIndex === -1 ? targetCount - 1 : activeIndex - 1);
      } else if (key === 'Home') {
        event.preventDefault();
        selectTarget(0);
      } else if (key === 'End') {
        event.preventDefault();
        selectTarget(targetCount - 1);
      } else if (key === 'PageUp') {
        event.preventDefault();
        selectTarget(activeIndex === -1 ? 0 : activeIndex + pageStep);
      } else if (key === 'PageDown') {
        event.preventDefault();
        selectTarget(activeIndex === -1 ? targetCount - 1 : activeIndex - pageStep);
      } else if (key === 'Escape' && activeIndex !== -1) {
        // Escape is taken only when there is a choice to clear; otherwise it is left alone.
        event.preventDefault();
        clearSelection();
      }
    });
    if (typeof opts.initialIndex === 'number' && opts.initialIndex >= 0 && opts.initialIndex < targetCount) {
      selectTarget(opts.initialIndex);
    }
  }
  return svg;
}

/** Month names along the bottom, thinned so none overlap; the year under the first and each new year. */
function axisLabels(model, px, plotWidth, width, baseline, type) {
  const group = svgNode('g', { class: 'clm-ops-chart-x' });
  const labels = model.xLabels.map(function (label) {
    return { x: px(label.x), width: type.widthOf(label.text), label: label };
  });
  function place(every) {
    const months = placeAxisLabels(labels, {
      min: 2,
      max: width - 2,
      gap: CHART_LABEL_GAP,
      spacing: model.labelSpacing * plotWidth,
      anchor: model.labelAnchor,
      every: every,
    });
    return { months: months, years: yearLabels(months, width, type) };
  }
  let chosen = place(1);
  if (type.large) {
    // Large year numbers can crowd each other out: fewer months then, if that shows every year.
    const wanted = new Set(labels.map(function (item) { return item.label.year; })).size;
    for (let every = 2; every < labels.length && chosen.years.length < wanted; every += 1) {
      const fewer = place(every);
      if (fewer.years.length > chosen.years.length) chosen = fewer;
    }
  }
  const placed = chosen.months;
  const years = chosen.years;
  const monthY = round1(baseline + type.font * 1.4);
  placed.forEach(function (item) {
    group.appendChild(svgText(item.label.text, {
      class: 'clm-ops-chart-axis', x: round1(item.x), y: monthY, 'text-anchor': 'middle', fill: 'currentColor',
    }));
  });
  years.forEach(function (item) {
    group.appendChild(svgText(String(item.label.year), {
      class: 'clm-ops-chart-axis clm-ops-chart-axis--year', x: round1(item.x), y: round1(monthY + type.lineHeight),
      'text-anchor': 'middle', fill: 'currentColor',
    }));
  });
  return group;
}

/** Years: the first month's, then each change of year, as long as they do not touch. */
function yearLabels(months, width, type) {
  const wanted = months.filter(function (item, index) {
    return index === 0 || item.label.year !== months[index - 1].label.year;
  });
  return placeAxisLabels(wanted.map(function (item) {
    return { x: item.x, width: type.widthOf(item.label.year), label: item.label };
  }), { min: 2, max: width - 2, gap: CHART_LABEL_GAP, spacing: 0, anchor: 'start' });
}

/**
 * The latest value of each meeting, printed beside its last point: the higher one above,
 * the lower one below. Two that would touch are both left out (the legend, the readout
 * and the table still carry them).
 */
function endValueLabels(lasts, width, pad, baseline, type) {
  const boxes = [];
  lasts.forEach(function (last, index) {
    if (!last) return;
    const other = lasts[1 - index];
    const above = !other || last.value > other.value || (last.value === other.value && index === 0);
    const text = String(last.value);
    const half = type.widthOf(text) / 2 + 2;
    // Clear of the numbers of the scale on the left, too.
    const x = clampNumber(last.x, pad.left - 8 + half, width - half - 2);
    let y = above ? last.y - 10 : last.y + 10 + type.font * 0.75;
    if (above && y - type.font * 0.8 < pad.top - 6) y = last.y + 10 + type.font * 0.75;
    else if (!above && y > baseline - 2) y = last.y - 10;
    boxes.push({ text: text, x: x, y: y, left: x - half, right: x + half, top: y - type.font * 0.8, bottom: y + 3 });
  });
  if (boxes.length === 2 && boxes[0].left < boxes[1].right && boxes[1].left < boxes[0].right &&
      boxes[0].top < boxes[1].bottom && boxes[1].top < boxes[0].bottom) {
    return [];
  }
  return boxes.map(valueLabel);
}

function valueLabel(box) {
  return svgText(box.text, {
    class: 'clm-ops-chart-value', x: round1(box.x), y: round1(box.y), 'text-anchor': 'middle', fill: 'currentColor',
  });
}

/**
 * The latest value of each line in a graph of all three counts, just right of its last point.
 * Values too close to each other move apart by half a line at most; one that still touches is
 * left out, and so is an in person count equal to the total beside it.
 */
function splitValueLabels(lasts, type) {
  const room = type.font;
  const boxes = [];
  lasts.forEach(function (last, index) {
    if (!last || (index === 1 && lasts[0] && lasts[0].x === last.x && lasts[0].value === last.value)) return;
    const width = type.widthOf(last.value);
    const box = { text: String(last.value), x: last.x + CHART_VALUE_GAP + width / 2, center: last.y, half: width / 2 };
    const near = boxes.filter(function (other) {
      return Math.abs(other.x - box.x) < other.half + box.half && Math.abs(other.center - box.center) < room;
    });
    if (near.length > 1) return;
    if (near.length === 1) {
      if (near[0].moved) return;
      const apart = (room - Math.abs(box.center - near[0].center)) / 2;
      // An average of only the fuller meetings can stand above the total: each keeps its side.
      const side = box.center < near[0].center ? -1 : 1;
      near[0].center -= side * apart;
      near[0].moved = true;
      box.center += side * apart;
    }
    boxes.push(box);
  });
  return boxes.map(function (box) {
    return valueLabel({ text: box.text, x: box.x, y: box.center + type.font * 0.35 });
  });
}

function nearestIndex(positions, x) {
  let best = -1;
  let distance = Infinity;
  positions.forEach(function (position, index) {
    const gap = Math.abs(position - x);
    if (gap < distance) {
      distance = gap;
      best = index;
    }
  });
  return Number.isFinite(x) ? best : -1;
}

/** Service year as WordPress labels it: "2027 (September 2026 – August 2027)". */
export function serviceYearLabel(year) {
  return year + ' (September ' + (year - 1) + ' – August ' + year + ')';
}

/** The service years offered: the current one and the five before it (plus one shown outside them). */
export function serviceYearChoices(current, shown) {
  const years = [];
  for (let index = 0; index < SERVICE_YEAR_CHOICES; index += 1) {
    const year = current - index;
    if (year >= MIN_YEAR && year <= MAX_YEAR) years.push(year);
  }
  if (Number.isInteger(shown) && shown >= MIN_YEAR && shown <= MAX_YEAR && years.indexOf(shown) === -1) {
    years.push(shown);
    years.sort(function (a, b) {
      return b - a;
    });
  }
  return years;
}

/** Query for GET /attendance/service-year: nothing for the server's current year, else a string year. */
export function serviceYearQuery(year) {
  if (year === null || year === undefined || year === '') return {};
  return { serviceYear: String(year) };
}

function pad2(value) {
  return value < 10 ? '0' + value : String(value);
}

/** Days since 1970-01-01 for a real calendar date written YYYY-MM-DD, otherwise null. */
function isoDayNumber(text) {
  const match = typeof text === 'string' ? ISO_DATE_PATTERN.exec(text) : null;
  if (!match) return null;
  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const date = new Date(Date.UTC(year, month - 1, day));
  if (date.getUTCFullYear() !== year || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return null;
  return date.getTime() / DAY_MS;
}

function isoFromDayNumber(dayNumber) {
  const date = new Date(dayNumber * DAY_MS);
  return date.getUTCFullYear() + '-' + pad2(date.getUTCMonth() + 1) + '-' + pad2(date.getUTCDate());
}

function longDate(iso) {
  const date = new Date(isoDayNumber(iso) * DAY_MS);
  return date.getUTCDate() + ' ' + MONTH_NAMES[date.getUTCMonth()] + ' ' + date.getUTCFullYear();
}

/** "4 Oct 2026", where five columns have to fit on a phone. */
function shortDate(iso) {
  const date = new Date(isoDayNumber(iso) * DAY_MS);
  return date.getUTCDate() + ' ' + MONTH_NAMES[date.getUTCMonth()].slice(0, 3) + ' ' + date.getUTCFullYear();
}

function friendlyDate(iso) {
  const date = new Date(isoDayNumber(iso) * DAY_MS);
  return DAY_NAMES[date.getUTCDay()] + ', ' + longDate(iso);
}

/**
 * First day of the last `months` months ending on `today` (YYYY-MM-DD): the same date that
 * many months earlier, the day clamped to that month's length, plus one day. The server's
 * rule (Java's minusMonths(n).plusDays(1)): 2026-11-15 and 12 gives 2025-11-16, 2026-05-31
 * and 3 gives 2026-03-01. Null for a date that is not real.
 */
export function recentWindowStart(today, months) {
  if (isoDayNumber(today) === null || !Number.isInteger(months) || months < 0) return null;
  const parts = ISO_DATE_PATTERN.exec(today);
  const target = Number(parts[1]) * 12 + Number(parts[2]) - 1 - months;
  const year = Math.floor(target / 12);
  const month = target - year * 12;
  const length = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
  const day = Math.min(Number(parts[3]), length);
  return isoFromDayNumber(Date.UTC(year, month, day) / DAY_MS + 1);
}

/** The meetings of the last `months` months, cut from GET /attendance/recent's 12. */
export function sliceRecent(recent, months) {
  const from = recentWindowStart(recent.today, months);
  return {
    months: months,
    from: from,
    to: recent.today,
    meetings: recent.meetings.filter(function (meeting) {
      return meeting.date >= from && meeting.date <= recent.today;
    }),
  };
}

/**
 * Zero-based axis with round steps (1, 2, 2.5, 5 × 10ⁿ, whole people) and at most five
 * intervals, or fewer where large numbers have no room for five: 135 gives 0–150 in 50s,
 * 412 gives 0–500 in 100s.
 */
export function attendanceAxis(maxValue, maxIntervals = 5) {
  const top = Number(maxValue);
  if (!Number.isFinite(top) || top <= 0) return { max: 10, step: 5, ticks: [0, 5, 10] };
  const factors = [1, 2, 2.5, 5];
  const steps = [];
  for (let magnitude = 1; magnitude <= 1e12; magnitude *= 10) {
    for (let factor = 0; factor < factors.length; factor += 1) {
      const candidate = factors[factor] * magnitude;
      if (Number.isInteger(candidate)) steps.push(candidate);
    }
  }
  let step = steps[steps.length - 1];
  for (let index = 0; index < steps.length; index += 1) {
    if (Math.ceil(top / steps[index]) <= maxIntervals) {
      step = steps[index];
      break;
    }
  }
  const max = Math.ceil(top / step) * step;
  const ticks = [];
  for (let tick = 0; tick <= max; tick += step) ticks.push(tick);
  return { max: max, step: step, ticks: ticks };
}

/**
 * SVG path through the points, lifting the pen at every missing value (y null), so a
 * month or meeting with no count is a gap, never a line drawn across it. '' when empty.
 */
export function attendancePath(points) {
  let path = '';
  let drawing = false;
  (Array.isArray(points) ? points : []).forEach(function (point) {
    if (!point || point.y === null || point.y === undefined || !Number.isFinite(point.y) || !Number.isFinite(point.x)) {
      drawing = false;
      return;
    }
    path += (drawing ? 'L' : 'M') + round1(point.x) + ' ' + round1(point.y);
    drawing = true;
  });
  return path;
}

/**
 * Keep axis labels that fit: every n-th one (counted from the start or the end) so their
 * natural spacing clears the widest label, then drop any that would still touch a kept
 * one or leave the chart. labels: [{x, width}] in order; bounds: {min, max, gap, spacing, anchor},
 * and every: the least step wanted (1 when left out).
 */
export function placeAxisLabels(labels, bounds) {
  if (!Array.isArray(labels) || labels.length === 0) return [];
  const widest = Math.max.apply(null, labels.map(function (label) {
    return label.width;
  }));
  const step = Math.max(bounds.every || 1, bounds.spacing > 0 ? Math.ceil((widest + bounds.gap) / bounds.spacing) : 1);
  const fromEnd = bounds.anchor === 'end';
  const picked = [];
  for (let index = 0; index < labels.length; index += step) {
    picked.push(labels[fromEnd ? labels.length - 1 - index : index]);
  }
  const kept = [];
  picked.forEach(function (label) {
    const half = label.width / 2;
    const x = clampNumber(label.x, bounds.min + half, bounds.max - half);
    // A label pushed off its own position would name the wrong place.
    if (Math.abs(x - label.x) > half) return;
    const left = x - half;
    const right = x + half;
    const touches = kept.some(function (other) {
      return left < other.right + bounds.gap && other.left < right + bounds.gap;
    });
    if (touches) return;
    const copy = {};
    Object.keys(label).forEach(function (key) {
      copy[key] = label[key];
    });
    copy.x = x;
    copy.left = left;
    copy.right = right;
    kept.push(copy);
  });
  return kept.sort(function (a, b) {
    return a.x - b.x;
  });
}

function isRecord(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function isWhole(value, min, max) {
  return typeof value === 'number' && Number.isInteger(value) && value >= min && value <= max;
}

function shapeError() {
  return new Error(ATTENDANCE_SHAPE_ERROR);
}

function countOrNull(value) {
  if (value === null) return null;
  if (!isWhole(value, 0, MAX_ATTENDANCE_COUNT)) throw shapeError();
  return value;
}

function kindTotals(raw) {
  if (!isRecord(raw) || !isWhole(raw.meetings, 0, MAX_MONTH_MEETINGS) ||
      !isWhole(raw.total, 0, raw.meetings * MAX_ATTENDANCE_COUNT)) {
    throw shapeError();
  }
  // The server averages counted meetings only: no meetings, no average.
  const average = countOrNull(raw.average);
  if ((raw.meetings === 0) !== (average === null)) throw shapeError();
  return { meetings: raw.meetings, total: raw.total, average: average };
}

/**
 * One kind of meeting in one month: its S-88 figures, and the same for the meetings counted in
 * person and online. A plugin before 0.1.311 leaves those two out, which means none were.
 */
function kindMonth(raw) {
  const totals = kindTotals(raw);
  ['inPerson', 'online'].forEach(function (part) {
    const counted = raw[part] === undefined ? { meetings: 0, total: 0, average: null } : kindTotals(raw[part]);
    if (counted.meetings > totals.meetings || counted.total > totals.total) throw shapeError();
    totals[part] = counted;
  });
  return totals;
}

/** One of a meeting's two counts: null when it was not entered, or an older plugin does not send it. */
function splitCount(raw, total) {
  const count = raw === undefined ? null : countOrNull(raw);
  if (count !== null && (total === null || count > total)) throw shapeError();
  return count;
}

/**
 * Check GET /attendance/service-year's answer (Meeting_Attendance::summary plus
 * currentServiceYear) and copy what the graph uses. Anything out of shape throws rather
 * than drawing wrong figures: 12 months September to August, whole-number counts, an
 * average exactly when a meeting was counted, and the year asked for (when one was).
 */
export function normalizeServiceYearSummary(raw, expectedYear) {
  if (!isRecord(raw) || !isWhole(raw.serviceYear, MIN_YEAR, MAX_YEAR) ||
      !isWhole(raw.currentServiceYear, MIN_YEAR, MAX_YEAR + 1)) {
    throw shapeError();
  }
  const year = raw.serviceYear;
  if (expectedYear !== null && expectedYear !== undefined && year !== expectedYear) throw shapeError();
  if (!Array.isArray(raw.months) || raw.months.length !== 12) throw shapeError();
  const months = raw.months.map(function (row, index) {
    const month = ((index + 8) % 12) + 1;
    const calendarYear = index < 4 ? year - 1 : year;
    if (!isRecord(row) || row.month !== month || row.year !== calendarYear) throw shapeError();
    return { month: month, year: calendarYear, midweek: kindMonth(row.midweek), weekend: kindMonth(row.weekend) };
  });
  const average = raw.averageAttendanceMonth;
  if (!isRecord(average)) throw shapeError();
  return {
    serviceYear: year,
    currentServiceYear: raw.currentServiceYear,
    months: months,
    averageAttendanceMonth: {
      midweek: countOrNull(average.midweek),
      weekend: countOrNull(average.weekend),
    },
  };
}

/**
 * Check GET /attendance/recent's answer and copy what the graph uses, sorted by date.
 * Throws on real-date, window, count or duplicate errors rather than drawing them.
 */
export function normalizeRecentAttendance(raw) {
  if (!isRecord(raw)) throw shapeError();
  const today = isoDayNumber(raw.today);
  const from = isoDayNumber(raw.from);
  const to = isoDayNumber(raw.to);
  if (today === null || from === null || to === null || from > to || to - from > MAX_RECENT_SPAN_DAYS) {
    throw shapeError();
  }
  if (!Array.isArray(raw.meetings) || raw.meetings.length > MAX_RECENT_MEETINGS) throw shapeError();
  const seen = {};
  const meetings = raw.meetings.map(function (row) {
    if (!isRecord(row) || (row.kind !== 'midweek' && row.kind !== 'weekend')) throw shapeError();
    const day = isoDayNumber(row.date);
    if (day === null || isoDayNumber(row.weekStart) === null || day < from || day > to) throw shapeError();
    const key = row.kind + '|' + row.weekStart;
    if (seen[key]) throw shapeError();
    seen[key] = true;
    const attendance = countOrNull(row.attendance);
    return {
      kind: row.kind,
      weekStart: row.weekStart,
      date: row.date,
      attendance: attendance,
      inPerson: splitCount(row.inPersonAttendance, attendance),
      online: splitCount(row.onlineAttendance, attendance),
      skipped: row.skipped === true,
      circuitVisit: row.circuitVisit === true,
    };
  });
  meetings.sort(function (a, b) {
    if (a.date !== b.date) return a.date < b.date ? -1 : 1;
    return a.kind < b.kind ? -1 : a.kind > b.kind ? 1 : 0;
  });
  return { today: raw.today, from: raw.from, to: raw.to, meetings: meetings };
}

/* ------------------------------------------------------------------ */
/* 7. Public-talk details + hospitality                                */
/* ------------------------------------------------------------------ */

const MAX_TALK_TITLE = 200;
const MAX_VISITING_SPEAKER = 120;
const MAX_TALK_NUMBER = 999;

async function renderTalkDetails(container, ctx, h) {
  const shell = sectionShell(
    h,
    'Public talks',
    'Upcoming weekend talks. Edit details, add a talk, or offer hospitality for a visiting speaker.'
  );
  container.appendChild(shell.wrap);

  if (!hasScope(ctx, SECTION_READ_SCOPE['talk-details'])) {
    shell.body.appendChild(readOnlyPanel(h, 'Not available', 'This device may not view public talks.'));
    return;
  }
  // Fail closed: the talk list below is the /schedule publicTalks projection,
  // which the server only serves to devices with schedule:read.
  if (!hasScope(ctx, SCOPE_SCHEDULE_READ)) {
    shell.body.appendChild(readOnlyPanel(
      h,
      'Not available',
      'This device may not read the schedule, so public talks cannot be listed.'
    ));
    return;
  }
  const canSwap = hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP);
  const canHospitality = hasScope(ctx, SCOPE_ASSIGNMENTS_SELF);
  let activeSubView = 'schedule';
  let talkToday = '';
  let programmeData = null;
  let awayFilter = 'upcoming';

  const subViewHost = document.createElement('div');
  subViewHost.className = 'clm-ops-stack';
  if (canSwap) {
    // The chosen view carries aria-pressed="true", which is also what shows it.
    const modeBar = viewSwitch('Public talks', [
      { value: 'schedule', label: 'Schedule' },
      { value: 'away', label: 'Away talks' },
      { value: 'programme', label: 'Programme' },
    ], activeSubView, function (value) {
      switchSubView(value);
    });
    // Side by side while the three labels fit, as Shepherding's Upcoming, Past and All.
    modeBar.node.classList.add('clm-ops-segmented--fit');
    shell.body.appendChild(modeBar.node);
  }

  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const rangeLine = h.text('p', 'clm-ops-message', '');
  toolbar.appendChild(rangeLine);
  let refreshButton = null;
  if (!hasTopbarRefresh(ctx)) {
    refreshButton = document.createElement('button');
    refreshButton.type = 'button';
    refreshButton.textContent = 'Refresh';
    toolbar.appendChild(refreshButton);
  }
  let addButton;
  if (canSwap) {
    addButton = document.createElement('button');
    addButton.type = 'button';
    addButton.textContent = 'Add talk';
    addButton.className = 'clm-ops-primary';
    toolbar.appendChild(addButton);
    if (typeof ctx.requestPdf === 'function') {
      const exportPdfButton = document.createElement('button');
      exportPdfButton.type = 'button';
      exportPdfButton.textContent = 'Export PDF';
      toolbar.appendChild(exportPdfButton);
      exportPdfButton.addEventListener('click', function () {
        openPublicTalkSchedulePdfDialog(h, ctx, shell, talkToday);
      });
    }
  }
  shell.body.appendChild(toolbar);

  // The months of the talks that are not published yet, for whoever plans them.
  const draftHost = document.createElement('div');
  draftHost.hidden = true;
  shell.body.appendChild(draftHost);
  const list = document.createElement('div');
  list.className = 'clm-ops-list';
  shell.body.appendChild(list);
  shell.body.appendChild(subViewHost);
  subViewHost.hidden = true;

  // The groups a talk's hospitality can be limited to, from the last schedule;
  // null until it loads, or from a plugin older than 0.1.192.
  const groupChoices = { value: null };
  // Counts the loads, so a load that a newer one overtook doesn't have the last word.
  let loads = 0;
  let hasLoadedSchedule = false;
  let programmeLoads = 0;
  // Set by the top bar's Refresh on the views it did not read; each is read when next shown.
  let scheduleStale = false;
  let programmeStale = false;
  // Whether WordPress keeps what auto-fill chooses as a draft (since plugin 0.1.329): it then says so in every schedule.
  let autoFillWaits = false;

  /** Load and paint the talks; true when this load painted them and is still the latest. */
  async function load(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && hasLoadedSchedule ? paintedNodes(list) : null;
    const generation = ++loads;
    shell.clearError();
    list.innerHTML = '';
    list.appendChild(loadingRow(h, 'Loading public talks…'));
    let raw;
    try {
      // No dates: the server defaults to today through +90 days (120-day cap).
      // drafts: the names that wait to be published are marked here, not in the names themselves.
      raw = await ctx.request('GET', '/schedule', ctx.drafts ? { query: { drafts: '1' } } : {});
    } catch (err) {
      if (generation !== loads) return false;
      if (previousNodes && isOpsNetworkFailure(err)) {
        list.replaceChildren.apply(list, previousNodes);
        shell.clearError();
        return false;
      }
      draftHost.innerHTML = '';
      draftHost.hidden = true;
      shell.showLoadError(err);
      renderOpsLoadError(h, shell, list, 'Public talks unavailable.', err, function () {
        return load();
      });
      return false;
    }
    if (generation !== loads) return false;
    hasLoadedSchedule = true;
    if (raw && typeof raw.today === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(raw.today)) {
      talkToday = raw.today;
    }
    groupChoices.value = raw && Array.isArray(raw.hospitalityGroupChoices) ? hospitalityGroupList(raw.hospitalityGroupChoices) : null;
    autoFillWaits = Boolean(raw && Array.isArray(raw.drafts));
    const bars = ctx.drafts ? ctx.drafts.bars(raw, load) : null;
    draftHost.replaceChildren.apply(draftHost, bars ? [bars] : []);
    draftHost.hidden = activeSubView !== 'schedule' || !bars;
    paintTalks(list, raw, canSwap, canHospitality, ctx, h, shell, load, groupChoices.value);
    const from = raw && raw.from !== undefined ? String(raw.from) : '';
    const to = raw && raw.to !== undefined ? String(raw.to) : '';
    if (from && to) {
      rangeLine.textContent = '';
      rangeLine.appendChild(document.createTextNode('Showing ' + from + ' to ' + to + '.'));
    }
    return generation === loads;
  }

  async function loadProgrammeBundle(reloadOptions) {
    const preserve = Boolean(reloadOptions && reloadOptions.preserveOnNetworkError);
    const previousNodes = preserve && programmeData !== null ? paintedNodes(subViewHost) : null;
    const generation = ++programmeLoads;
    shell.clearError();
    subViewHost.innerHTML = '';
    subViewHost.appendChild(loadingRow(h, 'Loading public talk programme…'));
    try {
      const nextProgramme = await ctx.request('GET', '/public-talk-programme', {});
      if (generation !== programmeLoads) return;
      programmeData = nextProgramme;
      drawSubView();
    } catch (err) {
      if (generation !== programmeLoads) return;
      if (previousNodes && isOpsNetworkFailure(err)) {
        subViewHost.replaceChildren.apply(subViewHost, previousNodes);
        shell.clearError();
        return;
      }
      subViewHost.innerHTML = '';
      shell.showError(err);
      subViewHost.appendChild(h.text('p', 'clm-ops-message', errorText(err)));
      // The view's own Refresh is drawn only with the programme, and a tap on the view
      // already chosen does nothing: this loads it again, as Android's Try again does.
      const retryButton = document.createElement('button');
      retryButton.type = 'button';
      retryButton.textContent = 'Try again';
      retryButton.addEventListener('click', function () {
        loadProgrammeBundle();
      });
      subViewHost.appendChild(retryButton);
    }
  }

  function drawSubView() {
    if (!programmeData) return;
    if (activeSubView === 'away') {
      paintAwayTalksView(h, ctx, shell, subViewHost, programmeData, awayFilter, talkToday, function (nextFilter) {
        awayFilter = nextFilter;
        drawSubView();
      }, loadProgrammeBundle);
    } else if (activeSubView === 'programme') {
      paintPublicTalkProgrammeView(h, ctx, shell, subViewHost, programmeData, talkToday, loadProgrammeBundle, load, function () { return autoFillWaits; });
    }
  }

  function switchSubView(next) {
    activeSubView = next;
    const isSched = next === 'schedule';
    toolbar.hidden = !isSched;
    draftHost.hidden = !isSched || draftHost.childElementCount === 0;
    list.hidden = !isSched;
    subViewHost.hidden = isSched;
    if (!isSched) {
      if (!programmeData) {
        programmeStale = false;
        loadProgrammeBundle();
      } else {
        drawSubView();
        if (programmeStale) {
          programmeStale = false;
          loadProgrammeBundle({ preserveOnNetworkError: true });
        }
      }
    } else if (scheduleStale) {
      scheduleStale = false;
      load({ preserveOnNetworkError: true });
    }
  }

  if (canSwap && addButton) {
    addButton.addEventListener('click', function () {
      openTalkCreateDialog(h, ctx, shell, function () {
        load();
      }, groupChoices.value);
    });
  }
  if (refreshButton) {
    refreshButton.addEventListener('click', function () {
      load();
    });
  }

  if (typeof ctx.registerReload === 'function') {
    ctx.registerReload(function (reloadOptions) {
      if (activeSubView === 'away' || activeSubView === 'programme') {
        scheduleStale = true;
        return loadProgrammeBundle(reloadOptions);
      }
      programmeStale = true;
      return load(reloadOptions);
    });
  }

  await load();
}

function opsTodayIso(fallback) {
  if (typeof fallback === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(fallback)) return fallback;
  const now = new Date();
  return String(now.getFullYear()) + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');
}

function openOpsModalShell(h, titleText, options) {
  const opts = options || {};
  const overlay = document.createElement('div');
  overlay.className = 'clm-ops-dialog-overlay';
  const dialog = document.createElement('div');
  dialog.className = opts.dialogClass ? ('clm-ops-dialog ' + opts.dialogClass) : 'clm-ops-dialog';
  dialog.setAttribute('role', 'dialog');
  dialog.setAttribute('aria-modal', 'true');
  if (opts.dialogAttributes && typeof opts.dialogAttributes === 'object') {
    Object.keys(opts.dialogAttributes).forEach(function (attr) {
      dialog.setAttribute(attr, String(opts.dialogAttributes[attr]));
    });
  }
  overlay.appendChild(dialog);
  dialog.appendChild(h.text('h3', 'clm-ops-dialog-title', titleText));
  const errBox = document.createElement('p');
  errBox.className = 'clm-ops-error';
  errBox.setAttribute('role', 'alert');
  errBox.hidden = true;
  const validation = h.validationState(errBox);
  overlay.addEventListener('clm-ops-dialog-dismiss', validation.clear);
  function showError(msg, control, related) {
    errBox.textContent = msg || '';
    errBox.hidden = !msg;
    validation.sync(msg || '', 'error', control, related);
  }
  let saving = false;
  let focusedButton = null;
  const savingValue = typeof opts.savingValue === 'string' ? opts.savingValue : '';
  const lockedWhileSaving = [];
  /**
   * While a change is being saved the dialog carries data-clm-saving, so the shell's Inbox
   * leaves it be (an alert tapped meanwhile opens the Inbox once it closes), and its Cancel,
   * Escape and a tap outside it wait: a refusal is then said inside the dialog.
   */
  function setSaving(busy) {
    const starts = busy === true && !saving;
    saving = busy === true;
    if (starts) {
      // A button that is switched off loses the focus, and a refused save would leave it on the page behind.
      // Never a field: on a phone that would open the keyboard over the message.
      const active = document.activeElement;
      focusedButton = active && active.tagName === 'BUTTON' && dialog.contains(active) ? active : null;
    } else if (!saving && focusedButton) {
      const button = focusedButton;
      focusedButton = null;
      // Once the caller has switched its own buttons on again.
      Promise.resolve().then(function () {
        const active = document.activeElement;
        const lost = !active || active === document.body || active === button;
        if (lost && !saving && button.isConnected && !button.disabled) button.focus({ preventScroll: true });
      });
    }
    if (saving) overlay.setAttribute('data-clm-saving', savingValue);
    else overlay.removeAttribute('data-clm-saving');
    lockedWhileSaving.forEach(function (control) {
      control.disabled = saving;
    });
    if (typeof opts.onSavingChange === 'function') opts.onSavingChange(saving);
  }
  return {
    overlay: overlay,
    dialog: dialog,
    errBox: errBox,
    showError: showError,
    setSaving: setSaving,
    isSaving: function () {
      return saving;
    },
    /** A control (the dialog's Cancel) that cannot be used while a change is being saved. */
    lockWhileSaving: function (control) {
      lockedWhileSaving.push(control);
    },
  };
}

function makeOpsField(h, labelText, control) {
  const wrap = document.createElement('label');
  wrap.className = 'clm-ops-field';
  wrap.appendChild(h.text('span', 'clm-ops-field-label', labelText));
  wrap.appendChild(control);
  return wrap;
}

function makeOpsFieldset(h, legendText, options) {
  const opts = options || {};
  const className = opts.className || 'clm-app-fieldset';
  const legendClassName = opts.legendClassName || '';
  const fieldset = document.createElement('fieldset');
  fieldset.className = className;
  const legend = h.text('legend', legendClassName, legendText);
  // Also set here, not only in the stylesheet: a page that was open before an
  // update loads this module beside the stylesheet it already had, which has
  // no rule for the group and would draw the browser's own border around it.
  fieldset.style.cssText = 'position:relative;border:0;margin:0;padding:0;min-width:0';
  // As the heading it replaces: bold, and as far from what follows as the rest of the dialog.
  if (legendClassName !== 'clm-sr-only') legend.style.cssText = 'padding:0;margin:0 0 0.75rem;font:inherit;font-weight:700';
  fieldset.appendChild(legend);
  return fieldset;
}

/**
 * Shared modal PDF share controls for Public talks and Away talks dialogs.
 * Delegates fetch, byte zeroing, stale-generation/overlay checks, and retry-tap
 * handling to the shared PDF share controller resolved from ctx.helpers.
 */
function createOpsPdfDialogShare(h, ctx, box, options) {
  const status = h.status('p', 'clm-ops-message', '');
  const shareBtn = document.createElement('button');
  shareBtn.type = 'button';
  shareBtn.className = 'clm-ops-primary';
  shareBtn.textContent = 'Share PDF';
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Close';
  let closeModal = null;
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });

  const share = resolvePdfShareController(ctx, {
    button: shareBtn,
    status: status,
    defaultLabel: 'Share PDF',
    preparingText: 'Preparing PDF…',
    downloadedText: 'The PDF was downloaded.',
    isCurrent: function () { return box.overlay.isConnected; },
  });

  shareBtn.addEventListener('click', function () {
    box.showError('');
    share.share({
      canShare: options.canShare,
      fetchPdf: options.fetchPdf,
      resolveFilename: options.resolveFilename,
      onError: function (err, info) {
        if (info.stale) return;
        info.reset();
        box.showError(errorText(err));
      },
    }).catch(function () {});
  });

  return {
    status: status,
    shareBtn: shareBtn,
    closeBtn: closeBtn,
    reset: function () { share.reset(); },
    bindClose: function (fn) { closeModal = fn; },
  };
}

function openPublicTalkSchedulePdfDialog(h, ctx, shell, todayIso) {
  const today = opsTodayIso(todayIso);
  const parts = today.split('-').map(Number);
  const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const options = [];
  for (let offset = -1; offset <= 4; offset += 1) {
    const d = new Date(Date.UTC(parts[0], parts[1] - 1 + offset, 1));
    const y = d.getUTCFullYear();
    const m = d.getUTCMonth() + 1;
    options.push({ year: y, month: m, key: String(y) + '-' + String(m), label: monthNames[m - 1] + ' ' + String(y) });
  }
  let chosen = options[1] || options[0];
  let months = 1;
  const box = openOpsModalShell(h, 'Share talk schedule (PDF)');
  const startSelect = document.createElement('select');
  options.forEach(function (opt) {
    const o = document.createElement('option');
    o.value = opt.key;
    o.textContent = opt.label;
    startSelect.appendChild(o);
  });
  startSelect.value = chosen.key;
  const countSelect = document.createElement('select');
  [['1', '1 month'], ['2', '2 months'], ['3', '3 months']].forEach(function (pair) {
    const o = document.createElement('option');
    o.value = pair[0];
    o.textContent = pair[1];
    countSelect.appendChild(o);
  });
  countSelect.value = '1';

  const pdfDialog = createOpsPdfDialogShare(h, ctx, box, {
    fetchPdf: function () {
      return ctx.requestPdf('/public-talks/schedule-pdf', {
        query: { month: String(chosen.month), year: String(chosen.year), months: String(months) },
      });
    },
    resolveFilename: function (result) {
      return /^clm-public-talks-\d{4}-\d{2}(-to-\d{4}-\d{2})?\.pdf$/.test(result.filename)
        ? result.filename : 'clm-public-talks.pdf';
    },
  });

  // A PDF prepared for another choice is never shared as this one's.
  startSelect.addEventListener('change', function () {
    chosen = options.find(function (opt) { return opt.key === startSelect.value; }) || options[0];
    pdfDialog.reset();
  });
  countSelect.addEventListener('change', function () {
    months = Number(countSelect.value);
    pdfDialog.reset();
  });

  box.dialog.appendChild(makeOpsField(h, 'Starting', startSelect));
  box.dialog.appendChild(makeOpsField(h, 'Months', countSelect));
  box.dialog.appendChild(pdfDialog.status);
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(pdfDialog.shareBtn);
  box.dialog.appendChild(pdfDialog.closeBtn);
  pdfDialog.bindClose(mountOverlayModal(box.overlay, startSelect, function () { return !pdfDialog.shareBtn.disabled; }));
}

function paintAwayTalksView(h, ctx, shell, container, programme, filter, todayIso, onFilter, onReload) {
  container.innerHTML = '';
  const today = opsTodayIso(todayIso);
  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const addBtn = document.createElement('button');
  addBtn.type = 'button';
  addBtn.className = 'clm-ops-primary';
  addBtn.textContent = 'Add away talk';
  addBtn.addEventListener('click', function () {
    openAwayTalkDialog(h, ctx, programme, null, today, onReload);
  });
  toolbar.appendChild(addBtn);
  if (typeof ctx.requestPdf === 'function') {
    const pdfBtn = document.createElement('button');
    pdfBtn.type = 'button';
    pdfBtn.textContent = 'Export PDF';
    pdfBtn.addEventListener('click', function () {
      openAwayTalkPdfDialog(h, ctx, today);
    });
    toolbar.appendChild(pdfBtn);
  }
  if (!hasTopbarRefresh(ctx)) {
    const refreshBtn = document.createElement('button');
    refreshBtn.type = 'button';
    refreshBtn.textContent = 'Refresh';
    refreshBtn.addEventListener('click', onReload);
    toolbar.appendChild(refreshBtn);
  }
  container.appendChild(toolbar);

  const filterBar = viewSwitch('Away talks', [
    { value: 'upcoming', label: 'Upcoming' },
    { value: 'all', label: 'All' },
  ], filter, onFilter);
  filterBar.node.classList.add('clm-ops-segmented--secondary');
  container.appendChild(filterBar.node);

  let talks = Array.isArray(programme.awayTalks) ? programme.awayTalks.slice() : [];
  if (filter === 'upcoming') {
    talks = talks.filter(function (t) { return String(t.date || '') >= today; });
  }
  if (talks.length === 0) {
    container.appendChild(h.text('p', 'clm-ops-message', filter === 'upcoming' ? 'No upcoming away talks are scheduled.' : 'No away talks have been recorded yet.'));
    return;
  }
  talks.forEach(function (talk) {
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    const titleText = talk.talkNumber ? ('No. ' + String(talk.talkNumber) + (talk.title ? ' · ' + talk.title : '')) : (talk.title || 'Public talk');
    card.appendChild(h.text('h3', 'clm-ops-card-title', String(talk.date) + ' · ' + String(talk.speakerName || '')));
    card.appendChild(h.text('p', '', titleText));
    if (talk.destination) card.appendChild(h.text('p', 'clm-ops-message', 'Congregation: ' + talk.destination));
    if (talk.notes) card.appendChild(h.text('p', 'clm-ops-message', talk.notes));
    const actions = document.createElement('div');
    actions.className = 'clm-ops-toolbar';
    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.textContent = 'Edit';
    editBtn.addEventListener('click', function () {
      openAwayTalkDialog(h, ctx, programme, talk, today, onReload);
    });
    const deleteBtn = confirmButton('Delete', 'Confirm delete', async function () {
      try {
        await ctx.request('POST', '/public-talk-away/' + encodeURIComponent(talk.id) + '/delete', { body: {} });
        h.showMessage('Away talk deleted.', 'success');
        onReload();
      } catch (err) {
        shell.showError(err);
      }
    });
    actions.appendChild(editBtn);
    actions.appendChild(deleteBtn);
    card.appendChild(actions);
    container.appendChild(card);
  });
}

/** The away talk's outline choices that are not an outline from the catalogue. */
const AWAY_OUTLINE_LATER = '__later__';
const AWAY_OUTLINE_CUSTOM = '__custom__';

/**
 * Add or edit an away talk (POST /public-talk-away, PUT /public-talk-away/{id}). As on Android,
 * the talk's outline is one from the catalogue, a custom title, or To be announced. An edit
 * keeps what the talk has: its brother as "(current)" when he is no longer listed, and its
 * outline marked "(retired)" when it has been retired since (WordPress lets a talk keep its
 * retired outline, Public_Talk_Outlines::require_for_assignment).
 */
function openAwayTalkDialog(h, ctx, programme, original, todayIso, onSaved) {
  const box = openOpsModalShell(h, original ? 'Edit away talk' : 'Add away talk');
  const dateInput = document.createElement('input');
  dateInput.type = 'date';
  dateInput.value = original ? String(original.date) : opsTodayIso(todayIso);
  const speakers = (Array.isArray(programme.speakers) ? programme.speakers : []).filter(function (s) {
    return s && s.active !== false && (s.elder === true || s.ministerialServant === true);
  });
  const speakerSelect = document.createElement('select');
  if (!original) {
    const blankSpeaker = document.createElement('option');
    blankSpeaker.value = '';
    blankSpeaker.textContent = 'Choose a brother\u2026';
    speakerSelect.appendChild(blankSpeaker);
  }
  let hasCurrentSpeaker = false;
  speakers.forEach(function (s) {
    const o = document.createElement('option');
    o.value = String(s.id);
    o.textContent = s.name;
    if (original && String(s.id) === String(original.participantId || '')) hasCurrentSpeaker = true;
    speakerSelect.appendChild(o);
  });
  if (original && original.participantId && !hasCurrentSpeaker) {
    const currentOpt = document.createElement('option');
    currentOpt.value = String(original.participantId);
    currentOpt.textContent = (original.speakerName ? String(original.speakerName) : String(original.participantId)) + ' (current)';
    speakerSelect.appendChild(currentOpt);
  }
  speakerSelect.value = original ? String(original.participantId || '') : '';

  const currentOutlineId = original && !original.customOutline && original.outlineId ? String(original.outlineId) : '';
  const outlineSelect = document.createElement('select');
  [[AWAY_OUTLINE_LATER, 'To be announced'], [AWAY_OUTLINE_CUSTOM, 'Custom talk title']].forEach(function (pair) {
    const o = document.createElement('option');
    o.value = pair[0];
    o.textContent = pair[1];
    outlineSelect.appendChild(o);
  });
  let listsCurrentOutline = false;
  (Array.isArray(programme.outlines) ? programme.outlines : []).forEach(function (ol) {
    const id = String(ol.id);
    if (ol.active === false && id !== currentOutlineId) return;
    if (id === currentOutlineId) listsCurrentOutline = true;
    const o = document.createElement('option');
    o.value = id;
    o.textContent = programmeOutlineLabel(ol);
    outlineSelect.appendChild(o);
  });
  if (currentOutlineId && !listsCurrentOutline) {
    // Not in the catalogue WordPress sent: the talk's own number and title, kept as they are.
    const keptOutline = document.createElement('option');
    keptOutline.value = currentOutlineId;
    keptOutline.textContent = (original.talkNumber ? String(original.talkNumber) + '. ' : '') + String(original.title || 'Current outline') + ' (current)';
    outlineSelect.appendChild(keptOutline);
  }
  // As Android's awayTalkStartsWithCustomTitle: a custom talk, or one with a title and no outline.
  const startsCustom = !!original && (original.customOutline === true || (!currentOutlineId && String(original.title || '').trim() !== ''));
  outlineSelect.value = startsCustom ? AWAY_OUTLINE_CUSTOM : (currentOutlineId || AWAY_OUTLINE_LATER);

  const customTitleInput = document.createElement('input');
  customTitleInput.type = 'text';
  customTitleInput.maxLength = 200;
  customTitleInput.value = startsCustom ? String(original.title || '') : '';
  const destInput = document.createElement('input');
  destInput.type = 'text';
  destInput.maxLength = 120;
  destInput.value = original ? String(original.destination || '') : '';
  const notesInput = document.createElement('textarea');
  notesInput.rows = 2;
  notesInput.maxLength = 500;
  notesInput.value = original ? String(original.notes || '') : '';

  const customWrap = makeOpsField(h, 'Custom title', customTitleInput);
  function syncOutlineMode() {
    customWrap.hidden = outlineSelect.value !== AWAY_OUTLINE_CUSTOM;
  }
  outlineSelect.addEventListener('change', syncOutlineMode);
  syncOutlineMode();

  let closeModal = null;
  const saveBtn = confirmButton(original ? 'Save away talk' : 'Add away talk', original ? 'Confirm save' : 'Confirm add', function () {
    submit();
  });
  saveBtn.classList.add('clm-ops-primary');
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Cancel';
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });
  box.lockWhileSaving(closeBtn);

  function submit() {
    box.showError('');
    if (!dateInput.value || !speakerSelect.value || !destInput.value.trim()) {
      box.showError('Enter the date, speaker, and congregation.', !dateInput.value ? dateInput : (!speakerSelect.value ? speakerSelect : destInput));
      return;
    }
    const mode = outlineSelect.value;
    if (mode === '') {
      box.showError('Choose an outline, a custom title, or To be announced.', outlineSelect);
      return;
    }
    const isCustom = mode === AWAY_OUTLINE_CUSTOM;
    if (isCustom && !customTitleInput.value.trim()) {
      box.showError('Enter the talk title.', customTitleInput, [outlineSelect]);
      return;
    }
    const outlineId = isCustom || mode === AWAY_OUTLINE_LATER ? null : mode;
    const body = {
      date: dateInput.value,
      participantId: speakerSelect.value,
      outlineId: outlineId,
      customOutline: isCustom,
      customTitle: isCustom ? customTitleInput.value.trim() : null,
      title: isCustom ? customTitleInput.value.trim() : '',
      destination: destInput.value.trim(),
      notes: notesInput.value.trim(),
    };
    if (original) body.expectedVersion = original.rowVersion || 1;
    saveBtn.disabled = true;
    box.setSaving(true);
    const request = original
      ? ctx.request('PUT', '/public-talk-away/' + encodeURIComponent(original.id), { body: body })
      : ctx.request('POST', '/public-talk-away', { body: body });
    request.then(function () {
      if (closeModal) closeModal();
      h.showMessage(original ? 'Away talk updated.' : 'Away talk added.', 'success');
      onSaved();
    }).catch(function (err) {
      saveBtn.disabled = false;
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  box.dialog.appendChild(makeOpsField(h, 'Date', dateInput));
  box.dialog.appendChild(makeOpsField(h, 'Speaker', speakerSelect));
  box.dialog.appendChild(makeOpsField(h, 'Outline', outlineSelect));
  box.dialog.appendChild(customWrap);
  box.dialog.appendChild(makeOpsField(h, 'Congregation', destInput));
  box.dialog.appendChild(makeOpsField(h, 'Notes (optional)', notesInput));
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(saveBtn);
  box.dialog.appendChild(closeBtn);
  closeModal = mountOverlayModal(box.overlay, dateInput, function () { return !box.isSaving(); });
}

function openAwayTalkPdfDialog(h, ctx, todayIso) {
  const from = opsTodayIso(todayIso);
  const d = new Date(from + 'T00:00:00Z');
  d.setUTCDate(d.getUTCDate() + 180);
  const to = d.toISOString().slice(0, 10);
  const box = openOpsModalShell(h, 'Export away talks PDF');
  const fromInput = document.createElement('input');
  fromInput.type = 'date';
  fromInput.value = from;
  const toInput = document.createElement('input');
  toInput.type = 'date';
  toInput.value = to;
  const pdfDialog = createOpsPdfDialogShare(h, ctx, box, {
    canShare: function () {
      if (!fromInput.value || !toInput.value || fromInput.value > toInput.value) {
        box.showError('Choose a valid date range.');
        return false;
      }
      return true;
    },
    fetchPdf: function () {
      return ctx.requestPdf('/public-talk-away/schedule-pdf', { query: { from: fromInput.value, to: toInput.value } });
    },
    resolveFilename: function (result) {
      return /^clm-away-talks-\d{4}-\d{2}(-to-\d{4}-\d{2})?\.pdf$/.test(result.filename) ? result.filename : 'clm-away-talks.pdf';
    },
  });

  // A PDF prepared for other dates is never shared as these dates' (its name only says the months).
  [fromInput, toInput].forEach(function (input) {
    input.addEventListener('input', pdfDialog.reset);
    input.addEventListener('change', pdfDialog.reset);
  });

  box.dialog.appendChild(makeOpsField(h, 'From', fromInput));
  box.dialog.appendChild(makeOpsField(h, 'To', toInput));
  box.dialog.appendChild(pdfDialog.status);
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(pdfDialog.shareBtn);
  box.dialog.appendChild(pdfDialog.closeBtn);
  pdfDialog.bindClose(mountOverlayModal(box.overlay, fromInput, function () { return !pdfDialog.shareBtn.disabled; }));
}

function paintPublicTalkProgrammeView(h, ctx, shell, container, programme, todayIso, onReload, onReloadSchedule, autoFillWaits) {
  container.innerHTML = '';
  const toolbar = document.createElement('div');
  toolbar.className = 'clm-ops-toolbar';
  const autofillBtn = document.createElement('button');
  autofillBtn.type = 'button';
  autofillBtn.className = 'clm-ops-primary';
  autofillBtn.textContent = 'Auto-fill talks';
  autofillBtn.addEventListener('click', function () {
    openAutofillDialog(h, ctx, opsTodayIso(todayIso), autoFillWaits(), function () {
      onReloadSchedule();
      onReload();
    });
  });
  const importBtn = document.createElement('button');
  importBtn.type = 'button';
  importBtn.textContent = 'Import CSV';
  importBtn.addEventListener('click', function () {
    openTalkImportDialog(h, ctx, function () {
      onReloadSchedule();
      onReload();
    });
  });
  const addOutlineBtn = document.createElement('button');
  addOutlineBtn.type = 'button';
  addOutlineBtn.textContent = 'Add outline';
  addOutlineBtn.addEventListener('click', function () { openOutlineDialog(h, ctx, null, onReload); });
  const addVisitingBtn = document.createElement('button');
  addVisitingBtn.type = 'button';
  addVisitingBtn.textContent = 'Add visiting speaker';
  addVisitingBtn.addEventListener('click', function () { openVisitingSpeakerDialog(h, ctx, programme, null, onReload); });
  toolbar.appendChild(autofillBtn);
  toolbar.appendChild(importBtn);
  toolbar.appendChild(addOutlineBtn);
  toolbar.appendChild(addVisitingBtn);
  container.appendChild(toolbar);

  // Suggestions settings + pending suggestions.
  const sugCard = document.createElement('div');
  sugCard.className = 'clm-ops-card';
  sugCard.appendChild(h.text('h3', 'clm-ops-card-title', 'Speaker outline suggestions'));
  // A change of the setting takes a second tap, as every change here does.
  const suggestionsOn = programme.suggestionsEnabled === true;
  sugCard.appendChild(h.text('p', 'clm-ops-message', suggestionsOn
    ? 'On: approved local speakers can suggest updates to their prepared outlines from More, Talk outlines. Nothing changes until you accept a suggestion.'
    : 'Off: speakers cannot suggest updates to their outlines.'));
  const sugToggle = confirmButton(
    suggestionsOn ? 'Turn off suggestions' : 'Turn on suggestions',
    suggestionsOn ? 'Confirm turn off' : 'Confirm turn on',
    function () {
      sugToggle.disabled = true;
      ctx.request('PUT', '/public-talk-outline-suggestions/setting', { body: { enabled: !suggestionsOn } }).then(function () {
        h.showMessage('Outline suggestion setting saved.', 'success');
        onReload();
      }).catch(function (err) {
        sugToggle.disabled = false;
        shell.showError(err);
      });
    }
  );
  sugCard.appendChild(sugToggle);

  const outlineById = Object.create(null);
  (Array.isArray(programme.outlines) ? programme.outlines : []).forEach(function (ol) {
    if (ol && ol.id !== undefined) outlineById[String(ol.id)] = ol;
  });
  function formatOutlineShort(id) {
    const ol = outlineById[String(id)];
    return ol ? ('No. ' + String(ol.number) + ' ' + String(ol.title || '')) : String(id);
  }

  const suggestions = Array.isArray(programme.suggestions) ? programme.suggestions : [];
  if (suggestions.length === 0) {
    sugCard.appendChild(h.text('p', 'clm-ops-message', 'No pending outline suggestions.'));
  } else {
    suggestions.forEach(function (sug) {
      const row = document.createElement('div');
      row.className = 'clm-ops-card';
      const nextIds = Array.isArray(sug.outlineIds) ? sug.outlineIds.map(String) : [];
      const curIds = Array.isArray(sug.currentOutlineIds) ? sug.currentOutlineIds.map(String) : [];
      const curSet = new Set(curIds);
      const nextSet = new Set(nextIds);
      const added = nextIds.filter(function (id) { return !curSet.has(id); });
      const removed = curIds.filter(function (id) { return !nextSet.has(id); });
      row.appendChild(h.text('strong', '', String(sug.name || '') + ' (' + String(nextIds.length) + ' outlines)'));
      if (added.length > 0) {
        row.appendChild(h.text('p', 'clm-ops-message', 'Add: ' + added.map(formatOutlineShort).join(', ')));
      }
      if (removed.length > 0) {
        row.appendChild(h.text('p', 'clm-ops-message', 'Remove: ' + removed.map(formatOutlineShort).join(', ')));
      }
      if (added.length === 0 && removed.length === 0) {
        row.appendChild(h.text('p', 'clm-ops-message', 'No changes to current outlines.'));
      }
      const rowBtns = document.createElement('div');
      rowBtns.className = 'clm-ops-toolbar';
      // A review cannot be undone (WordPress answers 409 suggestion_not_pending to a second
      // one), so each takes a second tap, and neither button works while one is on its way.
      const acceptBtn = confirmButton('Accept', 'Confirm accept', function () {
        review('accept');
      });
      acceptBtn.classList.add('clm-ops-primary');
      const rejectBtn = confirmButton('Reject', 'Confirm reject', function () {
        review('reject');
      });
      function review(decision) {
        acceptBtn._disarm();
        rejectBtn._disarm();
        acceptBtn.disabled = true;
        rejectBtn.disabled = true;
        ctx.request('POST', '/public-talk-outline-suggestions/' + encodeURIComponent(sug.id) + '/review', {
          body: { decision: decision },
        }).then(function () {
          h.showMessage(decision === 'accept' ? 'Suggestion accepted.' : 'Suggestion rejected.', 'success');
          onReload();
        }).catch(function (err) {
          shell.showError(err);
          acceptBtn.disabled = false;
          rejectBtn.disabled = false;
        });
      }
      rowBtns.appendChild(acceptBtn);
      rowBtns.appendChild(rejectBtn);
      row.appendChild(rowBtns);
      sugCard.appendChild(row);
    });
  }
  container.appendChild(sugCard);

  // Local speakers.
  const localHeading = h.text('h3', 'clm-ops-card-title', 'Local speakers');
  container.appendChild(localHeading);
  (Array.isArray(programme.speakers) ? programme.speakers : []).forEach(function (speaker) {
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    card.appendChild(h.text('strong', '', speaker.name));
    const outlineCount = (speaker.outlineIds || []).length;
    card.appendChild(h.text('p', 'clm-ops-message', localSpeakerStatus(speaker) + ' · ' + (outlineCount === 1 ? '1 outline' : String(outlineCount) + ' outlines')));
    // Only his outlines are changed here: approving a public speaker is done in WordPress.
    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.textContent = 'Edit outlines';
    editBtn.addEventListener('click', function () {
      openLocalSpeakerDialog(h, ctx, programme, speaker, onReload);
    });
    card.appendChild(editBtn);
    container.appendChild(card);
  });

  // Visiting speakers.
  container.appendChild(h.text('h3', 'clm-ops-card-title', 'Visiting speakers'));
  (Array.isArray(programme.visitingSpeakers) ? programme.visitingSpeakers : []).forEach(function (vs) {
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    card.appendChild(h.text('strong', '', vs.name + (vs.active === false ? ' (Inactive)' : '')));
    if (vs.congregation) card.appendChild(h.text('p', 'clm-ops-message', vs.congregation));
    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.textContent = 'Edit';
    editBtn.addEventListener('click', function () {
      openVisitingSpeakerDialog(h, ctx, programme, vs, onReload);
    });
    card.appendChild(editBtn);
    container.appendChild(card);
  });

  // Outlines catalogue.
  container.appendChild(h.text('h3', 'clm-ops-card-title', 'Outlines'));
  (Array.isArray(programme.outlines) ? programme.outlines : []).forEach(function (ol) {
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    card.appendChild(h.text('strong', '', programmeOutlineLabel(ol)));
    const editBtn = document.createElement('button');
    editBtn.type = 'button';
    editBtn.textContent = 'Edit';
    editBtn.addEventListener('click', function () {
      openOutlineDialog(h, ctx, ol, onReload);
    });
    card.appendChild(editBtn);
    container.appendChild(card);
  });
}

/** "12. Title", and " (retired)" for an outline no longer offered, as WordPress and Android say. */
function programmeOutlineLabel(ol) {
  return String(ol.number) + '. ' + String(ol.title) + (ol.active === false ? ' (retired)' : '');
}

/** A local speaker's standing, in Android's words. */
function localSpeakerStatus(speaker) {
  if (speaker.active === false) return 'Left or inactive';
  return speaker.approved === true ? 'Approved public speaker' : 'Not approved yet';
}

/**
 * What a departed brother's outline list says: WordPress then takes only an empty list
 * (Public_Talk_Outlines::assert_can_link_speaker, 409 participant_inactive). Android's words.
 */
const INACTIVE_SPEAKER_OUTLINES_TEXT = 'Left or inactive: his outlines can only be taken away all together. Untick them all to save.';

/** Public_Talk_Outlines takes a visiting speaker's contact of up to 190 characters. */
const MAX_SPEAKER_CONTACT = 190;

/**
 * An outline's number and title as WordPress takes them (Public_Talk_Outlines: a number from 1
 * to 999 and a title of up to 200 characters), checked in Android's words (validateOutlineDraft).
 *
 * @returns {{error: string|null, number?: number, title?: string}}
 */
export function validateOutlineDraft(numberText, titleText) {
  const numberValue = String(numberText === undefined || numberText === null ? '' : numberText).trim();
  const number = /^[0-9]{1,3}$/.test(numberValue) ? Number(numberValue) : 0;
  if (number < 1 || number > MAX_TALK_NUMBER) return { error: 'Enter an outline number from 1 to 999.' };
  const title = String(titleText === undefined || titleText === null ? '' : titleText).trim();
  if (title === '') return { error: 'Enter the outline title.' };
  if (codePoints(title) > MAX_TALK_TITLE) return { error: 'The outline title can be up to 200 characters.' };
  return { error: null, number: number, title: title };
}

/**
 * A visiting speaker as WordPress takes him (Public_Talk_Outlines::create_visiting and
 * update_visiting: a name and a congregation of up to 120 characters each, a contact of up to
 * 190), checked in Android's words (validateVisitingSpeakerDraft). Null when it can be sent.
 */
export function validateVisitingSpeakerDraft(name, congregation, contact) {
  const cleanName = String(name || '').trim();
  const cleanCongregation = String(congregation || '').trim();
  if (cleanName === '') return 'Enter the visiting speaker\u2019s name.';
  if (codePoints(cleanName) > MAX_VISITING_SPEAKER) return 'The speaker\u2019s name can be up to 120 characters.';
  if (cleanCongregation === '') return 'Enter the speaker\u2019s congregation.';
  if (codePoints(cleanCongregation) > MAX_VISITING_SPEAKER) return 'The congregation can be up to 120 characters.';
  if (codePoints(String(contact || '').trim()) > MAX_SPEAKER_CONTACT) return 'Contact details can be up to 190 characters.';
  return null;
}

function openOutlineDialog(h, ctx, original, onSaved) {
  const box = openOpsModalShell(h, original ? 'Edit outline' : 'Add outline');
  const numInput = document.createElement('input');
  numInput.type = 'number';
  numInput.min = '1';
  numInput.max = String(MAX_TALK_NUMBER);
  numInput.inputMode = 'numeric';
  numInput.value = original ? String(original.number) : '';
  const titleInput = document.createElement('input');
  titleInput.type = 'text';
  titleInput.maxLength = MAX_TALK_TITLE;
  titleInput.value = original ? String(original.title) : '';
  const activeCb = document.createElement('input');
  activeCb.type = 'checkbox';
  activeCb.checked = original ? original.active !== false : true;
  let closeModal = null;
  const saveBtn = confirmButton('Save outline', 'Confirm save', function () {
    submit();
  });
  saveBtn.classList.add('clm-ops-primary');
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Cancel';
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });
  box.lockWhileSaving(closeBtn);

  function submit() {
    box.showError('');
    const draft = validateOutlineDraft(numInput.value, titleInput.value);
    if (draft.error) {
      box.showError(draft.error);
      return;
    }
    saveBtn.disabled = true;
    box.setSaving(true);
    const request = original
      ? ctx.request('PUT', '/public-talk-outlines/' + encodeURIComponent(original.id), { body: { number: draft.number, title: draft.title, active: activeCb.checked } })
      : ctx.request('POST', '/public-talk-outlines', { body: { number: draft.number, title: draft.title } });
    request.then(function () {
      if (closeModal) closeModal();
      h.showMessage('Outline saved.', 'success');
      onSaved();
    }).catch(function (err) {
      saveBtn.disabled = false;
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  box.dialog.appendChild(makeOpsField(h, 'Outline number', numInput));
  box.dialog.appendChild(makeOpsField(h, 'Title', titleInput));
  if (original) {
    const activeWrap = document.createElement('label');
    activeWrap.className = 'clm-checkbox-row';
    activeWrap.appendChild(activeCb);
    activeWrap.appendChild(document.createTextNode(' Active'));
    box.dialog.appendChild(activeWrap);
  }
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(saveBtn);
  box.dialog.appendChild(closeBtn);
  closeModal = mountOverlayModal(box.overlay, numInput, function () { return !box.isSaving(); });
}

/**
 * A speaker's outline checklist. It lists the active outlines and every outline the speaker
 * has (those in selected when it opens), a retired one marked "(retired)", so each can still
 * be unticked and none is sent back unseen; WordPress refuses any other retired outline
 * (400 outline_not_found). With onlyHis (a brother who has left or is inactive) it lists only
 * the outlines he has, as Android does: they can only be taken away.
 */
function buildProgrammeOutlinePicker(h, outlines, selected, onlyHis) {
  const initial = new Set(Array.from(selected, String));
  const searchInput = document.createElement('input');
  searchInput.type = 'search';
  searchInput.placeholder = 'Search outlines';
  const searchField = makeOpsField(h, 'Filter outlines', searchInput);
  const filterStatus = createFilterStatus(h);
  const listBox = document.createElement('div');
  listBox.className = 'clm-talk-outline-list';
  const rows = [];
  (Array.isArray(outlines) ? outlines : []).forEach(function (ol) {
    const id = String(ol.id);
    if (!initial.has(id) && (onlyHis === true || ol.active === false)) return;
    const row = document.createElement('label');
    row.className = 'clm-talk-outline-item';
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.checked = selected.has(id);
    cb.addEventListener('change', function () {
      if (cb.checked) selected.add(id);
      else selected.delete(id);
    });
    const text = programmeOutlineLabel(ol);
    row.appendChild(cb);
    row.appendChild(document.createTextNode(' ' + text));
    listBox.appendChild(row);
    rows.push({ row: row, text: text.toLowerCase() });
  });
  if (rows.length === 0) {
    listBox.appendChild(h.text('p', 'clm-ops-message', onlyHis === true ? 'He has no outlines.' : 'No outlines are in the catalogue yet.'));
  }
  searchInput.addEventListener('input', function () {
    const q = searchInput.value.trim().toLowerCase();
    let visibleCount = 0;
    rows.forEach(function (item) {
      const hide = q !== '' && item.text.indexOf(q) === -1;
      item.row.hidden = hide;
      if (!hide) visibleCount += 1;
    });
    filterStatus.announceCount(visibleCount, 'outline', 'outlines', 'No outlines match.', q !== '');
  });
  return {
    searchField: searchField,
    searchInput: searchInput,
    listBox: listBox,
    statusNode: filterStatus.node,
    clearStatus: filterStatus.clear,
  };
}

/**
 * A local speaker's prepared outlines: PUT /public-talk-speakers/{id} with only outlineIds, as
 * Android's savePublicTalkSpeaker sends. Approving a public speaker is done in WordPress
 * (docs/PUBLIC-TALKS.md), so the dialog only says whether he is approved.
 */
function openLocalSpeakerDialog(h, ctx, programme, speaker, onSaved) {
  const box = openOpsModalShell(h, speaker.name);
  const departed = speaker.active === false;
  box.dialog.appendChild(h.text('p', 'clm-ops-badge', localSpeakerStatus(speaker)));
  box.dialog.appendChild(h.text('p', 'clm-ops-description', 'Approval as a public speaker is set in WordPress. Here you choose the outlines he has prepared.'));
  if (departed) box.dialog.appendChild(h.text('p', 'clm-ops-message', INACTIVE_SPEAKER_OUTLINES_TEXT));

  const selected = new Set((speaker.outlineIds || []).map(String));
  const picker = buildProgrammeOutlinePicker(h, programme.outlines, selected, departed);

  let closeModal = null;
  const saveBtn = confirmButton('Save outlines', 'Confirm save', function () {
    submit();
  });
  saveBtn.classList.add('clm-ops-primary');
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Cancel';
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });
  box.lockWhileSaving(closeBtn);

  function submit() {
    box.showError('');
    if (departed && selected.size > 0) {
      box.showError(INACTIVE_SPEAKER_OUTLINES_TEXT);
      return;
    }
    saveBtn.disabled = true;
    box.setSaving(true);
    ctx.request('PUT', '/public-talk-speakers/' + encodeURIComponent(speaker.id), {
      body: { outlineIds: Array.from(selected) },
    }).then(function () {
      if (closeModal) closeModal();
      h.showMessage('Speaker outlines saved.', 'success');
      onSaved();
    }).catch(function (err) {
      saveBtn.disabled = false;
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  box.dialog.appendChild(picker.searchField);
  box.dialog.appendChild(picker.statusNode);
  box.dialog.appendChild(picker.listBox);
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(saveBtn);
  box.dialog.appendChild(closeBtn);
  closeModal = mountOverlayModal(box.overlay, picker.searchInput, function () { return !box.isSaving(); }, null, {
    onClose: picker.clearStatus,
  });
}

function openVisitingSpeakerDialog(h, ctx, programme, original, onSaved) {
  const box = openOpsModalShell(h, original ? 'Edit visiting speaker' : 'Add visiting speaker');
  const nameInput = document.createElement('input');
  nameInput.type = 'text';
  nameInput.maxLength = MAX_VISITING_SPEAKER;
  nameInput.value = original ? String(original.name || '') : '';
  const congInput = document.createElement('input');
  congInput.type = 'text';
  congInput.maxLength = MAX_VISITING_SPEAKER;
  congInput.value = original ? String(original.congregation || '') : '';
  const contactInput = document.createElement('input');
  contactInput.type = 'text';
  contactInput.maxLength = MAX_SPEAKER_CONTACT;
  contactInput.value = original ? String(original.contact || '') : '';
  const activeCb = document.createElement('input');
  activeCb.type = 'checkbox';
  activeCb.checked = original ? original.active !== false : true;
  const selected = new Set(original ? (original.outlineIds || []).map(String) : []);
  const picker = buildProgrammeOutlinePicker(h, programme.outlines, selected, false);

  let closeModal = null;
  const saveBtn = confirmButton(original ? 'Save visiting speaker' : 'Add visiting speaker', original ? 'Confirm save' : 'Confirm add', function () {
    submit();
  });
  saveBtn.classList.add('clm-ops-primary');
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Cancel';
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });
  box.lockWhileSaving(closeBtn);

  function submit() {
    box.showError('');
    const problem = validateVisitingSpeakerDraft(nameInput.value, congInput.value, contactInput.value);
    if (problem) {
      box.showError(problem);
      return;
    }
    const body = {
      name: nameInput.value.trim(),
      congregation: congInput.value.trim(),
      contact: contactInput.value.trim(),
      outlineIds: Array.from(selected),
    };
    if (original) body.active = activeCb.checked;
    saveBtn.disabled = true;
    box.setSaving(true);
    const request = original
      ? ctx.request('PUT', '/public-talk-visiting-speakers/' + encodeURIComponent(original.id), { body: body })
      : ctx.request('POST', '/public-talk-visiting-speakers', { body: body });
    request.then(function () {
      if (closeModal) closeModal();
      h.showMessage('Visiting speaker saved.', 'success');
      onSaved();
    }).catch(function (err) {
      saveBtn.disabled = false;
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  box.dialog.appendChild(makeOpsField(h, 'Name', nameInput));
  box.dialog.appendChild(makeOpsField(h, 'Congregation', congInput));
  box.dialog.appendChild(makeOpsField(h, 'Contact (optional)', contactInput));
  if (original) {
    const activeWrap = document.createElement('label');
    activeWrap.className = 'clm-checkbox-row';
    activeWrap.appendChild(activeCb);
    activeWrap.appendChild(document.createTextNode(' Active'));
    box.dialog.appendChild(activeWrap);
  }
  box.dialog.appendChild(picker.searchField);
  box.dialog.appendChild(picker.statusNode);
  box.dialog.appendChild(picker.listBox);
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(saveBtn);
  box.dialog.appendChild(closeBtn);
  closeModal = mountOverlayModal(box.overlay, nameInput, function () { return !box.isSaving(); }, null, {
    onClose: picker.clearStatus,
  });
}

/** What auto-fill chooses waits until it is published, also in a month that is published. */
const AUTO_FILL_DRAFT_NOTE = 'The names stay a draft until you publish them.';
const REPLACED_TALKS_NOTE = 'A speaker whose published talk goes to somebody else is told now. The new speaker waits until you publish.';

function openAutofillDialog(h, ctx, todayIso, waits, onApplied) {
  const box = openOpsModalShell(h, 'Auto-fill public talks');
  const fromInput = document.createElement('input');
  fromInput.type = 'date';
  fromInput.min = todayIso;
  fromInput.value = todayIso;
  const weeksInput = document.createElement('input');
  weeksInput.type = 'number';
  weeksInput.min = '1';
  weeksInput.max = '26';
  weeksInput.value = '8';
  const repeatInput = document.createElement('input');
  repeatInput.type = 'number';
  repeatInput.min = '4';
  repeatInput.max = '104';
  repeatInput.value = '26';
  const replaceCb = document.createElement('input');
  replaceCb.type = 'checkbox';
  replaceCb.checked = false;
  const replaceWrap = document.createElement('label');
  replaceWrap.className = 'clm-checkbox-row';
  replaceWrap.appendChild(replaceCb);
  replaceWrap.appendChild(document.createTextNode(' Replace unlocked talks'));

  const previewBox = document.createElement('div');
  previewBox.className = 'clm-dialog-stack';
  let lastPreview = null;

  const previewBtn = document.createElement('button');
  previewBtn.type = 'button';
  previewBtn.className = 'clm-ops-primary';
  previewBtn.textContent = 'Preview auto-fill';
  // Saving the plan writes every proposed weekend (and with Replace unlocked talks, over
  // talks already there): it takes a second tap.
  const applyBtn = confirmButton('Apply proposals', 'Confirm apply', function () {
    apply();
  });
  applyBtn.classList.add('clm-ops-primary');
  applyBtn.hidden = true;
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Cancel';
  let closeModal = null;
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });
  box.lockWhileSaving(closeBtn);
  box.lockWhileSaving(previewBtn);

  function resetPreview() {
    lastPreview = null;
    applyBtn._disarm();
    applyBtn.hidden = true;
    previewBox.innerHTML = '';
  }
  [fromInput, weeksInput, repeatInput, replaceCb].forEach(function (el) { el.addEventListener('input', resetPreview); });

  previewBtn.addEventListener('click', async function () {
    box.showError('');
    const weeks = Number(weeksInput.value);
    const repeatWeeks = Number(repeatInput.value);
    if (!fromInput.value || fromInput.value < todayIso) {
      box.showError('Auto-fill starts today or later.', fromInput);
      return;
    }
    if (!Number.isInteger(weeks) || weeks < 1 || weeks > 26) {
      box.showError('Choose between 1 and 26 weeks.', weeksInput);
      return;
    }
    if (!Number.isInteger(repeatWeeks) || repeatWeeks < 4 || repeatWeeks > 104) {
      box.showError('Repeat gap must be between 4 and 104 weeks.', repeatInput);
      return;
    }
    previewBtn.disabled = true;
    try {
      const res = await ctx.request('POST', '/public-talk-auto-fill/preview', {
        body: { from: fromInput.value, weeks: weeks, repeatWeeks: repeatWeeks, replaceUnlocked: replaceCb.checked },
      });
      const pv = res && res.preview ? res.preview : {};
      lastPreview = Array.isArray(pv.proposals) ? pv.proposals : [];
      const kept = Array.isArray(pv.kept) ? pv.kept : [];
      const unfilled = Array.isArray(pv.unfilled) ? pv.unfilled : [];
      previewBox.innerHTML = '';
      previewBox.appendChild(h.text(
        'p',
        'clm-ops-message',
        'Proposed: ' + String(lastPreview.length) + ' · Kept: ' + String(kept.length) + ' · Unfilled: ' + String(unfilled.length)
      ));
      lastPreview.forEach(function (p) {
        previewBox.appendChild(h.text('p', '', String(p.date) + ': ' + String(p.participantName) + ' — No. ' + String(p.outlineNumber) + ' ' + String(p.title)));
        if (p.note) previewBox.appendChild(h.text('p', 'clm-ops-note', String(p.note)));
      });
      unfilled.forEach(function (u) {
        previewBox.appendChild(h.text('p', 'clm-ops-message', 'Unfilled ' + String(u.date || '') + ': ' + String(u.reason || 'No eligible talk found.')));
      });
      if (waits && lastPreview.some(function (p) { return Boolean(p.replacesTalkId); })) {
        previewBox.appendChild(h.text('p', 'clm-ops-note', REPLACED_TALKS_NOTE));
      }
      applyBtn.hidden = lastPreview.length === 0;
    } catch (err) {
      box.showError(errorText(err));
    } finally {
      previewBtn.disabled = false;
    }
  });

  function apply() {
    if (!lastPreview || lastPreview.length === 0) return;
    box.showError('');
    applyBtn.disabled = true;
    box.setSaving(true);
    ctx.request('POST', '/public-talk-auto-fill/apply', {
      body: {
        from: fromInput.value,
        weeks: Number(weeksInput.value),
        repeatWeeks: Number(repeatInput.value),
        replaceUnlocked: replaceCb.checked,
        proposals: lastPreview,
      },
    }).then(function () {
      if (closeModal) closeModal();
      h.showMessage('Public talks auto-filled.' + (waits ? ' ' + AUTO_FILL_DRAFT_NOTE : ''), 'success');
      onApplied();
    }).catch(function (err) {
      applyBtn.disabled = false;
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  if (waits) box.dialog.appendChild(h.text('p', 'clm-ops-note', AUTO_FILL_DRAFT_NOTE));
  box.dialog.appendChild(makeOpsField(h, 'Start weekend', fromInput));
  box.dialog.appendChild(makeOpsField(h, 'Weeks (1–26)', weeksInput));
  box.dialog.appendChild(makeOpsField(h, 'Minimum repeat gap (weeks, 4–104)', repeatInput));
  box.dialog.appendChild(replaceWrap);
  box.dialog.appendChild(previewBox);
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(previewBtn);
  box.dialog.appendChild(applyBtn);
  box.dialog.appendChild(closeBtn);
  closeModal = mountOverlayModal(box.overlay, fromInput, function () { return !previewBtn.disabled && !box.isSaving(); });
}

/** The first line Public_Talk_Import takes (docs/PUBLIC-TALKS.md); WordPress refuses any other (400 import_header). */
const TALK_IMPORT_HEADER = 'type,date,speaker,congregation,outline_number,custom_title,destination,notes,chairman,reader';

/**
 * The lines of a CSV check or import WordPress did not take, in Android's words ("Line 3: …"):
 * each row of the answer (Public_Talk_Import: {line, errors, status}) with its errors.
 */
export function talkImportProblems(result) {
  const rows = result && Array.isArray(result.rows) ? result.rows : [];
  const out = [];
  rows.forEach(function (row) {
    if (!row || typeof row !== 'object') return;
    const errors = (Array.isArray(row.errors) ? row.errors : []).filter(function (error) {
      return typeof error === 'string' && error.trim() !== '';
    });
    if (errors.length === 0) return;
    out.push('Line ' + String(row.line) + ': ' + errors.join(' '));
  });
  return out;
}

function openTalkImportDialog(h, ctx, onImported) {
  const box = openOpsModalShell(h, 'Import public talks (CSV)');
  box.dialog.appendChild(h.text(
    'p',
    'clm-ops-description',
    'The first line must be: ' + TALK_IMPORT_HEADER + '. Check the file first: imported talks are locked, so auto-fill will not replace them.'
  ));
  const csvInput = document.createElement('textarea');
  csvInput.rows = 6;
  csvInput.placeholder = TALK_IMPORT_HEADER;
  const policySelect = document.createElement('select');
  [['skip', 'Skip conflicting rows'], ['reject', 'Reject if any row fails']].forEach(function (pair) {
    const o = document.createElement('option');
    o.value = pair[0];
    o.textContent = pair[1];
    policySelect.appendChild(o);
  });
  const previewSummary = document.createElement('div');
  previewSummary.className = 'clm-dialog-stack';
  const policyNote = h.text(
    'p',
    'clm-ops-message',
    'With Reject if any row fails, nothing is imported while a line is not ready. Fix those lines, or choose Skip conflicting rows.'
  );
  policyNote.hidden = true;
  const previewBtn = document.createElement('button');
  previewBtn.type = 'button';
  previewBtn.className = 'clm-ops-primary';
  previewBtn.textContent = 'Preview import';
  // Each imported row is saved as a locked talk: importing takes a second tap.
  const commitBtn = confirmButton('Import ready rows', 'Confirm import', function () {
    commit();
  });
  commitBtn.classList.add('clm-ops-primary');
  commitBtn.hidden = true;
  const closeBtn = document.createElement('button');
  closeBtn.type = 'button';
  closeBtn.textContent = 'Cancel';
  let closeModal = null;
  closeBtn.addEventListener('click', function () { if (closeModal) closeModal(); });
  box.lockWhileSaving(closeBtn);
  box.lockWhileSaving(previewBtn);

  // The counts of the last check of the CSV as it is now, or null.
  let checked = null;

  /** Import is offered only for ready rows WordPress will take: under Reject, not while a line is blocked. */
  function syncCommit() {
    const refused = checked !== null && checked.ready > 0 && checked.blocked > 0 && policySelect.value === 'reject';
    commitBtn.hidden = checked === null || checked.ready === 0 || refused;
    if (commitBtn.hidden) commitBtn._disarm();
    policyNote.hidden = !refused;
  }

  /** The counts, then each line WordPress did not take and why (as Android and WordPress list them). */
  function showLines(heading, linesHeading, result) {
    previewSummary.innerHTML = '';
    previewSummary.appendChild(h.text('p', '', heading));
    const problems = talkImportProblems(result);
    if (problems.length === 0) return;
    previewSummary.appendChild(h.text('p', 'clm-ops-message', linesHeading));
    const list = document.createElement('ul');
    problems.forEach(function (line) {
      list.appendChild(h.text('li', '', line));
    });
    previewSummary.appendChild(list);
  }

  csvInput.addEventListener('input', function () {
    checked = null;
    previewSummary.innerHTML = '';
    syncCommit();
  });
  policySelect.addEventListener('change', syncCommit);

  previewBtn.addEventListener('click', async function () {
    box.showError('');
    if (!csvInput.value.trim()) {
      box.showError('Paste CSV rows to preview.', csvInput);
      return;
    }
    checked = null;
    syncCommit();
    previewBtn.disabled = true;
    try {
      const res = await ctx.request('POST', '/public-talk-import', {
        body: { csv: csvInput.value, mode: 'preview', conflictPolicy: policySelect.value },
      });
      checked = { ready: Number(res && res.ready) || 0, blocked: Number(res && res.blocked) || 0 };
      showLines('Ready: ' + String(checked.ready) + ' · Blocked: ' + String(checked.blocked), 'These lines are not ready:', res);
      syncCommit();
    } catch (err) {
      previewSummary.innerHTML = '';
      box.showError(errorText(err));
    } finally {
      previewBtn.disabled = false;
    }
  });

  function commit() {
    box.showError('');
    commitBtn.disabled = true;
    box.setSaving(true);
    ctx.request('POST', '/public-talk-import', {
      body: { csv: csvInput.value, mode: 'commit', conflictPolicy: policySelect.value },
    }).then(function (res) {
      const saved = Number(res && res.saved) || 0;
      const imported = 'Imported ' + String(saved) + ' public talk(s).';
      if (talkImportProblems(res).length === 0) {
        if (closeModal) closeModal();
        h.showMessage(imported, 'success');
        onImported();
        return;
      }
      // Skipped lines, or lines WordPress refused as it saved them: the dialog stays open and
      // names them, so no weekend goes missing unnoticed. The file is checked again before
      // another import.
      commitBtn.disabled = false;
      box.setSaving(false);
      checked = null;
      syncCommit();
      showLines(imported, 'These lines were not imported:', res);
      closeBtn.textContent = 'Close';
      if (saved > 0) {
        h.showMessage(imported, 'success');
        onImported();
      }
    }).catch(function (err) {
      commitBtn.disabled = false;
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  box.dialog.appendChild(makeOpsField(h, 'CSV data', csvInput));
  box.dialog.appendChild(makeOpsField(h, 'Conflict policy', policySelect));
  box.dialog.appendChild(previewSummary);
  box.dialog.appendChild(policyNote);
  box.dialog.appendChild(box.errBox);
  box.dialog.appendChild(previewBtn);
  box.dialog.appendChild(commitBtn);
  box.dialog.appendChild(closeBtn);
  closeModal = mountOverlayModal(box.overlay, csvInput, function () { return !previewBtn.disabled && !box.isSaving(); });
}

/**
 * The livestream of a weekend that has one in place of a public talk, or null for a talk and for
 * anything this page cannot read. The same as parseTalkLivestream in ./core.
 */
function normalizeLivestream(raw) {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw) || typeof raw.title !== 'string' || raw.title.trim() === '') return null;
  const livestream = { title: raw.title.trim() };
  const readable = ['openingPrayerParticipantId', 'openingPrayerName', 'closingPrayerParticipantId', 'closingPrayerName'].every(function (key) {
    const value = raw[key] === undefined || raw[key] === null ? '' : raw[key];
    livestream[key] = value === '' ? null : value;
    return typeof value === 'string';
  });
  return readable ? livestream : null;
}

export function normalizeTalk(sent) {
  const livestream = normalizeLivestream(sent && sent.livestream);
  // What a livestream says as a talk, to apps that do not know it, is not shown.
  const raw = livestream === null
    ? sent
    : Object.assign({}, sent, { title: livestream.title, speakerName: '', chairmanName: null, watchtowerReaderName: null, hospitality: null });
  let hospitality = null;
  if (raw && raw.hospitality && typeof raw.hospitality === 'object') {
    const hostName = raw.hospitality.hostName !== undefined && raw.hospitality.hostName !== null
      ? String(raw.hospitality.hostName).trim() : '';
    hospitality = {
      canOffer: raw.hospitality.canOffer === true,
      arranged: raw.hospitality.arranged === true,
      mine: raw.hospitality.mine === true,
      hostName: hostName === '' ? null : hostName,
      // Only devices that manage public talks get the key, null until someone offers.
      hostShown: Object.prototype.hasOwnProperty.call(raw.hospitality, 'hostName'),
      // The groups whose publishers may offer (since plugin 0.1.192); empty when anyone may.
      groups: hospitalityGroupList(raw.hospitality.groups),
    };
  }
  return {
    id: raw.id !== undefined && raw.id !== null ? String(raw.id) : '',
    date: raw.date !== undefined && raw.date !== null ? String(raw.date) : '',
    talkNumber: raw.talkNumber === undefined || raw.talkNumber === null ? null : Number(raw.talkNumber),
    title: raw.title !== undefined && raw.title !== null ? String(raw.title) : '',
    speakerName: raw.speakerName !== undefined && raw.speakerName !== null ? String(raw.speakerName) : '',
    isLocal: raw.isLocal === true,
    speakerParticipantId: raw.speakerParticipantId !== undefined && raw.speakerParticipantId !== null
      ? String(raw.speakerParticipantId) : null,
    chairmanParticipantId: raw.chairmanParticipantId !== undefined && raw.chairmanParticipantId !== null
      ? String(raw.chairmanParticipantId) : null,
    chairmanName: raw.chairmanName !== undefined && raw.chairmanName !== null ? String(raw.chairmanName) : null,
    watchtowerReaderParticipantId: raw.watchtowerReaderParticipantId !== undefined && raw.watchtowerReaderParticipantId !== null
      ? String(raw.watchtowerReaderParticipantId) : null,
    watchtowerReaderName: raw.watchtowerReaderName !== undefined && raw.watchtowerReaderName !== null
      ? String(raw.watchtowerReaderName) : null,
    songNumber: raw.songNumber === undefined || raw.songNumber === null ? null : Number(raw.songNumber),
    status: raw.status !== undefined && raw.status !== null ? String(raw.status) : 'planned',
    // An event cancels that weekend's meeting: the talk is kept only to be moved.
    weekendCancelled: raw.weekendCancelled === true,
    // The circuit overseer speaks that weekend instead: this talk has to be moved.
    displacedByVisit: raw.displacedByVisit === true,
    rowVersion: Number(raw.rowVersion) || 1,
    hospitality: hospitality,
    speakerCongregation: raw.speakerCongregation !== undefined && raw.speakerCongregation !== null
      ? String(raw.speakerCongregation) : null,
    hasMedia: raw.hasMedia === true,
    speakerStays: raw.speakerStays === true,
    // Who hosts the speaker, for a device that manages talks: null for nobody, undefined when WordPress did not say.
    hospitalityHostId: raw.hospitalityHostId === undefined
      ? undefined
      : (raw.hospitalityHostId === null || raw.hospitalityHostId === '' ? null : String(raw.hospitalityHostId)),
    livestream: livestream,
    // Which of its names wait to be published: speaker, which stands for the talk itself, chairman, watchtowerReader, host;
    // of a livestream openingPrayer and closingPrayer.
    draftRoles: Array.isArray(raw.draftRoles) ? raw.draftRoles.map(String) : [],
    // The groups named for hospitality, for a device that manages talks (since
    // plugin 0.1.192); null from an older plugin, which has none.
    hospitalityGroupIds: Array.isArray(raw.hospitalityGroupIds)
      ? raw.hospitalityGroupIds.filter(function (id) { return Number.isInteger(id) && id > 0; })
      : null,
  };
}

/**
 * Groups as {id, label}: a hospitality state's groups, or the schedule's
 * hospitalityGroupChoices. Anything malformed is left out.
 *
 * @param {unknown} raw The list WordPress sent.
 * @returns {Array<{id:number, label:string}>}
 */
export function hospitalityGroupList(raw) {
  if (!Array.isArray(raw)) return [];
  return raw.filter(function (group) {
    return group && typeof group === 'object' && Number.isInteger(group.id) && group.id > 0 &&
      typeof group.label === 'string' && group.label.trim() !== '';
  }).map(function (group) {
    return { id: group.id, label: group.label.trim() };
  });
}

/** "Group 2 is looking after hospitality for this speaker." (Android: hospitalityGroupsText). */
export function hospitalityGroupsLine(groups) {
  const labels = groups.map(function (group) { return group.label; });
  const named = labels.length === 1
    ? labels[0]
    : labels.slice(0, -1).join(', ') + ' and ' + labels[labels.length - 1];
  return named + (labels.length === 1 ? ' is' : ' are') + ' looking after hospitality for this speaker.';
}

/** "Hospitality from Group 1, Group 2", as WordPress's talk list and Android's summary say it; null when anyone may offer. */
export function hospitalityFromLine(groups) {
  if (!Array.isArray(groups) || groups.length === 0) return null;
  return 'Hospitality from ' + groups.map(function (group) { return group.label; }).join(', ');
}

/** Added when a host withdrawing could not offer again (they offered before the groups were named). */
export const NO_OFFER_AFTER_WITHDRAW_TEXT = "If you withdraw, you can't offer again.";

/**
 * "Hospitality from": a box for each active group, the talk's own ticked
 * (choices from GET /schedule hospitalityGroupChoices). None ticked lets
 * anyone offer. Null without choices (a plugin older than 0.1.192, or no
 * active group): the save then leaves the groups a talk names alone.
 *
 * @returns {{wrap:HTMLElement, ids:function():Array<number>}|null}
 */
/** Whether two lists of ids hold the same ids in the same order. */
function sameIds(a, b) {
  return Array.isArray(a) && Array.isArray(b) && a.length === b.length && a.every(function (id, index) { return id === b[index]; });
}

function hospitalityGroupsField(h, choices, selectedIds) {
  if (!Array.isArray(choices) || choices.length === 0) return null;
  const selected = Array.isArray(selectedIds) ? selectedIds : [];
  const wrap = document.createElement('fieldset');
  wrap.className = 'clm-ops-field clm-ops-hospitality-groups';
  wrap.appendChild(h.text('legend', 'clm-ops-field-label', 'Hospitality from'));
  const boxes = choices.map(function (group) {
    const box = labeledCheckbox(h, group.label, selected.indexOf(group.id) !== -1, true);
    wrap.appendChild(box.wrap);
    return { id: group.id, input: box.input };
  });
  wrap.appendChild(h.text(
    'p',
    'clm-ops-card-sub',
    'Only publishers in the ticked groups can offer to take the speaker for coffee or a meal. Tick none to let anyone offer. An offer already made stays.'
  ));
  return {
    wrap: wrap,
    ids: function () {
      return boxes.filter(function (box) { return box.input.checked; }).map(function (box) { return box.id; });
    },
  };
}

/** "No. 23 · Who Really Rules the World?", or a placeholder until the title is set. */
function talkTitleLine(talk) {
  const title = talk.title.trim() === '' ? 'Title to be announced' : talk.title.trim();
  if (talk.talkNumber !== null && Number.isInteger(talk.talkNumber)) {
    return 'No. ' + talk.talkNumber + ' · ' + title;
  }
  return title;
}

/** "Speaker: John Smith (visiting from Hollybank)", or a placeholder until a speaker is set. */
function talkSpeakerLine(talk) {
  const name = talk.speakerName.trim();
  if (name === '') return 'Speaker to be announced';
  if (!talk.isLocal) {
    const congregation = talk.speakerCongregation ? talk.speakerCongregation.trim() : '';
    return 'Speaker: ' + name + (congregation === '' ? ' (visiting)' : ' (visiting from ' + congregation + ')');
  }
  return 'Speaker: ' + name;
}

function assignedDisplayName(name) {
  if (name === undefined || name === null) return 'Not chosen yet';
  const text = String(name).trim();
  return text === '' ? 'Not chosen yet' : text;
}

function talkAttention(talk) {
  const missing = [];
  if (talk.title.trim() === '') missing.push('title');
  if (talk.speakerName.trim() === '') missing.push('speaker');
  if (talk.songNumber === null) missing.push('song');
  if (missing.length === 0) return null;
  return 'Needs attention: ' + missing.join(', ') + ' not set.';
}

/**
 * What of the talks is not published yet (since plugin 0.1.329). Whoever plans a schedule has the names
 * that wait, and mark() puts the Draft badge beside one. For anyone else notSent() names the places whose
 * names WordPress leaves out. Neither says anything on a page that still holds an older ./core.
 */
function talkPublication(ctx, raw) {
  const drafts = ctx.drafts || null;
  const planner = Boolean(raw && Array.isArray(raw.drafts));
  const months = raw && raw.unpublishedMonths && Array.isArray(raw.unpublishedMonths.publicTalks) ? raw.unpublishedMonths.publicTalks : [];
  return {
    mark: function (node, waits) {
      if (drafts && waits) {
        node.appendChild(document.createTextNode(' '));
        node.appendChild(drafts.badge());
      }
      return node;
    },
    notSent: function (talk, role) {
      return drafts !== null && !planner && (talk.draftRoles.indexOf(role) !== -1 || months.indexOf(drafts.monthOf(talk.date)) !== -1);
    },
    notPublishedYet: drafts ? drafts.notPublishedYet : '',
  };
}

function paintTalks(list, raw, canSwap, canHospitality, ctx, h, shell, reload, groupChoices) {
  list.innerHTML = '';
  const rows = Array.isArray(raw && raw.publicTalks) ? raw.publicTalks : [];
  const today = (raw && raw.today !== undefined && raw.today !== null)
    ? String(raw.today)
    : isoDay(new Date());
  const talks = rows.map(normalizeTalk).filter(function (talk) {
    return talk.id !== '' && talk.status !== 'cancelled' && talk.date >= today;
  }).sort(function (a, b) {
    if (a.date < b.date) return -1;
    if (a.date > b.date) return 1;
    if (a.id < b.id) return -1;
    if (a.id > b.id) return 1;
    return 0;
  });
  // A visit weekend is told of first: the circuit overseer gives the talk, whether or not one is planned.
  const weekends = upcomingWeekends(raw, today);
  const visits = weekends.filter(function (weekend) { return weekend.visit; });
  const publication = talkPublication(ctx, raw);
  const conductorOptions = {
    canSwap: canSwap,
    today: today,
    onChooseConductor: ctx && typeof ctx.chooseConductor === 'function' ? ctx.chooseConductor : null,
  };
  visits.forEach(function (weekend) {
    list.appendChild(renderVisitWeekendCard(h, weekend, talks, canSwap, publication, function () {
      openVisitTalk(h, ctx, shell, weekend, reload, function (err) {
        // Loading clears the error line, so the reason comes after it.
        Promise.resolve(reload()).then(function (loaded) {
          if (loaded !== false) shell.showError(err);
        }, function (reloadErr) {
          shell.showError(reloadErr);
        });
      });
    }, conductorOptions));
  });
  if (talks.length === 0) {
    if (visits.length === 0) list.appendChild(h.text('p', 'clm-ops-message', 'No upcoming public talks are scheduled.'));
    return;
  }
  const livestreams = talks.filter(function (talk) { return talk.livestream !== null; }).length;
  list.appendChild(h.text(
    'p',
    'clm-ops-message',
    [[talks.length - livestreams, 'upcoming talk'], [livestreams, 'upcoming branch programme']]
      .filter(function (entry) { return entry[0] > 0; })
      .map(function (entry) { return entry[0] + ' ' + entry[1] + (entry[0] === 1 ? '' : 's'); })
      .join(' and ')
  ));
  const summary = renderHospitalitySummary(h, talks.map(function (talk) { return asVisitTalk(talk, weekends); }), publication);
  if (summary) list.appendChild(summary);
  talks.forEach(function (talk) {
    list.appendChild(renderTalkCard(h, talk, canSwap, canHospitality, ctx, shell, reload, groupChoices, weekends, publication, conductorOptions));
  });
  if (!canSwap) {
    list.appendChild(readOnlyPanel(
      h,
      'Read-only',
      'This device may view public talks but not change their details.'
    ));
  }
}

/**
 * What the coming weekends have besides their talks (GET /schedule weekends, since plugin 0.1.325):
 * the circuit overseer's visit and who conducts the Watchtower study.
 *
 * @returns {Array<{date:string, visit:(object|null), conductor:(string|null), reason:string, conductorVersion:(string|null), draft:(true|undefined)}>}
 */
export function upcomingWeekends(raw, today) {
  return (Array.isArray(raw && raw.weekends) ? raw.weekends : []).filter(function (weekend) {
    return weekend && typeof weekend === 'object' && typeof weekend.date === 'string' && weekend.date >= today;
  }).map(function (weekend) {
    const conductor = weekend.conductor && typeof weekend.conductor === 'object' ? weekend.conductor : null;
    const conductorVersion = conductor !== null && typeof conductor.version === 'string' && conductor.version.trim() !== ''
      ? conductor.version.trim()
      : null;
    return {
      date: weekend.date,
      visit: weekend.circuitVisit && typeof weekend.circuitVisit === 'object' ? weekend.circuitVisit : null,
      conductor: conductor === null ? null : (conductor.needed === true || !conductor.name ? 'Conductor needed' : String(conductor.name)),
      reason: conductor !== null && conductor.needed === true ? String(conductor.reason || '') : '',
      conductorVersion: conductorVersion,
      ...(conductor !== null && conductor.draft === true ? { draft: true } : {}),
    };
  });
}

/** "Watchtower conductor: Ben Elder", or why one is needed with an inline picker when permitted. */
function appendConductor(h, card, weekend, publication, options) {
  if (!weekend || weekend.conductor === null) return;
  const needed = weekend.conductor === 'Conductor needed';
  if (!needed) {
    card.appendChild(publication.mark(h.text('p', 'clm-ops-card-sub', 'Watchtower conductor: ' + weekend.conductor), weekend.draft === true));
    return;
  }
  const canSwap = Boolean(options && options.canSwap);
  const today = options && typeof options.today === 'string' ? options.today : '';
  const onChoose = options && typeof options.onChooseConductor === 'function' ? options.onChooseConductor : null;
  const canChoose = canSwap && onChoose !== null && Boolean(weekend.conductorVersion) && (!today || weekend.date >= today);
  card.appendChild(h.text('p', 'clm-ops-badge', 'Conductor needed'));
  if (canChoose) {
    if (weekend.reason) card.appendChild(h.text('p', 'clm-ops-note', weekend.reason));
    const choose = document.createElement('button');
    choose.type = 'button';
    choose.className = 'clm-ops-primary';
    choose.textContent = 'Choose Watchtower conductor';
    choose.addEventListener('click', function () {
      onChoose(weekend);
    });
    card.appendChild(choose);
  } else {
    const note = canSwap ? (weekend.reason + ' Choose a conductor on the Schedule.').trim() : weekend.reason;
    if (note) card.appendChild(h.text('p', 'clm-ops-note', note));
  }
}

/** The circuit overseer's weekend programme, as the Schedule shows it. */
function renderVisitWeekendCard(h, weekend, talks, canSwap, publication, onChoose, conductorOptions) {
  const visit = weekend.visit;
  const speaker = visit.overseerName || 'Circuit overseer';
  const title = function (value) { return (value || 'Title to be announced') + ' \u2014 ' + speaker; };
  const card = document.createElement('div');
  card.className = 'clm-ops-card';
  card.appendChild(h.text('p', 'clm-ops-card-date', weekend.date));
  card.appendChild(h.text('h3', 'clm-ops-card-title', 'Circuit Overseer visit'));
  card.appendChild(h.text('p', 'clm-ops-card-sub', 'Public talk: ' + title(visit.publicTalkTitle)));
  card.appendChild(h.text('p', 'clm-ops-card-sub', 'Watchtower study: ' + (visit.watchtowerMinutes || 30) + ' minutes'));
  card.appendChild(h.text('p', 'clm-ops-card-sub', 'Concluding talk: ' + title(visit.concludingTalkTitle)));
  card.appendChild(h.text('p', 'clm-ops-card-sub', 'Closing song: ' + (visit.closingSongNumber || 'To be announced')));
  const planned = talks.filter(function (talk) { return talk.date === weekend.date; });
  if (planned.length === 0) {
    appendConductor(h, card, weekend, publication, conductorOptions);
    if (canSwap) {
      const choose = document.createElement('button');
      choose.type = 'button';
      choose.textContent = 'Choose chairman and reader';
      choose.addEventListener('click', onChoose);
      card.appendChild(choose);
    }
  }
  return card;
}

/** Focused dialog for choosing the chairman and Watchtower reader of a Circuit Overseer visit weekend. */
function openVisitPeopleDialog(h, ctx, shell, weekend, onSaved, onTaken) {
  if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
    shell.showError(new Error('This device may not add public talks.'));
    return;
  }
  const date = weekend.date;
  const visit = (weekend.visit || weekend.circuitVisit) || {};
  const fullTitle = String(visit.publicTalkTitle || '').trim();
  const overseerName = String(visit.overseerName || '').trim();
  const speakerSummary = overseerName && overseerName.toLowerCase() !== 'circuit overseer'
    ? overseerName + ' (Circuit overseer)'
    : 'Circuit overseer';
  const watchtowerMinutes = Number(visit.watchtowerMinutes) || 30;
  let conductorName = null;
  const conductorWaits = weekend.draft === true || Boolean(weekend.conductor) && weekend.conductor.draft === true;
  if (typeof weekend.conductor === 'string') {
    conductorName = weekend.conductor !== 'Conductor needed' && weekend.conductor.trim() !== '' ? weekend.conductor.trim() : null;
  } else if (weekend.conductor && typeof weekend.conductor === 'object' && weekend.conductor.needed !== true && weekend.conductor.name) {
    conductorName = String(weekend.conductor.name).trim() || null;
  }
  const watchtowerSummary = 'Watchtower study: ' + watchtowerMinutes + ' minutes' + (conductorName ? ' \u00b7 Conductor: ' + conductorName + (conductorWaits ? ' (draft)' : '') : '');

  const box = openOpsModalShell(h, 'Choose chairman and reader');
  const dialog = box.dialog;

  const summary = document.createElement('div');
  summary.className = 'clm-ops-visit-summary';
  summary.appendChild(h.text('p', 'clm-ops-visit-summary-date', friendlyDate(date)));
  summary.appendChild(h.text('p', 'clm-ops-visit-summary-line clm-ops-visit-summary-line--primary', 'Public talk: ' + (fullTitle || 'Title to be announced')));
  summary.appendChild(h.text('p', 'clm-ops-visit-summary-line', 'Speaker: ' + speakerSummary));
  summary.appendChild(h.text('p', 'clm-ops-visit-summary-line', watchtowerSummary));
  dialog.appendChild(summary);

  const dutyHelp = weekendDutyHelp(h);
  dialog.appendChild(dutyHelp.note);

  const chairmanWrap = document.createElement('label');
  chairmanWrap.className = 'clm-ops-field';
  chairmanWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Chairman (optional)'));
  const chairmanSelect = document.createElement('select');
  chairmanWrap.appendChild(chairmanSelect);
  dialog.appendChild(chairmanWrap);

  const conductorNote = h.text('p', 'clm-ops-note', 'The conductor cannot also be the weekend chairman or the Watchtower reader that day.');
  conductorNote.hidden = true;
  dialog.appendChild(conductorNote);

  const readerWrap = document.createElement('label');
  readerWrap.className = 'clm-ops-field';
  readerWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Watchtower reader (optional)'));
  const readerSelect = document.createElement('select');
  readerWrap.appendChild(readerSelect);
  dialog.appendChild(readerWrap);

  const peopleNote = h.text('p', 'clm-ops-message', '');
  peopleNote.hidden = true;
  dialog.appendChild(peopleNote);
  dialog.appendChild(box.errBox);

  function fillOptionalSelect(select, candidates) {
    select.innerHTML = '';
    const none = document.createElement('option');
    none.value = '';
    none.textContent = 'Not chosen yet';
    select.appendChild(none);
    candidates.forEach(function (candidate) {
      const option = document.createElement('option');
      option.value = candidate.id;
      option.textContent = candidateOptionText(candidate);
      option.disabled = candidate.conductsWatchtower === true;
      select.appendChild(option);
    });
  }

  function paintCandidateNotes(chairmen, readers) {
    peopleNote.innerHTML = '';
    const seen = {};
    const notes = [];
    chairmen.concat(readers).forEach(function (candidate) {
      if (seen[candidate.id]) return;
      seen[candidate.id] = true;
      const parts = [];
      if (candidate.onSupportRoster) parts.push('On the support roster this Sunday');
      if (candidate.workedPreviousWeek) parts.push('Had an assignment last week');
      if (parts.length > 0) notes.push(candidate.displayName + ' \u2014 ' + parts.join('. '));
    });
    if (notes.length === 0) {
      peopleNote.hidden = true;
      return;
    }
    peopleNote.hidden = false;
    peopleNote.appendChild(document.createTextNode(notes.join('; ')));
  }

  function loadPeople() {
    if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_CANDIDATES)) {
      box.showError('This device may not load eligible speakers for this date.');
      return;
    }
    chairmanSelect.disabled = true;
    readerSelect.disabled = true;
    ctx.request('GET', '/public-talks/speakers', { query: { date: date } }).then(function (raw) {
      const chairmen = normalizeCandidates(raw && raw.chairmen);
      const readers = normalizeCandidates(raw && raw.readers);
      chairmanSelect.disabled = false;
      readerSelect.disabled = false;
      fillOptionalSelect(chairmanSelect, chairmen);
      fillOptionalSelect(readerSelect, readers);
      conductorNote.hidden = !chairmen.concat(readers).some(function (candidate) { return candidate.conductsWatchtower; });
      dutyHelp.show(chairmen.concat(readers));
      paintCandidateNotes(chairmen, readers);
      if (!dialog.contains(document.activeElement)) chairmanSelect.focus();
    }).catch(function (err) {
      chairmanSelect.disabled = false;
      readerSelect.disabled = false;
      box.showError(errorText(err));
    });
  }

  const actions = attachModalSaveActions(box, {
    saveLabel: 'Save',
    confirmLabel: 'Confirm save',
    onConfirm: function () {
      submit();
    },
  });

  function submit() {
    box.showError('');
    const chairmanId = chairmanSelect.value || null;
    const readerId = readerSelect.value || null;
    if (chairmanId && readerId && chairmanId === readerId) {
      box.showError('Chairman and Watchtower reader must be different people.');
      return;
    }
    if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
      box.showError('This device is no longer allowed to add public talks.');
      return;
    }
    box.setSaving(true);
    const body = {
      date: date,
      talkNumber: null,
      // A talk has less room for a title than the visit; the programme shows the visit's title either way.
      title: codePoints(fullTitle) > MAX_TALK_TITLE ? '' : fullTitle,
      songNumber: null,
      speakerParticipantId: null,
      // Not his name: it can be longer than a talk has room for, and these words stay his when the event's name is changed.
      speaker: { name: 'Circuit overseer', congregation: '' },
      hasMedia: false,
      speakerStays: false,
      chairmanParticipantId: chairmanId,
      watchtowerReaderParticipantId: readerId,
    };
    ctx.request('POST', '/public-talks', {
      body: body,
    }).then(function () {
      actions.close();
      h.showMessage('Public talk added.', 'success');
      onSaved();
    }).catch(function (err) {
      box.setSaving(false);
      if (onTaken && err && err.code === 'clm_talk_date_taken') {
        actions.close();
        onTaken(err);
        return;
      }
      box.showError(errorText(err));
    });
  }

  loadPeople();
  actions.mount(chairmanSelect);
}

/** Focused chairman and reader dialog for the circuit overseer's own talk; it is only made when saved. */
function openVisitTalk(h, ctx, shell, weekend, onSaved, onTaken) {
  openVisitPeopleDialog(h, ctx, shell, weekend, function () { onSaved(); }, onTaken);
}

/**
 * The same dialog over the Schedule or the Overview, which have the weekend of GET /schedule
 * ({date, circuitVisit}) and their own way to refresh. onTaken(error) is called instead when
 * somebody else planned a talk for that date meanwhile.
 */
export function openVisitWeekendTalk(ctx, weekend, onSaved, onTaken) {
  if (ctx.helpers && typeof ctx.helpers.mountAccessibleModal === 'function') activeOpsModalController = ctx.helpers.mountAccessibleModal;
  const h = makeHelpers(ctx);
  const shell = { showError: function (error) { h.showMessage(errorText(error), 'error'); } };
  openVisitTalk(h, ctx, shell, weekend, onSaved, onTaken);
}

/** The circuit overseer's own talk with its title and his name from Special events, as publishers and the PDF have them. */
function asVisitTalk(talk, weekends) {
  const weekend = (weekends || []).find(function (entry) { return entry.date === talk.date; });
  const visit = weekend ? weekend.visit : null;
  if (!visit || visit.talkId !== talk.id) return talk;
  return Object.assign({}, talk, { title: visit.publicTalkTitle || talk.title, speakerName: visit.overseerName || talk.speakerName });
}

/** What to do with a talk on the weekend of a visit; ownTalk: the circuit overseer's own is planned as well. */
function moveTalkHint(talk, ownTalk) {
  const move = 'The circuit overseer gives the talk this weekend, so move this talk to another date. Its chairman and reader move with it';
  if (ownTalk) return move + '.';
  return move + ', so choose them again for the visit weekend.'
    // A talk typed by hand may have him under another name.
    + (talk.isLocal ? '' : ' If it is the circuit overseer\u2019s own talk, change its speaker to \u201cCircuit overseer\u201d instead.');
}

/** "Chairman: Ben Elder", marked while he waits; without a name that nobody is chosen yet, or that he is not published. */
function talkDutyLine(h, publication, talk, label, name, role) {
  const missing = publication.notSent(talk, role) ? publication.notPublishedYet : assignedDisplayName(null);
  const known = name !== null && name.trim() !== '';
  return publication.mark(h.text('p', 'clm-ops-card-sub', label + ': ' + (known ? name.trim() : missing)), known && talk.draftRoles.indexOf(role) !== -1);
}

/** A livestream from the branch office: its title and who prays, and nothing of a talk. */
function renderLivestreamCard(h, talk, canSwap, ctx, shell, reload, publication) {
  const livestream = talk.livestream;
  const card = document.createElement('div');
  card.className = 'clm-ops-card';
  card.appendChild(h.text('p', 'clm-ops-card-date', talk.date));
  card.appendChild(publication.mark(
    h.text('h3', 'clm-ops-card-title', livestream.title),
    talk.draftRoles.indexOf('speaker') !== -1
  ));
  card.appendChild(h.text('p', 'clm-ops-card-sub', 'Branch programme'));
  card.appendChild(talkDutyLine(h, publication, talk, 'Opening prayer', livestream.openingPrayerName, 'openingPrayer'));
  card.appendChild(talkDutyLine(h, publication, talk, 'Closing prayer', livestream.closingPrayerName, 'closingPrayer'));
  if (talk.weekendCancelled) card.appendChild(h.text('p', 'clm-ops-badge', 'Weekend meeting cancelled'));
  if (canSwap) {
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.textContent = 'Edit branch programme';
    editButton.addEventListener('click', function () {
      openLivestreamEditDialog(h, ctx, shell, talk, function () { reload(); });
    });
    const deleteButton = document.createElement('button');
    deleteButton.type = 'button';
    deleteButton.textContent = 'Delete branch programme';
    deleteButton.addEventListener('click', function () {
      openDeleteDialog(h, {
        title: 'Delete branch programme?',
        message: 'Permanently delete the branch programme “' + livestream.title + '” and its two prayers? This cannot be undone.',
        buttonLabel: 'Delete branch programme',
        send: function () {
          return ctx.request('POST', '/public-talks/' + encodeURIComponent(talk.id) + '/delete', { body: { expectedVersion: talk.rowVersion } });
        },
        deletedText: 'Branch programme deleted.',
        onDeleted: function () { reload(); },
      });
    });
    card.appendChild(editButton);
    card.appendChild(deleteButton);
  }
  return card;
}

function renderTalkCard(h, talk, canSwap, canHospitality, ctx, shell, reload, groupChoices, weekends, publication, conductorOptions) {
  if (talk.livestream) return renderLivestreamCard(h, talk, canSwap, ctx, shell, reload, publication);
  const card = document.createElement('div');
  card.className = 'clm-ops-card';
  const itsWeekend = (weekends || []).find(function (weekend) { return weekend.date === talk.date; });
  const visit = itsWeekend ? itsWeekend.visit : null;
  const shown = asVisitTalk(talk, weekends);
  // That the circuit overseer speaks, everybody sees from the event.
  const talkWaits = shown === talk && talk.draftRoles.indexOf('speaker') !== -1;
  const talkNotSent = shown === talk && publication.notSent(talk, 'speaker');
  const hasSpeaker = shown.speakerName.trim() !== '';
  card.appendChild(h.text('p', 'clm-ops-card-date', talk.date));
  if (talkNotSent && talkWaits) {
    // Its number and title wait with the speaker, so they are not sent either.
    card.appendChild(h.text('h3', 'clm-ops-card-title', publication.notPublishedYet));
  } else {
    // With no speaker yet, what waits is the talk that was chosen.
    card.appendChild(publication.mark(
      h.text('h3', 'clm-ops-card-title', talkTitleLine(shown)),
      talkWaits && !hasSpeaker && (talk.title.trim() !== '' || talk.talkNumber !== null)
    ));
  }
  if (!talkNotSent || hasSpeaker) {
    card.appendChild(publication.mark(h.text('p', 'clm-ops-card-sub', talkSpeakerLine(shown)), talkWaits && hasSpeaker));
  } else if (!talkWaits) {
    card.appendChild(h.text('p', 'clm-ops-card-sub', 'Speaker: ' + publication.notPublishedYet));
  }
  card.appendChild(talkDutyLine(h, publication, talk, 'Chairman', talk.chairmanName, 'chairman'));
  if (!talk.weekendCancelled) appendConductor(h, card, itsWeekend, publication, conductorOptions);
  card.appendChild(talkDutyLine(h, publication, talk, 'Watchtower reader', talk.watchtowerReaderName, 'watchtowerReader'));
  if (talk.weekendCancelled) {
    card.appendChild(h.text('p', 'clm-ops-badge', 'Weekend meeting cancelled'));
    card.appendChild(h.text('p', 'clm-ops-note', 'Move the talk to another date.'));
  } else if (talk.displacedByVisit) {
    card.appendChild(h.text('p', 'clm-ops-badge', 'Circuit Overseer visit: move this talk'));
    card.appendChild(h.text('p', 'clm-ops-note', moveTalkHint(talk, Boolean(visit && visit.talkId))));
  }
  const attention = talk.weekendCancelled || talk.displacedByVisit || talkNotSent ? null : talkAttention(shown);
  if (attention) {
    card.appendChild(h.text('p', 'clm-ops-badge', attention));
  }
  // Who offered shows to every device that manages talks; offering needs this device's publisher.
  renderHospitality(h, card, talk, ctx, shell, reload, canHospitality, publication);
  if (canSwap) {
    const editButton = document.createElement('button');
    editButton.type = 'button';
    editButton.textContent = 'Edit talk details';
    editButton.addEventListener('click', function () {
      openTalkEditDialog(h, ctx, shell, talk, function () {
        reload();
      }, groupChoices);
    });
    card.appendChild(editButton);
  }
  return card;
}

/**
 * The visiting speakers still to come and who offered to host each, for a
 * device that manages public talks (it alone is told who). Mirrors Android's
 * HospitalitySummaryCard; WordPress lists "Hosted by" in its talk table.
 *
 * @param {Array<object>} talks Normalized upcoming talks, soonest first, without cancelled ones.
 * @returns {{visiting:number, hosted:number, rows:Array<{date:string, speaker:string, host:(string|null), stays:boolean, groups:Array<{id:number, label:string}>}>}|null}
 *   Null when the device is not told who hosts, or no visiting speaker is coming.
 */
export function hospitalitySummary(talks) {
  const visiting = (Array.isArray(talks) ? talks : []).filter(function (talk) {
    return !talk.isLocal && talk.status !== 'cancelled' && talk.weekendCancelled !== true && talk.displacedByVisit !== true && talk.hospitality && talk.hospitality.hostShown;
  });
  if (visiting.length === 0) return null;
  const rows = visiting.map(function (talk) {
    const name = talk.speakerName.trim();
    return {
      date: talk.date,
      speaker: name === '' ? 'Visiting speaker to be announced' : name,
      host: talk.hospitality.arranged ? (talk.hospitality.hostName || 'Someone') : null,
      stays: talk.speakerStays === true,
      // The groups whose publishers may offer, when only some may.
      groups: Array.isArray(talk.hospitality.groups) ? talk.hospitality.groups : [],
      // A name that waits to be published.
      ...((talk.draftRoles || []).indexOf('speaker') !== -1 && name !== '' ? { speakerDraft: true } : {}),
      ...((talk.draftRoles || []).indexOf('host') !== -1 && talk.hospitality.arranged ? { hostDraft: true } : {}),
    };
  });
  return {
    visiting: rows.length,
    hosted: rows.filter(function (row) { return row.host !== null; }).length,
    rows: rows,
  };
}

/** "2 of 3 visiting speakers have a host." */
export function hospitalitySummaryLine(summary) {
  if (summary.visiting === 1) {
    return summary.hosted === 1 ? 'The visiting speaker has a host.' : 'The visiting speaker has no host yet.';
  }
  if (summary.hosted === summary.visiting) return 'All ' + summary.visiting + ' visiting speakers have a host.';
  if (summary.hosted === 1) return '1 of ' + summary.visiting + ' visiting speakers has a host.';
  return summary.hosted + ' of ' + summary.visiting + ' visiting speakers have a host.';
}

function renderHospitalitySummary(h, talks, publication) {
  const summary = hospitalitySummary(talks);
  if (!summary) return null;
  const card = document.createElement('div');
  card.className = 'clm-ops-card clm-ops-hospitality';
  card.appendChild(h.text('h3', 'clm-ops-card-title', 'Hospitality'));
  card.appendChild(h.text('p', 'clm-ops-card-sub', hospitalitySummaryLine(summary)));
  const list = document.createElement('ul');
  list.className = 'clm-ops-hospitality-list';
  summary.rows.forEach(function (row) {
    const item = document.createElement('li');
    item.appendChild(h.text('strong', '', row.date + ' · ' + row.speaker));
    publication.mark(item, row.speakerDraft === true);
    item.appendChild(document.createTextNode(' — '));
    item.appendChild(h.text('span', row.host ? '' : 'clm-ops-badge', row.host ? 'Host: ' + row.host : 'No offer yet'));
    publication.mark(item, row.hostDraft === true);
    const from = hospitalityFromLine(row.groups);
    if (from) item.appendChild(h.text('span', 'clm-ops-note', ' · ' + from));
    if (row.stays) item.appendChild(h.text('span', 'clm-ops-note', ' (stays for hospitality)'));
    list.appendChild(item);
  });
  card.appendChild(list);
  return card;
}

/**
 * Hospitality on one talk. Mirrors Android PublicTalkHospitalitySection:
 * visiting talks only, first offer wins, the host can withdraw. A device that
 * manages public talks also sees who hosts, or that no one has offered yet.
 * Offering needs assignments:self (canOffer); unlinked devices get a server
 * 403 (participant_required), surfaced exactly.
 */
function renderHospitality(h, card, talk, ctx, shell, reload, canOffer, publication) {
  if (talk.isLocal || talk.status === 'cancelled') return;
  if (!talk.hospitality) return;
  const hospitality = talk.hospitality;
  const groups = hospitality.groups || [];
  const notHeld = talk.weekendCancelled || talk.displacedByVisit;
  if (hospitality.mine && canOffer) {
    card.appendChild(h.text('p', 'clm-ops-note', notHeld
      ? 'You offered to provide hospitality.'
      : 'You offered to provide hospitality. Thank you!'));
    // A host outside the named groups (who offered before they were named) couldn't offer again.
    if (!hospitality.canOffer && groups.length && !notHeld) {
      card.appendChild(h.text('p', 'clm-ops-note', hospitalityGroupsLine(groups) + ' ' + NO_OFFER_AFTER_WITHDRAW_TEXT));
    }
    const withdraw = confirmButton('Withdraw my offer', 'Confirm withdraw', function () {
      sendHospitality(h, ctx, shell, talk, false, withdraw, reload);
    });
    card.appendChild(withdraw);
    return;
  }
  if (hospitality.arranged) {
    card.appendChild(publication.mark(h.text(
      'p',
      'clm-ops-note',
      hospitality.hostName ? 'Hospitality is arranged: ' + hospitality.hostName + '.' : 'Hospitality is arranged.'
    ), talk.draftRoles.indexOf('host') !== -1));
    return;
  }
  if (notHeld) return;
  if (hospitality.hostShown) {
    card.appendChild(h.text('p', 'clm-ops-badge', 'No hospitality offer yet.'));
  }
  if (hospitality.canOffer && canOffer && groups.length) {
    card.appendChild(h.text('p', 'clm-ops-note', 'Your group is looking after hospitality for this speaker.'));
  } else if (groups.length) {
    card.appendChild(h.text('p', 'clm-ops-note', hospitalityGroupsLine(groups)));
  }
  if (hospitality.canOffer && canOffer) {
    card.appendChild(h.text('p', 'clm-ops-note', 'Would you like to take the speaker for coffee or a meal?'));
    const offer = confirmButton('Provide hospitality', 'Confirm offer', function () {
      sendHospitality(h, ctx, shell, talk, true, offer, reload);
    });
    offer.classList.add('clm-ops-primary');
    card.appendChild(offer);
  }
}

function sendHospitality(h, ctx, shell, talk, offer, button, reload) {
  shell.clearError();
  // Fail closed: re-check the hospitality scope at fire time.
  if (!hasScope(ctx, SCOPE_ASSIGNMENTS_SELF)) {
    shell.showError(new Error('This device is no longer allowed to offer hospitality.'));
    return;
  }
  button.disabled = true;
  ctx.request('POST', '/public-talks/' + encodeURIComponent(talk.id) + '/hospitality', {
    body: { offer: offer },
  }).then(function () {
    h.showMessage(offer ? 'Hospitality offered. Thank you!' : 'Hospitality offer withdrawn.', 'success');
    reload();
  }).catch(function (err) {
    button.disabled = false;
    // Someone offered first, or the groups who may offer changed: show what is current,
    // then the reason (loading clears the error line), as the iPhone app does. When the
    // talks couldn't be loaded, their own error stays, and a newer load has the last word.
    if (err && (err.status === 409 || (err.status === 403 && err.code === 'clm_hospitality_group_only'))) {
      return Promise.resolve(reload()).then(function (shown) {
        if (shown !== false) shell.showError(err);
      }, function (reloadErr) {
        shell.showError(reloadErr);
      });
    }
    shell.showError(err);
    return undefined;
  });
}

/**
 * Shared talk detail form fields (number, title, song, visiting speaker,
 * congregation, media, hospitality, and optional hospitality groups) used by
 * both openTalkEditDialog and openTalkCreateDialog.
 */
function buildTalkDetailFields(h, options) {
  const opts = options || {};

  function buildTextField(labelText, value, numeric) {
    const wrap = document.createElement('label');
    wrap.className = 'clm-ops-field';
    wrap.appendChild(h.text('span', 'clm-ops-field-label', labelText));
    const input = document.createElement('input');
    input.type = 'text';
    if (numeric) {
      input.inputMode = 'numeric';
      input.addEventListener('input', function () {
        input.value = input.value.replace(/[^0-9]/g, '').slice(0, 4);
      });
    }
    if (value) input.value = value;
    wrap.appendChild(input);
    return { wrap: wrap, input: input };
  }

  const numberValue = opts.talkNumber === null || opts.talkNumber === undefined || !Number.isInteger(opts.talkNumber)
    ? ''
    : String(opts.talkNumber);
  const songValue = opts.songNumber === null || opts.songNumber === undefined || !Number.isInteger(opts.songNumber)
    ? ''
    : String(opts.songNumber);

  const numberField = buildTextField('Talk number (optional)', numberValue, true);
  const titleField = buildTextField('Title (optional)', opts.title || '', false);
  const songField = buildTextField('Song (optional)', songValue, true);
  const nameField = buildTextField(opts.speakerNameLabel || 'Visiting speaker', opts.speakerName || '', false);
  const congregationField = buildTextField('Congregation', opts.speakerCongregation || '', false);

  const media = labeledCheckbox(h, 'Brings media', opts.hasMedia === true, true);
  const stays = labeledCheckbox(h, 'Stays for hospitality', opts.speakerStays === true, true);
  const hospitalityGroups = opts.includeHospitalityGroups
    ? hospitalityGroupsField(h, opts.groupChoices, opts.hospitalityGroupIds || [])
    : null;

  function setVisitingVisible(show) {
    const display = show ? '' : 'none';
    nameField.wrap.style.display = display;
    congregationField.wrap.style.display = display;
    if (hospitalityGroups) hospitalityGroups.wrap.style.display = display;
  }

  function readDraft(isVisiting) {
    return {
      talkNumber: numberField.input.value,
      title: titleField.input.value,
      songNumber: songField.input.value,
      visiting: Boolean(isVisiting),
      speakerName: nameField.input.value,
      speakerCongregation: congregationField.input.value,
      hasMedia: media.input.checked,
      speakerStays: stays.input.checked,
    };
  }

  return {
    numberWrap: numberField.wrap,
    numberInput: numberField.input,
    titleWrap: titleField.wrap,
    titleInput: titleField.input,
    songWrap: songField.wrap,
    songInput: songField.input,
    nameWrap: nameField.wrap,
    nameInput: nameField.input,
    congregationWrap: congregationField.wrap,
    congregationInput: congregationField.input,
    media: media,
    stays: stays,
    hospitalityGroups: hospitalityGroups,
    setVisitingVisible: setVisitingVisible,
    readDraft: readDraft,
  };
}

/**
 * The other talks at this hall with the outline, newest first; null when WordPress did not send
 * them (a plugin older than 0.1.316). The talk being edited is not one of them.
 */
function otherOutlineUses(outline, talkId) {
  if (!outline || !Array.isArray(outline.uses)) return null;
  return outline.uses.filter(function (use) {
    return use && isoDayNumber(use.date) !== null && (!talkId || String(use.talkId) !== String(talkId));
  });
}

/** "Last given here 4 Oct 2026, planned here 7 Mar 2027": what WordPress says beside an outline. */
export function outlineHistoryText(outline, talkId) {
  const uses = otherOutlineUses(outline, talkId);
  if (uses === null) return '';
  const given = uses.find(function (use) { return use.given === true; });
  const planned = uses.filter(function (use) { return use.given !== true; }).pop();
  const known = [];
  if (given) known.push('last given here ' + shortDate(given.date));
  if (planned) known.push('planned here ' + shortDate(planned.date));
  const text = known.length ? known.join(', ') : 'no record of it here';
  return text.charAt(0).toUpperCase() + text.slice(1);
}

/** Names the talk nearest to the date, before or after it, when it is within the repeat gap; '' without one. */
export function outlineRepeatNote(outline, date, repeatWeeks, talkId) {
  const day = isoDayNumber(date);
  if (day === null) return '';
  const nearest = (otherOutlineUses(outline, talkId) || [])
    .map(function (use) { return { use: use, days: Math.abs(isoDayNumber(use.date) - day) }; })
    .filter(function (entry) { return entry.days < repeatWeeks * 7; })
    .sort(function (left, right) { return left.days - right.days; })[0];
  if (!nearest) return '';
  const use = nearest.use;
  const what = use.given === true
    ? 'was given here on ' + shortDate(use.date) + (use.speakerName ? ' by ' + use.speakerName : '')
    : 'is also planned here for ' + shortDate(use.date);
  return 'Outline ' + outline.number + ' ' + what + '. That is less than ' + repeatWeeks +
    ' weeks from this talk. You can still save it.';
}

/** Short inline warning badge label for an outline used within the repeat gap; '' when clear. */
export function outlineRepeatBadgeText(outline, date, repeatWeeks, talkId) {
  return outlineRepeatNote(outline, date, repeatWeeks, talkId) ? 'Within ' + repeatWeeks + ' weeks' : '';
}

/**
 * The outline catalogue in a talk dialog, as Android's "Choose from outline catalogue": a list to
 * choose the number and title from, each outline with when it was last given here, and under the
 * talk number the same for the number entered, with a note when that outline is used again too
 * soon. It is read each time a dialog opens, so a talk added a moment ago counts. The note never
 * stops a save, and without the catalogue the number and title are typed as before.
 *
 * @param {object} box The dialog's shell: nothing is chosen while it saves.
 * @param {object} fields What buildTalkDetailFields returned.
 * @param {{talkId: (string|null), date: function():string}} talk The talk edited, and the date chosen now.
 */
function buildTalkOutlineChooser(h, ctx, box, fields, talk) {
  const wrap = document.createElement('div');
  wrap.className = 'clm-talk-outline-chooser';
  const loading = h.text('p', 'clm-ops-message', 'Loading outline catalogue\u2026');
  loading.setAttribute('role', 'status');
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.textContent = 'Choose from outline catalogue';
  toggle.setAttribute('aria-expanded', 'false');
  toggle.hidden = true;
  box.lockWhileSaving(toggle);
  const panel = document.createElement('div');
  panel.id = 'clm-talk-outline-panel';
  panel.hidden = true;
  toggle.setAttribute('aria-controls', panel.id);
  const searchInput = document.createElement('input');
  searchInput.type = 'search';
  const listBox = document.createElement('div');
  listBox.className = 'clm-talk-outline-list';
  const noMatch = h.text('p', 'clm-ops-message', 'No outlines match.');
  noMatch.hidden = true;
  panel.appendChild(makeOpsField(h, 'Search by number or title', searchInput));
  panel.appendChild(listBox);
  panel.appendChild(noMatch);
  wrap.appendChild(loading);
  wrap.appendChild(toggle);
  wrap.appendChild(panel);

  const details = document.createElement('div');
  const history = h.text('p', 'clm-ops-message', '');
  history.id = 'clm-talk-outline-history';
  history.hidden = true;
  // Always there, so a screen reader says the note when it comes.
  const noteBox = document.createElement('div');
  noteBox.setAttribute('role', 'status');
  details.appendChild(history);
  details.appendChild(noteBox);

  let outlines = [];
  let repeatWeeks = 26;
  let rows = [];

  function syncRowBadges() {
    const chosenDate = talk.date();
    rows.forEach(function (entry) {
      const badgeText = outlineRepeatBadgeText(entry.outline, chosenDate, repeatWeeks, talk.talkId);
      entry.repeatBadge.textContent = badgeText;
      entry.repeatBadge.hidden = badgeText === '';
      entry.meta.hidden = !entry.hasHistory && badgeText === '';
    });
  }

  function refresh() {
    const number = Number(fields.numberInput.value);
    const outline = outlines.find(function (entry) { return entry.number === number; });
    const text = outline ? outlineHistoryText(outline, talk.talkId) : '';
    history.textContent = text;
    history.hidden = text === '';
    if (text) fields.numberInput.setAttribute('aria-describedby', history.id);
    else fields.numberInput.removeAttribute('aria-describedby');
    const note = outline ? outlineRepeatNote(outline, talk.date(), repeatWeeks, talk.talkId) : '';
    if (noteBox.textContent !== note) {
      noteBox.replaceChildren();
      if (note) noteBox.appendChild(h.text('p', 'clm-app-notice clm-app-notice--warning clm-outline-repeat-note', note));
    }
    rows.forEach(function (entry) {
      entry.row.setAttribute('aria-pressed', String(entry.outline === outline));
    });
    syncRowBadges();
  }

  function setOpen(open) {
    panel.hidden = !open;
    toggle.setAttribute('aria-expanded', String(open));
  }

  function filterRows() {
    const query = searchInput.value.trim().toLowerCase();
    let shown = 0;
    rows.forEach(function (entry) {
      entry.row.hidden = query !== '' && entry.text.indexOf(query) === -1;
      if (!entry.row.hidden) shown += 1;
    });
    noMatch.hidden = shown > 0;
  }

  function choose(outline) {
    fields.numberInput.value = String(outline.number);
    fields.titleInput.value = String(outline.title);
    setOpen(false);
    // As when it is typed: the number's own lines follow, and a tap outside the dialog no longer drops it.
    fields.numberInput.dispatchEvent(new fields.numberInput.ownerDocument.defaultView.Event('input', { bubbles: true }));
    toggle.focus();
  }

  toggle.addEventListener('click', function () {
    const open = panel.hidden;
    setOpen(open);
    if (open) {
      syncRowBadges();
      searchInput.value = '';
      filterRows();
      searchInput.focus();
    }
  });
  searchInput.addEventListener('input', filterRows);
  // Escape in the list closes the list, not the dialog with what was typed in it.
  panel.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    event.stopPropagation();
    setOpen(false);
    toggle.focus();
  });
  fields.numberInput.addEventListener('input', refresh);

  ctx.request('GET', '/public-talk-programme', {}).then(function (raw) {
    outlines = raw && Array.isArray(raw.outlines) ? raw.outlines : [];
    if (raw && Number.isInteger(raw.repeatWeeks) && raw.repeatWeeks > 0) repeatWeeks = raw.repeatWeeks;
    rows = outlines.filter(function (outline) { return outline.active !== false; }).map(function (outline) {
      const row = document.createElement('button');
      row.type = 'button';
      row.className = 'clm-talk-outline-choice';
      const label = programmeOutlineLabel(outline);
      row.appendChild(h.text('span', '', label));
      const text = outlineHistoryText(outline, talk.talkId);
      const meta = document.createElement('span');
      meta.className = 'clm-talk-outline-meta';
      if (text) meta.appendChild(h.text('small', '', text));
      const repeatBadge = h.text('span', 'clm-badge clm-badge--review clm-talk-outline-repeat-badge', '');
      repeatBadge.hidden = true;
      meta.appendChild(repeatBadge);
      meta.hidden = !text;
      row.appendChild(meta);
      row.addEventListener('click', function () { choose(outline); });
      row.disabled = box.isSaving();
      box.lockWhileSaving(row);
      listBox.appendChild(row);
      return {
        row: row,
        outline: outline,
        text: label.toLowerCase(),
        meta: meta,
        hasHistory: Boolean(text),
        repeatBadge: repeatBadge,
      };
    });
    loading.hidden = true;
    toggle.hidden = rows.length === 0;
    refresh();
  }).catch(function () {
    loading.textContent = 'The outline catalogue could not be loaded. You can still enter the talk number and title.';
  });

  return { wrap: wrap, details: details, refresh: refresh };
}

/**
 * Shared modal save/cancel button wiring, saving lock, and overlay mount
 * lifecycle for talk detail dialogs.
 */
function attachModalSaveActions(box, options) {
  const opts = options || {};
  let closeModal = null;
  function close() {
    if (closeModal) closeModal();
  }

  const saveButton = confirmButton(
    opts.saveLabel,
    opts.confirmLabel,
    function () {
      opts.onConfirm();
    },
    opts.spoken
  );
  saveButton.classList.add('clm-ops-primary');
  const cancelButton = document.createElement('button');
  cancelButton.type = 'button';
  cancelButton.textContent = 'Cancel';
  cancelButton.addEventListener('click', close);
  box.lockWhileSaving(saveButton);
  box.lockWhileSaving(cancelButton);
  box.dialog.appendChild(saveButton);
  box.dialog.appendChild(cancelButton);

  return {
    saveButton: saveButton,
    cancelButton: cancelButton,
    close: close,
    mount: function (focusTarget) {
      closeModal = mountOverlayModal(box.overlay, focusTarget, function () { return !box.isSaving(); });
    },
  };
}

function fillPeopleSelect(select, candidates, optional) {
  select.innerHTML = '';
  if (optional) {
    const none = document.createElement('option');
    none.value = '';
    none.textContent = 'Not chosen yet';
    select.appendChild(none);
  }
  candidates.forEach(function (candidate) {
    const option = document.createElement('option');
    option.value = candidate.id;
    option.textContent = candidateOptionText(candidate);
    // As the chairman or the reader WordPress refuses him; as the speaker he may do both.
    option.disabled = candidate.conductsWatchtower === true;
    select.appendChild(option);
  });
  if (candidates.length === 0 && !optional) {
    const empty = document.createElement('option');
    empty.value = '';
    empty.textContent = 'Nobody free on this date';
    select.appendChild(empty);
  }
}

/** "4 Oct 2026"; "" for anything that is no date. */
function shortIsoDate(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return '';
  const parts = value.split('-').map(Number);
  return parts[2] + ' ' + 'JanFebMarAprMayJunJulAugSepOctNovDec'.slice(parts[1] * 3 - 3, parts[1] * 3) + ' ' + parts[0];
}

/** A brother's name in a list for a weekend duty, with his last one, one the week after, and what he does that day. */
function candidateOptionText(candidate) {
  return [candidate.displayName, candidate.recentDuties.join(' \u00b7 ')]
    .concat(candidate.conductsWatchtower || candidate.alsoConductsWatchtower ? 'conducts the Watchtower study that day' : '')
    .filter(Boolean).join(' \u2014 ');
}

/** What "Last weekend duty" counts, under the lists that say it; hidden for a plugin that sends no dates. */
function weekendDutyHelp(h) {
  const note = h.text('p', 'clm-ops-note', '\u201cLast weekend duty\u201d is the last one in the six months before this meeting: the talk, chairman, reader, a prayer or hosting. Midweek parts, talks in other congregations and conducting the Watchtower study do not count. No date: none in that time.');
  note.hidden = true;
  return {
    note: note,
    show: function (candidates) { note.hidden = !candidates.some(function (candidate) { return candidate.hasRecentDuties; }); },
  };
}

function candidateNote(candidate) {
  const notes = [];
  if (candidate.onSupportRoster) notes.push('On the support roster this Sunday');
  if (candidate.workedPreviousWeek) notes.push('Had an assignment last week');
  return notes.join('. ');
}

function paintPeopleNote(peopleNote, candidates) {
  peopleNote.innerHTML = '';
  const notes = [];
  (candidates || []).forEach(function (candidate) {
    const note = candidateNote(candidate);
    if (note) notes.push(candidate.displayName + ' — ' + note);
  });
  if (notes.length === 0) {
    peopleNote.hidden = true;
    return;
  }
  peopleNote.hidden = false;
  peopleNote.appendChild(document.createTextNode(notes.join('; ')));
}

/** Who may pray at a livestream on the date of a GET /public-talks/speakers answer; null from a plugin before 0.1.337, which has no livestreams. */
function livestreamPrayers(raw) {
  return raw && Array.isArray(raw.prayers) ? normalizeCandidates(raw.prayers) : null;
}

/**
 * What the weekend has, asked first in both talk dialogs: a public talk (talkPart) or a livestream
 * from the branch office (livestreamPart), of which only the chosen one is there. The question is
 * hidden until offer(), once WordPress has said who may pray.
 */
function buildProgrammeChoice(h, talkPart, livestreamPart, onChange) {
  const select = document.createElement('select');
  [['talk', 'Public talk'], ['livestream', 'Branch programme (livestream or recording)']].forEach(function (entry) {
    const option = document.createElement('option');
    option.value = entry[0];
    option.textContent = entry[1];
    select.appendChild(option);
  });
  const wrap = makeOpsField(h, 'Programme', select);
  wrap.hidden = true;
  const isLivestream = function () { return select.value === 'livestream'; };
  const show = function () {
    talkPart.hidden = isLivestream();
    livestreamPart.hidden = !isLivestream();
  };
  show();
  select.addEventListener('change', function () {
    show();
    onChange(isLivestream());
  });
  return {
    wrap: wrap,
    isLivestream: isLivestream,
    offer: function () { wrap.hidden = false; },
  };
}

/** Fields that are shown or hidden together; the dialog lays them out as its own. */
function dialogPart(nodes) {
  const part = document.createElement('div');
  part.className = 'clm-ops-dialog-part';
  nodes.forEach(function (node) { part.appendChild(node); });
  return part;
}

/**
 * The fields of a livestream from the branch office: its title and the two brothers who pray, who
 * may both stay open. The two it has already (livestream) stay in the lists whatever WordPress
 * offers: it leaves out whoever has a part that day, and that is what they have.
 */
function buildLivestreamFields(h, livestream) {
  const titleInput = document.createElement('input');
  titleInput.type = 'text';
  titleInput.value = livestream ? livestream.title : '';
  const titleHint = h.text('p', 'clm-ops-note', 'Left empty, it is called like the special event of that day.');
  titleHint.id = 'clm-livestream-title-hint';
  titleInput.setAttribute('aria-describedby', titleHint.id);
  const openingSelect = document.createElement('select');
  const closingSelect = document.createElement('select');
  const dutyHelp = weekendDutyHelp(h);
  const peopleNote = h.text('p', 'clm-ops-message', '');
  const current = livestream
    ? [
      { id: livestream.openingPrayerParticipantId, displayName: livestream.openingPrayerName || 'Unnamed brother', recentDuties: [] },
      { id: livestream.closingPrayerParticipantId, displayName: livestream.closingPrayerName || 'Unnamed brother', recentDuties: [] },
    ].filter(function (brother) { return brother.id !== null; })
    : [];

  function setPrayers(prayers) {
    const offered = current.filter(function (brother) {
      return !prayers.some(function (candidate) { return candidate.id === brother.id; });
    }).concat(prayers);
    [openingSelect, closingSelect].forEach(function (select) {
      const chosen = select.value;
      fillPeopleSelect(select, offered, true);
      // Who was chosen for another date may not be free on this one.
      if (offered.some(function (candidate) { return candidate.id === chosen; })) select.value = chosen;
    });
    dutyHelp.show(prayers);
    paintPeopleNote(peopleNote, prayers);
  }

  setPrayers([]);
  if (livestream) {
    openingSelect.value = livestream.openingPrayerParticipantId || '';
    closingSelect.value = livestream.closingPrayerParticipantId || '';
  }
  return {
    part: dialogPart([
      makeOpsField(h, 'Title', titleInput),
      titleHint,
      dutyHelp.note,
      makeOpsField(h, 'Opening prayer', openingSelect),
      makeOpsField(h, 'Closing prayer', closingSelect),
      peopleNote,
    ]),
    titleInput: titleInput,
    setPrayers: setPrayers,
    read: function () {
      return {
        kind: 'livestream',
        title: titleInput.value.trim(),
        openingPrayerParticipantId: openingSelect.value || null,
        closingPrayerParticipantId: closingSelect.value || null,
      };
    },
  };
}

/** Saves a livestream from one of the talk dialogs: added (POST with the date), or in place of what is there (PUT with its version). */
function saveLivestream(h, ctx, box, fields, options) {
  const body = Object.assign(fields.read(), options.with);
  if (codePoints(body.title) > MAX_TALK_TITLE) {
    box.showError('The title can be up to ' + MAX_TALK_TITLE + ' characters.');
    return;
  }
  if (body.openingPrayerParticipantId !== null && body.openingPrayerParticipantId === body.closingPrayerParticipantId) {
    box.showError('Choose two different brothers for the opening and the closing prayer.');
    return;
  }
  if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
    box.showError('This device is no longer allowed to change public talks.');
    return;
  }
  box.setSaving(true);
  ctx.request(options.method, options.path, { body: body }).then(function () {
    options.close();
    h.showMessage(options.savedText, 'success');
    options.onSaved();
  }).catch(function (err) {
    box.setSaving(false);
    box.showError(errorText(err));
  });
}

/** The save of a livestream that replaces what a talk's row has now: its talk, or its livestream before. */
function saveLivestreamOf(h, ctx, box, fields, talk, close, onSaved) {
  saveLivestream(h, ctx, box, fields, {
    method: 'PUT',
    path: '/public-talks/' + encodeURIComponent(talk.id) + '/details',
    with: { expectedVersion: talk.rowVersion },
    savedText: 'Branch programme saved.',
    close: close,
    onSaved: onSaved,
  });
}

/**
 * Edit dialog of a livestream: its title and its two prayers. A phone makes no talk of it: WordPress
 * would not know who speaks, so it is deleted and the talk is added.
 */
function openLivestreamEditDialog(h, ctx, shell, talk, onSaved) {
  if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
    shell.showError(new Error('This device may not change public talks.'));
    return;
  }
  const box = openOpsModalShell(h, 'Edit branch programme');
  const fields = buildLivestreamFields(h, talk.livestream);
  box.dialog.appendChild(h.text('p', 'clm-ops-card-date', talk.date));
  box.dialog.appendChild(fields.part);
  box.dialog.appendChild(h.text('p', 'clm-ops-note', 'To plan a public talk instead, delete this branch programme and add the talk.'));
  box.dialog.appendChild(box.errBox);
  const actions = attachModalSaveActions(box, {
    saveLabel: 'Save changes',
    confirmLabel: 'Confirm',
    spoken: { back: 'Don’t save' },
    onConfirm: function () {
      box.showError('');
      saveLivestreamOf(h, ctx, box, fields, talk, actions.close, onSaved);
    },
  });
  if (hasScope(ctx, SCOPE_PUBLIC_TALKS_CANDIDATES)) {
    // The two who pray now are free that day too, but not in this answer: buildLivestreamFields keeps them.
    ctx.request('GET', '/public-talks/speakers', { query: { date: talk.date } }).then(function (raw) {
      fields.setPrayers(livestreamPrayers(raw) || []);
    }).catch(function (err) {
      box.showError(errorText(err));
    });
  } else {
    box.showError('This device may not load eligible speakers for this date.');
  }
  actions.mount(fields.titleInput);
}

/**
 * Edit dialog for PUT /public-talks/{id}/details. Mirrors Android
 * PublicTalkEditDialog: number/title/song (any may stay unknown), a visiting
 * speaker entered by hand, media + hospitality toggles. A local speaker is
 * changed from the schedule, not here: the details endpoint only accepts a
 * visiting speaker (or null to leave the speaker alone). A livestream from the
 * branch office can take the talk's place.
 */
function openTalkEditDialog(h, ctx, shell, talk, onSaved, groupChoices) {
  if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
    shell.showError(new Error('This device may not change public talks.'));
    return;
  }
  const box = openOpsModalShell(h, 'Edit public talk');
  const dialog = box.dialog;
  dialog.appendChild(h.text('p', 'clm-ops-card-date', talk.date));

  const fields = buildTalkDetailFields(h, {
    talkNumber: talk.talkNumber,
    title: talk.title,
    songNumber: talk.songNumber,
    speakerNameLabel: 'Visiting speaker',
    speakerName: talk.isLocal ? '' : talk.speakerName,
    speakerCongregation: talk.speakerCongregation || '',
    hasMedia: talk.hasMedia,
    speakerStays: talk.speakerStays,
    includeHospitalityGroups: talk.hospitalityGroupIds !== null,
    groupChoices: groupChoices,
    hospitalityGroupIds: talk.hospitalityGroupIds,
  });
  const outlineChooser = buildTalkOutlineChooser(h, ctx, box, fields, { talkId: talk.id, date: function () { return talk.date; } });
  const talkPart = dialogPart([
    outlineChooser.wrap,
    fields.numberWrap,
    outlineChooser.details,
    fields.titleWrap,
    fields.songWrap,
  ]);

  const originalVisiting = !talk.isLocal;
  const visitingState = { value: originalVisiting };
  const originalMedia = talk.hasMedia;
  const originalStays = talk.speakerStays;

  // Which groups may offer hospitality, for a visiting speaker, and the ticks it opened with.
  const openingGroupIds = fields.hospitalityGroups ? fields.hospitalityGroups.ids() : null;

  if (talk.isLocal) {
    talkPart.appendChild(h.text(
      'p',
      'clm-ops-card-sub',
      'Speaker: ' + (talk.speakerName.trim() === '' ? 'not assigned' : talk.speakerName.trim()) +
        ' (change a local speaker in the schedule)'
    ));
    const visiting = labeledCheckbox(h, 'Use a visiting speaker instead', false, true);
    // A new speaker starts without media/hospitality; changing back restores
    // what the loaded speaker had.
    visiting.input.addEventListener('change', function () {
      visitingState.value = visiting.input.checked;
      if (visitingState.value) {
        fields.media.input.checked = false;
        fields.stays.input.checked = false;
      } else {
        fields.media.input.checked = originalMedia;
        fields.stays.input.checked = originalStays;
      }
      fields.setVisitingVisible(visitingState.value);
    });
    talkPart.appendChild(visiting.wrap);
  }
  talkPart.appendChild(fields.nameWrap);
  talkPart.appendChild(fields.congregationWrap);
  talkPart.appendChild(fields.media.wrap);
  talkPart.appendChild(fields.stays.wrap);
  if (fields.hospitalityGroups) talkPart.appendChild(fields.hospitalityGroups.wrap);
  fields.setVisitingVisible(visitingState.value);

  // Its title starts empty: the talk's is not the livestream's.
  const livestream = buildLivestreamFields(h, null);
  // There before its text, so that a screen reader says what the choice removes.
  const removesBox = document.createElement('div');
  removesBox.setAttribute('role', 'status');
  removesBox.hidden = true;
  const programme = buildProgrammeChoice(h, talkPart, livestream.part, function (chosen) {
    box.showError('');
    actions.saveButton._disarm();
    removesBox.replaceChildren();
    if (chosen) {
      removesBox.appendChild(h.text(
        'p',
        'clm-app-notice clm-app-notice--warning',
        'Saving removes the speaker, chairman, Watchtower reader and hospitality of this talk. Tell a visiting speaker yourself.'
      ));
    }
  });
  dialog.appendChild(programme.wrap);
  dialog.appendChild(talkPart);
  dialog.appendChild(livestream.part);
  dialog.appendChild(removesBox);
  dialog.appendChild(box.errBox);

  const actions = attachModalSaveActions(box, {
    saveLabel: 'Save changes',
    confirmLabel: 'Confirm',
    spoken: { back: 'Don’t save' },
    onConfirm: function () {
      submit();
    },
  });

  if (hasScope(ctx, SCOPE_PUBLIC_TALKS_CANDIDATES)) {
    // With its id, whoever has a part in this talk is listed too: that part goes.
    ctx.request('GET', '/public-talks/speakers', { query: { date: talk.date, talkId: talk.id } }).then(function (raw) {
      const prayers = livestreamPrayers(raw);
      if (prayers === null) return;
      livestream.setPrayers(prayers);
      removesBox.hidden = false;
      programme.offer();
    }).catch(function () {
      // The talk can be edited without the choice.
    });
  }

  function submit() {
    box.showError('');
    if (programme.isLivestream()) {
      saveLivestreamOf(h, ctx, box, livestream, talk, actions.close, onSaved);
      return;
    }
    const validation = validateTalkDetails(fields.readDraft(visitingState.value));
    if (validation.error) {
      box.showError(validation.error);
      return;
    }
    if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
      box.showError('This device is no longer allowed to change public talks.');
      return;
    }
    box.setSaving(true);
    const body = {
      talkNumber: validation.talkNumber,
      title: validation.title,
      songNumber: validation.songNumber,
      speaker: validation.speaker,
      hasMedia: validation.hasMedia,
      speakerStays: validation.speakerStays,
      expectedVersion: talk.rowVersion,
    };
    // Without choices the groups stay as they are (and an older plugin refuses the key).
    // Unchanged, they stay too, as Android leaves them: a group retired since the talks
    // loaded is then not refused, and one re-activated since is not dropped.
    if (fields.hospitalityGroups) {
      const groupIds = visitingState.value ? fields.hospitalityGroups.ids() : [];
      if (!sameIds(groupIds, openingGroupIds)) body.hospitalityGroupIds = groupIds;
    }
    // WordPress releases the host with the speaker, also when only his name or congregation is
    // corrected, so the same host is sent again, as Android and WordPress do.
    const hostKept = originalVisiting && Boolean(talk.hospitalityHostId) && visitingSpeakerChanged(talk, validation.speaker);
    if (hostKept) body.hospitalityHostId = talk.hospitalityHostId;
    ctx.request('PUT', '/public-talks/' + encodeURIComponent(talk.id) + '/details', {
      body: body,
    }).then(function () {
      actions.close();
      // The dialog does not show the host, so say who stays: he may not suit another speaker.
      const host = hostKept && !talk.weekendCancelled && !talk.displacedByVisit && talk.hospitality && talk.hospitality.hostName;
      h.showMessage('Public talk saved.' + (host ? ' ' + host + ' still hosts the speaker.' : ''), 'success');
      onSaved();
    }).catch(function (err) {
      box.setSaving(false);
      box.showError(errorText(err));
    });
  }

  actions.mount(talk.isLocal ? fields.titleInput : fields.nameInput);
}

/** Whether an edit names the visiting speaker or his congregation differently. */
function visitingSpeakerChanged(talk, speaker) {
  return Boolean(speaker) && (
    speaker.name !== talk.speakerName.trim() || speaker.congregation !== (talk.speakerCongregation || '').trim()
  );
}

function optionalTalkNumber(value, label) {
  const text = String(value).trim();
  if (text === '') return { value: null, error: null };
  if (!/^[0-9]{1,3}$/.test(text)) {
    return { value: null, error: label + ' must be a number from 1 to 999, or left blank.' };
  }
  const number = Number(text);
  if (!Number.isInteger(number) || number < 1 || number > MAX_TALK_NUMBER) {
    return { value: null, error: label + ' must be a number from 1 to 999, or left blank.' };
  }
  return { value: number, error: null };
}

/** Shared draft validation for editing and adding a talk (Android validated()). */
function validateTalkDetails(draft) {
  const talkNumber = optionalTalkNumber(draft.talkNumber, 'Talk number');
  if (talkNumber.error) return { error: talkNumber.error };
  const songNumber = optionalTalkNumber(draft.songNumber, 'Song');
  if (songNumber.error) return { error: songNumber.error };
  const title = String(draft.title).trim();
  if (codePoints(title) > MAX_TALK_TITLE) {
    return { error: 'The title can be up to ' + MAX_TALK_TITLE + ' characters.' };
  }
  let speaker = null;
  if (draft.visiting) {
    const name = String(draft.speakerName).trim();
    const congregation = String(draft.speakerCongregation).trim();
    if (name === '') {
      return { error: 'Enter the visiting speaker\u2019s name.' };
    }
    if (codePoints(name) > MAX_VISITING_SPEAKER) {
      return { error: 'The speaker\u2019s name can be up to ' + MAX_VISITING_SPEAKER + ' characters.' };
    }
    if (codePoints(congregation) > MAX_VISITING_SPEAKER) {
      return { error: 'The congregation can be up to ' + MAX_VISITING_SPEAKER + ' characters.' };
    }
    speaker = { name: name, congregation: congregation };
  }
  return {
    error: null,
    talkNumber: talkNumber.value,
    title: title,
    songNumber: songNumber.value,
    speaker: speaker,
    hasMedia: draft.hasMedia === true,
    speakerStays: draft.speakerStays === true,
  };
}

/**
 * Add dialog for POST /public-talks. Mirrors Android PublicTalkCreateDialog:
 * a free date, number/title/song if known, a local brother free that date
 * (via GET /public-talks/speakers?date=) or a visiting speaker entered by
 * hand, plus chairman/reader when known. The keys are exactly
 * PUBLIC_TALK_CREATE_KEYS. Under the date it asks whether the weekend has a
 * livestream from the branch office instead. prefill, {date, speakerName, title, onTaken}, starts
 * it with that visiting speaker's talk; when the date has a talk by now, the
 * dialog closes and onTaken(error) shows the talks as they are.
 */
function openTalkCreateDialog(h, ctx, shell, onSaved, groupChoices, prefill) {
  if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
    shell.showError(new Error('This device may not add public talks.'));
    return;
  }
  const box = openOpsModalShell(h, 'Add public talk');
  const dialog = box.dialog;

  const today = isoDay(new Date());
  const dateWrap = document.createElement('label');
  dateWrap.className = 'clm-ops-field';
  dateWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Date'));
  const dateInput = document.createElement('input');
  dateInput.type = 'date';
  dateInput.min = today;
  dateInput.value = prefill ? prefill.date : today;
  dateWrap.appendChild(dateInput);
  dialog.appendChild(dateWrap);

  const fields = buildTalkDetailFields(h, {
    speakerNameLabel: 'Visiting speaker name',
    speakerName: prefill ? prefill.speakerName : '',
    title: prefill ? prefill.title : '',
    includeHospitalityGroups: true,
    groupChoices: groupChoices,
    hospitalityGroupIds: [],
  });
  const outlineChooser = buildTalkOutlineChooser(h, ctx, box, fields, { talkId: null, date: function () { return dateInput.value; } });
  const visiting = labeledCheckbox(h, 'Visiting speaker', Boolean(prefill), true);

  const speakerWrap = document.createElement('label');
  speakerWrap.className = 'clm-ops-field';
  speakerWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Local speaker'));
  const speakerSelect = document.createElement('select');
  speakerWrap.appendChild(speakerSelect);

  const chairmanWrap = document.createElement('label');
  chairmanWrap.className = 'clm-ops-field';
  chairmanWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Chairman (optional)'));
  const chairmanSelect = document.createElement('select');
  chairmanWrap.appendChild(chairmanSelect);

  const readerWrap = document.createElement('label');
  readerWrap.className = 'clm-ops-field';
  readerWrap.appendChild(h.text('span', 'clm-ops-field-label', 'Watchtower reader (optional)'));
  const readerSelect = document.createElement('select');
  readerWrap.appendChild(readerSelect);

  const dutyHelp = weekendDutyHelp(h);
  const peopleNote = h.text('p', 'clm-ops-message', '');
  peopleNote.hidden = true;

  function paintSpeakerMode() {
    const isVisiting = visiting.input.checked;
    fields.setVisitingVisible(isVisiting);
    speakerWrap.style.display = isVisiting ? 'none' : '';
  }
  visiting.input.addEventListener('change', paintSpeakerMode);

  const talkPart = dialogPart([
    outlineChooser.wrap,
    fields.numberWrap,
    outlineChooser.details,
    fields.titleWrap,
    fields.songWrap,
    h.text('h4', 'clm-ops-dialog-sub', 'Speaker'),
    visiting.wrap,
    fields.nameWrap,
    fields.congregationWrap,
    dutyHelp.note,
    speakerWrap,
    peopleNote,
    chairmanWrap,
    readerWrap,
    fields.media.wrap,
    fields.stays.wrap,
  ]);
  if (fields.hospitalityGroups) talkPart.appendChild(fields.hospitalityGroups.wrap);

  const livestream = buildLivestreamFields(h, null);
  const programme = buildProgrammeChoice(h, talkPart, livestream.part, function (chosen) {
    box.showError('');
    actions.saveButton._setLabels(chosen ? 'Add branch programme' : 'Add talk', 'Confirm add');
  });
  dialog.appendChild(programme.wrap);
  dialog.appendChild(talkPart);
  dialog.appendChild(livestream.part);
  dialog.appendChild(box.errBox);

  const peopleCache = {};
  let toChairman = Boolean(prefill);

  function loadPeople(date, retry) {
    if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_CANDIDATES)) {
      box.showError('This device may not load eligible speakers for this date.');
      return;
    }
    if (!retry && peopleCache[date]) {
      applyPeople(peopleCache[date]);
      return;
    }
    speakerSelect.disabled = true;
    chairmanSelect.disabled = true;
    readerSelect.disabled = true;
    ctx.request('GET', '/public-talks/speakers', { query: { date: date } }).then(function (raw) {
      const people = {
        speakers: normalizeCandidates(raw && raw.candidates),
        chairmen: normalizeCandidates(raw && raw.chairmen),
        readers: normalizeCandidates(raw && raw.readers),
        prayers: livestreamPrayers(raw),
      };
      peopleCache[date] = people;
      if (dateInput.value === date) applyPeople(people);
    }).catch(function (err) {
      if (dateInput.value !== date) return;
      speakerSelect.disabled = false;
      chairmanSelect.disabled = false;
      readerSelect.disabled = false;
      box.showError(errorText(err));
    });
  }

  function applyPeople(people) {
    speakerSelect.disabled = false;
    chairmanSelect.disabled = false;
    readerSelect.disabled = false;
    fillPeopleSelect(speakerSelect, people.speakers, false);
    fillPeopleSelect(chairmanSelect, people.chairmen, true);
    fillPeopleSelect(readerSelect, people.readers, true);
    dutyHelp.show(people.speakers.concat(people.chairmen, people.readers));
    paintPeopleNote(peopleNote, people.speakers);
    if (people.prayers) {
      livestream.setPrayers(people.prayers);
      programme.offer();
    }
    // Opened to choose the chairman and the reader, who are far down: the rest is filled in.
    if (toChairman && (document.activeElement === dateInput || !dialog.contains(document.activeElement))) chairmanSelect.focus();
    toChairman = false;
  }

  const actions = attachModalSaveActions(box, {
    saveLabel: 'Add talk',
    confirmLabel: 'Confirm add',
    onConfirm: function () {
      submit();
    },
  });

  function submit() {
    box.showError('');
    const date = dateInput.value;
    if (!/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      box.showError(programme.isLivestream() ? 'Choose the branch programme\u2019s date.' : 'Choose the talk\u2019s date.', dateInput);
      return;
    }
    if (date < today) {
      box.showError('Choose today or a later date.', dateInput);
      return;
    }
    if (programme.isLivestream()) {
      saveLivestream(h, ctx, box, livestream, {
        method: 'POST',
        path: '/public-talks',
        with: { date: date },
        savedText: 'Branch programme added.',
        close: actions.close,
        onSaved: onSaved,
      });
      return;
    }
    const validation = validateTalkDetails(fields.readDraft(visiting.input.checked));
    if (validation.error) {
      box.showError(validation.error);
      return;
    }
    const speakerId = visiting.input.checked ? null : (speakerSelect.value || null);
    const chairmanId = chairmanSelect.value || null;
    const readerId = readerSelect.value || null;
    if (!visiting.input.checked && !speakerId) {
      box.showError('Choose the local speaker, or turn on Visiting speaker.', speakerSelect, [visiting.input]);
      return;
    }
    const people = [speakerId, chairmanId, readerId].filter(function (id) { return !!id; });
    const distinct = {};
    for (let i = 0; i < people.length; i += 1) {
      if (distinct[people[i]]) {
        box.showError('The speaker, chairman and reader must be different people.');
        return;
      }
      distinct[people[i]] = true;
    }
    if (!hasScope(ctx, SCOPE_PUBLIC_TALKS_SWAP)) {
      box.showError('This device is no longer allowed to add public talks.');
      return;
    }
    box.setSaving(true);
    const body = {
      date: date,
      talkNumber: validation.talkNumber,
      title: validation.title,
      songNumber: validation.songNumber,
      speakerParticipantId: speakerId,
      speaker: validation.speaker,
      hasMedia: validation.hasMedia,
      speakerStays: validation.speakerStays,
      chairmanParticipantId: chairmanId,
      watchtowerReaderParticipantId: readerId,
    };
    // Only a visiting speaker's talk names groups; an older plugin has no choices and refuses the key.
    if (fields.hospitalityGroups && validation.speaker !== null) body.hospitalityGroupIds = fields.hospitalityGroups.ids();
    ctx.request('POST', '/public-talks', {
      body: body,
    }).then(function () {
      actions.close();
      h.showMessage('Public talk added.', 'success');
      onSaved();
    }).catch(function (err) {
      box.setSaving(false);
      if (prefill && prefill.onTaken && err && err.code === 'clm_talk_date_taken') {
        actions.close();
        prefill.onTaken(err);
        return;
      }
      box.showError(errorText(err));
    });
  }

  dateInput.addEventListener('input', function () {
    outlineChooser.refresh();
  });
  dateInput.addEventListener('change', function () {
    outlineChooser.refresh();
    if (/^\d{4}-\d{2}-\d{2}$/.test(dateInput.value)) {
      loadPeople(dateInput.value, false);
    }
  });

  paintSpeakerMode();
  loadPeople(dateInput.value, false);
  actions.mount(dateInput);
}

function normalizeCandidates(raw) {
  const out = [];
  if (!Array.isArray(raw)) return out;
  raw.forEach(function (row) {
    if (!row || row.id === undefined || row.id === null) return;
    const lastDate = shortIsoDate(row.lastAssignedDate);
    const lastInRole = shortIsoDate(row.lastAssignedForRole);
    out.push({
      id: String(row.id),
      displayName: row.displayName !== undefined && row.displayName !== null
        ? String(row.displayName) : 'Unnamed brother',
      workedPreviousWeek: row.workedPreviousWeek === true,
      onSupportRoster: row.onSupportRoster === true,
      conductsWatchtower: row.conductsWatchtower === true,
      alsoConductsWatchtower: row.alsoConductsWatchtower === true,
      // In WordPress's words; an older plugin sends none of it.
      hasRecentDuties: typeof row.weekendDutyNextWeek === 'boolean',
      recentDuties: typeof row.weekendDutyNextWeek !== 'boolean' ? [] : [
        lastDate ? 'Last weekend duty: ' + lastDate : '',
        lastInRole && lastInRole !== lastDate ? 'Last in this role: ' + lastInRole : '',
        row.weekendDutyNextWeek ? 'Has a weekend duty the next weekend' : '',
      ].filter(Boolean),
    });
  });
  return out;
}

/* ------------------------------------------------------------------ */
/* 8. A person's own pioneer hours and auxiliary pioneer application   */
/* ------------------------------------------------------------------ */

/*
 * Both sections are a connected person's own (scope assignments:self, since plugin
 * 0.1.240) and are drawn the same way by the publisher shell (Report view) and the
 * administrator shell (My report's buttons), which pass ctx.request, ctx.helpers and
 * ctx.isCurrent (false once the page moved on: a late answer then draws nothing).
 * Contracts: contracts/fixtures/mobile-pioneer-hours-v1.json and
 * mobile-auxiliary-pioneer-v1.json. Nothing here is saved on the device.
 * - Pioneer hours: GET /pioneer-hours[?serviceYear], PUT and DELETE /pioneer-hours/{date}
 *   with exactly {minutes, creditMinutes, creditKind, note}. A current regular pioneer has
 *   it; anyone else gets eligible false (or 403 pioneer_hours_forbidden on a write), and
 *   the shell is told through ctx.onNotEligible so it takes the entry point away. Since plugin
 *   0.1.269 an approved auxiliary pioneer has it too, for the approved months: the shell says
 *   so with ctx.pioneerHoursAuxiliary (GET me's pioneerHoursAuxiliary), and only then is
 *   GET /pioneer-hours asked with auxiliary=1 (without it WordPress answers eligible false,
 *   as it always did). That answer carries mode "auxiliary", no year goal and no credit;
 *   each month says approved, and a month that is no longer approved but still holds the
 *   person's hours says readOnly: it is shown, its days can be removed, and nothing in it
 *   can be added or changed. PUT /pioneer-hours/goal/{YYYY-MM} with exactly {goalHours}
 *   chooses an approved month's goal. A special pioneer or field missionary has it as well
 *   (ctx.pioneerHoursTotals, asked with totals=1): mode "totals", with no goal of any kind and
 *   no limit on credit time, so only the hours and credit are added up. A mode this page does not know counts as not available. The year is
 *   shown three ways (Calendar, Table, Credit), all drawn from the one answer; "today" and the
 *   days that can be tapped come from WordPress's today, never from this device's clock.
 * - Auxiliary pioneer: GET and POST /auxiliary-pioneer with exactly {year, month,
 *   continuous, declared: true}, and POST /auxiliary-pioneer/{id}/withdraw. WordPress
 *   decides who may apply and for which months.
 * Saving one's own entry takes one tap, like the person's own report; Delete and
 * Withdraw take two.
 */

const PIONEER_HOURS_SHAPE_ERROR = 'WordPress sent the pioneer hours in an unexpected form.';
// The words are Android's (PioneerHoursDialog.kt, AuxiliaryPioneer.kt, PioneerState.kt).
const PIONEER_HOURS_DESCRIPTION =
  'Enter your hours for each day. Only you can see them. Your monthly report is still sent in My report.';
const PIONEER_HOURS_NOT_ELIGIBLE = 'Pioneer hours are for regular and special pioneers, field missionaries and approved auxiliary pioneers.';
const PIONEER_HOURS_FUTURE_DATE = 'You cannot enter hours for a day that has not come yet.';
const PIONEER_HOURS_OUT_OF_RANGE = 'Choose a day in the service year shown.';
const PIONEER_HOURS_EMPTY = 'Enter the hours or the credit hours for this day.';
// What both apps show for the two auxiliary cases WordPress also words
// (contracts/fixtures/mobile-pioneer-hours-v1.json auxiliaryWording).
export const PIONEER_HOURS_AUXILIARY_WORDING = {
  emptyDay: 'Enter the hours for this day.',
  readOnlyMonth: 'You are no longer approved to auxiliary pioneer in this month. You can still read these hours and delete them.',
};
const PIONEER_HOURS_MONTH_NOT_APPROVED = 'You can only enter hours for months you are approved to auxiliary pioneer.';
// A newer plugin answered in a way this page does not know: said plainly, never as an error.
const PIONEER_HOURS_UNKNOWN_MODE =
  'Pioneer hours cannot be shown in this version of the app. Close the app and open it again to update it.';
// Refusals that mean the page offers something WordPress no longer allows (the person's
// approval or pioneer status changed since it was read): the section is read again.
const PIONEER_HOURS_RELOAD_CODES = [
  'pioneer_hours_month_not_approved',
  'pioneer_hours_credit_not_allowed',
  'pioneer_hours_goal_not_changeable',
];
// One day's most minutes, and the note's most characters (Pioneer_Hours::MAX_MINUTES, NOTE_MAX_LENGTH).
export const PIONEER_HOURS_MAX_MINUTES = 1440;
export const PIONEER_HOURS_NOTE_MAX = 190;
// The approved assignments credit hours can be for, in the order they are offered
// (Pioneer_Hours::CREDIT_KINDS). GET /pioneer-hours sends the list too; this copy is used
// when it does not.
export const PIONEER_CREDIT_KINDS = ['ldc', 'bethel', 'assembly', 'school', 'hlc', 'other'];
// What both apps show (contracts/fixtures/mobile-pioneer-hours-v1.json wording).
export const PIONEER_HOURS_WORDING = {
  views: { calendar: 'Calendar', table: 'Table', credit: 'Credit' },
  assignment: 'Assignment',
  chooseAssignment: 'Choose the assignment for the credit hours.',
  creditHours: 'Credit hours',
  creditEmpty: 'No credit hours yet. Add them with a day\u2019s hours.',
  creditThisMonth: 'Credit this month: {used} of 55 hours.',
  creditLimit: 'Credit hours cannot be more than 55 hours in a month.',
  creditKinds: {
    ldc: 'LDC (construction or maintenance)',
    bethel: 'Bethel service',
    assembly: 'Assembly or convention work',
    school: 'Theocratic school',
    hlc: 'Hospital Liaison Committee',
    other: 'Other approved assignment',
  },
  unknownCreditKind: 'Other approved assignment',
  monthTotals: 'Hours {hours} \u00b7 Credit {credit}',
  dayLabel: '{day}, {hours}',
  dayLabelCredit: '{day}, {hours}, credit {credit}',
  dayLabelCreditOnly: '{day}, credit {credit}',
  dayLabelEmpty: '{day}, no hours',
};
// The hours the two credit sentences above are written with (Pioneer_Hours::MONTH_CREDIT_LIMIT_HOURS).
// The page checks with monthCreditLimitHours of GET /pioneer-hours, never with this number.
const PIONEER_CREDIT_LIMIT_WORDED_HOURS = 55;
// A kind as WordPress writes it: a short lowercase token.
const PIONEER_KIND_PATTERN = /^[a-z_]{1,16}$/;
const PIONEER_KIND_LABEL_MAX = 80;
const PIONEER_KINDS_MOST = 32;
// What a kind the list does not offer counts as, in the form and in the Credit view.
const PIONEER_OTHER_KIND = 'other';
// The calendar's columns, Monday first (as the schedule's weeks run), by Date#getUTCDay().
const PIONEER_WEEK_DAYS = [1, 2, 3, 4, 5, 6, 0];

const AUXILIARY_SHAPE_ERROR = 'WordPress sent the application form in an unexpected form.';
// The form's words (contracts/fixtures/mobile-auxiliary-pioneer-v1.json wording), as Android shows them.
export const AUXILIARY_PIONEER_WORDING = {
  title: 'Application for auxiliary pioneer service',
  continuous: 'I wish to serve continuously as an auxiliary pioneer until further notice',
  declaration: 'I am of good moral standing and habits. I have made plans that will enable me to meet the hour requirement.',
  send: 'Send',
  withdraw: 'Withdraw',
  statuses: {
    open: 'Waiting for approval',
    approved: 'Approved',
    declined: 'Not approved',
    withdrawn: 'Withdrawn',
  },
};
const AUXILIARY_STATUSES = ['open', 'approved', 'declined', 'withdrawn'];
const AUXILIARY_REASONS = {
  not_active: 'Only current publishers can apply to auxiliary pioneer.',
  not_baptized: 'Only baptized publishers can apply to auxiliary pioneer.',
  already_pioneer: 'You are already a pioneer, so you do not need to apply.',
  already_continuous: 'You are already a continuous auxiliary pioneer, so you do not need to apply.',
};
const AUXILIARY_DECLARATION_REQUIRED = 'Tick the box to confirm the declaration.';
const UTC_TIME_PATTERN = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/;
const OWN_ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;

/** WordPress's own words for a refusal, without the status and code the staff sections add. */
function plainErrorText(err, fallback) {
  return err && err.message ? String(err.message) : fallback;
}

/** True unless the shell says the page has moved on from this section. */
function sectionIsCurrent(ctx) {
  return !ctx || typeof ctx.isCurrent !== 'function' || ctx.isCurrent() === true;
}

/** Whole minutes as the apps show them: "12 h 30 min", "12 h", "45 min", and "0 h" for none. */
export function formatMinutes(total) {
  const minutes = typeof total === 'number' && Number.isFinite(total) && total > 0 ? Math.round(total) : 0;
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  if (rest === 0) return hours + ' h';
  if (hours === 0) return rest + ' min';
  return hours + ' h ' + rest + ' min';
}

/** How far a total is toward a goal in hours: "21 h 30 min of 600 hours". Hours and credit both count. */
export function pioneerProgressText(minutes, goalHours) {
  return formatMinutes(minutes) + ' of ' + goalHours + ' hours';
}

/** What is left of a goal in hours: "578 h 30 min to go", or "Goal reached". */
export function pioneerRemainingText(minutes, goalHours) {
  const left = goalHours * 60 - (typeof minutes === 'number' && minutes > 0 ? minutes : 0);
  return left > 0 ? formatMinutes(left) + ' to go' : 'Goal reached';
}

/** The service year that ends in serviceYear: "September 2026 to August 2027". */
export function pioneerServiceYearLabel(serviceYear) {
  return 'September ' + (serviceYear - 1) + ' to August ' + serviceYear;
}

/** One of the two credit sentences, with the hours WordPress sent in place of the 55 it is written with. */
function pioneerCreditSentence(sentence, limitHours) {
  return sentence.replace(PIONEER_CREDIT_LIMIT_WORDED_HOURS + ' hours', limitHours + ' hours');
}

/**
 * The line under a day form's credit boxes, and whether the day may be saved
 * (contracts/fixtures/mobile-pioneer-hours-v1.json creditLimitExamples). The credit time of
 * one calendar month can be at most limitHours: otherDaysMinutes is the credit of the
 * month's other days, storedMinutes what the day itself holds now (0 for a new day) and
 * creditMinutes what is typed. More than the limit is refused, unless the day asks for no
 * more credit than it already has (a month that is over can always be brought down).
 * Answers {after, allowed, hint}: the month's credit as it would be after saving, and the
 * sentence to show. Null when WordPress sent no limit (an older plugin): it decides then.
 */
export function pioneerCreditLimitCheck(otherDaysMinutes, storedMinutes, creditMinutes, limitHours) {
  if (!isWhole(limitHours, 1, 744) || !isWhole(otherDaysMinutes, 0, 31 * PIONEER_HOURS_MAX_MINUTES)
    || !isWhole(storedMinutes, 0, PIONEER_HOURS_MAX_MINUTES) || !isWhole(creditMinutes, 0, PIONEER_HOURS_MAX_MINUTES)) {
    return null;
  }
  const after = otherDaysMinutes + creditMinutes;
  const allowed = after <= limitHours * 60 || creditMinutes <= storedMinutes;
  return {
    after: after,
    allowed: allowed,
    hint: allowed
      ? pioneerCreditSentence(PIONEER_HOURS_WORDING.creditThisMonth, limitHours).replace('{used}', formatMinutes(after))
      : pioneerCreditSentence(PIONEER_HOURS_WORDING.creditLimit, limitHours),
  };
}

/**
 * pioneerCreditLimitCheck for one day of the year held: the other days of the day's own
 * calendar month and what the day holds are taken from data.months. Null when there is no
 * limit to check with, or the day is not a day of the year held.
 */
export function pioneerDayCreditLimit(data, date, creditMinutes) {
  if (!data || data.monthCreditLimitHours === null || data.monthCreditLimitHours === undefined) return null;
  if (isoDayNumber(date) === null) return null;
  for (let index = 0; index < data.months.length; index += 1) {
    const month = data.months[index];
    if (date.indexOf(month.year + '-' + (month.month < 10 ? '0' : '') + month.month + '-') !== 0) continue;
    let others = 0;
    let stored = 0;
    month.entries.forEach(function (entry) {
      if (entry.date === date) stored = entry.creditMinutes;
      else others += entry.creditMinutes;
    });
    return pioneerCreditLimitCheck(others, stored, creditMinutes, data.monthCreditLimitHours);
  }
  return null;
}

/** The time in a calendar day's small cell: "2 h 30", "2 h", "45 min", and '' for none. */
export function formatMinutesShort(total) {
  const minutes = typeof total === 'number' && Number.isFinite(total) && total > 0 ? Math.round(total) : 0;
  if (minutes === 0) return '';
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;
  if (hours === 0) return rest + ' min';
  return rest === 0 ? hours + ' h' : hours + ' h ' + rest;
}

/** The line under the calendar: "Hours 23 h 30 min · Credit 8 h", or "Hours 23 h 30 min" when credit is off. */
export function pioneerMonthTotalsText(month, allowCredit) {
  if (allowCredit === false) {
    return 'Hours ' + formatMinutes(month.minutes);
  }
  return PIONEER_HOURS_WORDING.monthTotals
    .replace('{hours}', formatMinutes(month.minutes))
    .replace('{credit}', formatMinutes(month.creditMinutes));
}

/**
 * What a calendar day says to VoiceOver: "Tuesday 8 December, 2 h 30 min, credit 1 h", or
 * "…, no hours" for a day without an entry (entry null).
 */
export function pioneerDayLabel(date, entry) {
  const when = new Date(isoDayNumber(date) * DAY_MS);
  const day = DAY_NAMES[when.getUTCDay()] + ' ' + when.getUTCDate() + ' ' + MONTH_NAMES[when.getUTCMonth()];
  const minutes = entry ? entry.minutes : 0;
  const credit = entry ? entry.creditMinutes : 0;
  const words = PIONEER_HOURS_WORDING;
  let pattern = words.dayLabelEmpty;
  if (minutes > 0 && credit > 0) pattern = words.dayLabelCredit;
  else if (minutes > 0) pattern = words.dayLabel;
  else if (credit > 0) pattern = words.dayLabelCreditOnly;
  return pattern.replace('{day}', day).replace('{hours}', formatMinutes(minutes)).replace('{credit}', formatMinutes(credit));
}

/**
 * One month as the calendar's rows: weeks of seven, Monday first, each place the day's
 * YYYY-MM-DD or null before the 1st and after the last day.
 */
export function pioneerCalendarWeeks(year, month) {
  const length = new Date(Date.UTC(year, month, 0)).getUTCDate();
  const lead = PIONEER_WEEK_DAYS.indexOf(new Date(Date.UTC(year, month - 1, 1)).getUTCDay());
  const weeks = [];
  let week = [];
  for (let blank = 0; blank < lead; blank += 1) week.push(null);
  for (let day = 1; day <= length; day += 1) {
    week.push(year + '-' + pad2(month) + '-' + pad2(day));
    if (week.length === 7) {
      weeks.push(week);
      week = [];
    }
  }
  if (week.length > 0) {
    while (week.length < 7) week.push(null);
    weeks.push(week);
  }
  return weeks;
}

/**
 * Whether the year held is an auxiliary pioneer's: only the approved months, each with its own
 * goal. A special pioneer's or field missionary's (mode "totals") has no year goal either, but
 * is a whole year like a regular pioneer's.
 */
function isAuxiliaryYear(data) {
  return data.mode !== 'totals' && data.yearGoalHours === null;
}

/**
 * Whether a month of the year held is shown at all. A regular pioneer's always is; in
 * auxiliary mode only an approved month and a read-only one (no longer approved, but it
 * still holds the person's own hours).
 */
export function pioneerMonthShown(data, month) {
  if (!data || !isAuxiliaryYear(data)) return true;
  return month.approved !== false || month.readOnly === true;
}

/**
 * Which of the twelve months the calendar opens on: the one WordPress's today is in, or
 * August (the last) for a service year that is over. In auxiliary mode it is one of the
 * months shown: today's, else the latest that has begun, else the first to come.
 */
export function pioneerCalendarStart(data) {
  const todayYear = Number(data.today.slice(0, 4));
  const todayMonth = Number(data.today.slice(5, 7));
  const todayCode = todayYear * 100 + todayMonth;
  if (isAuxiliaryYear(data)) {
    let latestStarted = -1;
    let firstUpcoming = -1;
    for (let i = 0; i < data.months.length; i += 1) {
      const candidate = data.months[i];
      if (!pioneerMonthShown(data, candidate)) continue;
      if (candidate.year === todayYear && candidate.month === todayMonth) return i;
      const code = candidate.year * 100 + candidate.month;
      if (code <= todayCode) latestStarted = i;
      else if (firstUpcoming === -1) firstUpcoming = i;
    }
    if (latestStarted !== -1) return latestStarted;
    if (firstUpcoming !== -1) return firstUpcoming;
  }
  for (let index = 0; index < data.months.length; index += 1) {
    if (data.months[index].year === todayYear && data.months[index].month === todayMonth) return index;
  }
  const first = data.months[0];
  const before = todayYear < first.year || (todayYear === first.year && todayMonth < first.month);
  return before ? 0 : data.months.length - 1;
}

/** The app's own list of assignments, in the order they are offered. */
function ownCreditKinds() {
  return PIONEER_CREDIT_KINDS.map(function (kind) {
    return { kind: kind, label: PIONEER_HOURS_WORDING.creditKinds[kind] };
  });
}

/**
 * GET /pioneer-hours' creditKinds: the assignments in WordPress's order with its labels.
 * One that cannot be read is left out; the app's own list stands in when none is left (an
 * answer without the key).
 */
function parsePioneerCreditKinds(raw) {
  const kinds = [];
  const seen = {};
  (Array.isArray(raw) ? raw.slice(0, PIONEER_KINDS_MOST) : []).forEach(function (item) {
    if (!isRecord(item) || typeof item.kind !== 'string' || !PIONEER_KIND_PATTERN.test(item.kind)) return;
    if (typeof item.label !== 'string' || item.label.trim() === '' || Array.from(item.label).length > PIONEER_KIND_LABEL_MAX) return;
    if (Object.prototype.hasOwnProperty.call(seen, item.kind)) return;
    seen[item.kind] = true;
    kinds.push({ kind: item.kind, label: item.label });
  });
  return kinds.length > 0 ? kinds : ownCreditKinds();
}

/**
 * A day's kind as the list (kinds) offers it: the kind itself when it is offered, "other" for
 * any other kind (a newer plugin's), and null for none.
 */
export function pioneerKnownCreditKind(kind, kinds) {
  if (typeof kind !== 'string') return null;
  const offered = (Array.isArray(kinds) ? kinds : []).some(function (item) { return item.kind === kind; });
  return offered ? kind : PIONEER_OTHER_KIND;
}

/**
 * An assignment's name, in the words of the list (kinds, WordPress's or the app's own). One
 * the list does not offer, or none, reads "Other approved assignment".
 */
export function pioneerCreditKindLabel(kind, kinds) {
  const known = pioneerKnownCreditKind(kind, kinds);
  const list = Array.isArray(kinds) ? kinds : [];
  for (let index = 0; index < list.length; index += 1) {
    if (list[index].kind === known) return list[index].label;
  }
  return PIONEER_HOURS_WORDING.unknownCreditKind;
}

/**
 * The Credit view of the service year held: the credit total, each assignment that has
 * time with its total (in the order the assignments are offered), and the days with credit,
 * newest first. WordPress sends no totals by assignment; they are added up from the days.
 * A kind the list does not offer, or a day without one, counts under "other".
 */
export function pioneerCreditSummary(data) {
  const entries = [];
  const minutesByKind = {};
  let total = 0;
  data.months.forEach(function (month) {
    month.entries.forEach(function (entry) {
      if (entry.creditMinutes <= 0) return;
      const kind = pioneerKnownCreditKind(entry.creditKind, data.creditKinds) || PIONEER_OTHER_KIND;
      entries.push({ entry: entry, label: pioneerCreditKindLabel(kind, data.creditKinds) });
      minutesByKind[kind] = (Object.prototype.hasOwnProperty.call(minutesByKind, kind) ? minutesByKind[kind] : 0)
        + entry.creditMinutes;
      total += entry.creditMinutes;
    });
  });
  entries.sort(function (a, b) {
    return isoDayNumber(b.entry.date) - isoDayNumber(a.entry.date);
  });
  const order = data.creditKinds.map(function (item) { return item.kind; });
  if (order.indexOf(PIONEER_OTHER_KIND) === -1) order.push(PIONEER_OTHER_KIND);
  const kinds = [];
  order.forEach(function (kind) {
    if (!Object.prototype.hasOwnProperty.call(minutesByKind, kind)) return;
    kinds.push({ kind: kind, label: pioneerCreditKindLabel(kind, data.creditKinds), minutes: minutesByKind[kind] });
  });
  return { totalMinutes: total, kinds: kinds, entries: entries };
}

/**
 * The assignment the day form starts on once there is credit time: the one saved last on
 * this page (lastSaved), else that of the latest day with credit in the year held; only
 * one the list offers. Null when there is neither: the pioneer then chooses.
 */
export function pioneerDefaultCreditKind(data, lastSaved) {
  function offered(kind) {
    const known = pioneerKnownCreditKind(kind, data.creditKinds);
    return data.creditKinds.some(function (item) { return item.kind === known; }) ? known : null;
  }
  let chosen = offered(lastSaved);
  if (chosen !== null) return chosen;
  const days = pioneerCreditSummary(data).entries;
  for (let index = 0; index < days.length; index += 1) {
    chosen = offered(days[index].entry.creditKind);
    if (chosen !== null) return chosen;
  }
  return null;
}

function parsePioneerEntry(raw) {
  if (!isRecord(raw) || isoDayNumber(raw.date) === null) throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  if (!isWhole(raw.minutes, 0, PIONEER_HOURS_MAX_MINUTES) || !isWhole(raw.creditMinutes, 0, PIONEER_HOURS_MAX_MINUTES)) {
    throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  }
  if (typeof raw.note !== 'string' || Array.from(raw.note).length > PIONEER_HOURS_NOTE_MAX) {
    throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  }
  // The assignment is read so that the day always shows: kept as WordPress wrote it, known
  // here or not (a newer plugin's counts as "other"); none without credit time, none when
  // WordPress sent none (the form then asks for it), and "other" for what is no kind at all.
  let kind = null;
  if (raw.creditMinutes > 0 && raw.creditKind !== undefined && raw.creditKind !== null) {
    kind = typeof raw.creditKind === 'string' && PIONEER_KIND_PATTERN.test(raw.creditKind) ? raw.creditKind : PIONEER_OTHER_KIND;
  }
  return { date: raw.date, minutes: raw.minutes, creditMinutes: raw.creditMinutes, creditKind: kind, note: raw.note };
}

function parsePioneerMonth(raw) {
  const most = 31 * PIONEER_HOURS_MAX_MINUTES;
  if (!isRecord(raw) || !isWhole(raw.year, MIN_YEAR, MAX_YEAR) || !isWhole(raw.month, 1, 12)
    || !isWhole(raw.minutes, 0, most) || !isWhole(raw.creditMinutes, 0, most)
    || !Array.isArray(raw.entries) || raw.entries.length > 31) {
    throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  }
  const prefix = raw.year + '-' + pad2(raw.month) + '-';
  const entries = raw.entries.map(parsePioneerEntry);
  entries.forEach(function (entry) {
    if (entry.date.indexOf(prefix) !== 0) throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  });
  const month = { year: raw.year, month: raw.month, minutes: raw.minutes, creditMinutes: raw.creditMinutes, entries: entries };
  if (raw.approved !== undefined) {
    if (typeof raw.approved !== 'boolean') throw new Error(PIONEER_HOURS_SHAPE_ERROR);
    month.approved = raw.approved;
  }
  // Only ever true, and only on a month that is not approved (it is left out otherwise).
  if (raw.readOnly === true && raw.approved === false) month.readOnly = true;
  if (raw.goalHours !== undefined && raw.goalHours !== null) {
    if (!isWhole(raw.goalHours, 1, 744)) throw new Error(PIONEER_HOURS_SHAPE_ERROR);
    month.goalHours = raw.goalHours;
  }
  return month;
}

function pioneerTotal(value) {
  if (!isWhole(value, 0, 366 * PIONEER_HOURS_MAX_MINUTES)) throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  return value;
}

/**
 * GET /pioneer-hours. Answers {eligible: false} for someone who is not a pioneer or field
 * missionary now, nor an approved auxiliary pioneer (WordPress sends nothing else then), otherwise
 * the service year with its twelve months, September first. Throws when the answer is not the contract's.
 * A mode this page does not know (a newer plugin) is not an error: it answers
 * {eligible: false, unknownMode: true}, and Pioneer hours is then not available.
 */
export function parsePioneerHours(raw) {
  if (!isRecord(raw) || raw.contractVersion !== 1 || typeof raw.eligible !== 'boolean') {
    throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  }
  if (!raw.eligible) return { eligible: false };
  // The key is absent for a regular pioneer.
  const mode = raw.mode === undefined ? 'regular' : raw.mode;
  if (mode !== 'regular' && mode !== 'auxiliary' && mode !== 'totals') {
    return { eligible: false, unknownMode: true };
  }
  // An auxiliary pioneer has no year goal (null); a regular pioneer always has one. In
  // totals mode there is no goal at all.
  const yearGoalValid = mode !== 'regular'
    ? (raw.yearGoalHours === null || raw.yearGoalHours === undefined)
    : isWhole(raw.yearGoalHours, 1, 10000);
  if (!isWhole(raw.serviceYear, MIN_YEAR, MAX_YEAR) || !Array.isArray(raw.serviceYears)
    || raw.serviceYears.length < 1 || raw.serviceYears.length > 2
    || !raw.serviceYears.every(function (year) { return isWhole(year, MIN_YEAR, MAX_YEAR); })
    || raw.serviceYears.indexOf(raw.serviceYear) === -1
    || !yearGoalValid || (mode !== 'totals' && !isWhole(raw.monthGoalHours, 1, 744))
    || isoDayNumber(raw.today) === null
    || !Array.isArray(raw.months) || raw.months.length !== 12) {
    throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  }
  const months = raw.months.map(parsePioneerMonth);
  months.forEach(function (month, index) {
    // September of the year before, through August.
    const expectedMonth = ((index + 8) % 12) + 1;
    const expectedYear = expectedMonth >= 9 ? raw.serviceYear - 1 : raw.serviceYear;
    if (month.month !== expectedMonth || month.year !== expectedYear) throw new Error(PIONEER_HOURS_SHAPE_ERROR);
    // In auxiliary mode every month says whether it is approved.
    if (mode === 'auxiliary' && typeof month.approved !== 'boolean') throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  });
  const goalOptions = [];
  if (Array.isArray(raw.monthGoalOptions)) {
    raw.monthGoalOptions.forEach(function (option) {
      if (isWhole(option, 1, 744) && goalOptions.indexOf(option) === -1) goalOptions.push(option);
    });
  }
  return {
    eligible: true,
    mode: mode,
    allowCredit: mode === 'auxiliary' ? false : raw.allowCredit !== false,
    monthGoalOptions: mode === 'auxiliary' ? goalOptions : [],
    serviceYear: raw.serviceYear,
    serviceYears: raw.serviceYears.slice(),
    yearGoalHours: mode === 'regular' ? raw.yearGoalHours : null,
    monthGoalHours: mode === 'totals' ? null : raw.monthGoalHours,
    // The most credit time one calendar month can hold. Null from a plugin that does not
    // send it yet, or when it is not a number of hours (as Android reads it): the form then
    // checks nothing and shows no line, and WordPress decides.
    monthCreditLimitHours: isWhole(raw.monthCreditLimitHours, 1, 744) ? raw.monthCreditLimitHours : null,
    creditKinds: parsePioneerCreditKinds(raw.creditKinds),
    today: raw.today,
    months: months,
    totalMinutes: pioneerTotal(raw.totalMinutes),
    totalCreditMinutes: pioneerTotal(raw.totalCreditMinutes),
  };
}

/**
 * The answer to PUT or DELETE /pioneer-hours/{date}, or PUT /pioneer-hours/goal/{period}:
 * the changed month, its service year's totals and the congregation's date now.
 */
export function parsePioneerHoursChange(raw) {
  if (!isRecord(raw) || raw.contractVersion !== 1 || !isWhole(raw.serviceYear, MIN_YEAR, MAX_YEAR)
    || isoDayNumber(raw.today) === null) {
    throw new Error(PIONEER_HOURS_SHAPE_ERROR);
  }
  return {
    serviceYear: raw.serviceYear,
    today: raw.today,
    month: parsePioneerMonth(raw.month),
    totalMinutes: pioneerTotal(raw.totalMinutes),
    totalCreditMinutes: pioneerTotal(raw.totalCreditMinutes),
  };
}

/** A copy of the year with one month, the totals and today replaced by a write's answer. */
export function pioneerHoursWithChange(data, change) {
  return {
    eligible: true,
    mode: data.mode || 'regular',
    allowCredit: data.allowCredit !== false,
    monthGoalOptions: Array.isArray(data.monthGoalOptions) ? data.monthGoalOptions.slice() : [],
    serviceYear: data.serviceYear,
    serviceYears: data.serviceYears,
    yearGoalHours: data.yearGoalHours,
    monthGoalHours: data.monthGoalHours,
    monthCreditLimitHours: data.monthCreditLimitHours,
    creditKinds: data.creditKinds,
    today: change.today,
    months: data.months.map(function (month) {
      return month.year === change.month.year && month.month === change.month.month ? change.month : month;
    }),
    totalMinutes: change.totalMinutes,
    totalCreditMinutes: change.totalCreditMinutes,
  };
}

/**
 * The days hours can be entered for in the service year shown: from its 1 September to its
 * 31 August, and never after the congregation's today (last is before first when none has come).
 */
export function pioneerEntryRange(serviceYear, today) {
  const end = serviceYear + '-08-31';
  return { first: (serviceYear - 1) + '-09-01', last: isoDayNumber(today) < isoDayNumber(end) ? today : end };
}

/** Whether a day can be entered in the year held (in range, not future, and approved for auxiliary mode). */
export function pioneerDayAllowed(data, date) {
  if (!data || isoDayNumber(date) === null) return false;
  const range = pioneerEntryRange(data.serviceYear, data.today);
  const day = isoDayNumber(date);
  if (day < isoDayNumber(range.first) || day > isoDayNumber(range.last)) return false;
  if (!isAuxiliaryYear(data)) return true;
  const year = Number(date.slice(0, 4));
  const month = Number(date.slice(5, 7));
  for (let index = 0; index < data.months.length; index += 1) {
    if (data.months[index].year === year && data.months[index].month === month) {
      return data.months[index].approved !== false;
    }
  }
  return false;
}

/** A box of whole hours or minutes: '' counts as 0; null when it is not a whole number in range. */
function wholeBox(text, max) {
  const clean = String(text === undefined || text === null ? '' : text).trim();
  if (clean === '') return 0;
  if (!/^\d{1,4}$/.test(clean)) return null;
  const value = Number(clean);
  return value <= max ? value : null;
}

/**
 * What the Add or Edit hours form holds, checked by the server's rules and turned into the
 * day and the body PUT /pioneer-hours/{date} takes. draft is {date, hours, minutes,
 * creditHours, creditMinutes, creditKind, note} as typed and chosen, for a day of the
 * service year shown. Credit time needs its assignment; without credit time the body's
 * creditKind is null whatever was chosen. Answers {error} in Android's words, or {date, body}.
 */
export function buildPioneerHoursEntry(draft, today, serviceYear, data) {
  const date = String(draft && draft.date ? draft.date : '');
  const day = isoDayNumber(date);
  if (day === null) return { error: 'Choose the day.' };
  if (day > isoDayNumber(today)) return { error: PIONEER_HOURS_FUTURE_DATE };
  const range = pioneerEntryRange(serviceYear, today);
  if (day < isoDayNumber(range.first) || day > isoDayNumber(range.last)) return { error: PIONEER_HOURS_OUT_OF_RANGE };
  if (data && isAuxiliaryYear(data) && !pioneerDayAllowed(data, date)) {
    return { error: PIONEER_HOURS_MONTH_NOT_APPROVED };
  }
  const hours = wholeBox(draft.hours, 24);
  const minutes = wholeBox(draft.minutes, 59);
  const total = hours === null || minutes === null ? null : hours * 60 + minutes;
  if (total === null || total > PIONEER_HOURS_MAX_MINUTES) {
    return { error: 'Enter the time as hours from 0 to 24 and minutes from 0 to 59, at most 24 hours.' };
  }
  const allowCredit = !data || data.allowCredit !== false;
  const creditHours = wholeBox(draft.creditHours, 24);
  const creditMinutes = wholeBox(draft.creditMinutes, 59);
  let credit = creditHours === null || creditMinutes === null ? null : creditHours * 60 + creditMinutes;
  if (allowCredit && (credit === null || credit > PIONEER_HOURS_MAX_MINUTES)) {
    return { error: 'Enter the credit as hours from 0 to 24 and minutes from 0 to 59, at most 24 hours.' };
  }
  if (!allowCredit) {
    if (credit === null || credit > 0) {
      return { error: 'Auxiliary pioneers do not enter credit hours.' };
    }
    credit = 0;
  }
  // Without credit boxes the sentence does not ask for credit hours (WordPress words it the same way).
  if (total + credit === 0) return { error: allowCredit ? PIONEER_HOURS_EMPTY : PIONEER_HOURS_AUXILIARY_WORDING.emptyDay };
  let kind = null;
  if (credit > 0) {
    kind = typeof draft.creditKind === 'string' ? draft.creditKind : '';
    if (!PIONEER_KIND_PATTERN.test(kind)) return { error: PIONEER_HOURS_WORDING.chooseAssignment };
  }
  // One line, as WordPress keeps it.
  const note = String(draft.note === undefined || draft.note === null ? '' : draft.note).replace(/\s+/g, ' ').trim();
  if (Array.from(note).length > PIONEER_HOURS_NOTE_MAX) {
    return { error: 'The note can be at most ' + PIONEER_HOURS_NOTE_MAX + ' characters.' };
  }
  return { date: date, body: { minutes: total, creditMinutes: credit, creditKind: kind, note: note } };
}

/**
 * WordPress refused a day because its month's credit time would pass the limit, although the
 * form let it through: the month on the page is out of date (another device added credit time).
 */
function isPioneerCreditLimit(err) {
  return !!err && err.status === 409 && plainErrorCode(err) === 'pioneer_hours_credit_limit';
}

/** WordPress said this person is not one of those who keep Pioneer hours (any more). */
function isPioneerHoursForbidden(err) {
  return !!err && err.status === 403 && plainErrorCode(err) === 'pioneer_hours_forbidden';
}

/** WordPress refused what the page still offered: the month, credit hours or the goal choice. */
function isPioneerHoursReloadRefusal(err) {
  return !!err && PIONEER_HOURS_RELOAD_CODES.indexOf(plainErrorCode(err)) !== -1;
}

/**
 * The query of GET /pioneer-hours: the service year when it is not "this one" (null), and
 * auxiliary=1 only when the shell said GET me carried pioneerHoursAuxiliary, or totals=1 only
 * when it said the same of pioneerHoursTotals.
 */
export function pioneerHoursQuery(year, auxiliary, totals) {
  const query = {};
  if (year !== null && year !== undefined) query.serviceYear = String(year);
  if (auxiliary === true) query.auxiliary = '1';
  else if (totals === true) query.totals = '1';
  return query;
}

function pioneerEntryLine(entry) {
  const parts = [];
  if (entry.minutes > 0) parts.push(formatMinutes(entry.minutes));
  if (entry.creditMinutes > 0) parts.push('Credit ' + formatMinutes(entry.creditMinutes));
  return parts.join(' · ');
}

/**
 * What the Remove button of a saved day is called. It shows "Remove", then "Confirm remove"
 * once tapped: its name carries the day, and after the first tap that a second one removes.
 */
export function pioneerRemoveNames(date) {
  const day = longDate(date);
  return {
    name: 'Remove hours for ' + day,
    armedName: 'Confirm remove hours for ' + day + '. Tap again to remove.',
    armedStatus: 'Tap Confirm remove to remove the hours for ' + day + '.',
  };
}

/**
 * What a screen reader says for the Withdraw button of the application for monthName
 * ("December 2026"): its name before and after the first tap, and the line said aloud
 * (through status) once it waits for the second.
 */
export function auxiliaryWithdrawNames(monthName, status) {
  return {
    name: 'Withdraw the application for ' + monthName,
    armedName: 'Confirm withdraw the application for ' + monthName + '. Tap again to withdraw.',
    armedStatus: 'Tap Confirm withdraw to withdraw the application for ' + monthName + '.',
    status: status,
  };
}

/** A line only a screen reader says, for what a tap just changed. */
function pioneerStatusLine(h) {
  const line = h.text('p', 'clm-sr-only', '');
  line.setAttribute('role', 'status');
  return line;
}

/** The Remove button of a saved day (two taps), announced through [status]. */
function pioneerRemoveButton(date, status, onFire) {
  const spoken = pioneerRemoveNames(date);
  spoken.status = status;
  return confirmButton('Remove', 'Confirm remove', onFire, spoken);
}

async function renderPioneerHours(container, ctx, h) {
  const shell = sectionShell(h, 'Pioneer hours', PIONEER_HOURS_DESCRIPTION);
  container.appendChild(shell.wrap);
  // revision counts what was drawn from WordPress's answers, so a quiet re-read that an
  // answer overtook is dropped; dialogSync is the open Add or Change form's, or null.
  // mode is the view chosen (Calendar first), calendarKey the calendar's month and openKey
  // the table's open month; lastKind is the assignment saved last on this page, and
  // focusDay the day to go back to, in the view shown, after its hours were saved or removed.
  // goalBusy is true while a goal change is on its way (one at a time), focusGoal the month
  // whose goal buttons take the focus once it is drawn again, and focusTop asks for the top
  // heading after the section was read again because WordPress refused something.
  const view = {
    data: null, openKey: null, revision: 0, dialogSync: null,
    mode: 'calendar', calendarKey: null, lastKind: null, focusDay: null,
    goalBusy: false, focusGoal: null, focusTop: false,
  };
  // GET me said the person is an approved auxiliary pioneer: only then is auxiliary=1 sent.
  const auxiliary = !!ctx && ctx.pioneerHoursAuxiliary === true;
  // GET me said the person has totals and no goal: only then is totals=1 sent.
  const totalsOnly = !!ctx && ctx.pioneerHoursTotals === true;
  // Where the auxiliary summary (the month, its progress and its goal) is drawn, or null.
  let summaryHost = null;

  function monthKey(month) {
    return month.year + '-' + month.month;
  }

  /**
   * The page is in front again (the installed app was left on Pioneer hours, perhaps over
   * midnight): the year shown is read again without clearing it, so the days offered follow
   * the congregation's date now. Nothing is said when it cannot be read: what is shown stays,
   * and WordPress still checks every day that is saved.
   */
  let rereading = false;
  let rereadAgain = false;
  /** again: a read already on its way may be older than what is asked for, so one more follows it. */
  function reread(again) {
    if (!view.data) return;
    if (rereading) {
      if (again === true) rereadAgain = true;
      return;
    }
    rereading = true;
    const revision = view.revision;
    const shown = view.data;
    // "This service year" is asked for as on opening, so it moves on with 1 September.
    const year = shown.serviceYear === shown.serviceYears[0] ? null : shown.serviceYear;
    function followUp() {
      if (!rereadAgain) return false;
      rereadAgain = false;
      if (sectionIsCurrent(ctx)) reread();
      return true;
    }
    ctx.request('GET', '/pioneer-hours', { query: pioneerHoursQuery(year, auxiliary, totalsOnly) })
      .then(function (raw) {
        rereading = false;
        if (followUp()) return;
        if (!sectionIsCurrent(ctx) || revision !== view.revision || view.data !== shown) return;
        const data = parsePioneerHours(raw);
        if (!data.eligible) {
          notEligible(data.unknownMode === true);
          return;
        }
        if (JSON.stringify(data) === JSON.stringify(shown)) return;
        view.revision += 1;
        view.data = data;
        const known = data.months.some(function (month) { return monthKey(month) === view.openKey; });
        if (!known) view.openKey = null;
        syncCalendarMonth();
        paint();
        if (typeof view.dialogSync === 'function') view.dialogSync();
      })
      .catch(function (err) {
        rereading = false;
        if (followUp()) return;
        if (sectionIsCurrent(ctx) && revision === view.revision && isPioneerHoursForbidden(err)) notEligible();
      });
  }

  function onForeground(event) {
    // The section was left: its listeners go with it.
    if (!sectionIsCurrent(ctx) || !container.isConnected) {
      document.removeEventListener('visibilitychange', onForeground);
      window.removeEventListener('pageshow', onForeground);
      return;
    }
    if (event && event.type === 'visibilitychange' && document.visibilityState !== 'visible') return;
    reread();
  }
  document.addEventListener('visibilitychange', onForeground);
  window.addEventListener('pageshow', onForeground);

  /** The calendar keeps its month while the year held has it, and otherwise opens on today's (or August). */
  function syncCalendarMonth() {
    const data = view.data;
    const known = data.months.some(function (month) {
      return monthKey(month) === view.calendarKey && pioneerMonthShown(data, month);
    });
    if (!known) view.calendarKey = monthKey(data.months[pioneerCalendarStart(data)]);
  }

  /** unknownMode: a newer plugin answered in a way this page cannot show (said plainly, no error). */
  function notEligible(unknownMode) {
    view.data = null;
    view.revision += 1;
    view.focusGoal = null;
    view.focusTop = false;
    summaryHost = null;
    shell.clearError();
    shell.body.innerHTML = '';
    shell.body.appendChild(readOnlyPanel(
      h,
      'Not available',
      unknownMode === true ? PIONEER_HOURS_UNKNOWN_MODE : PIONEER_HOURS_NOT_ELIGIBLE
    ));
    if (typeof ctx.onNotEligible === 'function') ctx.onNotEligible();
  }

  /** stays: WordPress's words for a refusal that made the section read again; they stay above it. */
  function load(year, stays) {
    view.revision += 1;
    shell.clearError();
    if (stays) shell.showError(new Error(stays));
    summaryHost = null;
    shell.body.innerHTML = '';
    shell.body.appendChild(loadingRow(h, 'Loading your pioneer hours…'));
    return ctx.request('GET', '/pioneer-hours', { query: pioneerHoursQuery(year, auxiliary, totalsOnly) })
      .then(function (raw) {
        if (!sectionIsCurrent(ctx)) return;
        const data = parsePioneerHours(raw);
        if (!data.eligible) {
          notEligible(data.unknownMode === true);
          return;
        }
        view.revision += 1;
        view.data = data;
        // Opens on today's month when the year shown holds it (in auxiliary mode on the
        // month the calendar opens on, when today's is not one of the months shown).
        const todayKey = Number(data.today.slice(0, 4)) + '-' + Number(data.today.slice(5, 7));
        const shownKeys = data.months.filter(function (month) { return pioneerMonthShown(data, month); }).map(monthKey);
        if (shownKeys.indexOf(view.openKey) === -1) {
          view.openKey = shownKeys.indexOf(todayKey) !== -1 ? todayKey : null;
          if (view.openKey === null && isAuxiliaryYear(data) && shownKeys.length > 0) {
            view.openKey = monthKey(data.months[pioneerCalendarStart(data)]);
          }
        }
        syncCalendarMonth();
        paint();
      })
      .catch(function (err) {
        if (!sectionIsCurrent(ctx)) return;
        if (isPioneerHoursForbidden(err)) {
          notEligible();
          return;
        }
        // The year asked for is no longer one of the person's (an auxiliary pioneer's last
        // month in it went): this service year is read instead.
        if (year !== null && plainErrorCode(err) === 'pioneer_hours_year_out_of_range') {
          return load(null, stays);
        }
        view.focusTop = false;
        shell.body.innerHTML = '';
        shell.showError(new Error(plainErrorText(err, 'Pioneer hours could not be loaded.')));
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.textContent = 'Try again';
        retry.addEventListener('click', function () {
          load(year);
        });
        shell.body.appendChild(retry);
      });
  }

  /**
   * The section is read again from WordPress, on the year shown, because what the page
   * offered is no longer so. The top heading takes the focus once it is drawn.
   */
  function reload(stays) {
    const shown = view.data;
    const year = shown && shown.serviceYear !== shown.serviceYears[0] ? shown.serviceYear : null;
    view.focusDay = null;
    view.focusGoal = null;
    view.focusTop = true;
    return load(year, stays);
  }

  /**
   * A write's answer: the month shown is replaced, or the other year is read when the day is in it.
   * focusGoal is the month whose goal was changed: its buttons take the focus again.
   * stay is true when the person moved to another month or view while the write was on its
   * way: the answer is taken in, but the month shown and the focus stay where they are.
   */
  function applyChange(raw, saidWhenDone, date, focusGoal, stay) {
    if (!sectionIsCurrent(ctx)) return;
    let change;
    try {
      change = parsePioneerHoursChange(raw);
    } catch {
      // Saved, but the answer could not be read: the year is read again.
      h.showMessage(saidWhenDone, 'success');
      load(view.data ? view.data.serviceYear : null);
      return;
    }
    h.showMessage(saidWhenDone, 'success');
    if (view.data) {
      const auxiliaryShown = isAuxiliaryYear(view.data);
      const auxiliaryAnswer = typeof change.month.approved === 'boolean';
      // The answer is not for the kind of pioneer the page shows (the record changed), or it
      // is an auxiliary month that is no longer shown (the last hours of a read-only month
      // were removed, and its service year may have gone with it): everything is read again.
      if (auxiliaryShown !== auxiliaryAnswer || (auxiliaryShown && !pioneerMonthShown(view.data, change.month))) {
        reload();
        return;
      }
    }
    if (stay && view.data && change.serviceYear === view.data.serviceYear) {
      // Everything is drawn again with the new figures, on the month the person is looking at
      // now, and the control that had the focus (Next, a month's name) gets it back.
      const focused = focusedControl();
      view.focusDay = null;
      view.focusGoal = null;
      view.revision += 1;
      view.data = pioneerHoursWithChange(view.data, change);
      paint();
      refocusControl(focused);
      return;
    }
    view.openKey = monthKey(change.month);
    view.calendarKey = view.openKey;
    view.focusDay = date;
    view.focusGoal = focusGoal || null;
    if (!view.data || change.serviceYear !== view.data.serviceYear) {
      load(change.serviceYear);
      return;
    }
    view.revision += 1;
    view.data = pioneerHoursWithChange(view.data, change);
    paint();
  }

  /** The button or heading of the section that has the focus (its place and its words), or null. */
  function focusedControl() {
    const active = document.activeElement;
    if (!active || !shell.body.contains(active) || !/^(BUTTON|H3)$/.test(active.tagName)) return null;
    const all = Array.prototype.slice.call(shell.body.querySelectorAll(active.tagName));
    return { tag: active.tagName, index: all.indexOf(active), text: active.textContent };
  }

  /** After the section was drawn again: the same control takes the focus back, when it is still there. */
  function refocusControl(focused) {
    if (!focused) return;
    const same = shell.body.querySelectorAll(focused.tag)[focused.index];
    if (!same || same.textContent !== focused.text) return;
    if (focused.tag !== 'BUTTON') same.setAttribute('tabindex', '-1');
    same.focus();
  }

  function refused(err, showIn) {
    if (!sectionIsCurrent(ctx)) return;
    if (isPioneerHoursForbidden(err)) {
      notEligible();
      return;
    }
    if (isPioneerHoursReloadRefusal(err)) {
      // The month is not approved (any more), credit hours are not for this person, or the
      // goal cannot be chosen: the section is read again, so it stops offering that, and
      // WordPress's words stay above it.
      reload(plainErrorText(err, 'The hours could not be saved.'));
      return;
    }
    showIn(plainErrorText(err, 'The hours could not be saved.'));
  }

  /** A refusal after which a day's form has nothing left to save: it closes. */
  function closesForm(err) {
    return isPioneerHoursForbidden(err) || isPioneerHoursReloadRefusal(err);
  }

  function removeEntry(entry, button) {
    shell.clearError();
    button.disabled = true;
    ctx.request('DELETE', '/pioneer-hours/' + entry.date, {})
      .then(function (raw) {
        applyChange(raw, 'Hours removed for ' + longDate(entry.date) + '.', entry.date);
      })
      .catch(function (err) {
        button.disabled = false;
        refused(err, function (text) {
          shell.showError(new Error(text));
        });
      });
  }

  function existingEntry(date) {
    if (!view.data) return null;
    for (let m = 0; m < view.data.months.length; m += 1) {
      const entries = view.data.months[m].entries;
      for (let e = 0; e < entries.length; e += 1) {
        if (entries[e].date === date) return entries[e];
      }
    }
    return null;
  }

  /**
   * The control a form was opened from, as it is on the page now: itself while it is still
   * there, or the one drawn in its place since (the same day, entry or Add button).
   */
  function openerNow(opener) {
    if (!opener) return null;
    if (opener.isConnected) return opener;
    const marks = ['data-clm-pioneer-day', 'data-clm-pioneer-credit-entry', 'data-clm-pioneer-change', 'data-clm-pioneer-add'];
    for (let index = 0; index < marks.length; index += 1) {
      if (opener.hasAttribute(marks[index])) {
        return shell.body.querySelector('[' + marks[index] + '="' + opener.getAttribute(marks[index]) + '"]');
      }
    }
    return null;
  }

  /** opener is the control tapped: the focus goes back to it when the form closes unsaved. */
  function openEntryDialog(entry, defaultDate, opener) {
    const data = view.data;
    if (!data) return;
    function returnFocus() {
      if (!sectionIsCurrent(ctx)) return;
      const back = openerNow(opener);
      if (back) back.focus();
    }
    const box = openOpsModalShell(h, entry ? 'Change hours' : 'Add hours', {
      dialogClass: 'clm-pioneer-dialog',
      onSavingChange: function () { syncKind(); },
    });
    const dialog = box.dialog;

    function field(label, control) {
      const wrap = document.createElement('label');
      wrap.className = 'clm-ops-field';
      wrap.appendChild(h.text('span', 'clm-ops-field-label', label));
      wrap.appendChild(control);
      return wrap;
    }
    function numberBox(value) {
      const input = document.createElement('input');
      input.type = 'text';
      input.inputMode = 'numeric';
      input.maxLength = 2;
      input.value = value > 0 ? String(value) : '';
      input.addEventListener('input', function () {
        input.value = input.value.replace(/[^0-9]/g, '');
      });
      return input;
    }
    function pair(hoursLabel, hoursBox, minutesLabel, minutesBox) {
      const row = document.createElement('div');
      row.className = 'clm-pioneer-time';
      row.appendChild(field(hoursLabel, hoursBox));
      row.appendChild(field(minutesLabel, minutesBox));
      return row;
    }

    // The year and today as the section holds them now: a re-read while the form is open
    // (the page came back in front on a new day) moves the last day that can be chosen.
    function held() {
      return view.data || data;
    }
    const dateInput = document.createElement('input');
    dateInput.type = 'date';
    function syncRange() {
      const range = pioneerEntryRange(held().serviceYear, held().today);
      dateInput.min = range.first;
      dateInput.max = range.last;
    }
    syncRange();
    view.dialogSync = syncRange;
    dateInput.value = entry ? entry.date : defaultDate;
    // An entry is its day: to move one, remove it and add the other day.
    dateInput.disabled = !!entry;
    dialog.appendChild(field('Day', dateInput));
    const replaces = h.text('p', 'clm-ops-note', 'This day already has hours. Saving replaces them.');
    replaces.hidden = true;
    dialog.appendChild(replaces);

    // The day whose saved hours the boxes start from: the entry being changed, or in the Add
    // form the hours its day already has (saving replaces the whole day, so they are shown to
    // be changed, as the Android app shows them), or null for a day with none.
    let shown = entry || existingEntry(dateInput.value);
    const hoursBox = numberBox(shown ? Math.floor(shown.minutes / 60) : 0);
    const minutesBox = numberBox(shown ? shown.minutes % 60 : 0);
    dialog.appendChild(h.text('h4', 'clm-ops-dialog-sub', 'Time in the ministry'));
    dialog.appendChild(pair('Hours', hoursBox, 'Minutes', minutesBox));
    const allowCredit = data.allowCredit !== false;
    const creditHeading = h.text('h4', 'clm-ops-dialog-sub', 'Credit (optional)');
    const creditHoursBox = numberBox(shown && allowCredit ? Math.floor(shown.creditMinutes / 60) : 0);
    const creditMinutesBox = numberBox(shown && allowCredit ? shown.creditMinutes % 60 : 0);
    const creditPair = pair('Credit hours', creditHoursBox, 'Credit minutes', creditMinutesBox);
    if (allowCredit) {
      dialog.appendChild(creditHeading);
      dialog.appendChild(creditPair);
    }
    // The month's credit time as it would be after saving, of the most a month can hold; the
    // refusal instead, in WordPress's words, once it would pass that (Save then waits).
    const creditMonth = h.text('p', 'clm-ops-note clm-pioneer-credit-month', '');
    creditMonth.setAttribute('data-clm-pioneer-credit-month', '1');
    creditMonth.setAttribute('aria-live', 'polite');
    creditMonth.hidden = true;
    if (allowCredit) dialog.appendChild(creditMonth);
    // Credit time is for an approved assignment: the choice shows once there is credit time,
    // starting on the day's own, or on the one used last for a day that had none.
    const words = PIONEER_HOURS_WORDING;
    function startKindOf(stored) {
      if (!allowCredit) return null;
      return stored && stored.creditMinutes > 0 && stored.creditKind !== null
        ? pioneerKnownCreditKind(stored.creditKind, data.creditKinds)
        : pioneerDefaultCreditKind(data, view.lastKind);
    }
    const startKind = startKindOf(shown);
    const kindField = document.createElement('fieldset');
    kindField.className = 'clm-pioneer-kinds';
    kindField.appendChild(h.text('legend', 'clm-ops-field-label', words.assignment));
    const kindRadios = allowCredit ? data.creditKinds.map(function (item) {
      const wrap = document.createElement('label');
      wrap.className = 'clm-ops-check';
      const radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'clm-pioneer-kind';
      radio.value = item.kind;
      radio.required = true;
      radio.checked = item.kind === startKind;
      wrap.appendChild(radio);
      wrap.appendChild(h.text('span', 'clm-ops-check-label', item.label));
      kindField.appendChild(wrap);
      return radio;
    }) : [];
    const kindHint = h.text('p', 'clm-ops-note clm-pioneer-kind-hint', words.chooseAssignment);
    kindField.appendChild(kindHint);
    if (allowCredit) dialog.appendChild(kindField);
    function chosenKind() {
      for (let index = 0; index < kindRadios.length; index += 1) {
        if (kindRadios[index].checked) return kindRadios[index].value;
      }
      return '';
    }
    const noteInput = document.createElement('input');
    noteInput.type = 'text';
    noteInput.maxLength = PIONEER_HOURS_NOTE_MAX;
    noteInput.value = shown ? shown.note : '';
    dialog.appendChild(field('Note (optional)', noteInput));

    /** What the boxes show for a saved day, or for a day with none (every box empty). */
    function fieldsOf(stored) {
      function box(value) {
        return value > 0 ? String(value) : '';
      }
      const credit = stored ? stored.creditMinutes : 0;
      return {
        hours: box(stored ? Math.floor(stored.minutes / 60) : 0),
        minutes: box(stored ? stored.minutes % 60 : 0),
        creditHours: box(Math.floor(credit / 60)),
        creditMinutes: box(credit % 60),
        // The assignment counts only with credit time: without it the choice is not shown.
        kind: credit > 0 ? (startKindOf(stored) || '') : '',
        note: stored ? stored.note : '',
      };
    }
    function fieldsNow() {
      const credit = Number(creditHoursBox.value || 0) > 0 || Number(creditMinutesBox.value || 0) > 0;
      return {
        hours: hoursBox.value,
        minutes: minutesBox.value,
        creditHours: creditHoursBox.value,
        creditMinutes: creditMinutesBox.value,
        kind: credit ? chosenKind() : '',
        note: noteInput.value,
      };
    }
    function showFields(stored) {
      const fields = fieldsOf(stored);
      hoursBox.value = fields.hours;
      minutesBox.value = fields.minutes;
      creditHoursBox.value = fields.creditHours;
      creditMinutesBox.value = fields.creditMinutes;
      noteInput.value = fields.note;
      const kind = startKindOf(stored);
      kindRadios.forEach(function (radio) {
        radio.checked = radio.value === kind;
      });
    }
    /**
     * Another day was picked in the Add form. A day that already has hours shows them, with
     * the note that saving replaces them. A day with none starts empty when the boxes still
     * show what the day before it had saved; what was typed for the new day stays. (The
     * listener further down then counts the credit and the assignment for the boxes as they
     * are now.)
     */
    function syncDay() {
      if (entry) return;
      const picked = existingEntry(dateInput.value);
      replaces.hidden = picked === null;
      if (picked !== null) {
        showFields(picked);
      } else {
        const typed = fieldsNow();
        const before = fieldsOf(shown);
        const untouched = Object.keys(before).every(function (key) { return typed[key] === before[key]; });
        if (untouched) showFields(null);
      }
      shown = picked;
    }
    dateInput.addEventListener('change', syncDay);
    replaces.hidden = !!entry || shown === null;

    dialog.appendChild(box.errBox);

    let closeModal = null;
    const saveButton = document.createElement('button');
    saveButton.type = 'button';
    saveButton.className = 'clm-ops-primary';
    saveButton.textContent = 'Save';
    const cancelButton = document.createElement('button');
    cancelButton.type = 'button';
    cancelButton.textContent = 'Cancel';
    cancelButton.addEventListener('click', function () {
      if (!closeModal) return;
      closeModal();
      returnFocus();
    });
    box.lockWhileSaving(cancelButton);
    // A day that is saved can be removed from its form too (two taps), as from its card.
    const removeStatus = pioneerStatusLine(h);
    const removeButton = entry ? pioneerRemoveButton(entry.date, removeStatus, function () {
      box.showError('');
      box.setSaving(true);
      ctx.request('DELETE', '/pioneer-hours/' + entry.date, {})
        .then(function (raw) {
          if (closeModal) closeModal();
          applyChange(raw, 'Hours removed for ' + longDate(entry.date) + '.', entry.date);
        })
        .catch(function (err) {
          box.setSaving(false);
          if (closesForm(err) && closeModal) closeModal();
          refused(err, box.showError);
        });
    }) : null;
    if (removeButton) box.lockWhileSaving(removeButton);

    function hasCredit() {
      return allowCredit && (Number(creditHoursBox.value || 0) > 0 || Number(creditMinutesBox.value || 0) > 0);
    }
    /**
     * The credit line for the day chosen, from the year as the section holds it now. Answers
     * true when saving would bring the day's month over the limit. Credit boxes that are not
     * a time yet show no line: Save then says what is wrong with them.
     */
    function syncCreditMonth() {
      if (!allowCredit) {
        creditMonth.hidden = true;
        creditMonth.textContent = '';
        return false;
      }
      const creditHours = wholeBox(creditHoursBox.value, 24);
      const creditMinutes = wholeBox(creditMinutesBox.value, 59);
      const check = creditHours === null || creditMinutes === null
        ? null
        : pioneerDayCreditLimit(held(), dateInput.value, creditHours * 60 + creditMinutes);
      creditMonth.hidden = check === null;
      creditMonth.textContent = check === null ? '' : check.hint;
      creditMonth.classList.toggle('clm-pioneer-credit-over', check !== null && !check.allowed);
      return check !== null && !check.allowed;
    }
    /**
     * The assignment shows with credit time, and Save waits for it to be chosen and for
     * credit time the month can hold.
     */
    function syncKind() {
      const asked = hasCredit();
      const missing = asked && chosenKind() === '';
      const over = syncCreditMonth();
      kindField.hidden = !asked;
      kindHint.hidden = !missing;
      saveButton.disabled = box.isSaving() || missing || over;
    }
    creditHoursBox.addEventListener('input', syncKind);
    creditMinutesBox.addEventListener('input', syncKind);
    kindField.addEventListener('change', syncKind);
    // Another day can be in another month, with other credit time.
    dateInput.addEventListener('change', syncKind);
    // A re-read under the open form can bring other days' credit time, or another limit.
    view.dialogSync = function () {
      syncRange();
      syncKind();
    };
    syncKind();

    saveButton.addEventListener('click', function () {
      box.showError('');
      const built = buildPioneerHoursEntry({
        date: dateInput.value,
        hours: hoursBox.value,
        minutes: minutesBox.value,
        creditHours: allowCredit ? creditHoursBox.value : '',
        creditMinutes: allowCredit ? creditMinutesBox.value : '',
        creditKind: allowCredit ? chosenKind() : '',
        note: noteInput.value,
      }, held().today, held().serviceYear, held());
      if (built.error) {
        box.showError(built.error);
        return;
      }
      box.setSaving(true);
      ctx.request('PUT', '/pioneer-hours/' + built.date, { body: built.body })
        .then(function (raw) {
          if (built.body.creditKind !== null) view.lastKind = built.body.creditKind;
          if (closeModal) closeModal();
          applyChange(raw, 'Hours saved for ' + longDate(built.date) + '.', built.date);
        })
        .catch(function (err) {
          box.setSaving(false);
          // No longer a pioneer, or no longer for this month: the section says so, with nothing left to save.
          if (closesForm(err) && closeModal) closeModal();
          refused(err, box.showError);
          // The form keeps WordPress's sentence and counts with the days as they now are.
          if (isPioneerCreditLimit(err) && sectionIsCurrent(ctx)) reread();
        });
    });
    const actions = document.createElement('div');
    actions.className = 'clm-ops-row';
    actions.appendChild(saveButton);
    actions.appendChild(cancelButton);
    if (removeButton) actions.appendChild(removeButton);
    dialog.appendChild(actions);
    if (removeButton) dialog.appendChild(removeStatus);
    closeModal = mountOverlayModal(box.overlay, entry ? hoursBox : dateInput, function () {
      return !box.isSaving();
    }, returnFocus, { callerPlacesFocus: true });
  }

  /**
   * A day of a read-only month (no longer approved, but it still holds the person's hours):
   * what is saved, with Remove (two taps) and nothing to change.
   */
  function openReadOnlyDialog(entry, opener) {
    if (!entry) return;
    function returnFocus() {
      if (!sectionIsCurrent(ctx)) return;
      const back = openerNow(opener);
      if (back) back.focus();
    }
    const box = openOpsModalShell(h, 'Hours for ' + friendlyDate(entry.date), {
      dialogClass: 'clm-pioneer-dialog',
      dialogAttributes: { 'data-clm-pioneer-read-only-day': entry.date },
    });
    box.dialog.appendChild(h.text('p', 'clm-ops-card-sub', pioneerEntryLine(entry)));
    if (entry.note !== '') box.dialog.appendChild(h.text('p', 'clm-ops-note', entry.note));
    box.dialog.appendChild(h.text('p', 'clm-ops-note', PIONEER_HOURS_AUXILIARY_WORDING.readOnlyMonth));
    box.dialog.appendChild(box.errBox);
    let closeModal = null;
    const closeButton = document.createElement('button');
    closeButton.type = 'button';
    closeButton.textContent = 'Close';
    closeButton.addEventListener('click', function () {
      if (!closeModal) return;
      closeModal();
      returnFocus();
    });
    const removeStatus = pioneerStatusLine(h);
    const removeButton = pioneerRemoveButton(entry.date, removeStatus, function () {
      box.showError('');
      box.setSaving(true);
      ctx.request('DELETE', '/pioneer-hours/' + entry.date, {})
        .then(function (raw) {
          if (closeModal) closeModal();
          applyChange(raw, 'Hours removed for ' + longDate(entry.date) + '.', entry.date);
        })
        .catch(function (err) {
          box.setSaving(false);
          if (closesForm(err) && closeModal) closeModal();
          refused(err, box.showError);
        });
    });
    box.lockWhileSaving(closeButton);
    box.lockWhileSaving(removeButton);
    const actions = document.createElement('div');
    actions.className = 'clm-ops-row';
    actions.appendChild(closeButton);
    actions.appendChild(removeButton);
    box.dialog.appendChild(actions);
    box.dialog.appendChild(removeStatus);
    closeModal = mountOverlayModal(box.overlay, closeButton, function () {
      return !box.isSaving();
    }, returnFocus, { callerPlacesFocus: true });
  }

  /** Every goal choice on the page shows that a change is on its way, and takes no tap meanwhile. */
  function markGoalBusy(group, now) {
    if (now) group.setAttribute('aria-busy', 'true');
    else group.removeAttribute('aria-busy');
    const buttons = group.querySelectorAll('button');
    for (let index = 0; index < buttons.length; index += 1) {
      // Never disabled (the shell turns every button back on after a render, and a disabled
      // button drops the focus): it says so instead.
      if (now) buttons[index].setAttribute('aria-disabled', 'true');
      else buttons[index].removeAttribute('aria-disabled');
    }
  }

  function setGoalBusy(now) {
    view.goalBusy = now;
    const groups = shell.body.querySelectorAll('[data-clm-pioneer-goal]');
    for (let index = 0; index < groups.length; index += 1) markGoalBusy(groups[index], now);
  }

  /**
   * One goal change at a time. Nothing is marked before WordPress answers: the buttons keep
   * showing the stored goal, so a refusal leaves them right and the same goal can be tried
   * again. An answer that arrives after the page moved on (a day was saved, another year was
   * opened) carries an older month: it is dropped and the year is read again. When the person
   * only moved to another month or view meanwhile, the answer is kept but the page stays there.
   */
  function saveGoal(month, goalHours) {
    if (view.goalBusy) return;
    shell.clearError();
    const period = month.year + '-' + pad2(month.month);
    const revision = view.revision;
    const sentCalendarKey = view.calendarKey;
    const sentOpenKey = view.openKey;
    const sentMode = view.mode;
    const said = 'Goal set to ' + goalHours + ' hours for ' + MONTH_NAMES[month.month - 1] + ' ' + month.year + '.';
    setGoalBusy(true);
    ctx.request('PUT', '/pioneer-hours/goal/' + period, { body: { goalHours: goalHours } })
      .then(function (raw) {
        setGoalBusy(false);
        if (!sectionIsCurrent(ctx)) return;
        if (revision !== view.revision) {
          h.showMessage(said, 'success');
          reread(true);
          return;
        }
        const moved = view.calendarKey !== sentCalendarKey || view.openKey !== sentOpenKey || view.mode !== sentMode;
        applyChange(raw, said, null, monthKey(month), moved);
      })
      .catch(function (err) {
        setGoalBusy(false);
        refused(err, function (text) {
          shell.showError(new Error(text));
        });
      });
  }

  /**
   * The goal choice of an approved month (30 or 15 hours), or null when there is none to
   * make. The button of the stored goal is the pressed one; a tap on the other asks WordPress.
   */
  function goalSwitcherFor(month, data) {
    if (!Array.isArray(data.monthGoalOptions) || data.monthGoalOptions.length < 2) return null;
    if (month.approved === false) return null;
    const storedGoal = month.goalHours || data.monthGoalHours;
    const group = document.createElement('div');
    group.className = 'clm-ops-segmented clm-pioneer-goal';
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', 'Goal for ' + MONTH_NAMES[month.month - 1] + ' ' + month.year);
    group.setAttribute('data-clm-pioneer-goal', monthKey(month));
    data.monthGoalOptions.forEach(function (hours) {
      const button = document.createElement('button');
      button.type = 'button';
      button.textContent = hours + ' hours';
      button.setAttribute('aria-pressed', hours === storedGoal ? 'true' : 'false');
      button.addEventListener('click', function () {
        if (view.goalBusy || hours === storedGoal) return;
        saveGoal(month, hours);
      });
      group.appendChild(button);
    });
    if (view.goalBusy) markGoalBusy(group, true);
    return group;
  }

  function paintMonth(panel, month) {
    const data = view.data;
    const isAux = isAuxiliaryYear(data);
    panel.innerHTML = '';
    const name = MONTH_NAMES[month.month - 1] + ' ' + month.year;
    const heading = h.text('h3', 'clm-ops-group-heading', name);
    heading.setAttribute('tabindex', '-1');
    panel.appendChild(heading);
    const readOnly = isAux && month.readOnly === true;
    if (isAux) {
      const goal = month.goalHours || data.monthGoalHours;
      panel.appendChild(h.text('p', 'clm-ops-card-sub', pioneerProgressText(month.minutes, goal)));
      if (readOnly) {
        const closed = h.text('p', 'clm-ops-note', PIONEER_HOURS_AUXILIARY_WORDING.readOnlyMonth);
        closed.setAttribute('data-clm-pioneer-read-only', monthKey(month));
        panel.appendChild(closed);
      } else {
        // The Table view's only goal choice: the open month's (the summary above shows none then).
        const monthGoalSwitch = goalSwitcherFor(month, data);
        if (monthGoalSwitch) panel.appendChild(monthGoalSwitch);
      }
    }
    if (month.entries.length === 0) {
      panel.appendChild(h.text('p', 'clm-ops-message', 'No hours entered for this month.'));
    }
    const list = document.createElement('div');
    list.className = 'clm-ops-list';
    const removeStatus = pioneerStatusLine(h);
    month.entries.forEach(function (entry) {
      const card = document.createElement('div');
      card.className = 'clm-ops-card';
      card.setAttribute('data-clm-pioneer-entry', entry.date);
      card.appendChild(h.text('h4', 'clm-ops-card-title', friendlyDate(entry.date)));
      card.appendChild(h.text('p', 'clm-ops-card-sub', pioneerEntryLine(entry)));
      // The assignment the credit is for, under the times, as the Android app shows it.
      if (data.allowCredit !== false && entry.creditMinutes > 0) {
        card.appendChild(h.text(
          'p',
          'clm-ops-card-sub clm-pioneer-entry-kind',
          pioneerCreditKindLabel(entry.creditKind, data.creditKinds)
        ));
      }
      if (entry.note !== '') card.appendChild(h.text('p', 'clm-ops-note', entry.note));
      const row = document.createElement('div');
      row.className = 'clm-ops-row';
      const edit = document.createElement('button');
      edit.type = 'button';
      edit.textContent = 'Change';
      edit.setAttribute('aria-label', 'Change hours for ' + longDate(entry.date));
      edit.setAttribute('data-clm-pioneer-change', entry.date);
      edit.addEventListener('click', function () {
        openEntryDialog(entry, entry.date, edit);
      });
      const remove = pioneerRemoveButton(entry.date, removeStatus, function () {
        removeEntry(entry, remove);
      });
      // A read-only month's days can be removed, never changed.
      if (!readOnly) row.appendChild(edit);
      row.appendChild(remove);
      card.appendChild(row);
      list.appendChild(card);
    });
    panel.appendChild(list);
    panel.appendChild(removeStatus);
    // The day the form opens on: today in today's month, otherwise the month's last day.
    const monthPrefix = month.year + '-' + pad2(month.month) + '-';
    const lastDay = new Date(Date.UTC(month.year, month.month, 0)).getUTCDate();
    const defaultDate = data.today.indexOf(monthPrefix) === 0 ? data.today : monthPrefix + pad2(lastDay);
    const range = pioneerEntryRange(data.serviceYear, data.today);
    if (isoDayNumber(monthPrefix + '01') <= isoDayNumber(range.last) && month.approved !== false) {
      const add = document.createElement('button');
      add.type = 'button';
      add.className = 'clm-ops-primary';
      add.textContent = 'Add hours in ' + MONTH_NAMES[month.month - 1];
      add.setAttribute('data-clm-pioneer-add', monthKey(month));
      add.addEventListener('click', function () {
        openEntryDialog(null, defaultDate, add);
      });
      panel.appendChild(add);
    }
    return heading;
  }

  /** The month shown (approved or read-only) with this key, or null. */
  function shownMonth(data, key) {
    for (let i = 0; i < data.months.length; i += 1) {
      if (monthKey(data.months[i]) === key && pioneerMonthShown(data, data.months[i])) return data.months[i];
    }
    return null;
  }

  /** The month the auxiliary summary is about: the Table view's open month, else the calendar's. */
  function activeAuxiliaryMonth(data) {
    const open = view.mode === 'table' ? shownMonth(data, view.openKey) : null;
    return open || shownMonth(data, view.calendarKey) || data.months[pioneerCalendarStart(data)] || null;
  }

  /**
   * The auxiliary summary above the views: the month, how far it is toward its goal, and
   * the goal choice. It is drawn in a place of its own, so a step in the calendar, another
   * month opened in the table or another view redraws it without touching the control that
   * was tapped. In the Table view the open month's panel carries the goal choice, so it is
   * shown once. A read-only month says why nothing in it can be changed.
   */
  function paintSummary() {
    const data = view.data;
    if (!summaryHost || !data || !isAuxiliaryYear(data)) return;
    summaryHost.innerHTML = '';
    const active = activeAuxiliaryMonth(data);
    if (!active) return;
    const activeGoal = active.goalHours || data.monthGoalHours;
    summaryHost.setAttribute('data-clm-pioneer-summary', monthKey(active));
    summaryHost.appendChild(h.text('h3', 'clm-ops-group-heading', MONTH_NAMES[active.month - 1] + ' ' + active.year));
    const auxProgress = h.text('p', 'clm-pioneer-progress', pioneerProgressText(active.minutes, activeGoal));
    auxProgress.setAttribute('data-clm-pioneer-month', '1');
    summaryHost.appendChild(auxProgress);
    summaryHost.appendChild(h.text('p', 'clm-ops-card-sub', pioneerRemainingText(active.minutes, activeGoal)));
    if (active.readOnly === true) {
      const closed = h.text('p', 'clm-ops-note', PIONEER_HOURS_AUXILIARY_WORDING.readOnlyMonth);
      closed.setAttribute('data-clm-pioneer-read-only', monthKey(active));
      summaryHost.appendChild(closed);
      return;
    }
    const inPanel = view.mode === 'table' && shownMonth(data, view.openKey) !== null;
    const switcher = inPanel ? null : goalSwitcherFor(active, data);
    if (switcher) summaryHost.appendChild(switcher);
    summaryHost.appendChild(h.text('p', 'clm-ops-note', 'Choose 30 hours, or 15 hours for Memorial, circuit overseer visit, special or convention campaign months.'));
  }

  function latestEnterableDay(data) {
    const range = pioneerEntryRange(data.serviceYear, data.today);
    if (isoDayNumber(range.last) < isoDayNumber(range.first)) return null;
    if (!isAuxiliaryYear(data)) return range.last;
    const lastNumber = isoDayNumber(range.last);
    for (let i = data.months.length - 1; i >= 0; i -= 1) {
      const month = data.months[i];
      // Only an approved month takes new hours (a read-only one does not).
      if (month.approved === false) continue;
      const prefix = month.year + '-' + pad2(month.month) + '-';
      const firstNumber = isoDayNumber(prefix + '01');
      if (firstNumber > lastNumber) continue;
      const lastDay = new Date(Date.UTC(month.year, month.month, 0)).getUTCDate();
      const endNumber = isoDayNumber(prefix + pad2(lastDay));
      return endNumber < lastNumber ? prefix + pad2(lastDay) : range.last;
    }
    return null;
  }

  function paint() {
    const data = view.data;
    const allowCredit = data.allowCredit !== false;
    const isAux = isAuxiliaryYear(data);
    if (!allowCredit && view.mode === 'credit') view.mode = 'calendar';
    shell.body.innerHTML = '';
    if (data.serviceYears.length === 2) {
      shell.body.appendChild(viewSwitch('Service year', [
        { value: data.serviceYears[0], label: 'This service year' },
        { value: data.serviceYears[1], label: 'Last service year' },
      ], data.serviceYear, function (year) {
        load(year);
      }).node);
    }
    summaryHost = null;
    if (isAux) {
      summaryHost = document.createElement('div');
      summaryHost.className = 'clm-pioneer-summary';
      shell.body.appendChild(summaryHost);
      paintSummary();
    } else if (data.mode === 'totals') {
      // No goal, nothing left to reach: only what was entered, for the year and this month.
      shell.body.appendChild(h.text('h3', 'clm-ops-group-heading', pioneerServiceYearLabel(data.serviceYear)));
      const yearLine = h.text('p', 'clm-pioneer-progress', pioneerMonthTotalsText({
        minutes: data.totalMinutes, creditMinutes: data.totalCreditMinutes,
      }));
      yearLine.setAttribute('data-clm-pioneer-year', '1');
      shell.body.appendChild(yearLine);
      if (data.totalCreditMinutes > 0) {
        shell.body.appendChild(h.text('p', 'clm-ops-card-sub',
          'Together: ' + formatMinutes(data.totalMinutes + data.totalCreditMinutes)));
      }
      const thisMonth = data.today.slice(0, 7);
      data.months.forEach(function (month) {
        if (month.year + '-' + pad2(month.month) !== thisMonth) return;
        const monthLine = h.text('p', 'clm-ops-card-sub', 'This month: ' + pioneerMonthTotalsText(month));
        monthLine.setAttribute('data-clm-pioneer-month', '1');
        shell.body.appendChild(monthLine);
      });
    } else {
      const counted = data.totalMinutes + data.totalCreditMinutes;
      shell.body.appendChild(h.text('h3', 'clm-ops-group-heading', pioneerServiceYearLabel(data.serviceYear)));
      const progress = h.text('p', 'clm-pioneer-progress', pioneerProgressText(counted, data.yearGoalHours));
      progress.setAttribute('data-clm-pioneer-year', '1');
      shell.body.appendChild(progress);
      shell.body.appendChild(h.text('p', 'clm-ops-card-sub', pioneerRemainingText(counted, data.yearGoalHours)));
      const todayYear = Number(data.today.slice(0, 4));
      const todayMonth = Number(data.today.slice(5, 7));
      data.months.forEach(function (month) {
        if (month.year !== todayYear || month.month !== todayMonth) return;
        const monthProgress = h.text(
          'p',
          'clm-ops-card-sub',
          'This month: ' + pioneerProgressText(month.minutes + month.creditMinutes, data.monthGoalHours)
        );
        monthProgress.setAttribute('data-clm-pioneer-month', '1');
        shell.body.appendChild(monthProgress);
      });
      shell.body.appendChild(h.text('p', 'clm-ops-note', 'Hours and credit hours count together.'));
    }
    // A day of the year shown that can still be entered: today, or the last enterable day.
    const defaultTopDate = latestEnterableDay(data);
    if (defaultTopDate !== null) {
      const addTop = document.createElement('button');
      addTop.type = 'button';
      addTop.className = 'clm-ops-primary';
      addTop.textContent = 'Add hours';
      addTop.setAttribute('data-clm-pioneer-add', 'top');
      addTop.addEventListener('click', function () {
        openEntryDialog(null, defaultTopDate, addTop);
      });
      shell.body.appendChild(addTop);
    }

    // The views of the year held. Credit does not show for auxiliary pioneers.
    const words = PIONEER_HOURS_WORDING;
    const host = document.createElement('div');
    host.className = 'clm-pioneer-view';
    function paintView() {
      host.innerHTML = '';
      host.setAttribute('data-clm-pioneer-view', view.mode);
      if (view.mode === 'table') paintTable(host);
      else if (allowCredit && view.mode === 'credit') paintCredit(host);
      else paintCalendar(host);
    }
    const viewOptions = [
      { value: 'calendar', label: words.views.calendar },
      { value: 'table', label: words.views.table },
    ];
    if (allowCredit) viewOptions.push({ value: 'credit', label: words.views.credit });
    const modes = viewSwitch('View', viewOptions, view.mode, function (mode) {
      view.mode = mode;
      view.focusDay = null;
      paintView();
      // The auxiliary summary follows the view's month, and carries the goal choice or not.
      paintSummary();
    });
    modes.node.classList.add('clm-ops-segmented--fit', 'clm-pioneer-views');
    shell.body.appendChild(modes.node);
    shell.body.appendChild(host);
    paintView();
    if (view.focusGoal) {
      // The goal was changed: the focus goes back to the choice, on the goal now stored.
      const pressedGoal = shell.body.querySelector('[data-clm-pioneer-goal="' + view.focusGoal + '"] button[aria-pressed="true"]');
      if (pressedGoal) pressedGoal.focus();
    } else if (view.focusTop) {
      // Read again after a refusal: the focus goes to the top of what is shown now.
      const topHeading = shell.body.querySelector('h3');
      if (topHeading) {
        topHeading.setAttribute('tabindex', '-1');
        topHeading.focus();
      }
    }
    view.focusGoal = null;
    view.focusTop = false;
    view.focusDay = null;
  }

  function entriesByDate(month) {
    const byDate = {};
    month.entries.forEach(function (entry) {
      byDate[entry.date] = entry;
    });
    return byDate;
  }

  /**
   * One month as a table of weeks, Monday first. A day up to WordPress's today is a button
   * that opens its hours; a day still to come is dimmed and plain text. Each day says its
   * date and time in words; the credit mark is a shape, named under the grid.
   */
  function paintCalendar(host) {
    const data = view.data;
    const allowCredit = data.allowCredit !== false;
    const isAux = isAuxiliaryYear(data);
    const calendarMonths = isAux
      ? data.months.filter(function (month) { return pioneerMonthShown(data, month); })
      : data.months;
    const range = pioneerEntryRange(data.serviceYear, data.today);
    const firstDay = isoDayNumber(range.first);
    const lastDay = isoDayNumber(range.last);
    const wrap = document.createElement('div');
    wrap.className = 'clm-pioneer-calendar';
    const nav = document.createElement('div');
    nav.className = 'clm-pioneer-calendar-nav';
    const previous = document.createElement('button');
    previous.type = 'button';
    previous.textContent = 'Previous';
    previous.setAttribute('aria-label', 'Previous month');
    previous.setAttribute('data-clm-pioneer-calendar', 'previous');
    const title = h.text('h3', 'clm-pioneer-calendar-title', '');
    title.setAttribute('aria-live', 'polite');
    const next = document.createElement('button');
    next.type = 'button';
    next.textContent = 'Next';
    next.setAttribute('aria-label', 'Next month');
    next.setAttribute('data-clm-pioneer-calendar', 'next');
    nav.appendChild(previous);
    nav.appendChild(title);
    nav.appendChild(next);
    wrap.appendChild(nav);
    const hint = h.text('p', 'clm-ops-description', 'Tap a day to add or change its hours.');
    wrap.appendChild(hint);
    const grid = document.createElement('table');
    grid.className = 'clm-pioneer-grid';
    const head = document.createElement('thead');
    const headRow = document.createElement('tr');
    PIONEER_WEEK_DAYS.forEach(function (weekday) {
      const cell = document.createElement('th');
      cell.scope = 'col';
      cell.abbr = DAY_NAMES[weekday];
      const short = h.text('span', '', DAY_NAMES[weekday].slice(0, 3));
      short.setAttribute('aria-hidden', 'true');
      cell.appendChild(short);
      cell.appendChild(h.text('span', 'clm-sr-only', DAY_NAMES[weekday]));
      headRow.appendChild(cell);
    });
    head.appendChild(headRow);
    grid.appendChild(head);
    const weeks = document.createElement('tbody');
    grid.appendChild(weeks);
    wrap.appendChild(grid);
    const totals = h.text('p', 'clm-pioneer-month-totals', '');
    totals.setAttribute('data-clm-pioneer-totals', '1');
    wrap.appendChild(totals);
    if (allowCredit) {
      const legend = document.createElement('p');
      legend.className = 'clm-ops-note clm-pioneer-legend';
      const legendMark = h.text('span', 'clm-pioneer-day-credit', '\u25c6');
      legendMark.setAttribute('aria-hidden', 'true');
      legend.appendChild(legendMark);
      legend.appendChild(document.createTextNode(' Day with credit hours'));
      wrap.appendChild(legend);
    }
    host.appendChild(wrap);

    function shownIndex() {
      for (let index = 0; index < calendarMonths.length; index += 1) {
        if (monthKey(calendarMonths[index]) === view.calendarKey) return index;
      }
      const start = data.months[pioneerCalendarStart(data)];
      if (start) {
        for (let j = 0; j < calendarMonths.length; j += 1) {
          if (monthKey(calendarMonths[j]) === monthKey(start)) return j;
        }
      }
      return 0;
    }
    function dayButton(date) {
      return weeks.querySelector('[data-clm-pioneer-day="' + date + '"]');
    }
    function paintGrid() {
      const index = shownIndex();
      const month = calendarMonths[index];
      if (!month) return;
      const name = MONTH_NAMES[month.month - 1] + ' ' + month.year;
      title.textContent = name;
      grid.setAttribute('aria-label', name);
      // The service year's first and last month are as far as the buttons go. They are never
      // disabled (the shell turns every button back on after a render): they say so instead.
      previous.setAttribute('aria-disabled', index === 0 ? 'true' : 'false');
      next.setAttribute('aria-disabled', index === calendarMonths.length - 1 ? 'true' : 'false');
      totals.textContent = pioneerMonthTotalsText(month, allowCredit);
      // A read-only month (auxiliary mode) offers only its saved days, to read or remove.
      const readOnly = isAux && month.readOnly === true;
      if (isAux) {
        hint.textContent = readOnly ? 'Tap a day with hours to see or remove them.' : 'Tap a day to add or change its hours.';
      }
      const byDate = entriesByDate(month);
      weeks.innerHTML = '';
      pioneerCalendarWeeks(month.year, month.month).forEach(function (week) {
        const row = document.createElement('tr');
        week.forEach(function (date) {
          const cell = document.createElement('td');
          row.appendChild(cell);
          if (date === null) {
            cell.className = 'clm-pioneer-day-blank';
            return;
          }
          const entry = Object.prototype.hasOwnProperty.call(byDate, date) ? byDate[date] : null;
          const number = h.text('span', 'clm-pioneer-day-number', String(Number(date.slice(8, 10))));
          const label = pioneerDayLabel(date, entry);
          const dayNumber = isoDayNumber(date);
          if (dayNumber < firstDay || dayNumber > lastDay || (month.approved === false && !(readOnly && entry))) {
            // Still to come (or outside the year, or not approved with nothing saved): shown, not offered.
            cell.className = 'clm-pioneer-day-off';
            cell.setAttribute('data-clm-pioneer-day-off', date);
            number.setAttribute('aria-hidden', 'true');
            cell.appendChild(number);
            cell.appendChild(h.text('span', 'clm-sr-only', label));
            return;
          }
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'clm-pioneer-day';
          button.setAttribute('data-clm-pioneer-day', date);
          button.setAttribute('aria-label', label);
          if (date === data.today) button.setAttribute('aria-current', 'date');
          button.appendChild(number);
          if (entry && entry.minutes > 0) {
            button.appendChild(h.text('span', 'clm-pioneer-day-time', formatMinutesShort(entry.minutes)));
          }
          if (allowCredit && entry && entry.creditMinutes > 0) {
            button.appendChild(h.text('span', 'clm-pioneer-day-credit', '\u25c6'));
          }
          button.addEventListener('click', function () {
            // The day as it is held now: it may have been saved since the grid was drawn.
            if (readOnly) openReadOnlyDialog(existingEntry(date), button);
            else openEntryDialog(existingEntry(date), date, button);
          });
          cell.appendChild(button);
        });
        weeks.appendChild(row);
      });
    }
    function step(by) {
      const index = shownIndex() + by;
      if (index < 0 || index >= calendarMonths.length) return;
      view.calendarKey = monthKey(calendarMonths[index]);
      // Only the grid and (in auxiliary mode) the summary above are drawn again: the button
      // that was tapped stays, and keeps the keyboard and VoiceOver focus.
      paintGrid();
      paintSummary();
    }
    previous.addEventListener('click', function () {
      step(-1);
    });
    next.addEventListener('click', function () {
      step(1);
    });
    // The arrow keys move between the days that can be opened, a week up or down.
    weeks.addEventListener('keydown', function (event) {
      const moves = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
      if (!Object.prototype.hasOwnProperty.call(moves, event.key)) return;
      const from = event.target && typeof event.target.closest === 'function'
        ? event.target.closest('[data-clm-pioneer-day]')
        : null;
      if (!from) return;
      const to = dayButton(isoFromDayNumber(isoDayNumber(from.getAttribute('data-clm-pioneer-day')) + moves[event.key]));
      if (!to) return;
      event.preventDefault();
      to.focus();
    });
    paintGrid();
    if (view.focusDay) {
      const back = dayButton(view.focusDay);
      if (back) {
        back.focus();
      } else if (isAux) {
        // A read-only month's day was removed: it is no longer a button, so the month's name takes the focus.
        title.setAttribute('tabindex', '-1');
        title.focus();
      }
    }
  }

  /**
   * Credit hours of the year held: the total by assignment (only those with time), then the
   * days with credit, newest first. A day opens its hours.
   */
  function paintCredit(host) {
    const data = view.data;
    const words = PIONEER_HOURS_WORDING;
    const summary = pioneerCreditSummary(data);
    const heading = h.text('h3', 'clm-ops-group-heading', words.creditHours);
    heading.setAttribute('tabindex', '-1');
    host.appendChild(heading);
    if (summary.entries.length === 0) {
      host.appendChild(h.text('p', 'clm-ops-message', words.creditEmpty));
      // The last day with credit was just changed or removed: the heading takes the focus.
      if (view.focusDay) heading.focus();
      return;
    }
    const table = document.createElement('table');
    table.className = 'clm-ops-table clm-pioneer-table clm-pioneer-credit-table';
    // Named by the heading above; the year is the line that shows.
    const caption = document.createElement('caption');
    caption.appendChild(h.text('span', 'clm-sr-only', words.creditHours));
    caption.appendChild(h.text('span', 'clm-ops-table-subtitle', pioneerServiceYearLabel(data.serviceYear)));
    table.appendChild(caption);
    const head = document.createElement('thead');
    const headRow = document.createElement('tr');
    [words.assignment, 'Credit'].forEach(function (titleText) {
      const cell = h.text('th', '', titleText);
      cell.scope = 'col';
      headRow.appendChild(cell);
    });
    head.appendChild(headRow);
    table.appendChild(head);
    const rows = document.createElement('tbody');
    summary.kinds.forEach(function (kind) {
      const row = document.createElement('tr');
      const name = h.text('th', '', kind.label);
      name.scope = 'row';
      row.appendChild(name);
      row.appendChild(h.text('td', '', formatMinutes(kind.minutes)));
      rows.appendChild(row);
    });
    table.appendChild(rows);
    const foot = document.createElement('tfoot');
    const footRow = document.createElement('tr');
    const footName = h.text('th', '', 'Total');
    footName.scope = 'row';
    footRow.appendChild(footName);
    const footTotal = h.text('td', '', formatMinutes(data.totalCreditMinutes));
    footTotal.setAttribute('data-clm-pioneer-credit-total', '1');
    footRow.appendChild(footTotal);
    foot.appendChild(footRow);
    table.appendChild(foot);
    host.appendChild(scrollRegion('Credit hours by assignment', table));
    host.appendChild(h.text('p', 'clm-ops-description', 'Tap a day to change its hours.'));
    const list = document.createElement('div');
    list.className = 'clm-ops-list';
    summary.entries.forEach(function (item) {
      const entry = item.entry;
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'clm-pioneer-credit-entry';
      button.setAttribute('data-clm-pioneer-credit-entry', entry.date);
      button.appendChild(h.text('span', 'clm-pioneer-credit-date', friendlyDate(entry.date)));
      button.appendChild(h.text('span', 'clm-pioneer-credit-line', item.label + ' \u00b7 ' + formatMinutes(entry.creditMinutes)));
      if (entry.note !== '') button.appendChild(h.text('span', 'clm-pioneer-credit-note', entry.note));
      button.addEventListener('click', function () {
        openEntryDialog(entry, entry.date, button);
      });
      list.appendChild(button);
    });
    host.appendChild(list);
    // Back to the day just saved, or to the heading when it has no credit left.
    if (view.focusDay) {
      (list.querySelector('[data-clm-pioneer-credit-entry="' + view.focusDay + '"]') || heading).focus();
    }
  }

  function paintTable(host) {
    const data = view.data;
    const allowCredit = data.allowCredit !== false;
    const isAux = isAuxiliaryYear(data);
    const todayYear = Number(data.today.slice(0, 4));
    const todayMonth = Number(data.today.slice(5, 7));
    const visibleMonths = isAux
      ? data.months.filter(function (month) { return pioneerMonthShown(data, month); })
      : data.months;
    const panel = document.createElement('div');
    panel.className = 'clm-pioneer-month';
    const table = document.createElement('table');
    table.className = 'clm-ops-table clm-pioneer-table';
    table.appendChild(tableCaption(h, 'Month by month', pioneerServiceYearLabel(data.serviceYear)));
    const head = document.createElement('thead');
    const headRow = document.createElement('tr');
    const columns = isAux ? ['Month', 'Hours', 'Goal'] : (allowCredit ? ['Month', 'Hours', 'Credit'] : ['Month', 'Hours']);
    columns.forEach(function (titleText) {
      const cell = h.text('th', '', titleText);
      cell.scope = 'col';
      headRow.appendChild(cell);
    });
    head.appendChild(headRow);
    table.appendChild(head);
    const rows = document.createElement('tbody');
    const buttons = [];
    visibleMonths.forEach(function (month) {
      const row = document.createElement('tr');
      const name = MONTH_NAMES[month.month - 1] + ' ' + month.year;
      const cell = document.createElement('th');
      cell.scope = 'row';
      // A month that has not started holds no days to enter, though auxiliary pioneers can still pick its goal.
      const started = month.year < todayYear || (month.year === todayYear && month.month <= todayMonth);
      if (started || isAux) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'clm-pioneer-month-button';
        button.textContent = name;
        button.setAttribute('data-clm-pioneer-month-open', monthKey(month));
        button.setAttribute('aria-expanded', view.openKey === monthKey(month) ? 'true' : 'false');
        button.addEventListener('click', function () {
          view.openKey = monthKey(month);
          buttons.forEach(function (other) {
            other.setAttribute('aria-expanded', other === button ? 'true' : 'false');
          });
          const heading = paintMonth(panel, month);
          panel.hidden = false;
          // The auxiliary summary above follows the month opened.
          paintSummary();
          heading.focus();
        });
        buttons.push(button);
        cell.appendChild(button);
      } else {
        cell.textContent = name;
      }
      row.appendChild(cell);
      row.appendChild(h.text('td', '', month.minutes > 0 ? formatMinutes(month.minutes) : '—'));
      if (isAux) {
        row.appendChild(h.text('td', '', (month.goalHours || data.monthGoalHours) + ' h'));
      } else if (allowCredit) {
        row.appendChild(h.text('td', '', month.creditMinutes > 0 ? formatMinutes(month.creditMinutes) : '—'));
      }
      rows.appendChild(row);
    });
    table.appendChild(rows);
    if (!isAux) {
      const foot = document.createElement('tfoot');
      const footRow = document.createElement('tr');
      const footName = h.text('th', '', 'Total');
      footName.scope = 'row';
      footRow.appendChild(footName);
      footRow.appendChild(h.text('td', '', formatMinutes(data.totalMinutes)));
      if (allowCredit) {
        footRow.appendChild(h.text('td', '', formatMinutes(data.totalCreditMinutes)));
      }
      foot.appendChild(footRow);
      table.appendChild(foot);
    }
    host.appendChild(h.text('p', 'clm-ops-description', 'Tap a month to see its days.'));
    host.appendChild(scrollRegion('Pioneer hours by month', table));

    let open = null;
    visibleMonths.forEach(function (month) {
      if (monthKey(month) === view.openKey) open = month;
    });
    panel.hidden = open === null;
    const openHeading = open ? paintMonth(panel, open) : null;
    host.appendChild(panel);
    // Back to the day just saved, or to its month's heading once it was removed.
    if (view.focusDay && openHeading) {
      (panel.querySelector('[data-clm-pioneer-change="' + view.focusDay + '"]') || openHeading).focus();
    }
  }

  await load(null);
}

function parseAuxiliaryMonth(raw) {
  if (!isRecord(raw) || !isWhole(raw.year, MIN_YEAR, MAX_YEAR) || !isWhole(raw.month, 1, 12)) {
    throw new Error(AUXILIARY_SHAPE_ERROR);
  }
  return { year: raw.year, month: raw.month };
}

function parseOwnAuxiliaryApplication(raw) {
  if (!isRecord(raw) || typeof raw.id !== 'string' || !OWN_ID_PATTERN.test(raw.id)
    || typeof raw.continuous !== 'boolean' || AUXILIARY_STATUSES.indexOf(raw.status) === -1
    || typeof raw.createdAt !== 'string' || !UTC_TIME_PATTERN.test(raw.createdAt)
    || (raw.resolvedAt !== null && (typeof raw.resolvedAt !== 'string' || !UTC_TIME_PATTERN.test(raw.resolvedAt)))) {
    throw new Error(AUXILIARY_SHAPE_ERROR);
  }
  const month = parseAuxiliaryMonth(raw);
  return {
    id: raw.id,
    year: month.year,
    month: month.month,
    continuous: raw.continuous,
    status: raw.status,
    createdAt: raw.createdAt,
    resolvedAt: raw.resolvedAt,
  };
}

/**
 * GET /auxiliary-pioneer, and the answers to sending and withdrawing (the same form after
 * the change). reason is one of WordPress's four, or null; an application this page cannot
 * read is left out on its own.
 */
export function parseAuxiliaryPioneerForm(raw) {
  if (!isRecord(raw) || raw.contractVersion !== 1 || typeof raw.eligible !== 'boolean'
    || !Array.isArray(raw.openMonths) || raw.openMonths.length > 2
    || typeof raw.applicantName !== 'string' || raw.applicantName.length > 500
    || isoDayNumber(raw.today) === null
    || !Array.isArray(raw.applications) || raw.applications.length > 100) {
    throw new Error(AUXILIARY_SHAPE_ERROR);
  }
  const applications = [];
  raw.applications.forEach(function (entry) {
    try {
      applications.push(parseOwnAuxiliaryApplication(entry));
    } catch {
      // Left out.
    }
  });
  return {
    eligible: raw.eligible,
    reason: !raw.eligible && typeof raw.reason === 'string' && Object.prototype.hasOwnProperty.call(AUXILIARY_REASONS, raw.reason)
      ? raw.reason
      : null,
    openMonths: raw.eligible ? raw.openMonths.map(parseAuxiliaryMonth) : [],
    applicantName: raw.applicantName.trim(),
    today: raw.today,
    applications: applications,
  };
}

/** Why this person cannot apply, in WordPress's words. */
export function auxiliaryReasonText(reason) {
  return Object.prototype.hasOwnProperty.call(AUXILIARY_REASONS, reason)
    ? AUXILIARY_REASONS[reason]
    : 'You cannot apply to auxiliary pioneer now.';
}

export function auxiliaryStatusLabel(status) {
  return Object.prototype.hasOwnProperty.call(AUXILIARY_PIONEER_WORDING.statuses, status)
    ? AUXILIARY_PIONEER_WORDING.statuses[status]
    : '';
}

/** The body POST /auxiliary-pioneer takes, or {error} when the declaration is not ticked or no month is chosen. */
export function buildAuxiliaryPioneerApplication(month, continuous, declared) {
  if (!isRecord(month) || !isWhole(month.year, MIN_YEAR, MAX_YEAR) || !isWhole(month.month, 1, 12)) {
    return { error: 'Choose the month.' };
  }
  if (declared !== true) return { error: AUXILIARY_DECLARATION_REQUIRED };
  return { body: { year: month.year, month: month.month, continuous: continuous === true, declared: true } };
}

/** The day a UTC time falls on for this device, as "13 December 2026". */
function utcTimeDayLabel(value) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  return date.getDate() + ' ' + MONTH_NAMES[date.getMonth()] + ' ' + date.getFullYear();
}

async function renderAuxiliaryPioneer(container, ctx, h) {
  const words = AUXILIARY_PIONEER_WORDING;
  const shell = sectionShell(
    h,
    words.title,
    'Apply to serve as an auxiliary pioneer for a month. The elders answer your application here.'
  );
  container.appendChild(shell.wrap);

  function paint(form) {
    shell.body.innerHTML = '';
    if (!form.eligible) {
      shell.body.appendChild(readOnlyPanel(h, 'You cannot apply', auxiliaryReasonText(form.reason)));
    } else if (form.openMonths.length === 0) {
      const waiting = form.applications.some(function (application) { return application.status === 'open'; });
      shell.body.appendChild(h.text(
        'p',
        'clm-ops-message',
        // Approved already, or applied for too often: WordPress offers no month, and says no more.
        waiting ? 'Your application is waiting for an answer.' : 'There is no month you can apply for right now.'
      ));
    } else {
      shell.body.appendChild(paintForm(form));
    }
    if (form.applications.length > 0) {
      shell.body.appendChild(h.text('h3', 'clm-ops-group-heading', 'Your applications'));
      const list = document.createElement('div');
      list.className = 'clm-ops-list';
      form.applications.forEach(function (application) {
        list.appendChild(paintApplication(application));
      });
      shell.body.appendChild(list);
    }
  }

  function paintForm(form) {
    const box = document.createElement('div');
    box.className = 'clm-ops-card clm-auxiliary-form';
    box.setAttribute('data-clm-auxiliary-form', '1');
    const radios = [];
    if (form.openMonths.length === 1) {
      box.appendChild(h.text('p', 'clm-auxiliary-month', 'Month: ' + periodText(form.openMonths[0].year, form.openMonths[0].month)));
    } else {
      const group = document.createElement('fieldset');
      group.className = 'clm-auxiliary-months';
      group.appendChild(h.text('legend', 'clm-ops-field-label', 'Month'));
      form.openMonths.forEach(function (month, index) {
        const wrap = document.createElement('label');
        wrap.className = 'clm-ops-check';
        const radio = document.createElement('input');
        radio.type = 'radio';
        radio.name = 'clm-auxiliary-month';
        radio.value = String(index);
        wrap.appendChild(radio);
        wrap.appendChild(h.text('span', 'clm-ops-check-label', periodText(month.year, month.month)));
        group.appendChild(wrap);
        radios.push(radio);
      });
      box.appendChild(group);
    }
    const continuous = labeledCheckbox(h, words.continuous, false, true);
    const declared = labeledCheckbox(h, words.declaration, false, true);
    declared.input.required = true;
    box.appendChild(continuous.wrap);
    box.appendChild(declared.wrap);
    if (form.applicantName !== '') box.appendChild(h.text('p', 'clm-ops-card-sub', 'Name: ' + form.applicantName));
    box.appendChild(h.text('p', 'clm-ops-card-sub', 'Date: ' + longDate(form.today)));
    const formError = h.text('p', 'clm-ops-error', '');
    formError.setAttribute('role', 'alert');
    formError.hidden = true;
    box.appendChild(formError);
    const send = document.createElement('button');
    send.type = 'button';
    send.className = 'clm-ops-primary';
    send.textContent = words.send;
    send.setAttribute('data-clm-auxiliary-send', '1');
    send.addEventListener('click', function () {
      formError.hidden = true;
      let chosen = form.openMonths.length === 1 ? form.openMonths[0] : null;
      radios.forEach(function (radio, index) {
        if (radio.checked) chosen = form.openMonths[index];
      });
      const built = buildAuxiliaryPioneerApplication(chosen, continuous.input.checked, declared.input.checked);
      if (built.error) {
        formError.textContent = built.error;
        formError.hidden = false;
        return;
      }
      send.disabled = true;
      ctx.request('POST', '/auxiliary-pioneer', { body: built.body })
        .then(function (raw) {
          if (!sectionIsCurrent(ctx)) return;
          h.showMessage('Application sent. It is waiting for approval.', 'success');
          show(raw);
        })
        .catch(function (err) {
          if (!sectionIsCurrent(ctx)) return;
          send.disabled = false;
          // Someone else's answer, or the week ending, changed what can be sent: show it as it is now.
          if (err && err.status === 409) {
            const reason = plainErrorText(err, 'The application could not be sent.');
            load().then(function () {
              if (sectionIsCurrent(ctx)) shell.showError(new Error(reason));
            });
            return;
          }
          formError.textContent = plainErrorText(err, 'The application could not be sent.');
          formError.hidden = false;
        });
    });
    box.appendChild(send);
    return box;
  }

  function paintApplication(application) {
    const card = document.createElement('div');
    card.className = 'clm-ops-card';
    card.setAttribute('data-clm-auxiliary-application', application.id);
    const monthName = periodText(application.year, application.month);
    card.appendChild(h.text('h4', 'clm-ops-card-title', monthName));
    card.appendChild(h.text('p', 'clm-ops-badge', auxiliaryStatusLabel(application.status)));
    if (application.continuous) card.appendChild(h.text('p', 'clm-ops-card-sub', 'Continuously, until further notice'));
    const sent = utcTimeDayLabel(application.createdAt);
    if (sent !== '') card.appendChild(h.text('p', 'clm-ops-card-sub', 'Sent ' + sent));
    if (application.status === 'open') {
      // The name says which application, and after the first tap that a second one withdraws it.
      const withdrawStatus = h.text('p', 'clm-sr-only', '');
      withdrawStatus.setAttribute('role', 'status');
      const withdraw = confirmButton(words.withdraw, 'Confirm withdraw', function () {
        shell.clearError();
        withdraw.disabled = true;
        ctx.request('POST', '/auxiliary-pioneer/' + encodeURIComponent(application.id) + '/withdraw', { body: {} })
          .then(function (raw) {
            if (!sectionIsCurrent(ctx)) return;
            h.showMessage('Application withdrawn.', 'success');
            show(raw);
          })
          .catch(function (err) {
            if (!sectionIsCurrent(ctx)) return;
            const reason = plainErrorText(err, 'The application could not be withdrawn.');
            if (err && (err.status === 409 || err.status === 404)) {
              // Answered meanwhile: the list shows how.
              load().then(function () {
                if (sectionIsCurrent(ctx)) shell.showError(new Error(reason));
              });
              return;
            }
            withdraw.disabled = false;
            shell.showError(new Error(reason));
          });
      }, auxiliaryWithdrawNames(monthName, withdrawStatus));
      card.appendChild(withdraw);
      card.appendChild(withdrawStatus);
    }
    return card;
  }

  function show(raw) {
    shell.clearError();
    try {
      paint(parseAuxiliaryPioneerForm(raw));
    } catch (err) {
      shell.body.innerHTML = '';
      shell.showError(err);
    }
  }

  function load() {
    shell.clearError();
    shell.body.innerHTML = '';
    shell.body.appendChild(loadingRow(h, 'Loading the application form…'));
    return ctx.request('GET', '/auxiliary-pioneer', {})
      .then(function (raw) {
        if (sectionIsCurrent(ctx)) show(raw);
      })
      .catch(function (err) {
        if (!sectionIsCurrent(ctx)) return;
        shell.body.innerHTML = '';
        shell.showError(new Error(err && err.status === 404
          ? 'Update the WordPress plugin to apply from this web app.'
          : plainErrorText(err, 'The application form could not be loaded.')));
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.textContent = 'Try again';
        retry.addEventListener('click', function () {
          load();
        });
        shell.body.appendChild(retry);
      });
  }

  await load();
}
