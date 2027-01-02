package za.org.congregationassistant

import android.content.res.Configuration
import android.view.View
import android.view.ViewGroup
import androidx.activity.compose.BackHandler
import androidx.activity.compose.LocalActivity
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.annotation.DrawableRes
import androidx.core.view.WindowCompat
import za.org.congregationassistant.notifications.ParticipantNotificationContract
import za.org.congregationassistant.notifications.openNotificationSettings
import za.org.congregationassistant.notifications.showsNotificationRationale
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.appDialogOpen
import za.org.congregationassistant.ui.canSendMessages
import za.org.congregationassistant.ui.canViewOwnAssignments
import za.org.congregationassistant.ui.isAdministratorPhone
import za.org.congregationassistant.ui.groupVisitsOnly
import za.org.congregationassistant.ui.moreFacts
import za.org.congregationassistant.ui.moreGroups
import za.org.congregationassistant.ui.noticeApprovals
import za.org.congregationassistant.ui.offerPermissionPrompt
import za.org.congregationassistant.ui.scheduleRevisionTime
import za.org.congregationassistant.ui.shepherdingTitle
import za.org.congregationassistant.ui.shownSelfEmergency
import za.org.congregationassistant.ui.withTextScale
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.InfoPanel
import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.ui.layout.layout
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.material3.Badge
import androidx.compose.material3.FilterChip
import androidx.compose.material3.FilterChipDefaults
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import za.org.congregationassistant.ui.ConnectedBack
import za.org.congregationassistant.ui.NavSlot
import za.org.congregationassistant.ui.ScreenTrail
import za.org.congregationassistant.ui.availableTabs as slotTabs
import za.org.congregationassistant.ui.connectedBack
import za.org.congregationassistant.ui.defaultTab
import za.org.congregationassistant.ui.monthlyReportPromptVisible
import za.org.congregationassistant.ui.groupedNavigationSlots
import za.org.congregationassistant.ui.rememberNavigationLabelDensity
import za.org.congregationassistant.ui.screens.unreadUpdates
import za.org.congregationassistant.ui.components.RefreshIconButton
import za.org.congregationassistant.ui.components.SavedCopyNote
import za.org.congregationassistant.ui.components.LocalStartupMeter
import za.org.congregationassistant.ui.components.ConnectionCheckLoading
import za.org.congregationassistant.ui.components.OpeningGate
import za.org.congregationassistant.ui.components.StartupGate
import za.org.congregationassistant.ui.components.startupPhase
import za.org.congregationassistant.ui.theme.AppIcons
import za.org.congregationassistant.ui.theme.onOverviewHeader
import za.org.congregationassistant.ui.theme.overviewHeader
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.systemBars
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.material3.Button
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarDefaults
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationBarItemDefaults
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.Alignment
import androidx.compose.ui.res.painterResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.testTag
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.AuxiliaryApplicationsUiState
import za.org.congregationassistant.ui.ConnectedSurface
import za.org.congregationassistant.ui.PioneerHoursSummaryUiState
import za.org.congregationassistant.ui.activeSurface
import za.org.congregationassistant.ui.canDecideAuxiliaryPioneer
import za.org.congregationassistant.ui.asksPioneerHoursTotals
import za.org.congregationassistant.ui.canUsePioneerHours
import za.org.congregationassistant.ui.openRequestsCount
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.screens.AttendanceScreen
import za.org.congregationassistant.ui.hasAttendanceWriteScope
import za.org.congregationassistant.ui.attendanceEntryDays
import za.org.congregationassistant.ui.attendanceWeekMeetings
import za.org.congregationassistant.ui.attendanceWeekMemorial
import za.org.congregationassistant.ui.screens.MemorialAttendanceDialog
import za.org.congregationassistant.ui.canShowAttendanceGraph
import za.org.congregationassistant.ui.fieldServiceMonthValue
import za.org.congregationassistant.ui.fieldServiceYear
import za.org.congregationassistant.ui.hasDirectoryWriteScope
import za.org.congregationassistant.ui.GroupReportsAccess
import za.org.congregationassistant.ui.canEnterGroupReports
import za.org.congregationassistant.ui.canHideMissingReports
import za.org.congregationassistant.ui.canSendOwnReports
import za.org.congregationassistant.ui.canViewGroupReports
import za.org.congregationassistant.ui.groupReportsAccess
import za.org.congregationassistant.ui.effectiveScopes
import za.org.congregationassistant.ui.hasTerritoryCompleteScope
import za.org.congregationassistant.ui.hasTerritoryManageScope
import za.org.congregationassistant.ui.hasTerritoryRequestScope
import za.org.congregationassistant.ui.publishableDrafts
import za.org.congregationassistant.ui.scheduleActionScopes
import za.org.congregationassistant.ui.scheduleOwnParticipantId
import za.org.congregationassistant.ui.screens.AdministratorOverviewActions
import za.org.congregationassistant.ui.screens.AssignmentsScreen
import za.org.congregationassistant.ui.screens.MoreScreen
import za.org.congregationassistant.ui.screens.NoticeApprovalActions
import za.org.congregationassistant.ui.screens.NoticeBoardScreen
import za.org.congregationassistant.ui.screens.NoticeOpenInFull
import za.org.congregationassistant.ui.screens.OwnServicePart
import za.org.congregationassistant.ui.screens.SettingsSection
import za.org.congregationassistant.ui.screens.administratorOverview
import za.org.congregationassistant.ui.screens.clearOfSides
import za.org.congregationassistant.ui.screens.monthlyReportRowText
import za.org.congregationassistant.ui.screens.DirectoryScreen
import za.org.congregationassistant.ui.screens.EmergencyScreen
import za.org.congregationassistant.ui.screens.FamiliesDialogs
import za.org.congregationassistant.ui.screens.FamiliesScreen
import za.org.congregationassistant.ui.screens.SelfEmergencyDialog
import za.org.congregationassistant.ui.screens.PdfShareEffect
import za.org.congregationassistant.ui.screens.FieldServiceScreen
import za.org.congregationassistant.ui.screens.MessageBanner
import za.org.congregationassistant.ui.screens.NOTICE_AUTO_DISMISS_MILLIS
import za.org.congregationassistant.ui.screens.NotificationsOffCard
import za.org.congregationassistant.ui.screens.OpenAppDialogs
import za.org.congregationassistant.ui.screens.CongregationMessageCard
import za.org.congregationassistant.ui.screens.SendMessageScreen
import za.org.congregationassistant.ui.screens.bannerMessages
import za.org.congregationassistant.ui.screens.beside
import za.org.congregationassistant.ui.canManageGroupVisits
import za.org.congregationassistant.ui.canManageShepherding
import za.org.congregationassistant.ui.ShepherdingAccess
import za.org.congregationassistant.ui.shepherdingAccess
import za.org.congregationassistant.ui.showsPublisherNotices
import za.org.congregationassistant.ui.tabsFor
import za.org.congregationassistant.ui.screens.GroupVisitsDialogs
import za.org.congregationassistant.ui.screens.HallDutiesScreen
import za.org.congregationassistant.ui.screens.InboxScreen
import za.org.congregationassistant.ui.screens.HallFillDialog
import za.org.congregationassistant.ui.screens.HallWeekDialog
import za.org.congregationassistant.ui.screens.FieldServiceMeetingDialogs
import za.org.congregationassistant.ui.screens.FieldServiceMeetingsScreen
import za.org.congregationassistant.ui.screens.ShepherdingDialogs
import za.org.congregationassistant.ui.screens.ShepherdingScreen
import za.org.congregationassistant.ui.screens.SpecialEventsDialogs
import za.org.congregationassistant.ui.screens.SpecialEventsScreen
import za.org.congregationassistant.ui.screens.PublicTalkCreateDialog
import za.org.congregationassistant.ui.screens.VisitPeopleDialog
import za.org.congregationassistant.ui.screens.AwayTalkExportDialog
import za.org.congregationassistant.ui.screens.PublicTalkExportDialog
import za.org.congregationassistant.ui.screens.freePublicTalkDates
import za.org.congregationassistant.ui.screens.ConnectLinkNotUsedDialog
import za.org.congregationassistant.ui.screens.ConnectScreen
import za.org.congregationassistant.ui.screens.RequestsScreen
import za.org.congregationassistant.ui.canManageConnectLinks
import za.org.congregationassistant.ui.screens.PairingScreen
import za.org.congregationassistant.ui.screens.ScheduleScreen
import za.org.congregationassistant.ui.screens.TERRITORY_CARDS_LOADING_MESSAGE
import za.org.congregationassistant.ui.screens.scheduleLoadMessage
import za.org.congregationassistant.ui.screens.SettingsScreen
import za.org.congregationassistant.ui.screens.PublishDraftDialog
import za.org.congregationassistant.ui.screens.ScheduleHistoryDialog
import za.org.congregationassistant.ui.screens.SwapCandidateDialog
import za.org.congregationassistant.ui.screens.TerritoriesScreen
import za.org.congregationassistant.ui.screens.TerritoryRecordDialog
import za.org.congregationassistant.ui.canViewTerritoryCards
import za.org.congregationassistant.ui.screens.OwnOutlineSuggestionDialog
import za.org.congregationassistant.ui.screens.PublicTalkProgrammeActions
import za.org.congregationassistant.ui.screens.PublicTalksScreen
import za.org.congregationassistant.ui.screens.MaintenanceScreen
import za.org.congregationassistant.ui.screens.PublicWitnessingScreen
import za.org.congregationassistant.ui.screens.PublicTalkEditDialog
import za.org.congregationassistant.ui.screens.AwayDatesDialog
import za.org.congregationassistant.ui.screens.PioneerHoursDialog
import za.org.congregationassistant.ui.canUseAwayDates
import za.org.congregationassistant.data.DEFAULT_OUTLINE_REPEAT_WEEKS
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.ui.screens.nextPublicTalk
import za.org.congregationassistant.ui.screens.parseScheduleDateOrNull
import za.org.congregationassistant.ui.screens.currentScheduleWeekStart
import za.org.congregationassistant.ui.screens.normalizedScheduleWeekSelection
import za.org.congregationassistant.ui.screens.PrivacyNoticeScreen
import za.org.congregationassistant.ui.screens.performScheduleSiteDayRollover
import za.org.congregationassistant.ui.screens.reconcileScheduleSiteDateOnResume
import za.org.congregationassistant.ui.screens.scheduleWeekBounds
import za.org.congregationassistant.ui.screens.scheduleWeekStart
import za.org.congregationassistant.ui.screens.LocalNoticePreviews
import za.org.congregationassistant.ui.screens.rememberNoticeForms
import za.org.congregationassistant.ui.screens.rememberProposalForms
import za.org.congregationassistant.ui.screens.unfinished
import za.org.congregationassistant.ui.screens.withFiles
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.delay

@Composable
fun CongregationAssistantApp(viewModel: AppViewModel) {
    val state = viewModel.state
    val lifecycleOwner = LocalLifecycleOwner.current
    val activity = LocalActivity.current
    val currentDensity = LocalDensity.current
    val scaledDensity = remember(currentDensity, state.textScale) {
        currentDensity.withTextScale(state.textScale)
    }

    CompositionLocalProvider(LocalDensity provides scaledDensity, LocalNoticePreviews provides viewModel.noticePreviews) {
        // Keyed on the connection: as the app opens, the connection read sets it, and the observer
        // registered again is told the app is resumed (AppViewModel.openConnection relies on that).
        DisposableEffect(lifecycleOwner, state.session?.deviceId, activity) {
            val observer = LifecycleEventObserver { _, event ->
                when (event) {
                    Lifecycle.Event.ON_RESUME -> {
                        // Back from Android's settings or its dialog: what can be asked may have changed.
                        viewModel.setNotificationRationale(showsNotificationRationale(activity))
                        viewModel.onResume()
                    }
                    Lifecycle.Event.ON_STOP -> viewModel.closeTerritoryCard()
                    else -> Unit
                }
            }
            lifecycleOwner.lifecycle.addObserver(observer)
            onDispose { lifecycleOwner.lifecycle.removeObserver(observer) }
        }

        // The first frame shows at once, while the connection saved on the phone is still read.
        OpeningGate(reading = state.connectionReading, revealed = viewModel.openingRevealed) {
            OpenedApp(viewModel)
        }
    }
}

/** The app once the connection has been read: locked, pairing, or connected. */
@Composable
private fun OpenedApp(viewModel: AppViewModel) {
    val state = viewModel.state
    // It waits behind the privacy notice, like every other dialog of the app's own.
    if (state.connectLinkNotUsed && state.privacyNotice == null) {
        ConnectLinkNotUsedDialog(onDismiss = viewModel::dismissConnectLinkNotUsed)
    }

    if (state.connectionTemporarilyLocked) {
        LockedConnectionScreen(
            message = state.error
                ?: "Unlock this phone to continue using WordPress-account access.",
            onRetry = viewModel::onResume,
        )
        return
    }

    if (state.session == null) {
        PairingScreen(
            pairing = state.pairing,
            error = state.error,
            suggestedDeviceName = viewModel.suggestedDeviceName,
            onPair = viewModel::pair,
            onDismissError = viewModel::dismissMessage,
            incomingLink = state.incomingConnectLink,
            onIncomingLinkShown = viewModel::incomingConnectLinkShown,
        )
        return
    }

    // What the connected pages keep with rememberSaveable (the open tab and week, a form being
    // typed) outlives the privacy notice below, which takes their place for a moment when it
    // arrives in the middle of a session. It is dropped with the connection: this line is not
    // reached while the phone is not connected.
    val connectedAppState = rememberSaveableStateHolder()

    // The congregation's privacy notice comes before everything else a connected phone shows:
    // no page, no dialog of the app's own and no notification question until it has been read.
    state.privacyNotice?.let { privacyNotice ->
        PrivacyNoticeScreen(
            state = privacyNotice,
            // A disconnect that failed says why here: no other page is showing to say it.
            connectionError = state.error.takeUnless { state.loading },
            busy = state.loading,
            onAcknowledge = viewModel::acknowledgePrivacyNotice,
            onDisconnect = viewModel::disconnect,
        )
        return
    }

    // An administrator phone whose key store is asked again shows no page or dialog until it answers.
    if (viewModel.connectedDataHidden) {
        ConnectionCheckLoading()
        return
    }

    connectedAppState.SaveableStateProvider(CONNECTED_APP_STATE_KEY) {
        ConnectedApp(viewModel)
    }
    // Bound to the connection like the pages: what one person typed and Android kept is never found
    // again by the next one connected on this phone. Renewing the login keeps the device id.
    DeviceBoundConnectedContent(state.session.deviceId) {
        ConnectedDialogs(viewModel)
    }
}

/** The dialogs a connected phone shows over its pages, and the share sheet. */
@Composable
private fun ConnectedDialogs(viewModel: AppViewModel) {
    val state = viewModel.state
    PdfShareEffect(
        share = state.pdfShare,
        onHandled = viewModel::pdfShareHandled,
        onFailed = viewModel::pdfShareFailed,
    )
    state.swap?.let { swap ->
        SwapCandidateDialog(
            state = swap,
            onDismiss = viewModel::dismissSwap,
            onRetryCandidates = viewModel::retrySwapCandidates,
            onSave = viewModel::completeSwap,
        )
    }
    state.scheduleHistory?.let { history ->
        ScheduleHistoryDialog(
            state = history,
            onDismiss = viewModel::closeScheduleHistory,
            onRetry = viewModel::retryScheduleHistory,
            onRestore = viewModel::restoreScheduleRevision,
        )
    }
    state.scheduleDraft?.let { draft ->
        PublishDraftDialog(
            state = draft,
            onDismiss = viewModel::closeScheduleDraft,
            onRetry = viewModel::retryScheduleDraft,
            onPublish = viewModel::publishScheduleDraft,
        )
    }
    state.ownOutlineSuggestion?.let { suggestion ->
        OwnOutlineSuggestionDialog(
            outlines = suggestion.outlines,
            loading = suggestion.loading,
            saving = suggestion.saving,
            error = suggestion.error,
            onDismiss = viewModel::closeOwnOutlineSuggestion,
            onSave = viewModel::submitOwnOutlineSuggestion,
        )
    }
    state.shownSelfEmergency()?.let { info ->
        SelfEmergencyDialog(
            state = info,
            onRefresh = viewModel::loadSelfEmergencyInfo,
            onSave = viewModel::submitSelfEmergencyInfo,
            onDismissMessage = viewModel::dismissSelfEmergencyMessage,
            onDismiss = viewModel::closeSelfEmergencyInfo,
            showConfirmUpToDate = state.profile?.emergencyInfoRequest != null,
            onConfirmUpToDate = viewModel::confirmSelfEmergencyInfo,
        )
    }
    state.pioneerHours?.let { hours ->
        PioneerHoursDialog(
            state = hours,
            onSelectYear = viewModel::selectPioneerServiceYear,
            onSave = viewModel::savePioneerHours,
            onDelete = viewModel::deletePioneerHours,
            onSelectMonthGoal = viewModel::savePioneerHoursGoal,
            onRetry = viewModel::reloadPioneerHours,
            onDismiss = viewModel::closePioneerHours,
            onClearResult = viewModel::dismissPioneerHoursResult,
        )
    }
    state.awayDates?.let { away ->
        AwayDatesDialog(
            state = away,
            terminology = state.schedule?.terminology ?: state.ownAssignments?.terminology ?: ScheduleTerminology(),
            onAdd = viewModel::addAwayDate,
            onRemove = viewModel::removeAwayDate,
            onRetry = viewModel::reloadAwayDates,
            onDismiss = viewModel::closeAwayDates,
            ownAssignments = state.ownAssignments,
            noticeSaving = state.noticeSaving,
            noticeError = state.noticeError,
            noticeSentCount = state.noticeSentCount,
            onSendNotice = viewModel::sendAssignmentNotice.takeIf { state.canUseAwayDates() },
            onClearNoticeError = viewModel::clearNoticeError,
        )
    }
    val programmeData = state.publicTalkProgramme?.programme
    val programmeLoading = state.publicTalkProgramme?.loading == true
    val programmeFailed = state.publicTalkProgramme?.error != null
    val outlineRepeatWeeks = programmeData?.repeatWeeks ?: DEFAULT_OUTLINE_REPEAT_WEEKS
    state.editingPublicTalkId
        ?.let { id -> state.schedule?.publicTalks?.firstOrNull { it.id == id } }
        ?.let { talk ->
            // What the dialog keeps for a talk is only found again for that talk. Not keyed on its
            // version: after a refused Delete the dialog still says "Not deleted".
            key(talk.id) {
                PublicTalkEditDialog(
                    talk = talk,
                    saving = state.publicTalkSaving,
                    error = state.publicTalkEditError,
                    onSave = viewModel::savePublicTalkDetails,
                    onDismiss = viewModel::closePublicTalkEditor,
                    onDelete = viewModel::deletePublicTalk,
                    hospitalityGroupChoices = state.schedule?.hospitalityGroupChoices,
                    people = state.publicTalkPeople?.takeIf { it.date == talk.date },
                    onLoadPeople = viewModel::loadPublicTalkPeople,
                    outlines = programmeData?.outlines.orEmpty(),
                    visitingSpeakers = programmeData?.visitingSpeakers.orEmpty(),
                    programmeSpeakers = programmeData?.speakers.orEmpty(),
                    programmeLoading = programmeLoading,
                    programmeFailed = programmeFailed,
                    repeatWeeks = outlineRepeatWeeks,
                )
            }
        }
    if (state.addingPublicTalk) {
        val visitStart = state.visitPeopleStart
        if (visitStart != null) {
            key(visitStart.date) {
                VisitPeopleDialog(
                    start = visitStart,
                    people = state.publicTalkPeople,
                    saving = state.publicTalkSaving,
                    error = state.publicTalkEditError,
                    onLoadPeople = viewModel::loadPublicTalkPeople,
                    onSave = viewModel::createPublicTalk,
                    onDismiss = viewModel::closePublicTalkCreator,
                )
            }
        } else {
            val today = state.schedule?.siteToday?.let(::parseScheduleDateOrNull) ?: LocalDate.now()
            // A talk that is filled in is not the one that was being typed.
            key(state.newPublicTalkStart?.date) {
                PublicTalkCreateDialog(
                    dates = remember(state.schedule, today) { freePublicTalkDates(state.schedule, today) },
                    people = state.publicTalkPeople,
                    saving = state.publicTalkSaving,
                    error = state.publicTalkEditError,
                    onDateChosen = viewModel::loadPublicTalkPeople,
                    onSave = viewModel::createPublicTalk,
                    onDismiss = viewModel::closePublicTalkCreator,
                    hospitalityGroupChoices = state.schedule?.hospitalityGroupChoices,
                    outlines = programmeData?.outlines.orEmpty(),
                    visitingSpeakers = programmeData?.visitingSpeakers.orEmpty(),
                    programmeSpeakers = programmeData?.speakers.orEmpty(),
                    programmeLoading = programmeLoading,
                    programmeFailed = programmeFailed,
                    repeatWeeks = outlineRepeatWeeks,
                    start = state.newPublicTalkStart,
                )
            }
        }
    }
    state.publicTalkExport?.let { export ->
        val today = state.schedule?.siteToday?.let(::parseScheduleDateOrNull) ?: LocalDate.now()
        PublicTalkExportDialog(
            state = export,
            today = today,
            onShare = viewModel::sharePublicTalkSchedule,
            onDismiss = viewModel::closePublicTalkExport,
        )
    }
    state.awayTalkExport?.let { export ->
        val today = state.schedule?.siteToday?.let(::parseScheduleDateOrNull) ?: LocalDate.now()
        AwayTalkExportDialog(
            state = export,
            talks = programmeData?.awayTalks.orEmpty(),
            today = today,
            onShare = viewModel::shareAwayTalkSchedule,
            onDismiss = viewModel::closeAwayTalkExport,
        )
    }
    state.territoryRecord?.let { record ->
        state.territoryServant?.let { servant ->
            TerritoryRecordDialog(
                state = record,
                serviceYears = servant.recordServiceYears,
                currentServiceYear = servant.currentServiceYear,
                onShare = viewModel::shareTerritoryRecord,
                onDismiss = viewModel::closeTerritoryRecord,
            )
        }
    }
    state.hallDuties?.let { plan ->
        state.editingHallWeek
            ?.let { weekStart -> plan.weeks.firstOrNull { it.weekStart == weekStart } }
            ?.let { week ->
                HallWeekDialog(
                    plan = plan,
                    week = week,
                    saving = state.hallDutySaving,
                    error = state.hallDutyError,
                    onDismiss = viewModel::closeHallWeek,
                    onSave = viewModel::saveHallWeek,
                )
            }
        state.hallDutyFill?.let { fill ->
            HallFillDialog(
                plan = plan,
                saving = fill.saving,
                error = fill.error,
                onDismiss = viewModel::closeHallDutyFill,
                onFill = viewModel::fillHallDuties,
            )
        }
    }
    // Hosted here, by what they edit, so a refresh that no longer has it closes the dialog.
    state.fieldServiceMeetings?.let { meetings ->
        FieldServiceMeetingDialogs(
            state = meetings,
            onDismiss = viewModel::closeFieldServiceMeetingDialog,
            onSaveArrangement = viewModel::saveFieldServiceArrangement,
            onRetireArrangement = viewModel::retireFieldServiceArrangement,
            onSaveDate = viewModel::saveFieldServiceDate,
            onConfirmDate = viewModel::confirmFieldServiceDate,
            onOpen = viewModel::openFieldServiceMeetingDialog,
            onRefresh = viewModel::refreshFieldServiceMeetings,
            onExportPdf = viewModel::shareFieldServiceMeetingsPdf,
            // The congregation's date: the schedule's, or the meetings' own on a phone without a schedule.
            today = state.schedule?.siteToday?.let(::parseScheduleDateOrNull)
                ?: meetings.bundle?.today?.let(::parseScheduleDateOrNull)
                ?: LocalDate.now(),
        )
    }
    state.shepherding?.let { shepherding ->
        ShepherdingDialogs(
            state = shepherding,
            onDismiss = viewModel::closeShepherdingDialog,
            onSave = viewModel::saveShepherdingCall,
            onDelete = viewModel::deleteShepherdingCall,
            onSkip = viewModel::skipShepherdingVisit,
        )
    }
    state.groupVisits?.let { groupVisits ->
        GroupVisitsDialogs(
            state = groupVisits,
            onDismiss = viewModel::closeGroupVisitDialog,
            onSave = viewModel::saveGroupVisit,
            onDelete = viewModel::deleteGroupVisit,
            onPreviewGenerate = viewModel::previewGroupVisits,
            onConfirmGenerate = viewModel::generateGroupVisits,
            onExportPdf = viewModel::shareGroupVisitsPdf,
        )
    }
    state.specialEvents?.let { specialEvents ->
        SpecialEventsDialogs(
            state = specialEvents,
            onDismiss = viewModel::closeSpecialEventDialog,
            onSave = viewModel::saveSpecialEvent,
            onDelete = viewModel::deleteSpecialEvent,
        )
    }
    state.families?.let { families ->
        FamiliesDialogs(
            state = families,
            onDismiss = viewModel::closeFamilyDialog,
            onSave = viewModel::saveFamily,
            onDelete = viewModel::deleteFamily,
            onRetryFamily = viewModel::loadEditedFamily,
            onRetryPublishers = viewModel::loadFamilyPublishers,
        )
    }
}

@Composable
internal fun LockedConnectionScreen(
    message: String,
    onRetry: () -> Unit,
) {
    Box(
        modifier = Modifier
            .fillMaxSize()
            .windowInsetsPadding(WindowInsets.safeDrawing)
            .padding(24.dp),
        contentAlignment = Alignment.Center,
    ) {
        Column(
            modifier = Modifier.fillMaxWidth(),
            verticalArrangement = Arrangement.spacedBy(16.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Text(
                text = "Unlock your phone",
                style = MaterialTheme.typography.headlineMedium,
            )
            Text(
                text = message,
                style = MaterialTheme.typography.bodyLarge,
            )
            Button(
                onClick = onRetry,
                modifier = Modifier.heightIn(min = 56.dp),
            ) {
                Text("Try again")
            }
        }
    }
}

@Composable
private fun ConnectedApp(viewModel: AppViewModel) {
    val deviceId = requireNotNull(viewModel.state.session).deviceId
    DeviceBoundConnectedContent(deviceId) {
        ConnectedSessionApp(
            viewModel = viewModel,
            expectedDeviceId = deviceId,
        )
    }
}

@Composable
internal fun DeviceBoundConnectedContent(
    deviceId: String,
    content: @Composable () -> Unit,
) {
    key(deviceId) {
        content()
    }
}

@Composable
private fun ConnectedSessionApp(
    viewModel: AppViewModel,
    expectedDeviceId: String,
) {
    val state = viewModel.state
    val session = requireNotNull(state.session)
    val lifecycleOwner = LocalLifecycleOwner.current
    check(session.deviceId == expectedDeviceId)
    var selectedScheduleWeekText by rememberSaveable {
        mutableStateOf(scheduleWeekStart(LocalDate.now()).toString())
    }
    var followCurrentScheduleWeek by rememberSaveable { mutableStateOf(true) }
    var showAllScheduleWeeks by rememberSaveable { mutableStateOf(false) }
    // What a card opened the schedule at (an assignment or a meeting), until the schedule is
    // done with it (its highlight has ended, or it can't show it). Saved, so turning the phone
    // while the schedule still loads keeps it, and turning it during the highlight places it again.
    var scheduleFocus by rememberSaveable { mutableStateOf<String?>(null) }
    // Read-only by default each time the connected app opens.
    var scheduleEditMode by rememberSaveable { mutableStateOf(false) }
    var liveSiteToday by remember(
        state.scheduleRevision,
        state.schedule?.siteToday,
        state.schedule?.siteTimezone,
    ) {
        mutableStateOf(state.schedule?.siteToday)
    }
    // Survives the reloads below, so one site day triggers at most one automatic reload.
    var siteDateRefreshedFor by remember(expectedDeviceId) { mutableStateOf<LocalDate?>(null) }
    LaunchedEffect(
        expectedDeviceId,
        state.scheduleRevision,
        state.schedule?.siteToday,
        state.schedule?.siteTimezone,
    ) {
        val schedule = state.schedule ?: return@LaunchedEffect
        val fallbackZone = ZoneId.systemDefault()
        liveSiteToday = schedule.siteToday
        lifecycleOwner.lifecycle.repeatOnLifecycle(Lifecycle.State.RESUMED) {
            reconcileScheduleSiteDateOnResume(
                currentSiteToday = liveSiteToday,
                siteTimezone = schedule.siteTimezone,
                now = Instant.now(),
                fallbackZone = fallbackZone,
                onDateChanged = {
                    liveSiteToday = it.toString()
                    siteDateRefreshedFor = it
                },
                refresh = viewModel::refreshAutomatically,
                alreadyRefreshedFor = siteDateRefreshedFor,
            )
            while (true) {
                performScheduleSiteDayRollover(
                    siteTimezone = schedule.siteTimezone,
                    fallbackZone = fallbackZone,
                    now = Instant::now,
                    wait = { delay(it) },
                    onDateChanged = {
                        liveSiteToday = it.toString()
                        siteDateRefreshedFor = it
                    },
                    refresh = viewModel::refreshAutomatically,
                )
            }
        }
    }
    val currentScheduleWeek = currentScheduleWeekStart(
        schedule = state.schedule,
        deviceToday = LocalDate.now(),
        siteToday = liveSiteToday,
    )
    val availableWeekBounds = remember(state.schedule) { scheduleWeekBounds(state.schedule) }
    val selectedScheduleWeek = normalizedScheduleWeekSelection(
        storedWeek = selectedScheduleWeekText,
        followCurrentWeek = followCurrentScheduleWeek,
        currentWeek = currentScheduleWeek,
        bounds = availableWeekBounds,
    )
    LaunchedEffect(selectedScheduleWeek, selectedScheduleWeekText) {
        if (selectedScheduleWeek.toString() != selectedScheduleWeekText) {
            selectedScheduleWeekText = selectedScheduleWeek.toString()
        }
    }
    // An Inbox item or a notification about a month that waits asked for the Schedule at one week.
    LaunchedEffect(state.scheduleAsked) {
        val date = state.scheduleAsked ?: return@LaunchedEffect
        selectedScheduleWeekText = scheduleWeekStart(date).toString()
        followCurrentScheduleWeek = false
        showAllScheduleWeeks = false
        scheduleFocus = null
        viewModel.scheduleOpenedAsAsked()
    }
    // Tabs are derived from granted scopes, not the device mode: a linked
    // administrator holds assignments:self and must keep the Assignments tab.
    val effectiveScopes = state.profile?.scopes ?: session.scopes
    val tabs = state.tabsFor(effectiveScopes)
    // The screens and the More list this one was opened from, so back can return to them.
    var trail by rememberSaveable(stateSaver = ScreenTrailSaver) { mutableStateOf(ScreenTrail()) }
    // The card of Settings a row of More asked for, until Settings has opened at it.
    var settingsSection by rememberSaveable { mutableStateOf<SettingsSection?>(null) }
    // The Overview's "Reports missing" opened Field service, until that shows whose they are.
    var showMissingReports by rememberSaveable { mutableStateOf(false) }
    // More > My report or Auxiliary pioneer opened Field service, until that has opened it.
    var openOwnService by rememberSaveable { mutableStateOf<OwnServicePart?>(null) }
    // The bell on the More list opened the Inbox, so back returns to that list.
    var inboxFromMore by rememberSaveable { mutableStateOf(false) }
    val surface = state.activeSurface()
    val activeTab = (surface as? ConnectedSurface.Tab)?.tab
    // Where the Overview was left: how far down, "See all" and an opened row. Kept while a screen
    // opened from it, or the Inbox, is on show, so back finds it as it was; it starts at its top
    // when it is reached any other way, as every screen does.
    val overviewPlaces = rememberSaveableStateHolder()
    // What an elder writes for the Notice board and has not sent, or has not arrived. The view model holds its files.
    val noticesWriting = rememberProposalForms()
    // And what the Coordinator or Secretary writes there, whose files the view model holds as long.
    val noticesPosting = rememberNoticeForms(
        sentCount = state.messageSentCount,
        notices = state.messages?.messages.takeUnless { state.messagesFromSavedCopy },
        saving = state.messageSending,
    )
    LaunchedEffect(surface, state.messageSending) {
        if (activeTab != AppTab.MESSAGES) {
            noticesWriting.value = noticesWriting.value.withFiles(state.proposalFiles).unfinished()
            // Not under one that is being saved: its answer closes the form that is open.
            if (!state.messageSending) noticesPosting.value = noticesPosting.value.unfinished()
        }
    }
    // What arrived goes from it on every screen, not only on the board: it would come back as text
    // that was never sent once Android has closed the app in the background.
    val noticeApprovals = state.noticeApprovals()
    LaunchedEffect(noticeApprovals, state.messages) {
        if (noticeApprovals != null) {
            noticesWriting.value = noticesWriting.value.beside(noticeApprovals, state.messages?.messages.orEmpty())
        }
    }
    LaunchedEffect(noticesWriting.value, state.proposalFiles) {
        viewModel.keepProposalFilesOf(noticesWriting.value.map { it.id }.toSet())
    }
    var overviewVisit by rememberSaveable { mutableIntStateOf(0) }
    val startOverviewAfresh: () -> Unit = {
        overviewPlaces.removeState(overviewVisit)
        overviewVisit += 1
    }
    LaunchedEffect(state.tab, surface, trail) {
        // Reaching another screen any other way (a tapped notification, say) forgets how the last one was reached.
        val cameOtherwise = trail != ScreenTrail() && !trail.leadsTo(state.tab)
        if (cameOtherwise) trail = ScreenTrail()
        val overviewKept = surface != ConnectedSurface.More &&
            (state.tab == AppTab.ASSIGNMENTS || trail.steps.any { it.from == AppTab.ASSIGNMENTS })
        if (cameOtherwise || !overviewKept) startOverviewAfresh()
        if (state.tab != AppTab.SCHEDULE) scheduleFocus = null
        if (state.tab != AppTab.FIELD_SERVICE) {
            showMissingReports = false
            openOwnService = null
        }
    }
    val activity = LocalActivity.current
    val context = LocalContext.current
    // The app's one way to show Android's notification dialog: after connecting,
    // from Settings, from a reminder switch and from the Overview's messages card.
    val requestNotificationPermission = rememberLauncherForActivityResult(
        ActivityResultContracts.RequestPermission(),
    ) { granted ->
        // Asked for, but Android showed nothing: its settings are the way left.
        if (viewModel.onNotificationPermissionResult(granted, showsNotificationRationale(activity))) {
            openNotificationSettings(context)
        }
    }
    val askForNotifications: () -> Unit = {
        // A second tap while Android's dialog is on its way shows nothing more.
        if (viewModel.onNotificationPermissionRequested(showsNotificationRationale(activity))) {
            requestNotificationPermission.launch(ParticipantNotificationContract.PERMISSION)
        }
    }
    // Once per install, on Android 13 and later: after the first load, when no
    // dialog of the app's own is open, including ones a screen keeps to itself.
    // The connect screen and its camera prompt are gone by then, and the
    // Overview's messages card waits for another day.
    val appDialogOpen = state.appDialogOpen() || OpenAppDialogs.count > 0
    // When Android no longer shows its dialog, a card says once where to turn notifications on.
    val openNotificationSettingsFromCard: () -> Unit = {
        openNotificationSettings(context)
        viewModel.endNotificationSettingsCard()
    }
    LaunchedEffect(state.loading, appDialogOpen, viewModel.connectedLoadFinished) {
        // After a rotation, a dialog a screen restores is counted only once its window is
        // attached, a frame after it is composed: wait for that, then read what is open now.
        withFrameNanos { }
        withFrameNanos { }
        if (
            viewModel.takeConnectionNotificationAsk(
                otherPromptOpen = viewModel.state.appDialogOpen() || OpenAppDialogs.count > 0,
                showRationale = showsNotificationRationale(activity),
            )
        ) {
            requestNotificationPermission.launch(ParticipantNotificationContract.PERMISSION)
        }
    }
    LaunchedEffect(surface) {
        if (surface != ConnectedSurface.Inbox) inboxFromMore = false
    }
    val openedFrom = trail.openerOf(state.tab, tabs)
    val startTab = defaultTab(effectiveScopes, state.isAdministratorPhone()).takeIf { it in tabs }
        ?: tabs.firstOrNull() ?: state.tab
    // Shows [tab], and remembers how it was reached.
    val showTab: (AppTab, ScreenTrail) -> Unit = { tab, reachedBy ->
        trail = reachedBy
        scheduleFocus = null
        settingsSection = null
        showMissingReports = false
        openOwnService = null
        viewModel.selectTab(tab)
    }
    val selectFromNavigation: (AppTab) -> Unit = { tab ->
        if (tab == AppTab.ASSIGNMENTS && activeTab != AppTab.ASSIGNMENTS) startOverviewAfresh()
        showTab(tab, ScreenTrail())
    }
    val selectFromMore: (AppTab) -> Unit = { tab -> showTab(tab, trail.opening(tab, from = null)) }
    // By a row, a card or a button of the screen on show.
    val openFromHere: (AppTab) -> Unit = { tab -> showTab(tab, trail.opening(tab, from = state.tab)) }
    val openFromMore: (MoreEntry) -> Unit = { entry ->
        when (entry) {
            MoreEntry.MY_REPORT, MoreEntry.AUXILIARY_PIONEER -> {
                showTab(AppTab.FIELD_SERVICE, trail.openingByOwnRow(AppTab.FIELD_SERVICE))
                viewModel.openSelfReports()
                openOwnService = if (entry == MoreEntry.MY_REPORT) OwnServicePart.REPORT else OwnServicePart.AUXILIARY_PIONEER
            }
            MoreEntry.AWAY_DATES -> viewModel.openAwayDates()
            MoreEntry.TALK_OUTLINES -> viewModel.openOwnOutlineSuggestion()
            MoreEntry.PIONEER_HOURS -> viewModel.openPioneerHours()
            MoreEntry.EMERGENCY_INFO -> viewModel.openSelfEmergencyInfo()
            MoreEntry.REMINDERS, MoreEntry.TEXT_SIZE -> {
                selectFromMore(AppTab.SETTINGS)
                settingsSection =
                    if (entry == MoreEntry.REMINDERS) SettingsSection.REMINDERS else SettingsSection.TEXT_SIZE
            }
            MoreEntry.REPORTS -> {
                viewModel.pickDueReportsMonth()
                selectFromMore(AppTab.FIELD_SERVICE)
            }
            else -> entry.tab?.let(selectFromMore)
        }
    }
    // Where a row of the Overview leads; null for a screen this phone doesn't have.
    val openTab: (AppTab) -> (() -> Unit)? = { tab -> { openFromHere(tab) }.takeIf { tab in tabs } }
    // A card (an assignment, a meeting, a public talk) opens the schedule on its week,
    // scrolled to what it shows when it names it.
    val openSchedule: ((LocalDate, String?) -> Unit)? = { date: LocalDate, focus: String? ->
        val week = scheduleWeekStart(date)
        selectedScheduleWeekText = week.toString()
        followCurrentScheduleWeek = week == currentScheduleWeek
        showAllScheduleWeeks = false
        openFromHere(AppTab.SCHEDULE)
        scheduleFocus = focus
    }.takeIf { AppTab.SCHEDULE in tabs }
    val goBack: (ConnectedBack) -> Unit = { target ->
        when (target) {
            ConnectedBack.CLOSE_INBOX -> {
                val toMore = inboxFromMore
                viewModel.closeInbox()
                if (toMore) viewModel.openMore()
            }
            ConnectedBack.OPENING_SCREEN -> openedFrom?.let { opener -> showTab(opener, trail.back()) }
            ConnectedBack.MORE_LIST -> viewModel.openMore()
            ConnectedBack.START_SCREEN -> selectFromNavigation(startTab)
        }
    }
    val back = connectedBack(
        surface = surface,
        openedFromMore = trail.fromMore(state.tab, tabs),
        startTab = startTab,
        openedFrom = openedFrom,
    )
    // The congregation's date, which decides which public talks are still to come; null until
    // the schedule says. Then the Overview uses the date its assignments came with.
    val siteDate = liveSiteToday?.let(::parseScheduleDateOrNull)
    val siteToday = siteDate ?: LocalDate.now()
    // The header's back arrow, for overlays and screens reached from another screen rather than the bottom bar.
    val headerBack = when (back) {
        ConnectedBack.CLOSE_INBOX -> if (inboxFromMore) "Back to More" else "Back"
        ConnectedBack.OPENING_SCREEN -> openedFrom?.let { "Back to ${connectedScreenTitle(it)}" }
        ConnectedBack.MORE_LIST -> "Back to More"
        else -> null
    }
    // A publisher's own: an administrator phone linked to nobody has an Overview, and still no Inbox.
    val inboxAvailable = canViewOwnAssignments(effectiveScopes)
    val openInbox: () -> Unit = {
        val onMore = surface == ConnectedSurface.More
        viewModel.openInbox()
        inboxFromMore = onMore && viewModel.state.inboxOpen
    }
    // Registered before the screens' own handlers, so closing an open territory
    // card still comes first; without this, back closed the app from any screen.
    BackHandler(enabled = back != null) {
        back?.let(goBack)
    }
    ConnectedScaffold(
        topBar = {
            ConnectedAppHeader(
                congregationName = state.schedule?.congregationName
                    ?: state.territories?.congregationName,
                tab = state.tab,
                surface = surface,
                // Its row of More has the same name.
                sectionOverride = shepherdingTitle(groupVisitsOnly = true)
                    .takeIf { activeTab == AppTab.SHEPHERDING && state.groupVisitsOnly() },
                onBack = if (headerBack != null) back?.let { target -> { goBack(target) } } else null,
                backDescription = headerBack ?: "Back",
                inboxUnreadCount = state.inbox?.unreadCount ?: 0,
                onOpenInbox = openInbox.takeIf { inboxAvailable && surface != ConnectedSurface.Inbox },
                onRefresh = when (surface) {
                    ConnectedSurface.Inbox -> viewModel::refreshInbox
                    ConnectedSurface.More -> viewModel::refresh
                    is ConnectedSurface.Tab -> when (surface.tab) {
                        AppTab.FIELD_SERVICE -> viewModel::refreshFieldService
                        AppTab.ATTENDANCE -> viewModel::refreshAttendance
                        AppTab.MESSAGES -> viewModel::refreshMessages
                        AppTab.CONNECT -> viewModel::refreshConnect
                        AppTab.REQUESTS -> viewModel::refreshRequests
                        AppTab.FIELD_SERVICE_MEETINGS -> viewModel::refreshFieldServiceMeetings
                        AppTab.SHEPHERDING -> {
                            {
                                // Without a screen lock this reads it again, so the calls load once one is set.
                                if (state.shepherdingAccess() != ShepherdingAccess.NONE) viewModel.refreshShepherding()
                                if (state.canManageGroupVisits()) viewModel.refreshGroupVisits()
                            }
                        }
                        AppTab.SPECIAL_EVENTS -> viewModel::refreshSpecialEvents
                        AppTab.FAMILIES -> viewModel::refreshFamilies
                        AppTab.PUBLIC_WITNESSING -> viewModel::refreshPublicWitnessing
                        AppTab.MAINTENANCE -> viewModel::refreshMaintenance
                        else -> viewModel::refresh
                    }
                },
                refreshing = when (surface) {
                    ConnectedSurface.Inbox -> state.inboxLoading
                    ConnectedSurface.More -> state.loading
                    is ConnectedSurface.Tab -> state.loading ||
                        (surface.tab == AppTab.FIELD_SERVICE && state.selfReports?.loading == true) ||
                        (surface.tab == AppTab.FIELD_SERVICE && state.fieldServiceLoading) ||
                        (surface.tab == AppTab.PUBLIC_TALKS && state.publicTalkProgramme?.loading == true) ||
                        (surface.tab == AppTab.CONNECT && (state.connectLinkBusy || state.connectionsBusy)) ||
                        (surface.tab == AppTab.MESSAGES && (state.noticeProposals.reading || state.noticeProposals.saving)) ||
                        (surface.tab == AppTab.REQUESTS && (state.requestsBusy || state.auxiliaryApplications?.loading == true)) ||
                        (surface.tab == AppTab.FIELD_SERVICE_MEETINGS && state.fieldServiceMeetings?.loading == true) ||
                        (surface.tab == AppTab.SHEPHERDING && (state.shepherding?.loading == true || state.shepherding?.lastVisitsLoading == true || state.groupVisits?.loading == true)) ||
                        (surface.tab == AppTab.SPECIAL_EVENTS && state.specialEvents?.loading == true) ||
                        (surface.tab == AppTab.FAMILIES && state.families?.loading == true) ||
                        (surface.tab == AppTab.PUBLIC_WITNESSING && state.publicWitnessing?.loading == true) ||
                        (surface.tab == AppTab.MAINTENANCE && state.maintenance?.loading == true) ||
                        (surface.tab == AppTab.ATTENDANCE && state.attendanceGraphShown && state.attendanceGraph.loading)
                },
            )
        },
        bottomBar = {
            if (surface != ConnectedSurface.Inbox) {
                AppNavigationBar(
                    tabs = tabs,
                    selectedTab = state.tab,
                    onSelect = selectFromNavigation,
                    moreOpen = surface == ConnectedSurface.More,
                    onOpenMore = viewModel::openMore,
                )
            }
        },
        sideToSide = activeTab == AppTab.ASSIGNMENTS,
    ) {
        val savedCopyFrom = (surface as? ConnectedSurface.Tab)?.let { savedCopyTime(state, it.tab) }?.let(::savedCopyMessage)
        val moreNote = if (surface == ConnectedSurface.More) moreSavedCopyMessage(state) else null
        // The note on More says itself that the phone is offline.
        val offlineSaid = moreNote != null && state.error == null
        AboveScreen(navy = activeTab == AppTab.ASSIGNMENTS) {
            // Offline, this says so on every other screen, also above a saved copy, whose note
            // gives only when it was saved.
            loadErrorBanner(state)?.takeUnless { offlineSaid }?.let {
                MessageBanner(
                    message = it,
                    isError = true,
                    onDismiss = viewModel::dismissMessage,
                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
                )
            }
            state.notice?.let {
                val hasUndo = state.undo?.notice == it
                val undoAvailable = hasUndo && !state.loading
                MessageBanner(
                    message = it,
                    isError = false,
                    isWarning = state.noticeWarning,
                    onDismiss = viewModel::dismissNotice,
                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
                    actionLabel = "Undo".takeIf { undoAvailable },
                    onAction = viewModel::undoLastScheduleChange.takeIf { undoAvailable },
                    // A notice with Undo or a warning stays until it is dismissed or used.
                    autoDismissMillis = NOTICE_AUTO_DISMISS_MILLIS.takeIf { !hasUndo && !state.noticeWarning },
                )
            }
            // The Overview and the schedule each say when they are the copy saved on this phone,
            // and More why some of its rows are not there.
            savedCopyFrom?.let {
                SavedCopyNote(
                    savedAt = it,
                    navy = activeTab == AppTab.ASSIGNMENTS,
                    modifier = Modifier
                        .padding(horizontal = 16.dp, vertical = 8.dp)
                        .testTag(SAVED_COPY_NOTICE_TAG),
                )
            }
            moreNote?.let { note ->
                InfoPanel(
                    title = "Saved copy",
                    message = note,
                    severity = InfoPanelSeverity.Info,
                    modifier = Modifier
                        .padding(horizontal = 16.dp, vertical = 8.dp)
                        .testTag(SAVED_COPY_NOTICE_TAG),
                )
            }
            // A phone without an Overview shows the newest message above its screens instead.
            if (activeTab != null && AppTab.ASSIGNMENTS !in tabs && activeTab != AppTab.MESSAGES) {
                bannerMessages(state.messages, state.hiddenMessageIds).firstOrNull()?.let { message ->
                    var openInFull by key(message.id) { rememberSaveable { mutableStateOf(false) } }
                    CongregationMessageCard(
                        message = message,
                        modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
                        openingFile = state.openingNoticeFile,
                        onOpenInFull = {
                            viewModel.clearNoticeFileError()
                            openInFull = true
                        },
                        actionLabel = "Hide",
                        onAction = { viewModel.hideMessage(message.id) },
                    )
                    NoticeOpenInFull(
                        notice = message.takeIf { openInFull },
                        openingFile = state.openingNoticeFile,
                        fileError = state.noticeFileError,
                        onOpenFile = viewModel::openNoticeFile,
                        onClose = {
                            openInFull = false
                            viewModel.clearNoticeFileError()
                        },
                    )
                }
            }
            // So does the one-time card about notifications.
            if (activeTab != null && AppTab.ASSIGNMENTS !in tabs && state.notificationAccess.offerSettingsCard) {
                NotificationsOffCard(
                    remindersToo = state.reminders.available,
                    onOpenSettings = openNotificationSettingsFromCard,
                    onDismiss = viewModel::endNotificationSettingsCard,
                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp),
                )
            }
        }
        val peopleTabs = NavSlot.PEOPLE.slotTabs(tabs)
        if (activeTab != null && activeTab in peopleTabs && peopleTabs.size > 1) {
            PeopleSwitcher(
                tabs = peopleTabs,
                selected = activeTab,
                onSelect = selectFromNavigation,
            )
        }
        // Where the app's first load is, for the start-up animation on a start screen.
        val firstLoad = startupPhase(state.startupLoad, state.savedCopyPending, state.startupScreenShown)
        Box(modifier = Modifier.weight(1f)) {
            CompositionLocalProvider(LocalStartupMeter provides viewModel.startupMeter) {
            when (surface) {
                ConnectedSurface.Inbox -> InboxScreen(
                    feed = state.inbox,
                    loading = state.inboxLoading,
                    error = state.inboxError,
                    onRefresh = viewModel::refreshInbox,
                    onMarkAllRead = viewModel::markAllInboxRead,
                    onOpenNotification = { item ->
                        viewModel.markInboxNotificationRead(
                            notificationId = item.id,
                            targetTab = item.targetTab,
                            alreadyRead = item.readAt != null,
                            month = item.month,
                            year = item.year,
                            kind = item.kind,
                            date = item.occurrenceDate,
                            assignmentId = item.assignmentId,
                        )
                    },
                )
                ConnectedSurface.More -> MoreScreen(
                    groups = moreGroups(
                        tabs = NavSlot.MORE.slotTabs(tabs),
                        // The parts publishers can't do, and the applications waiting for this phone's answer.
                        openRequests = state.openRequestsCount(),
                        facts = state.moreFacts(siteToday),
                    ),
                    onOpen = openFromMore,
                    loading = state.loading,
                    onRefresh = viewModel::refresh,
                )
                is ConnectedSurface.Tab -> when (surface.tab) {
                // A phone without an Overview opens here, so the start-up animation shows here too.
                AppTab.SCHEDULE -> StartupGate(
                    phase = firstLoad,
                    nothingToShow = state.schedule == null,
                    message = scheduleLoadMessage(loading = true),
                    onScreenShown = viewModel::markStartupScreenShown,
                ) {
                    ScheduleScreen(
                        schedule = state.schedule,
                        loading = state.loading,
                        scopes = state.scheduleActionScopes(),
                        selectedWeekStart = selectedScheduleWeek,
                        currentWeekStart = currentScheduleWeek,
                        showAllWeeks = showAllScheduleWeeks,
                        // Choosing another week forgets an assignment still waiting to be scrolled to.
                        onSelectedWeekChange = { selectedWeek ->
                            selectedScheduleWeekText = selectedWeek.toString()
                            followCurrentScheduleWeek = false
                            showAllScheduleWeeks = false
                            scheduleFocus = null
                        },
                        onShowCurrentWeek = {
                            selectedScheduleWeekText = currentScheduleWeek.toString()
                            followCurrentScheduleWeek = true
                            showAllScheduleWeeks = false
                            scheduleFocus = null
                        },
                        onShowAllWeeks = {
                            showAllScheduleWeeks = true
                            scheduleFocus = null
                        },
                        onRefresh = viewModel::refresh,
                        onChangeAssignment = viewModel::beginSwap,
                        onChangeServiceAssignment = viewModel::beginServiceSwap,
                        onChangePublicTalkAssignment = viewModel::beginPublicTalkSwap,
                        onChangeConductor = viewModel::beginConductorSwap,
                        onChooseVisitPeople = viewModel::openVisitTalkCreator,
                        onPublicTalkHospitality = { talk, offer -> viewModel.setPublicTalkHospitality(talk.id, offer) },
                        publicTalkSaving = state.publicTalkSaving,
                        onChangeSupportAssignment = viewModel::beginSupportSwap,
                        editMode = scheduleEditMode,
                        onEditModeChange = { scheduleEditMode = it },
                        onOpenHistory = viewModel::openScheduleHistory,
                        onMarkNoticeHandled = viewModel::markAssignmentNoticeHandled,
                        noticeSaving = state.noticeSaving,
                        onShareStudentSlipPdf = viewModel::shareStudentSlipPdf,
                        studentSlipPdfBusy = state.studentSlipPdfBusy,
                        focus = scheduleFocus,
                        onFocusHandled = { scheduleFocus = null },
                        ownParticipantId = scheduleOwnParticipantId(state),
                        onPublishDraft = viewModel::openScheduleDraft,
                        publishableDrafts = state.publishableDrafts(),
                    )
                }
                AppTab.ASSIGNMENTS -> overviewPlaces.SaveableStateProvider(overviewVisit) {
                    AssignmentsScreen(
                        assignments = state.ownAssignments,
                        loading = state.loading,
                        startupPhase = firstLoad,
                        onStartupScreenShown = viewModel::markStartupScreenShown,
                        hallDutiesLoading = state.startupLoad && state.hallDuties == null,
                        onRefresh = viewModel::refresh,
                        onOpenReport = {
                            trail = trail.opening(AppTab.FIELD_SERVICE, from = AppTab.ASSIGNMENTS)
                            viewModel.openSelfReports()
                        }.takeIf { monthlyReportPromptVisible(viewModel.monthlyReportPromptHiddenFor, LocalDate.now()) },
                        // Only a report WordPress says is due (from the 1st of the next month) and not sent.
                        report = monthlyReportRowText(
                            state.selfReports?.overview.takeIf { canSendOwnReports(state.effectiveScopes()) },
                        ),
                        onHideReport = viewModel::hideMonthlyReportPrompt,
                        messages = state.messages?.messages.orEmpty(),
                        openedNoticeIds = state.hiddenMessageIds,
                        onOpenNotice = viewModel::hideMessage,
                        onSeeAllNotices = openTab(AppTab.MESSAGES),
                        onOpenNoticeFile = { id, file -> viewModel.openNoticeFile(id, file, inDialog = false) },
                        openingNoticeFile = state.openingNoticeFile,
                        onAllowMessageNotifications = askForNotifications
                            .takeIf { state.messageNotifications.offerPermissionPrompt(state.notificationAccess) },
                        onDismissMessageNotificationPrompt = viewModel::dismissMessageNotificationPrompt,
                        onOpenNotificationSettings = openNotificationSettingsFromCard
                            .takeIf { state.notificationAccess.offerSettingsCard },
                        onDismissNotificationsOff = viewModel::endNotificationSettingsCard,
                        nextPublicTalk = nextPublicTalk(
                            state.schedule,
                            siteToday,
                            notToldOf = state.ownAssignments?.noNextPublicTalk == true,
                        ),
                        onOpenSchedule = openSchedule,
                        onOpenPublicWitnessing = openTab(AppTab.PUBLIC_WITNESSING),
                        onPublicTalkHospitality = { talk, offer -> viewModel.setPublicTalkHospitality(talk.id, offer) },
                        publicTalkSaving = state.publicTalkSaving,
                        hallDuties = state.hallDuties,
                        schedule = state.schedule,
                        // Not the phone's own date: a notice's deadline is the congregation's.
                        siteToday = siteDate,
                        onSendNotice = viewModel::sendAssignmentNotice.takeIf { state.canUseAwayDates() },
                        onWithdrawNotice = viewModel::withdrawAssignmentNotice,
                        noticeSaving = state.noticeSaving,
                        noticeError = state.noticeError,
                        noticeSentCount = state.noticeSentCount,
                        onClearNoticeError = viewModel::clearNoticeError,
                        connectedDataWiped = state.connectedDataWiped,
                        administrator = state.administratorOverview(
                            today = siteToday,
                            actions = AdministratorOverviewActions(
                                onOpenRequests = openTab(AppTab.REQUESTS),
                                onOpenCardRequests = openTab(AppTab.TERRITORIES),
                                onOpenNotices = openTab(AppTab.MESSAGES),
                                onOpenReports = openTab(AppTab.FIELD_SERVICE)?.let { open ->
                                    {
                                        viewModel.pickDueReportsMonth()
                                        open()
                                        showMissingReports = true
                                    }
                                },
                                onHideReports = { viewModel.hideMissingReports(siteToday) }.takeIf { state.canHideMissingReports() },
                                onOpenAttendance = openTab(AppTab.ATTENDANCE)?.let { open ->
                                    { weekStart ->
                                        // The count is entered on the week, not on the graph it was perhaps left on.
                                        viewModel.showAttendanceGraph(false)
                                        open()
                                        weekStart?.let(viewModel::selectAttendanceWeek)
                                    }
                                },
                                onOpenPublicTalks = openTab(AppTab.PUBLIC_TALKS),
                                onOpenDraft = openSchedule?.let { open -> { date: LocalDate -> open(date, null) } },
                                onReplaceSlot = viewModel::beginSwap,
                                onChooseSupport = viewModel::beginSupportSwap,
                                onChooseTalkRole = viewModel::beginPublicTalkSwap,
                                onChooseConductor = viewModel::beginConductorSwap,
                                onChooseVisitPeople = viewModel::openVisitTalkCreator,
                            ),
                            reportsHiddenFor = viewModel.missingReportsHiddenFor,
                        ),
                        emergencyRequest = state.profile?.emergencyInfoRequest,
                        onOpenEmergencyInfo = viewModel::openSelfEmergencyInfo,
                    )
                }
                AppTab.HALL_DUTIES -> HallDutiesScreen(
                    plan = state.hallDuties,
                    loading = state.loading,
                    onRefresh = viewModel::refresh,
                    onEditWeek = viewModel::openHallWeek,
                    onFillWeeks = viewModel::openHallDutyFill,
                    onShareRota = viewModel::shareHallRota,
                    rotaPdfBusy = state.hallRotaPdfBusy,
                )
                AppTab.FIELD_SERVICE_MEETINGS -> FieldServiceMeetingsScreen(
                    state = state.fieldServiceMeetings,
                    onRefresh = viewModel::refreshFieldServiceMeetings,
                    onOpen = viewModel::openFieldServiceMeetingDialog,
                )
                AppTab.SHEPHERDING -> ShepherdingScreen(
                    state = state.shepherding,
                    onRefresh = viewModel::refreshShepherding,
                    onOpen = viewModel::openShepherdingDialog,
                    onMarkDone = viewModel::markShepherdingCallDone,
                    onShowLastVisits = viewModel::showLastVisits,
                    onUndoSkip = viewModel::undoShepherdingSkip,
                    canManageCalls = state.canManageShepherding(),
                    callsNeedScreenLock = state.shepherdingAccess() == ShepherdingAccess.SCREEN_LOCK_NEEDED,
                    canManageGroupVisits = state.canManageGroupVisits(),
                    groupVisitsState = state.groupVisits,
                    onRefreshGroupVisits = viewModel::refreshGroupVisits,
                    onOpenGroupVisit = viewModel::openGroupVisitDialog,
                    onMarkGroupVisitDone = viewModel::markGroupVisitDone,
                )
                AppTab.SPECIAL_EVENTS -> SpecialEventsScreen(
                    state = state.specialEvents,
                    onRefresh = viewModel::refreshSpecialEvents,
                    onOpen = viewModel::openSpecialEventDialog,
                )
                AppTab.PUBLIC_WITNESSING -> PublicWitnessingScreen(
                    state = state.publicWitnessing,
                    onRefresh = viewModel::refreshPublicWitnessing,
                    onBook = viewModel::bookWitnessingShift,
                    onCancel = viewModel::askToCancelWitnessingShift,
                    onConfirm = viewModel::confirmWitnessingQuestion,
                    onDismiss = viewModel::closeWitnessingQuestion,
                )
                AppTab.MAINTENANCE -> MaintenanceScreen(
                    state = state.maintenance,
                    pdfBusy = state.maintenancePdfBusy,
                    onRefresh = viewModel::refreshMaintenance,
                    onShowManage = viewModel::showMaintenanceManage,
                    onSelectAssignment = viewModel::selectMaintenanceAssignment,
                    onToggleChecklist = viewModel::toggleMaintenanceChecklist,
                    onOpenHelperCandidates = viewModel::loadMaintenanceCandidates,
                    onSubmitHelperRequest = viewModel::submitMaintenanceHelperRequest,
                    onSubmitCompletion = viewModel::completeMaintenanceAssignment,
                    onRecordAssignment = viewModel::recordMaintenanceAssignment,
                    onCancelAssignment = viewModel::cancelMaintenanceAssignment,
                    onCreateAssignment = viewModel::createMaintenanceAssignment,
                    onSkipMonth = viewModel::skipMaintenanceMonth,
                    onHandleHelperRequest = viewModel::handleMaintenanceHelperRequest,
                    onOpenAssignmentPdf = viewModel::openMaintenanceAssignmentPdf,
                    onOpenCardPdf = viewModel::openMaintenanceCardPdf,
                    onOpenYearlySchedulePdf = viewModel::openMaintenanceYearlySchedulePdf,
                )
                AppTab.PUBLIC_TALKS -> {
                    val canManageProgramme = state.schedule?.canManagePublicTalkProgramme == true
                    val programmeActions = remember(viewModel) {
                        PublicTalkProgrammeActions(
                            onReload = viewModel::reloadPublicTalkProgramme,
                            onSaveOutline = viewModel::saveProgrammeOutline,
                            onSaveSpeaker = viewModel::saveProgrammeSpeaker,
                            onSaveVisiting = viewModel::saveProgrammeVisiting,
                            onSaveAway = viewModel::saveProgrammeAway,
                            onDeleteAway = viewModel::deleteProgrammeAway,
                            onPreviewAutoFill = viewModel::previewProgrammeAutoFill,
                            onApplyAutoFill = viewModel::applyProgrammeAutoFill,
                            onImportCsv = viewModel::importProgrammeCsv,
                            onToggleSuggestions = viewModel::toggleOutlineSuggestions,
                            onReviewSuggestion = viewModel::reviewOutlineSuggestion,
                            onClearMutationError = viewModel::clearProgrammeMutationError,
                        )
                    }
                    PublicTalksScreen(
                        schedule = state.schedule,
                        loading = state.loading,
                        today = siteToday,
                        onRefresh = viewModel::refresh,
                        onOpenSchedule = openSchedule,
                        saving = state.publicTalkSaving,
                        onHospitality = { talk, offer -> viewModel.setPublicTalkHospitality(talk.id, offer) },
                        onEdit = { talk: PublicTalk -> viewModel.openPublicTalkEditor(talk.id) }
                            .takeIf { state.schedule?.canManagePublicTalks == true },
                        onAdd = { viewModel.openPublicTalkCreator() }
                            .takeIf { state.schedule?.canManagePublicTalks == true },
                        onChooseVisitPeople = viewModel::openVisitTalkCreator
                            .takeIf { state.schedule?.canManagePublicTalks == true },
                        onChooseConductor = viewModel::beginConductorSwap
                            .takeIf { state.schedule?.canManagePublicTalks == true },
                        onExport = viewModel::openPublicTalkExport
                            .takeIf { state.schedule?.canExportPublicTalks == true },
                        onExportAway = viewModel::openAwayTalkExport
                            .takeIf { state.schedule?.canExportPublicTalks == true },
                        canManageProgramme = canManageProgramme,
                        programmeState = state.publicTalkProgramme,
                        onShowProgramme = viewModel::showPublicTalkProgramme,
                        programmeActions = programmeActions.takeIf { canManageProgramme },
                        onPublishDraft = viewModel::openScheduleDraft.takeIf { DraftKind.PUBLIC_TALKS in state.publishableDrafts() },
                    )
                }
                AppTab.TERRITORIES -> {
                    // A territory servant's phone (WordPress says so with every load) shows every
                    // card with who has it, and its own requests list; any other phone, as before.
                    val servant = state.territoryServant
                    val portfolio = servant?.portfolio ?: state.territories
                    // A Group Overseer's phone opens here, so the start-up animation shows here too.
                    StartupGate(
                        phase = firstLoad,
                        nothingToShow = portfolio == null && state.personalTerritories == null,
                        message = TERRITORY_CARDS_LOADING_MESSAGE,
                        onScreenShown = viewModel::markStartupScreenShown,
                    ) {
                        TerritoriesScreen(
                            portfolio = portfolio,
                            detailState = state.territoryDetail,
                            loading = state.loading,
                            onRefresh = viewModel::refresh,
                            onOpenCard = viewModel::openTerritoryCard,
                            onCloseCard = viewModel::closeTerritoryCard,
                            requests = servant?.requests ?: state.territoryRequests,
                            cardRequests = state.cardRequests,
                            requestCards = state.territoryRequestCards.orEmpty(),
                            // Requests go in for this phone's own groups, never the servant's every group.
                            requestGroups = state.territories?.groups.orEmpty(),
                            canRequest = hasTerritoryRequestScope(state),
                            // Mark returned stands in for Mark complete on a servant's phone.
                            canComplete = hasTerritoryCompleteScope(state) && servant == null,
                            canManage = servant != null || hasTerritoryManageScope(state),
                            actionSaving = state.territoryActionSaving,
                            dialogState = state.territoryDialog,
                            onOpenDialog = viewModel::openTerritoryDialog,
                            onCloseDialog = viewModel::closeTerritoryDialog,
                            onClearDialogError = viewModel::clearTerritoryDialogError,
                            onRequestCard = viewModel::requestTerritoryCard,
                            onCompleteCard = viewModel::completeTerritoryCard,
                            onApproveRequest = { request, assigneeType, name, date, territoryId ->
                                viewModel.approveTerritoryRequest(request, assigneeType, name, date, territoryId)
                            },
                            onDeclineRequest = viewModel::declineTerritoryRequest,
                            offlineMaps = state.offlineMaps,
                            offlineCards = state.offlineCards,
                            onSaveOffline = viewModel::saveTerritoryMapsOffline,
                            onRemoveOffline = viewModel::removeOfflineTerritoryMaps,
                            canSaveOffline = canViewTerritoryCards(state.effectiveScopes()),
                            servant = servant,
                            onGiveOut = viewModel::giveOutTerritoryCard,
                            onMarkReturned = viewModel::returnTerritoryCard,
                            onOpenRecord = viewModel::openTerritoryRecord,
                            personalTerritories = state.personalTerritories,
                            onReturnPersonalCard = viewModel::returnPersonalTerritoryCard,
                            onRequestPersonalTerritory = viewModel::requestPersonalTerritory,
                        )
                    }
                }
                AppTab.FIELD_SERVICE -> FieldServiceScreen(
                    month = state.fieldService,
                    year = fieldServiceYear(state),
                    monthValue = fieldServiceMonthValue(state),
                    loading = state.loading || state.fieldServiceLoading || viewModel.fieldServiceAwaited,
                    saving = state.fieldServiceSaving,
                    // A field-service scope on an administrator phone; on a publisher phone,
                    // WordPress's groupLeader for a group's overseer or assistant.
                    canWrite = state.canEnterGroupReports(),
                    onRefresh = viewModel::refreshFieldService,
                    onSelectPeriod = viewModel::selectFieldServicePeriod,
                    onSave = viewModel::saveFieldServiceReports,
                    showGroupReports = state.canViewGroupReports(),
                    selfReports = state.selfReports.takeIf { canSendOwnReports(state.effectiveScopes()) },
                    onRetrySelfReports = viewModel::refreshFieldService,
                    onSubmitSelfReport = viewModel::submitSelfReport,
                    reportBusy = state.fieldServiceReportBusy,
                    onShareReport = viewModel::shareFieldServiceReport
                        .takeIf { state.canViewGroupReports() },
                    today = siteToday,
                    onUnsavedChange = viewModel::fieldServiceEditsChanged,
                    groupReportsNeedScreenLock = state.groupReportsAccess() == GroupReportsAccess.SCREEN_LOCK_NEEDED,
                    // WordPress says with GET /me whether this phone's publisher keeps pioneer hours.
                    onOpenPioneerHours = viewModel::openPioneerHours.takeIf { state.canUsePioneerHours() },
                    // The same answer says whether there is a goal, also while the report is loading.
                    pioneerHoursHaveGoal = !state.asksPioneerHoursTotals(),
                    // Null on a phone without the log; otherwise loading until the first read answers.
                    pioneerHoursSummary = (state.pioneerHoursSummary ?: PioneerHoursSummaryUiState())
                        .takeIf { state.canUsePioneerHours() },
                    onPrefillPioneerHours = viewModel::loadPioneerHoursForReport.takeIf { state.canUsePioneerHours() },
                    onCarryForwardPioneerHours = viewModel::carryForwardPioneerHoursForReport.takeIf { state.canUsePioneerHours() },
                    auxiliaryPioneer = state.auxiliaryPioneer.takeIf { canSendOwnReports(state.effectiveScopes()) },
                    onApplyAuxiliaryPioneer = viewModel::applyAuxiliaryPioneer,
                    onWithdrawAuxiliaryPioneer = viewModel::withdrawAuxiliaryPioneer,
                    onDismissAuxiliaryMessage = viewModel::dismissAuxiliaryPioneerMessage,
                    readGroupDraftState = remember(viewModel) { { viewModel.fieldServiceDraftState } },
                    onUpdateGroupDraft = viewModel::updateFieldServiceDraft,
                    onDiscardGroupDrafts = viewModel::discardFieldServiceDrafts,
                    onOpenSelfReport = viewModel::openSelfReportEditor,
                    onUpdateSelfReportDraft = viewModel::updateSelfReportDraft,
                    onCancelSelfReport = viewModel::cancelSelfReportEditor,
                    onTransformSelfReportDraft = viewModel::transformSelfReportDraft,
                    showMissing = showMissingReports,
                    onMissingShown = { showMissingReports = false },
                    openOwn = openOwnService,
                    onOwnOpened = { openOwnService = null },
                    remindingParticipantIds = state.fieldServiceRemindingIds,
                    bulkReminding = state.fieldServiceBulkReminding,
                    remindedParticipantKeys = state.fieldServiceRemindedAt.keys,
                    onRemindPublisher = viewModel::remindFieldServicePublisher
                        .takeIf { state.canEnterGroupReports() },
                    onRemindPublishers = viewModel::remindFieldServicePublishers
                        .takeIf { state.canEnterGroupReports() },
                )
                AppTab.ATTENDANCE -> {
                    val attendanceWeek = viewModel.attendanceWeek()
                    val attendanceCurrentWeek = scheduleWeekStart(siteToday)
                    AttendanceScreen(
                        weekStart = attendanceWeek,
                        currentWeekStart = attendanceCurrentWeek,
                        meetings = attendanceWeekMeetings(state.attendanceMonths, attendanceWeek),
                        loading = state.loading,
                        saving = state.attendanceSaving,
                        canWrite = hasAttendanceWriteScope(state),
                        onRefresh = viewModel::refreshAttendance,
                        onSelectWeek = viewModel::selectAttendanceWeek,
                        onSave = viewModel::saveAttendance,
                        graphAvailable = state.canShowAttendanceGraph(),
                        showGraph = state.attendanceGraphShown,
                        onShowGraph = viewModel::showAttendanceGraph,
                        graph = state.attendanceGraph,
                        onSelectGraphView = viewModel::selectAttendanceGraphView,
                        onSelectServiceYear = viewModel::selectAttendanceServiceYear,
                        onSelectRecentMonths = viewModel::selectAttendanceRecentMonths,
                        split = state.attendanceMonths.values.any { it.split },
                        entryDays = state.attendanceEntryDays(),
                        typed = state.attendanceTyped,
                        onType = viewModel::typeAttendance,
                        onDiscard = { viewModel.discardAttendance(attendanceWeek) },
                        memorial = attendanceWeekMemorial(state.attendanceMonths, attendanceWeek, attendanceCurrentWeek),
                        memorialLoading = state.memorial?.let { it.attendance == null } == true,
                        onOpenMemorial = viewModel::openMemorial,
                    )
                    state.memorial?.let { open ->
                        open.attendance?.let { attendance ->
                            // What Android kept of the boxes comes back only beside the numbers it was typed
                            // over: beside newer ones a save would undo somebody else's without a word.
                            key(attendance.year, attendance.counts) {
                                MemorialAttendanceDialog(
                                    memorial = attendance,
                                    canWrite = hasAttendanceWriteScope(state),
                                    saving = open.saving,
                                    error = open.error,
                                    onDismiss = viewModel::closeMemorial,
                                    onSave = viewModel::saveMemorial,
                                )
                            }
                        }
                    }
                }
                AppTab.DIRECTORY -> DirectoryScreen(
                    directory = state.directory,
                    loading = state.loading,
                    onRefresh = viewModel::refresh,
                    canWrite = hasDirectoryWriteScope(state),
                    saving = state.directorySaving,
                    dialog = state.directoryDialog,
                    dialogError = state.directoryDialogError,
                    onOpenEdit = viewModel::openDirectoryEditDialog,
                    onOpenCreate = viewModel::openDirectoryCreateDialog,
                    onDismissDialog = viewModel::closeDirectoryDialog,
                    onSave = viewModel::saveParticipant,
                    onAdd = viewModel::addParticipant,
                )
                AppTab.FAMILIES -> FamiliesScreen(
                    state = state.families,
                    onRefresh = viewModel::refreshFamilies,
                    onOpen = viewModel::openFamilyDialog,
                    onOpenEmergency = openTab(AppTab.EMERGENCY),
                )
                AppTab.EMERGENCY -> EmergencyScreen(
                    overview = state.emergency,
                    loading = state.loading,
                    onRefresh = viewModel::refresh,
                    contacts = state.emergencyContacts,
                    onShowContacts = viewModel::openEmergencyContacts,
                    onCloseContacts = viewModel::closeEmergencyContacts,
                    manage = state.emergencyManage,
                    onOpenAddFamily = viewModel::openAddEmergencyFamily,
                    onManageFamily = viewModel::openManageEmergencyFamily,
                    onCloseFamilyDetail = viewModel::closeManageEmergencyFamily,
                    onOpenEditFamily = viewModel::openEditEmergencyFamily,
                    onSaveFamily = viewModel::saveEmergencyFamily,
                    onDismissFamilyEditor = viewModel::closeEmergencyFamilyEditor,
                    onDeleteFamily = viewModel::deleteEmergencyFamily,
                    onOpenRecordEditor = viewModel::openEmergencyRecordEditor,
                    onSaveRecord = viewModel::saveEmergencyRecord,
                    onDismissRecordEditor = viewModel::closeEmergencyRecordEditor,
                    onDeleteRecord = viewModel::deleteEmergencyRecord,
                    onCreateInvite = viewModel::createEmergencyInvite,
                    onRevokeInvite = viewModel::revokeEmergencyInvite,
                    onLoadDeletionRequests = viewModel::loadEmergencyDeletionRequests,
                    onOpenDeletionRequest = viewModel::openEmergencyDeletionRequest,
                    onResolveDeletionRequest = viewModel::resolveEmergencyDeletionRequest,
                    onDismissDeletionRequest = viewModel::closeEmergencyDeletionRequest,
                    onDismissManageMessage = viewModel::dismissEmergencyManageMessage,
                )
                AppTab.CONNECT -> ConnectScreen(
                    showLinks = state.canManageConnectLinks(),
                    overview = state.connectLinks,
                    busy = state.connectLinkBusy,
                    linksError = state.connectLinksError,
                    created = state.createdConnectLink,
                    onRefresh = viewModel::refreshConnect,
                    onCreate = viewModel::createConnectLink,
                    onRevoke = viewModel::revokeConnectLink,
                    onDismissCreated = viewModel::dismissCreatedConnectLink,
                    connections = state.appConnections,
                    connectionsBusy = state.connectionsBusy,
                    connectionsError = state.connectionsError,
                    onRevokeConnection = viewModel::revokeAppConnection,
                    createdCode = state.createdWebCode,
                    onCreateCode = viewModel::createWebCode,
                )
                AppTab.REQUESTS -> RequestsScreen(
                    open = state.schedule?.publisherNotices,
                    requests = state.publisherRequests,
                    historyUnavailable = state.requestsHistoryUnavailable,
                    terminology = state.schedule?.terminology ?: ScheduleTerminology(),
                    today = siteToday,
                    loading = state.requestsBusy,
                    saving = state.noticeSaving,
                    onRefresh = viewModel::refreshRequests,
                    onMarkHandled = viewModel::markAssignmentNoticeHandled,
                    // Opens the schedule on the part's week, at the part, highlighted (ScheduleFocus).
                    onShowInSchedule = openSchedule?.let { open ->
                        { notice: PublisherNotice -> parseScheduleDateOrNull(notice.date)?.let { date -> open(date, notice.target) } }
                    },
                    // A meeting for field service is on its own screen: Change overseer opens there, on its
                    // date, and back leads to Requests again, for the next one.
                    onChangeOverseer = { notice: PublisherNotice ->
                        viewModel.changeOverseerWhenLoaded(notice.target)
                        openFromHere(AppTab.FIELD_SERVICE_MEETINGS)
                    }.takeIf { AppTab.FIELD_SERVICE_MEETINGS in tabs },
                    // The Coordinator's, the Secretary's or the Service Overseer's phone answers these.
                    applications = (state.auxiliaryApplications ?: AuxiliaryApplicationsUiState())
                        .takeIf { state.canDecideAuxiliaryPioneer() },
                    onDecideApplication = viewModel::decideAuxiliaryPioneer,
                    showNotices = state.showsPublisherNotices(),
                )
                AppTab.MESSAGES -> {
                    val approvalActions = NoticeApprovalActions(
                        onRefresh = viewModel::refreshNoticeProposals,
                        onSend = viewModel::proposeNotice,
                        onTakeBack = viewModel::takeBackNotice,
                        onTakenBackShown = viewModel::takenBackNoticesShown,
                        onDecide = viewModel::decideNotice,
                        onOpenFile = { id, file -> viewModel.openNoticeFile(id, file, inDialog = false, forApproval = true) },
                        onAddFiles = viewModel::addProposalFiles,
                        onDropFile = viewModel::dropProposalFile,
                    )
                    if (state.canSendMessages()) {
                        SendMessageScreen(
                            messages = state.messages,
                            loading = state.loading,
                            sending = state.messageSending,
                            onRefresh = viewModel::refreshMessages,
                            onPost = viewModel::sendNotice,
                            onChange = viewModel::updateNotice,
                            onSetPinned = viewModel::setNoticePinned,
                            onTurnOff = viewModel::turnOffNotice,
                            files = state.noticeFiles,
                            onAddFiles = viewModel::addNoticeFiles,
                            onDropFile = viewModel::dropNoticeFile,
                            onRemoveFile = viewModel::removeNoticeFile,
                            onOpenFile = viewModel::openNoticeFile,
                            openingFile = state.openingNoticeFile,
                            fileError = state.noticeFileError,
                            onClearFileError = viewModel::clearNoticeFileError,
                            openedNoticeIds = state.hiddenMessageIds,
                            onOpenNotice = viewModel::hideMessage,
                            savedCopy = state.messagesFromSavedCopy,
                            tappedNotices = state.tappedNotices,
                            onTappedNoticesShown = viewModel::tappedNoticesShown,
                            approvals = noticeApprovals,
                            approvalActions = approvalActions,
                            writing = noticesPosting,
                        )
                    } else {
                        NoticeBoardScreen(
                            messages = state.messages,
                            loading = state.loading,
                            onRefresh = viewModel::refreshMessages,
                            onOpenFile = viewModel::openNoticeFile,
                            openingFile = state.openingNoticeFile,
                            fileError = state.noticeFileError,
                            onClearFileError = viewModel::clearNoticeFileError,
                            openedNoticeIds = state.hiddenMessageIds,
                            onOpenNotice = viewModel::hideMessage,
                            savedCopy = state.messagesFromSavedCopy,
                            tappedNotices = state.tappedNotices,
                            onTappedNoticesShown = viewModel::tappedNoticesShown,
                            approvals = noticeApprovals,
                            approvalActions = approvalActions,
                            writing = noticesWriting,
                        )
                    }
                }
                AppTab.SETTINGS -> SettingsScreen(
                    profile = state.profile,
                    loading = state.loading,
                    onRefresh = viewModel::refresh,
                    onDisconnect = viewModel::disconnect,
                    reminders = state.reminders,
                    onSevenDaysBeforeReminderChanged =
                        viewModel::setSevenDaysBeforeReminderEnabled,
                    onOneDayBeforeReminderChanged =
                        viewModel::setOneDayBeforeReminderEnabled,
                    onDailyReminderChanged = viewModel::setDailyReminderEnabled,
                    onWeeklyReminderChanged = viewModel::setWeeklyReminderEnabled,
                    onMonthlyReportReminderChanged = viewModel::setMonthlyReportReminderEnabled,
                    onReminderTimeChanged = viewModel::setReminderTime,
                    notificationAccess = state.notificationAccess,
                    onAllowNotifications = askForNotifications,
                    messageNotifications = state.messageNotifications,
                    onMessageNotificationsChanged = viewModel::setMessageNotificationsEnabled,
                    showInboxNotifications = inboxAvailable,
                    inboxNotifications = state.inboxNotifications,
                    onInboxNotificationsChanged = viewModel::setInboxNotificationsEnabled,
                    instantAlerts = state.instantAlerts,
                    onInstantAlertsChanged = viewModel::setInstantAlertsEnabled,
                    textScale = state.textScale,
                    onTextScaleChanged = viewModel::setTextScale,
                    storage = state.storage,
                    showDownloadedMaps = AppTab.TERRITORIES in tabs,
                    downloadedMapCount = state.offlineMaps.savedCount,
                    onShowStorage = viewModel::refreshStorage,
                    onKeepOfflineCopyChanged = viewModel::setKeepOfflineCopy,
                    onClearSavedCopy = viewModel::clearSavedCopy,
                    onDeleteDownloadedMaps = viewModel::deleteDownloadedMaps,
                    openAt = settingsSection,
                    onOpenedAt = { settingsSection = null },
                )
            }
            }
            }
        }
    }
}

/**
 * The frame around every connected screen: [topBar] above, [bottomBar] below,
 * and [content] between them. The window is edge-to-edge (Android 15 and later
 * always draw an app behind the system bars, and MainActivity asks for the same
 * on Android 10 to 14), so the bars keep their own content clear of the system
 * bars and any camera cutout. The content also ends where the keyboard begins:
 * MainActivity's adjustResize stops Android panning the whole window, so the
 * header stays put, the focused field scrolls into view above the keyboard, and
 * the bottom bar waits behind it.
 *
 * With [sideToSide] the content is as wide as the window, and keeps clear of the
 * camera cutout and Android's buttons beside it by itself ([clearOfSides]): the
 * Overview, whose navy header runs on from the bar above it.
 */
@Composable
internal fun ConnectedScaffold(
    topBar: @Composable () -> Unit,
    bottomBar: @Composable () -> Unit,
    sideToSide: Boolean = false,
    content: @Composable ColumnScope.() -> Unit,
) {
    Scaffold(topBar = topBar, bottomBar = bottomBar) { padding ->
        val kept = if (sideToSide) {
            PaddingValues(top = padding.calculateTopPadding(), bottom = padding.calculateBottomPadding())
        } else {
            padding
        }
        Column(
            modifier = Modifier
                .fillMaxSize()
                .padding(kept)
                // The bars' padding already covers the navigation bar, so only
                // the part of the keyboard above the bottom bar is added.
                .consumeWindowInsets(kept)
                .imePadding(),
            content = content,
        )
    }
}

private val ScreenTrailSaver = listSaver<ScreenTrail, String>({ it.saved() }, ScreenTrail::restored)

/** The one entry of the holder that keeps the connected pages' saved state behind the privacy notice. */
private const val CONNECTED_APP_STATE_KEY = "connected-app"
internal const val ABOVE_SCREEN_TAG = "connected-above-screen"

/**
 * The banners and cards above a connected screen. At large text they could
 * fill all the space between the bars, leaving the screen no height and their
 * own buttons under the bottom bar, so they take at most half of it and scroll
 * there. Called first in the frame, so it is measured against that whole space.
 * On the Overview they stand on its [navy], between the bar and the header it runs on into.
 */
@Composable
internal fun ColumnScope.AboveScreen(navy: Boolean = false, content: @Composable ColumnScope.() -> Unit) {
    val scroll = rememberScrollState()
    Column(
        modifier = Modifier
            .fillMaxWidth()
            .then(if (navy) Modifier.background(MaterialTheme.colorScheme.overviewHeader) else Modifier)
            .clearOfSides()
            .layout { measurable, constraints ->
                val capped = if (constraints.hasBoundedHeight) {
                    constraints.copy(maxHeight = constraints.maxHeight / 2)
                } else {
                    constraints
                }
                val placeable = measurable.measure(capped)
                layout(placeable.width, placeable.height) { placeable.placeRelative(0, 0) }
            }
            // Announced as scrollable only when it doesn't fit.
            .verticalScroll(scroll, enabled = scroll.maxValue > 0)
            .testTag(ABOVE_SCREEN_TAG),
        content = content,
    )
}

/** Each screen's name in the header. */
internal fun connectedScreenTitle(tab: AppTab): String = when (tab) {
    AppTab.SCHEDULE -> "Schedule"
    AppTab.ASSIGNMENTS -> "Overview"
    AppTab.TERRITORIES -> "Maps"
    AppTab.FIELD_SERVICE -> "Field service"
    AppTab.ATTENDANCE -> "Attendance"
    AppTab.DIRECTORY -> "Directory"
    AppTab.FAMILIES -> "Families"
    AppTab.EMERGENCY -> "Emergency info"
    AppTab.MESSAGES -> "Notice board"
    AppTab.PUBLIC_TALKS -> "Public talks"
    AppTab.HALL_DUTIES -> "Hall cleaning"
    AppTab.FIELD_SERVICE_MEETINGS -> "Field service meetings"
    AppTab.SHEPHERDING -> "Shepherding"
    AppTab.SPECIAL_EVENTS -> "Special events"
    AppTab.PUBLIC_WITNESSING -> "Public witnessing"
    AppTab.MAINTENANCE -> "Maintenance"
    AppTab.REQUESTS -> "Requests"
    AppTab.CONNECT -> "Connect phones"
    AppTab.SETTINGS -> "Settings"
}

/** The label read out for the header's refresh button on each screen. */
internal fun refreshDescription(tab: AppTab): String = when (tab) {
    AppTab.SCHEDULE -> "Refresh schedule"
    AppTab.ASSIGNMENTS -> "Refresh assignments"
    AppTab.TERRITORIES -> "Refresh territory cards"
    AppTab.FIELD_SERVICE -> "Refresh field service"
    AppTab.ATTENDANCE -> "Refresh attendance"
    AppTab.DIRECTORY -> "Refresh directory"
    AppTab.FAMILIES -> "Refresh families"
    AppTab.EMERGENCY -> "Refresh emergency info"
    AppTab.MESSAGES -> "Refresh notices"
    AppTab.PUBLIC_TALKS -> "Refresh public talks"
    AppTab.HALL_DUTIES -> "Refresh hall cleaning"
    AppTab.FIELD_SERVICE_MEETINGS -> "Refresh field service meetings"
    AppTab.SHEPHERDING -> "Refresh shepherding calls"
    AppTab.SPECIAL_EVENTS -> "Refresh special events"
    AppTab.PUBLIC_WITNESSING -> "Refresh public witnessing shifts"
    AppTab.MAINTENANCE -> "Refresh maintenance task cards"
    AppTab.REQUESTS -> "Refresh requests"
    AppTab.CONNECT -> "Refresh connect links and app connections"
    AppTab.SETTINGS -> "Refresh connection"
}

/** Each top-level connected surface's title in the header. */
internal fun connectedSurfaceTitle(surface: ConnectedSurface): String = when (surface) {
    ConnectedSurface.Inbox -> "Inbox"
    ConnectedSurface.More -> "More"
    is ConnectedSurface.Tab -> connectedScreenTitle(surface.tab)
}

/** The label read out for the header's refresh button on each top-level surface. */
internal fun refreshDescription(surface: ConnectedSurface): String = when (surface) {
    ConnectedSurface.Inbox -> "Refresh inbox"
    ConnectedSurface.More -> "Refresh"
    is ConnectedSurface.Tab -> refreshDescription(surface.tab)
}

/**
 * One slim bar: the screen's name with the congregation under it; both wrap when
 * text is large. The refresh button lives here once instead of on every screen
 * (pulling the list down also refreshes). On the Overview it is the top of the
 * navy header the screen continues (see [overviewHeader]).
 */
@Composable
internal fun ConnectedAppHeader(
    congregationName: String?,
    tab: AppTab = AppTab.SCHEDULE,
    surface: ConnectedSurface = ConnectedSurface.Tab(tab),
    sectionOverride: String? = null,
    inboxUnreadCount: Int? = null,
    onOpenInbox: (() -> Unit)? = null,
    onRefresh: (() -> Unit)? = null,
    refreshing: Boolean = false,
    /** Shown on a screen reached from another screen: returns there. */
    onBack: (() -> Unit)? = null,
    backDescription: String = "Back",
    refreshContentDescription: String = refreshDescription(surface),
) {
    val title = congregationName?.trim()?.takeIf(String::isNotEmpty)
        ?: "Congregation Assistant"
    val section = sectionOverride ?: connectedSurfaceTitle(surface)
    val onOverview = surface == ConnectedSurface.Tab(AppTab.ASSIGNMENTS)
    val colors = MaterialTheme.colorScheme
    val contentColor = if (onOverview) colors.onOverviewHeader else colors.onSurface
    if (onOverview) LightStatusBarIcons()
    Surface(
        color = if (onOverview) colors.overviewHeader else colors.surface,
        contentColor = contentColor,
        tonalElevation = 2.dp,
    ) {
        Column(modifier = Modifier.fillMaxWidth()) {
            Row(
                modifier = Modifier
                    .fillMaxWidth()
                    // Below the status bar, and in landscape clear of the navigation
                    // buttons and any camera cutout at the sides, as Material's own
                    // top app bars are. Only the bar's background reaches the edges.
                    .windowInsetsPadding(
                        WindowInsets.systemBars
                            .union(WindowInsets.displayCutout)
                            .only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal),
                    )
                    .padding(start = if (onBack != null) 4.dp else 16.dp, end = 4.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                if (onBack != null) {
                    IconButton(
                        onClick = onBack,
                        // Explicit, like the refresh button: the default is a 40dp icon button.
                        modifier = Modifier
                            .size(48.dp)
                            .testTag(CONNECTED_HEADER_BACK_TAG),
                    ) {
                        Icon(imageVector = AppIcons.ArrowBack, contentDescription = backDescription)
                    }
                }
                Column(
                    modifier = Modifier
                        .weight(1f)
                        .padding(vertical = 8.dp)
                        .semantics(mergeDescendants = true) { heading() },
                ) {
                    Text(
                        text = section,
                        style = MaterialTheme.typography.titleLarge,
                        maxLines = 2,
                    )
                    Text(
                        text = title,
                        style = MaterialTheme.typography.bodyLarge,
                        color = if (onOverview) contentColor else colors.onSurfaceVariant,
                        maxLines = 3,
                        overflow = TextOverflow.Ellipsis,
                    )
                }
                if (onOpenInbox != null) InboxButton(unread = inboxUnreadCount ?: 0, onOpen = onOpenInbox)
                if (onRefresh != null) {
                    RefreshIconButton(
                        loading = refreshing,
                        onRefresh = onRefresh,
                        refreshContentDescription = refreshContentDescription,
                        compact = true,
                    )
                }
            }
            if (refreshing) {
                LinearProgressIndicator(
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(3.dp),
                    color = if (onOverview) contentColor else colors.primary,
                    trackColor = (if (onOverview) contentColor else colors.primaryContainer).copy(alpha = 0.2f),
                )
            }
        }
    }
}

/**
 * The bell with how many updates are unread. The number lies over the button instead of in it,
 * where the button's circle would cut it off, and is said as the button's state. A wide one, at
 * large text or "99+", reaches further left over the bell and never over the button beside it.
 * The bell doesn't grow with the text, so the number grows only as far as leaves it to be seen.
 */
@Composable
private fun InboxButton(unread: Int, onOpen: () -> Unit) {
    Box {
        IconButton(
            onClick = onOpen,
            modifier = Modifier
                // Explicit, like the refresh button: the default is a 40dp icon button.
                .size(InboxButtonSize)
                .semantics { if (unread > 0) stateDescription = unreadUpdates(unread) },
        ) {
            Icon(
                painter = painterResource(R.drawable.ic_nav_inbox),
                contentDescription = "Inbox",
            )
        }
        if (unread > 0) {
            val density = LocalDensity.current
            CompositionLocalProvider(
                LocalDensity provides Density(density.density, density.fontScale.coerceAtMost(INBOX_NUMBER_MAX_FONT_SCALE)),
            ) {
                Badge(
                    modifier = Modifier
                        .layout { measurable, _ ->
                            val number = measurable.measure(Constraints())
                            val button = InboxButtonSize.roundToPx()
                            layout(button, button) {
                                number.placeRelative(
                                    x = minOf(InboxNumberStart.roundToPx(), button - number.width),
                                    y = InboxNumberBottom.roundToPx() - number.height,
                                )
                            }
                        }
                        .clearAndSetSemantics { testTag = INBOX_NUMBER_TAG },
                ) {
                    Text(if (unread > 99) "99+" else unread.toString())
                }
            }
        }
    }
}

internal const val INBOX_NUMBER_TAG = "inbox-number"
private const val INBOX_NUMBER_MAX_FONT_SCALE = 1.3f

private val InboxButtonSize = 48.dp

// Where Material's BadgedBox puts a number on a 24dp icon in the middle of that button.
private val InboxNumberStart = 24.dp
private val InboxNumberBottom = 26.dp

/**
 * The status bar's clock and icons in white while this is shown: the Overview's header behind
 * them is navy in the light theme too. The dark theme has them white on every screen.
 *
 * `enableEdgeToEdge` (see MainActivity) gives the icons the theme's colour again each time the
 * window is told of a change, such as a phone turned from one side onto the other, which does not
 * make the activity anew. It hears of that in a hidden view at the end of the window, so one of
 * ours stands behind that and has the last word.
 */
@Composable
private fun LightStatusBarIcons() {
    val window = LocalActivity.current?.window ?: return
    val view = LocalView.current
    val darkTheme = isSystemInDarkTheme()
    DisposableEffect(window, view, darkTheme) {
        val bars = WindowCompat.getInsetsController(window, view)
        val listener = object : View(window.context) {
            override fun onConfigurationChanged(newConfig: Configuration?) {
                bars.isAppearanceLightStatusBars = false
            }
        }.apply {
            visibility = View.GONE
            setWillNotDraw(true)
        }
        val windowViews = window.decorView as ViewGroup
        windowViews.addView(listener)
        bars.isAppearanceLightStatusBars = false
        onDispose {
            windowViews.removeView(listener)
            bars.isAppearanceLightStatusBars = !darkTheme
        }
    }
}

@Composable
internal fun AppNavigationBar(
    tabs: List<AppTab>,
    selectedTab: AppTab,
    onSelect: (AppTab) -> Unit,
    moreOpen: Boolean = false,
    onOpenMore: () -> Unit = {},
    /** What the bar keeps its items clear of, such as Android's buttons beside it when sideways. */
    windowInsets: WindowInsets = NavigationBarDefaults.windowInsets,
) {
    val slots = groupedNavigationSlots(tabs)
    val visibleLabels = slots.map(::navigationSlotVisibleLabel)
    val labelStyle = MaterialTheme.typography.labelMedium
    BoxWithConstraints(modifier = Modifier.fillMaxWidth()) {
        // Every label in the bar shares one size: the user's own text size when the
        // widest label fits its tab, otherwise the largest size at which it does, so a
        // phone held sideways or a tablet keeps larger labels than a narrow phone. Every
        // item keeps its icon and full accessible name, and the screens themselves scale
        // without a cap.
        val labelDensity = rememberNavigationLabelDensity(
            labels = visibleLabels,
            style = labelStyle,
            barWidth = constraints.maxWidth,
            windowInsets = windowInsets,
        )
        NavigationBar(
            containerColor = MaterialTheme.colorScheme.surfaceContainer,
            windowInsets = windowInsets,
        ) {
            slots.forEach { slot ->
                val slotTabs = slot.slotTabs(tabs)
                val current = selectedTab in slotTabs
                NavigationItem(
                    selected = if (slot == NavSlot.MORE) moreOpen || current else !moreOpen && current,
                    onClick = {
                        when (slot) {
                            NavSlot.MORE -> onOpenMore()
                            else -> onSelect(if (current) selectedTab else slotTabs.first())
                        }
                    },
                    accessibleLabel = when (slot) {
                        NavSlot.HOME -> "Assignment overview"
                        NavSlot.SCHEDULE -> "Schedule"
                        NavSlot.SERVICE -> "Field service"
                        NavSlot.TERRITORIES -> "Territories"
                        NavSlot.PEOPLE -> peopleSlotLabel(slotTabs)
                        // More has rows that are not screens of their own too: a list would leave them out.
                        NavSlot.MORE -> "More"
                    },
                    visibleLabel = navigationSlotVisibleLabel(slot),
                    labelStyle = labelStyle,
                    labelDensity = labelDensity,
                    icon = {
                        if (slot == NavSlot.MORE) {
                            Icon(imageVector = AppIcons.MoreHoriz, contentDescription = null)
                        } else {
                            Icon(
                                painter = painterResource(navigationIconResource(slotTabs.first())),
                                contentDescription = null,
                            )
                        }
                    },
                )
            }
        }
    }
}

/**
 * The word a slot shows in the bottom bar: one, no wider than "Overview", so five fit.
 * TalkBack reads out the full name.
 */
internal fun navigationSlotVisibleLabel(slot: NavSlot): String = when (slot) {
    NavSlot.HOME -> "Overview"
    NavSlot.SCHEDULE -> "Schedule"
    NavSlot.SERVICE -> "Service"
    NavSlot.TERRITORIES -> "Maps"
    NavSlot.PEOPLE -> "People"
    NavSlot.MORE -> "More"
}

@Composable
private fun RowScope.NavigationItem(
    selected: Boolean,
    onClick: () -> Unit,
    accessibleLabel: String,
    visibleLabel: String,
    labelStyle: TextStyle,
    labelDensity: Density,
    icon: @Composable () -> Unit,
) {
    NavigationBarItem(
        selected = selected,
        onClick = onClick,
        modifier = Modifier.semantics { contentDescription = accessibleLabel },
        colors = NavigationBarItemDefaults.colors(
            selectedIconColor = MaterialTheme.colorScheme.onSecondaryContainer,
            selectedTextColor = MaterialTheme.colorScheme.onSurface,
            indicatorColor = MaterialTheme.colorScheme.secondaryContainer,
            unselectedIconColor = MaterialTheme.colorScheme.onSurfaceVariant,
            unselectedTextColor = MaterialTheme.colorScheme.onSurfaceVariant,
        ),
        icon = icon,
        label = {
            // The bar measured this style at this density (rememberNavigationLabelDensity).
            CompositionLocalProvider(LocalDensity provides labelDensity) {
                Text(
                    visibleLabel,
                    style = labelStyle,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                )
            }
        },
    )
}

/** What People holds on this phone, read out by TalkBack: "People: directory and emergency info". */
internal fun peopleSlotLabel(tabs: List<AppTab>): String {
    val names = tabs.map { peopleTabLabel(it).lowercase() }
    val joined = when (names.size) {
        0 -> ""
        1 -> names[0]
        else -> names.dropLast(1).joinToString(", ") + " and " + names.last()
    }
    return "People: $joined"
}

private fun peopleTabLabel(tab: AppTab): String = when (tab) {
    AppTab.FAMILIES -> "Families"
    AppTab.EMERGENCY -> "Emergency info"
    else -> "Directory"
}

internal const val CONNECTED_HEADER_BACK_TAG = "connected-header-back"

/**
 * Switches between the screens grouped under People. Chips, which go on to a next line when they
 * do not fit beside each other: three equal parts broke "Emergency" in the middle on a small phone.
 */
@Composable
internal fun PeopleSwitcher(
    tabs: List<AppTab>,
    selected: AppTab,
    onSelect: (AppTab) -> Unit,
) {
    FlowRow(
        modifier = Modifier
            .fillMaxWidth()
            .padding(horizontal = 16.dp)
            .selectableGroup(),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        tabs.forEach { tab ->
            FilterChip(
                selected = tab == selected,
                onClick = { onSelect(tab) },
                label = { Text(peopleTabLabel(tab)) },
                // Colour alone does not say which one is open.
                leadingIcon = if (tab == selected) {
                    { Icon(AppIcons.Check, contentDescription = null, modifier = Modifier.size(FilterChipDefaults.IconSize)) }
                } else {
                    null
                },
            )
        }
    }
}

@DrawableRes
internal fun navigationIconResource(tab: AppTab): Int = when (tab) {
    AppTab.SCHEDULE -> R.drawable.ic_nav_schedule
    AppTab.ASSIGNMENTS -> R.drawable.ic_nav_overview
    AppTab.TERRITORIES -> R.drawable.ic_nav_territories
    AppTab.FIELD_SERVICE -> R.drawable.ic_nav_field_service
    AppTab.ATTENDANCE -> R.drawable.ic_nav_attendance
    AppTab.DIRECTORY -> R.drawable.ic_nav_directory
    AppTab.FAMILIES -> R.drawable.ic_nav_families
    AppTab.EMERGENCY -> R.drawable.ic_nav_emergency
    AppTab.MESSAGES -> R.drawable.ic_nav_messages
    AppTab.PUBLIC_TALKS -> R.drawable.ic_nav_public_talks
    AppTab.HALL_DUTIES -> R.drawable.ic_nav_hall_duties
    AppTab.FIELD_SERVICE_MEETINGS -> R.drawable.ic_nav_field_service_meetings
    AppTab.SHEPHERDING -> R.drawable.ic_nav_shepherding
    AppTab.SPECIAL_EVENTS -> R.drawable.ic_nav_special_events
    AppTab.PUBLIC_WITNESSING -> R.drawable.ic_nav_public_witnessing
    AppTab.MAINTENANCE -> R.drawable.ic_nav_maintenance
    AppTab.REQUESTS -> R.drawable.ic_nav_requests
    AppTab.CONNECT -> R.drawable.ic_nav_connect_links
    AppTab.SETTINGS -> R.drawable.ic_nav_settings
}

internal const val SAVED_COPY_NOTICE_TAG = "saved-copy-notice"

/**
 * When the copy [tab] shows was saved on this phone, or null when it shows fresh data. An
 * administrator's Overview also shows the schedule's meetings, so there the older copy counts.
 */
internal fun savedCopyTime(state: AppUiState, tab: AppTab): String? = when (tab) {
    AppTab.ASSIGNMENTS ->
        listOfNotNull(state.savedOverviewAt, state.savedScheduleAt.takeIf { state.isAdministratorPhone() }).minOrNull()
    AppTab.SCHEDULE -> state.savedScheduleAt
    else -> null
}

internal fun savedCopyMessage(savedAt: String): String = scheduleRevisionTime(savedAt)

/**
 * What stands above the More list of a phone that is offline and shows its saved copy: the rows
 * only WordPress can tell it about are not there. Null when nothing is missing.
 */
internal fun moreSavedCopyMessage(state: AppUiState): String? =
    MORE_OFFLINE_MESSAGE.takeIf { state.offline && (state.savedOverviewAt != null || state.savedScheduleAt != null) }

internal const val MORE_OFFLINE_MESSAGE =
    "You are offline. What needs a connection is not shown. Reconnect and refresh to see everything."

/**
 * The error banner's message: any error, else the no-connection message, else
 * an open territory card's own no-connection message. A screen showing its
 * saved copy shows it too: the copy's note gives only when it was saved, so
 * this is what says the phone is offline.
 */
internal fun loadErrorBanner(state: AppUiState): String? =
    state.error ?: state.offlineMessage ?: state.territoryDetail?.offlineMessage
