package za.org.congregationassistant.ui

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import za.org.congregationassistant.data.AdminOverview
import za.org.congregationassistant.data.AdminOverviewAttendance
import za.org.congregationassistant.data.AdminOverviewReports
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AppRole
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.MobileRequestNotSentException
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleDraft
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.data.assignmentTitle
import za.org.congregationassistant.data.classroomLabel
import za.org.congregationassistant.data.draftMonth
import za.org.congregationassistant.data.draftMonthOf
import za.org.congregationassistant.data.hidesNames
import za.org.congregationassistant.ui.screens.WATCHTOWER_CONDUCTOR_LABEL
import za.org.congregationassistant.ui.screens.fieldServiceSummary
import za.org.congregationassistant.ui.screens.hidesTalkOn
import za.org.congregationassistant.ui.screens.parseScheduleDateOrNull
import za.org.congregationassistant.ui.screens.scheduleWeekStart
import za.org.congregationassistant.ui.screens.supportRoleMeetings
import za.org.congregationassistant.ui.screens.supportTeamSlots
import za.org.congregationassistant.ui.screens.visibleMeetingSlots
import za.org.congregationassistant.ui.screens.visitChairmanAnchor
import za.org.congregationassistant.ui.screens.watchtowerConductorAnchor
import za.org.congregationassistant.ui.screens.wireLabel

// What an administrator's Overview and More screens say, worked out from what the phone already
// holds. Nothing here is a screen, and nothing that is not known comes out as zero.

// ---- GET /overview/admin -------------------------------------------------------------

/** How the last read of GET /overview/admin on this connection ended. */
enum class AdminOverviewRead {
    /** None has ended yet: the numbers are still on their way. */
    NOT_YET,
    ANSWERED,

    /** It could not be read; [AdminOverviewUiState.numbers] are an earlier answer's, if there was one. */
    FAILED,

    /** The WordPress plugin is older and has no such route. */
    OLDER_PLUGIN,
}

/** What the Overview and More say that a change made on this phone can put out of date. */
enum class AdminNumber {
    ATTENDANCE,
    REPORTS,

    /** Publishers' "can't do this part" notices, which wait in Requests. */
    PUBLISHER_NOTICES,

    /** Auxiliary pioneer applications, which wait there too. */
    APPLICATIONS,
    CARD_REQUESTS,

    /** Elders' notices, which wait for the Coordinator or Secretary on the Notice board. */
    NOTICES_TO_APPROVE,
    NOTICE_BOARD,
    HALL_CLEANING,

    /** The days of the next public talk and special event, and the open parts. */
    SCHEDULE,
}

/**
 * The numbers from GET /overview/admin, and which of all those the Overview and More show were
 * changed here since they were read; in memory only, never in the copy saved on the phone.
 */
data class AdminOverviewUiState(
    val numbers: AdminOverview? = null,
    val read: AdminOverviewRead = AdminOverviewRead.NOT_YET,
    /** For a number that was changed here: which change was its last, of all those made here. */
    val changedAt: Map<AdminNumber, Int> = emptyMap(),
    /** For such a number: how many changes had been made when the read was sent whose answer is shown. */
    val answeredAt: Map<AdminNumber, Int> = emptyMap(),
    /** The map card requests are being read again beside everything else, so nothing else says that they are on their way. */
    val cardRequestsReading: Boolean = false,
    /** What was asked for with the phone's other data the last time, and did not come. GET /overview/admin has [read] for that. */
    val missed: Set<AdminNumber> = emptySet(),
) {
    /** How many changes have been made here: a read notes this as it is sent, for [answered]. */
    val changes: Int get() = changedAt.values.maxOrNull() ?: 0

    /** [number] was changed here after the read was sent whose answer the phone has, so what it has is not shown. */
    fun outdated(number: AdminNumber): Boolean = (changedAt[number] ?: 0) > (answeredAt[number] ?: 0)

    /** One change made here, to each of [numbers]. */
    fun changedHere(vararg numbers: AdminNumber): AdminOverviewUiState =
        copy(changedAt = changedAt + numbers.map { it to changes + 1 })

    /**
     * [numbers] are now those of a read that was sent after [sent] changes. One that was under way
     * when a number was changed is no answer for it, also when it comes after a newer one.
     */
    fun answered(sent: Int, vararg numbers: AdminNumber): AdminOverviewUiState = copy(
        answeredAt = answeredAt + numbers.filter(changedAt::containsKey).map { it to sent },
        missed = missed - numbers.toSet(),
    )
}

/**
 * The numbers once a read that was sent after [sent] changes has ended. A refusal takes them
 * away. Any other failure keeps an earlier answer, marked as not read again, and never forgets
 * that the plugin has no such route.
 */
internal fun AdminOverviewUiState.afterRead(result: Result<AdminOverview>, sent: Int = 0): AdminOverviewUiState {
    val failure = result.exceptionOrNull() ?: run {
        val read = result.getOrNull()
        // The list of the notices to approve was read after a change this read was sent before: it knows better.
        if (numbers != null && (answeredAt[AdminNumber.NOTICES_TO_APPROVE] ?: 0) > sent) {
            return copy(numbers = read?.copy(noticesWaiting = numbers.noticesWaiting), read = AdminOverviewRead.ANSWERED)
                .answered(sent, AdminNumber.ATTENDANCE, AdminNumber.REPORTS)
        }
        return copy(numbers = read, read = AdminOverviewRead.ANSWERED)
            .answered(sent, AdminNumber.ATTENDANCE, AdminNumber.REPORTS, AdminNumber.NOTICES_TO_APPROVE)
    }
    return when {
        failure.isMissingRoute() -> copy(numbers = null, read = AdminOverviewRead.OLDER_PLUGIN)
        failure is ApiException && (failure.status == 401 || failure.status == 403) ->
            copy(numbers = null, read = AdminOverviewRead.FAILED)
        read == AdminOverviewRead.OLDER_PLUGIN -> this
        else -> copy(read = AdminOverviewRead.FAILED)
    }
}

/**
 * Whether a change that ended with this error may have been made all the same: WordPress did not
 * answer, or failed on the way. When it refused the change, or the request never left the phone,
 * nothing was changed.
 */
internal fun Throwable.mayHaveBeenSaved(): Boolean = when (this) {
    is ApiException -> status !in 400..499
    is MobileRequestNotSentException, is CredentialDeviceLockedException -> false
    else -> true
}

/** This state with [numbers] as a read brought them that was sent after [sent] changes; without it, one sent just now. */
internal fun AppUiState.withNumbersRead(vararg numbers: AdminNumber, sent: Int = adminOverview.changes): AppUiState =
    copy(adminOverview = adminOverview.answered(sent, *numbers))

/**
 * This state with the numbers of [asked] that a load did not get: More asks for them once more as
 * it opens. One that was not asked for (null) stays as it was. WordPress's own no is an answer: it
 * refused, or its plugin is older and has no such route.
 */
internal fun AppUiState.withNumbersMissed(vararg asked: Pair<AdminNumber, Result<*>?>): AppUiState {
    val answers = asked.filter { it.second != null }
    val missed = answers.filter { (_, result) ->
        val failure = result?.exceptionOrNull()
        failure != null && (failure as? ApiException)?.status !in setOf(401, 403, 404)
    }
    return copy(
        adminOverview = adminOverview.copy(
            missed = adminOverview.missed - answers.map { it.first }.toSet() + missed.map { it.first },
        ),
    )
}

/** The numbers a load has brought, of those that are not in GET /overview/admin. */
internal fun numbersLoaded(schedule: Boolean, hallCleaning: Boolean, cardRequests: Boolean): Array<AdminNumber> = buildList {
    if (schedule) {
        add(AdminNumber.SCHEDULE)
        // Both come with the schedule.
        add(AdminNumber.PUBLISHER_NOTICES)
        add(AdminNumber.APPLICATIONS)
    }
    if (hallCleaning) add(AdminNumber.HALL_CLEANING)
    if (cardRequests) add(AdminNumber.CARD_REQUESTS)
}.toTypedArray()

/**
 * This state once a month of group reports was read by a request sent after [sent] changes. Only
 * beside an older plugin are they counted for the Overview and More (see [reportsProgress]).
 */
internal fun AppUiState.withGroupReportsRead(sent: Int): AppUiState =
    if (adminOverview.read == AdminOverviewRead.OLDER_PLUGIN) withNumbersRead(AdminNumber.REPORTS, sent = sent) else this

/**
 * How many of the due month's field service reports are in, for an account that manages them;
 * null when it does not, or while that is not known. A plugin without GET /overview/admin has the
 * group reports counted here instead, but only while the month loaded is the one now due (last
 * month, by the congregation's [today]), and not another one picked on the Field service page.
 */
internal fun AppUiState.reportsProgress(today: LocalDate): AdminOverviewReports? {
    if (!isAdministratorPhone() || !canViewFieldService(effectiveScopes())) return null
    if (adminOverview.outdated(AdminNumber.REPORTS)) return null
    if (adminOverview.read != AdminOverviewRead.OLDER_PLUGIN) return adminOverview.numbers?.reports
    val due = dueReportsMonth(today)
    val month = fieldService?.takeIf { loadedFieldServicePeriod(this) == due.monthValue to due.year } ?: return null
    val summary = fieldServiceSummary(month.reports)
    return AdminOverviewReports(
        month = due.monthValue,
        year = due.year,
        received = summary.reportedCount,
        expected = summary.activeTotal,
    )
}

/**
 * The meetings whose attendance this administrator phone can still enter; null when it enters
 * none, while that is not known, and from a plugin without GET /overview/admin.
 */
internal fun AppUiState.attendanceToEnter(): AdminOverviewAttendance? =
    adminOverview.numbers?.attendance?.takeIf { entersAttendance() && !adminOverview.outdated(AdminNumber.ATTENDANCE) }

/** Not a hall attendant's or sound operator's phone: WordPress gives those no such number. */
private fun AppUiState.entersAttendance(): Boolean =
    isAdministratorPhone() && attendanceAccess() == AttendanceAccess.FULL && hasAttendanceWriteScope(this)

/**
 * How many map card requests wait for an answer, on a phone that gives it: a territory servant's
 * or one that manages territories. Null on any other phone, and until they have loaded.
 */
internal fun territoryRequestsWaiting(state: AppUiState): Int? {
    if (!state.answersCardRequests() || state.adminOverview.outdated(AdminNumber.CARD_REQUESTS)) return null
    return (state.territoryServant?.requests ?: state.territoryRequests)?.count { it.status == "open" }
}

internal fun AppUiState.answersCardRequests(): Boolean = isTerritoryServant() || hasTerritoryManageScope(this)

/**
 * Whether a full load asked GET /territory-servant and WordPress did not say whether this phone
 * answers map card requests (no connection, the request limit, a server error).
 */
internal fun territoryServantUnanswered(result: Result<TerritoryServantState?>?): Boolean {
    val failure = result?.exceptionOrNull() ?: return false
    return !failure.isMissingRoute() && territoryServantFailure(failure) != TerritoryServantFailure.NOT_SERVANT
}

// ---- Needs you -----------------------------------------------------------------------

/** What can wait for an administrator, in the order it is listed. */
internal enum class AdminNeedKind {
    REQUESTS, CARD_REQUESTS, NOTICES_TO_APPROVE, DRAFTS_TO_PUBLISH, REPORTS_MISSING, ATTENDANCE_TO_ENTER, OPEN_PARTS
}

/** One kind with something waiting; [count] is never zero. */
internal data class AdminNeed(val kind: AdminNeedKind, val count: Int)

/** Whether [AdminNeeds.needs] is all there is. */
internal enum class AdminNeedsKnown {
    /** Every number this phone should have has come. */
    ALL,

    /** One is still on its way. */
    CHECKING,

    /** One could not be loaded. */
    SOME,
}

/** "Needs you": the kinds with something waiting ("3 things to sort out" counts kinds, not items). */
internal data class AdminNeeds(val needs: List<AdminNeed>, val known: AdminNeedsKnown) {
    fun count(kind: AdminNeedKind): Int? = needs.firstOrNull { it.kind == kind }?.count
}

/** The month whose reports are due on the congregation's [today]: last month, from the 1st. */
internal fun dueReportsMonth(today: LocalDate): YearMonth = YearMonth.from(today).minusMonths(1)

/**
 * Whether this account may hide "Reports missing" from its Overview until next month. Not the
 * Secretary: chasing them is that brother's own work. More still says how many are in.
 */
internal fun AppUiState.canHideMissingReports(): Boolean =
    isAdministratorPhone() && profile != null && profile.appRole != AppRole.SECRETARY

/**
 * What waits for this administrator, on the congregation's [today]. A kind this account has
 * nothing to do with is neither listed nor waited for, and so are the missing reports of the
 * month they were hidden for ([reportsHiddenFor]). Open parts are a kind only when the account
 * may do something about one of them.
 */
internal fun adminNeeds(state: AppUiState, today: LocalDate, reportsHiddenFor: YearMonth? = null): AdminNeeds {
    val scopes = state.effectiveScopes()
    val needs = mutableListOf<AdminNeed>()
    val sources = mutableListOf<AdminNeedsKnown>()
    fun need(kind: AdminNeedKind, count: Int?, known: AdminNeedsKnown) {
        if (count != null && count > 0) needs += AdminNeed(kind, count)
        // Answered, but without the number it should have held.
        sources += if (count == null && known == AdminNeedsKnown.ALL) AdminNeedsKnown.SOME else known
    }

    // The app's first load can show its schedule before the rest has been answered.
    if (state.startupLoad) sources += AdminNeedsKnown.CHECKING
    val route = when (state.adminOverview.read) {
        // Nothing is on its way to a phone whose screens were emptied (it has no screen lock).
        AdminOverviewRead.NOT_YET ->
            if (state.connectedDataWiped && state.schedule == null && !state.loading) AdminNeedsKnown.SOME else AdminNeedsKnown.CHECKING
        AdminOverviewRead.FAILED -> AdminNeedsKnown.SOME
        AdminOverviewRead.ANSWERED, AdminOverviewRead.OLDER_PLUGIN -> AdminNeedsKnown.ALL
    }
    // Changed here since the last answer, a number of the route is being read again. Beside an
    // older plugin the reports are counted from their month, which then loads again.
    fun routeKnown(number: AdminNumber): AdminNeedsKnown {
        val reading = when (state.adminOverview.read) {
            AdminOverviewRead.ANSWERED -> true
            AdminOverviewRead.OLDER_PLUGIN -> state.loading || state.fieldServiceLoading
            AdminOverviewRead.NOT_YET, AdminOverviewRead.FAILED -> false
        }
        return if (reading && state.adminOverview.outdated(number)) AdminNeedsKnown.CHECKING else route
    }
    val scheduleKnown = state.scheduleKnown()
    val schedule = state.schedule
    if (canViewSchedule(scopes)) {
        // Who receives requests comes with the schedule, so until then its own state says enough.
        val noticesUnknown = state.publisherNoticesUnknown()
        if (noticesUnknown || state.canSeeRequests()) {
            val known = when {
                // Changed here, and the schedule that is on its way brings the number.
                state.requestsOutdated() && state.loading -> AdminNeedsKnown.CHECKING
                // Whether a schedule without the notices should have had them, the overview's route says.
                noticesUnknown && scheduleKnown == AdminNeedsKnown.ALL -> route
                else -> scheduleKnown
            }
            need(AdminNeedKind.REQUESTS, state.openRequestsCount(), known)
        }
        if (state.applicationsUnknown()) sources += AdminNeedsKnown.SOME
        sources += scheduleKnown
    }
    val cardRequestsReading = state.loading || state.adminOverview.cardRequestsReading
    if (state.answersCardRequests()) {
        val waiting = territoryRequestsWaiting(state)
        // After a change the list is read again before the next one can be made.
        val reading = cardRequestsReading || state.territoryActionSaving
        need(AdminNeedKind.CARD_REQUESTS, waiting, if (waiting == null && reading) AdminNeedsKnown.CHECKING else AdminNeedsKnown.ALL)
    }
    if (state.territoryServantUnanswered) sources += if (cardRequestsReading) AdminNeedsKnown.CHECKING else AdminNeedsKnown.SOME

    // Not from an older plugin, which has no such notices, nor anything about them for other administrators.
    if (state.approvesNotices() && state.adminOverview.read != AdminOverviewRead.OLDER_PLUGIN) {
        need(AdminNeedKind.NOTICES_TO_APPROVE, state.noticesToApprove(), routeKnown(AdminNumber.NOTICES_TO_APPROVE))
    }

    // Names that wait to be published for a meeting that is near; an older plugin has none.
    if (canViewSchedule(scopes) && schedule?.drafts != null) {
        need(AdminNeedKind.DRAFTS_TO_PUBLISH, schedule.urgentDrafts(today).sumOf(ScheduleDraft::waiting), scheduleKnown)
    }

    // Only an account that may hide them wrote that month down, so one whose role is not known yet keeps them hidden.
    val reportsHidden = reportsHiddenFor == dueReportsMonth(today) && state.profile?.appRole != AppRole.SECRETARY
    if (canViewFieldService(scopes) && !reportsHidden) {
        need(AdminNeedKind.REPORTS_MISSING, state.reportsProgress(today)?.missing, routeKnown(AdminNumber.REPORTS))
    }
    if (state.entersAttendance() && state.adminOverview.read != AdminOverviewRead.OLDER_PLUGIN) {
        val attendance = state.attendanceToEnter()
        val known = routeKnown(AdminNumber.ATTENDANCE)
        // An account that enters attendance without the administrator's own scopes may be refused
        // by WordPress all the same; then it has no such number, and none is missing.
        val expected = canViewAttendance(scopes) && ATTENDANCE_WRITE_SCOPE in scopes
        if (attendance != null || expected || known != AdminNeedsKnown.ALL) {
            need(AdminNeedKind.ATTENDANCE_TO_ENTER, attendance?.toEnter, known)
        }
    }

    if (canViewSchedule(scopes)) {
        val cards = schedule?.let { meetingCards(it, today) }
        need(AdminNeedKind.OPEN_PARTS, cards?.let { if (it.needsYou) it.openParts else 0 }, scheduleKnown)
    }
    return AdminNeeds(
        needs = needs,
        known = when {
            AdminNeedsKnown.CHECKING in sources -> AdminNeedsKnown.CHECKING
            AdminNeedsKnown.SOME in sources -> AdminNeedsKnown.SOME
            else -> AdminNeedsKnown.ALL
        },
    )
}

/**
 * This state, remembering while a load runs whether it began from a schedule that was up to date
 * ([AppUiState.scheduleOutOfDate]). Every load and save says at once that it is loading and that
 * the data is not fresh, so without this a refresh after a failed load looks like any other one.
 */
internal fun AppUiState.withScheduleStanding(): AppUiState =
    if (loading || scheduleOutOfDate == !adminDataFresh) this else copy(scheduleOutOfDate = !adminDataFresh)

/** The schedule is the one just read, or was until the load now running began: not the saved copy, nor one the last load could not read again. */
private fun AppUiState.scheduleUpToDate(): Boolean =
    schedule != null && savedScheduleAt == null && (adminDataFresh || (loading && !scheduleOutOfDate))

/**
 * Whether the schedule on the phone can be gone by. The copy saved on the phone and one that the
 * last load could not read again, or that was changed here and is not being read again, show what
 * they hold, but do not say that nothing else waits.
 */
private fun AppUiState.scheduleKnown(): AdminNeedsKnown = when {
    scheduleUpToDate() && (loading || !adminOverview.outdated(AdminNumber.SCHEDULE)) -> AdminNeedsKnown.ALL
    loading || savedCopyPending -> AdminNeedsKnown.CHECKING
    else -> AdminNeedsKnown.SOME
}

/** This account answers auxiliary pioneer applications, and WordPress has not said how many wait. */
private fun AppUiState.applicationsUnknown(): Boolean =
    schedule != null && canDecideAuxiliaryPioneer() &&
        schedule.auxiliaryPioneerOpenCount == null && auxiliaryApplications?.applications == null

// ---- The meeting cards ----------------------------------------------------------------

internal const val MIDWEEK_MEETING = "midweek"
internal const val WEEKEND_MEETING = "weekend"

/** Whose week [MeetingCards] shows: this one, or the next once both its meetings are over. */
internal enum class MeetingCardsWeek { THIS, NEXT }

/** The meetings of one week that are still to come, and what is open in them. */
internal data class MeetingCards(
    val week: MeetingCardsWeek,
    val cards: List<MeetingCard>,
    /** The weekend has no public talk yet, and this account can add it. */
    val canAddTalk: Boolean,
) {
    /** The open parts of the cards: a duty open at both meetings once, and a talk still to be added. */
    val openParts: Int
        get() = cards.flatMap(MeetingCard::openParts).distinctBy(OpenPart::id).size + if (canAddTalk) 1 else 0

    /** Whether this account may do something about at least one of them. */
    val needsYou: Boolean
        get() = canAddTalk || cards.any { card -> card.openParts.any(OpenPart::canChange) }
}

/** What a card says besides its open parts. */
internal enum class MeetingCardNote {
    /** This meeting is cancelled; nothing in it is open. */
    CANCELLED,

    /** The midweek programme has no parts yet. */
    NO_PROGRAMME,

    /** The weekend has no public talk. */
    NO_TALK,

    /** Whether it has one this account is not told: its month is not published, and it plans no schedule. */
    TALK_NOT_PUBLISHED,
}

internal data class MeetingCard(
    /** [MIDWEEK_MEETING] or [WEEKEND_MEETING], as the screens' meetingLabel takes it. */
    val meeting: String,
    val date: LocalDate,
    /** Null for a meeting with its programme or talk. With a note, open support duties are still listed. */
    val note: MeetingCardNote?,
    /** The visiting public speaker's name, once it is known. */
    val visitingSpeaker: String?,
    /** What someone can't do first, then what nobody has; each in the programme's order, then support duties by name. */
    val openParts: List<OpenPart>,
)

internal enum class OpenPartState { CANT_DO, EMPTY }

/** A part or support duty that still needs somebody. */
internal data class OpenPart(
    /** The same for a duty that is open at both meetings. */
    val id: String,
    val label: String,
    val state: OpenPartState,
    /** Who can't do it, never why; null when nobody has the part. */
    val person: String?,
    /**
     * Whether this account may choose someone, as WordPress said with the schedule. The button
     * needs fresh data and the phone's scope as well: see [canChooseFor].
     */
    val canChange: Boolean,
    /** A duty of both meetings that is open at both cards' meetings: one choice fills both. */
    val bothMeetings: Boolean,
    val target: OpenPartTarget,
    /**
     * The day of the week's other meeting, when choosing somebody changes that one too although
     * the duty is not open there. Said wherever the button is: see openPartAlsoChanges.
     */
    val alsoChanges: LocalDate? = null,
)

/** What the view model's begin…Swap takes, to choose somebody for an [OpenPart]. */
internal sealed interface OpenPartTarget {
    /** The mobile scope the change needs. */
    val scope: String

    data class Part(val part: MeetingPart, val slot: AssignmentSlot) : OpenPartTarget {
        override val scope: String get() = "schedule:swap"
    }

    data class Support(val week: MeetingWeek, val assignment: SupportAssignment) : OpenPartTarget {
        override val scope: String get() = "support-roster:swap"
    }

    /** [role] is speaker, chairman or watchtower_reader. */
    data class Talk(val talk: PublicTalk, val role: String) : OpenPartTarget {
        override val scope: String get() = "public-talks:swap"
    }

    /** The chairman of the circuit overseer's own talk, chosen as that talk is added. */
    data class VisitTalk(val weekend: WeekendMeeting) : OpenPartTarget {
        override val scope: String get() = "public-talks:swap"
    }

    /** Who conducts the Watchtower study that weekend. */
    data class Conductor(val weekend: WeekendMeeting) : OpenPartTarget {
        override val scope: String get() = "public-talks:swap"
    }
}

/**
 * Whether [part] gets its Choose or Replace button on this phone; a saved copy has none. It stays
 * while a load reads the schedule again, so the rows do not jump at every refresh or choice, but
 * it can't be pressed then.
 */
internal fun AppUiState.canChooseFor(part: OpenPart): Boolean =
    part.canChange && part.target.scope in effectiveScopes() && canUseMobileAdminChanges(schedule) && scheduleUpToDate()

/**
 * This week's meetings on or after the congregation's [today], or next week's once both are over,
 * with what is open in each. The rules, and worked cases that the web app is tested with too, are
 * in contracts/fixtures/mobile-overview-meeting-cards-v1.json. Null when the schedule does not
 * reach that week or does not say when its meetings are.
 */
internal fun meetingCards(schedule: Schedule, today: LocalDate): MeetingCards? {
    val monday = scheduleWeekStart(today)
    val left = schedule.meetingsOf(monday)?.filter { it.date >= today } ?: return null
    if (left.isNotEmpty()) return schedule.cardsOf(MeetingCardsWeek.THIS, left)
    return schedule.meetingsOf(monday.plusWeeks(1))?.let { schedule.cardsOf(MeetingCardsWeek.NEXT, it) }
}

/** One meeting of a week; [week] is null for a week WordPress has not stored. */
private data class DatedMeeting(
    val meeting: String,
    val date: LocalDate,
    val week: MeetingWeek?,
    val cancelled: Boolean,
    val circuitVisit: Boolean,
)

/** From a plugin that does not say what an event cancels: these two cancel both meetings of the week. */
private val EVENTS_WITHOUT_MEETINGS = setOf(SpecialEventType.ASSEMBLY, SpecialEventType.CONVENTION)

private fun Schedule.meetingsOf(monday: LocalDate): List<DatedMeeting>? {
    val sunday = monday.plusDays(6)
    // Weeks past the loaded dates are unknown, not empty: an old saved copy can end before today.
    val first = parseScheduleDateOrNull(from) ?: return null
    val last = parseScheduleDateOrNull(to) ?: return null
    if (first > monday || last < sunday) return null
    fun inWeek(value: String): Boolean = parseScheduleDateOrNull(value)?.let { it in monday..sunday } == true
    val week = weeks.firstOrNull { inWeek(it.weekendDate) } ?: weeks.firstOrNull { inWeek(it.meetingDate) }
    // A stored week says both of these itself; for one that is not stored only its events do.
    fun cancelled(meeting: String): Boolean = week?.cancels(meeting) ?: specialEvents.any { event ->
        val start = parseScheduleDateOrNull(event.startDate)
        val end = parseScheduleDateOrNull(event.endDate)
        val cancels = (if (meeting == WEEKEND_MEETING) event.cancelsWeekend else event.cancelsMidweek)
            ?: (event.type in EVENTS_WITHOUT_MEETINGS)
        cancels && start != null && end != null && start <= sunday && end >= monday
    }
    val circuitVisit = week?.circuitVisit
        ?: specialEvents.any { it.type == SpecialEventType.CIRCUIT_VISIT && inWeek(it.startDate) }
    fun dated(meeting: String, stored: String?, day: String): DatedMeeting? {
        val date = stored?.let(::parseScheduleDateOrNull)
            ?: DayOfWeek.entries.firstOrNull { it.name.equals(day, ignoreCase = true) }?.let { monday.plusDays(it.value - 1L) }
            ?: return null
        return DatedMeeting(meeting, date, week, cancelled(meeting), circuitVisit)
    }
    return listOf(
        dated(MIDWEEK_MEETING, week?.meetingDate, terminology.midweekMeetingDay) ?: return null,
        dated(WEEKEND_MEETING, week?.weekendDate, terminology.weekendMeetingDay) ?: return null,
    )
}

private fun Schedule.cardsOf(week: MeetingCardsWeek, meetings: List<DatedMeeting>): MeetingCards {
    val cards = meetings.map { if (it.meeting == WEEKEND_MEETING) weekendCard(it) else midweekCard(it) }
        // An empty place that is only not published yet needs nobody.
        .map { card -> card.copy(openParts = card.openParts.filterNot(::isNotPublished)) }
    // An id is on both cards only for a support duty that is open at both meetings.
    val shared = cards.flatMap(MeetingCard::openParts).groupingBy(OpenPart::id).eachCount().filterValues { it > 1 }.keys
    return MeetingCards(
        week = week,
        cards = cards.map { card ->
            card.copy(
                openParts = card.openParts.map { part ->
                    if (part.id in shared) part.copy(bothMeetings = true) else part.copy(alsoChanges = alsoChanges(part, card, cards))
                },
            )
        },
        // A congregation that keeps no talks here has no talk "missing".
        canAddTalk = canManagePublicTalks && cards.any { it.note == MeetingCardNote.NO_TALK } && publicTalks.any(PublicTalk::isGiven),
    )
}

/** Whether [part] is only empty because its month is not published: an account that plans no schedule is not sent who has it. */
private fun Schedule.isNotPublished(part: OpenPart): Boolean = part.state == OpenPartState.EMPTY && when (val target = part.target) {
    is OpenPartTarget.Part -> weeks.firstOrNull { week -> week.parts.any { it.id == target.part.id } }
        ?.let { hidesNames(DraftKind.MIDWEEK, it.draftMonth) } == true
    is OpenPartTarget.Support -> hidesNames(DraftKind.SUPPORT, target.week.draftMonth)
    is OpenPartTarget.Talk -> when (target.role) {
        "speaker" -> DraftTalkRole.SPEAKER
        "chairman" -> DraftTalkRole.CHAIRMAN
        else -> DraftTalkRole.WATCHTOWER_READER
    } in target.talk.notPublished
    is OpenPartTarget.VisitTalk -> hidesNames(DraftKind.PUBLIC_TALKS, parseScheduleDateOrNull(target.weekend.date)?.let(::draftMonthOf))
    // WordPress itself says that one is needed.
    is OpenPartTarget.Conductor -> false
}

/** The day of the other card's meeting, when [part] is a duty of both, that meeting is held and somebody already has it there. */
private fun Schedule.alsoChanges(part: OpenPart, card: MeetingCard, cards: List<MeetingCard>): LocalDate? {
    val duty = (part.target as? OpenPartTarget.Support)?.takeIf { part.canChange } ?: return null
    val meetings = supportRoles[duty.assignment.role]?.let { supportRoleMeetings(it.meetingScope) }.orEmpty()
    return cards.firstOrNull {
        it.meeting != card.meeting && it.meeting in meetings && it.note != MeetingCardNote.CANCELLED
    }?.date
}

private fun PublicTalk.isGiven(): Boolean = status != "cancelled"

private fun cancelledCard(meeting: DatedMeeting) = MeetingCard(
    meeting = meeting.meeting,
    date = meeting.date,
    note = MeetingCardNote.CANCELLED,
    visitingSpeaker = null,
    openParts = emptyList(),
)

private fun meetingCard(
    meeting: DatedMeeting,
    openParts: List<OpenPart>,
    note: MeetingCardNote?,
    visitingSpeaker: String? = null,
) = MeetingCard(
    meeting = meeting.meeting,
    date = meeting.date,
    note = note,
    visitingSpeaker = visitingSpeaker,
    // A stable sort: each group keeps the programme's order.
    openParts = openParts.sortedBy { it.state },
)

private fun Schedule.midweekCard(meeting: DatedMeeting): MeetingCard {
    val week = meeting.week
    if (meeting.cancelled) return cancelledCard(meeting)
    val parts = week?.parts.orEmpty().filterNot(MeetingPart::delegated).flatMap { part ->
        visibleMeetingSlots(part)
            .filterNot { it.actionReasonCode in SLOT_REASONS_NOT_TO_FILL }
            .mapNotNull { slot -> openSlot(part, slot) }
    }
    return meetingCard(
        meeting = meeting,
        openParts = parts + openSupportDuties(meeting),
        note = MeetingCardNote.NO_PROGRAMME.takeIf { week?.parts.isNullOrEmpty() },
    )
}

/** The chairman again on the opening and concluding comments, and a classroom no longer used. */
private val SLOT_REASONS_NOT_TO_FILL = setOf("derived_assignment", "assignment_read_only")

private fun Schedule.openSlot(part: MeetingPart, slot: AssignmentSlot): OpenPart? = openPartOrNull(
    id = "part:${part.id}:${slot.classroom}:${slot.role}",
    label = openSlotLabel(part, slot),
    taken = slot.assignment != null,
    notice = slot.assignment?.let { noticeFor("meeting:${it.id}") },
    canChange = slot.canChange,
    target = OpenPartTarget.Part(part, slot),
)

/**
 * The part's title, with the role when it has more than one and the room when it is not the main
 * hall. The dialog that chooses somebody for it is headed with the same words.
 */
internal fun openSlotLabel(part: MeetingPart, slot: AssignmentSlot): String {
    val roles = part.assignmentSlots.map(AssignmentSlot::role).filterNot { it == "counselor" }.distinct()
    val role = if (slot.role != "counselor" && roles.size > 1) ", ${wireLabel(slot.role)}" else ""
    val room = if (slot.classroom == "main") "" else " (${classroomLabel(slot.classroom)})"
    return assignmentTitle(slot.role, part.title) + role + room
}

private fun Schedule.weekendCard(meeting: DatedMeeting): MeetingCard {
    if (meeting.cancelled) return cancelledCard(meeting)
    val monday = scheduleWeekStart(meeting.date)
    // By its week, not its day: a talk can still be dated on the day the meeting used to be.
    val talks = publicTalks.filter { talk ->
        talk.isGiven() && parseScheduleDateOrNull(talk.date)?.let { it in monday..monday.plusDays(6) } == true
    }
    val weekend = weekends.firstOrNull { entry -> parseScheduleDateOrNull(entry.date)?.let { it in monday..monday.plusDays(6) } == true }
    val visit = weekend?.circuitVisit
    return meetingCard(
        meeting = meeting,
        openParts = talks.flatMap { openTalkRoles(it, meeting.circuitVisit) } +
            // Not in a congregation that keeps no talks here, where none is "missing" either.
            listOfNotNull(weekend?.takeIf { visit != null && talks.isEmpty() && publicTalks.any(PublicTalk::isGiven) }?.let(::emptyVisitChairman)) +
            listOfNotNull(weekend?.let(::openConductor)) +
            openSupportDuties(meeting),
        // The circuit overseer gives the talk of his visit, so none is missing.
        note = when {
            talks.isNotEmpty() || visit != null -> null
            hidesTalkOn(meeting.date.toString()) -> MeetingCardNote.TALK_NOT_PUBLISHED
            else -> MeetingCardNote.NO_TALK
        },
        // His name from Special events, also where his own talk is entered as "Circuit overseer".
        visitingSpeaker = visit?.overseerName
            ?: talks.firstOrNull { !it.isLocal && !it.displacedByVisit && it.speakerName.isNotBlank() }?.speakerName,
    )
}

/** His talk is there without being entered, but its chairman is still to be chosen. */
private fun Schedule.emptyVisitChairman(weekend: WeekendMeeting): OpenPart? = openPartOrNull(
    id = visitChairmanAnchor(weekend.date),
    label = "Chairman",
    taken = false,
    notice = null,
    canChange = canManagePublicTalks,
    target = OpenPartTarget.VisitTalk(weekend),
)

/** The Watchtower conductor, when one is needed; nothing while the congregation has no conductor. */
private fun Schedule.openConductor(weekend: WeekendMeeting): OpenPart? = weekend.conductor?.let { conductor ->
    val id = watchtowerConductorAnchor(weekend.date)
    openPartOrNull(
        id = id,
        label = WATCHTOWER_CONDUCTOR_LABEL,
        taken = !conductor.needed,
        notice = noticeFor(id),
        canChange = canManagePublicTalks && conductor.version != null,
        target = OpenPartTarget.Conductor(weekend),
    )
}

private fun Schedule.openTalkRoles(talk: PublicTalk, circuitVisit: Boolean): List<OpenPart> {
    fun role(role: String, label: String, participantId: String?, name: String?, canChoose: Boolean = true): OpenPart? = openPartOrNull(
        id = "talk:${talk.id}:$role",
        label = label,
        taken = !participantId.isNullOrBlank() || !name.isNullOrBlank(),
        notice = noticeFor("talk:${talk.id}:$role"),
        canChange = canChoose && canManagePublicTalks && talk.actionStateValid,
        target = OpenPartTarget.Talk(talk, role),
    )
    val reader = role("watchtower_reader", "Watchtower reader", talk.watchtowerReaderParticipantId, talk.watchtowerReaderName)
    return listOfNotNull(
        // A visiting speaker is not chosen from this congregation; nor is the circuit overseer, who
        // speaks instead of the one whose talk has to be moved.
        role("speaker", "Speaker", talk.speakerParticipantId, talk.speakerName, canChoose = talk.isLocal).takeUnless { talk.displacedByVisit },
        role("chairman", "Chairman", talk.chairmanParticipantId, talk.chairmanName),
        // The circuit overseer's visit has its Watchtower study without a reader; one who is named and can't do it is still open.
        reader.takeUnless { circuitVisit && it?.state == OpenPartState.EMPTY },
    )
}

/** The open ones of the meeting's support duties that are switched on, by name. A week that is not stored has none. */
private fun Schedule.openSupportDuties(meeting: DatedMeeting): List<OpenPart> {
    val week = meeting.week ?: return emptyList()
    return supportTeamSlots(week, supportRoles, includeEmpty = true)
        .mapNotNull { assignment -> supportRoles[assignment.role]?.let { assignment to it } }
        .filter { (_, duty) -> duty.enabled && meeting.meeting in supportRoleMeetings(duty.meetingScope) }
        .sortedWith(compareBy({ (_, duty) -> duty.label.lowercase(Locale.ROOT) }, { (assignment, _) -> assignment.role }))
        .mapNotNull { (assignment, duty) ->
            openPartOrNull(
                id = "support:${assignment.role}",
                label = duty.label,
                taken = assignment.participantId.isNotEmpty(),
                notice = noticeFor("support:${assignment.id}:${meeting.meeting}"),
                canChange = week.effectiveSupportPolicy.canEdit && assignment.roleEnabled,
                target = OpenPartTarget.Support(week, assignment),
            )
        }
}

/** The part when nobody has it, or whoever has it can't do it; null when it is filled. */
private fun openPartOrNull(
    id: String,
    label: String,
    taken: Boolean,
    notice: PublisherNotice?,
    canChange: Boolean,
    target: OpenPartTarget,
): OpenPart? {
    val state = when {
        !taken -> OpenPartState.EMPTY
        notice != null -> OpenPartState.CANT_DO
        else -> return null
    }
    return OpenPart(
        id = id,
        label = label,
        state = state,
        person = notice?.participantName?.takeIf { state == OpenPartState.CANT_DO },
        canChange = canChange,
        bothMeetings = false,
        target = target,
    )
}

/** The open "can't do this part" notice about [target]; an account is sent only those of the parts it schedules. */
private fun Schedule.noticeFor(target: String): PublisherNotice? = publisherNotices?.firstOrNull { it.target == target }
