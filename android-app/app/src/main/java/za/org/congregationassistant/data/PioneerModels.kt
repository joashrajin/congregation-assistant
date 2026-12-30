package za.org.congregationassistant.data

import java.time.LocalDate

/**
 * A kind of approved assignment credit hours are for, with the words WordPress shows for it.
 * WordPress owns the list and its order (Pioneer_Hours::CREDIT_KINDS).
 */
data class PioneerCreditKind(
    /** A short lowercase token, such as "ldc". */
    val kind: String,
    val label: String,
)

/** The kind every list ends with, and the one a kind this app does not know is shown as. */
internal const val PIONEER_OTHER_CREDIT_KIND = "other"

/** What a kind this app does not know (a newer plugin) is shown as: the fixture's wording.unknownCreditKind. */
internal const val PIONEER_UNKNOWN_CREDIT_KIND_LABEL = "Other approved assignment"

/**
 * The app's own copy of WordPress's labels, by kind (the fixture's wording.creditKinds), for an
 * answer that carries no creditKinds list.
 */
internal val PIONEER_CREDIT_KIND_LABELS: Map<String, String> = mapOf(
    "ldc" to "LDC (construction or maintenance)",
    "bethel" to "Bethel service",
    "assembly" to "Assembly or convention work",
    "school" to "Theocratic school",
    "hlc" to "Hospital Liaison Committee",
    PIONEER_OTHER_CREDIT_KIND to PIONEER_UNKNOWN_CREDIT_KIND_LABEL,
)

/** The kinds in WordPress's display order with the app's own labels. */
internal val DEFAULT_PIONEER_CREDIT_KINDS: List<PioneerCreditKind> = PIONEER_CREDIT_KINDS.map { kind ->
    PioneerCreditKind(kind, PIONEER_CREDIT_KIND_LABELS[kind] ?: PIONEER_UNKNOWN_CREDIT_KIND_LABEL)
}

/** One day in a pioneer's own log. Times are whole minutes, as WordPress keeps them. */
data class PioneerHoursEntry(
    val date: LocalDate,
    val minutes: Int,
    val creditMinutes: Int,
    /** Empty when none was typed. */
    val note: String,
    /**
     * The approved assignment the credit time was for, as WordPress sent it; null without
     * credit time. It may be a kind this app does not list: see [PioneerHoursYear.creditKindOf].
     */
    val creditKind: String? = null,
)

internal const val PIONEER_HOURS_MODE_REGULAR = "regular"
internal const val PIONEER_HOURS_MODE_AUXILIARY = "auxiliary"

/** A special pioneer's or field missionary's log: totals only, no goal of any kind. */
internal const val PIONEER_HOURS_MODE_TOTALS = "totals"

/** One calendar month of the log with its totals, as WordPress added them up. */
data class PioneerHoursMonth(
    val year: Int,
    val month: Int,
    val minutes: Int,
    val creditMinutes: Int,
    /** In date order. */
    val entries: List<PioneerHoursEntry>,
    /** Whether the publisher may log hours in this month (always true for regular pioneers). */
    val approved: Boolean = true,
    /**
     * The monthly hour goal (15 or 30) chosen for an auxiliary pioneer month, approved or
     * read-only; null otherwise.
     */
    val goalHours: Int? = null,
    /**
     * An auxiliary pioneer's month that is no longer approved but still holds his own hours:
     * they can be read and removed, and nothing can be added or changed. Never true for an
     * approved month.
     */
    val readOnly: Boolean = false,
)

/**
 * GET /pioneer-hours (plugin 0.1.240; auxiliary pioneers since 0.1.269): one service year
 * (1 September to 31 August) of the phone's own publisher's hours. Nobody else reads it:
 * no administrator, group leader or WordPress screen.
 */
data class PioneerHoursYear(
    /** The service year shown: year N runs from 1 September N-1 to 31 August N. */
    val serviceYear: Int,
    /** The current service year, then the previous one: the only two that can be asked for. */
    val serviceYears: List<Int>,
    /** Yearly hour goal (600) for regular pioneers; null for everyone else. */
    val yearGoalHours: Int?,
    /** 0 for a log without a goal ([isTotalsOnly]). */
    val monthGoalHours: Int,
    /** The congregation's date; later days cannot be saved. */
    val today: LocalDate,
    /** Twelve months, September first. */
    val months: List<PioneerHoursMonth>,
    val totalMinutes: Int,
    val totalCreditMinutes: Int,
    /**
     * The assignments credit hours can be for, in the order to offer them. WordPress sends
     * them; an answer without the list gets the app's own copy.
     */
    val creditKinds: List<PioneerCreditKind> = DEFAULT_PIONEER_CREDIT_KINDS,
    /**
     * The most credit time, in hours, all days of one calendar month may hold together (55).
     * Null when WordPress sent none (an older plugin): the app then checks nothing and shows
     * no hint, and WordPress decides.
     */
    val monthCreditLimitHours: Int? = null,
    /** "regular", "auxiliary" or "totals". A regular pioneer's answer leaves it out. */
    val mode: String = PIONEER_HOURS_MODE_REGULAR,
    /** Whether credit hours are allowed (false for auxiliary pioneers only). */
    val allowCredit: Boolean = true,
    /** Selectable per-month hour goals (e.g. [30, 15]) for auxiliary pioneers; empty otherwise. */
    val monthGoalOptions: List<Int> = emptyList(),
)

/** Whether this log is an auxiliary pioneer's (no yearly goal, time in the ministry only). */
internal val PioneerHoursYear.isAuxiliary: Boolean
    get() = mode == PIONEER_HOURS_MODE_AUXILIARY || (yearGoalHours == null && !isTotalsOnly)

/** Whether this log has no goal, only totals: a special pioneer's or a field missionary's. */
internal val PioneerHoursYear.isTotalsOnly: Boolean
    get() = mode == PIONEER_HOURS_MODE_TOTALS

/**
 * The months the Pioneer hours screen shows: all twelve, except that for an auxiliary
 * pioneer the approved months and the read-only ones (no longer approved, own hours kept).
 */
internal val PioneerHoursYear.shownMonths: List<PioneerHoursMonth>
    get() = if (isAuxiliary) months.filter { it.approved || it.readOnly } else months

/** Whether hours can be added or changed in [month]: always, except that an auxiliary pioneer's must be approved. */
internal fun PioneerHoursYear.canEnterIn(month: PioneerHoursMonth): Boolean = !isAuxiliary || month.approved

/** The active monthly hour goal for [month]: its saved goalHours or the year's default [monthGoalHours]. */
internal fun PioneerHoursYear.monthGoalHoursFor(month: PioneerHoursMonth): Int =
    month.goalHours ?: monthGoalHours

/**
 * The kind [entry]'s credit time counts under on this screen: its own when the list offers it,
 * "other" for one this app is not told about (a newer plugin), null without credit time or
 * when WordPress sent no kind.
 */
internal fun PioneerHoursYear.creditKindOf(entry: PioneerHoursEntry): String? = knownCreditKind(entry.creditKind)

/** [kind] when the list offers it, "other" for any other kind, null for none. */
internal fun PioneerHoursYear.knownCreditKind(kind: String?): String? = when {
    kind == null -> null
    creditKinds.any { it.kind == kind } -> kind
    else -> PIONEER_OTHER_CREDIT_KIND
}

/** The words for a kind; one that is not listed, or none, reads "Other approved assignment". */
internal fun PioneerHoursYear.creditKindLabel(kind: String?): String =
    creditKinds.firstOrNull { it.kind == knownCreditKind(kind) }?.label ?: PIONEER_UNKNOWN_CREDIT_KIND_LABEL

/** What PUT and DELETE /pioneer-hours/{date} answer: the changed month and its service year's totals. */
data class PioneerHoursChange(
    val serviceYear: Int,
    /** The congregation's date when WordPress answered; it replaces the one the screen held. */
    val today: LocalDate,
    val month: PioneerHoursMonth,
    val totalMinutes: Int,
    val totalCreditMinutes: Int,
)

/** What POST /pioneer-hours/carry-forward answers: the carried minutes, target date, and changed month. */
data class PioneerHoursCarryForward(
    val carriedMinutes: Int,
    val targetDate: LocalDate,
    val change: PioneerHoursChange,
)

/** One day as the phone sends it. A day has one entry: saving it again replaces it. */
data class PioneerHoursInput(
    val date: LocalDate,
    val minutes: Int,
    val creditMinutes: Int,
    val note: String,
    /** The approved assignment the credit time was for; null exactly when there is no credit time. */
    val creditKind: String? = null,
)

/** A month an application can be sent for. WordPress decides which are open. */
data class AuxiliaryPioneerMonth(
    val year: Int,
    val month: Int,
)

/** One of the publisher's own applications for auxiliary pioneer service. */
data class AuxiliaryPioneerApplication(
    val id: String,
    val year: Int,
    val month: Int,
    /** He asked to serve continuously until further notice. */
    val continuous: Boolean,
    /** open, approved, declined or withdrawn. */
    val status: String,
    /** ISO 8601 UTC ("2030-01-07T09:00:00Z"). */
    val createdAt: String,
    val resolvedAt: String?,
)

/**
 * GET /auxiliary-pioneer (plugin 0.1.240): whether this phone's publisher may apply, for which
 * months, and the applications he sent for last month and later.
 */
data class AuxiliaryPioneerForm(
    val eligible: Boolean,
    /** Why not, when [eligible] is false: not_active, not_baptized, already_pioneer or already_continuous. */
    val reason: String?,
    val openMonths: List<AuxiliaryPioneerMonth>,
    val applicantName: String,
    /** The congregation's date, shown on the form. */
    val today: LocalDate,
    /** Latest month first. */
    val applications: List<AuxiliaryPioneerApplication>,
)

/** An application as the Coordinator, Secretary or Service Overseer sees it in Requests. */
data class AuxiliaryPioneerRequest(
    val id: String,
    val participantId: String,
    val displayName: String,
    /** Empty when the publisher is in no group. */
    val groupName: String,
    val year: Int,
    val month: Int,
    val continuous: Boolean,
    val createdAt: String,
    /** approved or declined once answered; null while it waits. */
    val status: String? = null,
    val resolvedAt: String? = null,
    /** Who answered it, when WordPress still knows the account. */
    val resolvedByName: String? = null,
    /**
     * A waiting application of the publisher linked to this phone's own account: another
     * approver must answer it, so it shows that sentence instead of the two buttons.
     */
    val own: Boolean = false,
)

/** GET /auxiliary-pioneer/applications: those waiting, oldest first, and those answered lately. */
data class AuxiliaryPioneerApplications(
    /** How many days an answered application stays in [recent]. */
    val recentDays: Int,
    val open: List<AuxiliaryPioneerRequest>,
    val recent: List<AuxiliaryPioneerRequest>,
)

/** What approving or declining answers: the lists after it, and the application answered. */
data class AuxiliaryPioneerDecision(
    val applications: AuxiliaryPioneerApplications,
    val application: AuxiliaryPioneerRequest?,
    /**
     * Only for an approved application that asked for continuous service and whose month has
     * started: whether WordPress could tick "Continuous auxiliary pioneer" on the publisher's
     * record. Null otherwise.
     */
    val continuousSet: Boolean?,
    /**
     * The approved month has not started: nothing is ticked now. WordPress ticks "Continuous
     * auxiliary pioneer" on the record when that month starts. Never together with [continuousSet].
     */
    val continuousPending: Boolean = false,
)
