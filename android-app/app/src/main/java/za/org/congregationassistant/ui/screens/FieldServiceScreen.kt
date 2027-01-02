package za.org.congregationassistant.ui.screens

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import java.math.BigDecimal
import java.time.LocalDate
import java.time.Month
import java.time.YearMonth
import java.time.format.TextStyle
import java.util.Locale
import za.org.congregationassistant.R
import za.org.congregationassistant.data.CreditHoursInput
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.FieldServiceReportInput
import za.org.congregationassistant.data.PioneerHoursCarryForward
import za.org.congregationassistant.data.SelfReportInput
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.AuxiliaryPioneerUiState
import za.org.congregationassistant.ui.FieldServiceDraftState
import za.org.congregationassistant.ui.PioneerHoursSummaryUiState
import za.org.congregationassistant.ui.SelfReportDraftState
import za.org.congregationassistant.ui.SelfReportUiState
import za.org.congregationassistant.ui.applyFieldServiceDrafts
import za.org.congregationassistant.ui.fieldServiceRowEditable
import za.org.congregationassistant.ui.formatNoAppReminderList
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.MonthSelector
import za.org.congregationassistant.ui.components.SectionHeading
import za.org.congregationassistant.ui.components.SelectableChoiceRow
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal const val FIELD_SERVICE_PULL_TO_REFRESH_TAG = "field-service-pull-to-refresh"
internal const val FIELD_SERVICE_SAVE_TAG = "field-service-save"
internal const val FIELD_SERVICE_STICKY_SAVE_BAR_TAG = "field-service-sticky-save-bar"
internal const val FIELD_SERVICE_STICKY_SAVE_TAG = "field-service-sticky-save"
internal const val FIELD_SERVICE_STICKY_DISCARD_TAG = "field-service-sticky-discard"
internal const val DISCARD_DIALOG_TAG = "discard-dialog"
internal const val FIELD_SERVICE_OTHER_GROUPS_TAG = "field-service-other-groups"
internal const val FIELD_SERVICE_SHARE_PDF_TAG = "field-service-share-pdf"
internal const val FIELD_SERVICE_SHARE_PDF_CONFIRM_TAG = "field-service-share-pdf-confirm"
internal const val FIELD_SERVICE_SCREEN_LOCK_TAG = "field-service-screen-lock"
internal const val FIELD_SERVICE_SEARCH_TAG = "field-service-search"
internal const val FIELD_SERVICE_MATCH_COUNT_TAG = "field-service-match-count"
internal const val FIELD_SERVICE_CLEAR_SEARCH_TAG = "field-service-clear-search"
internal const val FIELD_SERVICE_RESET_FILTERS_TAG = "field-service-reset-filters"
internal const val FIELD_SERVICE_BULK_REMIND_TAG = "field-service-bulk-remind"
internal const val FIELD_SERVICE_BULK_REMIND_CONFIRM_TAG = "field-service-bulk-remind-confirm"
internal const val FIELD_SERVICE_COPY_NO_APP_TAG = "field-service-copy-no-app"
internal const val FIELD_SERVICE_COPY_NO_APP_STATUS_TAG = "field-service-copy-no-app-status"

/** One publisher's card among the group reports. */
internal fun fieldServiceReportCardTag(participantId: String): String = "field-service-report-$participantId"
internal fun fieldServiceRemindButtonTag(participantId: String): String = "field-service-remind-$participantId"
internal fun fieldServiceRemindedTag(participantId: String): String = "field-service-reminded-$participantId"
internal fun fieldServiceNoAppTag(participantId: String): String = "field-service-no-app-$participantId"
internal fun fieldServiceRemindKey(year: Int, month: Int, participantId: String): String = "$year-$month:$participantId"

internal enum class FieldServiceRemindStatus { READY, REMINDED, NO_APP }

/**
 * Server-authoritative reminder display state for a publisher's card: READY (Remind button),
 * REMINDED (passive pill), NO_APP (passive label), or null (no control).
 */
internal fun fieldServiceRowRemindStatus(
    month: FieldServiceMonth,
    report: FieldServiceReport,
    canWrite: Boolean,
    remindedInSession: Boolean = false,
): FieldServiceRemindStatus? {
    if (!canWrite || report.id != null || !report.participantActive || !report.canEdit || report.participantId == month.ownParticipantId) {
        return null
    }
    return when (report.remindStatus) {
        "no_app" -> FieldServiceRemindStatus.NO_APP
        "reminded" -> FieldServiceRemindStatus.REMINDED
        "ready" -> if (remindedInSession) FieldServiceRemindStatus.REMINDED else FieldServiceRemindStatus.READY
        else -> when {
            report.canRemind && remindedInSession -> FieldServiceRemindStatus.REMINDED
            report.canRemind -> FieldServiceRemindStatus.READY
            else -> null
        }
    }
}

/**
 * The publishers of [reports] whose cards say [status]: READY for "Remind all missing", NO_APP for
 * "Copy no-app list". Whoever has a report typed here ([rows]) or just saved ([savedRows]) is left
 * out: it was handed in, though WordPress may not have it yet.
 */
internal fun fieldServiceReportsWithRemindStatus(
    status: FieldServiceRemindStatus,
    month: FieldServiceMonth,
    reports: List<FieldServiceReport>,
    canWrite: Boolean,
    remindedKeys: Set<String>,
    rows: Map<String, EditableReport>,
    savedRows: Set<String>,
): List<FieldServiceReport> = reports.filter { report ->
    report.participantId !in savedRows &&
        rows[report.participantId]?.sameAsLoaded() != false &&
        fieldServiceRowRemindStatus(
            month = month,
            report = report,
            canWrite = canWrite,
            remindedInSession = fieldServiceRemindKey(month.year, month.month, report.participantId) in remindedKeys,
        ) == status
}

internal const val GROUP_REPORTS_SCREEN_LOCK_TITLE = "Set a screen lock"
internal const val GROUP_REPORTS_SCREEN_LOCK_MESSAGE =
    "Your group's reports show on this phone only while it has a screen lock. " +
        "Set a PIN, pattern or password in Android's settings, then come back."

/** What "share" covers when the phone manages several groups: all of them (null) or one. */
internal data class ReportShareChoice(val groupId: Int?, val title: String)

internal enum class FieldServiceReportFilter { ALL, MISSING, REPORTED }

/**
 * The month's totals. [reportedCount], [missingCount] and [inactiveReportedCount] count
 * saved report rows. [notSharedCount] is the saved reports that say the publisher did not
 * share in the ministry: as in WordPress, they are in no category and add no hours or studies.
 * [totalCredit] is the credit hours of every saved report; they are part of no other total.
 */
@Immutable
internal data class FieldServiceSummary(
    val activeTotal: Int = 0,
    val reportedCount: Int = 0,
    val missingCount: Int = 0,
    val inactiveReportedCount: Int = 0,
    val notSharedCount: Int = 0,
    val regularPioneerCount: Int = 0,
    val regularPioneerHours: BigDecimal = BigDecimal.ZERO,
    val regularPioneerStudies: Int = 0,
    val auxPioneerCount: Int = 0,
    val auxPioneerHours: BigDecimal = BigDecimal.ZERO,
    val auxPioneerStudies: Int = 0,
    val publisherCount: Int = 0,
    val publisherStudies: Int = 0,
    val totalHours: BigDecimal = BigDecimal.ZERO,
    val totalStudies: Int = 0,
    val totalCredit: BigDecimal = BigDecimal.ZERO,
)

internal fun fieldServiceSummary(reports: List<FieldServiceReport>): FieldServiceSummary {
    var activeTotal = 0
    var reportedCount = 0
    var missingCount = 0
    var inactiveReportedCount = 0
    var notSharedCount = 0
    var regCount = 0
    var regHours = BigDecimal.ZERO
    var regStudies = 0
    var auxCount = 0
    var auxHours = BigDecimal.ZERO
    var auxStudies = 0
    var pubCount = 0
    var pubStudies = 0
    var totalHours = BigDecimal.ZERO
    var totalStudies = 0
    var totalCredit = BigDecimal.ZERO

    for (report in reports) {
        val hasReport = report.id != null
        if (report.participantActive) {
            activeTotal += 1
            if (hasReport) reportedCount += 1 else missingCount += 1
        } else if (hasReport) {
            inactiveReportedCount += 1
        }
        if (!hasReport) continue
        report.creditHours?.toBigDecimalOrNull()?.let { totalCredit = totalCredit.add(it) }
        if (!report.ministry) {
            notSharedCount += 1
            continue
        }
        val hours = report.hours?.trim()?.toBigDecimalOrNull()?.takeIf { it >= BigDecimal.ZERO } ?: BigDecimal.ZERO
        val studies = report.bibleStudies.coerceAtLeast(0)
        totalHours = totalHours.add(hours)
        totalStudies += studies
        val isRegular = report.pioneerStatus == "regular" || report.pioneerStatus == "special"
        when {
            isRegular -> {
                regCount += 1
                regHours = regHours.add(hours)
                regStudies += studies
            }
            report.pioneerAux -> {
                auxCount += 1
                auxHours = auxHours.add(hours)
                auxStudies += studies
            }
            else -> {
                pubCount += 1
                pubStudies += studies
            }
        }
    }
    return FieldServiceSummary(
        activeTotal = activeTotal,
        reportedCount = reportedCount,
        missingCount = missingCount,
        inactiveReportedCount = inactiveReportedCount,
        notSharedCount = notSharedCount,
        regularPioneerCount = regCount,
        regularPioneerHours = regHours,
        regularPioneerStudies = regStudies,
        auxPioneerCount = auxCount,
        auxPioneerHours = auxHours,
        auxPioneerStudies = auxStudies,
        publisherCount = pubCount,
        publisherStudies = pubStudies,
        totalHours = totalHours,
        totalStudies = totalStudies,
        totalCredit = totalCredit,
    )
}

internal fun formatFieldServiceTotalHours(hours: BigDecimal): String =
    if (hours.compareTo(BigDecimal.ZERO) == 0) "0" else hours.stripTrailingZeros().toPlainString()

/**
 * The choices offered before a report PDF is shared: every group on its own page, then each
 * managed group by name, in the order WordPress listed them. A phone with at most one group
 * has nothing to choose, so it gets none and shares everything it manages.
 */
internal fun reportShareChoices(groups: List<TerritoryGroup>): List<ReportShareChoice> {
    if (groups.size <= 1) return emptyList()
    return listOf(ReportShareChoice(null, "All groups (one page each)")) +
        groups.map { ReportShareChoice(it.id, it.label) }
}

data class EditableReport(
    val report: FieldServiceReport,
    val ministry: Boolean,
    val pioneerAux: Boolean,
    val bibleStudies: String,
    val hours: String,
    val remarks: String,
    val creditHours: String = "",
)

/** One group's reports, under its label. */
internal data class FieldServiceGroupSection(
    val groupId: Int,
    val label: String,
    val reports: List<FieldServiceReport>,
)

/** The phone's own group first; [others] waits behind "Show other groups". */
internal data class FieldServiceSections(
    val own: List<FieldServiceGroupSection>,
    val others: List<FieldServiceGroupSection>,
    /**
     * The phone's own row while My report at the top of the page may change its report for this
     * month ([ownReportAbove]): listed in its group and marked You, but read-only here and never
     * saved from here, so the page has one place for it. Null when the row is like any other.
     */
    val ownRowInMyReport: String? = null,
    /** What My report says about that month: its card points there only once it is known to. */
    val ownReportAbove: OwnReportAbove? = null,
)

/** What My report at the top of the Field service page says about the phone's own report for the month shown. */
internal enum class OwnReportAbove {
    /** It lists the month and can send or correct the report there. */
    SENDS,

    /** It is still loading, or could not be loaded: the own row waits, read-only, with no line. */
    NOT_LOADED,
}

/**
 * What My report ([selfReports], null when it is not on the page) says about the phone's own
 * report for [month]. Null when it can't send or correct it: a month it does not list (an older
 * one, or one still to come), one the secretary recorded, or one from before the publisher
 * joined. Nothing else on the page changes that report then, so its row is like any other.
 */
internal fun ownReportAbove(selfReports: SelfReportUiState?, month: FieldServiceMonth?): OwnReportAbove? {
    if (selfReports == null || month == null) return null
    val overview = selfReports.overview ?: return OwnReportAbove.NOT_LOADED
    val entry = overview.people
        .firstOrNull { it.isSelf && it.participantId == month.ownParticipantId }
        ?.months
        ?.firstOrNull { it.year == month.year && it.month == month.month }
    return OwnReportAbove.SENDS.takeIf { entry != null && selfReportMonthCanSend(entry) }
}

/**
 * Splits a month by group. The phone's own group comes first and the rest
 * stay folded. A phone that belongs to no listed group shows them all.
 * The phone's own row is listed in its group, so a group overseer sees every
 * publisher of his group; while My report at the top of the page may change
 * its report ([ownReportAbove]) the row is read-only (see [FieldServiceSections.ownRowInMyReport]).
 */
internal fun fieldServiceSections(
    month: FieldServiceMonth,
    ownReportAbove: OwnReportAbove? = null,
): FieldServiceSections {
    val labels = month.groups.associate { it.id to it.label }
    val sections = month.reports
        .groupBy { it.groupId }
        .map { (groupId, reports) ->
            FieldServiceGroupSection(
                groupId,
                labels[groupId] ?: "Group $groupId",
                reports.sortedBy { !it.participantActive },
            )
        }
        .sortedWith(compareBy({ it.label }, { it.groupId }))
    val (own, others) = sections.partition { it.groupId == month.ownGroupId }
    val ownRow = fieldServiceOwnRowInMyReport(month, ownReportAbove)
    val above = ownReportAbove.takeIf { ownRow != null }
    return if (own.isEmpty()) {
        FieldServiceSections(own = others, others = emptyList(), ownRowInMyReport = ownRow, ownReportAbove = above)
    } else {
        FieldServiceSections(own, others, ownRow, above)
    }
}

/** The phone's own row while My report at the top of the page may change its report ([ownReportAbove]); else null. */
internal fun fieldServiceOwnRowInMyReport(month: FieldServiceMonth?, ownReportAbove: OwnReportAbove?): String? =
    month?.ownParticipantId?.takeIf { ownReportAbove != null }

private const val GROUP_REPORTS_PERIOD_ITEM = "group-reports-period"
private const val STATUS_FILTER_ITEM = "admin-status-filter"

/** WordPress's sentence about the branch report (S-1): about the whole congregation, so not for one group. */
internal fun fieldServiceBranchReportNote(month: FieldServiceMonth, selectedGroupId: Int): String? =
    month.branchReportNote.takeIf { !month.groupLeaderAccess && selectedGroupId <= 0 }

/** An administrator's month, with filters by group and by who has reported; not a group leader's own group. */
private fun FieldServiceMonth.listsEverybody(): Boolean = !groupLeaderAccess && reports.isNotEmpty()

/** What a row of More opens on this page. */
enum class OwnServicePart { REPORT, AUXILIARY_PIONEER }

/** Scrolls until the item with [key] is the first on show, or as far as the list goes; nothing without that item. */
private suspend fun LazyListState.bringToTop(key: String) {
    // How many items stand above it differs from phone to phone, so it is looked for screen by screen.
    scrollToItem(0)
    while (layoutInfo.visibleItemsInfo.none { it.key == key } && canScrollForward) {
        // Always onwards, also past an item taller than the screen.
        scrollToItem(maxOf(layoutInfo.visibleItemsInfo.last().index, firstVisibleItemIndex + 1))
    }
    layoutInfo.visibleItemsInfo.firstOrNull { it.key == key }?.let { scrollToItem(it.index) }
}

private fun LazyListState.showsWhole(key: String): Boolean =
    layoutInfo.visibleItemsInfo.any { it.key == key && it.offset + it.size <= layoutInfo.viewportEndOffset }

/**
 * The phone's own monthly report first (and the family members it reports
 * for), then, for a group manager, the reports of their group, with other
 * groups they manage one tap away.
 */
@Composable
fun FieldServiceScreen(
    month: FieldServiceMonth?,
    year: Int,
    monthValue: Int,
    loading: Boolean,
    saving: Boolean,
    canWrite: Boolean,
    onRefresh: () -> Unit,
    onSelectPeriod: (year: Int, month: Int) -> Unit,
    onSave: (List<FieldServiceReportInput>) -> Unit,
    showGroupReports: Boolean = true,
    selfReports: SelfReportUiState? = null,
    onRetrySelfReports: () -> Unit = {},
    onSubmitSelfReport: (SelfReportInput) -> Unit = {},
    reportBusy: Boolean = false,
    /** Share the shown month as a PDF for one group, or (null) every group; null hides the button. */
    onShareReport: ((groupId: Int?) -> Unit)? = null,
    /** The congregation's date (else this phone's): the month arrows step from it before WordPress names a month. */
    today: LocalDate = LocalDate.now(),
    /** Whether the page holds typed reports that are not saved yet, so loads keep their month. */
    onUnsavedChange: (Boolean) -> Unit = {},
    /**
     * A group leader's publisher phone without a screen lock: a card asks for one where his
     * group's reports would be, and none of them are loaded.
     */
    groupReportsNeedScreenLock: Boolean = false,
    /** Opens Pioneer hours; null on a phone whose publisher keeps none. */
    onOpenPioneerHours: (() -> Unit)? = null,
    /** False for a special pioneer or field missionary, whose Pioneer hours show totals only. */
    pioneerHoursHaveGoal: Boolean = true,
    /**
     * This month's total from the phone's own pioneer log, for the goal card: null on a
     * phone without the log, and without a month while the first read is on its way.
     */
    pioneerHoursSummary: PioneerHoursSummaryUiState? = null,
    /** Opt-in prefill loader from the publisher's own pioneer log; null when not eligible. */
    onPrefillPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerLogPrefill?>)? = null,
    /** Carry leftover partial minutes to the 1st of the next month; null when not eligible. */
    onCarryForwardPioneerHours: (suspend (year: Int, month: Int) -> Result<PioneerHoursCarryForward>)? = null,
    /** The publisher's applications for auxiliary pioneer service; null until they load, or without them. */
    auxiliaryPioneer: AuxiliaryPioneerUiState? = null,
    onApplyAuxiliaryPioneer: (year: Int, month: Int, continuous: Boolean) -> Unit = { _, _, _ -> },
    onWithdrawAuxiliaryPioneer: (String) -> Unit = {},
    /** Forget what the last send or withdrawal said, as the form opens afresh. */
    onDismissAuxiliaryMessage: () -> Unit = {},
    /** Reads hoisted in-memory group report drafts owned by AppViewModel without subscribing parent composables. */
    readGroupDraftState: (() -> FieldServiceDraftState)? = null,
    /** Updates or removes one publisher's pending group report edit in AppViewModel. */
    onUpdateGroupDraft: ((FieldServiceMonth, EditableReport) -> Unit)? = null,
    /** Discards all pending group report edits in AppViewModel. */
    onDiscardGroupDrafts: (() -> Unit)? = null,
    /** Opens a self-report editor in AppViewModel, seeding its initial draft if absent. */
    onOpenSelfReport: ((String, SelfReportDraftState) -> Unit)? = null,
    /** Updates the active self-report draft in AppViewModel. */
    onUpdateSelfReportDraft: ((String, SelfReportDraftState) -> Unit)? = null,
    /** Closes the active self-report editor and discards its draft in AppViewModel. */
    onCancelSelfReport: (() -> Unit)? = null,
    /**
     * Changes a self-report draft as AppViewModel holds it at that moment, for the pioneer log's
     * hours that arrive after a wait: what was typed meanwhile stays.
     */
    onTransformSelfReportDraft: ((String, (SelfReportDraftState) -> SelfReportDraftState) -> Unit)? = null,
    /** Opened for whose reports are missing: once the month is there, only those show, with the filter in view. */
    showMissing: Boolean = false,
    /** The missing reports are shown; what the person does with the page from here stays. */
    onMissingShown: () -> Unit = {},
    /** Opened by a row of More for this: once it is there its form opens, or it comes to the top of the page. */
    openOwn: OwnServicePart? = null,
    /** It is open; what the person does with the page from here stays. */
    onOwnOpened: () -> Unit = {},
    /** Participant IDs whose reminder nudge is currently being sent. */
    remindingParticipantIds: Set<String> = emptySet(),
    /** Whether "Remind all missing" is being sent; the reminder of one card does not count. */
    bulkReminding: Boolean = false,
    /** Period-scoped keys ("YYYY-M:participantId") reminded in the last 24 hours. */
    remindedParticipantKeys: Set<String> = emptySet(),
    /** Sends a one-tap report reminder nudge for one unreported publisher. */
    onRemindPublisher: ((participantId: String, displayName: String) -> Unit)? = null,
    /** Sends a bulk report reminder nudge for multiple unreported publishers. */
    onRemindPublishers: ((participantIds: List<String>) -> Unit)? = null,
) {
    // The application form, open or not; it closes once an application was sent.
    var auxiliaryFormOpen by rememberSaveable { mutableStateOf(false) }
    var auxiliaryFormClosedFor by rememberSaveable { mutableIntStateOf(auxiliaryPioneer?.sentCount ?: 0) }
    val auxiliarySent = auxiliaryPioneer?.sentCount ?: 0
    LaunchedEffect(auxiliarySent) {
        // The count starts again at 0 when Android has closed the app meanwhile: the form it brings back was not sent.
        if (auxiliarySent > auxiliaryFormClosedFor) auxiliaryFormOpen = false
        auxiliaryFormClosedFor = auxiliarySent
    }
    auxiliaryPioneer?.form?.takeIf { auxiliaryFormOpen && auxiliaryCanApply(it) }?.let { form ->
        AuxiliaryPioneerFormDialog(
            form = form,
            saving = auxiliaryPioneer.saving,
            error = auxiliaryPioneer.saveError,
            onSend = onApplyAuxiliaryPioneer,
            onDismiss = { auxiliaryFormOpen = false },
        )
    }
    val useHoistedGroupDrafts = readGroupDraftState != null && onUpdateGroupDraft != null
    val groupDraftState = readGroupDraftState?.invoke()
    // Fallback local state for standalone tests that invoke FieldServiceScreen without AppViewModel.
    val typedBefore = remember(month?.month, month?.year) { TypedReports() }
    var localEditable by remember(month?.month, month?.year, month?.reports) {
        mutableStateOf(
            carryTypedGroupReports(typedBefore.rows, month?.reports.orEmpty(), month?.groupLeaderAccess == true),
        )
    }
    if (!useHoistedGroupDrafts) {
        SideEffect { typedBefore.rows = localEditable }
    }
    val editable = remember(useHoistedGroupDrafts, month, groupDraftState, localEditable) {
        if (useHoistedGroupDrafts) {
            applyFieldServiceDrafts(month, groupDraftState?.drafts.orEmpty(), groupDraftState?.period)
        } else {
            localEditable
        }
    }
    // As shown and saved: the own row My report may change shows what was loaded, never sent from here.
    val ownAbove = remember(selfReports, month) { ownReportAbove(selfReports, month) }
    val ownRowInMyReport = remember(month, ownAbove) { fieldServiceOwnRowInMyReport(month, ownAbove) }
    val rows = remember(editable, ownRowInMyReport) {
        editable.withOwnRowAsLoaded(ownRowInMyReport)
    }
    // Rows just saved still differ from what was loaded, but there is nothing left to send for them.
    val savedRows = remember(groupDraftState) {
        groupDraftState?.drafts.orEmpty().filterValues { it.saved }.keys
    }
    val unsavedCount = remember(rows, savedRows) {
        rows.count { !it.sameAsLoaded() && it.report.participantId !in savedRows }
    }
    val unsaved = remember(month, rows) {
        fieldServiceHasUnsavedReports(month?.reports.orEmpty(), rows)
    }
    val editableById = remember(rows) {
        rows.associateBy { it.report.participantId }
    }
    val reportUnsaved by rememberUpdatedState(onUnsavedChange)
    LaunchedEffect(unsaved) { reportUnsaved(unsaved) }
    if (!useHoistedGroupDrafts) {
        DisposableEffect(Unit) { onDispose { reportUnsaved(false) } }
    }
    var saveError by remember(month?.month, month?.year) { mutableStateOf<String?>(null) }
    var showOtherGroups by rememberSaveable { mutableStateOf(false) }
    var selectedGroupId by rememberSaveable { mutableIntStateOf(0) }
    var statusFilter by rememberSaveable { mutableStateOf(FieldServiceReportFilter.ALL) }
    var searchQuery by rememberSaveable { mutableStateOf("") }
    val listState = rememberLazyListState()
    val missingShown by rememberUpdatedState(onMissingShown)
    val listsEverybody = showGroupReports && month?.listsEverybody() == true
    LaunchedEffect(showMissing, listsEverybody) {
        if (!showMissing || !listsEverybody) return@LaunchedEffect
        statusFilter = FieldServiceReportFilter.MISSING
        try {
            // The month's name above the filter, unless the text is so large that the filter would be off the screen.
            listState.bringToTop(GROUP_REPORTS_PERIOD_ITEM)
            if (!listState.showsWhole(STATUS_FILTER_ITEM)) listState.bringToTop(STATUS_FILTER_ITEM)
        } finally {
            // Also when a finger on the list, which goes first, stops the scrolling.
            missingShown()
        }
    }
    var localEditingSelfReport by rememberSaveable { mutableStateOf<String?>(null) }
    LaunchedEffect(selfReports?.sentCount) { localEditingSelfReport = null }
    val editingSelfReport = if (onOpenSelfReport != null) selfReports?.editingKey else localEditingSelfReport
    val editSelfReport by rememberUpdatedState { person: SelfReportPerson, entry: SelfReportMonth ->
        val key = selfReportDraftKey(person.participantId, entry.year, entry.month)
        if (onOpenSelfReport != null) onOpenSelfReport(key, initialSelfReportDraft(person, entry)) else localEditingSelfReport = key
    }
    val ownOpened by rememberUpdatedState(onOwnOpened)
    // Stays while this page is open, so that the section does not go once it has answered.
    var auxiliaryAskedFor by rememberSaveable { mutableStateOf(false) }
    // Each was asked for as the page opened: what it says now, not what the phone held before. While the
    // report could not be loaded the page offers Try again, and this waits for it.
    val reportsRead = selfReports?.let { !it.loading && !it.saving } == true
    val ownReady = when (openOwn) {
        OwnServicePart.REPORT -> reportsRead && selfReports.overview != null
        // Also when the report itself could not be loaded: the application does not need it.
        OwnServicePart.AUXILIARY_PIONEER -> reportsRead && auxiliaryPioneer?.let { !it.loading && !it.saving } == true
        null -> false
    }
    // Typing the group's reports meanwhile, they have moved on: nothing opens over that later.
    LaunchedEffect(openOwn, unsavedCount > 0) {
        if (openOwn != null && unsavedCount > 0 && !ownReady) ownOpened()
    }
    LaunchedEffect(openOwn, ownReady) {
        if (!ownReady) return@LaunchedEffect
        try {
            if (openOwn == OwnServicePart.REPORT) {
                val own = selfReports?.overview?.people?.firstOrNull { it.isSelf } ?: return@LaunchedEffect
                // A form that is open already stays, with what was typed in it.
                val typing = own.months.firstOrNull { selfReportDraftKey(own.participantId, it.year, it.month) == editingSelfReport }
                val toSend = typing ?: selfReportMonthToSend(own)?.also { editSelfReport(own, it) }
                listState.bringToTop(
                    toSend?.let { selfReportDraftKey(own.participantId, it.year, it.month) } ?: selfReportPersonItem(own.participantId),
                )
            } else {
                auxiliaryAskedFor = true
                val form = auxiliaryPioneer?.form
                if (form != null && auxiliaryCanApply(form) && form.applications.isEmpty()) {
                    onDismissAuxiliaryMessage()
                    auxiliaryFormOpen = true
                }
                // The section is on the page from the next frame.
                withFrameNanos { }
                listState.bringToTop(AUXILIARY_HEADING_ITEM)
            }
        } finally {
            ownOpened()
        }
    }
    // Pending month switch target (integers only; never holds publisher PII).
    var pendingPeriodYear by rememberSaveable { mutableIntStateOf(0) }
    var pendingPeriodMonth by rememberSaveable { mutableIntStateOf(0) }
    var confirmingDiscard by rememberSaveable { mutableStateOf(false) }
    // A confirmation whose unsaved reports went meanwhile (saved, or sent by the publisher and
    // dropped by a reload) is over: it must not come back with the next thing typed.
    LaunchedEffect(unsavedCount) {
        if (unsavedCount == 0) {
            pendingPeriodYear = 0
            pendingPeriodMonth = 0
            confirmingDiscard = false
        }
    }

    val discardGroupDrafts: () -> Unit = {
        saveError = null
        if (useHoistedGroupDrafts) {
            onDiscardGroupDrafts?.invoke()
        } else {
            localEditable = month?.reports.orEmpty().map { it.toEditable() }
        }
    }
    val requestSelectPeriod: (Int, Int) -> Unit = { targetYear, targetMonth ->
        if (unsavedCount > 0) {
            pendingPeriodYear = targetYear
            pendingPeriodMonth = targetMonth
        } else {
            searchQuery = ""
            onSelectPeriod(targetYear, targetMonth)
        }
    }
    if (confirmingDiscard && unsavedCount > 0) {
        DiscardUnsavedDialog(
            title = "Discard unsaved reports?",
            message = "You have ${unsavedReportsCountLabel(unsavedCount)} for " +
                "${fieldServicePeriodLabel(year, monthValue)}. Discard your unsaved changes?",
            onKeepEditing = { confirmingDiscard = false },
            onDiscard = {
                confirmingDiscard = false
                discardGroupDrafts()
            },
        )
    }
    if (pendingPeriodYear > 0 && pendingPeriodMonth > 0 && unsavedCount > 0) {
        DiscardUnsavedDialog(
            title = "Discard unsaved reports?",
            message = "You have ${unsavedReportsCountLabel(unsavedCount)} for " +
                "${fieldServicePeriodLabel(year, monthValue)}. Switching months will discard your unsaved changes.",
            onKeepEditing = {
                pendingPeriodYear = 0
                pendingPeriodMonth = 0
            },
            onDiscard = {
                val targetYear = pendingPeriodYear
                val targetMonth = pendingPeriodMonth
                pendingPeriodYear = 0
                pendingPeriodMonth = 0
                searchQuery = ""
                discardGroupDrafts()
                onSelectPeriod(targetYear, targetMonth)
            },
        )
    }

    val sections = remember(month, ownAbove) { month?.let { fieldServiceSections(it, ownAbove) } }
    val isAdminView = month?.listsEverybody() == true
    val effectiveGroupId = remember(month, selectedGroupId) {
        if (month != null && !month.groupLeaderAccess && selectedGroupId > 0 && month.groups.any { it.id == selectedGroupId }) {
            selectedGroupId
        } else {
            0
        }
    }
    val visible = remember(isAdminView, sections, effectiveGroupId, statusFilter, searchQuery, showOtherGroups) {
        when {
            sections == null -> emptyList()
            isAdminView -> filterAdminFieldServiceSections(
                sections = sections,
                effectiveGroupId = effectiveGroupId,
                statusFilter = statusFilter,
                searchQuery = searchQuery,
            )
            else -> sections.own + if (showOtherGroups) sections.others else emptyList()
        }
    }
    val withRemindStatus: (FieldServiceRemindStatus) -> List<FieldServiceReport> = { status ->
        if (month == null) {
            emptyList()
        } else {
            fieldServiceReportsWithRemindStatus(
                status = status,
                month = month,
                reports = visible.flatMap { it.reports },
                canWrite = canWrite,
                remindedKeys = remindedParticipantKeys,
                rows = editableById,
                savedRows = savedRows,
            )
        }
    }
    val canRemindAll = onRemindPublishers != null
    val visibleReadyReports = remember(
        visible, month, canWrite, remindedParticipantKeys, editableById, savedRows, canRemindAll,
    ) {
        if (canRemindAll) withRemindStatus(FieldServiceRemindStatus.READY) else emptyList()
    }
    val visibleNoAppReports = remember(visible, month, canWrite, remindedParticipantKeys, editableById, savedRows) {
        withRemindStatus(FieldServiceRemindStatus.NO_APP)
    }
    val remindingAny = visibleReadyReports.any { it.participantId in remindingParticipantIds }
    var bulkRemindConfirmOpen by remember(month?.year, month?.month) { mutableStateOf(false) }
    // A confirmation with nobody left to remind is over: it must not come back for other people.
    LaunchedEffect(visibleReadyReports.isEmpty()) {
        if (visibleReadyReports.isEmpty()) bulkRemindConfirmOpen = false
    }
    // "Copied" is about the list as it was: another month, filter or search starts afresh.
    var noAppCopyStatus by remember(month?.year, month?.month, visibleNoAppReports.map { it.participantId }) {
        mutableStateOf<String?>(null)
    }
    val context = LocalContext.current
    if (bulkRemindConfirmOpen && month != null && visibleReadyReports.isNotEmpty()) {
        val count = visibleReadyReports.size
        AlertDialog(
            onDismissRequest = { bulkRemindConfirmOpen = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Remind all missing?")
            },
            text = {
                Text(
                    "Send a field-service report reminder to $count " +
                        "${if (count == 1) "publisher" else "publishers"} for " +
                        "${fieldServicePeriodLabel(month.year, month.month)}?",
                )
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        bulkRemindConfirmOpen = false
                        onRemindPublishers?.invoke(visibleReadyReports.map { it.participantId })
                    },
                    modifier = Modifier.testTag(FIELD_SERVICE_BULK_REMIND_CONFIRM_TAG),
                ) {
                    Text("Send reminders")
                }
            },
            dismissButton = {
                TextButton(onClick = { bulkRemindConfirmOpen = false }) {
                    Text("Cancel")
                }
            },
        )
    }
    val scopedReports = remember(month, effectiveGroupId) {
        when {
            month == null -> emptyList()
            effectiveGroupId > 0 -> month.reports.filter { it.groupId == effectiveGroupId }
            else -> month.reports
        }
    }
    val summary = remember(month, effectiveGroupId) {
        if (month != null && month.listsEverybody()) fieldServiceSummary(scopedReports) else null
    }
    val emptySummary = remember { fieldServiceSummary(emptyList()) }
    val leaderFoot = if (canWrite && month != null && sections != null && month.groupLeaderAccess) {
        groupLeaderPageFoot(month, sections, canWrite, today)
    } else {
        null
    }
    val showStickySaveBar = showGroupReports &&
        canWrite &&
        month != null &&
        unsavedCount > 0 &&
        (leaderFoot == null || leaderFoot == GroupLeaderPageFoot.SAVE)
    val performSave: () -> Unit = {
        val currentMonth = month
        if (currentMonth != null) {
            val validation = rows.filterNot { it.report.participantId in savedRows }
                .validateReportsForSave(groupLeaderAccess = currentMonth.groupLeaderAccess)
            if (validation.error != null) {
                saveError = validation.error
            } else {
                saveError = null
                onSave(validation.inputs)
            }
        }
    }

    Column(modifier = Modifier.fillMaxSize()) {
        AppPullToRefreshBox(
            isRefreshing = loading || selfReports?.loading == true,
            onRefresh = { if (!loading) onRefresh() },
            modifier = Modifier
                .weight(1f)
                .fillMaxWidth()
                .testTag(FIELD_SERVICE_PULL_TO_REFRESH_TAG),
        ) {
            LazyColumn(
                state = listState,
                modifier = Modifier.fillMaxSize(),
                contentPadding = PaddingValues(
                    horizontal = Dimens.screenPadding,
                    vertical = Dimens.screenPaddingVertical,
                ),
                verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
            ) {
                selfReports?.let { reports ->
                    selfReportItems(
                        state = reports,
                        editing = editingSelfReport,
                        onEdit = { localEditingSelfReport = it },
                        onRetry = onRetrySelfReports,
                        onSubmit = onSubmitSelfReport,
                        onOpenEdit = onOpenSelfReport,
                        onDraftChange = onUpdateSelfReportDraft,
                        onCancelEdit = onCancelSelfReport,
                        onDraftTransform = onTransformSelfReportDraft,
                        pioneerHoursSummary = pioneerHoursSummary,
                        onPrefillPioneerHours = onPrefillPioneerHours,
                        onCarryForwardPioneerHours = onCarryForwardPioneerHours,
                        afterOwnReport = {
                            onOpenPioneerHours?.let { open ->
                                item(key = "pioneer-hours-entry") { PioneerHoursEntryCard(onOpen = open, hasGoal = pioneerHoursHaveGoal) }
                            }
                            auxiliaryPioneerItems(
                                state = auxiliaryPioneer,
                                formOpen = auxiliaryFormOpen,
                                onApply = {
                                    onDismissAuxiliaryMessage()
                                    auxiliaryFormOpen = true
                                },
                                onWithdraw = onWithdrawAuxiliaryPioneer,
                                askedFor = auxiliaryAskedFor,
                            )
                        },
                    )
                }
                if (groupReportsNeedScreenLock && !showGroupReports) {
                    item(key = "group-reports-screen-lock") {
                        InfoPanel(
                            title = GROUP_REPORTS_SCREEN_LOCK_TITLE,
                            message = GROUP_REPORTS_SCREEN_LOCK_MESSAGE,
                            severity = InfoPanelSeverity.Info,
                            modifier = Modifier.testTag(FIELD_SERVICE_SCREEN_LOCK_TAG),
                        )
                    }
                    return@LazyColumn
                }
                if (!showGroupReports) return@LazyColumn
                if (selfReports != null) {
                    item(key = "group-reports-heading") { SectionHeading("Group reports") }
                }
                item(key = GROUP_REPORTS_PERIOD_ITEM) {
                    FieldServiceHeading(
                        year = year,
                        monthValue = monthValue,
                        today = today,
                        loading = loading || saving,
                        onSelectPeriod = requestSelectPeriod,
                    )
                }
                if (month == null || sections == null) {
                    item(key = "group-reports-unavailable") {
                        if (loading) {
                            InfoPanel(
                                message = "Loading the month's reports…",
                                severity = InfoPanelSeverity.Info,
                            )
                        } else {
                            LoadErrorPanel(
                                title = "Reports unavailable",
                                message = "Couldn’t load this month's reports. Check your connection and try again.",
                                loading = false,
                                onRetry = onRefresh,
                            )
                        }
                    }
                    return@LazyColumn
                }
                if (onShareReport != null) {
                    item(key = "group-reports-share") {
                        ShareReportButton(
                            choices = reportShareChoices(month.groups),
                            periodLabel = fieldServicePeriodLabel(year, monthValue),
                            busy = reportBusy || loading || saving,
                            onShare = onShareReport,
                        )
                    }
                }
                if (isAdminView && summary != null) {
                    val groupTitle = if (effectiveGroupId > 0) {
                        month.groups.firstOrNull { it.id == effectiveGroupId }?.label ?: "Group $effectiveGroupId"
                    } else {
                        "All groups"
                    }
                    if (month.reports.isNotEmpty()) {
                        item(key = "admin-publisher-search") {
                            OutlinedTextField(
                                value = searchQuery,
                                onValueChange = { searchQuery = it },
                                label = { Text("Search publishers") },
                                leadingIcon = { Icon(imageVector = AppIcons.Search, contentDescription = null) },
                                trailingIcon = if (searchQuery.isNotEmpty()) {
                                    {
                                        IconButton(onClick = { searchQuery = "" }) {
                                            Icon(imageVector = AppIcons.Close, contentDescription = "Clear search")
                                        }
                                    }
                                } else {
                                    null
                                },
                                singleLine = true,
                                modifier = Modifier
                                    .fillMaxWidth()
                                    .testTag(FIELD_SERVICE_SEARCH_TAG),
                            )
                        }
                    }
                    if (month.groups.size > 1) {
                        item(key = "admin-group-filter") {
                            AdminFieldServiceGroupFilterRow(
                                groups = month.groups,
                                selectedGroupId = effectiveGroupId,
                                onSelect = { selectedGroupId = it },
                            )
                        }
                    }
                    item(key = STATUS_FILTER_ITEM) {
                        AdminFieldServiceStatusFilterRow(
                            totalCount = scopedReports.size,
                            missingCount = summary.missingCount,
                            reportedCount = scopedReports.count { it.id != null },
                            selected = statusFilter,
                            onSelect = { statusFilter = it },
                        )
                    }
                    if (month.reports.isNotEmpty()) {
                        val visibleCount = visible.sumOf { it.reports.size }
                        item(key = "admin-filter-count") {
                            Text(
                                adminFieldServiceMatchSummary(visibleCount, scopedReports.size),
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier
                                    .semantics { liveRegion = LiveRegionMode.Polite }
                                    .testTag(FIELD_SERVICE_MATCH_COUNT_TAG),
                            )
                        }
                    }
                    item(key = "admin-s1-summary") {
                        FieldServiceSummaryCard(
                            title = "Monthly summary (S-1) \u2014 $groupTitle",
                            summary = summary,
                            branchReportNote = fieldServiceBranchReportNote(month, effectiveGroupId),
                        )
                    }
                }
                if (visibleReadyReports.isNotEmpty() || visibleNoAppReports.isNotEmpty()) {
                    item(key = "field-service-bulk-actions") {
                        Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                            FlowRow(
                                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                            ) {
                                if (visibleReadyReports.isNotEmpty()) {
                                    OutlinedButton(
                                        onClick = { bulkRemindConfirmOpen = true },
                                        enabled = !bulkReminding && !remindingAny && !saving && !loading,
                                        modifier = Modifier.testTag(FIELD_SERVICE_BULK_REMIND_TAG),
                                    ) {
                                        Text(
                                            if (bulkReminding) {
                                                "Sending…"
                                            } else {
                                                "Remind all missing (${visibleReadyReports.size})"
                                            },
                                        )
                                    }
                                }
                                if (visibleNoAppReports.isNotEmpty()) {
                                    OutlinedButton(
                                        onClick = {
                                            val names = visibleNoAppReports.map { it.displayName }
                                            val copyText = formatNoAppReminderList(
                                                names = names,
                                                periodLabel = fieldServicePeriodLabel(month.year, month.month),
                                            )
                                            val copied = copySensitiveTextToClipboard(
                                                context = context,
                                                label = "No-app reminder list",
                                                text = copyText,
                                            )
                                            noAppCopyStatus = if (copied) {
                                                "Copied no-app list (${names.size})."
                                            } else {
                                                "Could not copy the no-app list."
                                            }
                                        },
                                        enabled = !bulkReminding,
                                        modifier = Modifier.testTag(FIELD_SERVICE_COPY_NO_APP_TAG),
                                    ) {
                                        Text("Copy no-app list (${visibleNoAppReports.size})")
                                    }
                                }
                            }
                            noAppCopyStatus?.let { statusText ->
                                Text(
                                    statusText,
                                    style = MaterialTheme.typography.bodySmall,
                                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                                    modifier = Modifier
                                        .semantics { liveRegion = LiveRegionMode.Polite }
                                        .testTag(FIELD_SERVICE_COPY_NO_APP_STATUS_TAG),
                                )
                            }
                        }
                    }
                }
                if (sections.own.isEmpty()) {
                    val emptyBranchNote = if (!isAdminView) fieldServiceBranchReportNote(month, effectiveGroupId) else null
                    if (emptyBranchNote != null) {
                        item(key = "admin-s1-summary") {
                            FieldServiceSummaryCard(
                                title = "Monthly summary (S-1) \u2014 All groups",
                                summary = emptySummary,
                                branchReportNote = emptyBranchNote,
                            )
                        }
                    }
                    item(key = "group-reports-empty") {
                        InfoPanel(
                            title = "No publishers in scope",
                            message = "No publishers were found in your groups for ${fieldServicePeriodLabel(year, monthValue)}.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                }
                if (isAdminView && visible.isEmpty() && month.reports.isNotEmpty()) {
                    val trimmedSearch = searchQuery.trim()
                    val hasOtherFilters = statusFilter != FieldServiceReportFilter.ALL || effectiveGroupId > 0
                    item(key = "admin-filter-empty") {
                        InfoPanel(
                            title = "No matching publishers",
                            message = when {
                                trimmedSearch.isNotEmpty() && hasOtherFilters ->
                                    "No publishers match \"$trimmedSearch\" with the active filters."
                                trimmedSearch.isNotEmpty() ->
                                    "No publishers match \"$trimmedSearch\"."
                                else ->
                                    "No publishers match the selected filter."
                            },
                            severity = InfoPanelSeverity.Info,
                            extraContent = if (trimmedSearch.isNotEmpty() || hasOtherFilters) {
                                {
                                    FlowRow(
                                        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                                    ) {
                                        if (trimmedSearch.isNotEmpty()) {
                                            OutlinedButton(
                                                onClick = { searchQuery = "" },
                                                modifier = Modifier.testTag(FIELD_SERVICE_CLEAR_SEARCH_TAG),
                                            ) {
                                                Text("Clear search")
                                            }
                                        }
                                        if (hasOtherFilters) {
                                            OutlinedButton(
                                                onClick = {
                                                    searchQuery = ""
                                                    selectedGroupId = 0
                                                    statusFilter = FieldServiceReportFilter.ALL
                                                },
                                                modifier = Modifier.testTag(FIELD_SERVICE_RESET_FILTERS_TAG),
                                            ) {
                                                Text("Reset filters")
                                            }
                                        }
                                    }
                                }
                            } else {
                                null
                            },
                        )
                    }
                }
                for (section in visible) {
                    item(key = "group-${section.groupId}") { SectionHeading(section.label) }
                    val sectionItems = section.reports.mapNotNull { editableById[it.participantId] }
                    items(sectionItems, key = { it.report.participantId }) { item ->
                        val remindKey = fieldServiceRemindKey(month.year, month.month, item.report.participantId)
                        val rowRemindStatus = if (onRemindPublisher != null) {
                            fieldServiceRowRemindStatus(month, item.report, canWrite, remindKey in remindedParticipantKeys)
                        } else {
                            null
                        }
                        FieldServiceReportCard(
                            item = item,
                            isOwnRow = item.report.participantId == month.ownParticipantId,
                            inMyReport = fieldServiceRowPointsToMyReport(month, sections, item.report, canWrite),
                            enabled = fieldServicePageRowEditable(month, sections, item.report, canWrite) && !saving && !loading,
                            sentState = fieldServiceRowSentState(month, item.report),
                            showRemarks = fieldServiceRowShowsRemarks(month, item.report),
                            canRemind = rowRemindStatus == FieldServiceRemindStatus.READY || rowRemindStatus == FieldServiceRemindStatus.REMINDED,
                            reminding = item.report.participantId in remindingParticipantIds,
                            reminded = rowRemindStatus == FieldServiceRemindStatus.REMINDED,
                            remindStatus = rowRemindStatus,
                            onRemind = onRemindPublisher?.let { remind ->
                                { remind(item.report.participantId, item.report.displayName) }
                            },
                            onChange = { updated ->
                                if (useHoistedGroupDrafts) {
                                    onUpdateGroupDraft(month, updated)
                                } else {
                                    localEditable = localEditable.map {
                                        if (it.report.participantId == updated.report.participantId) updated else it
                                    }
                                }
                            },
                        )
                    }
                }
                if (!isAdminView && sections.others.isNotEmpty()) {
                    item(key = "group-reports-toggle") {
                        OutlinedButton(
                            onClick = { showOtherGroups = !showOtherGroups },
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight)
                                .testTag(FIELD_SERVICE_OTHER_GROUPS_TAG),
                        ) {
                            Text(
                                if (showOtherGroups) {
                                    "Hide other groups"
                                } else {
                                    "Show other groups (${sections.others.size})"
                                },
                            )
                        }
                    }
                }
                if (leaderFoot == GroupLeaderPageFoot.ALL_SENT) {
                    item(key = "group-reports-all-sent") {
                        InfoPanel(
                            title = "All reports sent",
                            message = "Every publisher listed has a report for ${fieldServicePeriodLabel(year, monthValue)}.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                } else if (leaderFoot == GroupLeaderPageFoot.OTHERS_SENT) {
                    // Only his own is missing, and it is sent in My report above: no Save here.
                    item(key = "group-reports-others-sent") {
                        InfoPanel(
                            title = GROUP_LEADER_OTHERS_SENT_TITLE,
                            message = "Every other publisher listed has a report for ${fieldServicePeriodLabel(year, monthValue)}. " +
                                "Send yours in My report above.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                } else if (leaderFoot == GroupLeaderPageFoot.CLOSED) {
                    // Nothing here can be filled in any more, so no Save is offered.
                    item(key = "group-reports-month-closed") {
                        InfoPanel(
                            title = GROUP_LEADER_MONTH_CLOSED_TITLE,
                            message = GROUP_LEADER_MONTH_CLOSED_MESSAGE,
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                } else if (leaderFoot == GroupLeaderPageFoot.NOT_STARTED) {
                    // A month still to come: nothing to fill in yet, so no Save either.
                    item(key = "group-reports-month-not-started") {
                        InfoPanel(
                            title = GROUP_LEADER_MONTH_NOT_STARTED_TITLE,
                            message = GROUP_LEADER_MONTH_NOT_STARTED_MESSAGE,
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                } else if (canWrite) {
                    // The sticky bar says it while it is up, so it is read out only once.
                    saveError?.takeUnless { showStickySaveBar }?.let {
                        item(key = "group-reports-save-error") {
                            InfoPanel(
                                title = "Could not save",
                                message = it,
                                severity = InfoPanelSeverity.Error,
                                live = true,
                            )
                        }
                    }
                    item(key = "group-reports-save") {
                        Text(
                            if (month.groupLeaderAccess) GROUP_LEADER_SAVE_NOTE else "Clearing every field on a saved report removes it.",
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                    item(key = "group-reports-save-button") {
                        Button(
                            onClick = performSave,
                            enabled = !saving && !loading && rows.isNotEmpty(),
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight)
                                .testTag(FIELD_SERVICE_SAVE_TAG),
                        ) {
                            Text(if (saving) "Saving…" else "Save reports")
                        }
                    }
                } else {
                    item(key = "group-reports-read-only") {
                        InfoPanel(
                            title = "Read-only",
                            message = "This phone may view field-service reports but not change them.",
                            severity = InfoPanelSeverity.Info,
                        )
                    }
                }
            }
        }
        if (showStickySaveBar) {
            FieldServiceStickySaveBar(
                unsavedCount = unsavedCount,
                saving = saving,
                enabled = !saving && !loading && rows.isNotEmpty(),
                saveError = saveError,
                onDiscard = { confirmingDiscard = true },
                onSave = performSave,
            )
        }
    }
}

internal fun unsavedReportsCountLabel(count: Int): String =
    if (count == 1) "1 unsaved report" else "$count unsaved reports"

@Composable
private fun FieldServiceStickySaveBar(
    unsavedCount: Int,
    saving: Boolean,
    enabled: Boolean,
    saveError: String?,
    onDiscard: () -> Unit,
    onSave: () -> Unit,
) {
    Column(modifier = Modifier.fillMaxWidth()) {
        HorizontalDivider(color = MaterialTheme.colorScheme.outlineVariant)
        Surface(
            color = MaterialTheme.colorScheme.surfaceContainerLowest,
            contentColor = MaterialTheme.colorScheme.onSurface,
            shadowElevation = 4.dp,
            modifier = Modifier
                .fillMaxWidth()
                .testTag(FIELD_SERVICE_STICKY_SAVE_BAR_TAG),
        ) {
            Column(
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = Dimens.screenPadding, vertical = Dimens.spaceSm),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
            ) {
                saveError?.let { error ->
                    Text(
                        text = error,
                        style = MaterialTheme.typography.bodySmall,
                        color = MaterialTheme.colorScheme.error,
                        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                    )
                }
                FlowRow(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    itemVerticalAlignment = Alignment.CenterVertically,
                ) {
                    // Large text puts Discard under the count instead of squeezing it.
                    FlowRow(
                        itemVerticalAlignment = Alignment.CenterVertically,
                        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    ) {
                        Text(
                            text = unsavedReportsCountLabel(unsavedCount),
                            style = MaterialTheme.typography.titleSmall,
                            fontWeight = FontWeight.Bold,
                            color = MaterialTheme.colorScheme.onSurface,
                        )
                        TextButton(
                            onClick = onDiscard,
                            enabled = enabled,
                            modifier = Modifier
                                .heightIn(min = Dimens.minTouchTarget)
                                .testTag(FIELD_SERVICE_STICKY_DISCARD_TAG),
                        ) {
                            Text("Discard")
                        }
                    }
                    Button(
                        onClick = onSave,
                        enabled = enabled,
                        modifier = Modifier
                            .heightIn(min = Dimens.buttonHeight)
                            .testTag(FIELD_SERVICE_STICKY_SAVE_TAG),
                    ) {
                        Text(if (saving) "Saving…" else "Save reports")
                    }
                }
            }
        }
    }
}

/** Asks once more before what was typed goes: group reports, and the counts of an attendance week. */
@Composable
internal fun DiscardUnsavedDialog(
    title: String,
    message: String,
    onKeepEditing: () -> Unit,
    onDiscard: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onKeepEditing,
        properties = secureDialogProperties(),
        modifier = Modifier.testTag(DISCARD_DIALOG_TAG),
        title = {
            SecureDialogWindow()
            Text(title)
        },
        text = {
            Text(
                message,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        },
        confirmButton = {
            TextButton(
                onClick = onDiscard,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) {
                Text("Discard")
            }
        },
        dismissButton = {
            TextButton(
                onClick = onKeepEditing,
                modifier = Modifier.heightIn(min = Dimens.minTouchTarget),
            ) {
                Text("Keep editing")
            }
        },
    )
}

/**
 * One button that sends the month's report PDF to the share sheet.
 */
@Composable
private fun ShareReportButton(
    choices: List<ReportShareChoice>,
    periodLabel: String,
    busy: Boolean,
    onShare: (groupId: Int?) -> Unit,
) {
    var choosing by rememberSaveable { mutableStateOf(false) }
    var chosenGroup by rememberSaveable { mutableIntStateOf(ALL_GROUPS_KEY) }
    OutlinedButton(
        onClick = {
            if (choices.isEmpty()) {
                onShare(null)
            } else {
                chosenGroup = ALL_GROUPS_KEY
                choosing = true
            }
        },
        enabled = !busy,
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.buttonHeight)
            .testTag(FIELD_SERVICE_SHARE_PDF_TAG),
    ) {
        Text(if (busy) "Preparing PDF…" else "Share report PDF")
    }
    if (choosing) {
        AlertDialog(
            onDismissRequest = { choosing = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Share $periodLabel report")
            },
            text = {
                ScrollingDialogBody(problem = null) {
                    Text(
                        "A PDF in the secretary's layout, from the reports saved for $periodLabel. " +
                            "It lists publisher names and remarks, so send it only to the secretary.",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    Column(modifier = Modifier.selectableGroup()) {
                        choices.forEach { choice ->
                            SelectableChoiceRow(
                                title = choice.title,
                                explanation = null,
                                selected = (choice.groupId ?: ALL_GROUPS_KEY) == chosenGroup,
                                enabled = true,
                                onSelect = { chosenGroup = choice.groupId ?: ALL_GROUPS_KEY },
                            )
                        }
                    }
                }
            },
            confirmButton = {
                TextButton(
                    onClick = {
                        choosing = false
                        onShare(chosenGroup.takeIf { it != ALL_GROUPS_KEY })
                    },
                    modifier = Modifier.testTag(FIELD_SERVICE_SHARE_PDF_CONFIRM_TAG),
                ) { Text("Share") }
            },
            dismissButton = { TextButton(onClick = { choosing = false }) { Text("Cancel") } },
        )
    }
}

private const val ALL_GROUPS_KEY = -1

@Composable
private fun FieldServiceHeading(
    year: Int,
    monthValue: Int,
    today: LocalDate,
    loading: Boolean,
    onSelectPeriod: (year: Int, month: Int) -> Unit,
) {
    val known = fieldServicePeriodKnown(year, monthValue)
    val base = fieldServiceStepBase(year, monthValue, today)
    val previous = previousPeriod(base.year, base.monthValue)
    val next = nextPeriod(base.year, base.monthValue)
    MonthSelector(
        label = if (known) fieldServicePeriodLabel(year, monthValue) else LATEST_DUE_MONTH_LABEL,
        previousDescription = "Previous month, ${fieldServicePeriodLabel(previous.second, previous.first)}",
        nextDescription = "Next month, ${fieldServicePeriodLabel(next.second, next.first)}",
        enabled = !loading,
        onPrevious = { onSelectPeriod(previous.second, previous.first) },
        onNext = { onSelectPeriod(next.second, next.first) },
    )
}

@Composable
internal fun FieldServiceReportCard(
    item: EditableReport,
    isOwnRow: Boolean = false,
    /** The phone's own row, sent or corrected in My report at the top of the page: a line says so. */
    inMyReport: Boolean = false,
    enabled: Boolean,
    sentState: FieldServiceRowSentState?,
    showRemarks: Boolean,
    canRemind: Boolean = false,
    reminding: Boolean = false,
    reminded: Boolean = false,
    remindStatus: FieldServiceRemindStatus? = null,
    onRemind: (() -> Unit)? = null,
    onChange: (EditableReport) -> Unit,
) {
    AppCard(modifier = Modifier.testTag(fieldServiceReportCardTag(item.report.participantId))) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically,
        ) {
            if (item.report.participantActive && sentState == null && !isOwnRow) {
                Text(
                    item.report.displayName,
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier
                        .weight(1f)
                        .semantics { heading() },
                )
            } else {
                // One heading with its badges, so TalkBack reads "You" and the row's state with the name.
                FlowRow(
                    modifier = Modifier
                        .weight(1f)
                        .semantics(mergeDescendants = true) { heading() },
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    itemVerticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        item.report.displayName,
                        style = MaterialTheme.typography.titleMedium,
                    )
                    if (isOwnRow) {
                        StatusBadge(
                            kind = StatusKind.Neutral,
                            label = "You",
                        )
                    }
                    if (!item.report.participantActive) {
                        StatusBadge(
                            kind = StatusKind.Neutral,
                            label = "Inactive",
                        )
                    }
                    when (sentState) {
                        FieldServiceRowSentState.SENT -> StatusBadge(kind = StatusKind.Active, label = "Sent")
                        FieldServiceRowSentState.NOT_SENT -> StatusBadge(kind = StatusKind.NeedsReview, label = "Not sent yet")
                        FieldServiceRowSentState.MISSING -> StatusBadge(kind = StatusKind.Neutral, label = "Not sent")
                        null -> Unit
                    }
                }
            }
            val effectiveRemindStatus = remindStatus ?: when {
                canRemind && reminded -> FieldServiceRemindStatus.REMINDED
                canRemind -> FieldServiceRemindStatus.READY
                else -> null
            }
            when (effectiveRemindStatus) {
                FieldServiceRemindStatus.REMINDED -> {
                    Spacer(Modifier.width(Dimens.spaceSm))
                    Surface(
                        shape = RoundedCornerShape(percent = 50),
                        color = MaterialTheme.colorScheme.secondaryContainer,
                        contentColor = MaterialTheme.colorScheme.onSecondaryContainer,
                        modifier = Modifier.testTag(fieldServiceRemindedTag(item.report.participantId)),
                    ) {
                        Row(
                            modifier = Modifier.padding(horizontal = 12.dp, vertical = 6.dp),
                            horizontalArrangement = Arrangement.spacedBy(4.dp),
                            verticalAlignment = Alignment.CenterVertically,
                        ) {
                            Icon(
                                imageVector = AppIcons.Check,
                                contentDescription = null,
                                modifier = Modifier.size(16.dp),
                            )
                            Text(
                                "Reminded",
                                style = MaterialTheme.typography.labelMedium,
                            )
                        }
                    }
                }
                FieldServiceRemindStatus.NO_APP -> {
                    Spacer(Modifier.width(Dimens.spaceSm))
                    Text(
                        "No app",
                        style = MaterialTheme.typography.labelMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.testTag(fieldServiceNoAppTag(item.report.participantId)),
                    )
                }
                FieldServiceRemindStatus.READY -> {
                    if (onRemind != null) {
                        Spacer(Modifier.width(Dimens.spaceSm))
                        OutlinedButton(
                            onClick = onRemind,
                            enabled = !reminding,
                            shape = RoundedCornerShape(percent = 50),
                            contentPadding = PaddingValues(horizontal = 12.dp, vertical = 4.dp),
                            modifier = Modifier
                                .heightIn(min = 36.dp)
                                .testTag(fieldServiceRemindButtonTag(item.report.participantId))
                                .semantics { contentDescription = "Remind ${item.report.displayName}" },
                        ) {
                            Icon(
                                painter = painterResource(R.drawable.ic_nav_inbox),
                                contentDescription = null,
                                modifier = Modifier.size(16.dp),
                            )
                            Spacer(Modifier.width(4.dp))
                            Text(
                                if (reminding) "Sending…" else "Remind",
                                style = MaterialTheme.typography.labelMedium,
                            )
                        }
                    }
                }
                null -> Unit
            }
        }
        if (inMyReport) {
            Text(
                FIELD_SERVICE_OWN_ROW_NOTE,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        ToggleRow(
            title = "Shared in the ministry",
            explanation = null,
            checked = item.ministry,
            enabled = enabled,
            onCheckedChange = { onChange(item.copy(ministry = it)) },
        )
        ToggleRow(
            title = "Auxiliary pioneer",
            explanation = null,
            checked = item.pioneerAux,
            enabled = enabled,
            onCheckedChange = { onChange(item.copy(pioneerAux = it)) },
        )
        if (fieldServiceHoursNeeded(item.report.pioneerStatus, item.pioneerAux, item.hours)) {
            Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                OutlinedTextField(
                    value = item.hours,
                    onValueChange = { onChange(item.copy(hours = it)) },
                    enabled = enabled,
                    label = { Text("Hours") },
                    placeholder = { Text("Optional") },
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth(),
                )
                HoursPresetStepperRow(
                    hours = item.hours,
                    enabled = enabled,
                    onHoursChange = { onChange(item.copy(hours = it)) },
                )
            }
        }
        if (item.report.reportsCredit) {
            CreditHoursField(
                value = item.creditHours,
                enabled = enabled,
                onValueChange = { onChange(item.copy(creditHours = it)) },
            )
        }
        OutlinedTextField(
            value = item.bibleStudies,
            onValueChange = { value -> onChange(item.copy(bibleStudies = value.filter(Char::isDigit))) },
            enabled = enabled,
            label = { Text("Bible studies") },
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
            singleLine = true,
            modifier = Modifier.fillMaxWidth(),
        )
        if (showRemarks) {
            OutlinedTextField(
                value = item.remarks,
                onValueChange = { onChange(item.copy(remarks = it)) },
                enabled = enabled,
                label = { Text("Remarks") },
                placeholder = { Text("Optional") },
                minLines = 2,
                modifier = Modifier.fillMaxWidth(),
            )
        }
    }
}

/**
 * Whether a row shows its remarks. On a group leader's page a report he fills in carries no
 * remarks (WordPress refuses them with remarks_not_allowed; he tells the secretary directly), so
 * only a saved report shows its remarks, read-only, as WordPress sent them. Other pages always
 * show them.
 */
internal fun fieldServiceRowShowsRemarks(month: FieldServiceMonth, report: FieldServiceReport): Boolean =
    !month.groupLeaderAccess || report.id != null

internal fun fieldServiceHasUnsavedReports(loaded: List<FieldServiceReport>, editable: List<EditableReport>): Boolean =
    editable.size != loaded.size || editable.indices.any { !editable[it].sameAsLoaded(loaded[it]) }

/**
 * Whether a row holds nothing to save for [loaded]: it is as loaded, or it is a row with no
 * saved report on which only the "Auxiliary pioneer" tick an approved application put there
 * was taken off. That tick is a suggestion, not something saved, so taking it off leaves a
 * row Save has nothing to send for, and it is not unsaved work.
 */
internal fun EditableReport.sameAsLoaded(loaded: FieldServiceReport = report): Boolean {
    val start = loaded.toEditable()
    return this == start || (loaded.id == null && this == start.copy(pioneerAux = false))
}

/** The rows last on screen, kept across a reload of the same month (not state: it never redraws). */
private class TypedReports {
    var rows: List<EditableReport> = emptyList()
}

/**
 * The rows for [reports] as loaded. On a group leader's page ([groupLeaderAccess]) a report he
 * had typed for a publisher who still has none saved, in the same group, is kept across a
 * reload of the month, for example after WordPress refused a save because another report in it
 * had been sent meanwhile; a row saved since shows what was saved. Other pages start afresh.
 */
internal fun carryTypedGroupReports(
    previous: List<EditableReport>,
    reports: List<FieldServiceReport>,
    groupLeaderAccess: Boolean,
): List<EditableReport> {
    val loaded = reports.map { it.toEditable() }
    if (!groupLeaderAccess) return loaded
    val typed = previous
        .filter { it.report.id == null && !it.sameAsLoaded() }
        .associateBy { it.report.participantId }
    return loaded.map { row ->
        val kept = typed[row.report.participantId]
        if (kept != null && row.report.id == null && row.report.canEdit && kept.report.groupId == row.report.groupId) {
            kept.copy(report = row.report)
        } else {
            row
        }
    }
}

/**
 * Whether one row can be filled in on this page: as [fieldServiceRowEditable], except the phone's
 * own row while My report at the top of the page may change its report
 * ([FieldServiceSections.ownRowInMyReport]), which is sent or corrected only there. Otherwise (no
 * My report on the page, or a month it can't send) the own row is like any other.
 */
internal fun fieldServicePageRowEditable(
    month: FieldServiceMonth,
    sections: FieldServiceSections,
    report: FieldServiceReport,
    canWrite: Boolean,
): Boolean = report.participantId != sections.ownRowInMyReport && fieldServiceRowEditable(month, report, canWrite)

/**
 * Whether a row is the phone's own that could be filled in here but is left to My report at the
 * top of the page instead (also while My report is still loading): when it is the only report
 * missing, the foot of a group leader's page says every other one is sent.
 */
internal fun fieldServiceRowInMyReport(
    month: FieldServiceMonth,
    sections: FieldServiceSections,
    report: FieldServiceReport,
    canWrite: Boolean,
): Boolean = report.participantId == sections.ownRowInMyReport && fieldServiceRowEditable(month, report, canWrite)

/**
 * Whether the row's card says to send or correct it in My report ([FIELD_SERVICE_OWN_ROW_NOTE]): as
 * [fieldServiceRowInMyReport], once My report is known to send that month ([OwnReportAbove.SENDS]).
 */
internal fun fieldServiceRowPointsToMyReport(
    month: FieldServiceMonth,
    sections: FieldServiceSections,
    report: FieldServiceReport,
    canWrite: Boolean,
): Boolean = sections.ownReportAbove == OwnReportAbove.SENDS && fieldServiceRowInMyReport(month, sections, report, canWrite)

/**
 * Whether any row listed on the page can still be filled in here. The phone's own row is listed in
 * its group and counts like any other, except while My report at the top of the page may change
 * its report: then it is filled in only up there and does not count, so it never offers Save alone.
 */
internal fun fieldServiceAnyRowEditable(month: FieldServiceMonth, sections: FieldServiceSections, canWrite: Boolean): Boolean =
    (sections.own + sections.others).any { section ->
        section.reports.any { fieldServicePageRowEditable(month, sections, it, canWrite) }
    }

/**
 * The rows as the page shows and saves them: as typed, except the phone's own row while My report
 * at the top of the page may change its report ([ownRowInMyReport]), which shows what WordPress
 * sent and so is never sent from here, even with something typed in it before My report came.
 */
internal fun List<EditableReport>.withOwnRowAsLoaded(ownRowInMyReport: String?): List<EditableReport> =
    if (ownRowInMyReport == null) {
        this
    } else {
        map { if (it.report.participantId == ownRowInMyReport) it.report.toEditable() else it }
    }

/**
 * Whether a row starts with "Auxiliary pioneer" ticked: as its saved report says, or for a
 * publisher with none saved whose application for the month was approved (and who is no
 * pioneer). The tick alone is no change, so nothing is saved until something is typed.
 */
internal fun fieldServiceAuxiliaryDefault(report: FieldServiceReport): Boolean =
    report.pioneerAux || (report.id == null && report.auxiliaryApproved && (report.pioneerStatus ?: "none") == "none")

internal fun FieldServiceReport.toEditable(): EditableReport = EditableReport(
    report = this,
    ministry = ministry,
    pioneerAux = fieldServiceAuxiliaryDefault(this),
    bibleStudies = if (bibleStudies == 0) "" else bibleStudies.toString(),
    hours = hours.orEmpty(),
    remarks = remarks.orEmpty(),
    creditHours = creditHours.orEmpty(),
)

internal data class FieldServiceSaveValidation(
    val inputs: List<FieldServiceReportInput>,
    val error: String?,
)

/**
 * Checks the changed rows and builds what Save sends. On a group leader's page
 * ([groupLeaderAccess]) each report he fills in is one sent from an app, so it follows the rules
 * the publisher's own report form does (WordPress checks them too, and would refuse the whole
 * batch): at most 744 hours, hours only from a pioneer or an auxiliary pioneer, and "Shared in
 * the ministry" ticked by itself when Bible studies, hours or auxiliary pioneering are reported.
 * It carries no remarks: they are sent as "" whatever a row holds (WordPress refuses any with
 * remarks_not_allowed). Each refusal names the publisher. An administrator's page keeps its own,
 * wider checks.
 */
internal fun List<EditableReport>.validateReportsForSave(groupLeaderAccess: Boolean = false): FieldServiceSaveValidation {
    val inputs = mutableListOf<FieldServiceReportInput>()
    for (item in this) {
        if (item.sameAsLoaded()) continue
        val name = item.report.displayName
        val bibleStudies = when {
            item.bibleStudies.isBlank() -> 0
            else -> item.bibleStudies.toIntOrNull()?.takeIf { it in 0..999 }
                ?: return FieldServiceSaveValidation(emptyList(), "Check the Bible study count for $name.")
        }
        val hours = item.hours.trim().ifEmpty { null }?.also { value ->
            val valid = FIELD_SERVICE_HOURS_PATTERN.matches(value) &&
                (!groupLeaderAccess || value.toBigDecimal() <= BigDecimal(GROUP_LEADER_MAX_HOURS))
            if (!valid) {
                return FieldServiceSaveValidation(
                    emptyList(),
                    if (groupLeaderAccess) {
                        "Enter hours for $name as a number from 0 to $GROUP_LEADER_MAX_HOURS, for example 12 or 12.5."
                    } else {
                        "Check the hours for $name."
                    },
                )
            }
        }
        if (groupLeaderAccess && hours != null && (item.report.pioneerStatus ?: "none") == "none" && !item.pioneerAux) {
            return FieldServiceSaveValidation(
                emptyList(),
                "Only pioneers and auxiliary pioneers report hours. Clear the hours for $name, or tick Auxiliary pioneer.",
            )
        }
        val credit = item.creditHours.trim().ifEmpty { null }?.takeIf { item.report.reportsCredit }?.also { value ->
            if (!FIELD_SERVICE_HOURS_PATTERN.matches(value) || value.toBigDecimal() > BigDecimal(GROUP_LEADER_MAX_HOURS)) {
                return FieldServiceSaveValidation(
                    emptyList(),
                    "Enter credit hours for $name as a number from 0 to $GROUP_LEADER_MAX_HOURS, for example 12 or 12.5.",
                )
            }
        }?.takeIf { it.toBigDecimal() > BigDecimal.ZERO }
        val remarks = if (groupLeaderAccess) "" else item.remarks.trim()
        if (remarks.length > 1_000) {
            return FieldServiceSaveValidation(emptyList(), "Remarks are too long for $name.")
        }
        val empty = !item.ministry && !item.pioneerAux && bibleStudies == 0 &&
            hours == null && credit == null && remarks.isEmpty()
        if (empty && item.report.id == null) continue
        // As on the publisher's own form: reporting anything means he shared in the ministry.
        val ministry = item.ministry ||
            (groupLeaderAccess && selfReportImpliesMinistry(bibleStudies, item.pioneerAux, hours?.toBigDecimal()))
        inputs.add(
            FieldServiceReportInput(
                participantId = item.report.participantId,
                groupId = item.report.groupId,
                ministry = ministry,
                bibleStudies = bibleStudies,
                hours = hours,
                pioneerAux = item.pioneerAux,
                remarks = remarks,
                clear = empty,
                // No box, nothing said: WordPress keeps the credit hours it has.
                credit = CreditHoursInput(credit).takeIf { item.report.reportsCredit },
            ),
        )
    }
    if (inputs.isEmpty()) {
        return FieldServiceSaveValidation(emptyList(), "No changes to save.")
    }
    if (inputs.size > 250) {
        return FieldServiceSaveValidation(emptyList(), "Too many reports changed at once. Save in smaller batches.")
    }
    return FieldServiceSaveValidation(inputs, null)
}

/** The most hours a report sent from an app may hold, as on the publisher's own form. */
private const val GROUP_LEADER_MAX_HOURS = 744

internal const val LATEST_DUE_MONTH_LABEL = "Latest month due"

internal const val GROUP_LEADER_SAVE_NOTE =
    "Sent reports can't be changed here. A report you fill in is recorded as sent by you. " +
        "Remarks can't be added to it: tell the secretary directly."

/** On the phone's own row while My report at the top of the page can send or correct that month. */
internal const val FIELD_SERVICE_OWN_ROW_NOTE = "Send or correct your own report in My report above."

/** Whether a row on a group leader's page has a saved report; other pages show no badge. */
internal enum class FieldServiceRowSentState {
    SENT,

    /** None saved yet, and he may fill it in: "Not sent yet". */
    NOT_SENT,

    /** None saved, in a month he may no longer fill in (WordPress says so per row): "Not sent". */
    MISSING,
}

internal fun fieldServiceRowSentState(month: FieldServiceMonth, report: FieldServiceReport): FieldServiceRowSentState? =
    when {
        !month.groupLeaderAccess -> null
        report.id != null -> FieldServiceRowSentState.SENT
        report.canEdit -> FieldServiceRowSentState.NOT_SENT
        else -> FieldServiceRowSentState.MISSING
    }

/** What the foot of a group leader's page offers, below the reports. */
internal enum class GroupLeaderPageFoot {
    /** A report can still be filled in: Save. */
    SAVE,

    /** Every publisher listed has one. */
    ALL_SENT,

    /** Every publisher listed has one but the leader himself, whose report is left to My report above: no Save. */
    OTHERS_SENT,

    /** Some are missing, but the month can no longer be filled in here: no Save. */
    CLOSED,

    /** A month still to come (the arrows step past this month): nothing to fill in yet, no Save. */
    NOT_STARTED,
}

/**
 * The foot of a group leader's page. WordPress says per row what may be filled in; when nothing
 * may, a month from this one on (by [today]) has not started yet, and an earlier one is closed.
 * His own row, left to My report at the top of the page, never offers Save; when it is the only
 * report still to send the foot says every other one is sent.
 * Near midnight on the 1st the site's day may differ from the phone's: a month WordPress has not
 * opened yet then still reads as not started, and one it has closed as closed.
 */
internal fun groupLeaderPageFoot(
    month: FieldServiceMonth,
    sections: FieldServiceSections,
    canWrite: Boolean,
    today: LocalDate,
): GroupLeaderPageFoot {
    val listed = (sections.own + sections.others).flatMap { it.reports }
    return when {
        fieldServiceAnyRowEditable(month, sections, canWrite) -> GroupLeaderPageFoot.SAVE
        listed.all { it.id != null } -> GroupLeaderPageFoot.ALL_SENT
        listed.all { it.id != null || fieldServiceRowInMyReport(month, sections, it, canWrite) } -> GroupLeaderPageFoot.OTHERS_SENT
        fieldServicePeriodKnown(month.year, month.month) && YearMonth.of(month.year, month.month) >= YearMonth.from(today) ->
            GroupLeaderPageFoot.NOT_STARTED
        else -> GroupLeaderPageFoot.CLOSED
    }
}

internal const val GROUP_LEADER_OTHERS_SENT_TITLE = "All other reports sent"

internal const val GROUP_LEADER_MONTH_CLOSED_TITLE = "This month is closed"
internal const val GROUP_LEADER_MONTH_CLOSED_MESSAGE =
    "Only last month's and this month's reports can be filled in here. Ask the secretary about any still missing."
internal const val GROUP_LEADER_MONTH_NOT_STARTED_TITLE = "This month has not started"
internal const val GROUP_LEADER_MONTH_NOT_STARTED_MESSAGE = "Reports for this month can be filled in from the 1st."

internal fun fieldServicePeriodKnown(year: Int, monthValue: Int): Boolean =
    year in 2000..2200 && monthValue in 1..12

internal fun fieldServiceStepBase(year: Int, monthValue: Int, today: LocalDate): YearMonth =
    if (fieldServicePeriodKnown(year, monthValue)) YearMonth.of(year, monthValue) else YearMonth.from(today).minusMonths(1)

internal fun fieldServicePeriodLabel(year: Int, monthValue: Int): String {
    if (!fieldServicePeriodKnown(year, monthValue)) return "Select a month"
    val name = Month.of(monthValue).getDisplayName(TextStyle.FULL, Locale.getDefault())
    return "$name $year"
}

internal fun previousPeriod(year: Int, monthValue: Int): Pair<Int, Int> =
    if (monthValue <= 1) 12 to (year - 1).coerceAtLeast(2000) else (monthValue - 1) to year

internal fun nextPeriod(year: Int, monthValue: Int): Pair<Int, Int> =
    if (monthValue >= 12) 1 to (year + 1).coerceAtMost(2200) else (monthValue + 1) to year

internal fun fieldServiceHoursNeeded(pioneerStatus: String?, auxiliary: Boolean, hours: String): Boolean =
    pioneerStatus != "none" || auxiliary || hours.isNotBlank()

private val FIELD_SERVICE_HOURS_PATTERN = Regex("\\d{1,6}(\\.\\d{1,2})?")

internal fun filterAdminFieldServiceSections(
    sections: FieldServiceSections,
    effectiveGroupId: Int,
    statusFilter: FieldServiceReportFilter,
    searchQuery: String,
): List<FieldServiceGroupSection> {
    val needle = searchQuery.trim()
    val combined = sections.own + sections.others
    val groupFiltered = if (effectiveGroupId > 0) {
        combined.filter { it.groupId == effectiveGroupId }
    } else {
        combined
    }
    return groupFiltered.mapNotNull { sec ->
        val rowsInSec = sec.reports.filter { rep ->
            val matchesStatus = when (statusFilter) {
                FieldServiceReportFilter.ALL -> true
                FieldServiceReportFilter.MISSING -> rep.id == null && rep.participantActive
                FieldServiceReportFilter.REPORTED -> rep.id != null
            }
            matchesStatus && (needle.isEmpty() || rep.displayName.contains(needle, ignoreCase = true))
        }
        if (rowsInSec.isEmpty()) null else sec.copy(reports = rowsInSec)
    }
}

internal fun adminFieldServiceMatchSummary(visibleCount: Int, totalInGroupCount: Int): String =
    "Showing $visibleCount of $totalInGroupCount ${if (totalInGroupCount == 1) "publisher" else "publishers"}"

@Composable
private fun AdminFieldServiceGroupFilterRow(
    groups: List<TerritoryGroup>,
    selectedGroupId: Int,
    onSelect: (Int) -> Unit,
) {
    FlowRow(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        FilterChip(
            selected = selectedGroupId == 0,
            onClick = { onSelect(0) },
            label = { Text("All groups (${groups.size})") },
        )
        groups.forEach { group ->
            FilterChip(
                selected = selectedGroupId == group.id,
                onClick = { onSelect(group.id) },
                label = { Text(group.label) },
            )
        }
    }
}

@Composable
private fun AdminFieldServiceStatusFilterRow(
    totalCount: Int,
    missingCount: Int,
    reportedCount: Int,
    selected: FieldServiceReportFilter,
    onSelect: (FieldServiceReportFilter) -> Unit,
) {
    FlowRow(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        FilterChip(
            selected = selected == FieldServiceReportFilter.ALL,
            onClick = { onSelect(FieldServiceReportFilter.ALL) },
            label = { Text("All ($totalCount)") },
        )
        FilterChip(
            selected = selected == FieldServiceReportFilter.MISSING,
            onClick = { onSelect(FieldServiceReportFilter.MISSING) },
            label = { Text("Missing ($missingCount)") },
        )
        FilterChip(
            selected = selected == FieldServiceReportFilter.REPORTED,
            onClick = { onSelect(FieldServiceReportFilter.REPORTED) },
            label = { Text("Reported ($reportedCount)") },
        )
    }
}

internal val LocalFieldServiceSummaryCompositionCounter = staticCompositionLocalOf<(() -> Unit)?> { null }

@Composable
private fun FieldServiceSummaryCard(
    title: String,
    summary: FieldServiceSummary,
    branchReportNote: String?,
) {
    LocalFieldServiceSummaryCompositionCounter.current?.invoke()
    AppCard {
        Text(
            title,
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier.semantics { heading() },
        )
        val inactiveNote = if (summary.inactiveReportedCount > 0) {
            ", ${summary.inactiveReportedCount} inactive reported"
        } else {
            ""
        }
        val notSharedNote = if (summary.notSharedCount > 0) ", ${summary.notSharedCount} did not share" else ""
        Text(
            "Active publishers reported: ${summary.reportedCount} of ${summary.activeTotal} " +
                "(${summary.missingCount} missing$notSharedNote$inactiveNote)",
            style = MaterialTheme.typography.bodyMedium,
        )
        Text(
            "Regular / special pioneers: ${summary.regularPioneerCount} \u00b7 " +
                "${formatFieldServiceTotalHours(summary.regularPioneerHours)} hrs \u00b7 ${summary.regularPioneerStudies} studies",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Text(
            "Auxiliary pioneers: ${summary.auxPioneerCount} \u00b7 " +
                "${formatFieldServiceTotalHours(summary.auxPioneerHours)} hrs \u00b7 ${summary.auxPioneerStudies} studies",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Text(
            "Publishers: ${summary.publisherCount} \u00b7 ${summary.publisherStudies} studies",
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
        Text(
            "Total hours: ${formatFieldServiceTotalHours(summary.totalHours)} \u00b7 Total Bible studies: ${summary.totalStudies}",
            style = MaterialTheme.typography.bodyMedium,
        )
        if (summary.totalCredit > BigDecimal.ZERO) {
            Text(
                "Credit hours, not in the hours above: ${formatFieldServiceTotalHours(summary.totalCredit)}",
                style = MaterialTheme.typography.bodyMedium,
            )
        }
        if (branchReportNote != null) {
            Text(branchReportNote, style = MaterialTheme.typography.bodyMedium)
        }
    }
}
