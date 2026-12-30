package za.org.congregationassistant.ui.screens

import android.os.Build
import android.widget.Toast
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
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
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.saveable.rememberSaveable
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLocale
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlin.coroutines.cancellation.CancellationException
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.delay
import kotlinx.coroutines.ensureActive
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.ConfiguredSupportRole
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.DraftTalkRole
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.StudentSlip
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.SupportCopy
import za.org.congregationassistant.data.SupportPolicy
import za.org.congregationassistant.data.assignmentTitle
import za.org.congregationassistant.data.classroomLabel
import za.org.congregationassistant.data.draftMonth
import za.org.congregationassistant.data.hidesNames
import za.org.congregationassistant.data.holder
import za.org.congregationassistant.ui.DRAFT_LABEL
import za.org.congregationassistant.ui.MIDWEEK_MEETING
import za.org.congregationassistant.ui.MOBILE_ADMIN_UPDATE_MESSAGE
import za.org.congregationassistant.ui.NOT_PUBLISHED_TEXT
import za.org.congregationassistant.ui.ScheduleHistoryTarget
import za.org.congregationassistant.ui.WEEKEND_MEETING
import za.org.congregationassistant.ui.canUseMobileAdminChanges
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.InsetPanel
import za.org.congregationassistant.ui.components.LoadErrorPanel
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.draftMarkedText
import za.org.congregationassistant.ui.draftMonthLabel
import za.org.congregationassistant.ui.scheduleHistoryTargets
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.Dimens

internal const val SCHEDULE_PULL_TO_REFRESH_TAG = "schedule-pull-to-refresh"

private data class VisibleScheduleFilter(
    val weekStart: LocalDate?,
)

@Composable
fun ScheduleScreen(
    schedule: Schedule?,
    loading: Boolean,
    scopes: List<String>,
    selectedWeekStart: LocalDate = scheduleWeekStart(LocalDate.now()),
    currentWeekStart: LocalDate = selectedWeekStart,
    showAllWeeks: Boolean = true,
    onSelectedWeekChange: (LocalDate) -> Unit = {},
    onShowCurrentWeek: () -> Unit = {},
    onShowAllWeeks: () -> Unit = {},
    onRefresh: () -> Unit,
    onChangeAssignment: (MeetingPart, AssignmentSlot) -> Unit,
    onChangeServiceAssignment: (ServiceAssignment) -> Unit,
    onChangePublicTalkAssignment: (PublicTalk, String) -> Unit,
    onChangeConductor: (WeekendMeeting) -> Unit = {},
    /** Opens Add public talk for the circuit overseer's own talk, to choose its chairman and reader. */
    onChooseVisitPeople: (WeekendMeeting) -> Unit = {},
    /** Offer (true) or withdraw (false) hospitality for a visiting speaker. */
    onPublicTalkHospitality: ((PublicTalk, Boolean) -> Unit)? = null,
    publicTalkSaving: Boolean = false,
    onChangeSupportAssignment: (MeetingWeek, SupportAssignment) -> Unit = { _, _ -> },
    editMode: Boolean = false,
    onEditModeChange: (Boolean) -> Unit = {},
    onOpenHistory: (ScheduleHistoryTarget) -> Unit = {},
    listState: LazyListState = rememberLazyListState(),
    /** Mark a publisher's "can't do this part" notice handled; null hides the button. */
    onMarkNoticeHandled: ((String) -> Unit)? = null,
    noticeSaving: Boolean = false,
    /** Share a single-page S-89 student assignment slip PDF; null hides the PDF share button. */
    onShareStudentSlipPdf: ((StudentSlip) -> Unit)? = null,
    studentSlipPdfBusy: Boolean = false,
    /**
     * An assignment or meeting to open at, as an Overview card names it (see ScheduleFocus.kt):
     * once the schedule shows it, the list scrolls to it and highlights it briefly. Null opens
     * the week at its top. The caller keeps it until [onFocusHandled], so a schedule shown
     * again meanwhile (the phone turned) places it again.
     */
    focus: String? = null,
    /**
     * The schedule is done with [focus]: its highlight has ended, it isn't on this view of the
     * schedule, or the person scrolled the list themselves. The caller forgets it.
     */
    onFocusHandled: () -> Unit = {},
    /** Linked participant id for this phone; highlights matching schedule rows. */
    ownParticipantId: String? = null,
    /** Opens the names that wait in one month of a schedule this account plans, to publish them. */
    onPublishDraft: (DraftKind, YearMonth) -> Unit = { _, _ -> },
    /** The schedules this phone may publish. */
    publishableDrafts: Set<DraftKind> = emptySet(),
) {
    val adminChangesSupported = canUseMobileAdminChanges(schedule)
    val publisherNotices = schedule?.publisherNotices.orEmpty()
    val noticedParts = remember(publisherNotices) { publisherNotices.map { it.target }.toSet() }
    val hasAdminMutationScope = scopes.any {
        it == "schedule:swap" || it == "service-schedule:swap" || it == "public-talks:swap" ||
            it == "support-roster:swap"
    }
    val editing = editMode && hasAdminMutationScope && adminChangesSupported
    val canChangeMeeting = !loading && editing && "schedule:swap" in scopes
    val canChangeService = !loading && editing && "service-schedule:swap" in scopes
    val canChangeSupport = !loading && editing && "support-roster:swap" in scopes
    val canChangePublicTalk =
        !loading &&
            editing &&
            schedule?.canManagePublicTalks == true &&
            "public-talks:swap" in scopes
    val visibleSections = remember(schedule, selectedWeekStart, showAllWeeks, canChangeSupport) {
        schedule?.let {
            scheduleSectionsForWeek(
                schedule = it,
                selectedWeekStart = if (showAllWeeks) null else selectedWeekStart,
                canChangeSupport = canChangeSupport,
            )
        }
    }
    val visibleFilter = VisibleScheduleFilter(
        weekStart = if (showAllWeeks) null else scheduleWeekStart(selectedWeekStart),
    )
    val leads = scheduleLeads(
        loaded = schedule != null,
        hasNotices = publisherNotices.isNotEmpty(),
        adminScope = hasAdminMutationScope,
        adminChangesSupported = adminChangesSupported,
        empty = visibleSections?.isEmpty == true,
    )
    val entries = remember(visibleSections, schedule?.terminology) {
        if (schedule != null && visibleSections != null) scheduleEntries(visibleSections, schedule.terminology) else emptyList()
    }
    var previousVisibleFilter by remember { mutableStateOf<VisibleScheduleFilter?>(null) }
    val weekFilterIndex = leads.indexOf(ScheduleLead.WEEK_FILTER).coerceAtLeast(0)
    val focusState = remember { ScheduleFocusState() }
    LaunchedEffect(visibleFilter) {
        val previous = previousVisibleFilter
        previousVisibleFilter = visibleFilter
        if (previous != null && previous != visibleFilter) {
            focusState.endHighlight()
            if (focus == null) listState.scrollToItem(weekFilterIndex)
        }
    }
    val focusHandled by rememberUpdatedState(onFocusHandled)
    val currentFocus by rememberUpdatedState(focus)
    LaunchedEffect(focus, entries, leads, loading) {
        val target = focus ?: return@LaunchedEffect
        val entryKey = visibleSections?.let { scheduleFocusEntryKey(target, it) }
        val entryIndex = entries.indexOfFirst { it.key == entryKey }
        if (entryKey == null || entryIndex < 0) {
            if (!loading) focusHandled()
            return@LaunchedEffect
        }
        val shown = try {
            focusState.scrollTo(listState, target, leads.size + entryIndex, entryKey)
        } catch (refused: CancellationException) {
            currentCoroutineContext().ensureActive()
            false
        }
        if (!shown) focusHandled()
    }
    LaunchedEffect(listState) {
        snapshotFlow { listState.isScrollInProgress }.collect { scrolling ->
            if (scrolling && !focusState.placing && currentFocus != null) focusHandled()
        }
    }
    LaunchedEffect(focusState.highlighted) {
        val shown = focusState.highlighted ?: return@LaunchedEffect
        delay(SCHEDULE_HIGHLIGHT_MILLIS)
        focusState.endHighlight(shown)
        if (currentFocus == shown) focusHandled()
    }
    val weekBounds = remember(schedule) { scheduleWeekBounds(schedule) }
    val swipeToPreviousWeek = rememberUpdatedState<() -> Unit> {
        val start = scheduleWeekStart(selectedWeekStart)
        if (!showAllWeeks && weekBounds != null && start > weekBounds.first) {
            onSelectedWeekChange(start.minusWeeks(1))
        }
    }
    val swipeToNextWeek = rememberUpdatedState<() -> Unit> {
        val start = scheduleWeekStart(selectedWeekStart)
        if (!showAllWeeks && weekBounds != null && start < weekBounds.last) {
            onSelectedWeekChange(start.plusWeeks(1))
        }
    }
    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { refreshScheduleIfIdle(loading, onRefresh) },
        modifier = Modifier
            .fillMaxSize()
            .testTag(SCHEDULE_PULL_TO_REFRESH_TAG),
    ) {
        CompositionLocalProvider(
            LocalNoticedParts provides noticedParts,
            LocalScheduleFocus provides focusState,
            LocalOwnParticipantId provides ownParticipantId,
        ) {
            LazyColumn(
                modifier = Modifier
                    .weekSwipe(swipeToPreviousWeek, swipeToNextWeek)
                    .onGloballyPositioned { focusState.listCoordinates = it },
                state = listState,
                contentPadding = PaddingValues(
                    horizontal = Dimens.screenPadding,
                    vertical = Dimens.screenPaddingVertical,
                ),
                verticalArrangement = Arrangement.spacedBy(Dimens.listSpacing),
            ) {
                leads.forEach { lead ->
                    // Only the notices card is keyed (see ScheduleLead).
                    item(key = PUBLISHER_NOTICES_ITEM_KEY.takeIf { lead == ScheduleLead.NOTICES }) {
                        when (lead) {
                            ScheduleLead.NOTICES -> PublisherNoticesCard(
                                notices = publisherNotices,
                                terminology = requireNotNull(schedule).terminology,
                                busy = noticeSaving || loading,
                                onMarkHandled = { id -> onMarkNoticeHandled?.invoke(id) },
                            )
                            ScheduleLead.WEEK_FILTER -> ScheduleWeekFilterCard(
                                selectedWeekStart = selectedWeekStart,
                                currentWeekStart = currentWeekStart,
                                showAllWeeks = showAllWeeks,
                                bounds = weekBounds,
                                onSelectedWeekChange = onSelectedWeekChange,
                                onShowCurrentWeek = onShowCurrentWeek,
                                onShowAllWeeks = onShowAllWeeks,
                            )
                            ScheduleLead.EDIT_MODE -> ScheduleEditModeCard(
                                editMode = editMode,
                                enabled = !loading,
                                showsLockedMonth = editing && visibleSections?.showsLockedMonth == true,
                                onEditModeChange = onEditModeChange,
                                historyTargets = if (editing) {
                                    scheduleHistoryTargets(requireNotNull(schedule), selectedWeekStart, scopes)
                                } else {
                                    emptyList()
                                },
                                onOpenHistory = onOpenHistory,
                            )
                            ScheduleLead.UPDATE_NEEDED -> InfoPanel(
                                title = "Schedule changes need an update",
                                message = MOBILE_ADMIN_UPDATE_MESSAGE,
                                severity = InfoPanelSeverity.Info,
                            )
                            ScheduleLead.UNAVAILABLE -> if (loading) {
                                InfoPanel(
                                    title = "Loading schedule",
                                    message = scheduleLoadMessage(loading = true),
                                    severity = InfoPanelSeverity.Info,
                                )
                            } else {
                                LoadErrorPanel(
                                    title = "Schedule unavailable",
                                    message = "Couldn’t load the meeting schedule. Check your connection and try again.",
                                    loading = false,
                                    onRetry = onRefresh,
                                )
                            }
                            ScheduleLead.EMPTY -> AppCard {
                                Text(
                                    if (showAllWeeks) {
                                        "No schedules have been added for these dates."
                                    } else {
                                        "No schedule items for this week."
                                    },
                                    style = MaterialTheme.typography.bodyLarge,
                                )
                            }
                        }
                    }
                }
                if (schedule != null) {
                    val siteToday = schedule.siteToday?.let(::parseScheduleDateOrNull)
                    items(entries, key = { it.key }) { entry ->
                        when (entry) {
                            is ScheduleEntry.Draft -> ScheduleDraftBar(
                                draft = entry.draft,
                                today = siteToday,
                                enabled = !loading,
                                onPublish = { onPublishDraft(entry.draft.kind, entry.draft.month) }
                                    .takeIf { entry.draft.kind in publishableDrafts },
                            )
                            is ScheduleEntry.NotPublished -> NotPublishedCard(entry.kind, entry.month)
                            is ScheduleEntry.Heading -> SectionHeading(entry.title)
                            is ScheduleEntry.SpecialEventBanner -> SpecialEventBannerCard(entry.event)
                            is ScheduleEntry.Midweek -> WeekCard(
                                week = entry.week,
                                terminology = schedule.terminology,
                                siteToday = siteToday,
                                notPublished = schedule.hidesNames(DraftKind.MIDWEEK, entry.week.draftMonth),
                                canChange = canChangeMeeting,
                                onChangeAssignment = onChangeAssignment,
                                onShareStudentSlipPdf = onShareStudentSlipPdf,
                                studentSlipPdfBusy = studentSlipPdfBusy,
                            )
                            is ScheduleEntry.Support -> SupportTeamCard(
                                team = entry.team,
                                terminology = schedule.terminology,
                                siteToday = siteToday,
                                notPublished = schedule.hidesNames(DraftKind.SUPPORT, entry.team.week.draftMonth),
                                onChangeAssignment = onChangeSupportAssignment,
                            )
                            is ScheduleEntry.CancelledWeekend -> CancelledWeekendCard(
                                week = entry.week,
                                terminology = schedule.terminology,
                                siteToday = siteToday,
                            )
                            is ScheduleEntry.Weekend -> WeekendProgrammeCard(
                                weekend = entry.weekend,
                                // While another talk is still planned that day, its chairman and reader are on its own card.
                                showChairman = entry.weekend.circuitVisit != null && schedule.canManagePublicTalks && !entry.talkPlanned,
                                terminology = schedule.terminology,
                                siteToday = siteToday,
                                talkNotPublished = schedule.hidesTalkOn(entry.weekend.date),
                                canChange = canChangePublicTalk,
                                onChangeConductor = onChangeConductor,
                                onChooseVisitPeople = onChooseVisitPeople,
                            )
                            is ScheduleEntry.Talk -> {
                                val talk = entry.talk.asVisitTalk(entry.weekend?.circuitVisit)
                                PublicTalkCard(
                                    talk = talk,
                                    publicTalkLabel = schedule.terminology.publicTalkLabel,
                                    siteToday = siteToday,
                                    canChange = canChangePublicTalk,
                                    onChange = onChangePublicTalkAssignment,
                                    hospitalitySaving = publicTalkSaving,
                                    onHospitality = onPublicTalkHospitality?.let { set -> { offer: Boolean -> set(talk, offer) } },
                                    upcoming = schedule.siteToday?.let { today -> talk.date >= today } ?: true,
                                    weekend = entry.weekend,
                                    ownTalkPlanned = schedule.publicTalks.hasHeldTalkOn(talk.date),
                                    onChangeConductor = onChangeConductor,
                                )
                            }
                            is ScheduleEntry.Service -> ServiceAssignmentCard(
                                assignment = entry.assignment,
                                siteToday = siteToday,
                                notPublished = schedule.hidesNames(DraftKind.SERVICE, entry.assignment.draftMonth),
                                canChange = canChangeService,
                                onChange = onChangeServiceAssignment,
                            )
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun SpecialEventBannerCard(event: za.org.congregationassistant.data.PublicSpecialEvent) {
    AppCard(
        modifier = Modifier
            .testTag("schedule-special-event-${event.id}")
            .semantics(mergeDescendants = true) {},
        containerColor = MaterialTheme.colorScheme.secondaryContainer,
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
    ) {
        Text(
            event.type.defaultLabel.uppercase(Locale.ENGLISH),
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.onSecondaryContainer,
            fontWeight = FontWeight.Bold,
        )
        Text(
            event.label,
            style = MaterialTheme.typography.titleMedium,
            color = MaterialTheme.colorScheme.onSecondaryContainer,
            fontWeight = FontWeight.Bold,
        )
        Text(
            formatGroupVisitDateRange(event.startDate, event.endDate),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSecondaryContainer,
        )
        specialEventCancelsText(event)?.let { cancels ->
            Text(
                cancels,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSecondaryContainer,
            )
        }
    }
}

@Composable
private fun ScheduleEditModeCard(
    editMode: Boolean,
    enabled: Boolean,
    /** An archived month is among what the schedule shows, and this phone could change it otherwise. */
    showsLockedMonth: Boolean,
    onEditModeChange: (Boolean) -> Unit,
    historyTargets: List<ScheduleHistoryTarget>,
    onOpenHistory: (ScheduleHistoryTarget) -> Unit,
) {
    var choosingHistory by remember { mutableStateOf(false) }
    AppCard(contentPadding = PaddingValues(vertical = Dimens.spaceXs)) {
        ToggleRow(
            title = "Edit mode",
            explanation = editModeExplanation(showsLockedMonth).takeIf { editMode },
            checked = editMode,
            enabled = enabled,
            onCheckedChange = onEditModeChange,
        )
        if (historyTargets.isNotEmpty()) {
            OutlinedButton(
                onClick = {
                    historyTargets.singleOrNull()?.let(onOpenHistory) ?: run { choosingHistory = true }
                },
                enabled = enabled,
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = Dimens.cardPadding)
                    .padding(bottom = Dimens.spaceSm)
                    .heightIn(min = Dimens.buttonHeight),
            ) {
                Text("Change history")
            }
        }
    }
    if (choosingHistory) {
        AlertDialog(
            onDismissRequest = { choosingHistory = false },
            properties = secureDialogProperties(),
            title = {
                SecureDialogWindow()
                Text("Which history?")
            },
            text = {
                Column(
                    modifier = Modifier.verticalScroll(rememberScrollState()),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                ) {
                    historyTargets.forEach { target ->
                        OutlinedButton(
                            onClick = {
                                choosingHistory = false
                                onOpenHistory(target)
                            },
                            modifier = Modifier
                                .fillMaxWidth()
                                .heightIn(min = Dimens.buttonHeight),
                        ) {
                            Text(target.title)
                        }
                    }
                }
            },
            confirmButton = {},
            dismissButton = {
                TextButton(onClick = { choosingHistory = false }) { Text("Cancel") }
            },
        )
    }
}

internal fun refreshScheduleIfIdle(
    loading: Boolean,
    onRefresh: () -> Unit,
) {
    if (!loading) onRefresh()
}

internal fun scheduleLoadMessage(loading: Boolean): String =
    if (loading) {
        "Loading the meeting schedule…"
    } else {
        "The schedule isn’t available yet. Select Refresh to try again."
    }

@Composable
private fun WeekCard(
    week: MeetingWeek,
    terminology: ScheduleTerminology,
    siteToday: LocalDate?,
    /** Its month is not published, and this phone gets no name that waits. */
    notPublished: Boolean,
    canChange: Boolean,
    onChangeAssignment: (MeetingPart, AssignmentSlot) -> Unit,
    onShareStudentSlipPdf: ((StudentSlip) -> Unit)? = null,
    studentSlipPdfBusy: Boolean = false,
) {
    val anchor = "week:${week.id}"
    val focus = LocalScheduleFocus.current
    val highlight = scheduleHighlightFraction(focus, anchor)
    val meetingDate = parseScheduleDateOrNull(week.meetingDate)
    val isToday = meetingDate != null && meetingDate == siteToday

    AppCard(
        modifier = Modifier.scheduleAnchor(focus, anchor),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        highlightBorder = scheduleHighlightBorder(highlight),
    ) {
        val locale = LocalLocale.current.platformLocale
        ScheduleDateCardHeader(
            date = meetingDate,
            isToday = isToday,
            eyebrow = terminology.midweekMeetingLabel.uppercase(locale),
            dateText = friendlyDate(week.meetingDate),
            focusAnchors = listOf(anchor),
            dateIsHeading = true,
        ) {
            MeetingWeekBadges(week, cancelledLabel = "Meeting cancelled".takeIf { week.cancels(MIDWEEK_MEETING) })
        }

        if (canChange) {
            actionReasonText(week.actionReasonCode, week.actionReason)?.let { reason ->
                ActionReason(reason, lockedMonth = week.draftMonth.takeIf { isArchivedMonth(week.actionReasonCode) })
            }
        }
        val showsProgramme = showsMidweekProgramme(week)
        if (showsProgramme && week.bibleReading.isNotBlank()) {
            Text("Bible reading: ${week.bibleReading}", style = MaterialTheme.typography.bodyLarge)
        }
        if (showsProgramme && week.parts.isEmpty()) {
            Text("The programme has not been added yet.")
        } else if (showsProgramme) {
            // Without a name in it at all that is said once, and the programme follows without its rows of roles.
            val namesToCome = notPublished && !week.showsAnyName()
            if (namesToCome) Text(MEETING_NAMES_NOT_PUBLISHED_TEXT, style = MaterialTheme.typography.bodyLarge)
            week.parts.forEachIndexed { index, part ->
                if (index > 0) HorizontalDivider()
                PartDetails(
                    part = part,
                    // A cancelled meeting is not offered for the calendar.
                    meetingDate = meetingDate.takeUnless { week.cancels(MIDWEEK_MEETING) },
                    canChange = canChange,
                    weekActionReasonCode = week.actionReasonCode,
                    weekActionReason = week.actionReason,
                    onChangeAssignment = onChangeAssignment,
                    showSection = shouldShowPartSection(week.parts, index),
                    emptyPlace = if (notPublished) NOT_PUBLISHED_TEXT else assignedDisplayName(null),
                    showRoles = !namesToCome,
                )
            }
        }
        if (week.studentSlips.isNotEmpty()) {
            StudentSlipActions(
                slips = remember(week) { week.markedStudentSlips() },
                dateLabel = friendlyDate(week.meetingDate),
                onSharePdf = onShareStudentSlipPdf,
                pdfBusy = studentSlipPdfBusy,
            )
        }
    }
}

/** A cancelled meeting's programme only matters while somebody is still assigned in it. */
internal fun showsMidweekProgramme(week: MeetingWeek): Boolean = !week.cancels(MIDWEEK_MEETING) || week.showsAnyName()

/** Whether anybody has a part in the week's midweek meeting, as far as this phone is told. */
internal fun MeetingWeek.showsAnyName(): Boolean =
    parts.any { part -> visibleMeetingSlots(part).any { it.assignment != null } }

/** The week's student slips, each with a first line that says so while a name in it waits to be published. */
internal fun MeetingWeek.markedStudentSlips(): List<StudentSlip> = studentSlips.map { slip ->
    val waits = parts.firstOrNull { it.id == slip.partId }?.assignmentSlots.orEmpty()
        .any { it.classroom == slip.classroom && it.assignment?.draft == true }
    slip.copy(message = draftMarkedText(slip.message, waits))
}

/** The week's support message with such a line on top of each text that has a name that waits. */
internal fun MeetingWeek.markedSupportCopy(): SupportCopy? = supportCopy?.let { copy ->
    val waiting = supportAssignments.filter { it.draft && it.displayName.isNotBlank() }.map { it.displayName }
    fun marked(text: String) = draftMarkedText(text, waiting.any { it in text })
    copy.copy(message = marked(copy.message), sections = copy.sections.map { it.copy(message = marked(it.message)) })
}

/** A weekend meeting that an event cancels, in the place of its talk. */
@Composable
private fun CancelledWeekendCard(week: MeetingWeek, terminology: ScheduleTerminology, siteToday: LocalDate?) {
    val date = parseScheduleDateOrNull(week.weekendDate)
    AppCard {
        ScheduleDateCardHeader(
            date = date,
            isToday = date != null && date == siteToday,
            eyebrow = terminology.weekendMeetingLabel.uppercase(LocalLocale.current.platformLocale),
            dateText = friendlyDate(week.weekendDate),
            dateIsHeading = true,
        ) {
            StatusBadge(kind = StatusKind.Cancelled, label = "Meeting cancelled")
        }
    }
}

/** A weekend without a talk that is held: the circuit overseer's programme, or only who conducts the Watchtower study. */
@Composable
private fun WeekendProgrammeCard(
    weekend: WeekendMeeting,
    showChairman: Boolean,
    terminology: ScheduleTerminology,
    siteToday: LocalDate?,
    /** The weekend has no talk here because its month is not published. */
    talkNotPublished: Boolean,
    canChange: Boolean,
    onChangeConductor: (WeekendMeeting) -> Unit,
    onChooseVisitPeople: (WeekendMeeting) -> Unit,
) {
    val date = parseScheduleDateOrNull(weekend.date)
    val past = date != null && siteToday != null && date < siteToday
    val visit = weekend.circuitVisit
    val words = visit?.let(::visitWeekendWords)
    val anchors = listOfNotNull(visit?.let { "talk:${visitTalkId(it)}" })
    val focus = LocalScheduleFocus.current
    AppCard(
        modifier = Modifier.scheduleAnchor(focus, anchors),
        highlightBorder = scheduleHighlightBorder(scheduleHighlightFraction(focus, anchors)),
    ) {
        ScheduleDateCardHeader(
            date = date,
            isToday = date != null && date == siteToday,
            eyebrow = terminology.weekendMeetingLabel.uppercase(LocalLocale.current.platformLocale),
            dateText = friendlyDate(weekend.date),
            focusAnchors = anchors,
            dateIsHeading = true,
        ) {
            if (visit != null) StatusBadge(kind = StatusKind.Today, label = CIRCUIT_VISIT_WEEK_TEXT)
        }
        if (words != null) {
            Text(words.publicTalk, style = MaterialTheme.typography.titleMedium)
            ProgrammeRow("Speaker", words.speaker)
            if (showChairman && !past) AssignmentActionPanel(
                label = "Chairman",
                value = assignedDisplayName(null),
                actionLabel = CHOOSE_VISIT_PEOPLE_TEXT.takeIf { canChange },
                onAction = { onChooseVisitPeople(weekend) },
                anchor = visitChairmanAnchor(weekend.date),
            )
            ProgrammeRow("Watchtower study", words.study)
        } else if (talkNotPublished) {
            ProgrammeRow(terminology.publicTalkLabel, NOT_PUBLISHED_TEXT)
        }
        ConductorRow(weekend, siteToday, canChange, onChangeConductor)
        words?.let { VisitClosingRows(it) }
    }
}

/** One line of the weekend programme that is only read. */
@Composable
private fun ProgrammeRow(label: String, value: String) {
    AssignmentActionPanel(label = label, value = value, actionLabel = null, onAction = {})
}

/** What follows the Watchtower study on the weekend of a circuit overseer's visit. */
@Composable
private fun VisitClosingRows(words: VisitWeekendWords) {
    ProgrammeRow("Concluding talk", words.concludingTalk)
    ProgrammeRow("Closing song", words.closingSong)
}

/**
 * Who conducts the Watchtower study, for a manager of public talks also that somebody is needed and
 * why; nothing while the congregation has no conductor.
 */
@Composable
private fun ConductorRow(
    weekend: WeekendMeeting,
    siteToday: LocalDate?,
    canChange: Boolean,
    onChange: (WeekendMeeting) -> Unit,
) {
    val conductor = weekend.shownConductor() ?: return
    val date = parseScheduleDateOrNull(weekend.date)
    val past = date != null && siteToday != null && date < siteToday
    val anchor = watchtowerConductorAnchor(weekend.date)
    AssignmentActionPanel(
        label = WATCHTOWER_CONDUCTOR_LABEL,
        isOwn = scheduleAssignmentIsMine(LocalOwnParticipantId.current, conductor.participantId),
        value = if (conductor.needed) CONDUCTOR_NEEDED_TEXT else conductor.name.orEmpty(),
        draft = conductor.draft && !conductor.needed,
        actionLabel = when {
            !canChange || past || conductor.version == null -> null
            conductor.needed -> "Choose Watchtower conductor"
            else -> "Change Watchtower conductor"
        },
        onAction = { onChange(weekend) },
        noticeTarget = anchor,
        anchor = anchor,
        date = date,
        title = WATCHTOWER_CONDUCTOR_LABEL,
        note = conductor.reason.takeIf { conductor.needed },
    )
}

internal const val STUDENT_SLIPS_TAG = "student-slips"

@Composable
private fun StudentSlipActions(
    slips: List<StudentSlip>,
    dateLabel: String,
    onSharePdf: ((StudentSlip) -> Unit)?,
    pdfBusy: Boolean,
) {
    val context = LocalContext.current
    var open by rememberSaveable { mutableStateOf(false) }
    fun copyToClipboard(label: String, text: String) {
        val copied = copySensitiveTextToClipboard(context, label, text)
        if (!copied) {
            Toast.makeText(context, "Could not copy $label.", Toast.LENGTH_SHORT).show()
        } else if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
            Toast.makeText(context, "Copied $label.", Toast.LENGTH_SHORT).show()
        }
    }
    HorizontalDivider()
    Column(
        modifier = Modifier.testTag(STUDENT_SLIPS_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
    ) {
        // Up to a dozen slips a week with two buttons each: closed until somebody wants them.
        OutlinedButton(
            onClick = { open = !open },
            modifier = Modifier
                .fillMaxWidth()
                .heightIn(min = Dimens.minTouchTarget)
                .semantics {
                    contentDescription = "Student slips (S-89) for the week of $dateLabel"
                    stateDescription = if (open) "Expanded" else "Collapsed"
                },
        ) {
            Text(if (open) "Hide student slips (S-89)" else "Student slips (S-89): ${slips.size}")
        }
        if (!open) return@Column
        Text(
            "Copy or share an individual S-89 slip only through an approved private congregation channel. Data copied or shared leaves WordPress hosting safeguards.",
            style = MaterialTheme.typography.bodyMedium,
        )
        slips.forEach { slip ->
            val roomSuffix = if (slip.classroom != "main" && slip.classroomLabel.isNotBlank()) " — ${slip.classroomLabel}" else ""
            val heading = "${if (slip.partNumber > 0) "Part ${slip.partNumber}: " else ""}${slip.title}$roomSuffix"
            Column(verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs)) {
                Text(heading, style = MaterialTheme.typography.labelLarge)
                Text(slip.studentName, style = MaterialTheme.typography.bodyMedium)
                Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                ) {
                    OutlinedButton(
                        onClick = { copyToClipboard(heading, slip.message) },
                        modifier = Modifier
                            .weight(1f)
                            .heightIn(min = Dimens.minTouchTarget)
                            .semantics { contentDescription = "Copy S-89 slip for $heading, week of $dateLabel" },
                    ) {
                        Text("Copy slip")
                    }
                    if (onSharePdf != null) {
                        OutlinedButton(
                            onClick = { onSharePdf(slip) },
                            enabled = !pdfBusy,
                            modifier = Modifier
                                .weight(1f)
                                .heightIn(min = Dimens.minTouchTarget)
                                .semantics { contentDescription = "Share S-89 PDF for $heading, week of $dateLabel" },
                        ) {
                            Text("Share PDF")
                        }
                    }
                }
            }
        }
        if (slips.size > 1) {
            OutlinedButton(
                onClick = {
                    val combined = slips.joinToString("\n\n---\n\n") { it.message }
                    copyToClipboard("S-89 student slips", combined)
                },
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Copy all S-89 slips for the week of $dateLabel" },
            ) {
                Text("Copy all slips")
            }
        }
    }
}

internal fun isIntroPart(part: MeetingPart): Boolean =
    part.partType == "chairman" ||
        part.partType == "openingComments" ||
        (part.section == "treasures" && (part.partType == "song" || part.partType == "prayer"))

internal fun shouldShowPartSection(parts: List<MeetingPart>, index: Int): Boolean {
    val part = parts.getOrNull(index) ?: return false
    if (isIntroPart(part)) return false
    val previousNonIntro = parts.take(index).lastOrNull { !isIntroPart(it) }
    return previousNonIntro == null || previousNonIntro.section != part.section
}

internal fun meetingSectionLabel(section: String): String = when (section.trim().lowercase(Locale.ROOT)) {
    "treasures" -> "TREASURES FROM GOD'S WORD"
    "ministry" -> "APPLY YOURSELF TO THE FIELD MINISTRY"
    "living" -> "LIVING AS CHRISTIANS"
    else -> wireLabel(section)
}

/**
 * What is unusual about a week's meetings: cancelled (as [cancelledLabel] puts it, or null), the
 * midweek meeting moved, or a circuit overseer's visit.
 */
@Composable
private fun MeetingWeekBadges(week: MeetingWeek, cancelledLabel: String?) {
    if (cancelledLabel != null) StatusBadge(kind = StatusKind.Cancelled, label = cancelledLabel)
    if (!week.cancels(MIDWEEK_MEETING) && week.rescheduled && week.nominalMeetingDate != week.meetingDate) {
        StatusBadge(
            kind = StatusKind.NeedsReview,
            label = "Meeting moved from ${friendlyDate(week.nominalMeetingDate)}.",
        )
    }
    if (week.circuitVisit) {
        StatusBadge(
            kind = StatusKind.Today,
            label = CIRCUIT_VISIT_WEEK_TEXT,
        )
    }
}

internal const val SUPPORT_TEAM_HEADING = "Support team"
internal fun supportTeamTag(weekId: String) = "support-team:$weekId"

@Composable
private fun SupportTeamCard(
    team: SupportTeam,
    terminology: ScheduleTerminology,
    siteToday: LocalDate?,
    /** Its month is not published, and WordPress sent this phone only who was published before. */
    notPublished: Boolean,
    onChangeAssignment: (MeetingWeek, SupportAssignment) -> Unit,
) {
    val week = team.week
    // In a week with one cancelled meeting the team serves only at the other.
    val meetingDate = week.meetingDate.takeUnless { week.cancelledMeeting == MIDWEEK_MEETING }.orEmpty()
    val weekendDate = week.weekendDate.takeUnless { week.cancelledMeeting == WEEKEND_MEETING }.orEmpty()
    val date = parseScheduleDateOrNull(meetingDate.ifEmpty { weekendDate })
    val isToday = date != null && date == siteToday

    AppCard(modifier = Modifier.testTag(supportTeamTag(week.id))) {
        val locale = LocalLocale.current.platformLocale
        ScheduleDateCardHeader(
            date = date,
            isToday = isToday,
            eyebrow = SUPPORT_TEAM_HEADING.uppercase(locale),
            dateText = supportTeamDates(meetingDate, weekendDate),
            dateIsHeading = true,
        ) {
            MeetingWeekBadges(week, cancelledLabel = supportCancelledLabel(week))
        }
        team.reason?.let { reason ->
            ActionReason(reason, lockedMonth = week.draftMonth.takeIf { isArchivedMonth(team.policy?.actionReasonCode) })
        }
        if (team.slots.isEmpty() && !week.cancelled) {
            Text("No support roles are assigned yet.", style = MaterialTheme.typography.bodyLarge)
        }
        team.slots.forEach { assignment ->
            SupportTeamRow(
                week = week,
                assignment = assignment,
                terminology = terminology,
                actionLabel = supportRowActionLabel(assignment, team),
                onChangeAssignment = onChangeAssignment,
            )
        }
        if (notPublished && !week.cancelled) {
            Text(TEAM_REST_NOT_PUBLISHED_TEXT, style = MaterialTheme.typography.bodyLarge)
        }
        remember(week) { week.markedSupportCopy() }?.let { copy -> SupportCopyActions(copy, friendlyDate(week.meetingDate)) }
    }
}

internal const val WEEKEND_MEETING_CANCELLED_TEXT = "Weekend meeting cancelled"

internal fun supportCancelledLabel(week: MeetingWeek): String? = when {
    week.cancelled -> "Meetings cancelled"
    week.cancelledMeeting == MIDWEEK_MEETING -> "Midweek meeting cancelled"
    week.cancelledMeeting == WEEKEND_MEETING -> WEEKEND_MEETING_CANCELLED_TEXT
    else -> null
}

internal const val SUPPORT_COPY_TAG = "support-copy"

@Composable
private fun SupportCopyActions(copy: SupportCopy, dateLabel: String) {
    val context = LocalContext.current
    fun copyToClipboard(label: String, text: String) {
        val copied = copySensitiveTextToClipboard(context, label, text)
        if (!copied) {
            Toast.makeText(context, "Could not copy the $label message.", Toast.LENGTH_SHORT).show()
        } else if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
            Toast.makeText(context, "Copied the $label message.", Toast.LENGTH_SHORT).show()
        }
    }
    HorizontalDivider()
    Column(
        modifier = Modifier.testTag(SUPPORT_COPY_TAG),
        verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
    ) {
        Text("Copy support team message", style = MaterialTheme.typography.titleMedium)
        if (!copy.complete) {
            Text(
                "Some roles are UNASSIGNED. They are marked in the copied text.",
                style = MaterialTheme.typography.bodyMedium,
            )
        }
        copy.sections.forEach { section ->
            OutlinedButton(
                onClick = { copyToClipboard(section.label, section.message) },
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Copy ${section.label} for the week of $dateLabel" },
            ) {
                Text("Copy ${section.label}")
            }
        }
        if (copy.sections.size > 1) {
            OutlinedButton(
                onClick = { copyToClipboard("support team", copy.message) },
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.minTouchTarget)
                    .semantics { contentDescription = "Copy every support section for the week of $dateLabel" },
            ) {
                Text("Copy all sections")
            }
        }
    }
}

@Composable
private fun SupportTeamRow(
    week: MeetingWeek,
    assignment: SupportAssignment,
    terminology: ScheduleTerminology,
    actionLabel: String?,
    onChangeAssignment: (MeetingWeek, SupportAssignment) -> Unit,
) {
    val meetings = supportRoleMeetings(assignment.meetingScope)
    val duties = if (assignment.id.isBlank() || assignment.participantId.isBlank()) {
        emptyMap()
    } else {
        meetings.associateWith { "support:${assignment.id}:$it" }
    }
    val noticedParts = LocalNoticedParts.current
    AssignmentRow(
        label = assignment.roleLabel,
        value = assignment.displayName,
        draft = assignment.draft,
        isOwn = scheduleAssignmentIsMine(LocalOwnParticipantId.current, assignment.participantId),
        actionLabel = actionLabel,
        onAction = { onChangeAssignment(week, assignment) },
        note = supportRoleOnlyNote(meetings, terminology),
        noticeText = supportNoticeText(meetings, duties.filterValues { it in noticedParts }.keys.toList(), terminology),
        anchors = duties.values.toList(),
        calendarDates = supportCalendarDates(week, meetings, terminology),
    )
}

/**
 * The days a support role is on, for its calendar buttons: the weekend date for a weekend
 * role, the midweek date for a midweek one, both (each named) for a role at both meetings.
 * None for a cancelled meeting.
 */
internal fun supportCalendarDates(
    week: MeetingWeek,
    meetings: List<String>,
    terminology: ScheduleTerminology,
): List<CalendarDate> {
    val dates = meetings.filterNot(week::cancels).mapNotNull { meeting ->
        val raw = if (meeting == "weekend") week.weekendDate else week.meetingDate
        parseScheduleDateOrNull(raw)?.let { CalendarDate(it, meetingLabel(meeting, terminology)) }
    }.distinctBy { it.date }
    return if (dates.size == 1) listOf(dates.single().copy(label = null)) else dates
}

/** One Add to calendar button: its date, and the meeting it names when a row has more than one. */
internal data class CalendarDate(val date: LocalDate, val label: String? = null)

internal fun supportRoleMeetings(meetingScope: String): List<String> = when (meetingScope) {
    "midweek" -> listOf("midweek")
    "weekend" -> listOf("weekend")
    else -> listOf("midweek", "weekend")
}

internal data class SupportTeam(
    val week: MeetingWeek,
    val slots: List<SupportAssignment>,
    val policy: SupportPolicy?,
) {
    val canChange: Boolean get() = policy?.canEdit == true
    val reason: String? get() = policy?.let { actionReasonText(it.actionReasonCode, it.actionReason) }
}

internal fun supportTeamFor(
    week: MeetingWeek,
    supportRoles: Map<String, ConfiguredSupportRole>,
    canChangeSupport: Boolean,
): SupportTeam? {
    val policy = week.effectiveSupportPolicy.takeIf { canChangeSupport }
    // A role whose only meeting is cancelled can take nobody: it shows only while somebody holds it.
    val slots = supportTeamSlots(week, supportRoles, includeEmpty = policy?.canEdit == true)
        .filter { it.participantId.isNotEmpty() || week.holdsMeetingOf(it) }
    // An archived month says why the roles that could be filled are not here.
    val locked = isArchivedMonth(policy?.actionReasonCode) &&
        supportTeamSlots(week, supportRoles, includeEmpty = true).any(week::holdsMeetingOf)
    return SupportTeam(week, slots, policy).takeIf { slots.isNotEmpty() || week.supportCopy != null || locked }
}

/** Whether a meeting that [assignment]'s role serves at is held this week. */
private fun MeetingWeek.holdsMeetingOf(assignment: SupportAssignment): Boolean =
    !supportRoleMeetings(assignment.meetingScope).all(::cancels)

internal fun supportRowAction(
    week: MeetingWeek,
    assignment: SupportAssignment,
    policy: SupportPolicy,
): MeetingSlotPrimaryAction {
    val held = assignment.participantId.isNotEmpty()
    val canChoose = policy.canEdit && assignment.roleEnabled && week.holdsMeetingOf(assignment)
    return when {
        canChoose && !held -> MeetingSlotPrimaryAction.ASSIGN
        canChoose -> MeetingSlotPrimaryAction.CHANGE
        policy.canClear && held -> MeetingSlotPrimaryAction.CLEAR
        else -> MeetingSlotPrimaryAction.NONE
    }
}

internal fun supportRowActionLabel(assignment: SupportAssignment, team: SupportTeam): String? {
    val policy = team.policy ?: return null
    return when (supportRowAction(team.week, assignment, policy)) {
        MeetingSlotPrimaryAction.ASSIGN -> "Assign ${assignment.roleLabel}"
        MeetingSlotPrimaryAction.CHANGE -> "Change ${assignment.roleLabel}"
        MeetingSlotPrimaryAction.CLEAR -> "Clear ${assignment.roleLabel}"
        MeetingSlotPrimaryAction.NONE -> null
    }
}

internal fun supportTeamSlots(
    week: MeetingWeek,
    supportRoles: Map<String, ConfiguredSupportRole>,
    includeEmpty: Boolean,
): List<SupportAssignment> {
    val filled = week.supportAssignments
    if (!includeEmpty) return filled
    val held = filled.map { it.role }.toSet()
    val empty = supportRoles
        .filter { (role, config) -> config.enabled && role !in held }
        .map { (role, config) ->
            SupportAssignment(
                id = "",
                role = role,
                participantId = "",
                displayName = "Unassigned",
                roleLabel = config.label,
                meetingScope = config.meetingScope,
            )
        }
    return filled + empty
}

internal fun meetingLabel(meeting: String, terminology: ScheduleTerminology): String =
    if (meeting == "weekend") terminology.weekendMeetingLabel else terminology.midweekMeetingLabel

internal fun meetingOnlyLabel(meeting: String, terminology: ScheduleTerminology): String =
    "${meetingLabel(meeting, terminology)} only"

internal fun supportRoleOnlyNote(meetings: List<String>, terminology: ScheduleTerminology): String? =
    meetings.singleOrNull()?.let { meetingOnlyLabel(it, terminology) }

internal fun supportNoticeText(
    meetings: List<String>,
    noticed: List<String>,
    terminology: ScheduleTerminology,
): String? = when {
    noticed.isEmpty() -> null
    meetings.size < 2 -> NOTICED_PART_LABEL
    noticed.size >= meetings.size -> noticedPartLabel("both meetings")
    else -> noticedPartLabel(meetingLabel(noticed.first(), terminology))
}

internal fun supportTeamDates(meetingDate: String, weekendDate: String, locale: Locale = Locale.getDefault()): String {
    val full = DateTimeFormatter.ofPattern("EEEE d MMMM yyyy", locale)
    val values = listOf(meetingDate, weekendDate).filter(String::isNotBlank).distinct()
    val dates = values.mapNotNull(::parseScheduleDateOrNull).sorted()
    if (dates.size != 2 || values.size != 2) {
        return values.joinToString(" and ") { value -> parseScheduleDateOrNull(value)?.format(full) ?: value }
    }
    val (first, second) = dates
    val opening = when {
        first.year != second.year -> full
        first.month != second.month -> DateTimeFormatter.ofPattern("EEEE d MMMM", locale)
        else -> DateTimeFormatter.ofPattern("EEEE d", locale)
    }
    return "${first.format(opening)} and ${second.format(full)}"
}

@Composable
private fun PartDetails(
    part: MeetingPart,
    meetingDate: LocalDate?,
    canChange: Boolean,
    weekActionReasonCode: String?,
    weekActionReason: String?,
    onChangeAssignment: (MeetingPart, AssignmentSlot) -> Unit,
    showSection: Boolean = true,
    /** What a role without a name says. */
    emptyPlace: String = assignedDisplayName(null),
    showRoles: Boolean = true,
) {
    val slots = visibleMeetingSlots(part)
    val titleRepeatsRole = slots.size == 1 &&
        part.title.equals(wireLabel(slots.single().role), ignoreCase = true)

    val (sectionBgColor, sectionTextColor) = when (part.section.lowercase()) {
        "treasures" -> MaterialTheme.colorScheme.primaryContainer to MaterialTheme.colorScheme.onPrimaryContainer
        "ministry" -> MaterialTheme.colorScheme.secondaryContainer to MaterialTheme.colorScheme.onSecondaryContainer
        "living" -> MaterialTheme.colorScheme.tertiaryContainer to MaterialTheme.colorScheme.onTertiaryContainer
        else -> MaterialTheme.colorScheme.surfaceContainerHigh to MaterialTheme.colorScheme.onSurface
    }

    Column(verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing)) {
        if (showSection) {
            Surface(
                shape = RoundedCornerShape(8.dp),
                color = sectionBgColor,
                contentColor = sectionTextColor,
                modifier = Modifier.padding(vertical = Dimens.spaceXs),
            ) {
                Text(
                    text = meetingSectionLabel(part.section),
                    style = MaterialTheme.typography.labelLarge.copy(fontWeight = FontWeight.Bold),
                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 4.dp),
                )
            }
        }
        if (!titleRepeatsRole) {
            Text(part.title, style = MaterialTheme.typography.titleMedium)
        }
        val details = buildList {
            part.duration?.let { add("$it min") }
            part.songNumber?.let { add("Song $it") }
            part.startTimeOverride?.let { add("Starts at $it") }
        }
        if (details.isNotEmpty()) {
            Text(details.joinToString(" • "), style = MaterialTheme.typography.bodyMedium)
        }
        if (part.circuitVisitRole == "serviceTalk") {
            InsetPanel {
                Text(
                    "Circuit overseer",
                    style = MaterialTheme.typography.labelLarge,
                )
                Text(
                    circuitOverseerDisplayName(part.externalSpeakerName),
                    style = MaterialTheme.typography.bodyLarge,
                )
                Text(
                    "This visiting speaker is set in WordPress and cannot be changed from this app.",
                    style = MaterialTheme.typography.bodyMedium,
                )
            }
        }
        if (showRoles) slots.forEach { slot ->
            val assignment = slot.assignment
            val action = meetingSlotPrimaryAction(slot, canChange)
            val repeatsWeekReason =
                slot.actionReasonCode == weekActionReasonCode && slot.actionReason == weekActionReason
            val slotLabel = meetingSlotLabel(part, slot)
            AssignmentRow(
                label = slotLabel,
                value = assignment?.displayName.orEmpty().ifBlank { emptyPlace },
                draft = assignment?.draft == true,
                isOwn = scheduleAssignmentIsMine(
                    LocalOwnParticipantId.current,
                    assignment?.participantId,
                ),
                actionLabel = if (action != MeetingSlotPrimaryAction.NONE) {
                    meetingSlotActionLabel(slotLabel, action)
                } else {
                    null
                },
                onAction = { onChangeAssignment(part, slot) },
                note = if (canChange && !slot.canChange && !repeatsWeekReason) {
                    actionReasonText(slot.actionReasonCode, slot.actionReason)
                } else {
                    null
                },
                noticeTarget = assignment?.let { "meeting:${it.id}" },
                anchor = assignment?.let { "meeting:${it.id}" },
                date = meetingDate,
                title = assignmentTitle(slot.role, part.title),
            )
        }
    }
}

/**
 * A slot's role, with its room in a part given in more than one classroom, where each room
 * has a slot for the same role: "Student (Auxiliary classroom 1)".
 */
internal fun meetingSlotLabel(part: MeetingPart, slot: AssignmentSlot): String {
    val role = wireLabel(slot.role)
    return if (part.assignmentSlots.any { it.classroom != "main" }) {
        "$role (${classroomLabel(slot.classroom)})"
    } else {
        role
    }
}

internal fun circuitOverseerDisplayName(name: String?): String =
    name?.trim()?.takeIf(String::isNotEmpty) ?: "Name TBD"

internal fun visibleMeetingSlots(part: MeetingPart): List<AssignmentSlot> =
    if (part.circuitVisitRole == "serviceTalk") emptyList() else part.assignmentSlots

internal enum class MeetingSlotPrimaryAction { NONE, ASSIGN, CHANGE, CLEAR }

internal fun meetingSlotPrimaryAction(
    slot: AssignmentSlot,
    canManage: Boolean,
): MeetingSlotPrimaryAction = when {
    !canManage -> MeetingSlotPrimaryAction.NONE
    slot.canChange && slot.assignment == null -> MeetingSlotPrimaryAction.ASSIGN
    slot.canChange -> MeetingSlotPrimaryAction.CHANGE
    slot.canClear && slot.assignment != null -> MeetingSlotPrimaryAction.CLEAR
    else -> MeetingSlotPrimaryAction.NONE
}

/** [role] is the stored role, or the slot's [meetingSlotLabel] when its room has to be named. */
internal fun meetingSlotActionLabel(
    role: String,
    action: MeetingSlotPrimaryAction,
): String {
    val roleLabel = wireLabel(role).lowercase()
    return when (action) {
        MeetingSlotPrimaryAction.ASSIGN -> "Assign $roleLabel"
        MeetingSlotPrimaryAction.CHANGE -> "Change $roleLabel assignment"
        MeetingSlotPrimaryAction.CLEAR -> "Clear $roleLabel assignment"
        MeetingSlotPrimaryAction.NONE -> ""
    }
}

@Composable
private fun SectionHeading(title: String) {
    za.org.congregationassistant.ui.components.SectionHeading(
        title = title,
        modifier = Modifier.padding(top = Dimens.spaceSm),
    )
}

internal fun stackScheduleDateBelowBadge(screenWidthDp: Float, fontScale: Float): Boolean =
    (screenWidthDp > 0f && screenWidthDp < 360f) || fontScale > 1.25f

/**
 * Date badge + eyebrow + full date header shared by schedule cards. On narrow phones or
 * enlarged text scales, the full-width date moves below the badge row so long date strings
 * have the card's full width instead of wrapping into cramped narrow lines.
 */
@Composable
private fun ScheduleDateCardHeader(
    date: LocalDate?,
    isToday: Boolean,
    eyebrow: String,
    dateText: String,
    focusAnchors: List<String> = emptyList(),
    dateIsHeading: Boolean = false,
    badges: (@Composable ColumnScope.() -> Unit)? = null,
) {
    val density = LocalDensity.current
    val windowWidthDp = with(density) { LocalWindowInfo.current.containerSize.width.toDp().value }
    val stackDateBelowBadge = stackScheduleDateBelowBadge(
        screenWidthDp = windowWidthDp,
        fontScale = density.fontScale,
    )
    val focus = LocalScheduleFocus.current
    val dateModifier = Modifier
        .scheduleFocusTarget(focus, focusAnchors)
        .then(if (dateIsHeading) Modifier.semantics { heading() } else Modifier)
    Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        verticalAlignment = Alignment.Top,
    ) {
        if (date != null) DateBadge(date = date, isToday = isToday)
        Column(
            modifier = Modifier.weight(1f),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                eyebrow,
                style = MaterialTheme.typography.labelSmall,
                color = MaterialTheme.colorScheme.primary,
                fontWeight = FontWeight.Bold,
            )
            if (!stackDateBelowBadge) {
                Text(
                    dateText,
                    style = MaterialTheme.typography.titleLarge,
                    modifier = dateModifier,
                )
                badges?.invoke(this)
            }
        }
    }
    if (stackDateBelowBadge) {
        // The badges (for example "Meeting cancelled") stay after the date they describe,
        // on screen and in TalkBack order.
        Column(
            modifier = Modifier.fillMaxWidth(),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Text(
                dateText,
                style = MaterialTheme.typography.titleLarge,
                modifier = dateModifier,
            )
            badges?.invoke(this)
        }
    }
}

@Composable
private fun PublicTalkCard(
    talk: PublicTalk,
    publicTalkLabel: String,
    siteToday: LocalDate?,
    canChange: Boolean,
    onChange: (PublicTalk, String) -> Unit,
    hospitalitySaving: Boolean = false,
    onHospitality: ((Boolean) -> Unit)? = null,
    upcoming: Boolean = true,
    /** What the meeting has besides the talk; null for a talk that is not held on its date. */
    weekend: WeekendMeeting? = null,
    /** On the weekend of a visit: whether the circuit overseer's own talk is planned beside this one. */
    ownTalkPlanned: Boolean = false,
    onChangeConductor: (WeekendMeeting) -> Unit = {},
) {
    val cancelled = talk.status == "cancelled"
    val visitWords = weekend?.circuitVisit?.let(::visitWeekendWords)
    val anchors = publicTalkCardAnchors(talk.id)
    val focus = LocalScheduleFocus.current
    val highlight = scheduleHighlightFraction(focus, anchors)
    val date = parseScheduleDateOrNull(talk.date)
    val isToday = date != null && date == siteToday

    AppCard(
        modifier = Modifier.scheduleAnchor(focus, anchors),
        highlightBorder = scheduleHighlightBorder(highlight),
    ) {
        val locale = LocalLocale.current.platformLocale
        ScheduleDateCardHeader(
            date = date,
            isToday = isToday,
            eyebrow = publicTalkLabel.uppercase(locale),
            dateText = friendlyDate(talk.date),
            focusAnchors = anchors,
        ) {
            if (cancelled) {
                StatusBadge(kind = StatusKind.Cancelled, label = "$publicTalkLabel cancelled")
            } else if (talk.weekendCancelled) {
                StatusBadge(kind = StatusKind.Cancelled, label = WEEKEND_MEETING_CANCELLED_TEXT)
            } else if (talk.displacedByVisit) {
                StatusBadge(kind = StatusKind.NeedsReview, label = MOVE_TALK_TEXT)
            } else if (visitWords != null) {
                StatusBadge(kind = StatusKind.Today, label = CIRCUIT_VISIT_WEEK_TEXT)
            }
        }
        if (talk.displacedByVisit && !cancelled && !talk.weekendCancelled) {
            Text(moveTalkHint(talk, ownTalkPlanned), style = MaterialTheme.typography.bodyMedium)
        }

        val speakerWaits = DraftTalkRole.SPEAKER in talk.draftRoles
        // Its speaker's row says that nothing of the talk itself is published.
        if (!talk.talkNotPublished) {
            DraftableText(
                publicTalkTitle(talk),
                draft = speakerWaits && talk.speakerName.isBlank(),
                style = MaterialTheme.typography.titleMedium,
            )
        }
        talk.songNumber?.let { Text("Song $it", style = MaterialTheme.typography.bodyMedium) }
        val actionsAvailable = canChange && talk.actionStateValid && !cancelled

        AssignmentActionPanel(
            label = "Speaker",
            isOwn = scheduleAssignmentIsMine(
                LocalOwnParticipantId.current,
                publicTalkHolderParticipantId(talk, "speaker"),
            ),
            value = talk.placeText(DraftTalkRole.SPEAKER, talk.speakerName).let { name ->
                visitingSpeakerNote(talk)?.takeIf { talk.speakerName.isNotBlank() }?.let { "$name $it" } ?: name
            },
            draft = speakerWaits && talk.speakerName.isNotBlank(),
            actionLabel = if (actionsAvailable && talk.isLocal) {
                if (talk.speakerParticipantId == null) "Assign speaker" else "Change speaker"
            } else {
                null
            },
            onAction = { onChange(talk, "speaker") },
            noticeTarget = "talk:${talk.id}:speaker",
            anchor = "talk:${talk.id}:speaker",
            date = date.takeUnless { cancelled || talk.weekendCancelled },
            title = publicTalkTitle(talk),
        )
        AssignmentActionPanel(
            label = "Chairman",
            isOwn = scheduleAssignmentIsMine(
                LocalOwnParticipantId.current,
                publicTalkHolderParticipantId(talk, "chairman"),
            ),
            value = talk.placeText(DraftTalkRole.CHAIRMAN, talk.chairmanName),
            draft = DraftTalkRole.CHAIRMAN in talk.draftRoles,
            actionLabel = if (actionsAvailable) {
                if (talk.chairmanParticipantId == null) "Assign chairman" else "Change chairman"
            } else {
                null
            },
            onAction = { onChange(talk, "chairman") },
            noticeTarget = "talk:${talk.id}:chairman",
            anchor = "talk:${talk.id}:chairman",
            date = date.takeUnless { cancelled || talk.weekendCancelled },
            title = talkRoleTitle("Chairman", talk),
        )
        visitWords?.let { ProgrammeRow("Watchtower study", it.study) }
        weekend?.let { ConductorRow(it, siteToday, canChange, onChangeConductor) }
        // The study of a visit week is usually held without a reader.
        if (visitWords == null || actionsAvailable || !talk.watchtowerReaderName.isNullOrBlank()) AssignmentActionPanel(
            label = "Watchtower reader",
            isOwn = scheduleAssignmentIsMine(
                LocalOwnParticipantId.current,
                publicTalkHolderParticipantId(talk, "watchtower_reader"),
            ),
            value = talk.placeText(DraftTalkRole.WATCHTOWER_READER, talk.watchtowerReaderName),
            draft = DraftTalkRole.WATCHTOWER_READER in talk.draftRoles,
            actionLabel = if (actionsAvailable) {
                if (talk.watchtowerReaderParticipantId == null) {
                    "Assign Watchtower reader"
                } else {
                    "Change Watchtower reader"
                }
            } else {
                null
            },
            onAction = { onChange(talk, "watchtower_reader") },
            noticeTarget = "talk:${talk.id}:watchtower_reader",
            anchor = "talk:${talk.id}:watchtower_reader",
            date = date.takeUnless { cancelled || talk.weekendCancelled },
            title = talkRoleTitle("Watchtower reader", talk),
        )
        visitWords?.let { VisitClosingRows(it) }
        if (canChange && !talk.actionStateValid) {
            InsetPanel {
                Text(
                    "Refresh needed",
                    style = MaterialTheme.typography.labelLarge,
                )
                Text(
                    "Refresh the schedule before changing these assignments.",
                    style = MaterialTheme.typography.bodyLarge,
                )
            }
        }
        PublicTalkHospitalitySection(talk = talk, saving = hospitalitySaving, onSet = onHospitality, upcoming = upcoming)
    }
}

/** What a role at a public talk is called in a calendar: with the talk, once that is published. */
private fun talkRoleTitle(role: String, talk: PublicTalk): String =
    if (talk.talkNotPublished) role else "$role — ${publicTalkTitle(talk)}"

@Composable
private fun ServiceAssignmentCard(
    assignment: ServiceAssignment,
    siteToday: LocalDate?,
    /** Its month is not published, and this phone gets no name that waits. */
    notPublished: Boolean,
    canChange: Boolean,
    onChange: (ServiceAssignment) -> Unit,
) {
    val date = parseScheduleDateOrNull(assignment.date)
    val isToday = date != null && date == siteToday

    AppCard {
        ScheduleDateCardHeader(
            date = date,
            isToday = isToday,
            eyebrow = "SERVICE SCHEDULE",
            dateText = friendlyDate(assignment.date),
        )
        Text(assignment.kindLabel, style = MaterialTheme.typography.titleMedium)

        val assignedTo = assignment.holder.ifBlank { if (notPublished) NOT_PUBLISHED_TEXT else assignedDisplayName(null) }
        val action = serviceAssignmentPrimaryAction(assignment, canChange)
        val actionLabel = when (action) {
            ServiceAssignmentPrimaryAction.CHANGE ->
                if (assignment.kind != "cart_group" && assignment.participantId == null) {
                    "Assign someone"
                } else {
                    "Change service assignment"
                }
            ServiceAssignmentPrimaryAction.CLEAR -> "Clear service assignment"
            ServiceAssignmentPrimaryAction.NONE -> null
        }
        AssignmentActionPanel(
            label = if (assignment.kind == "cart_group") "Group" else "Assigned to",
            isOwn = scheduleAssignmentIsMine(LocalOwnParticipantId.current, assignment.participantId),
            ownRole = serviceAssignmentOwnRole(assignment),
            value = assignedTo,
            draft = assignment.draft,
            actionLabel = actionLabel,
            onAction = { onChange(assignment) },
            noticeTarget = "service:${assignment.id}".takeIf { assignment.kind != "cart_group" },
            anchor = "service:${assignment.id}",
            date = date.takeUnless { assignment.needsReview },
            title = assignment.kindLabel,
        )
        if (assignment.needsReview) {
            StatusBadge(
                kind = StatusKind.NeedsReview,
                label = "This assignment needs review in WordPress.",
            )
        }
        if (canChange) {
            serviceReasonText(assignment)?.let { reason -> ActionReason(reason, lockedMonth = null) }
        }
    }
}

/**
 * Why a duty can't be changed. A week can have several of these cards, so an archived month is one short line: how
 * to restore it stands once, under the Edit mode switch. The month is named, as a duty early in January can belong
 * to December's schedule.
 */
internal fun serviceReasonText(assignment: ServiceAssignment): String? {
    val month = assignment.draftMonth.takeIf { isArchivedMonth(assignment.actionReasonCode) }
        ?: return actionReasonText(assignment.actionReasonCode, assignment.actionReason)
    return "Locked: ${draftMonthLabel(month)} is archived on the Service Schedule page."
}

private val ARCHIVED_MONTH_CODES =
    setOf("schedule_month_archived", "service_schedule_month_archived", "support_month_archived", "owner_month_archived")

/** Whether [code] says that a month is in WordPress's archive, where nothing in it can be changed. */
internal fun isArchivedMonth(code: String?): Boolean = code in ARCHIVED_MONTH_CODES

/** What the Edit mode switch says while it is on. */
internal fun editModeExplanation(showsLockedMonth: Boolean): String =
    if (showsLockedMonth) {
        "Tap an assignment to change it. An archived month is locked until it is restored in WordPress, under View archived months."
    } else {
        "Tap an assignment to change it."
    }

/** Whether an archived month is among these sections; WordPress says so only to a phone that could change it otherwise. */
internal val ScheduleWeekSections.showsLockedMonth: Boolean
    get() = meetingWeeks.any { isArchivedMonth(it.actionReasonCode) } ||
        supportTeams.any { isArchivedMonth(it.policy?.actionReasonCode) } ||
        serviceAssignments.any { isArchivedMonth(it.actionReasonCode) }

/** Why a card's names can't all be changed. An archived month is a panel, so that it is not read past. */
@Composable
private fun ActionReason(reason: String, lockedMonth: YearMonth?) {
    if (lockedMonth == null) {
        Text(reason, style = MaterialTheme.typography.bodyLarge)
    } else {
        InfoPanel(
            title = lockedMonthTitle(lockedMonth),
            message = reason,
            severity = InfoPanelSeverity.Warning,
        )
    }
}

/** "December 2030 is locked". */
internal fun lockedMonthTitle(month: YearMonth): String = "${draftMonthLabel(month)} is locked"

internal enum class ServiceAssignmentPrimaryAction { NONE, CHANGE, CLEAR }

internal fun serviceAssignmentPrimaryAction(
    assignment: ServiceAssignment,
    canManage: Boolean,
): ServiceAssignmentPrimaryAction = when {
    !canManage -> ServiceAssignmentPrimaryAction.NONE
    assignment.canEdit -> ServiceAssignmentPrimaryAction.CHANGE
    assignment.canClear -> ServiceAssignmentPrimaryAction.CLEAR
    else -> ServiceAssignmentPrimaryAction.NONE
}

internal fun actionReasonText(code: String?, serverMessage: String?): String? {
    if (!serverMessage.isNullOrBlank()) return serverMessage
    return when (code) {
        "schedule_month_archived", "service_schedule_month_archived", "support_month_archived", "owner_month_archived" ->
            "This schedule is archived. Restore it in WordPress before making changes."
        "schedule_week_cancelled" ->
            "This meeting was cancelled. New or replacement assignments are unavailable."
        "kind_disabled" ->
            "This type of service assignment is disabled in congregation settings."
        "outside_configured_day" ->
            "This date is outside the currently configured service day. It may only be cleared."
        else -> null
    }
}

@Composable
private fun AssignmentActionPanel(
    label: String,
    value: String,
    actionLabel: String?,
    onAction: () -> Unit,
    noticeTarget: String? = null,
    anchor: String? = null,
    isOwn: Boolean = false,
    ownRole: String = label,
    date: LocalDate? = null,
    title: String = label,
    note: String? = null,
    draft: Boolean = false,
) {
    AssignmentRow(
        label = label,
        value = value,
        isOwn = isOwn,
        ownRole = ownRole,
        actionLabel = actionLabel,
        onAction = onAction,
        noticeTarget = noticeTarget,
        anchor = anchor,
        date = date,
        title = title,
        note = note,
        draft = draft,
    )
}

/**
 * One assignment on one compact row: the role, who holds it, and a chevron when it can be
 * changed. Tapping anywhere on the row opens the change screen, so there is no button per row.
 */
@Composable
private fun AssignmentRow(
    label: String,
    value: String,
    actionLabel: String?,
    onAction: () -> Unit,
    /** The phone's own person holds it: tinted, a "You" badge, and TalkBack says so. */
    isOwn: Boolean = false,
    /** What an own row's holder holds, as TalkBack names it (see scheduleOwnAssignmentStateDescription). */
    ownRole: String = label,
    note: String? = null,
    /** The part as a publisher's notice names it; marked when they said they can't do it. */
    noticeTarget: String? = null,
    /** The mark itself, for a row that works out its notices itself (a support role's meetings). */
    noticeText: String? = null,
    /** The row as an Overview card names it, so the schedule can open at it (see ScheduleFocus.kt). */
    anchor: String? = null,
    /** Every id the row answers to, when it has more than one (a support role's meetings). */
    anchors: List<String> = listOfNotNull(anchor),
    date: LocalDate? = null,
    calendarDates: List<CalendarDate> = date?.let { listOf(CalendarDate(it)) } ?: emptyList(),
    title: String = label,
    /** Who holds it waits to be published: only whoever plans the schedule sees the name. */
    draft: Boolean = false,
) {
    val noticeLabel = noticeText
        ?: NOTICED_PART_LABEL.takeIf { noticeTarget != null && noticeTarget in LocalNoticedParts.current }
    val clickModifier = if (actionLabel != null) {
        Modifier.clickable(onClickLabel = actionLabel, role = Role.Button, onClick = onAction)
    } else {
        Modifier
    }
    val rowModifier = if (isOwn) {
        clickModifier.semantics { stateDescription = scheduleOwnAssignmentStateDescription(ownRole) }
    } else {
        clickModifier
    }
    val focus = LocalScheduleFocus.current
    val highlight = scheduleHighlightFraction(focus, anchors)
    val containerColor = scheduleRowContainerColor(isOwn, highlight)
    val contentColor = scheduleRowContentColor(isOwn, highlight)
    val nameColor = scheduleRowNameColor(isOwn, highlight)
    val context = LocalContext.current

    Surface(
        modifier = Modifier
            .fillMaxWidth()
            .scheduleAnchor(focus, anchors)
            .scheduleFocusTarget(focus, anchors)
            .then(if (isOwn) Modifier.testTag(SCHEDULE_OWN_ASSIGNMENT_TAG) else Modifier)
            .semantics(mergeDescendants = true) {},
        shape = MaterialTheme.shapes.medium,
        color = containerColor,
        contentColor = contentColor,
        border = scheduleRowBorder(isOwn, highlight),
    ) {
        Column(
            modifier = rowModifier.padding(
                horizontal = Dimens.cardPadding,
                vertical = Dimens.spaceSm,
            ),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
        ) {
            Row(
                modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.minTouchTarget),
                horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Column(
                    modifier = Modifier.weight(1f),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs / 2),
                ) {
                    Row(
                        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
                        verticalAlignment = Alignment.CenterVertically,
                    ) {
                        Text(
                            label,
                            style = MaterialTheme.typography.labelLarge,
                            modifier = Modifier.weight(1f, fill = false),
                        )
                        if (isOwn) {
                            StatusBadge(
                                kind = StatusKind.Today,
                                label = "Your part",
                                modifier = Modifier.clearAndSetSemantics {},
                            )
                        }
                    }
                    DraftableText(
                        value,
                        draft = draft,
                        style = MaterialTheme.typography.bodyLarge,
                        color = nameColor,
                    )
                }
                if (actionLabel != null) {
                    Icon(imageVector = AppIcons.ChevronRight, contentDescription = null)
                }
            }

            if (isOwn && calendarDates.isNotEmpty()) {
                val locale = LocalLocale.current.platformLocale
                val dayFormatter = remember(locale) { DateTimeFormatter.ofPattern("EEE", locale) }
                val multiDate = calendarDates.size > 1
                FlowRow(
                    horizontalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                ) {
                    calendarDates.forEach { calendarDate ->
                        val buttonLabel = if (multiDate) {
                            calendarDate.date.format(dayFormatter)
                        } else {
                            "Add to calendar"
                        }
                        val buttonModifier = if (multiDate) {
                            val accessibleTarget = calendarDate.label ?: buttonLabel
                            Modifier
                                .heightIn(min = Dimens.minTouchTarget)
                                .semantics { contentDescription = "Add $accessibleTarget to calendar" }
                        } else {
                            Modifier.heightIn(min = Dimens.minTouchTarget)
                        }
                        TextButton(
                            onClick = {
                                // A calendar is shared too, and it keeps what the schedule may still change.
                                addToCalendar(context, if (draft) "$DRAFT_LABEL: $title" else title, calendarDate.date, label)
                            },
                            modifier = buttonModifier,
                        ) {
                            Icon(
                                imageVector = AppIcons.CalendarToday,
                                contentDescription = null,
                                modifier = Modifier.size(16.dp),
                                tint = MaterialTheme.colorScheme.primary,
                            )
                            Spacer(modifier = Modifier.width(Dimens.spaceXs))
                            Text(buttonLabel, style = MaterialTheme.typography.labelSmall)
                        }
                    }
                }
            }

            if (note != null) {
                Text(note, style = MaterialTheme.typography.bodyMedium)
            }
            if (noticeLabel != null) {
                StatusBadge(kind = StatusKind.NeedsReview, label = noticeLabel)
            }
        }
    }
}
