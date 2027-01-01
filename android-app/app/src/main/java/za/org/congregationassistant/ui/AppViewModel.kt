package za.org.congregationassistant.ui

import android.app.Application
import android.os.Build
import android.os.SystemClock
import android.net.Uri
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.ImageBitmap
import androidx.core.app.NotificationManagerCompat
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.isActive
import kotlinx.coroutines.joinAll
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import za.org.congregationassistant.BuildConfig
import za.org.congregationassistant.data.WeekendMeeting
import za.org.congregationassistant.ui.components.StartupMeter
import za.org.congregationassistant.ui.components.startupMeterAtLoadStart
import za.org.congregationassistant.data.AdminPairingBlockReason
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.runBoundedOfflineBatch
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceSecurityPolicy
import za.org.congregationassistant.data.DeviceSecurityPolicyProvider
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.DecodedResponse
import za.org.congregationassistant.data.NoticeAttachment
import za.org.congregationassistant.data.NoticeDraft
import za.org.congregationassistant.data.NoticeFile
import za.org.congregationassistant.data.NoticeFileDownload
import za.org.congregationassistant.data.NoticeProposalAttempt
import za.org.congregationassistant.data.NoticeProposals
import za.org.congregationassistant.data.noticeFileShareName
import za.org.congregationassistant.data.showsOutdatedProposals
import za.org.congregationassistant.data.InboxFeed
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.DraftKind
import za.org.congregationassistant.data.EmergencyContacts
import za.org.congregationassistant.data.EmergencyDeletionRequestDetail
import za.org.congregationassistant.data.EmergencyDeletionRequestSummary
import za.org.congregationassistant.data.EmergencyFamily
import za.org.congregationassistant.data.EmergencyFamilyDetail
import za.org.congregationassistant.data.EmergencyFamilyWriteRequest
import za.org.congregationassistant.data.EmergencyInviteCreated
import za.org.congregationassistant.data.EmergencyOverview
import za.org.congregationassistant.data.EmergencyParticipantOption
import za.org.congregationassistant.data.EmergencyRecordVersion
import za.org.congregationassistant.data.EmergencyRevealedRecord
import za.org.congregationassistant.data.SelfEmergencyInfo
import za.org.congregationassistant.data.SelfEmergencyInfoOutdatedException
import za.org.congregationassistant.data.PrivacyNoticeAnswer
import za.org.congregationassistant.data.PublisherEmergencyPayload
import za.org.congregationassistant.data.AttendanceEntryDays
import za.org.congregationassistant.data.AttendanceMeetingInput
import za.org.congregationassistant.data.AttendanceMeeting
import za.org.congregationassistant.data.AttendanceMonth
import za.org.congregationassistant.data.AttendanceServiceYear
import za.org.congregationassistant.data.MemorialAttendance
import za.org.congregationassistant.data.MemorialCounts
import za.org.congregationassistant.data.MemorialOfYear
import za.org.congregationassistant.data.SpecialEventSave
import za.org.congregationassistant.data.SpecialEventsBundle
import za.org.congregationassistant.data.RecentAttendance
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.HallDutyFill
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeekChange
import za.org.congregationassistant.data.HeldNoticeProposals
import za.org.congregationassistant.data.NewParticipantInput
import za.org.congregationassistant.data.ParticipantInput
import za.org.congregationassistant.data.MaintenanceAssignment
import za.org.congregationassistant.data.PublicWitnessingBundle
import za.org.congregationassistant.data.PublicWitnessingShift
import za.org.congregationassistant.data.WitnessingShiftKey
import za.org.congregationassistant.data.PersonalTerritoriesState
import za.org.congregationassistant.data.FieldServiceReportInput
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.GroupLeaderAccess
import za.org.congregationassistant.data.SHARED_REPORTS_AUTHORITY_SUFFIX
import za.org.congregationassistant.data.SharedPdfFile
import za.org.congregationassistant.data.SharedReportFiles
import za.org.congregationassistant.ui.screens.CONDUCTOR_NEEDED_TEXT
import za.org.congregationassistant.ui.screens.EditableMeeting
import za.org.congregationassistant.ui.screens.EditableReport
import za.org.congregationassistant.ui.screens.NoticePreviewSource
import za.org.congregationassistant.ui.screens.WATCHTOWER_CONDUCTOR_LABEL
import za.org.congregationassistant.ui.screens.friendlyDate
import za.org.congregationassistant.ui.screens.fieldServicePeriodKnown
import za.org.congregationassistant.ui.screens.fieldServicePeriodLabel
import za.org.congregationassistant.ui.screens.memorialSavedText
import za.org.congregationassistant.ui.screens.sameAsLoaded
import za.org.congregationassistant.ui.screens.selfReportDraftKey
import za.org.congregationassistant.ui.screens.skippedNotice
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.PublicTalkStart
import za.org.congregationassistant.ui.screens.VisitPeopleStart
import za.org.congregationassistant.ui.screens.visitPeopleStart
import za.org.congregationassistant.ui.screens.watchtowerConductorAnchor
import za.org.congregationassistant.ui.screens.withTyped
import za.org.congregationassistant.data.TerritoryApprovalInput
import za.org.congregationassistant.data.TerritoryCompletionInput
import za.org.congregationassistant.data.TerritoryRequest
import za.org.congregationassistant.data.RequestableTerritoryCard
import za.org.congregationassistant.data.TerritoryRequestInput
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.ui.components.startupConnectionRevealMillis
import za.org.congregationassistant.data.OfflineSnapshotStore
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.AwayDates
import za.org.congregationassistant.data.AwayPeriodRequest
import za.org.congregationassistant.data.PairingPayloadParser
import za.org.congregationassistant.data.AppRole
import za.org.congregationassistant.data.AppConnectionStatus
import za.org.congregationassistant.data.AppConnections
import za.org.congregationassistant.data.ConnectClientType
import za.org.congregationassistant.data.ConnectKind
import za.org.congregationassistant.data.ConnectLinkNotShownException
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode
import za.org.congregationassistant.data.PublisherRequests
import za.org.congregationassistant.data.AuxiliaryPioneerForm
import za.org.congregationassistant.data.PioneerHoursCarryForward
import za.org.congregationassistant.data.PioneerHoursChange
import za.org.congregationassistant.data.PioneerHoursInput
import za.org.congregationassistant.data.PioneerHoursYear
import za.org.congregationassistant.ui.screens.PioneerLogPrefill
import za.org.congregationassistant.ui.screens.pioneerLogPrefill
import za.org.congregationassistant.ui.screens.pioneerServiceYearForMonth
import za.org.congregationassistant.data.PairingDetails
import za.org.congregationassistant.data.AutoFillPreview
import za.org.congregationassistant.data.AwayTalk
import za.org.congregationassistant.data.OwnPublicTalkOutlines
import za.org.congregationassistant.data.ProgrammeSpeaker
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkCreateRequest
import za.org.congregationassistant.data.PublicTalkProgramme
import za.org.congregationassistant.data.TalkImportResult
import za.org.congregationassistant.data.PublicTalkDeleteRequest
import za.org.congregationassistant.data.PublicTalkPeople
import za.org.congregationassistant.data.PublicTalkDetailsRequest
import za.org.congregationassistant.data.PublicTalkSwapRequest
import za.org.congregationassistant.data.SavedParticipant
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleHistoryKind
import za.org.congregationassistant.data.ScheduleUndoReceipt
import za.org.congregationassistant.data.SelfReportInput
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.ServiceSwapRequest
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.SupportSwapRequest
import za.org.congregationassistant.data.SwapRequest
import za.org.congregationassistant.data.OfflineMapStorageException
import za.org.congregationassistant.data.OfflineTerritoryCard
import za.org.congregationassistant.data.OfflineTerritoryMapStore
import za.org.congregationassistant.data.TerritoryCardDetail
import za.org.congregationassistant.data.TerritoryCardSummary
import za.org.congregationassistant.data.TerritoryPortfolio
import za.org.congregationassistant.data.TerritoryIssueInput
import za.org.congregationassistant.data.TerritoryReturnInput
import za.org.congregationassistant.data.TerritoryServantApprovalInput
import za.org.congregationassistant.data.TerritoryServantState
import za.org.congregationassistant.data.adminPairingBlockReason
import za.org.congregationassistant.data.adminSessionRequiresSecureDevice
import za.org.congregationassistant.data.classroomLabel
import za.org.congregationassistant.notifications.CongregationMessageInbox
import za.org.congregationassistant.notifications.CongregationMessagePublisher
import za.org.congregationassistant.notifications.CongregationMessageStore
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.InboxFeedOrder
import za.org.congregationassistant.notifications.InboxNotificationCoordinator
import za.org.congregationassistant.notifications.InboxNotificationPublisher
import za.org.congregationassistant.notifications.InboxNotificationStore
import za.org.congregationassistant.notifications.InboxNotificationWorkScheduler
import za.org.congregationassistant.notifications.DEFAULT_REMINDER_HOUR
import za.org.congregationassistant.notifications.DEFAULT_REMINDER_MINUTE
import za.org.congregationassistant.notifications.ConnectionNotificationAsk
import za.org.congregationassistant.notifications.LoadedOwnAssignments
import za.org.congregationassistant.notifications.NotificationAccess
import za.org.congregationassistant.notifications.NotificationPermissionState
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationPublisher
import za.org.congregationassistant.notifications.connectionNotificationAsk
import za.org.congregationassistant.notifications.connectionReminderDefaults
import za.org.congregationassistant.notifications.inboxCheckWanted
import za.org.congregationassistant.notifications.notificationAccess
import za.org.congregationassistant.notifications.notificationRequestOutcome
import za.org.congregationassistant.notifications.NotificationRequestOutcome
import za.org.congregationassistant.notifications.NotificationSettingsUpdateResult
import za.org.congregationassistant.notifications.ParticipantNotificationContract
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.notifications.push.GooglePush
import za.org.congregationassistant.notifications.push.PushStore
import za.org.congregationassistant.notifications.push.PushSync
import za.org.congregationassistant.notifications.ScheduleItemLink
import za.org.congregationassistant.notifications.withReminderChoices
import za.org.congregationassistant.ui.screens.MeetingSlotPrimaryAction
import za.org.congregationassistant.ui.screens.friendlyDate
import za.org.congregationassistant.ui.screens.scheduleWeekStart
import za.org.congregationassistant.ui.screens.selfReportMonthLabel
import za.org.congregationassistant.ui.screens.supportRoleMeetings
import za.org.congregationassistant.ui.screens.supportRowAction
import za.org.congregationassistant.ui.screens.supportTeamSlots
import za.org.congregationassistant.ui.screens.OVERSEER_NO_DATES_MESSAGE
import za.org.congregationassistant.ui.screens.overseerDates
import za.org.congregationassistant.ui.screens.overseerDialogFor
import za.org.congregationassistant.ui.screens.overseerNoticeProblem
import za.org.congregationassistant.ui.screens.overseerSave
import za.org.congregationassistant.ui.screens.overseerSavedNotice
import za.org.congregationassistant.ui.screens.repeatingMeetingAddedNotice
import za.org.congregationassistant.ui.screens.repeatingMeetingRetiredNotice
import za.org.congregationassistant.ui.screens.repeatingMeetingSavedNotice
import za.org.congregationassistant.ui.screens.markDoneSave
import za.org.congregationassistant.ui.screens.markGroupVisitDoneSave
import za.org.congregationassistant.ui.screens.noticePinnedText
import za.org.congregationassistant.ui.screens.parseScheduleDateOrNull
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.GroupVisitGenerateRequest
import za.org.congregationassistant.data.GroupVisitSave
import za.org.congregationassistant.data.GroupVisitsBundle
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCallSave
import za.org.congregationassistant.data.ShepherdingOverview
import za.org.congregationassistant.data.ShepherdingSkip
import java.io.IOException
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.time.YearMonth
import java.time.LocalDateTime
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.util.concurrent.TimeUnit

enum class AppTab {
    SCHEDULE,
    ASSIGNMENTS,
    TERRITORIES,
    FIELD_SERVICE,
    ATTENDANCE,
    DIRECTORY,
    FAMILIES,
    EMERGENCY,
    MESSAGES,
    PUBLIC_TALKS,
    HALL_DUTIES,
    /** More > Requests: publishers' "can't do this part" notices, on phones that receive them. */
    REQUESTS,
    /** More > Connect: connect links (Coordinator and Secretary) and every app connection. */
    CONNECT,
    /** More > Field service meetings: the repeating and one-off meetings of the groups this account manages. */
    FIELD_SERVICE_MEETINGS,
    /** More > Shepherding: the elders' shepherding calls, for an account that manages them. */
    SHEPHERDING,
    /** More > Special events: Coordinator management of assemblies, conventions, memorial, and special visits. */
    SPECIAL_EVENTS,
    /** More > Public witnessing: the shifts a publisher approved for them books for themselves. */
    PUBLIC_WITNESSING,
    /** More > Maintenance: the Kingdom Hall's maintenance task cards. */
    MAINTENANCE,
    SETTINGS,
}

enum class SwapKind { MEETING, SERVICE, PUBLIC_TALK, SUPPORT, CONDUCTOR }

private const val CONDUCTOR_NOT_ALLOWED_MESSAGE = "This phone is no longer allowed to change the Watchtower conductor."

internal const val MOBILE_ADMIN_UPDATE_MESSAGE =
    "Update the WordPress plugin to enable schedule changes from this app. Schedule viewing will continue to work."

internal const val MOBILE_SERVICE_STATE_MESSAGE =
    "Refresh the schedule before making this service change. If this continues, update the WordPress plugin."

internal const val ADMIN_DEVICE_SECURITY_MESSAGE =
    "Administrator access requires a PIN, pattern, or password on this phone. " +
        "Turn on Screen lock in Android Settings before using admin mode."

internal const val ADMIN_ANDROID_VERSION_MESSAGE =
    "Administrator access requires Android 10 or newer with Screen lock turned on. " +
        "Participant access still works on this phone."

internal const val ADMIN_CREDENTIAL_REPAIR_MESSAGE =
    "This administrator connection uses an outdated key policy. Disconnect this phone in " +
        "the app and WordPress, then pair it again."

internal const val ADMIN_DEVICE_LOCKED_MESSAGE =
    "Unlock this phone, then try the WordPress-account action again."

// Android 10-14 admin keys lapse an hour after the last unlock even while the
// screen stays on, so "unlock" alone would not tell the user how to recover.
internal const val LEGACY_ADMIN_KEY_LAPSED_MESSAGE =
    "Lock and unlock this phone, then try again."

internal fun adminDeviceLockedMessage(sdkInt: Int = Build.VERSION.SDK_INT): String =
    if (sdkInt < Build.VERSION_CODES.VANILLA_ICE_CREAM) {
        LEGACY_ADMIN_KEY_LAPSED_MESSAGE
    } else {
        ADMIN_DEVICE_LOCKED_MESSAGE
    }

internal const val ADMIN_DATA_REFRESH_MESSAGE =
    "Schedule changes are paused until the latest schedule and permissions load successfully. " +
        "Check the connection, then refresh before making another change."

internal const val MOBILE_PAIRING_REQUIRED_MESSAGE =
    "This phone needs to be paired again."

internal const val EXACT_LEAD_REMINDER_UPDATE_MESSAGE =
    "Update the WordPress plugin before turning on 7-day or 1-day reminders. " +
        "Weekly and on-the-day reminders still work."

internal const val EXACT_LEAD_REMINDER_CHECK_MESSAGE =
    "Refresh the assignment overview before turning on 7-day or 1-day reminders."

internal fun canUseMobileAdminChanges(schedule: Schedule?): Boolean =
    schedule != null && schedule.contractVersion >= 2

internal const val OFFLINE_MAPS_RATE_LIMIT_MESSAGE =
    "Saving paused to stay within the server's limit. Tap Save again in about 15 minutes."

internal const val OFFLINE_MAPS_STORAGE_MESSAGE =
    "The maps couldn't be saved on this phone. Check its free storage, then try again."

/**
 * Cards to save next, up to [limit]: never-saved cards first, then saved ones
 * oldest first, so repeated Updates refresh every saved card in turn.
 * [savedAt] maps each saved card to its WordPress-style UTC save time.
 */
internal fun offlineSaveBatch(
    cards: List<TerritoryCardSummary>,
    savedAt: Map<String, String>,
    limit: Int = OfflineTerritoryMapStore.CARDS_PER_SAVE,
): List<TerritoryCardSummary> {
    val withMaps = cards.filter { it.hasPreview }
    val (saved, unsaved) = withMaps.partition { it.territoryId in savedAt }
    // "yyyy-MM-dd HH:mm:ss" sorts by time as plain text; the sort is stable.
    return (unsaved + saved.sortedBy { savedAt.getValue(it.territoryId) }).take(limit)
}

internal fun offlineSaveSummary(saved: Int, missing: Int): String? =
    if (missing > 0) {
        "Saved $saved of ${saved + missing} maps. Tap Save again in about 15 minutes for the rest."
    } else {
        null
    }

/**
 * Reconciles saved offline territory maps against the current card list on [ioDispatcher],
 * returning null when the store remains empty or the loaded cards otherwise.
 */
internal suspend fun syncOfflineTerritoryMaps(
    store: OfflineTerritoryMapStore,
    deviceId: String,
    territoriesPermitted: Boolean,
    territoryIds: Set<String>?,
    saving: Boolean,
    ioDispatcher: CoroutineDispatcher = Dispatchers.IO,
): List<OfflineTerritoryCard>? = withContext(ioDispatcher) {
    if (store.isEmpty()) {
        // Nothing is listed yet, but a batch may be saving its first cards:
        // it is held to this list (or stopped) like one that has saved some.
        try {
            when {
                !territoriesPermitted -> if (saving) store.clear()
                territoryIds != null -> store.retainOnly(deviceId, territoryIds)
            }
        } catch (_: Throwable) {
            // Storage trouble must not fail the load; pruning retries on the next one.
        }
        // No list, yet a first save that was stopped half-way may have left its map file.
        try {
            store.eraseIfUnlisted()
        } catch (_: Throwable) {
            // Best-effort cleanup of an incomplete offline save.
        }
        if (store.isEmpty()) return@withContext null
    }
    // Storage trouble must not fail the load; pruning retries on the next one.
    try {
        when {
            !territoriesPermitted -> store.clear()
            territoryIds != null -> store.retainOnly(deviceId, territoryIds)
        }
    } catch (_: Throwable) {
        // Storage trouble must not fail the load; pruning retries on the next one.
    }
    store.cards(deviceId)
}

private fun wordPressUtcNow(): String =
    LocalDateTime.now(ZoneOffset.UTC).format(DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss"))

internal const val RESUME_REFRESH_INTERVAL_MILLIS = 3 * 60 * 1000L

/** Reload on return to the app only when nothing is shown or the last load is a few minutes old. */
internal fun shouldRefreshOnResume(
    lastLoadStartedAt: Long?,
    now: Long,
    hasData: Boolean,
    interval: Long = RESUME_REFRESH_INTERVAL_MILLIS,
): Boolean =
    !hasData ||
        lastLoadStartedAt == null ||
        now < lastLoadStartedAt ||
        now - lastLoadStartedAt >= interval

/**
 * Whether a message notification tapped at [askedAt] still needs a read of the messages: one that
 * began after the tap brings what it told of, and one from before it may have missed that.
 */
internal fun messagesReadNeeded(askedAt: Long, lastReadStartedAt: Long?): Boolean =
    lastReadStartedAt == null || lastReadStartedAt < askedAt

internal fun Throwable.isRateLimited(): Boolean =
    this is ApiException && (status == 429 || code == "clm_rate_limited" || code == "rate_limited")

internal fun canBeginPairing(state: AppUiState): Boolean =
    !state.connectionReading && !state.pairing && state.session == null && !state.connectionTemporarilyLocked

internal const val ASSIGNMENTS_SELF_SCOPE = "assignments:self"
internal const val SCHEDULE_READ_SCOPE = "schedule:read"
/** Why a file of the notice [noticeId] did not open; said in that notice's window only. */
data class NoticeFileError(val noticeId: String, val message: String)

internal const val SCHEDULE_SWAP_SCOPE = "schedule:swap"
private const val SESSION_SELF_SCOPE = "session:self"
internal const val TERRITORY_CARDS_READ_SCOPE = "territories:cards:read"
internal const val TERRITORY_REQUEST_SCOPE = "territories:request"
internal const val TERRITORY_COMPLETE_SCOPE = "territories:complete"
internal const val TERRITORY_MANAGE_SCOPE = "territories:manage"
internal const val FIELD_SERVICE_READ_SCOPE = "field-service:read"
internal const val FIELD_SERVICE_WRITE_SCOPE = "field-service:write"
internal const val ATTENDANCE_READ_SCOPE = "attendance:read"
internal const val ATTENDANCE_WRITE_SCOPE = "attendance:write"
internal const val PARTICIPANTS_READ_SCOPE = "participants:read"
internal const val PARTICIPANTS_WRITE_SCOPE = "participants:write"
internal const val EMERGENCY_READ_SCOPE = "emergency:read"
internal const val PUBLIC_TALKS_SWAP_SCOPE = "public-talks:swap"

internal fun canViewOwnAssignments(scopes: Collection<String>): Boolean =
    ASSIGNMENTS_SELF_SCOPE in scopes

internal fun canViewSchedule(scopes: Collection<String>): Boolean =
    SCHEDULE_READ_SCOPE in scopes

/** As WordPress has it for GET /messages: every phone may read the notices for its person. */
internal fun mayReadNotices(scopes: Collection<String>): Boolean =
    SCHEDULE_READ_SCOPE in scopes || SESSION_SELF_SCOPE in scopes

internal fun canViewTerritoryCards(scopes: Collection<String>): Boolean =
    TERRITORY_CARDS_READ_SCOPE in scopes

internal fun canRequestTerritories(scopes: Collection<String>): Boolean =
    TERRITORY_REQUEST_SCOPE in scopes

internal fun canCompleteTerritories(scopes: Collection<String>): Boolean =
    TERRITORY_COMPLETE_SCOPE in scopes

internal fun canManageTerritories(scopes: Collection<String>): Boolean =
    TERRITORY_MANAGE_SCOPE in scopes

internal fun canViewFieldService(scopes: Collection<String>): Boolean =
    FIELD_SERVICE_READ_SCOPE in scopes

internal fun canWriteFieldService(scopes: Collection<String>): Boolean =
    FIELD_SERVICE_WRITE_SCOPE in scopes

internal fun canViewAttendance(scopes: Collection<String>): Boolean =
    ATTENDANCE_READ_SCOPE in scopes

internal fun canViewDirectory(scopes: Collection<String>): Boolean =
    PARTICIPANTS_READ_SCOPE in scopes

internal fun canViewEmergency(scopes: Collection<String>): Boolean =
    EMERGENCY_READ_SCOPE in scopes

/**
 * A phone linked to a publisher opens its own family's emergency info from More, or from the
 * Overview while the congregation asks for it (GET /self-emergency-info). It is not a tab, so a
 * publisher's bottom bar is unchanged.
 */
internal fun canViewOwnHouseholdEmergency(scopes: Collection<String>): Boolean =
    ASSIGNMENTS_SELF_SCOPE in scopes

/** A phone linked to a publisher sends that person's monthly report, and their family's. */
internal fun canSendOwnReports(scopes: Collection<String>): Boolean =
    ASSIGNMENTS_SELF_SCOPE in scopes

internal fun canWriteDirectory(scopes: Collection<String>): Boolean =
    PARTICIPANTS_WRITE_SCOPE in scopes

/** [administrator] is a phone paired as an administrator's: it has an Overview without being linked to a publisher. */
internal fun defaultTab(scopes: Collection<String>, administrator: Boolean = false): AppTab = when {
    // A Group Overseer's territory-only credential must never land on a
    // schedule surface it is not allowed to load.
    canViewTerritoryCards(scopes) && !canViewSchedule(scopes) -> AppTab.TERRITORIES
    canViewOwnAssignments(scopes) || (administrator && canViewSchedule(scopes)) -> AppTab.ASSIGNMENTS
    canViewSchedule(scopes) -> AppTab.SCHEDULE
    canViewFieldService(scopes) -> AppTab.FIELD_SERVICE
    canViewTerritoryCards(scopes) -> AppTab.TERRITORIES
    canViewDirectory(scopes) -> AppTab.DIRECTORY
    canViewEmergency(scopes) -> AppTab.EMERGENCY
    else -> AppTab.SETTINGS
}

/**
 * [canSendMessages] comes from WordPress with the messages, not from a scope:
 * older apps reject refreshed credentials that carry a scope they don't know.
 */
internal fun availableTabs(
    scopes: Collection<String>,
    canSendMessages: Boolean = false,
    /**
     * Administrator phones that see the schedule have an Overview of what needs them, linked to a
     * publisher or not, and also list the congregation's upcoming public talks.
     */
    administrator: Boolean = false,
    /** From WordPress with the plan: the Coordinator's phone or a cleaning coordinator's. */
    canPlanHallDuties: Boolean = false,
    /** The Coordinator's or Secretary's phone, which can send connect links. */
    canManageConnectLinks: Boolean = false,
    /**
     * From WordPress with GET /territory-servant, not from a scope: a publisher ticked as
     * territory servant gets Territories on a phone paired as a plain participant.
     */
    isTerritoryServant: Boolean = false,
    /**
     * From WordPress with the schedule, not from a scope: an administrator phone whose
     * account schedules some kind of part receives publishers' notices, and Requests.
     */
    canSeeRequests: Boolean = false,
    /**
     * An administrator phone lists the app connections its account may manage, as
     * WordPress's Mobile App page does; WordPress checks the account on every request.
     */
    canManageConnections: Boolean = false,
    /**
     * From WordPress with the schedule, not from a scope: an administrator phone with
     * field-service:write whose account arranges meetings for field service for a group.
     */
    canManageFieldServiceMeetings: Boolean = false,
    /** From WordPress with the schedule: an administrator phone whose account manages shepherding calls. */
    canManageShepherding: Boolean = false,
    /** From WordPress with the schedule: an administrator phone whose account schedules Service Overseer group visits. */
    canManageGroupVisits: Boolean = false,
    /**
     * From WordPress with /me: active elders and Congregation Records admins may view attendance,
     * and hall attendants and sound operators enter its latest counts.
     */
    canViewAttendance: Boolean = false,
    /** From WordPress with the schedule: Coordinator account may manage special events & weeks. */
    canManageSpecialEvents: Boolean = false,
    /** From WordPress /my-territories: active publisher has personal territories tab. */
    hasPersonalTerritories: Boolean = false,
    /** This phone may read the notices for its person, so it has the Notice board, if only to read. */
    canReadNotices: Boolean = false,
    /** From WordPress (GET /me): this phone's publisher is approved for public witnessing. */
    canUsePublicWitnessing: Boolean = false,
    /** From WordPress with the emergency families: this account may add, edit and delete them, not only see them. */
    canManageFamilies: Boolean = false,
    /** From WordPress (GET /me): this device has maintenance task cards or manages maintenance. */
    canUseMaintenance: Boolean = false,
): List<AppTab> = buildList {
    // The Overview is the home screen, so it leads, as it does in the bottom bar (NavSlot.HOME).
    if (canViewOwnAssignments(scopes) || (administrator && canViewSchedule(scopes))) add(AppTab.ASSIGNMENTS)
    if (canViewSchedule(scopes)) add(AppTab.SCHEDULE)
    if (canViewTerritoryCards(scopes) || isTerritoryServant || hasPersonalTerritories) add(AppTab.TERRITORIES)
    if (canViewFieldService(scopes) || canSendOwnReports(scopes)) add(AppTab.FIELD_SERVICE)
    if (canUsePublicWitnessing) add(AppTab.PUBLIC_WITNESSING)
    if (canUseMaintenance) add(AppTab.MAINTENANCE)
    if (canViewAttendance(scopes) || canViewAttendance) add(AppTab.ATTENDANCE)
    if (canViewDirectory(scopes)) add(AppTab.DIRECTORY)
    if (canViewEmergency(scopes) && canManageFamilies) add(AppTab.FAMILIES)
    if (canViewEmergency(scopes)) add(AppTab.EMERGENCY)
    if (canSendMessages || canReadNotices) add(AppTab.MESSAGES)
    if (administrator && canViewSchedule(scopes)) add(AppTab.PUBLIC_TALKS)
    if (canPlanHallDuties) add(AppTab.HALL_DUTIES)
    if (canManageFieldServiceMeetings) add(AppTab.FIELD_SERVICE_MEETINGS)
    if (canManageShepherding || canManageGroupVisits) add(AppTab.SHEPHERDING)
    if (canManageSpecialEvents) add(AppTab.SPECIAL_EVENTS)
    if (canSeeRequests) add(AppTab.REQUESTS)
    if (canManageConnectLinks || canManageConnections) add(AppTab.CONNECT)
    add(AppTab.SETTINGS)
}

internal data class ConnectedLoadPlan(
    val schedule: Boolean,
    val ownAssignments: Boolean,
    val territoryCards: Boolean,
    val fieldService: Boolean,
    val territoryRequests: Boolean,
    val directory: Boolean,
    val emergency: Boolean,
)

internal fun connectedLoadPlan(scopes: Collection<String>): ConnectedLoadPlan =
    ConnectedLoadPlan(
        schedule = canViewSchedule(scopes),
        ownAssignments = canViewOwnAssignments(scopes),
        territoryCards = canViewTerritoryCards(scopes),
        fieldService = canViewFieldService(scopes),
        territoryRequests = canRequestTerritories(scopes),
        directory = canViewDirectory(scopes),
        emergency = canViewEmergency(scopes),
    )

/**
 * What to reload after a schedule edit: only the schedule and the phone's own
 * assignments can have changed (the profile is always reloaded, so edits stay
 * enabled only on fresh permissions). [withFieldService] keeps the group reports, whose
 * flag says whether a phone without a schedule still arranges meetings for field service.
 */
internal fun ConnectedLoadPlan.afterScheduleEdit(withFieldService: Boolean = false): ConnectedLoadPlan =
    copy(
        territoryCards = false,
        fieldService = fieldService && withFieldService,
        territoryRequests = false,
        directory = false,
        emergency = false,
    )

/** A successful portfolio refresh must close a card that is no longer visible. */
internal fun territoryDetailStillAllocated(
    portfolio: TerritoryPortfolio?,
    detail: TerritoryDetailUiState?,
): Boolean = detail == null || portfolio?.cards?.any { card ->
    card.territoryId == detail.territoryId
} == true

internal data class AdminLoadReconciliation<Profile, Schedule, Assignments>(
    val profile: Profile?,
    val schedule: Schedule?,
    val assignments: Assignments?,
    val failure: Throwable?,
    val adminDataFresh: Boolean,
)

internal fun <Profile, Schedule, Assignments> reconcileAdminLoad(
    profileResult: Result<Profile>,
    scheduleResult: Result<Schedule>,
    assignmentsResult: Result<Assignments>?,
    previousProfile: Profile?,
    previousSchedule: Schedule?,
    previousAssignments: Assignments?,
): AdminLoadReconciliation<Profile, Schedule, Assignments> =
    AdminLoadReconciliation(
        profile = profileResult.getOrNull() ?: previousProfile,
        schedule = scheduleResult.getOrNull() ?: previousSchedule,
        assignments = when {
            assignmentsResult == null -> null
            assignmentsResult.isSuccess -> assignmentsResult.getOrNull()
            else -> previousAssignments
        },
        failure = listOf(
            assignmentsResult?.exceptionOrNull(),
            scheduleResult.exceptionOrNull(),
            profileResult.exceptionOrNull(),
        ).firstOrNull { it != null },
        adminDataFresh = profileResult.isSuccess && scheduleResult.isSuccess,
    )

/** The raw `/assignments` response a load fetched, for the reminder check it starts. */
internal fun loadedOwnAssignments(
    assignments: OwnAssignments?,
    from: String,
    to: String,
): LoadedOwnAssignments? {
    assignments ?: return null
    return runCatching {
        LoadedOwnAssignments(assignments, LocalDate.parse(from), LocalDate.parse(to))
    }.getOrNull()
}

internal fun mobileScheduleDateRange(deviceToday: LocalDate): Pair<String, String> {
    val guardedStart = deviceToday.minusDays(1)
    val from = guardedStart.minusDays(
        (guardedStart.dayOfWeek.value - DayOfWeek.MONDAY.value).toLong(),
    )
    val guardedEnd = deviceToday.plusDays(91)
    val to = guardedEnd.plusDays(
        (DayOfWeek.SUNDAY.value - guardedEnd.dayOfWeek.value).toLong(),
    )
    return from.toString() to to.toString()
}

data class SwapTarget(
    val kind: SwapKind,
    val key: String,
    /** What the Overview's row calls the part: "Following Up, Student", "Watchtower reader", "Hall attendant". */
    val title: String,
    val role: String,
    val currentParticipantId: String?,
    /** Null while nobody has it. */
    val currentDisplayName: String?,
    val allowClear: Boolean,
    val allowChange: Boolean,
    val part: MeetingPart? = null,
    val meetingSlot: AssignmentSlot? = null,
    val serviceAssignment: ServiceAssignment? = null,
    val publicTalk: PublicTalk? = null,
    val supportWeekId: String? = null,
    /** The midweek meeting's day in the week of a support role, which is cleared for the whole week. */
    val supportWeekDate: String? = null,
    /**
     * "Also changes the Sunday meeting" or [FILLS_BOTH_MEETINGS]: what the choice does beside the meeting
     * it was opened for, which the chooser says; null when it does nothing else. For the Watchtower
     * conductor, the one weekend it is for.
     */
    val alsoChanges: String? = null,
    /** The weekend whose Watchtower conductor is chosen, as WordPress last sent it. */
    val weekend: WeekendMeeting? = null,
    /** Why somebody has to be chosen, for a manager of public talks; null when nothing is wrong. */
    val currentReason: String? = null,
)

/** A support duty that is open at both meetings of the week: one choice is for both. */
internal const val FILLS_BOTH_MEETINGS = "Fills both meetings"

/** The swap a meeting part's row opens, named as the Overview names it, an auxiliary classroom included. */
internal fun meetingSwapTarget(part: MeetingPart, slot: AssignmentSlot): SwapTarget {
    val assignment = slot.assignment
    return SwapTarget(
        kind = SwapKind.MEETING,
        key = "meeting:${part.id}:${slot.classroom}:${slot.role}:${assignment?.id ?: "empty"}",
        title = openSlotLabel(part, slot),
        role = slot.role,
        currentParticipantId = assignment?.participantId,
        currentDisplayName = assignment?.displayName?.ifBlank { null },
        allowClear = slot.canClear && assignment != null,
        allowChange = slot.canChange,
        part = part,
        meetingSlot = slot,
    )
}

/** What the screen says once a change is saved. An auxiliary classroom is named: the main hall has the same role. */
internal fun swapSavedNotice(target: SwapTarget, cleared: Boolean): String {
    val room = target.meetingSlot?.classroom?.takeIf { it != "main" }?.let { " in ${classroomLabel(it)}" }.orEmpty()
    return "The assignment$room was ${if (cleared) "cleared" else "changed"}."
}

/**
 * The swap a support row opens, by the support roster's own rules
 * ([MeetingWeek.effectiveSupportPolicy]) and the same [supportRowAction] its button shows: a
 * week's support can be open while its schedule month is archived, and a role in a cancelled
 * week, or one disabled in WordPress's settings, can still be cleared. Null when this phone may
 * neither change nor clear the role. [alsoChanges] is what the Overview says of a duty for both
 * meetings that is open at one of them, or at both.
 */
internal fun supportSwapTarget(week: MeetingWeek, assignment: SupportAssignment, alsoChanges: String? = null): SwapTarget? {
    val policy = week.effectiveSupportPolicy
    val action = supportRowAction(week, assignment, policy)
    if (action == MeetingSlotPrimaryAction.NONE) return null
    val held = assignment.participantId.isNotEmpty()
    return SwapTarget(
        kind = SwapKind.SUPPORT,
        key = "support:${week.id}:${assignment.role}:${assignment.participantId.ifEmpty { "empty" }}",
        title = assignment.roleLabel,
        role = assignment.role,
        currentParticipantId = assignment.participantId.ifEmpty { null },
        currentDisplayName = assignment.displayName.takeIf { held && it.isNotBlank() },
        allowClear = policy.canClear && held,
        allowChange = action == MeetingSlotPrimaryAction.ASSIGN || action == MeetingSlotPrimaryAction.CHANGE,
        supportWeekId = week.id,
        supportWeekDate = week.meetingDate,
        alsoChanges = alsoChanges,
    )
}

/** The swap a service assignment's card opens: the same duty comes on many days, so its day is in the name. */
internal fun serviceSwapTarget(assignment: ServiceAssignment): SwapTarget {
    val isGroup = assignment.kind == "cart_group"
    return SwapTarget(
        kind = SwapKind.SERVICE,
        key = "service:${assignment.id}:${assignment.version}",
        title = "${assignment.kindLabel}, ${friendlyDate(assignment.date)}",
        role = assignment.kind,
        currentParticipantId = if (isGroup) assignment.groupId.toString() else assignment.participantId,
        currentDisplayName = (if (isGroup) assignment.groupLabel else assignment.participantName)?.ifBlank { null },
        allowClear = assignment.canClear,
        allowChange = assignment.canEdit,
        serviceAssignment = assignment,
    )
}

/** The swap of one role in a public talk. A speaker can have a name here and be no publisher of this congregation. */
internal fun publicTalkSwapTarget(talk: PublicTalk, role: String): SwapTarget {
    val (title, participantId, name) = when (role) {
        "speaker" -> Triple("Speaker", talk.speakerParticipantId, talk.speakerName)
        "chairman" -> Triple("Chairman", talk.chairmanParticipantId, talk.chairmanName)
        else -> Triple("Watchtower reader", talk.watchtowerReaderParticipantId, talk.watchtowerReaderName)
    }
    return SwapTarget(
        kind = SwapKind.PUBLIC_TALK,
        key = "talk:${talk.id}:$role:${talk.rowVersion}",
        title = title,
        role = role,
        currentParticipantId = participantId,
        currentDisplayName = name?.ifBlank { null },
        allowClear = role != "speaker" && participantId != null,
        allowChange = true,
        publicTalk = talk,
    )
}

/** The swap of the Watchtower conductor of one weekend; the key stays while the names load. */
internal fun conductorSwapTarget(weekend: WeekendMeeting): SwapTarget {
    val conductor = weekend.conductor
    return SwapTarget(
        kind = SwapKind.CONDUCTOR,
        key = watchtowerConductorAnchor(weekend.date),
        title = WATCHTOWER_CONDUCTOR_LABEL,
        role = "watchtower_conductor",
        currentParticipantId = conductor?.participantId,
        currentDisplayName = conductor?.name,
        // The regular conductor is chosen again instead: the study is never left to nobody.
        allowClear = false,
        allowChange = true,
        alsoChanges = "Only for ${friendlyDate(weekend.date)}",
        weekend = weekend,
        currentReason = conductor?.takeIf { it.needed }?.let { listOfNotNull("$CONDUCTOR_NEEDED_TEXT.", it.reason).joinToString(" ") },
    )
}

/**
 * [target], a support role's swap, once more as this schedule now shows the role, for "Try again":
 * an empty role's placeholder included, so a holder cleared on another phone meanwhile is offered
 * to be filled again. It goes on saying what else the change does. Null when the role has gone, or
 * this phone may no longer change it.
 */
internal fun Schedule.supportSwapTargetAgain(target: SwapTarget): SwapTarget? {
    val week = weeks.firstOrNull { it.id == target.supportWeekId } ?: return null
    val assignment = supportTeamSlots(week, supportRoles, includeEmpty = true).firstOrNull { it.role == target.role } ?: return null
    return supportSwapTarget(week, assignment, target.alsoChanges)
}

data class SwapUiState(
    val target: SwapTarget,
    val candidates: List<Candidate> = emptyList(),
    val loading: Boolean = true,
    val saving: Boolean = false,
    val error: String? = null,
)

data class AppSession(
    val deviceId: String,
    val mode: DeviceMode,
    val scopes: List<String>,
)

enum class ReminderPermissionUiState {
    GRANTED,
    NEEDS_ANDROID_PERMISSION,
    BLOCKED_IN_ANDROID_SETTINGS,
}

data class MessageNotificationUiState(
    val enabled: Boolean = true,
    val permission: ReminderPermissionUiState = ReminderPermissionUiState.GRANTED,
    /** "Not now" was tapped on the Overview's prompt. */
    val promptDismissed: Boolean = false,
)

data class InboxNotificationUiState(
    val enabled: Boolean = true,
    val permission: ReminderPermissionUiState = ReminderPermissionUiState.GRANTED,
)

data class InstantAlertUiState(
    val enabled: Boolean = true,
    /** The phone has Google Play services, which instant alerts come through. */
    val available: Boolean = true,
)

/** Whether Android lets this app show notifications, for Settings and the prompts. */
data class NotificationAccessUiState(
    val status: NotificationAccess = NotificationAccess.ALLOWED,
    /** Allowed, but the person turned assignment reminders off in Android's settings. */
    val remindersChannelOff: Boolean = false,
    /** Allowed, but the person turned congregation messages off in Android's settings. */
    val messagesChannelOff: Boolean = false,
    /** Allowed, but the person turned inbox updates off in Android's settings. */
    val inboxChannelOff: Boolean = false,
    /** The one-time ask after connecting is behind this install: it happened, or a dialog asked for first took its place. */
    val askedOnConnection: Boolean = false,
    /** Android's dialog was shown since the app opened, so the Overview doesn't ask again today. */
    val askedThisRun: Boolean = false,
    /**
     * Show the one-time card that Android's settings can turn notifications
     * on: the ask after connecting found them off with Android no longer asking.
     */
    val offerSettingsCard: Boolean = false,
)

/**
 * Whether the Overview should offer to turn on Android notifications for
 * messages: only while Android will still show its dialog, never before or in
 * the same run as the one-time ask after connecting, and never beside the
 * one-time card saying where to turn them on, so two prompts never meet.
 */
internal fun MessageNotificationUiState.offerPermissionPrompt(access: NotificationAccessUiState): Boolean =
    enabled &&
        !promptDismissed &&
        permission == ReminderPermissionUiState.NEEDS_ANDROID_PERMISSION &&
        access.status == NotificationAccess.ASK &&
        access.askedOnConnection &&
        !access.askedThisRun &&
        !access.offerSettingsCard

data class ParticipantReminderUiState(
    val available: Boolean = false,
    val exactLeadTimesSupported: Boolean? = null,
    val sevenDaysBeforeEnabled: Boolean = false,
    val oneDayBeforeEnabled: Boolean = false,
    val dailyEnabled: Boolean = false,
    val weeklyEnabled: Boolean = false,
    val monthlyReportEnabled: Boolean = false,
    val permission: ReminderPermissionUiState = ReminderPermissionUiState.GRANTED,
    val reconnectRequired: Boolean = false,
    val updating: Boolean = false,
    val reminderHour: Int = DEFAULT_REMINDER_HOUR,
    val reminderMinute: Int = DEFAULT_REMINDER_MINUTE,
    // Administrator credentials are locked with the phone, so the reminder
    // check waits for the next unlock instead of running at the exact time.
    val checksAfterUnlock: Boolean = false,
)

/**
 * Which reminder switches the screen shows, now that they are read and saved off the main thread:
 * an answer read before a later read or a save was shown does not bring old switches back, and none
 * ends a save under way. Used on the main thread only.
 */
internal class ReminderReadOrder {
    private val reads = ScheduleReadOrder()

    /** Before the stored switches are read. */
    fun send(): Long = reads.send()

    /** A save is shown: every read sent before is older. */
    fun saved() = reads.show(reads.send())

    /** [reportedSupport] is what a load just learned from WordPress, which counts either way. */
    fun shownAfter(
        ticket: Long,
        shown: ParticipantReminderUiState,
        read: ParticipantReminderUiState,
        reportedSupport: Boolean? = null,
    ): ParticipantReminderUiState {
        if (shown.updating || reads.isOlder(ticket)) {
            return shown.copy(exactLeadTimesSupported = reportedSupport ?: shown.exactLeadTimesSupported)
        }
        reads.show(ticket)
        return read
    }
}

/**
 * Whether the reminder switches on screen must be read again after a load: the report
 * reminder was switched on now, or a background check switched it on since they were read.
 */
internal fun reportReminderSwitchNeedsReading(
    switchedOnNow: Boolean,
    remindersShown: Boolean,
    shownOn: Boolean,
    storedOn: () -> Boolean,
): Boolean = switchedOnNow || (remindersShown && storedOn() != shownOn)

internal fun resolveExactLeadTimesSupport(
    reportedSupport: Boolean?,
    persistedLeadChoiceEnabled: Boolean,
): Boolean? = reportedSupport ?: true.takeIf { persistedLeadChoiceEnabled }

internal fun MobileSession.toAppSession(): AppSession =
    AppSession(
        deviceId = deviceId,
        mode = mode,
        scopes = scopes.toList(),
    )

data class AppUiState(
    /**
     * The app has just opened and is still reading the connection saved on this phone (Android's
     * Keystore can be slow on a cold start). Only the start-up view shows meanwhile: no pairing
     * screen, no connected screen. See [AppViewModel.openConnection].
     */
    val connectionReading: Boolean = false,
    val session: AppSession? = null,
    val connectionTemporarilyLocked: Boolean = false,
    val profile: DeviceProfile? = null,
    /** The privacy notice this phone's person has still to read; its screen replaces the connected app. */
    val privacyNotice: PrivacyNoticeUiState? = null,
    /** The revision WordPress recorded from this phone in this run, so an older answer cannot show it again. */
    val privacyNoticeAcknowledgedRevision: Int? = null,
    val schedule: Schedule? = null,
    val scheduleRevision: Long = 0L,
    val ownAssignments: OwnAssignments? = null,
    val territories: TerritoryPortfolio? = null,
    val territoryDetail: TerritoryDetailUiState? = null,
    val territoryRequests: List<TerritoryRequest>? = null,
    val territoryRequestCards: List<RequestableTerritoryCard>? = null,
    val fieldService: FieldServiceMonth? = null,
    /** The month picked with the arrows; 0 follows WordPress's latest due month (see [pickedFieldServicePeriod]). */
    val fieldServiceYear: Int = 0,
    val fieldServiceMonthValue: Int = 0,
    /** The calendar month in which that month was picked: a pick lasts until a new month starts. */
    val fieldServicePickedIn: YearMonth? = null,
    /** The Field service page holds typed reports that are not saved yet: loads keep their month. */
    val fieldServiceUnsaved: Boolean = false,
    /**
     * The group reports' month is being read by the page's own refresh. Its own mark, not
     * [loading], so another screen's load never holds up the month nor is taken for it.
     */
    val fieldServiceLoading: Boolean = false,
    val fieldServiceSaving: Boolean = false,
    /** Participant IDs whose reminder nudge request is currently in flight. */
    val fieldServiceRemindingIds: Set<String> = emptySet(),
    /**
     * Whose report was asked for, by period-scoped key ("YYYY-M:participantId"), and when (the
     * phone's clock, in milliseconds). WordPress sends one reminder in 24 hours, so an older one
     * goes as the group's month is read again: [withoutOldReminders].
     */
    val fieldServiceRemindedAt: Map<String, Long> = emptyMap(),
    /** A report PDF is being prepared for sharing. */
    val fieldServiceReportBusy: Boolean = false,
    /**
     * Whether Android had a secure screen lock when last checked (each load, return to the app,
     * and group-report request). A group leader's publisher phone shows its group's reports
     * only with one; administrator phones have their own, stricter check.
     */
    val deviceSecure: Boolean = false,
    /** A staged report PDF waiting for the screen to open the share sheet; cleared once handed over. */
    val pdfShare: PdfShare? = null,
    /** Attendance months loaded so far; a week reads from one or two of them. */
    val attendanceMonths: Map<YearMonth, AttendanceMonth> = emptyMap(),
    /** The Monday of the week the Attendance page shows; null until it opens. */
    val attendanceWeekStart: LocalDate? = null,
    /**
     * Counts typed and not saved yet, a card for each meeting, of whichever week. Kept in memory
     * only, so they are still there after another screen, a reload or a turned phone, and gone
     * once they are saved or discarded, WordPress has something else for the meeting, or this
     * connection or what it may see ends.
     */
    val attendanceTyped: List<EditableMeeting> = emptyList(),
    val attendanceSaving: Boolean = false,
    /** The Memorial opened from Attendance; null while its dialog is closed. In memory only. */
    val memorial: MemorialUiState? = null,
    /** Attendance shows its Graph side instead of the week's counts. */
    val attendanceGraphShown: Boolean = false,
    /** The attendance graphs; in memory only, never saved on the phone. */
    val attendanceGraph: AttendanceGraphUiState = AttendanceGraphUiState(),
    val territoryActionSaving: Boolean = false,
    /** ViewModel-owned state for the active territory action dialog; null while closed. */
    val territoryDialog: TerritoryDialogUiState? = null,
    val directory: Directory? = null,
    val emergency: EmergencyOverview? = null,
    /** One family's contacts while their dialog is open; never kept afterwards. */
    val emergencyContacts: EmergencyContactsUiState? = null,
    /** Manager state for Emergency CRUD (when overview.canManageEmergency is true). */
    val emergencyManage: EmergencyManageUiState = EmergencyManageUiState(),
    /** People > Families, for an account that manages them; its dialog is hosted by the app. */
    val families: FamiliesUiState? = null,
    /** This publisher's own family's emergency info, while it is open over More or the Overview (see [withoutLeftHouseholdEmergency]). */
    val selfEmergency: SelfEmergencyUiState? = null,
    val directorySaving: Boolean = false,
    /** ViewModel-owned state for the open add/edit publisher dialog; null while closed. */
    val directoryDialog: DirectoryDialog? = null,
    val directoryDialogError: String? = null,
    val tab: AppTab = AppTab.SCHEDULE,
    val loading: Boolean = false,
    /** Secondary tabs whose deferred Wave 2 or tab-scoped refresh is currently in flight. */
    val secondaryTabsLoading: Set<AppTab> = emptySet(),
    /** Scoped load failures from deferred Wave 2 or tab-scoped refreshes, keyed by tab. */
    val secondaryTabErrors: Map<AppTab, String> = emptyMap(),
    /**
     * The first load since the app opened, or since this phone connected (or came back from a
     * locked credential), is running; a start screen with nothing to show then shows the start-up
     * animation. Only a connected-data load's own answer ends it, in the same state that turns
     * [loading] off, so another screen's load (Attendance's months) can't, and a reload started
     * before the first load has quite finished is never taken for it.
     */
    val startupLoad: Boolean = false,
    /** The copy saved on this phone is still being read; it shows the moment it has been. */
    val savedCopyPending: Boolean = false,
    /**
     * A start screen has shown its own content during [startupLoad] (a saved copy, a card), so
     * screens keep showing theirs: a card dismissed later, a rotation or a trip to More never
     * brings the start-up animation back.
     */
    val startupScreenShown: Boolean = false,
    /**
     * Loaded data was taken away while the app ran (an administrator phone that lost its screen
     * lock or needs its credential repaired; see [withoutConnectedData]). A dialog open on it goes
     * too, unlike one restored in a new process, which waits for the data to load.
     */
    val connectedDataWiped: Boolean = false,
    val pairing: Boolean = false,
    val error: String? = null,
    val notice: String? = null,
    val noticeWarning: Boolean = false,
    val swap: SwapUiState? = null,
    val adminDataFresh: Boolean = false,
    /** Whether the schedule was already out of date when the load now running began (see [withScheduleStanding]). */
    val scheduleOutOfDate: Boolean = false,
    val reminders: ParticipantReminderUiState = ParticipantReminderUiState(),
    /** The phone's own monthly reports, shown on the Field service page; null until that page first opens. */
    val selfReports: SelfReportUiState? = null,
    /** A schedule change-history dialog; null while it is closed. */
    val scheduleHistory: ScheduleHistoryUiState? = null,
    /** The dialog that publishes one month of one schedule; null while it is closed. */
    val scheduleDraft: ScheduleDraftUiState? = null,
    /** A day in the week the Schedule is to open at, for an Inbox item or its notification; null once it has. */
    val scheduleAsked: LocalDate? = null,
    val undo: ScheduleUndoUiState? = null,
    val offlineMaps: OfflineMapsUiState = OfflineMapsUiState(),
    /**
     * Set while the schedule, and the Overview's assignments, are the copies
     * saved on this phone (when each was saved, "yyyy-MM-dd HH:mm:ss" UTC);
     * each is null once its fresh answer loads.
     */
    val savedScheduleAt: String? = null,
    val savedOverviewAt: String? = null,
    /**
     * This phone's participant id as saved with the schedule's copy, so its rows stay
     * marked as its own before /me answers (offline); see [scheduleOwnParticipantId].
     * Null once a profile loads, which says who the phone is from then on.
     */
    val savedParticipantId: String? = null,
    /**
     * Why the last load (or a territory card shown from its saved copy) could
     * not reach the server at all (no connection), kept apart from [error]. The
     * banner shows it on every screen, saved copies included, unless an error
     * from an action takes its place.
     */
    val offlineMessage: String? = null,
    /**
     * The last load could not reach the server at all. Unlike [offlineMessage] it stays when that
     * is dismissed: More says why rows are missing from its list for as long as they are.
     */
    val offline: Boolean = false,
    val storage: StorageUiState = StorageUiState(),
    val textScale: TextScale = TextScale.DEFAULT,
    /** Saved cards, listed when the card list can't be loaded. */
    val offlineCards: List<OfflineTerritoryCard> = emptyList(),
    /** The notices showing now to this phone's person; null until they first load. */
    val messages: CongregationMessages? = null,
    val messageSending: Boolean = false,
    /** The files that post with the notice being written; held in memory only. */
    val noticeFiles: List<NoticeFile> = emptyList(),
    /** The same for the notices being written for approval, each form's by its own id. */
    val proposalFiles: Map<String, List<NoticeFile>> = emptyMap(),
    /** Files picked for one of those are being read. */
    val readingProposalFiles: Boolean = false,
    /** The id of the notice's file being downloaded to open. */
    val openingNoticeFile: String? = null,
    /** Error from opening a notice attachment, shown inline inside NoticeDetailDialog. */
    val noticeFileError: NoticeFileError? = null,
    /** What open notices show of their files, by the file's id; the oldest first. Kept in memory only. */
    val noticePreviews: Map<String, NoticePreview> = emptyMap(),
    /** Personal notification inbox; kept in memory only. */
    val inbox: InboxFeed? = null,
    val inboxOpen: Boolean = false,
    /** Whether the More list is currently open instead of a tab or Inbox. */
    val moreOpen: Boolean = false,
    val inboxLoading: Boolean = false,
    val inboxError: String? = null,
    /** An offer, withdrawal or detail change for a public talk is being saved. */
    val publicTalkSaving: Boolean = false,
    /** The public talk whose details are being edited, if any. */
    val editingPublicTalkId: String? = null,
    /** The Add public talk or visit chairman/reader dialog is open. */
    val addingPublicTalk: Boolean = false,
    /** What Add public talk opens with, when prefilled. */
    val newPublicTalkStart: PublicTalkStart? = null,
    /** What the focused visit chairman/reader dialog opens with, if any. */
    val visitPeopleStart: VisitPeopleStart? = null,
    /** Who may give, chair, read and host on the date chosen in Add public talk, or of the talk being edited. */
    val publicTalkPeople: PublicTalkPeopleChoices? = null,
    val publicTalkEditError: String? = null,
    /** The talk schedule export: null while it is closed. */
    val publicTalkExport: PublicTalkExportUiState? = null,
    /** The away talks schedule export: null while it is closed. */
    val awayTalkExport: PublicTalkExportUiState? = null,
    /** Outline catalogue and scheduling tools; null while closed. */
    val publicTalkProgramme: PublicTalkProgrammeUiState? = null,
    /** The publisher's outline suggestion; null while closed. */
    val ownOutlineSuggestion: OwnOutlineSuggestionUiState? = null,
    /** Messages sent from this phone so far; the form clears when this changes. */
    val messageSentCount: Int = 0,
    /** The hall cleaning plan; null until it loads, or on an older plugin. */
    val hallDuties: HallDutyPlan? = null,
    /**
     * A territory servant's cards, requests and S-13 years. Null on any other phone, until it
     * loads, when it could not be loaded, and on an older plugin.
     */
    val territoryServant: TerritoryServantState? = null,
    /**
     * Set while Territories is open from an Inbox item about a card request: Card requests come
     * first, and this says whether WordPress has sent them since the item was opened.
     */
    val cardRequests: CardRequestsRead? = null,
    /** An opened Inbox item about a request that waits for WordPress to say whether this phone answers it. */
    val pendingInboxRequest: PendingInboxRequest? = null,
    /** Active publisher's open personal territory cards and requests (GET /my-territories). */
    val personalTerritories: PersonalTerritoriesState? = null,
    /** The S-13 territory record export: null while it is closed. */
    val territoryRecord: TerritoryRecordUiState? = null,
    /** The week (its Monday) whose hall duties are being changed, if any. */
    val editingHallWeek: String? = null,
    val hallDutySaving: Boolean = false,
    val hallDutyError: String? = null,
    /** The rotation helper ("Fill weeks with a pattern"): null while it is closed. */
    val hallDutyFill: HallDutyFillUiState? = null,
    /** The hall rota PDF is being prepared for the share sheet. */
    val hallRotaPdfBusy: Boolean = false,
    /** A single S-89 student assignment slip PDF is being prepared for the share sheet. */
    val studentSlipPdfBusy: Boolean = false,
    /** More > Field service meetings; null until it is first opened, and on a phone without it. */
    val fieldServiceMeetings: FieldServiceMeetingsUiState? = null,
    /** More > Shepherding (calls); null until it is first opened, and on a phone without it. */
    val shepherding: ShepherdingUiState? = null,
    /** More > Shepherding (Service Overseer group visits); null until first opened or without access. */
    val groupVisits: GroupVisitsUiState? = null,
    /** More > Special events (Coordinator only); null until first opened or without access. */
    val specialEvents: SpecialEventsUiState? = null,
    /** More > Public witnessing; null until first opened or without the approval. */
    val publicWitnessing: PublicWitnessingUiState? = null,
    /** More > Maintenance; null until first opened or without access. */
    val maintenance: MaintenanceUiState? = null,
    /** A maintenance PDF is being prepared for viewing or sharing. */
    val maintenancePdfBusy: Boolean = false,
    /** The Away dates screen; null while it is closed. */
    val awayDates: AwayDatesUiState? = null,
    /** The Pioneer hours screen of a regular or an auxiliary pioneer; null while it is closed. */
    val pioneerHours: PioneerHoursUiState? = null,
    /**
     * This month's total from a regular or an auxiliary pioneer's log, for the Field service goal card: null
     * until the first read answers. Only the total is kept, never the days or their notes.
     */
    val pioneerHoursSummary: PioneerHoursSummaryUiState? = null,
    /** The application for auxiliary pioneer service on the Field service page; null until that page first opens. */
    val auxiliaryPioneer: AuxiliaryPioneerUiState? = null,
    /** More > Requests: the auxiliary pioneer applications this phone's account answers; null until they load. */
    val auxiliaryApplications: AuxiliaryApplicationsUiState? = null,
    /** An administrator's Overview and More: the numbers from GET /overview/admin. In memory only. */
    val adminOverview: AdminOverviewUiState = AdminOverviewUiState(),
    /**
     * The last full load asked an administrator phone's WordPress whether it answers map card
     * requests and got no answer (no connection, the request limit), so "Needs you" on its
     * Overview must not say that nothing waits.
     */
    val territoryServantUnanswered: Boolean = false,
    /** A "can't do this part" notice is being sent, withdrawn or marked handled. */
    val noticeSaving: Boolean = false,
    /** Why the last notice could not be sent; shown in its dialog. */
    val noticeError: String? = null,
    /** Notices sent from this phone so far; the open notice dialog closes when this changes. */
    val noticeSentCount: Int = 0,
    /**
     * The notices of [messages] opened on this phone as they are now, on the Overview or the
     * Notice board, or hidden from the top of the screen on a phone without an Overview. One that
     * was corrected since is not among them, so it is new again.
     */
    val hiddenMessageIds: Set<String> = emptySet(),
    /** [messages] is the copy saved on this phone, which leaves out the notices for the elders. */
    val messagesFromSavedCopy: Boolean = false,
    /** WordPress answered that it has no notices at all: a plugin from before them. */
    val noticesMissing: Boolean = false,
    /** Whether a tapped notification asked for the notices, which the Notice board has yet to bring into view. */
    val tappedNotices: TappedNotices = TappedNotices.NONE,
    /** The notices that wait for the Coordinator or Secretary. In memory only, never in the saved copy. */
    val noticeProposals: NoticeProposalsUiState = NoticeProposalsUiState(),
    val messageNotifications: MessageNotificationUiState = MessageNotificationUiState(),
    val inboxNotifications: InboxNotificationUiState = InboxNotificationUiState(),
    /** Whether WordPress may push to this phone, for the switch in Settings. */
    val instantAlerts: InstantAlertUiState = InstantAlertUiState(),
    val notificationAccess: NotificationAccessUiState = NotificationAccessUiState(),
    /** More > Connect's connect links, on the Coordinator's or Secretary's phone; null until they load. */
    val connectLinks: ConnectLinkOverview? = null,
    val connectLinkBusy: Boolean = false,
    /** Why the connect links couldn't be loaded, shown in their part of More > Connect. */
    val connectLinksError: String? = null,
    /** A link just made: shown and shared once, then forgotten when closed. */
    val createdConnectLink: CreatedConnectLink? = null,
    /**
     * An iPhone/iPad web app code just made (plugin 0.1.230): shown, shared or copied once, then
     * forgotten when closed. Only one link or code just made shows at a time.
     */
    val createdWebCode: CreatedWebCode? = null,
    /**
     * More > Requests: the notices handled lately and the kinds this phone's account
     * schedules; null until it loads. The open notices stay in [Schedule.publisherNotices].
     */
    val publisherRequests: PublisherRequests? = null,
    val requestsBusy: Boolean = false,
    /** The WordPress plugin is older than 0.1.188, so the handled list can't be shown. */
    val requestsHistoryUnavailable: Boolean = false,
    /** More > Connect: the app connections this phone's account may manage; null until they load. */
    val appConnections: AppConnections? = null,
    val connectionsBusy: Boolean = false,
    /** Why the connections couldn't be listed, shown in their part of the screen. */
    val connectionsError: String? = null,
    /**
     * A connect link opened from outside the app. The pairing screen shows its
     * website and waits for a tap on Connect; nothing connects by itself.
     */
    val incomingConnectLink: PairingDetails? = null,
    /**
     * A connect link reached a phone that is already connected, so it was not
     * used. Shown as a dialog until dismissed: a reload clears notices, and a
     * link usually arrives while the app's start-up load is still running.
     */
    val connectLinkNotUsed: Boolean = false,
)

/** Where reading Card requests stands, when Territories was opened from an Inbox item about one. */
enum class CardRequestsRead { LOADING, LOADED, FAILED }

/** An Inbox item about a waiting request, opened before this phone knew whether it can answer it. */
data class PendingInboxRequest(val kind: String, val notificationId: String, val alreadyRead: Boolean)

/** The Away dates screen. */
data class AwayDatesUiState(
    /** Null until the away dates first load. */
    val dates: AwayDates? = null,
    val loading: Boolean = false,
    val saving: Boolean = false,
    /** Why the away dates couldn't be loaded. */
    val error: String? = null,
    /** Why the last add or remove was refused; shown in view of the publisher, not above the list. */
    val saveError: String? = null,
    /** What the last add or remove did; the app's own banner is behind this screen. */
    val saved: String? = null,
    /** Away dates added from this screen so far; the add form clears when this changes. */
    val addedCount: Int = 0,
)

/** Whether this phone may offer away dates and notices: the plugin says so (0.1.177 and later). */
internal fun AppUiState.canUseAwayDates(): Boolean =
    ownAssignments?.selfService?.awayDates == true && ASSIGNMENTS_SELF_SCOPE in effectiveScopes()

/** Whether this phone's publisher may say which talk outlines he gives: the congregation asks for them, and he is approved. */
internal fun AppUiState.canChooseOwnTalkOutlines(): Boolean =
    ownAssignments?.selfService?.let { it.publicTalkOutlinesEnabled && it.publicTalkOutlinesApproved } == true

/** What a connect link opened from outside does, given the app's state. */
internal enum class ConnectLinkArrival {
    /** The pairing screen shows the website and waits for a tap on Connect. */
    REVIEW,

    /** The phone is connected (or its connection is locked): the link is not used. */
    ALREADY_CONNECTED,

    /** A pairing is in progress; the link is dropped. */
    IGNORED,
}

internal fun connectLinkArrival(state: AppUiState, restored: Boolean = false): ConnectLinkArrival = when {
    state.session != null || state.connectionTemporarilyLocked ->
        // A link Android handed back with a recreated activity was already
        // answered, or is no longer needed now that the phone is connected.
        if (restored) ConnectLinkArrival.IGNORED else ConnectLinkArrival.ALREADY_CONNECTED
    state.pairing -> ConnectLinkArrival.IGNORED
    else -> ConnectLinkArrival.REVIEW
}

/**
 * One of the app's own dialogs that this state opens (or the share sheet) is
 * open. Android's notification dialog waits until it closes, so two prompts
 * never show at once. Dialogs a screen keeps to itself are counted as they
 * show, by [za.org.congregationassistant.ui.screens.OpenAppDialogs]; these are
 * known a moment before theirs appear. The phone's own reports and a connect
 * link just made show inside their pages, so they are not dialogs.
 */
internal fun AppUiState.appDialogOpen(): Boolean =
    swap != null ||
        scheduleHistory != null ||
        scheduleDraft != null ||
        awayDates != null ||
        pioneerHours != null ||
        editingPublicTalkId != null ||
        addingPublicTalk ||
        editingHallWeek != null ||
        hallDutyFill != null ||
        fieldServiceMeetings?.dialog != null ||
        shepherding?.dialog != null ||
        specialEvents?.dialog != null ||
        families?.dialog != null ||
        publicTalkExport != null ||
        awayTalkExport != null ||
        territoryRecord != null ||
        territoryDialog != null ||
        directoryDialog != null ||
        connectLinkNotUsed ||
        emergencyContacts != null ||
        emergencyManage.hasOpenDialog ||
        ownOutlineSuggestion != null ||
        pdfShare != null ||
        // Not a dialog, but nothing else may be asked while it waits.
        privacyNotice != null

/**
 * What a tapped notice notification still asks of the Notice board: to bring its notices into view
 * (under the form of a phone that posts them, and behind one that is open in full), once for each tap.
 */
enum class TappedNotices {
    /** Nothing: no notification opened the board, or it has done so. */
    NONE,

    /** The read the tap asked for is under way, so the notice may not be there yet. */
    READING,

    /** It has ended: the notices are there. */
    READ,
}

/** The read a tapped notification asked for has ended. Without any notices, the read that brings them comes back here. */
internal fun AppUiState.withTappedNoticesRead(): AppUiState =
    if (tappedNotices == TappedNotices.READING && messages != null) copy(tappedNotices = TappedNotices.READ) else this

/** Whether this phone may post, change and turn off notices. */
internal fun AppUiState.canSendMessages(): Boolean = messages?.canSend == true

/**
 * Whether this phone has the Notice board: with its notices, or while they are still to come or
 * could not be read, which the board then says. Not when WordPress answered that it has none.
 */
internal fun AppUiState.canReadNotices(scopes: Collection<String>): Boolean =
    messages != null || (!noticesMissing && mayReadNotices(scopes))

/** Whether WordPress has no notices at all, after [result]; a read that failed otherwise does not say. */
internal fun noticesMissingAfterLoad(shown: Boolean, result: Result<CongregationMessages>?): Boolean = when {
    result == null -> shown
    result.isSuccess -> false
    else -> shown || result.exceptionOrNull()?.isMissingRoute() == true
}

/** Where a tapped notice notification leads: the Notice board, or the first screen of a phone without one. */
internal fun AppUiState.noticesTab(): AppTab {
    val scopes = effectiveScopes()
    return AppTab.MESSAGES.takeIf { it in tabsFor(scopes) } ?: defaultTab(scopes, isAdministratorPhone())
}

/** After WordPress answered that it has no notices: the Notice board goes, and does not stay on screen. */
internal fun AppUiState.withoutNoticeBoard(): AppUiState {
    val next = copy(noticesMissing = true)
    return if (tab == AppTab.MESSAGES) next.copy(tab = next.noticesTab()) else next
}

/** Whether this phone may plan hall cleaning and gardening. */
internal fun AppUiState.canPlanHallDuties(): Boolean = hallDuties?.canEdit == true

/**
 * Whether this phone has the territory servant's tools. WordPress says so with every load and
 * checks the tick again on every request; nothing on the phone grants it.
 */
internal fun AppUiState.isTerritoryServant(): Boolean = territoryServant != null

/** Whether this phone has personal territory access for an active publisher. */
internal fun AppUiState.hasPersonalTerritories(): Boolean = personalTerritories != null

/**
 * Whether this phone may open the territory card [territoryId] and show what WordPress answers:
 * a territory servant's phone any card, a publisher's phone each card in their own name, and any
 * other phone only with the card scope, in the connection ([sessionScopes]) and the profile alike.
 * Publishers' phones never have that scope.
 */
internal fun AppUiState.mayOpenTerritoryCard(territoryId: String, sessionScopes: Collection<String>): Boolean =
    isTerritoryServant() ||
        personalTerritories?.cards?.any { it.territoryId == territoryId } == true ||
        (canViewTerritoryCards(sessionScopes) && canViewTerritoryCards(effectiveScopes()))

/**
 * Whether the territory card on screen stays when the person comes back to the app, with
 * [nextScopes] as the connection's. A territory servant's card and a publisher's own card need no
 * card scope: WordPress checks the tick, and whose card it is, on the next request, and the next
 * load closes a card that has left the list.
 */
internal fun AppUiState.keepsOpenTerritoryCard(nextScopes: Collection<String>): Boolean =
    canViewTerritoryCards(nextScopes) ||
        isTerritoryServant() ||
        territoryDetail?.let { open -> personalTerritories?.cards?.any { it.territoryId == open.territoryId } } == true

/**
 * Whether this is the Coordinator's or Secretary's phone, which can send
 * connect links. WordPress checks the exact role again on every request.
 */
internal fun AppUiState.canManageConnectLinks(): Boolean =
    isAdministratorPhone() && profile?.appRole in CONNECT_LINK_ROLES

private val CONNECT_LINK_ROLES = setOf(AppRole.COORDINATOR, AppRole.SECRETARY)

/**
 * Whether this phone has More > Requests: an administrator phone whose account schedules
 * some kind of part, so WordPress sends it publishers' notices with the schedule, or whose
 * account answers auxiliary pioneer applications (the Coordinator, the Secretary or the
 * Service Overseer), even when it schedules no part. Notices WordPress could not read keep
 * it too: the page is where they are asked for again.
 */
internal fun AppUiState.canSeeRequests(): Boolean = showsPublisherNotices() || canDecideAuxiliaryPioneer()

/**
 * [canSeeRequests] for the tabs a full load leaves, from what that load read: the same rule,
 * so a reload never moves the Secretary or Service Overseer (whose account may schedule no
 * part) off Requests.
 */
internal fun requestsShownAfterLoad(
    administrator: Boolean,
    scopes: Collection<String>,
    schedule: Schedule?,
    profile: DeviceProfile?,
    overview: AdminOverviewUiState,
): Boolean = administrator &&
    (
        schedule?.publisherNotices != null ||
            publisherNoticesUnreadable(administrator, scopes, schedule, overview) ||
            (
                SCHEDULE_READ_SCOPE in scopes &&
                    (schedule?.canDecideAuxiliaryPioneer == true || profile?.canDecideAuxiliaryPioneer == true)
                )
        )

/**
 * Whether this phone lists app connections under More > Connect: every administrator
 * phone, each seeing what WordPress's Mobile App page lists for its account.
 */
internal fun AppUiState.canManageConnections(): Boolean = isAdministratorPhone()

/**
 * Whether this phone has More > Field service meetings: WordPress says so (the phone has
 * field-service:write and its account arranges them for a group) with the schedule, or with
 * the group reports for a territory-only Group Overseer phone, which has no schedule. It checks
 * the account and the group again on every request.
 */
internal fun AppUiState.canManageFieldServiceMeetings(): Boolean =
    isAdministratorPhone() &&
        (schedule?.canManageFieldServiceMeetings == true || fieldService?.canManageFieldServiceMeetings == true)

/**
 * This state once WordPress has said again whether the phone arranges meetings for field
 * service: without it, the screen and anything it showed are gone.
 */
internal fun AppUiState.withFieldServiceMeetingsAccessChecked(): AppUiState {
    if (canManageFieldServiceMeetings()) return this
    val scopes = profile?.scopes ?: session?.scopes.orEmpty()
    return copy(
        fieldServiceMeetings = null,
        tab = if (tab == AppTab.FIELD_SERVICE_MEETINGS) defaultTab(scopes, isAdministratorPhone()) else tab,
    )
}

/** Whether a phone shows More > Shepherding calls, and if not, why. */
internal enum class ShepherdingAccess {
    /** No Shepherding calls on this phone. */
    NONE,

    /** An elder's publisher phone without a screen lock: a card asks for one instead of the calls. */
    SCREEN_LOCK_NEEDED,

    /** The calls (and their private notes) are loaded and shown. */
    SHOWN,
}

/**
 * Shepherding calls on a phone. WordPress says so on GET /me ([profileSays]: the Coordinator or
 * any active elder) or, from older plugins and for the Coordinator, with the schedule
 * ([scheduleSays], administrator phones only), and checks every request. A publisher phone's
 * keys work without an unlocked phone, so the calls and their notes show there only while
 * Android has a secure screen lock ([deviceSecure]), as a group leader's reports do. An
 * administrator phone already shows nothing at all without one.
 */
internal fun shepherdingAccess(
    administrator: Boolean,
    profileSays: Boolean,
    scheduleSays: Boolean,
    deviceSecure: Boolean,
): ShepherdingAccess = when {
    administrator -> if (profileSays || scheduleSays) ShepherdingAccess.SHOWN else ShepherdingAccess.NONE
    !profileSays -> ShepherdingAccess.NONE
    !deviceSecure -> ShepherdingAccess.SCREEN_LOCK_NEEDED
    else -> ShepherdingAccess.SHOWN
}

internal fun AppUiState.shepherdingAccess(): ShepherdingAccess = shepherdingAccess(
    administrator = isAdministratorPhone(),
    profileSays = profile?.canManageShepherding == true,
    scheduleSays = schedule?.canManageShepherding == true,
    deviceSecure = deviceSecure,
)

/** Whether this phone loads and arranges More > Shepherding calls (see [shepherdingAccess]). */
internal fun AppUiState.canManageShepherding(): Boolean = shepherdingAccess() == ShepherdingAccess.SHOWN

/**
 * After a shepherding call is saved: the Overview's "Shepherding visits" card comes from the
 * phone's own assignments, and the elder who saved it is often one of its visitors, so they are
 * read again, unless a load already on its way reads them.
 */
internal fun AppUiState.reloadsOverviewAfterShepherdingWrite(): Boolean =
    !loading && canViewOwnAssignments(effectiveScopes())

/** Whether this phone schedules Service Overseer group visits (Coordinator or Service Overseer). */
internal fun AppUiState.canManageGroupVisits(): Boolean =
    isAdministratorPhone() && schedule?.canManageGroupVisits == true

/** Whether this phone manages congregation special events & weeks (Coordinator only). */
internal fun AppUiState.canManageSpecialEvents(): Boolean =
    isAdministratorPhone() && schedule?.canManageSpecialEvents == true

/** Whether this phone's account manages families, as WordPress said with the emergency families. */
internal fun AppUiState.canManageFamilies(): Boolean =
    canViewEmergency(effectiveScopes()) && emergency?.canManageEmergency == true

/** The screens this phone may open with [scopes]. */
internal fun AppUiState.tabsFor(scopes: Collection<String>): List<AppTab> =
    availableTabs(
        scopes,
        canSendMessages(),
        isAdministratorPhone(),
        canPlanHallDuties(),
        canManageConnectLinks(),
        isTerritoryServant(),
        canSeeRequests(),
        canManageConnections(),
        canManageFieldServiceMeetings(),
        // Without a screen lock the tab stays, to ask for one.
        shepherdingAccess() != ShepherdingAccess.NONE,
        canManageGroupVisits(),
        profile.opensAttendance(),
        canManageSpecialEvents(),
        hasPersonalTerritories(),
        canReadNotices(scopes),
        profile?.publicWitnessing == true,
        emergency?.canManageEmergency == true,
        profile?.maintenance == true,
    )

/** The assignments with this publisher's notices replaced. */
internal fun OwnAssignments?.withOwnNotices(notices: List<za.org.congregationassistant.data.OwnNotice>): OwnAssignments? =
    this?.copy(selfService = selfService?.copy(notices = notices))

/** The schedule with one public talk changed. */
internal fun Schedule.withPublicTalk(talkId: String, change: (PublicTalk) -> PublicTalk): Schedule =
    copy(publicTalks = publicTalks.map { if (it.id == talkId) change(it) else it })

/** The schedule without one public talk, until the reload confirms it is gone. */
internal fun Schedule.withoutPublicTalk(talkId: String): Schedule =
    copy(publicTalks = publicTalks.filterNot { it.id == talkId })

/** Whether this phone was paired as an administrator phone. */
internal fun AppUiState.isAdministratorPhone(): Boolean = session?.mode == DeviceMode.ADMIN

/**
 * This state with nothing from the congregation site left in it: what an
 * administrator phone shows while it has no screen lock.
 *
 * Built from an empty state, so a field added to [AppUiState] later is cleared
 * unless it is named here. What stays is the connection itself, this phone's own
 * settings, and two counters the screens use as keys. A screen that exists only
 * because of loaded data (Requests, Hall duties) gives way to the default one.
 */
internal fun AppUiState.withoutConnectedData(): AppUiState {
    val cleared = AppUiState(
        session = session,
        scheduleRevision = scheduleRevision,
        reminders = reminders,
        offlineMaps = offlineMaps,
        storage = storage,
        messageSentCount = messageSentCount,
        messageNotifications = messageNotifications,
        inboxNotifications = inboxNotifications,
        notificationAccess = notificationAccess,
        textScale = textScale,
        // A save on its way goes on: until its answer has come no other publisher is opened, which
        // that answer would close or give its error.
        directorySaving = directorySaving,
        connectedDataWiped = true,
    )
    val scopes = session?.scopes.orEmpty()
    return cleared.copy(tab = tab.takeIf { it in cleared.tabsFor(scopes) } ?: defaultTab(scopes, isAdministratorPhone()))
}

/** The rotation helper's dialog. */
data class HallDutyFillUiState(
    val saving: Boolean = false,
    val error: String? = null,
)

/** "Filled 6 duties." and the like, or a note that every week was already planned. */
internal fun hallDutyFillNotice(filled: Int): String = when (filled) {
    0 -> "Nothing to fill: those weeks were already planned."
    1 -> "Filled 1 duty."
    else -> "Filled $filled duties."
}

internal const val HALL_ROTA_PDF_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to share the hall rota from this app."

internal const val HALL_DUTY_FILL_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to fill weeks with a pattern."

/** Weeks the hall rota PDF covers, from this week. */
internal const val HALL_ROTA_PDF_WEEKS = 26

/** "16 Nov 2026" for the rota's first Monday. */
internal fun hallRotaStartLabel(weekStart: String): String =
    runCatching {
        LocalDate.parse(weekStart).format(DateTimeFormatter.ofPattern("d MMM yyyy", java.util.Locale.getDefault()))
    }.getOrDefault(weekStart)

data class EmergencyContactsUiState(
    val family: EmergencyFamily,
    val loading: Boolean = true,
    val contacts: EmergencyContacts? = null,
    val error: String? = null,
)

data class EmergencyManageUiState(
    val participants: List<EmergencyParticipantOption> = emptyList(),
    val participantsLoading: Boolean = false,
    val showFamilyEditor: Boolean = false,
    val editingExistingFamily: EmergencyFamilyDetail? = null,
    val activeFamilyId: String? = null,
    val activeFamily: EmergencyFamilyDetail? = null,
    val familyLoading: Boolean = false,
    val revealedRecord: EmergencyRevealedRecord? = null,
    val showRecordEditor: Boolean = false,
    val createdInvite: EmergencyInviteCreated? = null,
    val deletionRequests: List<EmergencyDeletionRequestSummary>? = null,
    val deletionRequestsLoading: Boolean = false,
    val activeDeletionRequest: EmergencyDeletionRequestDetail? = null,
    val deletionRequestLoading: Boolean = false,
    val busy: Boolean = false,
    val error: String? = null,
    val message: String? = null,
) {
    val hasOpenDialog: Boolean
        get() = activeFamilyId != null ||
            showFamilyEditor ||
            showRecordEditor ||
            activeDeletionRequest != null ||
            deletionRequestLoading

    /** The version the record editor opened, for its save; null when WordPress does not check it (an older plugin). */
    internal fun openedRecordVersion(): EmergencyRecordVersion? =
        if (activeFamily?.checksVersion == true) EmergencyRecordVersion(revealedRecord?.updatedAt) else null
}

/**
 * Pending edits for one publisher's group report row, held in memory inside [FieldServiceDraftState]
 * so edits survive rotation, list scrolling, and tab switches without touching disk or Bundle.
 */
data class GroupReportDraft(
    val ministry: Boolean,
    val pioneerAux: Boolean,
    val bibleStudies: String,
    val hours: String,
    val creditHours: String = "",
    val remarks: String,
    /** The publisher's row as WordPress had it while this was typed. */
    val loaded: FieldServiceReport,
    /** Saved since, and kept on the page only until the month is read again. */
    val saved: Boolean = false,
)

/**
 * Isolated in-memory holder for pending group report drafts on [AppViewModel], kept outside
 * [AppUiState] so typing in [FieldServiceScreen] does not copy the full app state or recompose
 * the root app tree. Never written to disk or Android Bundle storage, and cleared immediately
 * when group reports are dropped, saved, discarded, or the session resets.
 */
@Immutable
data class FieldServiceDraftState(
    val drafts: Map<String, GroupReportDraft> = emptyMap(),
    /** The (year to month) period that [drafts] belong to, or null when none. */
    val period: Pair<Int, Int>? = null,
) {
    val isEmpty: Boolean get() = drafts.isEmpty()

    fun isNotEmpty(): Boolean = drafts.isNotEmpty()

    fun hasUnsaved(): Boolean = drafts.values.any { it.unsavedOn(it.loaded) }

    fun hasUnsavedFor(loaded: FieldServiceMonth): Boolean {
        if (drafts.isEmpty() || period != (loaded.year to loaded.month)) return false
        val reportsById = loaded.reports.associateBy { it.participantId }
        return drafts.any { (participantId, draft) ->
            reportsById[participantId]?.let(draft::unsavedOn) == true
        }
    }

    fun withDraft(month: FieldServiceMonth, updated: EditableReport): FieldServiceDraftState {
        val nextPeriod = month.year to month.month
        val base = if (period == nextPeriod) drafts else emptyMap()
        // Only a row exactly as loaded needs no draft: with the suggested "Auxiliary pioneer" tick
        // taken off and nothing else typed there is nothing to save, but the tick must stay off.
        val nextDrafts = if (updated == updated.report.toEditable()) {
            base - updated.report.participantId
        } else {
            base + (
                updated.report.participantId to GroupReportDraft(
                    ministry = updated.ministry,
                    pioneerAux = updated.pioneerAux,
                    bibleStudies = updated.bibleStudies,
                    hours = updated.hours,
                    creditHours = updated.creditHours,
                    remarks = updated.remarks,
                    loaded = updated.report,
                )
                )
        }
        return FieldServiceDraftState(
            drafts = nextDrafts,
            period = if (nextDrafts.isEmpty()) null else nextPeriod,
        )
    }

    fun cleared(): FieldServiceDraftState = FieldServiceDraftState()

    /**
     * Marks [savedParticipantIds] as saved: their rows keep showing what was sent until the month
     * is read again, and are no longer counted as unsaved.
     */
    fun withSaved(savedParticipantIds: Set<String>): FieldServiceDraftState =
        if (drafts.isEmpty()) {
            this
        } else {
            copy(
                drafts = drafts.mapValues { (participantId, draft) ->
                    if (participantId in savedParticipantIds) draft.copy(saved = true) else draft
                },
            )
        }

    /** Keeps only drafts still valid once [loaded] arrived from WordPress. */
    fun prunedFor(loaded: FieldServiceMonth): FieldServiceDraftState {
        val remaining = pruneFieldServiceDrafts(loaded, drafts, period)
        return FieldServiceDraftState(
            drafts = remaining,
            period = if (remaining.isEmpty()) null else (loaded.year to loaded.month),
        )
    }
}

/**
 * In-memory draft fields for an open self-report editor, keyed by participant and month in
 * [SelfReportUiState.drafts].
 */
data class SelfReportDraftState(
    val sharedInMinistry: Boolean,
    val bibleStudies: String,
    val auxiliaryPioneer: Boolean,
    val hours: String,
    val creditHours: String = "",
    val remarks: String,
    val error: String? = null,
    /** The report WordPress had while this was typed, or null when there was none. */
    val loaded: SelfReport? = null,
)

data class SelfReportUiState(
    val overview: SelfReportOverview? = null,
    val loading: Boolean = true,
    val saving: Boolean = false,
    val error: String? = null,
    val message: String? = null,
    /** Reports sent so far; the form closes its editor when this changes, not when a send fails. */
    val sentCount: Int = 0,
    /** Active self-report editor key ("participantId|year|month"), or null when none is open. */
    val editingKey: String? = null,
    /** Unsaved self-report draft fields keyed by "participantId|year|month". */
    val drafts: Map<String, SelfReportDraftState> = emptyMap(),
)

internal fun SelfReportUiState.withOpenedEditor(
    key: String,
    initialDraft: SelfReportDraftState,
): SelfReportUiState = copy(
    editingKey = key,
    drafts = if (key in drafts) drafts else drafts + (key to initialDraft),
)

internal fun SelfReportUiState.withUpdatedDraft(
    key: String,
    draft: SelfReportDraftState,
): SelfReportUiState = copy(
    drafts = drafts + (key to draft),
)

/**
 * [change] applied to the draft under [key] as it is now, for an answer that arrives after a wait
 * (the pioneer log's hours). A draft that has gone meanwhile (cancelled, sent, or dropped because
 * its report changed) is not brought back.
 */
internal fun SelfReportUiState.withTransformedDraft(
    key: String,
    change: (SelfReportDraftState) -> SelfReportDraftState,
): SelfReportUiState {
    val draft = drafts[key] ?: return this
    return copy(drafts = drafts + (key to change(draft)))
}

internal fun SelfReportUiState.withCancelledEditor(): SelfReportUiState = copy(
    editingKey = null,
    drafts = editingKey?.let { drafts - it } ?: drafts,
)

/**
 * The state once [overview] arrived. A draft is dropped when its month is no longer listed, was
 * recorded in WordPress, or its report changed since it was typed, so an old draft never
 * overwrites what somebody else sent.
 */
internal fun SelfReportUiState.withLoadedOverview(overview: SelfReportOverview): SelfReportUiState {
    val current = overview.people.flatMap { person ->
        person.months.map { selfReportDraftKey(person.participantId, it.year, it.month) to it }
    }.toMap()
    val kept = drafts.filter { (key, draft) ->
        val entry = current[key]
        entry != null && entry.report?.locked != true && entry.report == draft.loaded
    }
    return copy(overview = overview, drafts = kept, editingKey = editingKey?.takeIf { it in kept })
}

internal fun SelfReportUiState.withSubmittedDraftCleared(key: String): SelfReportUiState = copy(
    editingKey = if (editingKey == key) null else editingKey,
    drafts = drafts - key,
)

/**
 * The phone's own family's emergency info (GET/PUT /self-emergency-info). A failed read
 * ([loadError]) and a refused save ([saveError]) are kept apart: a save problem shows in
 * the open editor, a read problem on the card with Try again, and neither hides the other.
 */
data class SelfEmergencyUiState(
    val info: SelfEmergencyInfo? = null,
    val loading: Boolean = true,
    val loadError: String? = null,
    /** WordPress is older than plugin 0.1.213: shown calmly, not as an error. */
    val needsUpdate: Boolean = false,
    val saving: Boolean = false,
    val saveError: String? = null,
    val message: String? = null,
    val savedCount: Int = 0,
    /** Opened by the Overview's card (or its notification), so it stands over the Overview; else over More. */
    val overOverview: Boolean = false,
    /** Each save sent from the open form: its answer can be lost, and then WordPress has it all the same. */
    val sent: List<PublisherEmergencyPayload> = emptyList(),
) {
    /** Editing opens only on a record read successfully that this phone may change. */
    val canEdit: Boolean
        get() = info?.canEdit == true && !loading && !needsUpdate
}

internal const val SELF_EMERGENCY_UPDATE_MESSAGE =
    "Your congregation's WordPress needs an update for this. Ask an administrator to update the plugin."
internal const val SELF_EMERGENCY_NOT_PRIMARY_MESSAGE =
    "Only your family's primary contact can see and change this."
internal const val SELF_EMERGENCY_NO_FAMILY_MESSAGE =
    "Ask your group overseer to add your family first."
internal const val SELF_EMERGENCY_SAVED_MESSAGE = "Emergency info saved."
internal const val SELF_EMERGENCY_CONFIRMED_MESSAGE = "Thank you. Your family's emergency info is up to date."

// A change WordPress refused because the record has moved on: what it holds now shows already.
internal const val SELF_EMERGENCY_CHANGED_MESSAGE =
    "The saved details have changed meanwhile. Check them, enter again what is missing, and save."
internal const val SELF_EMERGENCY_CONFIRM_CHANGED_MESSAGE = "The saved details have changed meanwhile. Check them again."
internal const val SELF_EMERGENCY_TRY_AGAIN_MESSAGE = "Nothing was saved yet. Try again."

/** A plugin without the route (before 0.1.212) or without its 0.1.213 answer. */
internal fun Throwable.selfEmergencyNeedsUpdate(): Boolean =
    isMissingRoute() || this is SelfEmergencyInfoOutdatedException

/** What the card shows after a read of the family's record. */
internal fun selfEmergencyAfterLoad(
    shown: SelfEmergencyUiState,
    result: Result<SelfEmergencyInfo>,
    readable: (Throwable) -> String,
): SelfEmergencyUiState = result.fold(
    onSuccess = { shown.copy(info = it, loading = false, loadError = null, needsUpdate = false) },
    onFailure = { failure ->
        if (failure.selfEmergencyNeedsUpdate()) {
            shown.copy(info = null, loading = false, loadError = null, needsUpdate = true)
        } else {
            shown.copy(loading = false, loadError = readable(failure))
        }
    },
)

/**
 * A refused save, or a refused "Still up to date": the server's own message (not primary, no
 * family, changed meanwhile, no record any more), and whether the record is read again so what
 * shows is current. Each of those means the shown record or the right to change it is out of date.
 */
internal fun selfEmergencySaveFailure(failure: Throwable, readable: (Throwable) -> String): Pair<String, Boolean> {
    if (failure.selfEmergencyNeedsUpdate()) return SELF_EMERGENCY_UPDATE_MESSAGE to true
    val code = (failure as? ApiException)?.errorCode()
    val reload = code in setOf("stale_row", "emergency_not_primary", "emergency_no_family", "emergency_record_missing")
    return readable(failure) to reload
}

/** Whether [other] holds the same details of the same family, so that only its version can differ. */
internal fun SelfEmergencyInfo.saysTheSameAs(other: SelfEmergencyInfo): Boolean =
    familyId == other.familyId && payload == other.payload

private fun Throwable.isStaleRow(): Boolean = (this as? ApiException)?.errorCode() == "stale_row"

/** What came of a change to the family's record, and, when it was refused as out of date, the record read again. */
internal data class SelfEmergencyChange<T>(val result: Result<T>, val reread: Result<SelfEmergencyInfo>? = null)

/** The details as WordPress keeps them: email addresses in small letters. */
internal fun PublisherEmergencyPayload.asKept(): PublisherEmergencyPayload =
    copy(contactEmail = contactEmail?.lowercase(), emergencyContactEmail = emergencyContactEmail?.lowercase())

/**
 * Sends a change to the family's record ([send]) with the version of the one [shown]. A refusal
 * that says the record moved on (changed meanwhile, no longer the primary contact, no family)
 * reads it again, so a next try sends its new version. When that holds the same details, somebody
 * only tapped "Still up to date", or the answer to the person's own tap was lost; when it holds
 * what this phone [sent] itself, the answer to that save was. Nothing stands against the change
 * then, so it goes once more by itself, unless the record was closed meanwhile.
 */
internal suspend fun <T> changeSelfEmergency(
    shown: SelfEmergencyInfo,
    send: suspend (version: String?) -> Result<T>,
    read: suspend () -> Result<SelfEmergencyInfo>,
    stillOpen: () -> Boolean,
    sent: List<PublisherEmergencyPayload> = emptyList(),
): SelfEmergencyChange<T> {
    val first = send(shown.updatedAt)
    val failure = first.exceptionOrNull() ?: return SelfEmergencyChange(first)
    val (_, movedOn) = selfEmergencySaveFailure(failure) { "" }
    if (!movedOn) return SelfEmergencyChange(first)
    val reread = read()
    val now = reread.getOrNull()?.takeIf { info ->
        info.saysTheSameAs(shown) || sent.any { info.saysTheSameAs(shown.copy(payload = it.asKept())) }
    }
    if (!failure.isStaleRow() || now == null || !stillOpen()) return SelfEmergencyChange(first, reread)
    val second = send(now.updatedAt)
    // Refused again: under what was typed since that save, the form keeps the record it started from.
    return SelfEmergencyChange(second, reread.takeIf { second.isFailure && now.saysTheSameAs(shown) })
}

/**
 * Why the change was refused, or null. "Refresh and try again", as WordPress says it, has been done
 * by then, so the person is told what they see now: other details than [shown] ([changed]), or the same.
 */
internal fun SelfEmergencyChange<*>.refusal(
    shown: SelfEmergencyInfo,
    changed: String,
    readable: (Throwable) -> String,
): String? {
    val failure = result.exceptionOrNull() ?: return null
    if (!failure.isStaleRow()) return selfEmergencySaveFailure(failure, readable).first
    val now = reread?.getOrNull()
    return if (now == null || now.saysTheSameAs(shown)) SELF_EMERGENCY_TRY_AGAIN_MESSAGE else changed
}

/**
 * After "Still up to date": the record is the same, and [version] is what WordPress calls it now. The
 * next save has to send that one, or WordPress takes it for a change over somebody else's.
 */
internal fun SelfEmergencyUiState.afterConfirm(version: String?, refusal: String?): SelfEmergencyUiState = copy(
    info = if (version == null) info else info?.copy(updatedAt = version),
    saving = false,
    saveError = refusal,
    message = SELF_EMERGENCY_CONFIRMED_MESSAGE.takeIf { version != null },
)

/** GET /me's [answer]; one from before the family saved or confirmed its record here still asks for it. */
internal fun profileAfterEmergencyAnswer(answer: DeviceProfile?, answeredSince: Boolean): DeviceProfile? =
    if (answeredSince) answer?.copy(emergencyInfoRequest = null) else answer


/** Outlines, speakers, away talks, auto-fill, and import for the public talk overseer. */
data class PublicTalkProgrammeUiState(
    val loading: Boolean = true,
    val saving: Boolean = false,
    val error: String? = null,
    /** Error from the last save/delete/preview/import action, shown inside open dialogs. */
    val mutationError: String? = null,
    /** Increments after each saved/deleted change so open editor dialogs close only on success. */
    val mutationSuccessCount: Int = 0,
    val programme: PublicTalkProgramme? = null,
    val preview: AutoFillPreview? = null,
    val importResult: TalkImportResult? = null,
)

/** An approved speaker's own outline suggestion. */
data class OwnOutlineSuggestionUiState(
    val loading: Boolean = true,
    val saving: Boolean = false,
    val error: String? = null,
    val outlines: OwnPublicTalkOutlines? = null,
)

/** The talk schedule export: preparing the PDF, or why it could not be shared. */
data class PublicTalkExportUiState(
    val busy: Boolean = false,
    val error: String? = null,
)

/** The S-13 territory record export: preparing the PDF, or why it could not be shared. */
data class TerritoryRecordUiState(
    val busy: Boolean = false,
    val error: String? = null,
)

/** "service year 2030", as the S-13 names one service year (WordPress sets the month it starts). */
internal fun territoryRecordPeriodLabel(serviceYear: Int): String = "service year $serviceYear"

internal const val TERRITORY_SERVANT_LOST_MESSAGE = "This phone can no longer manage territories."

internal const val TERRITORY_SERVANT_CHANGED_NOTICE = "Something changed, so the list was refreshed."

internal const val TERRITORY_SERVANT_NOT_REFRESHED_NOTE =
    "The list could not be refreshed, so pull down to see who has each card now."

internal const val TERRITORY_RECORD_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to share the S-13 territory record from this app."

internal const val TERRITORY_RECORD_TOO_LARGE_MESSAGE =
    "This S-13 territory record is too long to make on a phone. Make it in WordPress."

internal const val TERRITORY_RECORD_TIMEOUT_MESSAGE =
    "WordPress is taking too long to prepare the S-13 territory record. Wait a minute and try again."

/** What a refused territory servant action means for the screen. */
internal enum class TerritoryServantFailure {
    /** WordPress no longer counts this phone as a territory servant's: the tools close. */
    NOT_SERVANT,

    /** The card or request changed meanwhile (given out, returned or decided elsewhere): the list reloads. */
    CHANGED,

    /** Anything else, shown as usual. */
    OTHER,
}

internal fun territoryServantFailure(error: Throwable): TerritoryServantFailure = when {
    error is ApiException && error.status == 403 && error.errorCode() == "territory_servant_required" ->
        TerritoryServantFailure.NOT_SERVANT
    error is ApiException && error.status == 409 -> TerritoryServantFailure.CHANGED
    else -> TerritoryServantFailure.OTHER
}

/**
 * The territory servant's tools after a full load ([shown] is what the screen has now). They are
 * extra, like the hall cleaning plan, and never fail the load. Only WordPress takes them away:
 * an answer that says this is not a territory servant's phone (a 200 saying so, or a 403
 * territory_servant_required), or an older plugin without the route. Anything else (offline, a
 * timeout, the request limit, a server error, an answer that could not be read) keeps what is
 * shown until a later load works. A load that started before a servant change or reload
 * ([changedMeanwhile]) keeps the newer state as well: its answer may be older than what is shown.
 * WordPress checks the tick again on every servant request, so keeping the tools grants nothing.
 */
internal fun territoryServantAfterLoad(
    shown: TerritoryServantState?,
    result: Result<TerritoryServantState?>?,
    changedMeanwhile: Boolean = false,
): TerritoryServantState? {
    // A schedule edit's reload doesn't ask again.
    if (result == null || changedMeanwhile) return shown
    val failure = result.exceptionOrNull() ?: return result.getOrNull()
    return when {
        failure.isMissingRoute() -> null
        territoryServantFailure(failure) == TerritoryServantFailure.NOT_SERVANT -> null
        else -> shown
    }
}

/**
 * The publisher's own cards after a load: a refusal or an older plugin takes them away, and
 * any other failure, or a load that could not ask, keeps what is shown. A load that started
 * before a return or request ([changedMeanwhile]) keeps what is shown as well: its answer may
 * be older, and would put a returned card back.
 */
internal fun personalTerritoriesAfterLoad(
    shown: PersonalTerritoriesState?,
    result: Result<PersonalTerritoriesState?>?,
    changedMeanwhile: Boolean = false,
): PersonalTerritoriesState? {
    if (result == null || changedMeanwhile) return shown
    val failure = result.exceptionOrNull() ?: return result.getOrNull()
    return if (failure is ApiException && (failure.status == 403 || failure.status == 404)) null else shown
}

/**
 * True when WordPress refused a publisher's own return or request because the list on screen
 * is out of date (the card is already back, a request is already waiting, own cards are off).
 */
internal fun personalTerritoryRefused(error: Throwable?): Boolean =
    error is ApiException && (error.status == 403 || error.status == 404 || error.status == 409)

/** What a refused return says, or null to use WordPress's own words. */
internal fun personalTerritoryReturnRefusal(error: Throwable?): String? =
    if (error is ApiException && error.status == 404) "This card is no longer checked out to you." else null

/** What a refused request says, or null to use WordPress's own words. */
internal fun personalTerritoryRequestRefusal(error: Throwable?): String? =
    if (error is ApiException && error.status == 409 && error.errorCode() == "request_exists") {
        "A request from you is already waiting for an answer."
    } else {
        null
    }

/** True when the open card ([openId]) was one of the publisher's own cards and [next] no longer has it. */
internal fun personalTerritoryDetailLeft(
    shown: PersonalTerritoriesState?,
    next: PersonalTerritoriesState?,
    openId: String?,
): Boolean = openId != null &&
    shown?.cards?.any { it.territoryId == openId } == true &&
    next?.cards?.any { it.territoryId == openId } != true

/** [said], and whether the list on screen is now WordPress's. */
internal fun personalTerritoryRefusalMessage(said: String, refreshed: Boolean): String =
    if (refreshed) "$said $PERSONAL_TERRITORIES_REFRESHED_NOTE" else "$said $PERSONAL_TERRITORIES_NOT_REFRESHED_NOTE"

internal const val PERSONAL_TERRITORIES_REFRESHED_NOTE = "Your territories were refreshed."

internal const val PERSONAL_TERRITORIES_NOT_REFRESHED_NOTE =
    "Your territories could not be refreshed, so pull down to see them as they are now."

internal const val PERSONAL_TERRITORY_GONE_NOTICE =
    "That territory card is no longer checked out to you. $PERSONAL_TERRITORIES_REFRESHED_NOTE"

/**
 * The hall cleaning plan after a load ([shown] is what the screen has now). It is extra: a
 * failure keeps the last plan, and an older plugin without the route has none.
 */
internal fun hallDutiesAfterLoad(shown: HallDutyPlan?, result: Result<HallDutyPlan>?): HallDutyPlan? = when {
    result == null -> shown
    result.isSuccess -> result.getOrNull()
    result.exceptionOrNull()?.isMissingRoute() == true -> null
    else -> shown
}

/**
 * The phone's own reports after a full load ([shown] is what the screen has now).
 * A load reads them so the Overview knows whether WordPress says a report is due.
 * Like the hall plan they are extra: a failure keeps what is shown without an
 * error, and a report being sent keeps its state until WordPress answers it.
 */
internal fun selfReportsAfterLoad(
    shown: SelfReportUiState?,
    result: Result<SelfReportOverview>?,
    permitted: Boolean,
): SelfReportUiState? = when {
    !permitted -> null
    result == null || shown?.saving == true -> shown
    // Through withLoadedOverview, as the page's own read: a draft typed over a report that has
    // changed since is dropped here too, never sent over what somebody else recorded.
    result.isSuccess -> result.getOrNull()?.let { overview ->
        (shown ?: SelfReportUiState()).withLoadedOverview(overview).copy(loading = false, error = null)
    } ?: shown
    else -> shown
}

/** Like [reportShareFailureMessage], in the S-13's own words; null leaves it to the usual message. */
internal fun territoryRecordFailureMessage(failure: Throwable): String? = when {
    failure.isMissingRoute() -> TERRITORY_RECORD_UPDATE_MESSAGE
    failure is ApiException && failure.status == 413 && failure.code == "record_too_large" ->
        TERRITORY_RECORD_TOO_LARGE_MESSAGE
    failure is java.net.SocketTimeoutException -> TERRITORY_RECORD_TIMEOUT_MESSAGE
    else -> reportShareFailureMessage(failure)
}

/** "December 2026", or "December 2026 – February 2027" for several months, as the PDF names them. */
internal fun publicTalkSchedulePeriodLabel(
    month: Int,
    year: Int,
    months: Int,
    locale: java.util.Locale = java.util.Locale.getDefault(),
): String {
    val first = YearMonth.of(year, month)
    val last = first.plusMonths((months - 1).coerceAtLeast(0).toLong())
    val format = DateTimeFormatter.ofPattern("MMMM uuuu", locale)
    return if (last == first) first.format(format) else "${first.format(format)} – ${last.format(format)}"
}

/**
 * WordPress's own sentence when it did not make a slip because the part has changed since the schedule
 * was read (409): it says what to do, which the app's words for that status do not. Null for the rest.
 */
internal fun studentSlipRefusal(error: Throwable): String? =
    (error as? ApiException)?.takeIf { it.status == 409 && it.code.startsWith("clm_") }?.message

/**
 * No app on the phone takes the staged file. For a notice's file its own window says so too: that
 * window is in front of the message on the screen.
 */
internal fun AppUiState.withoutAppForPdf(): AppUiState {
    val share = pdfShare ?: return this
    val message = if (share.openAs != null) NOTICE_FILE_NO_APP_MESSAGE else REPORT_PDF_NO_APP_MESSAGE
    return copy(
        pdfShare = null,
        error = message,
        noticeFileError = share.noticeId?.let { NoticeFileError(it, message) } ?: noticeFileError,
    )
}

/** A staged PDF the share sheet can read: only a content link and labels, never the bytes. */
data class PdfShare(
    val uri: String,
    val fileName: String,
    val periodLabel: String,
    /** The subject an email app fills in; the field-service report unless set. */
    val subject: String = "Field service report, $periodLabel",
    /** The share sheet's title. */
    val chooserTitle: String = "Share field-service report",
    /** The type of a notice's file, which opens in another app; null shares the file instead. */
    val openAs: String? = null,
    /** The notice the file belongs to, so that its window says why the file did not open. */
    val noticeId: String? = null,
    /** A field-service report PDF, which goes when the phone may no longer see the group reports. */
    val fieldServiceReport: Boolean = false,
)

internal const val REPORT_PDF_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to share report PDFs from this app."

internal const val REPORT_PDF_TIMEOUT_MESSAGE =
    "WordPress is taking too long to prepare the report. Wait a minute and try again, or share one group at a time."

/**
 * What to tell the person when a report PDF could not be prepared, for the failures that
 * have a better answer than the generic one; null leaves it to the usual message.
 */
internal fun reportShareFailureMessage(failure: Throwable): String? = when {
    failure.isMissingRoute() -> REPORT_PDF_UPDATE_MESSAGE
    // Not "check your connection": the server answered the connection, it was just slow.
    failure is java.net.SocketTimeoutException -> REPORT_PDF_TIMEOUT_MESSAGE
    failure is ApiException && failure.status == 429 && failure.code == "rate_limited" -> failure.message
    else -> null
}

internal const val PUBLIC_TALK_EXPORT_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to share the public talk schedule from this app."

internal const val PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE =
    "WordPress is taking too long to prepare the schedule. Wait a minute and try again."

/** Only one PDF is prepared at a time: they share the folder the share sheet reads from. */
internal const val PDF_ALREADY_PREPARING_MESSAGE =
    "Another file is still being prepared. Try again when it is ready."

/** Like [reportShareFailureMessage], in the talk schedule's own words; null leaves it to the usual message. */
internal fun publicTalkExportFailureMessage(failure: Throwable): String? = when {
    failure.isMissingRoute() -> PUBLIC_TALK_EXPORT_UPDATE_MESSAGE
    failure is java.net.SocketTimeoutException -> PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE
    else -> reportShareFailureMessage(failure)
}

/**
 * Why the field service meetings PDF could not be prepared, in the Export dialog: an older
 * plugin, a slow server, this phone's PDF allowance, WordPress's own sentence for a period it
 * refuses (one that is already past), then the screen's own wording for a refusal; null leaves
 * it to the usual message.
 */
internal fun fieldServiceMeetingsPdfFailureMessage(failure: Throwable): String? = when {
    failure.isMissingRoute() -> FIELD_SERVICE_MEETINGS_PDF_UPDATE_MESSAGE
    failure is java.net.SocketTimeoutException -> PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE
    failure is ApiException && failure.status == 429 && failure.errorCode() == "rate_limited" -> failure.message
    // The usual message for this code says only that the request could not be completed.
    failure is ApiException && failure.status == 400 && failure.errorCode() == "invalid_period" && failure.message.isNotBlank() ->
        failure.message
    else -> fieldServiceMeetingProblem(failure)
}

internal const val NOTICE_FILE_NO_APP_MESSAGE =
    "No app on this phone can open that file. Install one that can, such as a PDF reader, and try again."

internal const val REPORT_PDF_NO_APP_MESSAGE =
    "No app on this phone can send a PDF. Install one that can, such as WhatsApp or an email app, and try again."

internal const val EMERGENCY_CONTACTS_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to see contacts in this app."

internal const val MESSAGES_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to use the notice board."

internal const val CONNECT_LINKS_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to send connect links."

internal const val APP_CONNECTIONS_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to see app connections here. " +
        "WordPress lists them on its Mobile App page."

internal const val APP_CONNECTIONS_FORBIDDEN_MESSAGE =
    "WordPress doesn’t let this phone’s account manage app connections."

/** Whether a refusal means the list shown must go: an older plugin, or WordPress said no. */
internal fun connectionsWithdrawn(error: Throwable): Boolean =
    error.isMissingRoute() || (error is ApiException && error.status == 403)

/**
 * Whether an answer may still be shown when it arrives: the connection that asked is still the
 * one connected, and an administrator phone still has its screen lock (and key).
 */
internal fun connectedAnswerStillWanted(askedBy: String, connectedNow: String?, accessBlocked: Boolean): Boolean =
    connectedNow == askedBy && !accessBlocked

/** Why WordPress refused to disconnect a connection. */
internal enum class ConnectionRevokeRefusal {
    /** The account may no longer manage any app connections: the list goes too. */
    ACCOUNT,

    /** Only that connection: gone meanwhile, or no longer this account's. The list reloads. */
    THIS_CONNECTION,
}

/**
 * Tells the two refusals apart by asking for the list again after a refused revoke: if WordPress
 * refuses the list as well ([relistFailure] withdraws it), the whole account was refused.
 */
internal fun connectionRevokeRefusal(relistFailure: Throwable?): ConnectionRevokeRefusal =
    if (relistFailure != null && connectionsWithdrawn(relistFailure)) {
        ConnectionRevokeRefusal.ACCOUNT
    } else {
        ConnectionRevokeRefusal.THIS_CONNECTION
    }

/**
 * Keeps More > Requests' answers in order with this phone's own Mark handled. An answer asked
 * for before a notice was marked handled still lists that notice as open, so it is not shown
 * and the list is asked for again. A refresh asked for while one runs for the same connection
 * runs after it, instead of being dropped. One for another connection (the phone was paired
 * again meanwhile) starts at once: the old connection's answer is dropped anyway. Used on the
 * main thread only.
 */
internal class RequestsRefreshOrder {
    /** One refresh: the connection that asked, and how many notices it had marked handled then. */
    class Ticket internal constructor(internal val connection: String, internal val marks: Int)

    /** What to do with a refresh's answer. */
    data class Outcome(val show: Boolean, val again: Boolean)

    private var marks = 0
    private var running: Ticket? = null
    private var queued = false

    /**
     * A ticket for a refresh by [connection] to start now, or null when one for that connection
     * is running (it runs again after).
     */
    fun begin(connection: String): Ticket? {
        if (running?.connection == connection) {
            queued = true
            return null
        }
        queued = false
        return Ticket(connection, marks).also { running = it }
    }

    /** A notice was marked handled from this phone. */
    fun markedHandled() {
        marks++
    }

    /** The refresh with [ticket] has its answer; null when a newer connection's took its place. */
    fun finish(ticket: Ticket): Outcome? {
        if (running !== ticket) return null
        val current = ticket.marks == marks
        running = null
        return Outcome(show = current, again = queued || !current).also { queued = false }
    }

    /**
     * The refresh with [ticket] ended without an answer to show (disconnected, locked or
     * cancelled): one asked for after it goes with it. A newer connection's carries on.
     */
    fun abandon(ticket: Ticket) {
        if (running !== ticket) return
        running = null
        queued = false
    }
}

/**
 * Numbers the reads of the schedule as they are sent. A longer load may still wait for its other
 * answers when a choice is saved and the schedule read again: what it then brings is older than
 * what is shown, and is not taken. Used on the main thread only.
 */
internal class ScheduleReadOrder {
    /** The read sent last. */
    var sent = 0L
        private set

    /** The read whose answer is shown; 0 while none is. */
    var shown = 0L
        private set

    fun send(): Long = ++sent

    /** One sent after [read] is shown. */
    fun isOlder(read: Long): Boolean = read < shown

    fun show(read: Long) {
        shown = maxOf(shown, read)
    }
}

/**
 * More > Requests once a refresh has its answer. One [RequestsRefreshOrder] says not to show
 * (asked for before a notice was marked handled here) only stops the spinner: the refresh asked
 * for again starts it again if it can run, so it never spins with nothing running.
 */
internal fun AppUiState.withRequestsAnswer(
    outcome: RequestsRefreshOrder.Outcome,
    answer: Result<PublisherRequests>,
    describe: (Throwable) -> String,
): AppUiState {
    if (!outcome.show) return copy(requestsBusy = false)
    val requests = answer.getOrNull()
    val failure = answer.exceptionOrNull()
    val olderPlugin = failure?.isMissingRoute() == true
    return copy(
        requestsBusy = false,
        publisherRequests = requests
            ?: publisherRequests.takeUnless { olderPlugin || (failure as? ApiException)?.status == 403 },
        requestsHistoryUnavailable = olderPlugin || (requests == null && requestsHistoryUnavailable),
        schedule = requests?.let { loaded -> schedule?.copy(publisherNotices = loaded.open) } ?: schedule,
        // An older plugin still shows the open notices the schedule brought.
        error = failure?.takeUnless { olderPlugin }?.let(describe),
    )
}

/**
 * More > Connect while its connect links load. Their failure has its own place on the screen,
 * so the app's banner (an error the load has just shown, say) is left as it is.
 */
internal fun AppUiState.loadingConnectLinks(): AppUiState = copy(connectLinkBusy = true, connectLinksError = null)

/** More > Connect once its connect links answered: a failure keeps any links shown and says why. */
internal fun AppUiState.withConnectLinksAnswer(
    answer: Result<ConnectLinkOverview>,
    describe: (Throwable) -> String,
): AppUiState = copy(
    connectLinkBusy = false,
    connectLinks = answer.getOrNull() ?: connectLinks,
    connectLinksError = answer.exceptionOrNull()?.let(describe),
)

/**
 * Connect was opened before WordPress said this is the Coordinator's or Secretary's phone (the
 * profile loads with the rest), so its connect links were not asked for. They are once it says,
 * by the load. After a failure they wait for Connect to be pulled down or opened again, so a
 * load doesn't ask again each time.
 */
internal fun AppUiState.connectLinksStillToLoad(): Boolean =
    tab == AppTab.CONNECT && canManageConnectLinks() && connectLinks == null && !connectLinkBusy &&
        connectLinksError == null

/**
 * Whether this phone may offer a code for the iPhone/iPad web app: the Coordinator's or
 * Secretary's phone, on a site WordPress says can serve the web app (plugin 0.1.230). An older
 * plugin never says so, so it is never sent a code request.
 */
internal fun AppUiState.canCreateWebCodes(): Boolean = canManageConnectLinks() && connectLinks?.webCodes == true

/**
 * Whether a link or code for [participantId] may be asked for: not for someone WordPress listed as
 * unavailable to this phone (another administrator, on a phone that isn't the Coordinator's).
 * WordPress refuses such a request whatever the phone sends; this only keeps it from being sent.
 */
internal fun AppUiState.mayConnect(participantId: String): Boolean =
    connectLinks?.people?.firstOrNull { it.id == participantId }?.available != false

/**
 * Whether a new link names the device (clientType "android"): to a plugin whose list says
 * webCodes, true or false (0.1.230 and later), which then decides from the person whether it is
 * a publisher's or an administrator's. An older plugin refuses the key, so it never gets it.
 */
internal fun AppUiState.connectNamesDevice(): Boolean = connectLinks?.decidesKind == true

/** More > Connect while a link or code is made: the one made before is forgotten, as only one shows. */
internal fun AppUiState.creatingConnect(): AppUiState =
    copy(connectLinkBusy = true, error = null, notice = null, createdConnectLink = null, createdWebCode = null)

/**
 * Whether More > Connect reads its list again once a link or code was asked for: when one was
 * made, and when WordPress made one this phone wouldn't show, so the list says what became of it.
 * Also when WordPress refused because the list is out of date: the person is now another
 * administrator (who then shows as unavailable), or the plugin was updated since the list loaded
 * (which then says it decides the kind, so the next request names the device).
 */
internal fun connectListChangedBy(created: Result<*>): Boolean {
    val failure = created.exceptionOrNull() ?: return true
    return failure is ConnectLinkNotShownException ||
        failure.isConnectAdministratorForbidden() ||
        failure.isAdministratorNeedsDevice()
}

/**
 * More > Connect once a link was asked for. [overview] is the list read again after it
 * ([connectListChangedBy]), null when it wasn't read.
 */
internal fun AppUiState.withConnectLinkAnswer(
    created: Result<CreatedConnectLink>,
    overview: ConnectLinkOverview?,
    describe: (Throwable) -> String,
): AppUiState = copy(
    connectLinkBusy = false,
    createdConnectLink = created.getOrNull(),
    connectLinks = overview ?: connectLinks,
    connectLinksError = connectLinksError.takeIf { overview == null },
    error = created.exceptionOrNull()?.let(describe),
)

/**
 * More > Connect once a code for the iPhone/iPad web app was asked for. [overview] is the list
 * read again after a code was made ([connectListChangedBy]), null when it wasn't read. If
 * WordPress said the site can't serve the web app (any more), codes are no longer offered until
 * the list says they are.
 */
internal fun AppUiState.withWebCodeAnswer(
    created: Result<CreatedWebCode>,
    overview: ConnectLinkOverview?,
    describe: (Throwable) -> String,
): AppUiState {
    val failure = created.exceptionOrNull()
    return copy(
        connectLinkBusy = false,
        createdWebCode = created.getOrNull(),
        connectLinks = overview ?: connectLinks?.let { if (failure.isWebAppUnavailable()) it.copy(webCodes = false) else it },
        connectLinksError = connectLinksError.takeIf { overview == null },
        error = failure?.let(describe),
    )
}

/**
 * WordPress's 409 when the site can't serve the iPhone/iPad web app (plugin 0.1.230). Its REST
 * answer puts "clm_" before each code, so the connect refusals here are read without it
 * ([errorCode]).
 */
internal const val WEB_APP_UNAVAILABLE_CODE = "participant_web_configuration_required"

internal fun Throwable?.isWebAppUnavailable(): Boolean =
    this is ApiException && status == 409 && errorCode() == WEB_APP_UNAVAILABLE_CODE

internal const val WEB_CODES_UNAVAILABLE_MESSAGE =
    "This site isn’t set up for the iPhone and iPad web app, so no code was made. " +
        "In WordPress, the site needs HTTPS and a permalink setting other than Plain."

internal const val CONNECT_LINKS_UNAVAILABLE_MESSAGE =
    "This site isn’t set up for connect links, so no link was made. " +
        "In WordPress, the site needs HTTPS and a permalink setting other than Plain."

internal const val CONNECT_FORBIDDEN_MESSAGE =
    "WordPress didn’t allow it. Only the Coordinator or the Secretary can manage connect links and codes, " +
        "for publishers their account looks after."

internal const val CONNECT_RATE_LIMITED_MESSAGE =
    "Nothing new was made. If you have 50 links and codes waiting to be used, revoke some you no longer need. " +
        "Otherwise wait a few minutes, then try again."

internal const val CONNECT_PERSON_GONE_MESSAGE =
    "That publisher is no longer listed as active, so nothing was made. Pull down to load the list again."

/**
 * WordPress's 403 when a phone that isn't the exact Coordinator's names another person whose link
 * or code would be an administrator's (plugin 0.1.230). Nothing is made.
 */
internal const val CONNECT_ADMINISTRATOR_FORBIDDEN_CODE = "connect_administrator_forbidden"

internal fun Throwable?.isConnectAdministratorForbidden(): Boolean =
    this is ApiException && status == 403 && errorCode() == CONNECT_ADMINISTRATOR_FORBIDDEN_CODE

/** As WordPress words it beside such a person in the list. */
internal const val CONNECT_ADMINISTRATOR_ONLY_COORDINATOR = "Only the Coordinator can connect another administrator’s app."

internal const val CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE = "Nothing was made. $CONNECT_ADMINISTRATOR_ONLY_COORDINATOR"

/**
 * WordPress's refusal when a link for someone whose link would be an administrator's is asked for
 * without naming the device, as apps before 0.64.0 ask (plugin 0.1.230). This app names it once the
 * list says the plugin decides the kind, so the list loaded before WordPress was updated.
 *
 * The contract answers it with 426, which every build in Google Play shows as "update the app"
 * (any 409 would read as a schedule change). It is read with 409 too, as WordPress answered while
 * plugin 0.1.230 was being built.
 */
internal const val ADMINISTRATOR_NEEDS_NEW_APP_CODE = "administrator_needs_new_app"

internal fun Throwable?.isAdministratorNeedsDevice(): Boolean =
    this is ApiException && (status == 409 || status == 426) && errorCode() == ADMINISTRATOR_NEEDS_NEW_APP_CODE

internal const val CONNECT_LIST_OUTDATED_MESSAGE =
    "WordPress was updated since the list loaded, so nothing was made. Try again."

/**
 * "link" or "code", as cards, warnings and notices name a connect link or a web app code, and
 * "administrator link" or "administrator code" for an administrator's ([kind]).
 */
internal fun connectNoun(clientType: ConnectClientType, kind: ConnectKind = ConnectKind.PUBLISHER): String {
    val noun = if (clientType == ConnectClientType.WEB) "code" else "link"
    return if (kind == ConnectKind.ADMINISTRATOR) "administrator $noun" else noun
}

/**
 * Why WordPress made no link or code, in its own words where its answer has some here; null for
 * the app's usual ones. The same route makes both, so most refusals read the same.
 */
internal fun connectCreateFailureMessage(error: Throwable): String? {
    if (error !is ApiException) return null
    return when {
        error.isMissingRoute() -> CONNECT_LINKS_UPDATE_MESSAGE
        error.isWebAppUnavailable() -> WEB_CODES_UNAVAILABLE_MESSAGE
        error.isAdministratorNeedsDevice() -> CONNECT_LIST_OUTDATED_MESSAGE
        error.status == 409 && error.errorCode() == "mobile_connection_configuration_required" -> CONNECT_LINKS_UNAVAILABLE_MESSAGE
        error.isConnectAdministratorForbidden() -> CONNECT_ADMINISTRATOR_FORBIDDEN_MESSAGE
        error.status == 403 -> CONNECT_FORBIDDEN_MESSAGE
        error.isRateLimited() -> CONNECT_RATE_LIMITED_MESSAGE
        error.status == 404 && error.errorCode() == "not_found" -> CONNECT_PERSON_GONE_MESSAGE
        else -> null
    }
}

/**
 * Why WordPress didn't revoke a link or code ([clientType], an administrator's by [kind]), where
 * its answer has words here; null otherwise.
 */
internal fun connectRevokeFailureMessage(
    error: Throwable,
    clientType: ConnectClientType,
    kind: ConnectKind = ConnectKind.PUBLISHER,
): String? {
    if (error !is ApiException) return null
    val noun = connectNoun(clientType, kind)
    return when {
        error.isMissingRoute() -> CONNECT_LINKS_UPDATE_MESSAGE
        error.status == 409 && error.errorCode() == "connect_link_used" ->
            "This $noun was already used, so it can’t be revoked. To sign that " +
                (if (clientType == ConnectClientType.WEB) "web app" else "phone") + " out, disconnect it under App connections."
        error.status == 404 && error.errorCode() == "not_found" -> "This $noun is gone already, so there’s nothing to revoke."
        error.status == 403 -> CONNECT_FORBIDDEN_MESSAGE
        else -> null
    }
}

/** The banner once a link or code ([clientType], an administrator's by [kind]) is revoked. */
internal fun connectRevokedNotice(clientType: ConnectClientType, kind: ConnectKind = ConnectKind.PUBLISHER): String =
    "${connectNoun(clientType, kind).replaceFirstChar(Char::titlecase)} revoked. It no longer works."

/**
 * Who a connection is for, as its cards and warnings name it and as WordPress's Mobile App page
 * does: an administrator connection by its account (then its linked publisher), a publisher's
 * by the publisher.
 */
internal fun appConnectionPerson(connection: za.org.congregationassistant.data.AppConnection): String {
    val names = if (connection.administrator) {
        listOf(connection.ownerName, connection.participantName, connection.deviceName)
    } else {
        listOf(connection.participantName, connection.deviceName)
    }
    // A name with nothing visible in it (only zero-width characters, say) can't be read or typed.
    return names.firstNotNullOfOrNull(::visibleText)
        ?: if (connection.administrator) "An administrator" else "A publisher"
}

/**
 * Characters that show nothing and only get in the way of a name on screen: soft hyphens,
 * zero-width spaces, word joiners and invisible operators, direction marks and byte-order marks.
 * Zero-width joiners and non-joiners stay, as they hold emoji sequences together and shape
 * Persian and Indic words.
 */
private val INVISIBLE_WHEN_SHOWN =
    Regex("[\u00AD\u061C\u200B\u200E\u200F\u202A-\u202E\u2060-\u2064\u2066-\u206F\uFEFF]+")

/** Unicode's format characters, joiners included: none of them is read as part of a name. */
internal val FORMAT_CHARACTERS = Regex("\\p{Cf}+")

/**
 * [value] as a name is shown: without the characters in [INVISIBLE_WHEN_SHOWN], trimmed. Null
 * when nothing visible is left, joiners aside.
 */
internal fun visibleText(value: String?): String? {
    val shown = value?.replace(INVISIBLE_WHEN_SHOWN, "")?.trim() ?: return null
    return shown.takeIf { it.replace(FORMAT_CHARACTERS, "").isNotBlank() }
}

/** "phone" or "web app". */
internal fun appConnectionApp(connection: za.org.congregationassistant.data.AppConnection): String =
    if (connection.web) "web app" else "phone"

/**
 * What a disconnected connection needs to connect again. A publisher's Android app can take a
 * connect link. A web app and an administrator connection are told of a one-time code from
 * WordPress, which can always make one; since plugin 0.1.230 the Coordinator's or Secretary's
 * phone can make some of these too (an administrator's only within WordPress's rules).
 */
internal fun appConnectionReconnectHow(connection: za.org.congregationassistant.data.AppConnection): String =
    if (!connection.administrator && !connection.web) {
        "a new connect link or one-time code"
    } else {
        "a new one-time code from WordPress"
    }

/** What the banner says once a connection is revoked. */
internal fun appConnectionRevokedNotice(connection: za.org.congregationassistant.data.AppConnection): String =
    "Disconnected ${appConnectionPerson(connection)}’s ${appConnectionApp(connection)}. " +
        "To use it again they need ${appConnectionReconnectHow(connection)}."

/**
 * Said whoever the link is for: another person, or, since administrators get links too (app 0.64.0),
 * the same person as an administrator, such as a Secretary whose phone is connected as a publisher.
 */
internal const val CONNECT_LINK_WHILE_CONNECTED_MESSAGE =
    "The connect link was not used. To use it on this phone, disconnect the phone in Settings first, then open the link again."

internal const val HALL_WEEK_SAVED_NOTICE = "Hall cleaning saved."

/** The banner once "I can do it after all" took a notice back. */
internal const val NOTICE_TAKEN_BACK_NOTICE = "Done. Your notice is cancelled and the part is still yours."

internal const val PUBLIC_TALK_ADDED_NOTICE = "Public talk added."

internal const val PUBLIC_TALK_DELETED_NOTICE = "Public talk deleted."

internal const val PUBLIC_TALK_DELETE_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to delete talks from this app. You can delete it in WordPress."

internal const val PUBLIC_TALK_ALREADY_DELETED_NOTICE = "This public talk was already deleted."

/**
 * After a refused hospitality offer or withdrawal, whether to load the schedule again:
 * someone offered first (409), or the talk's groups changed so this publisher's group may
 * no longer offer (403 clm_hospitality_group_only), as the iPhone web app does.
 */
internal fun reloadsAfterHospitalityFailure(error: Throwable?): Boolean =
    error is ApiException && (error.status == 409 || (error.status == 403 && error.code == "clm_hospitality_group_only"))

/** After an offer or withdrawal was saved ([error] null) or refused, whether to load the schedule and own assignments again. */
internal fun reloadsAfterHospitality(error: Throwable?): Boolean = error == null || reloadsAfterHospitalityFailure(error)

/**
 * After a refused talk save, whether the schedule is out of date: a group chosen for hospitality is no
 * longer active, or somebody else planned a talk for that date meanwhile.
 */
internal fun reloadsAfterPublicTalkSaveFailure(error: Throwable?): Boolean =
    error is ApiException && (
        (error.status == 400 && error.code == "clm_invalid_hospitality_groups") ||
            (error.status == 409 && error.code == "clm_talk_date_taken")
        )

/**
 * Whether a refused createPublicTalk closes the dialog: the circuit overseer's own talk is there already.
 * Add public talk stays open, so that another date can be chosen for what was typed.
 */
internal fun dismissesPublicTalkCreatorOnFailure(error: Throwable?, forVisit: Boolean): Boolean =
    forVisit && error is ApiException && error.status == 409 && error.code == "clm_talk_date_taken"

internal const val PUBLIC_TALK_DELETE_CHANGED_MESSAGE =
    "This public talk changed after you opened it, so it was kept. Check it, then delete it again if you still want to."

/** What the phone does with WordPress's answer to Delete talk. */
internal enum class PublicTalkDeleteOutcome {
    /** Deleted now: close the editor and reload. */
    DELETED,

    /** Already gone (deleted in WordPress, or this phone's earlier delete whose answer was lost): the same. */
    ALREADY_GONE,

    /** Changed since it was shown and kept: reload, so the editor shows the talk as it is now. */
    CHANGED,

    /** A plugin without the delete route. */
    NEEDS_PLUGIN_UPDATE,

    /** Refused for another reason, or no answer: say so and change nothing. */
    NOT_DELETED,
}

internal fun publicTalkDeleteOutcome(failure: Throwable?): PublicTalkDeleteOutcome = when {
    failure == null -> PublicTalkDeleteOutcome.DELETED
    failure.isMissingRoute() -> PublicTalkDeleteOutcome.NEEDS_PLUGIN_UPDATE
    failure is ApiException && failure.status == 404 && failure.code == "clm_not_found" ->
        PublicTalkDeleteOutcome.ALREADY_GONE
    failure is ApiException && failure.status == 409 && failure.code == "clm_version_conflict" ->
        PublicTalkDeleteOutcome.CHANGED
    else -> PublicTalkDeleteOutcome.NOT_DELETED
}

internal const val SAVED_COPY_CLEARED_NOTICE =
    "Saved copy cleared. A new one is kept the next time the schedule loads."
internal const val MISSING_REPORTS_HIDDEN_NOTICE = "Hidden until next month. You can still see them in More, under Reports."
internal const val SAVED_COPY_OFF_NOTICE = "Saved copy cleared. This phone no longer keeps one."
internal const val DOWNLOADED_MAPS_DELETED_NOTICE = "Downloaded maps deleted from this phone."
internal const val DOWNLOADED_MAPS_BUSY_NOTICE =
    "Maps are still being saved. Delete them when saving has finished."

/** What a restored copy may put on screen: each kind only where nothing fresher is, and only while permitted. */
internal data class SavedCopyRestore(
    val schedule: Schedule?,
    val scheduleSavedAt: String?,
    val assignments: OwnAssignments?,
    val overviewSavedAt: String?,
    /** The schedule the restored assignments are read against: the one on screen, or the restored one. */
    val context: Schedule?,
    /** The phone's own participant id, while no profile has said who the phone is. */
    val participantId: String? = null,
)

/**
 * Plan a saved-copy restore against the state as it is now. The scopes are
 * the latest the phone knows (a profile loaded meanwhile may have narrowed
 * them), and a kind a load has already filled is left alone. Null when
 * nothing is to be shown.
 */
internal fun planSavedCopyRestore(
    state: AppUiState,
    sessionScopes: Collection<String>,
    schedule: Pair<Schedule, String>?,
    assignments: Pair<OwnAssignments, String>?,
    participantId: String? = null,
): SavedCopyRestore? {
    val scopes = state.profile?.scopes ?: sessionScopes
    val restoredSchedule = schedule?.takeIf { state.schedule == null && canViewSchedule(scopes) }
    val restoredAssignments = assignments?.takeIf { state.ownAssignments == null && canViewOwnAssignments(scopes) }
    // A profile that loaded meanwhile already says who this phone is (or that it is nobody's).
    val restoredParticipant = participantId?.trim()?.takeIf {
        it.isNotEmpty() && state.profile == null && canViewSchedule(scopes)
    }
    if (restoredSchedule == null && restoredAssignments == null && restoredParticipant == null) return null
    return SavedCopyRestore(
        schedule = restoredSchedule?.first,
        scheduleSavedAt = restoredSchedule?.second,
        assignments = restoredAssignments?.first,
        overviewSavedAt = restoredAssignments?.second,
        context = state.schedule ?: restoredSchedule?.first,
        participantId = restoredParticipant,
    )
}

/**
 * Whose schedule rows are this phone's own: the profile's participant once /me has
 * answered (none for a phone linked to nobody), else the id saved with the schedule's
 * copy, so a phone that starts offline still marks its rows.
 */
internal fun scheduleOwnParticipantId(state: AppUiState): String? {
    val profile = state.profile
    return if (profile != null) profile.participant.id else state.savedParticipantId
}

/** A saved-copy time after a load: kept only while that kind is still the saved copy and permitted. */
internal fun savedCopyTimeAfterLoad(previous: String?, permitted: Boolean, loaded: Boolean): String? =
    previous.takeIf { permitted && !loaded }

/** The editor opened on a talk, or closed with null: nothing is kept from the talk before. */
internal fun AppUiState.withPublicTalkEditor(talkId: String?): AppUiState =
    copy(editingPublicTalkId = talkId, publicTalkEditError = null, publicTalkPeople = null)

/** Whether who is free on [date] is still asked for: by a new talk, or by the talk open in the editor. */
internal fun AppUiState.wantsPublicTalkPeople(date: String): Boolean =
    addingPublicTalk || schedule?.publicTalks.orEmpty().any { it.id == editingPublicTalkId && it.date == date }

/** Who may give, chair, read and host at a talk on [date], once they have loaded. */
data class PublicTalkPeopleChoices(
    val date: String,
    val people: PublicTalkPeople = PublicTalkPeople(emptyList(), emptyList(), emptyList()),
    val loading: Boolean = true,
    val error: String? = null,
)

internal const val NOTICE_POSTED =
    "Notice posted. Phones get a notification right away, or within about 15 minutes."

internal const val SELF_REPORT_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to send reports from this app."

/**
 * WordPress's own 404 for a route an older plugin does not register, such as
 * reports or schedule history. Every other error keeps its server message.
 */
internal fun Throwable.isMissingRoute(): Boolean =
    this is ApiException && status == 404 && code == "rest_no_route"

data class OfflineMapsUiState(
    val savedCount: Int = 0,
    val saving: Boolean = false,
    val progressDone: Int = 0,
    val progressTotal: Int = 0,
    val message: String? = null,
)

data class TerritoryDetailUiState(
    val territoryId: String,
    val detail: TerritoryCardDetail? = null,
    val mapImage: ByteArray? = null,
    val loading: Boolean = true,
    val error: String? = null,
    /** Set when this is the copy saved on the phone, shown because the server was unreachable. */
    val offlineSavedAt: String? = null,
    /**
     * Why the saved copy is showing (no connection). It belongs to this card only, so it goes
     * when the card closes or another card loads fresh, unlike the app-wide offline message.
     */
    val offlineMessage: String? = null,
)

/** Which of the eight territory write dialogs is open, and what it acts on. */
sealed interface TerritoryDialog {
    data object RequestPersonal : TerritoryDialog
    data object RequestCard : TerritoryDialog
    data class ApproveRequest(val requestId: String) : TerritoryDialog
    data class DeclineRequest(val requestId: String) : TerritoryDialog
    data class CompleteCard(val territoryId: String) : TerritoryDialog
    data class ReturnPersonalCard(val territoryId: String) : TerritoryDialog
    data class GiveOutCard(val territoryId: String) : TerritoryDialog
    data class MarkReturnedCard(val territoryId: String) : TerritoryDialog
}

/** Whether [this] dialog belongs to a card detail screen rather than the portfolio list. */
internal fun TerritoryDialog.isDetailDialog(): Boolean = when (this) {
    is TerritoryDialog.CompleteCard,
    is TerritoryDialog.ReturnPersonalCard,
    is TerritoryDialog.GiveOutCard,
    is TerritoryDialog.MarkReturnedCard,
    -> true
    TerritoryDialog.RequestPersonal,
    TerritoryDialog.RequestCard,
    is TerritoryDialog.ApproveRequest,
    is TerritoryDialog.DeclineRequest,
    -> false
}

/**
 * ViewModel-hosted state for the active territory action dialog.
 * Keeps the dialog open across in-flight writes, recoverable failures, rotation, and
 * background refreshes, closing only on success, explicit dismiss, stale/lost access, or when
 * another screen takes the place of Territories.
 */
data class TerritoryDialogUiState(
    val dialog: TerritoryDialog,
    val saving: Boolean = false,
    val error: String? = null,
)

/**
 * Keeps [territoryDialog] open only while its required access and target remain actionable.
 * Background refreshes of portfolio or personal card lists leave request dialogs open.
 */
internal fun AppUiState.withValidatedTerritoryDialog(): AppUiState {
    val active = territoryDialog ?: return this
    val valid = when (val dialog = active.dialog) {
        TerritoryDialog.RequestPersonal -> personalTerritories != null
        TerritoryDialog.RequestCard -> hasTerritoryRequestScope(this) && territories?.groups?.isNotEmpty() == true
        is TerritoryDialog.ApproveRequest ->
            (territoryServant != null || hasTerritoryManageScope(this)) &&
                (territoryServant?.requests ?: territoryRequests)?.any { it.id == dialog.requestId } == true
        is TerritoryDialog.DeclineRequest ->
            (territoryServant != null || hasTerritoryManageScope(this)) &&
                (territoryServant?.requests ?: territoryRequests)?.any { it.id == dialog.requestId } == true
        is TerritoryDialog.CompleteCard ->
            territoryDetail?.territoryId == dialog.territoryId &&
                territoryDetail.offlineSavedAt == null &&
                hasTerritoryCompleteScope(this) &&
                territoryServant == null
        is TerritoryDialog.ReturnPersonalCard ->
            territoryDetail?.territoryId == dialog.territoryId &&
                territoryDetail.offlineSavedAt == null &&
                personalTerritories?.cards?.any { it.territoryId == dialog.territoryId } == true
        is TerritoryDialog.GiveOutCard ->
            territoryDetail?.territoryId == dialog.territoryId &&
                territoryDetail.offlineSavedAt == null &&
                territoryServant?.cardState(dialog.territoryId)?.issuable == true
        is TerritoryDialog.MarkReturnedCard ->
            territoryDetail?.territoryId == dialog.territoryId &&
                territoryDetail.offlineSavedAt == null &&
                territoryServant?.cardState(dialog.territoryId)?.holder != null
    }
    return if (valid) this else copy(territoryDialog = null)
}

/**
 * Closes [territoryDialog] once Territories is no longer what the person sees: another tab is
 * open, the More list, or the Inbox (which only a publisher's own phone shows). Otherwise it
 * would wait unseen, keep a failed save's message to itself and hold back every other prompt. A
 * save already on its way goes on.
 */
internal fun AppUiState.withoutHiddenTerritoryDialog(): AppUiState {
    if (territoryDialog == null) return this
    return if (activeSurface() == ConnectedSurface.Tab(AppTab.TERRITORIES)) this else copy(territoryDialog = null)
}

/** The family's own emergency info while the person still sees what it opened over: More, or the Overview. */
internal fun AppUiState.shownSelfEmergency(): SelfEmergencyUiState? = selfEmergency?.takeIf { info ->
    if (info.overOverview) activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS) else moreOpen
}

/**
 * Closes the family's emergency info once what it opened over (More, or the Overview) is no longer
 * what the person sees, so the record leaves the phone's memory whichever way they left. A save
 * already on its way keeps it until its answer has come, as closing it does.
 */
internal fun AppUiState.withoutLeftHouseholdEmergency(): AppUiState =
    if (selfEmergency == null || selfEmergency.saving || shownSelfEmergency() != null) this else copy(selfEmergency = null)

/**
 * The family's emergency info once its save was answered. When that failed and the person has left
 * what it was open over, nothing is open to say so, and the app's error message does.
 */
internal fun AppUiState.withSavedHouseholdEmergency(answered: SelfEmergencyUiState): AppUiState {
    val next = copy(selfEmergency = answered)
    return next.copy(error = answered.saveError?.takeIf { next.shownSelfEmergency() == null } ?: error)
}

/**
 * A territory change that failed. Its dialog stays open and says why; once that has closed
 * (another screen was opened meanwhile), the app's error message says it instead.
 */
internal fun AppUiState.withFailedTerritoryWrite(message: String): AppUiState {
    val dialog = territoryDialog ?: return copy(territoryActionSaving = false, error = message)
    return copy(
        territoryActionSaving = false,
        territoryDialog = dialog.copy(saving = false, error = message),
    )
}

/** Remove sensitive preview state after actively zeroing its mutable JPEG buffer. */
internal fun AppUiState.withoutTerritoryDetail(): AppUiState {
    territoryDetail?.mapImage?.fill(0)
    val nextDialog = territoryDialog?.takeUnless { it.dialog.isDetailDialog() }
    return if (territoryDetail == null && nextDialog == territoryDialog) {
        this
    } else {
        copy(territoryDetail = null, territoryDialog = nextDialog)
    }
}

internal fun nextScheduleRevision(current: Long): Long =
    if (current == Long.MAX_VALUE) 0L else current + 1L

internal fun AppUiState.scheduleActionScopes(): List<String> =
    if (adminDataFresh) profile?.scopes ?: session?.scopes.orEmpty() else emptyList()

internal fun AppUiState.effectiveScopes(): List<String> =
    profile?.scopes ?: session?.scopes.orEmpty()

internal fun hasTerritoryRequestScope(state: AppUiState): Boolean =
    TERRITORY_REQUEST_SCOPE in state.effectiveScopes()

internal fun hasTerritoryCompleteScope(state: AppUiState): Boolean =
    TERRITORY_COMPLETE_SCOPE in state.effectiveScopes()

internal fun hasTerritoryManageScope(state: AppUiState): Boolean =
    TERRITORY_MANAGE_SCOPE in state.effectiveScopes()

internal fun hasDirectoryWriteScope(state: AppUiState): Boolean =
    PARTICIPANTS_WRITE_SCOPE in state.effectiveScopes()

/** Which publisher dialog is open in the Directory screen. */
sealed interface DirectoryDialog {
    data object Create : DirectoryDialog
    data class Edit(val entryId: String) : DirectoryDialog
}

internal fun AppUiState.withOpenedDirectoryDialog(dialog: DirectoryDialog): AppUiState {
    if (directorySaving || !hasDirectoryWriteScope(this)) return this
    val valid = when (dialog) {
        DirectoryDialog.Create -> directory?.groups?.isNotEmpty() == true
        is DirectoryDialog.Edit -> directory?.entries?.any { it.id == dialog.entryId } == true
    }
    if (!valid) return this
    return copy(directoryDialog = dialog, directoryDialogError = null)
}

internal fun AppUiState.withClosedDirectoryDialog(): AppUiState {
    if (directorySaving || (directoryDialog == null && directoryDialogError == null)) return this
    return copy(directoryDialog = null, directoryDialogError = null)
}

internal fun AppUiState.withDirectoryWriteStarted(): AppUiState =
    copy(directorySaving = true, directoryDialogError = null, error = null, notice = null)

internal fun AppUiState.withDirectoryWriteSucceeded(added: Boolean, savedDisplayName: String): AppUiState =
    copy(
        directorySaving = false,
        directoryDialog = null,
        directoryDialogError = null,
        notice = if (added) "Added $savedDisplayName." else "Saved $savedDisplayName.",
    )

internal fun AppUiState.withDirectoryWriteFailed(message: String): AppUiState =
    if (directoryDialog != null) {
        copy(directorySaving = false, directoryDialogError = message)
    } else {
        copy(directorySaving = false, error = message)
    }

/**
 * Why a publisher was not saved. WordPress takes two publishers with the same name, so when an added
 * one may be there already, the dialog that is still open must not simply invite to add them again.
 */
internal fun publisherNotSavedMessage(reason: String, error: Throwable, added: Boolean): String =
    if (added && error.mayHaveBeenSaved()) {
        "$reason The publisher may have been added already: close this and refresh the list before you add them again."
    } else {
        reason
    }

internal fun AppUiState.withDirectoryWriteScopeLost(): AppUiState =
    copy(
        directorySaving = false,
        directoryDialog = null,
        directoryDialogError = null,
        error = "This phone is no longer allowed to change publisher records.",
    )

/**
 * Keeps [directoryDialog] open only while the device still has write access and the target
 * publisher (or at least one group, when adding) still exists.
 */
internal fun AppUiState.withValidatedDirectoryDialog(): AppUiState {
    val active = directoryDialog ?: return this
    val valid = hasDirectoryWriteScope(this) && when (active) {
        DirectoryDialog.Create -> directory?.groups?.isNotEmpty() == true
        is DirectoryDialog.Edit -> directory?.entries?.any { it.id == active.entryId } == true
    }
    return if (valid) this else copy(directoryDialog = null, directoryDialogError = null)
}

/**
 * Closes [directoryDialog] once Directory is no longer what the person sees so it does not wait
 * unseen or hold back other prompts. A save already on its way goes on.
 */
internal fun AppUiState.withoutHiddenDirectoryDialog(): AppUiState {
    if (directoryDialog == null) return this
    return if (activeSurface() == ConnectedSurface.Tab(AppTab.DIRECTORY)) {
        this
    } else {
        copy(directoryDialog = null, directoryDialogError = null)
    }
}

internal fun hasFieldServiceWriteScope(state: AppUiState): Boolean =
    FIELD_SERVICE_WRITE_SCOPE in state.effectiveScopes()

/** Whether the Field service page shows group reports, and if not, why. */
internal enum class GroupReportsAccess {
    /** The phone sees no group's reports: only its own report, if it has one. */
    NONE,

    /** A group leader's publisher phone without a screen lock: a card asks for one instead. */
    SCREEN_LOCK_NEEDED,

    /** The group reports are shown. */
    SHOWN,
}

/**
 * Whether a phone shows group reports. An administrator phone needs field-service:read, as
 * before (it already shows nothing at all without a screen lock). A publisher phone needs no
 * new scope: WordPress says in GET /me's groupLeader that he leads a group, and checks it again
 * on every request. Its keys work without an unlocked phone, so the reports show only while
 * Android has a secure screen lock ([deviceSecure]).
 */
internal fun groupReportsAccess(
    administrator: Boolean,
    scopes: Collection<String>,
    groupLeader: GroupLeaderAccess?,
    deviceSecure: Boolean,
): GroupReportsAccess = when {
    canViewFieldService(scopes) -> GroupReportsAccess.SHOWN
    administrator -> GroupReportsAccess.NONE
    groupLeader?.canReadReports != true || !canSendOwnReports(scopes) -> GroupReportsAccess.NONE
    !deviceSecure -> GroupReportsAccess.SCREEN_LOCK_NEEDED
    else -> GroupReportsAccess.SHOWN
}

internal fun AppUiState.groupReportsAccess(): GroupReportsAccess =
    groupReportsAccess(isAdministratorPhone(), effectiveScopes(), profile?.groupLeader, deviceSecure)

/**
 * Whether this is a group leader's publisher phone, which reads its group's reports through
 * GET /me's groupLeader rather than a field-service scope (whether or not it has a screen lock).
 */
internal fun AppUiState.isGroupLeaderPhone(): Boolean =
    !isAdministratorPhone() &&
        !canViewFieldService(effectiveScopes()) &&
        groupReportsAccess() != GroupReportsAccess.NONE

/** Whether the Field service page shows group reports, loads them and shares their PDF. */
internal fun AppUiState.canViewGroupReports(): Boolean = groupReportsAccess() == GroupReportsAccess.SHOWN

/**
 * Whether this phone may fill in group reports: an administrator phone with field-service:write,
 * or a group leader's phone that WordPress lets enter the reports nobody has sent yet.
 */
internal fun AppUiState.canEnterGroupReports(): Boolean =
    hasFieldServiceWriteScope(this) ||
        (isGroupLeaderPhone() && canViewGroupReports() && profile?.groupLeader?.canEnterMissingReports == true)

/**
 * Whether one row of the month can be filled in on this phone. A group leader may only fill in
 * a report that is not saved yet; WordPress says so per row, and a saved row on his page stays
 * read-only even if it did not.
 */
internal fun fieldServiceRowEditable(month: FieldServiceMonth, report: FieldServiceReport, canWrite: Boolean): Boolean =
    canWrite && report.canEdit && !(month.groupLeaderAccess && report.id != null)

/**
 * The rows a group leader's save sends: only reports he filled in for publishers with none
 * saved, never a clear, and never remarks. Anything else WordPress would refuse
 * (report_already_sent, remarks_not_allowed).
 */
internal fun groupLeaderSaveInputs(
    month: FieldServiceMonth,
    inputs: List<FieldServiceReportInput>,
): List<FieldServiceReportInput> {
    val editable = month.reports
        .filter { fieldServiceRowEditable(month, it, canWrite = true) }
        .associateBy { it.participantId }
    return inputs.filter { input ->
        !input.clear && editable[input.participantId]?.groupId == input.groupId
    }.map { it.copy(remarks = "") }
}

/** What a refused group-report request means for a group leader's phone. */
internal enum class GroupLeaderFailure {
    /** WordPress no longer counts him as a group's overseer or assistant: the section goes. */
    NOT_LEADER,

    /** A report he filled in had been sent meanwhile: the month reloads. */
    ALREADY_SENT,

    /** A publisher is no longer in a group he leads: the month reloads. */
    OUTSIDE_GROUP,

    /** Anything else, shown as usual. */
    OTHER,
}

internal fun groupLeaderFailure(error: Throwable): GroupLeaderFailure = when {
    error !is ApiException -> GroupLeaderFailure.OTHER
    error.status == 403 && error.errorCode() == "group_leader_required" -> GroupLeaderFailure.NOT_LEADER
    error.status == 403 && error.errorCode() == "group_leader_outside_group" -> GroupLeaderFailure.OUTSIDE_GROUP
    error.status == 409 && error.errorCode() == "report_already_sent" -> GroupLeaderFailure.ALREADY_SENT
    else -> GroupLeaderFailure.OTHER
}

/**
 * WordPress's own words for a group leader's save it refused over what he typed: the rules a
 * report sent from an app follows (more than 744 hours is its general validation error), remarks
 * on a report he fills in (remarks_not_allowed), or a month he may no longer fill in. Null
 * leaves it to the usual message. The typed rows stay.
 */
internal fun groupLeaderSaveFailureMessage(error: Throwable): String? {
    if (error !is ApiException || error.message.isBlank()) return null
    val code = error.errorCode()
    return when {
        error.status == 400 && code in GROUP_LEADER_FILL_IN_RULE_CODES -> error.message
        error.status == 409 && code == "report_month_closed" -> error.message
        else -> null
    }
}

private val GROUP_LEADER_FILL_IN_RULE_CODES =
    setOf("invalid_request", "report_needs_ministry", "hours_not_reported", "credit_not_reported", "remarks_not_allowed")

/** The Inbox alert that tells an approver an auxiliary pioneer application is waiting. */
internal const val AUXILIARY_PIONEER_APPLICATION_INBOX_KIND = "auxiliary_pioneer_application"

/** Whether an Inbox alert is about an auxiliary pioneer application, not a monthly report. */
internal fun isAuxiliaryPioneerInboxKind(kind: String?): Boolean = kind?.startsWith("auxiliary_pioneer_") == true

/** The Inbox item that tells whoever schedules a part that a publisher can't do it. */
internal const val PUBLISHER_REQUEST_INBOX_KIND = "publisher_request"

/** The Inbox item that tells whoever gives out territory cards that one was asked for. */
internal const val TERRITORY_REQUEST_INBOX_KIND = "territory_request"

/** Whether an Inbox alert is about a request that waits for an answer; see [inboxRequestRoute]. */
internal fun isRequestInboxKind(kind: String?): Boolean =
    kind == PUBLISHER_REQUEST_INBOX_KIND || kind == TERRITORY_REQUEST_INBOX_KIND

/** The Inbox item that tells the Coordinator and Secretary that an elder's notice waits for approval. */
internal const val NOTICE_PROPOSAL_INBOX_KIND = "notice_proposal"

/** The Inbox item that reminds whoever plans a schedule of a month that is not published yet. */
internal const val SCHEDULE_DRAFT_INBOX_KIND = "schedule_draft"

/** The Inbox item that asks a family's primary contact (or reporter) to look at the family's emergency info. */
internal const val EMERGENCY_INFO_REQUEST_INBOX_KIND = "emergency_info_request"

/** That one, and the answer its author gets. All of them are read on the Notice board. */
private val NOTICE_BOARD_INBOX_KINDS = setOf(NOTICE_PROPOSAL_INBOX_KIND, "notice_approved", "notice_declined")

/** The Inbox item that tells the managers of Maintenance that somebody asks for helpers. */
internal const val MAINTENANCE_HELPER_REQUEST_INBOX_KIND = "maintenance_helper_request"

/** Those about a request that is answered on a page of its own, so without an [inboxRequestRoute]. */
private val OTHER_REQUEST_INBOX_KINDS =
    setOf(NOTICE_PROPOSAL_INBOX_KIND, EMERGENCY_INFO_REQUEST_INBOX_KIND, MAINTENANCE_HELPER_REQUEST_INBOX_KIND)

/**
 * Whether this Inbox has an unread item about a waiting request, which WordPress takes away or
 * marks read once it is answered. A notice for approval, the request for the family's emergency
 * info and one for helpers on a task card are such items too, but need no [inboxRequestRoute]:
 * their pages say themselves what waits.
 */
internal fun InboxFeed?.tellsOfRequests(): Boolean = this?.items.orEmpty().any {
    it.readAt == null && (isRequestInboxKind(it.kind) || it.kind in OTHER_REQUEST_INBOX_KINDS)
}

/**
 * The screen an Inbox alert opens: a report alert ([targetTab] "field_service") opens Field
 * service where the phone has it (a group leader's publisher phone does), anything else the
 * Overview, else the screen stays. An alert that an auxiliary pioneer application is waiting
 * ([kind]) opens Requests on a phone that answers them, and one about this publisher's own
 * public witnessing shift opens Public witnessing. A place somebody gave up is filled in
 * WordPress, so that alert opens the Overview. An alert about a notice that waits for approval,
 * or was answered, opens the Notice board. One about a schedule that is not published yet opens
 * the Schedule, where it is published. One that asks for the family's emergency info opens the
 * Overview like the rest, and that info over it.
 */
internal fun inboxDestinationTab(targetTab: String, tabs: List<AppTab>, current: AppTab, kind: String? = null): AppTab = when {
    kind == AUXILIARY_PIONEER_APPLICATION_INBOX_KIND && AppTab.REQUESTS in tabs -> AppTab.REQUESTS
    (kind == "territory_due_soon" || kind == "territory_overdue" || kind == "territory_holder_left") &&
        AppTab.TERRITORIES in tabs -> AppTab.TERRITORIES
    kind in OWN_WITNESSING_INBOX_KINDS && AppTab.PUBLIC_WITNESSING in tabs -> AppTab.PUBLIC_WITNESSING
    kind in MAINTENANCE_INBOX_KINDS && AppTab.MAINTENANCE in tabs -> AppTab.MAINTENANCE
    kind in NOTICE_BOARD_INBOX_KINDS && AppTab.MESSAGES in tabs -> AppTab.MESSAGES
    kind == SCHEDULE_DRAFT_INBOX_KIND && AppTab.SCHEDULE in tabs -> AppTab.SCHEDULE
    targetTab == "field_service" && kind?.startsWith("public_witnessing_") != true && AppTab.FIELD_SERVICE in tabs -> AppTab.FIELD_SERVICE
    AppTab.ASSIGNMENTS in tabs -> AppTab.ASSIGNMENTS
    else -> current
}

/** Maintenance task card updates and nudges. */
private val MAINTENANCE_INBOX_KINDS =
    setOf("maintenance_assigned", "maintenance_completed", MAINTENANCE_HELPER_REQUEST_INBOX_KIND, MAINTENANCE_DUE_INBOX_KIND)

/**
 * A task card's message on a phone that has no Maintenance yet: the card may be this publisher's
 * first, given since the phone last read its profile.
 */
internal fun asksWhetherMaintenanceOpens(kind: String?, tabs: List<AppTab>): Boolean =
    kind in MAINTENANCE_INBOX_KINDS && AppTab.MAINTENANCE !in tabs

internal const val TASK_CARDS_LOADING_NOTICE = "Loading task cards…"

internal const val NO_TASK_CARDS_NOTICE = "You have no task cards right now."

/** Someone else booked this publisher on a public witnessing shift, moved it or ended it. */
private val OWN_WITNESSING_INBOX_KINDS =
    setOf("public_witnessing_assigned", "public_witnessing_changed", "public_witnessing_cancelled")

/** What opening an Inbox item about a waiting request does on this phone. */
internal enum class InboxRequestRoute {
    /** Its list is here: More > Requests, or Card requests in Territories. */
    OPEN,

    /** WordPress has not said yet whether this phone answers it, so nothing is decided until it has. */
    ASK,

    /** No load has said it and none runs, because the last one failed: the connected load starts again. */
    LOAD,

    /** WordPress says this phone does not, such as an overseer's second phone connected as a publisher. */
    NOT_HERE,

    /** The load the item waited for has ended, and WordPress could not be reached to say. */
    UNKNOWN,
}

/**
 * Where an Inbox item about a waiting request ([kind]) leads. WordPress sends it only to people
 * who can answer it, but the phone knows that only once its connected load has answered (the
 * tools and the schedule come with it), and a person can be ticked as territory servant, or that
 * one read can fail, later. So a phone without the territory tools always asks. [loadRunning]: a
 * connected load is under way, whose end takes a waiting item further. [afterLoad]: that is now,
 * so a load that failed is not started again until the item is tapped again.
 */
internal fun AppUiState.inboxRequestRoute(
    kind: String,
    loadRunning: Boolean,
    afterLoad: Boolean = false,
): InboxRequestRoute {
    val scopes = effectiveScopes()
    if (kind == TERRITORY_REQUEST_INBOX_KIND) {
        return if (AppTab.TERRITORIES in tabsFor(scopes) && (isTerritoryServant() || canManageTerritories(scopes))) {
            InboxRequestRoute.OPEN
        } else {
            InboxRequestRoute.ASK
        }
    }
    // The notices come with the schedule; a saved copy of it says nothing about today.
    val scheduleRead = schedule != null && savedScheduleAt == null
    return when {
        // Parts are scheduled on an administrator connection that sees the schedule, never another.
        !isAdministratorPhone() || !canViewSchedule(scopes) -> InboxRequestRoute.NOT_HERE
        // Not just any phone with Requests: GET /me gives it that for the auxiliary pioneer
        // applications, and without the schedule the page has no notices and does not read them.
        scheduleRead && showsPublisherNotices() -> InboxRequestRoute.OPEN
        loadRunning -> InboxRequestRoute.ASK
        scheduleRead -> InboxRequestRoute.NOT_HERE
        afterLoad -> InboxRequestRoute.UNKNOWN
        else -> InboxRequestRoute.LOAD
    }
}

/** [request] waits for WordPress, and what was said when it last could not be reached goes. */
internal fun AppUiState.withPendingInboxRequest(request: PendingInboxRequest): AppUiState = copy(
    pendingInboxRequest = request,
    notice = INBOX_REQUEST_OPENING_NOTICE,
    error = error.takeUnless { it == INBOX_REQUEST_UNKNOWN_MESSAGE },
)

/**
 * No Inbox item waits to be opened any more: it was, the Inbox closed, or another screen was
 * chosen. Its note goes, and so does the error that asks for another tap on it.
 */
internal fun AppUiState.withoutPendingInboxRequest(): AppUiState = copy(
    pendingInboxRequest = null,
    notice = notice.takeUnless { it == INBOX_REQUEST_OPENING_NOTICE },
    error = error.takeUnless { it == INBOX_REQUEST_UNKNOWN_MESSAGE },
)

/** Territories as an Inbox item about a card request opens it: no card over the requests, which are read again. */
internal fun AppUiState.withCardRequestsOpening(): AppUiState =
    withoutTerritoryDetail().copy(cardRequests = CardRequestsRead.LOADING)

/** After a full load, which settles a list that could not be read; a read still under way answers for itself. */
internal fun CardRequestsRead?.afterLoad(read: Boolean): CardRequestsRead? =
    if (this == CardRequestsRead.FAILED && read) CardRequestsRead.LOADED else this

internal const val INBOX_REQUEST_OPENING_NOTICE = "Opening the request…"

internal const val INBOX_REQUEST_UNKNOWN_MESSAGE =
    "The request could not be opened, because the app could not reach WordPress. Check your connection, then tap it again."

internal const val REQUEST_NOT_ANSWERED_HERE_NOTICE =
    "This request cannot be answered on this connection. Answer it in WordPress, or in the app connected as an administrator."

internal const val GROUP_LEADER_LOST_MESSAGE = "This phone no longer shows your group's reports."

internal const val GROUP_REPORT_ALREADY_SENT_NOTICE =
    "A report you filled in had already been sent, so the month was reloaded. Check it and fill in any still missing."

internal const val GROUP_REPORT_OUTSIDE_GROUP_NOTICE =
    "A publisher is no longer in your group, so the month was reloaded."

/**
 * This state without a group leader's reports: WordPress said he leads no group now (or the
 * screen lock went). The flag goes too until GET /me is read again, so the section hides. A
 * report PDF being prepared stops showing as busy and one waiting for the share sheet is
 * dropped (the caller cancels the request and deletes the staged file); another PDF waiting
 * for the share sheet stays.
 */
internal fun AppUiState.withoutGroupLeaderReports(dropLeadership: Boolean): AppUiState =
    copy(
        profile = if (dropLeadership) profile?.copy(groupLeader = null) else profile,
        fieldService = null,
        fieldServiceYear = 0,
        fieldServiceMonthValue = 0,
        fieldServicePickedIn = null,
        fieldServiceUnsaved = false,
        fieldServiceReportBusy = false,
        pdfShare = pdfShare?.takeUnless { it.fieldServiceReport },
    )

/**
 * The profile a participant phone's full load ends with: GET /me's [answer], or the one [shown]
 * when it failed. WordPress refusing him as a group leader after /me answered is newer than that
 * answer ([refusedSinceAnswer]), so the group it still names is not put back; the next full load
 * reads GET /me again.
 */
internal fun profileAfterParticipantLoad(
    answer: DeviceProfile?,
    shown: DeviceProfile?,
    refusedSinceAnswer: Boolean,
): DeviceProfile? = answer?.let { if (refusedSinceAnswer) it.copy(groupLeader = null) else it } ?: shown

/** The profile a participant phone's full load keeps, and whether its group reports still show. */
internal data class ParticipantLoadGroupReports(val profile: DeviceProfile?, val allowed: Boolean)

/**
 * How a participant phone's full load ends for a group leader's reports: the profile it keeps
 * ([profileAfterParticipantLoad]) and whether the section still shows, from that profile's
 * groupLeader, its scopes (else the connection's [sessionScopes]) and the screen lock. A failed
 * GET /me keeps the profile shown, so the section and the typed rows stay; an answered /me that
 * names no group, or a refusal since it answered, drops them.
 */
internal fun participantLoadGroupReports(
    answer: DeviceProfile?,
    shown: DeviceProfile?,
    refusedSinceAnswer: Boolean,
    sessionScopes: List<String>,
    deviceSecure: Boolean,
): ParticipantLoadGroupReports {
    val profile = profileAfterParticipantLoad(answer, shown, refusedSinceAnswer)
    val allowed = groupReportsAccess(
        administrator = false,
        scopes = profile?.scopes ?: sessionScopes,
        groupLeader = profile?.groupLeader,
        deviceSecure = deviceSecure,
    ) == GroupReportsAccess.SHOWN
    return ParticipantLoadGroupReports(profile, allowed)
}

/** What a phone does once a group leader's refusal was taken in. */
internal enum class GroupLeaderFollowUp {
    /** A full load reads GET /me again. */
    RELOAD_ALL,

    /** The month is read again. */
    RELOAD_MONTH,

    /** Nothing more: the full load already running reads what is needed. */
    NONE,
}

internal data class GroupLeaderRefusalOutcome(val state: AppUiState, val followUp: GroupLeaderFollowUp)

/**
 * This state once a group leader's request was refused with [failure], or null when that is an
 * ordinary failure, shown as usual. [ownLoad] says the refused request was the month's own
 * refresh, whose mark ([AppUiState.fieldServiceLoading]) is then over. [fullLoadRunning] says a
 * full load (GET /me and the rest) is under way: only that one reads GET /me again and the
 * month as it ends, so nothing more starts beside it. Any other load (Attendance, Messages)
 * reads neither, so the read needed starts here whatever [AppUiState.loading] says.
 */
internal fun AppUiState.afterGroupLeaderRefusal(
    failure: GroupLeaderFailure,
    ownLoad: Boolean,
    fullLoadRunning: Boolean,
): GroupLeaderRefusalOutcome? {
    val monthLoading = fieldServiceLoading && !ownLoad
    return when (failure) {
        GroupLeaderFailure.NOT_LEADER -> GroupLeaderRefusalOutcome(
            // A full load reads GET /me again, which then names no group; one already running
            // does that itself.
            withoutGroupLeaderReports(dropLeadership = true).copy(
                loading = true,
                fieldServiceLoading = monthLoading,
                error = GROUP_LEADER_LOST_MESSAGE,
                notice = null,
            ),
            if (fullLoadRunning) GroupLeaderFollowUp.NONE else GroupLeaderFollowUp.RELOAD_ALL,
        )
        GroupLeaderFailure.ALREADY_SENT, GroupLeaderFailure.OUTSIDE_GROUP -> GroupLeaderRefusalOutcome(
            copy(
                fieldServiceLoading = monthLoading,
                error = null,
                notice = if (failure == GroupLeaderFailure.ALREADY_SENT) {
                    GROUP_REPORT_ALREADY_SENT_NOTICE
                } else {
                    GROUP_REPORT_OUTSIDE_GROUP_NOTICE
                },
            ),
            // The month's own refresh refused is not asked again at once, which could only loop.
            if (fullLoadRunning || ownLoad) GroupLeaderFollowUp.NONE else GroupLeaderFollowUp.RELOAD_MONTH,
        )
        GroupLeaderFailure.OTHER -> null
    }
}

/**
 * Whether the group's month should be read now: the Field service page is open on a group
 * leader's publisher phone that may see it. The month is read only then, never with the
 * phone's other data, so opening the app on a leader's phone waits for nothing extra.
 */
internal fun AppUiState.groupMonthWantedOnPage(): Boolean =
    tab == AppTab.FIELD_SERVICE && isGroupLeaderPhone() && canViewGroupReports()

/**
 * Whether a report sent in My report reads the group's month again, so the sender's own row (and
 * a family member's) there shows what was sent: on a group leader's publisher phone while his page
 * is open (what he typed for others is kept across the read), and on an administrator phone that
 * shows the group's reports, unless reports typed there are not saved yet, since a read starts
 * that page afresh (Save reads the month again anyway).
 */
internal fun AppUiState.groupMonthReadAfterOwnReport(): Boolean =
    if (isGroupLeaderPhone()) groupMonthWantedOnPage() else canViewGroupReports() && !fieldServiceUnsaved

/** Whether anything of the group's reports is in memory or on its way: the month, its drafts, or its PDF. */
internal fun AppUiState.holdsGroupReports(
    drafts: FieldServiceDraftState = FieldServiceDraftState(),
): Boolean =
    fieldService != null || drafts.isNotEmpty() || fieldServiceReportBusy || pdfShare?.fieldServiceReport == true

/**
 * Whether a month is read before it is shown: not loaded yet, or read on an earlier day. An
 * attendant's then lacks the meetings held since, and an elder's the Memorial whose week has begun.
 */
internal fun AttendanceMonth?.needsAttendanceRead(today: LocalDate): Boolean =
    this == null || attendanceEntry?.to?.isBefore(today) == true || readOn?.isBefore(today) == true

/** WordPress lets this person open Attendance whatever the phone's scopes, or enter its latest counts. */
internal fun DeviceProfile?.opensAttendance(): Boolean =
    this != null && (canViewAttendance || attendanceEntry != null)

internal fun AppUiState.canOpenAttendance(): Boolean = attendanceAccess() != AttendanceAccess.NONE

/** How much of Attendance a phone may see. */
internal enum class AttendanceAccess {
    NONE,

    /** A hall attendant's or sound operator's: the latest counts, some of them locked, and no graphs. */
    LATEST_COUNTS,

    /** Every month and the graphs. */
    FULL,
}

internal fun attendanceAccess(
    administrator: Boolean,
    scopes: Collection<String>,
    profile: DeviceProfile?,
): AttendanceAccess = when {
    administrator && canViewAttendance(scopes) -> AttendanceAccess.FULL
    profile?.canViewAttendance == true -> AttendanceAccess.FULL
    profile?.attendanceEntry != null -> AttendanceAccess.LATEST_COUNTS
    else -> AttendanceAccess.NONE
}

internal fun AppUiState.attendanceAccess(): AttendanceAccess =
    attendanceAccess(isAdministratorPhone(), effectiveScopes(), profile)

/**
 * Attendance as this connection may see it from now on. What was read under another access goes:
 * an elder's months say why a meeting was not held and carry the graphs, which an attendant
 * never gets, and an attendant's lack the older meetings and lock some of the counts. Counts
 * typed under it go too.
 */
internal fun AppUiState.withAttendanceFor(
    administrator: Boolean,
    scopes: Collection<String>,
    profile: DeviceProfile?,
): AppUiState {
    val access = attendanceAccess(administrator, scopes, profile)
    if (access != AttendanceAccess.NONE && access == attendanceAccess()) return this
    return copy(
        attendanceMonths = emptyMap(),
        attendanceTyped = emptyList(),
        memorial = null,
        attendanceGraphShown = false,
        attendanceGraph = AttendanceGraphUiState(),
    )
}

/**
 * [month] as WordPress has it now. What was typed on a card of it stays only while the meeting is
 * as it was then: once somebody else has changed it, their count shows.
 */
internal fun AppUiState.withAttendanceMonth(month: YearMonth, loaded: AttendanceMonth): AppUiState = copy(
    attendanceMonths = attendanceMonths + (month to loaded),
    attendanceTyped = attendanceTyped.filter { typed ->
        !typed.meeting.date.startsWith(month.toString()) || (typed.split == loaded.split && typed.meeting in loaded.meetings)
    },
)

/** After [inputs] were saved: nothing typed is left on their cards. */
internal fun AppUiState.withAttendanceSaved(inputs: List<AttendanceMeetingInput>): AppUiState = copy(
    attendanceTyped = attendanceTyped.filterNot { typed ->
        inputs.any { it.kind == typed.meeting.kind && it.weekStart == typed.meeting.weekStart }
    },
)

/**
 * The days a hall attendant or sound operator may enter, or null when this phone may do more
 * (or nothing). They move on at midnight, so the latest answer's count.
 */
internal fun AppUiState.attendanceEntryDays(): AttendanceEntryDays? {
    if (attendanceAccess() != AttendanceAccess.LATEST_COUNTS) return null
    val profileDays = profile?.attendanceEntry ?: return null
    return (attendanceMonths.values.mapNotNull { it.attendanceEntry } + profileDays).maxBy { it.to }
}

internal fun hasAttendanceWriteScope(state: AppUiState): Boolean =
    (state.isAdministratorPhone() && ATTENDANCE_WRITE_SCOPE in state.effectiveScopes()) ||
        state.profile?.canEditAttendance == true || state.profile?.attendanceEntry != null

/** Attendance is open on a week that is not read, or not since [today] began: a change of access cleared it, or it was left open. */
internal fun AppUiState.attendanceStillToLoad(weekStart: LocalDate, today: LocalDate): Boolean =
    tab == AppTab.ATTENDANCE && canOpenAttendance() &&
        attendanceMonthsForWeek(weekStart).any { attendanceMonths[it].needsAttendanceRead(today) }

/** The months a week's meetings can fall in: its Monday's, and its Sunday's when that differs. */
internal fun attendanceMonthsForWeek(weekStart: LocalDate): List<YearMonth> =
    listOf(YearMonth.from(weekStart), YearMonth.from(weekStart.plusDays(6))).distinct()

/** A week's meetings in date order, or null while one of its months is not loaded. */
internal fun attendanceWeekMeetings(
    months: Map<YearMonth, AttendanceMonth>,
    weekStart: LocalDate,
): List<AttendanceMeeting>? {
    val needed = attendanceMonthsForWeek(weekStart)
    if (needed.any { it !in months }) return null
    val key = weekStart.toString()
    return needed.flatMap { months.getValue(it).meetings }
        .filter { it.weekStart == key }
        .distinctBy { it.kind to it.weekStart }
        .sortedBy { it.date }
}

/**
 * The Memorial held in a week, once that week has begun. Plugins before 0.1.327 name it in every
 * month of its year, long before it is held, so its date decides here too.
 */
internal fun attendanceWeekMemorial(
    months: Map<YearMonth, AttendanceMonth>,
    weekStart: LocalDate,
    currentWeekStart: LocalDate,
): MemorialOfYear? {
    if (weekStart > currentWeekStart) return null
    val days = weekStart.toString()..weekStart.plusDays(6).toString()
    return attendanceMonthsForWeek(weekStart).mapNotNull { months[it]?.memorial }
        .firstOrNull { memorial -> memorial.date?.let { it in days } == true }
}

/** One year's Memorial while its dialog is asked for, open or being saved. */
data class MemorialUiState(
    val year: Int,
    /** Null until WordPress has answered; the dialog opens then. */
    val attendance: MemorialAttendance? = null,
    val saving: Boolean = false,
    val error: String? = null,
)

/**
 * Splits a week's changes by the month each meeting is dated in: WordPress
 * saves attendance one month at a time, and a week can span two months.
 */
internal fun attendanceSaveBatches(
    inputs: List<AttendanceMeetingInput>,
    meetings: List<AttendanceMeeting>,
): Map<YearMonth, List<AttendanceMeetingInput>>? {
    val byKey = meetings.associateBy { it.kind to it.weekStart }
    val batches = linkedMapOf<YearMonth, MutableList<AttendanceMeetingInput>>()
    for (input in inputs) {
        val meeting = byKey[input.kind to input.weekStart] ?: return null
        val month = runCatching { YearMonth.from(LocalDate.parse(meeting.date)) }.getOrNull() ?: return null
        batches.getOrPut(month) { mutableListOf() }.add(input)
    }
    return batches
}

internal const val ATTENDANCE_GRAPH_UPDATE_MESSAGE =
    "Ask an administrator to update the WordPress plugin to see attendance graphs."

/** The Monthly averages picker offers this service year and the five before it, as WordPress does. */
internal const val ATTENDANCE_SERVICE_YEARS_BACK = 5

/** How many months back Every meeting can show; each is cut from one twelve-month answer. */
internal val ATTENDANCE_RECENT_MONTH_CHOICES = listOf(3, 6, 12)

internal const val DEFAULT_ATTENDANCE_RECENT_MONTHS = 6

/** Which graph the Graph side of Attendance shows. */
enum class AttendanceGraphView { MONTHLY, EVERY_MEETING }

/**
 * The Graph side of Attendance. Each graph is loaded the first time it is
 * shown, with one request; it is cleared with the rest of the congregation's
 * data and never saved on the phone.
 */
data class AttendanceGraphUiState(
    val view: AttendanceGraphView = AttendanceGraphView.MONTHLY,
    /** The service year chosen; null until the first answer says which year is current. */
    val selectedServiceYear: Int? = null,
    /** The service years loaded so far. */
    val serviceYears: Map<Int, AttendanceServiceYear> = emptyMap(),
    /** The congregation's service year now, from the latest answer. */
    val currentServiceYear: Int? = null,
    /** The last twelve months' meetings; null until Every meeting first loads. */
    val recent: RecentAttendance? = null,
    /** Every meeting shows this many months of [recent]; changing it never asks WordPress. */
    val recentMonths: Int = DEFAULT_ATTENDANCE_RECENT_MONTHS,
    val loading: Boolean = false,
    /** Why the shown graph could not be loaded. */
    val error: String? = null,
    /** The plugin has no graph routes: older than 0.1.181, or put back to one. */
    val needsPluginUpdate: Boolean = false,
)

/** What a graph still needs from WordPress. */
internal sealed interface AttendanceGraphRequest {
    /** One service year's S-88; null for the congregation's current one. */
    data class ServiceYear(val serviceYear: Int?) : AttendanceGraphRequest

    /** The last twelve months' meetings. */
    data object Recent : AttendanceGraphRequest
}

/**
 * Whether Attendance offers its Graph side: a phone that may see all of attendance,
 * on a plugin whose attendance answers say it has the graphs.
 */
internal fun AppUiState.canShowAttendanceGraph(): Boolean =
    attendanceAccess() == AttendanceAccess.FULL &&
        attendanceMonths.values.any { it.graphs }

/** The service year the Monthly averages graph shows, once it has loaded. */
internal fun AttendanceGraphUiState.shownServiceYear(): AttendanceServiceYear? =
    selectedServiceYear?.let(serviceYears::get)

/** The request the shown graph needs, or null when it is loaded; [reload] asks again for what is shown. */
internal fun AttendanceGraphUiState.neededRequest(reload: Boolean): AttendanceGraphRequest? = when (view) {
    AttendanceGraphView.MONTHLY -> AttendanceGraphRequest.ServiceYear(selectedServiceYear)
        .takeIf { reload || selectedServiceYear == null || selectedServiceYear !in serviceYears }
    AttendanceGraphView.EVERY_MEETING -> AttendanceGraphRequest.Recent
        .takeIf { reload || recent == null }
}

/** The service years the picker offers for [currentServiceYear]: it and the five before, within 2000–2200. */
internal fun attendanceServiceYearRange(currentServiceYear: Int): IntRange =
    (currentServiceYear - ATTENDANCE_SERVICE_YEARS_BACK).coerceAtLeast(2000)..currentServiceYear.coerceAtMost(2200)

/**
 * This state with a service year's answer in it. A first answer (no year
 * chosen yet) chooses its year. After a [reload] only the new answer is kept,
 * so the other service years and Every meeting are read afresh when shown.
 */
internal fun AttendanceGraphUiState.withServiceYear(
    answer: AttendanceServiceYear,
    reload: Boolean,
): AttendanceGraphUiState = copy(
    selectedServiceYear = selectedServiceYear ?: answer.serviceYear,
    serviceYears = (if (reload) emptyMap() else serviceYears) + (answer.serviceYear to answer),
    currentServiceYear = answer.currentServiceYear,
    recent = recent.takeUnless { reload },
)

/**
 * This state once counts were saved: the figures loaded before the save are
 * dropped, so each graph is read again when shown. The choices stay: the
 * graph, the service year and the months shown.
 */
internal fun AttendanceGraphUiState.afterAttendanceSaved(): AttendanceGraphUiState =
    copy(serviceYears = emptyMap(), recent = null, error = null)

/** This state with the last twelve months' answer in it; after a [reload] the service years are read afresh. */
internal fun AttendanceGraphUiState.withRecent(
    answer: RecentAttendance,
    reload: Boolean,
): AttendanceGraphUiState = copy(
    recent = answer,
    serviceYears = if (reload) emptyMap() else serviceYears,
)

/**
 * The month picked with the arrows on the Field service page, as (month, year), or
 * null while none was picked: the page then follows WordPress's latest month whose
 * reports are due (last month, in the site's time zone).
 */
internal fun pickedFieldServicePeriod(state: AppUiState): Pair<Int, Int>? {
    val year = state.fieldServiceYear
    val month = state.fieldServiceMonthValue
    return if (fieldServicePeriodKnown(year, month)) month to year else null
}

/** The month whose group reports are loaded, and so on screen, as (month, year): Save and the PDF use it. */
internal fun loadedFieldServicePeriod(state: AppUiState): Pair<Int, Int>? =
    state.fieldService?.let { it.month to it.year }

/** The state without the reminders of more than 24 hours before [now], who may be reminded again. */
internal fun AppUiState.withoutOldReminders(now: Long): AppUiState {
    // A clock that was set back leaves none that would stay for longer.
    val recent = fieldServiceRemindedAt.filterValues { now - it in 0 until TimeUnit.HOURS.toMillis(24) }
    return if (recent.size == fieldServiceRemindedAt.size) this else copy(fieldServiceRemindedAt = recent)
}

/** Why WordPress reminded nobody of a report, from its [status] for that publisher. */
internal fun reportNotRemindedNotice(status: String?, displayName: String): String = when (status) {
    "already_reported" -> "$displayName's report is already in."
    "no_app" -> "$displayName does not use the app, so no reminder was sent."
    else -> "No reminder was sent to $displayName."
}

/** The month the Field service page shows, as (month, year): the picked one, else the one loaded. */
internal fun shownFieldServicePeriod(state: AppUiState): Pair<Int, Int>? =
    pickedFieldServicePeriod(state) ?: loadedFieldServicePeriod(state)

/** What a load of group reports asks for, and the picked month that stays in force for it. */
internal data class FieldServiceRequest(
    /** (month, year) to ask for, or null for WordPress's latest due month. */
    val period: Pair<Int, Int>?,
    /** The month picked with the arrows, while it is still the one asked for; null otherwise. */
    val picked: Pair<Int, Int>?,
)

/**
 * The month a load asks for (a full load and a page refresh alike). Reports being typed keep
 * their month whatever happens, so a reload never swaps the month under them. Otherwise a
 * month picked with the arrows stays until a new calendar month starts ([thisMonth]), and the
 * page follows WordPress's latest due month, so it never sits on an old month after the 1st.
 */
internal fun fieldServiceRequest(state: AppUiState, thisMonth: YearMonth): FieldServiceRequest {
    val picked = pickedFieldServicePeriod(state)
    val period = when {
        state.fieldServiceUnsaved -> shownFieldServicePeriod(state)
        picked != null && state.fieldServicePickedIn == thisMonth -> picked
        else -> null
    }
    return FieldServiceRequest(period, picked?.takeIf { it == period })
}

/**
 * The state as a report alert about [month] of [year] opens a group leader's Field service page:
 * that month is picked, as with the arrows, so the report it is about shows. Reports typed and
 * not saved yet keep their month (the alert's then waits for the arrows).
 */
internal fun AppUiState.withReportAlertMonth(month: Int?, year: Int?, thisMonth: YearMonth): AppUiState {
    if (month == null || year == null || !fieldServicePeriodKnown(year, month)) return this
    if (fieldServiceUnsaved) return this
    return copy(
        fieldServiceYear = year,
        fieldServiceMonthValue = month,
        fieldServicePickedIn = thisMonth,
        // Another month on screen goes, so the page waits for the alert's month instead.
        fieldService = fieldService?.takeIf { it.month == month && it.year == year },
    )
}

/** Whether WordPress still has for this row what it had when [other] was loaded. */
private fun FieldServiceReport.holdsSameReportAs(other: FieldServiceReport): Boolean =
    id == other.id && ministry == other.ministry && bibleStudies == other.bibleStudies &&
        hours == other.hours && creditHours == other.creditHours &&
        pioneerAux == other.pioneerAux && remarks == other.remarks

/**
 * Whether [draft] still belongs on [report]'s row. A group leader's draft stays only while the
 * publisher has no saved report he may still fill in; an administrator's only while the saved
 * report is the one he typed over. Either goes when the publisher moved to another group.
 */
private fun FieldServiceMonth.keepsDraft(report: FieldServiceReport, draft: GroupReportDraft): Boolean =
    draft.loaded.groupId == report.groupId && when {
        draft.saved -> true
        groupLeaderAccess -> report.id == null && report.canEdit
        else -> report.holdsSameReportAs(draft.loaded)
    }

private fun EditableReport.withDraft(draft: GroupReportDraft): EditableReport = copy(
    ministry = draft.ministry,
    pioneerAux = draft.pioneerAux,
    bibleStudies = draft.bibleStudies,
    hours = draft.hours,
    creditHours = draft.creditHours,
    remarks = draft.remarks,
)

/**
 * Whether [draft] holds something Save would send for [report]. A draft that only takes off the
 * "Auxiliary pioneer" tick an approved application suggested is kept, so the tick stays off, but
 * it is not unsaved work.
 */
private fun GroupReportDraft.unsavedOn(report: FieldServiceReport): Boolean =
    !report.toEditable().withDraft(this).sameAsLoaded()

/** Applies in-memory [drafts] for [draftPeriod] onto [month]'s loaded reports. */
internal fun applyFieldServiceDrafts(
    month: FieldServiceMonth?,
    drafts: Map<String, GroupReportDraft>,
    draftPeriod: Pair<Int, Int>?,
): List<EditableReport> {
    val loaded = month?.reports.orEmpty().map { it.toEditable() }
    if (month == null || drafts.isEmpty() || draftPeriod != (month.year to month.month)) return loaded
    return loaded.map { row ->
        val draft = drafts[row.report.participantId]
        if (draft != null && month.keepsDraft(row.report, draft)) row.withDraft(draft) else row
    }
}

/** The drafts still worth keeping once [loaded] arrived from WordPress: saved ones are done with. */
internal fun pruneFieldServiceDrafts(
    loaded: FieldServiceMonth,
    drafts: Map<String, GroupReportDraft>,
    draftPeriod: Pair<Int, Int>?,
): Map<String, GroupReportDraft> {
    if (drafts.isEmpty() || draftPeriod != (loaded.year to loaded.month)) return emptyMap()
    val reportsById = loaded.reports.associateBy { it.participantId }
    return drafts.filter { (participantId, draft) ->
        val report = reportsById[participantId]
        // Exactly as loaded is no draft; the suggested tick taken off stays taken off.
        !draft.saved && report != null && loaded.keepsDraft(report, draft) &&
            report.toEditable().withDraft(draft) != report.toEditable()
    }
}

/**
 * The state once a month of group reports arrived for a load whose picked month was [picked]:
 * a picked month stays picked (it is the one that loaded); otherwise the page follows WordPress.
 */
internal fun AppUiState.withFieldServiceLoaded(
    loaded: FieldServiceMonth,
    picked: Pair<Int, Int>?,
    drafts: FieldServiceDraftState = FieldServiceDraftState(),
): AppUiState {
    val hadDrafts = drafts.isNotEmpty()
    val remaining = drafts.prunedFor(loaded)
    return copy(
        fieldService = loaded,
        fieldServiceYear = if (picked != null) loaded.year else 0,
        fieldServiceMonthValue = if (picked != null) loaded.month else 0,
        fieldServicePickedIn = if (picked != null) fieldServicePickedIn else null,
        fieldServiceUnsaved = if (hadDrafts) {
            remaining.hasUnsavedFor(loaded)
        } else {
            fieldServiceUnsaved
        },
    )
}

/**
 * The Field service part of a full load: nothing when the phone may not (or no longer) see
 * group reports, the answer when there is one, else what is on screen stays, as it does when
 * this load did not ask ([answer] null) or the request failed.
 */
internal fun AppUiState.withFullLoadFieldService(
    allowed: Boolean,
    answer: Result<FieldServiceMonth>?,
    picked: Pair<Int, Int>?,
    drafts: FieldServiceDraftState = FieldServiceDraftState(),
): AppUiState {
    val loaded = answer?.getOrNull()
    return when {
        !allowed -> copy(
            fieldService = null,
            fieldServiceYear = 0,
            fieldServiceMonthValue = 0,
            fieldServicePickedIn = null,
            fieldServiceUnsaved = false,
        )
        loaded != null -> withFieldServiceLoaded(loaded, picked, drafts)
        else -> this
    }
}

/**
 * The state after a Field service page refresh answered, or null when the connection it was
 * asked on ([askedOn]) has been replaced since: the answer then belongs to no screen here.
 */
internal fun AppUiState.afterFieldServiceRefresh(
    askedOn: String,
    currentDevice: String?,
    answer: Result<FieldServiceMonth>,
    picked: Pair<Int, Int>?,
    readable: (Throwable) -> String,
    /** Whether the phone may still see group reports now the answer is here; if not, it is dropped. */
    stillAllowed: Boolean = true,
    drafts: FieldServiceDraftState = FieldServiceDraftState(),
): AppUiState? {
    if (currentDevice != askedOn) return null
    if (!stillAllowed) return copy(fieldServiceLoading = false)
    val loaded = answer.getOrNull()
    if (loaded != null) return withFieldServiceLoaded(loaded, picked, drafts).copy(fieldServiceLoading = false)
    val failure = answer.exceptionOrNull() ?: return null
    // The month on screen and anything typed into it stay: a failure (a 500 too) can be retried.
    return copy(fieldServiceLoading = false, error = readable(failure))
}

/** The shown month's year, or 0 before WordPress has named a month. */
internal fun fieldServiceYear(state: AppUiState): Int = shownFieldServicePeriod(state)?.second ?: 0

/** The shown month, or 0 before WordPress has named one. */
internal fun fieldServiceMonthValue(state: AppUiState): Int = shownFieldServicePeriod(state)?.first ?: 0

internal fun resumedDisconnectedState(
    currentState: AppUiState,
    recoveryMessage: String?,
): AppUiState? {
    if (
        currentState.session == null &&
        !currentState.connectionTemporarilyLocked &&
        recoveryMessage == null
    ) {
        return null
    }
    return AppUiState(
        textScale = currentState.textScale,
        error = recoveryMessage ?: MOBILE_PAIRING_REQUIRED_MESSAGE,
    )
}

class AppViewModel(application: Application) : AndroidViewModel(application) {
    // Built on first use, which is the connection read off the main thread as the app opens:
    // the client's Keystore handles are slow to open on a cold start.
    private val api: MobileApiClient by lazy { MobileApiProvider.get(application) }
    private val deviceSecurityPolicy: DeviceSecurityPolicy =
        DeviceSecurityPolicyProvider.get(application)
    private val notificationCoordinator: ParticipantNotificationCoordinator by lazy {
        ParticipantNotificationCoordinator(application)
    }
    /**
     * A connect link that arrived while the connection was still being read, and whether it
     * came back with a restored activity; used once the connection has been read.
     */
    private var connectLinkWhileReading: Pair<String, Boolean>? = null

    /** A notification asked for the Overview while the connection was still being read. */
    private var overviewWhileReading = false

    /** A notification asked for the Inbox while the connection was still being read. */
    private var inboxWhileReading = false
    /** A notification asked for Field service while the connection was still being read. */
    private var fieldServiceWhileReading = false
    /** A notification about a schedule that is not published yet, tapped while the connection was still being read. */
    private var scheduleItemWhileReading: ScheduleItemLink? = null
    private val inboxFeedOrder = InboxFeedOrder.shared

    /** The app came to the front while the connection was still being read. */
    private var resumedWhileReading = false
    /** Set when openConnection() just opened a connected session without a queued resume. */
    private var justOpenedConnection = false
    private val jobs = ViewModelJobRegistry()

    /**
     * WordPress said this phone leads no group: the load that reads GET /me again does not read
     * the month as it ends, so a /me that still names the group cannot start a loop of refusals.
     */
    private var groupMonthRefusedBeforeLoad = false

    /**
     * Counts WordPress's "you lead no group" refusals. A full load whose GET /me answered before
     * the latest one does not put back the group that answer still names (see
     * [profileAfterParticipantLoad]); the next full load reads it again.
     */
    private var groupLeaderRefusals = 0L

    /** Full loads (loadConnectedData) under way: one reads GET /me again and, as it ends, the month. */
    private var fullLoadsRunning = 0

    /** How many changes had been made here as the last of them was sent (see [AdminOverviewUiState]). */
    private var changesAtLastLoad = 0

    /** Reads of the map card requests under way beside everything else (see [readCardRequestsAgain]). */
    private var cardRequestReads = 0

    /** Which read of the schedule is shown, so an older answer does not take its place. */
    private val scheduleReads = ScheduleReadOrder()
    private val reminderReads = ReminderReadOrder()

    /**
     * The group's month was asked for while a read of it, a save or a full load was under way:
     * it is read once that is over (see [readPendingGroupMonth]), not skipped.
     */
    private var groupMonthReadPending = false

    /**
     * Counts territory servant changes: each servant write as it starts, and each servant state
     * shown from a reload or when the tools close. A full load that started before the latest
     * one keeps what is shown rather than put back its own, possibly older, answer.
     */
    private var territoryServantGeneration = 0L
    /**
     * Counts changes to the publisher's own cards: each return or request as it starts, and each
     * list shown from their reload. A full load that started before the latest one keeps what is
     * shown rather than put back its own, possibly older, answer.
     */
    private var personalTerritoriesGeneration = 0L
    private val offlineMaps: OfflineTerritoryMapStore by lazy { OfflineTerritoryMapStore(application) }
    private val offlineSnapshot: OfflineSnapshotStore by lazy { OfflineSnapshotStore(application) }

    /** The pinned notice's files ([pinnedFiles]) by the newest answer; null until there is one. No other file is kept on the phone. */
    @Volatile
    private var pinnedFileIds: Set<String>? = null

    /** The erase count of the saved copies when the notices were last read to be saved; null when they were not. */
    private var noticesSavedAtErase: Long? = null

    /** Only the newest read or save of the household record updates its card. */
    private var selfEmergencyGeneration = 0

    /** Raised as the family saves or confirms its emergency info: GET /me read before that still asks for it. */
    private var emergencyInfoAnswers = 0

    /** Only the newest read of GET /overview/admin is shown: one asked for before a save counts too few. */
    private var adminOverviewGeneration = 0

    /**
     * Counts the reads of Pioneer hours and its closings: an answer asked for before the screen
     * was closed, or before another service year was asked for, is not shown.
     */
    private var pioneerHoursGeneration = 0

    /** Orders the log's answers for the Field service goal card, apart from the screen's own counter. */
    private val pioneerSummaryAnswers = PioneerSummaryAnswers()
    private val offlineCopyPreference: OfflineCopyPreferenceStore by lazy {
        OfflineCopyPreferenceStore(application)
    }
    private val textScalePreference: TextScalePreferenceStore by lazy {
        TextScalePreferenceStore(application)
    }
    private var offlineMapsRemoval: Job? = null
    private var connectionCleanup: Job? = null
    private var attendanceReloadRequested = false
    /** The connection [ViewModelJobSlot.ATTENDANCE_GRAPH] loads for. */
    private var attendanceGraphDeviceId: String? = null
    private var attendanceGraphReloadRequested = false
    private var lastLoadStartedAt: Long? = null

    /** When the last read of the congregation messages that was answered began, in a full load or on its own. */
    private var messagesReadStartedAt: Long? = null

    /** A read of the messages alone is under way. */
    private var messagesReading = false

    /** Counts the reads and the changes of what waits for approval: an answer to an older one says nothing. */
    private var noticeProposalsGeneration = 0

    /** When a tapped notification asked for the messages; null once a read that began later has them. */
    private var messagesAskedAt: Long? = null
    private var lastObservedNotificationPermission: NotificationPermissionState? = null
    private val notificationPrompts: NotificationPromptStore by lazy {
        NotificationPromptStore(application)
    }

    /** Android's last word on whether the notification dialog follows a refusal; only an activity can ask. */
    @Volatile
    private var notificationRationale = false

    /**
     * Android's notification dialog was asked for and hasn't answered. A second
     * request meanwhile would be answered at once with nothing shown, which the
     * app would read as Android no longer asking, so it waits for the answer.
     */
    private var notificationRequestOpen = false

    /**
     * A load of the connection's data has finished since this connection
     * opened. Observable, so the one-time notification ask can follow it.
     */
    var connectedLoadFinished: Boolean by androidx.compose.runtime.mutableStateOf(false)
        private set

    /**
     * How far the first load has got, for the start-up progress bar. A later refresh does not
     * move it.
     */
    internal var startupMeter by androidx.compose.runtime.mutableStateOf(StartupMeter())
        private set

    /**
     * The connection whose assignments a load has read in this run, so whether
     * the plugin sends "1 day before" is known for it.
     */
    private var assignmentsReadFor: String? = null

    /**
     * Reminders were just turned on from Android's dialog, and the app is about
     * to come back from it: a reload that return starts keeps the notice saying so.
     */
    private var keepNoticeOnResume = false

    private var shownState: AppUiState by androidx.compose.runtime.mutableStateOf(AppUiState(connectionReading = true))

    /**
     * What the app shows. Every change goes through this setter, so whichever way the person
     * leaves Territories, its dialog closes too (see [withoutHiddenTerritoryDialog]), and so does
     * the family's emergency info with More or the Overview (see [withoutLeftHouseholdEmergency]).
     */
    var state: AppUiState
        get() = shownState
        private set(value) {
            shownState = value.withoutHiddenTerritoryDialog().withoutHiddenDirectoryDialog().withoutLeftHouseholdEmergency().withScheduleStanding().withNormalizedNoticeWarning(shownState)
            // A read still on its way belongs to the record that just closed.
            if (value.selfEmergency != null && shownState.selfEmergency == null) selfEmergencyGeneration += 1
            // Session sign-out, lock, or device switch immediately drops isolated group report drafts.
            val activeDeviceId = shownState.session?.deviceId
            if (
                shownState.session == null ||
                shownState.connectionTemporarilyLocked ||
                activeDeviceId != lastFieldServiceDraftDeviceId
            ) {
                if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
            }
            lastFieldServiceDraftDeviceId = activeDeviceId
        }

    /** The connection [fieldServiceDraftState] was typed on. */
    private var lastFieldServiceDraftDeviceId: String? = null

    /**
     * Pending in-memory group report drafts for the current period; kept apart from [state]
     * so typing in [FieldServiceScreen] does not copy [AppUiState] or recompose the root app tree.
     */
    var fieldServiceDraftState: FieldServiceDraftState by androidx.compose.runtime.mutableStateOf(FieldServiceDraftState())
        private set

    private fun AppUiState.withNormalizedNoticeWarning(previous: AppUiState): AppUiState {
        val keepWarning = notice != null &&
            noticeWarning &&
            !(previous.notice != null && previous.noticeWarning && notice != previous.notice)
        return if (keepWarning == noticeWarning) this else copy(noticeWarning = keepWarning)
    }

    /**
     * The connection is taking a while to read as the app opens, so the start-up view may show.
     * One clock, started with the view model, for MainActivity's first-frame hold (which keeps
     * Android's icon screen up until then) and the app's OpeningGate.
     */
    var openingRevealed: Boolean by androidx.compose.runtime.mutableStateOf(false)
        private set

    private val monthlyReportPrompt: MonthlyReportPromptStore by lazy {
        MonthlyReportPromptStore(application)
    }

    /** The month the Overview's report card was hidden for; kept apart from [state], which is replaced wholesale. */
    var monthlyReportPromptHiddenFor: YearMonth? by androidx.compose.runtime.mutableStateOf(null)
        private set

    fun hideMonthlyReportPrompt() {
        val month = YearMonth.now()
        if (!monthlyReportPrompt.hideFor(month)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        monthlyReportPromptHiddenFor = month
    }

    /** The month whose missing reports were hidden from the administrator's Overview. */
    var missingReportsHiddenFor: YearMonth? by androidx.compose.runtime.mutableStateOf(null)
        private set

    /** Takes "Reports missing" off the Overview until next month's are due, on the congregation's [today]. */
    fun hideMissingReports(today: LocalDate) {
        if (!state.canHideMissingReports()) return
        val month = dueReportsMonth(today)
        if (!monthlyReportPrompt.hideMissingReportsFor(month)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        missingReportsHiddenFor = month
        state = state.copy(notice = MISSING_REPORTS_HIDDEN_NOTICE)
    }

    /**
     * A full load also reads the phone's own reports, so the Overview's card can ask
     * for one only when WordPress says it is due; not while the card is hidden.
     */
    private fun reportPromptWanted(): Boolean =
        monthlyReportPromptVisible(monthlyReportPromptHiddenFor, LocalDate.now())

    val suggestedDeviceName: String = buildString {
        append(Build.MANUFACTURER.replaceFirstChar { it.uppercase() })
        append(' ')
        append(Build.MODEL)
    }.trim().take(120)

    private val adminAccess = AdminAccessGuard(
        scope = viewModelScope,
        message = ::insecureAdminAccessMessage,
        ask = { api.backgroundCredentialAccessState() },
        connection = { state.session?.deviceId },
        clear = ::clearInsecureAdminScreens,
        // An earlier failure may have emptied the screens.
        onGoodAfterAll = { if (!hasConnectedData()) startRefresh(automatic = false) },
    )

    /** While it is not known whether this administrator phone may show its data, the app shows none of it. */
    val connectedDataHidden: Boolean get() = adminAccess.hidesScreens

    init {
        // Report PDFs hold publisher names; one left over from an earlier session is removed.
        viewModelScope.launch(Dispatchers.IO) { SharedReportFiles.purge(application.cacheDir) }
        viewModelScope.launch {
            kotlinx.coroutines.delay(
                startupConnectionRevealMillis(androidSplashScreen = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S).toLong(),
            )
            if (state.connectionReading) openingRevealed = true
        }
        // The connection is read off the main thread; the start-up view shows if it takes a while.
        viewModelScope.launch {
            openConnection(withContext(Dispatchers.IO) { readConnectionAtOpen() })
        }
    }

    /** What the app reads before it can show anything of the connection: Keystore and disk only. */
    private class ConnectionAtOpen(
        val session: MobileSession?,
        val locked: Boolean,
        val recoveryMessage: String?,
        val keepOfflineCopy: Boolean,
        val textScale: TextScale,
        val monthlyReportPromptHiddenFor: YearMonth?,
        val missingReportsHiddenFor: YearMonth?,
        /** The connection's reminder settings, which are kept encrypted too; null without a connection. */
        val reminders: ParticipantReminderUiState?,
        val messageNotifications: MessageNotificationUiState,
        val inboxNotifications: InboxNotificationUiState,
        val instantAlerts: InstantAlertUiState,
        val notificationAccess: NotificationAccessUiState,
    )

    private fun readConnectionAtOpen(): ConnectionAtOpen {
        notificationCoordinator.reconcilePendingCleanup()
        val session = api.currentSession()
        // Read after the session, which is what sets it.
        val locked = api.isCredentialDeviceLocked()
        val credentialAccessState = if (session != null) {
            api.backgroundCredentialAccessState()
        } else {
            if (locked) api.primeCredentialAccessState(DeviceMode.ADMIN)
            null
        }
        val activeSession = session?.takeUnless { locked }
        val reminders = activeSession?.let {
            currentReminderUiState(
                session = it,
                exactLeadTimesSupported = null,
                credentialAccessState = credentialAccessState,
            )
        }
        return ConnectionAtOpen(
            session = session,
            locked = locked,
            recoveryMessage = api.startupRecoveryError?.userMessage,
            keepOfflineCopy = offlineCopyPreference.keepCopy(),
            textScale = textScalePreference.textScale(),
            monthlyReportPromptHiddenFor = monthlyReportPrompt.hiddenFor(),
            missingReportsHiddenFor = monthlyReportPrompt.missingReportsHiddenFor(),
            reminders = reminders,
            messageNotifications = readMessageNotificationState(),
            inboxNotifications = readInboxNotificationState(),
            instantAlerts = readInstantAlertState(),
            notificationAccess = readNotificationAccessState(
                current = NotificationAccessUiState(),
                remindersAvailable = reminders?.available == true,
                sessionScopes = activeSession?.scopes,
                showRationale = notificationRationale,
            ),
        )
    }

    /**
     * The connection has been read: the app shows the locked screen, the pairing screen or the
     * connected app, and its first load starts, exactly as when it was read before the first frame.
     */
    private fun openConnection(opening: ConnectionAtOpen) {
        monthlyReportPromptHiddenFor = opening.monthlyReportPromptHiddenFor
        missingReportsHiddenFor = opening.missingReportsHiddenFor
        val session = opening.session
        val opened = when {
            opening.locked -> AppUiState(
                connectionTemporarilyLocked = true,
                error = ADMIN_DEVICE_LOCKED_MESSAGE,
            )
            session != null -> AppUiState(
                session = session.toAppSession(),
                tab = defaultTab(session.scopes, administrator = session.mode == DeviceMode.ADMIN),
                // Read with the session: a connected, unlocked phone always has them.
                reminders = opening.reminders ?: ParticipantReminderUiState(),
            )
            else -> AppUiState(error = opening.recoveryMessage)
        }
        val notificationAccess = if (
            notificationRationale && opening.notificationAccess.status == NotificationAccess.REFUSED
        ) {
            opening.notificationAccess.copy(status = NotificationAccess.ASK)
        } else {
            opening.notificationAccess
        }
        state = opened.copy(
            textScale = opening.textScale,
            storage = opened.storage.copy(keepOfflineCopy = opening.keepOfflineCopy),
            messageNotifications = opening.messageNotifications,
            inboxNotifications = opening.inboxNotifications,
            instantAlerts = opening.instantAlerts,
            notificationAccess = notificationAccess,
        )
        session?.takeIf { state.session != null }?.let(::restoreSavedCopy)
        // The site can end this phone's connection while the app is closed. What the
        // connection saved here goes with it, before the pairing screen shows.
        if (canBeginPairing(state)) clearConnectionLocalData()
        if (state.session != null) startRefresh(automatic = false, startup = true)
        // The return that came while reading, first, as it came first: a return can replace the
        // whole state, which would wipe what a link left. A connected phone gets it from the app's
        // lifecycle observer, registered again for the new connection and told the app is resumed;
        // a locked or disconnected phone has no new connection, so it is run here.
        if (resumedWhileReading) {
            resumedWhileReading = false
            if (state.session == null) onResume()
        } else if (state.session != null) {
            // The lifecycle observer re-registers on the first connected frame and
            // immediately fires ON_RESUME; openConnection() just read the session,
            // reminders, and started the startup refresh, so skip duplicating them.
            justOpenedConnection = true
        }
        // What the activity handed over meanwhile, now that it can be read against the connection.
        connectLinkWhileReading?.let { (link, restored) ->
            connectLinkWhileReading = null
            receiveConnectLink(link, restored)
        }
        if (overviewWhileReading) {
            overviewWhileReading = false
            openAssignmentOverview()
        }
        if (inboxWhileReading) {
            inboxWhileReading = false
            openInbox()
        }
        if (fieldServiceWhileReading) {
            fieldServiceWhileReading = false
            openFieldService()
        }
        scheduleItemWhileReading?.let { item ->
            scheduleItemWhileReading = null
            openScheduleItem(item)
        }
        openAskedNotices()
    }

    fun pair(
        server: String,
        code: String,
        mode: DeviceMode,
        deviceName: String,
    ) {
        if (!canBeginPairing(state)) return
        val details = try {
            PairingPayloadParser.fromManual(server, code, mode)
        } catch (error: IllegalArgumentException) {
            state = state.copy(error = error.message, notice = null)
            return
        }
        adminPairingBlockReason(
            mode = details.mode,
            sdkInt = Build.VERSION.SDK_INT,
            deviceSecure = deviceSecurityPolicy.isDeviceSecure(),
        )?.let { reason ->
            state = state.copy(
                error = when (reason) {
                    AdminPairingBlockReason.ANDROID_VERSION ->
                        ADMIN_ANDROID_VERSION_MESSAGE
                    AdminPairingBlockReason.SCREEN_LOCK ->
                        ADMIN_DEVICE_SECURITY_MESSAGE
                },
                notice = null,
            )
            return
        }
        if (deviceName.isBlank()) {
            state = state.copy(error = "Give this phone a recognisable name.", notice = null)
            return
        }
        state = state.copy(pairing = true, error = null, notice = null)
        viewModelScope.launch {
            try {
                // What the connection before this one left is gone before the new one is stored: a
                // return to the app can open the new one as soon as it is there.
                connectionCleanup?.join()
                val session = api.pair(details, deviceName, BuildConfig.VERSION_NAME)
                if (rejectInsecureAdminPairing(session)) return@launch
                // Also when a cleanup started while this phone was connecting.
                connectionCleanup?.join()
                state = AppUiState(
                    session = session.toAppSession(),
                    tab = defaultTab(session.scopes, administrator = session.mode == DeviceMode.ADMIN),
                    textScale = state.textScale,
                    loading = true,
                    startupLoad = true,
                    // The person's own setting outlasts a disconnect.
                    storage = StorageUiState(keepOfflineCopy = offlineCopyPreference.keepCopy()),
                )
                startupMeter = StartupMeter()
                // Stored with the connection, so it outlasts the app being ended before the first load.
                withContext(Dispatchers.IO) {
                    notificationCoordinator.setReminderDefaultsDue(true)
                }
                connectedLoadFinished = false
                refreshNotificationAccess()
                loadConnectedData()
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                state = state.copy(pairing = false, error = readable(error))
            }
        }
    }

    fun refresh() = startRefresh(automatic = false)

    /** A start screen showed its own content during the start-up load (see AppUiState.startupScreenShown). */
    fun markStartupScreenShown() {
        if (state.startupLoad && !state.startupScreenShown) state = state.copy(startupScreenShown = true)
    }

    /**
     * A reload the app starts by itself (returning to the app, a new site day).
     * The server allows each phone 480 reads and 60 changes per 15 minutes and a
     * full reload is ten to fifteen reads, so these never repeat a recent load and
     * stay quiet when that limit is reached while data is already on screen.
     */
    fun refreshAutomatically() = startRefresh(automatic = true)

    /** [startup] marks the load the app starts as it opens; every other load is a reload. */
    private fun startRefresh(automatic: Boolean, keepNotice: Boolean = false, startup: Boolean = false) {
        if (state.session == null) return
        if (blockInsecureAdminAccess(state.session?.mode) { startRefresh(automatic, keepNotice, startup) }) return
        if (state.loading) return
        viewModelScope.launch {
            // A new start-up load starts its bar again; one already running keeps its own.
            if (startup && !state.startupLoad) startupMeter = StartupMeter()
            state = state.copy(
                loading = true,
                // A refresh that gets in while the first load still runs doesn't end it.
                startupLoad = startup || state.startupLoad,
                error = null,
                swap = null,
                adminDataFresh = false,
            )
            loadConnectedData(keepNotice = keepNotice, automatic = automatic)
        }
    }

    fun onResume() {
        // The app is still opening: the return is handled once the connection has been read.
        if (state.connectionReading) {
            resumedWhileReading = true
            return
        }
        if (justOpenedConnection) {
            justOpenedConnection = false
            return
        }
        val keepNotice = keepNoticeOnResume
        keepNoticeOnResume = false
        val session = api.currentSession()
        if (session == null) {
            val recoveryMessage = api.startupRecoveryError?.userMessage
            if (recoveryMessage != null) {
                disposeTerritoryDetail(cancelRequest = true)
                clearConnectionLocalData()
                state = AppUiState(textScale = state.textScale, error = recoveryMessage)
                return
            }
            if (api.isCredentialDeviceLocked()) {
                disposeTerritoryDetail(cancelRequest = true)
                state = AppUiState(
                    textScale = state.textScale,
                    connectionTemporarilyLocked = true,
                    error = ADMIN_DEVICE_LOCKED_MESSAGE,
                )
                return
            }
            resumedDisconnectedState(
                currentState = state,
                recoveryMessage = null,
            )?.let { disconnectedState ->
                disposeTerritoryDetail(cancelRequest = true)
                clearConnectionLocalData()
                state = disconnectedState
            }
            return
        }
        // Back from a locked credential, or on another connection: this run's first load of it is
        // the start-up load, with the copy saved on the phone shown meanwhile, as when the app opens.
        val firstLoadHere = state.connectionTemporarilyLocked || state.session?.deviceId != session.deviceId
        if (firstLoadHere) {
            disposeTerritoryDetail(cancelRequest = true)
            state = AppUiState(
                session = session.toAppSession(),
                tab = defaultTab(session.scopes, administrator = session.mode == DeviceMode.ADMIN),
                textScale = state.textScale,
                reminders = ParticipantReminderUiState(
                    available = ParticipantNotificationContract.canReceiveReminders(session),
                    checksAfterUnlock = session.mode == DeviceMode.ADMIN,
                ),
                // As when the app opens: the person's own setting, not the default, says whether
                // a copy is kept and read.
                storage = StorageUiState(keepOfflineCopy = offlineCopyPreference.keepCopy()),
            )
            // Not the bar of the run before the lock or the other connection.
            startupMeter = StartupMeter()
            restoreSavedCopy(session)
            // Tapped while the connection could not be read yet.
            openAskedNotices()
        } else {
            val scopesChanged = state.session?.scopes != session.scopes
            val nextScopes = if (scopesChanged) session.scopes else {
                state.profile?.scopes ?: session.scopes
            }
            if (!state.keepsOpenTerritoryCard(nextScopes)) {
                disposeTerritoryDetail(cancelRequest = true)
            }
            val nextProfile = state.profile.takeUnless { scopesChanged }
            // The screen lock may have been removed in Android's settings: a group leader's
            // reports then leave the phone's memory at once.
            val deviceSecure = if (session.mode == DeviceMode.PARTICIPANT) {
                deviceSecurityPolicy.isDeviceSecure()
            } else {
                state.deviceSecure
            }
            val groupReportsPermitted = groupReportsAccess(
                administrator = session.mode == DeviceMode.ADMIN,
                scopes = nextScopes,
                groupLeader = nextProfile?.groupLeader,
                deviceSecure = deviceSecure,
            ) == GroupReportsAccess.SHOWN
            state = state.withAttendanceFor(
                administrator = session.mode == DeviceMode.ADMIN,
                scopes = nextScopes,
                profile = nextProfile,
            ).copy(
                session = session.toAppSession(),
                profile = nextProfile,
                territories = state.territories.takeIf {
                    canViewTerritoryCards(nextScopes)
                },
                territoryRequests = state.territoryRequests.takeIf {
                    canRequestTerritories(nextScopes)
                },
                territoryRequestCards = state.territoryRequestCards.takeIf {
                    canRequestTerritories(nextScopes)
                },
                fieldService = state.fieldService.takeIf { groupReportsPermitted },
                // What was typed into those reports goes with them.
                fieldServiceUnsaved = state.fieldServiceUnsaved && groupReportsPermitted,
                // An elder's Shepherding calls and notes, as his group's reports, go with the screen lock.
                shepherding = state.shepherding.takeIf {
                    state.copy(session = session.toAppSession(), profile = nextProfile, deviceSecure = deviceSecure)
                        .canManageShepherding()
                },
                deviceSecure = deviceSecure,
                directory = state.directory.takeIf {
                    canViewDirectory(nextScopes)
                },
                emergency = state.emergency.takeIf {
                    canViewEmergency(nextScopes)
                },
                emergencyContacts = state.emergencyContacts.takeIf { canViewEmergency(nextScopes) },
                emergencyManage = if (canViewEmergency(nextScopes)) state.emergencyManage else EmergencyManageUiState(),
                families = state.families.takeIf { canViewEmergency(nextScopes) },
                selfEmergency = state.selfEmergency.takeIf {
                    canViewOwnHouseholdEmergency(nextScopes)
                },
                tab = state.tab.takeIf { it in state.copy(profile = nextProfile).tabsFor(nextScopes) }
                    ?: defaultTab(nextScopes, administrator = session.mode == DeviceMode.ADMIN),
            ).withValidatedDirectoryDialog()
            // What was typed into those reports goes with them.
            if (!groupReportsPermitted && fieldServiceDraftState.isNotEmpty()) {
                fieldServiceDraftState = FieldServiceDraftState()
            }
            // A report PDF being prepared or waiting for the share sheet goes with the month.
            if (session.mode == DeviceMode.PARTICIPANT && !groupReportsPermitted && state.holdsGroupReports()) {
                dropGroupReports(dropLeadership = false)
            }
        }
        if (state.reminders.available &&
            notificationCoordinator.permissionState() != lastObservedNotificationPermission
        ) {
            onNotificationPermissionChanged()
        } else {
            refreshReminderState()
        }
        refreshMessageNotificationState()
        refreshInboxNotificationState()
        refreshInstantAlertState()
        // Back from Android's settings, where notifications may have been turned on or off.
        refreshNotificationAccess()
        // A screen lock is removed in Android's settings, so the app is always
        // coming back when it has gone. Checked on every return, not only when
        // a refresh is due.
        if (
            blockInsecureAdminAccess(session.mode) {
                keepNoticeOnResume = keepNotice
                onResume()
            }
        ) {
            return
        }
        if (session.mode == DeviceMode.ADMIN) {
            refreshAdminCredentialAccessOnResume(session)
        }
        // On every return: a channel allowed or turned off in Android's settings changes what is pushed.
        PushSync.requestOnReturn(getApplication())
        // On every return, not only when a refresh is due: the day may have changed.
        refreshOpenPioneerHours()
        if (
            shouldRefreshOnResume(
                lastLoadStartedAt = lastLoadStartedAt,
                now = SystemClock.elapsedRealtime(),
                hasData = hasConnectedData(),
            )
        ) {
            startRefresh(automatic = true, keepNotice = keepNotice, startup = firstLoadHere)
        } else {
            if (state.showsPioneerHoursSummary()) loadPioneerHoursSummary()
            if (state.fieldService == null && state.groupMonthWantedOnPage()) {
                // Back from Android's settings with a screen lock set: the group's reports load now.
                refreshGroupFieldService()
            } else if (
                state.tab == AppTab.SHEPHERDING &&
                state.shepherding?.bundle == null &&
                state.shepherding?.loading != true &&
                state.canManageShepherding()
            ) {
                // So do an elder's Shepherding calls.
                refreshShepherding()
            }
        }
    }

    fun selectTab(tab: AppTab) {
        // Looked at before the screen changes, so a screen never opens on data
        // loaded while the phone still had its screen lock. Settings stays
        // reachable, to disconnect the phone.
        val blocked = blockInsecureAdminAccess(state.session?.mode) { selectTab(tab) }
        val scopes = state.profile?.scopes ?: state.session?.scopes.orEmpty()
        if (tab !in state.tabsFor(scopes)) return
        if (tab != AppTab.TERRITORIES) closeTerritoryCard()
        val previousTab = state.tab
        // Another visit to the Notice board than the one a tapped notification opened.
        val opensAfresh = tab != previousTab || state.moreOpen || state.inboxOpen
        state = state.withoutPendingInboxRequest().copy(
            tab = tab,
            tappedNotices = if (opensAfresh) TappedNotices.NONE else state.tappedNotices,
            inboxOpen = false,
            moreOpen = false,
            cardRequests = null,
            emergencyContacts = state.emergencyContacts.takeIf { tab == AppTab.EMERGENCY },
        )
        if (blocked) return
        // Attendance is read when it is opened, not on every refresh of the other screens.
        if (tab == AppTab.ATTENDANCE) {
            selectAttendanceWeek(attendanceWeek())
            if (state.attendanceGraphShown) loadAttendanceGraph(force = false)
        }
        // So is the phone's own report, which the Field service page opens on.
        if (tab == AppTab.FIELD_SERVICE && state.selfReports == null) loadSelfReports()
        // And the publisher's applications for auxiliary pioneer service, each time it opens.
        if (tab == AppTab.FIELD_SERVICE) loadAuxiliaryPioneerForm()
        if (tab == AppTab.FIELD_SERVICE) loadPioneerHoursSummary()
        // A group leader's month is read only here, each time the page opens (and when it is
        // open as a load ends), never with the phone's other data; without a lock it leaves memory.
        if (tab == AppTab.FIELD_SERVICE && state.session?.mode == DeviceMode.PARTICIPANT) {
            recheckGroupLeaderScreenLock()
            val opened = previousTab != AppTab.FIELD_SERVICE || state.fieldService == null
            if (opened && state.groupMonthWantedOnPage()) refreshGroupFieldService()
        }
        if (
            tab == AppTab.FIELD_SERVICE &&
            state.session?.mode == DeviceMode.ADMIN &&
            state.fieldService == null &&
            canViewFieldService(scopes) &&
            AppTab.FIELD_SERVICE !in state.secondaryTabsLoading
        ) {
            refreshGroupFieldService()
        }
        if (tab == AppTab.TERRITORIES && AppTab.TERRITORIES !in state.secondaryTabsLoading) {
            val needsPortfolio = canViewTerritoryCards(scopes) && state.territories == null && state.territoryServant == null
            if (needsPortfolio) refreshTerritoriesTab()
        }
        if (tab == AppTab.DIRECTORY && state.directory == null && canViewDirectory(scopes) && AppTab.DIRECTORY !in state.secondaryTabsLoading) {
            refreshDirectoryTab()
        }
        if (tab == AppTab.EMERGENCY && state.emergency == null && canViewEmergency(scopes) && AppTab.EMERGENCY !in state.secondaryTabsLoading) {
            refreshEmergencyTab()
        }
        if (tab == AppTab.HALL_DUTIES && state.hallDuties == null && AppTab.HALL_DUTIES !in state.secondaryTabsLoading) {
            refreshHallDutiesTab()
        }
        if (tab == AppTab.CONNECT) refreshConnect()
        if (tab == AppTab.REQUESTS) refreshRequests()
        if (tab == AppTab.FIELD_SERVICE_MEETINGS) refreshFieldServiceMeetings()
        if (tab == AppTab.PUBLIC_WITNESSING) refreshPublicWitnessing()
        if (tab == AppTab.MAINTENANCE) refreshMaintenance()
        if (tab == AppTab.SHEPHERDING) {
            // An elder's publisher phone reads its screen lock again first (see refreshShepherding).
            if (state.shepherdingAccess() != ShepherdingAccess.NONE) refreshShepherding()
            if (state.canManageGroupVisits()) refreshGroupVisits()
        }
        if (tab == AppTab.SPECIAL_EVENTS) refreshSpecialEvents()
        if (tab == AppTab.FAMILIES) refreshFamilies()
        // What waits for approval is read each time the board opens, and never kept on the phone.
        if (tab == AppTab.MESSAGES && opensAfresh) readNoticeProposalsAsBoardOpens()
    }

    /**
     * A connect link opened this app. It is only read here: the pairing
     * screen shows the website it leads to and the person taps Connect.
     *
     * [restored] is true when Android recreated the app (for example after
     * closing it in the background) and handed the link back: the review that
     * was showing comes back, but a link that is no longer needed, because the
     * phone has connected since, is dropped without the "not used" dialog.
     */
    fun receiveConnectLink(raw: String, restored: Boolean = false) {
        if (state.connectionReading) {
            connectLinkWhileReading = raw to restored
            return
        }
        when (connectLinkArrival(state, restored)) {
            // Whatever the link holds, a connected phone does not use it, and
            // the dialog outlasts the start-up load that clears errors.
            ConnectLinkArrival.ALREADY_CONNECTED -> {
                state = state.copy(connectLinkNotUsed = true)
                return
            }
            ConnectLinkArrival.IGNORED -> return
            ConnectLinkArrival.REVIEW -> Unit
        }
        state = try {
            state.copy(incomingConnectLink = PairingPayloadParser.fromConnectLink(raw), error = null, notice = null)
        } catch (error: IllegalArgumentException) {
            state.copy(error = error.message, notice = null)
        }
    }

    fun dismissConnectLinkNotUsed() {
        if (state.connectLinkNotUsed) state = state.copy(connectLinkNotUsed = false)
    }

    /** The pairing screen has taken the incoming link into its form. */
    fun incomingConnectLinkShown() {
        if (state.incomingConnectLink != null) state = state.copy(incomingConnectLink = null)
    }

    fun refreshConnectLinks() {
        val session = api.currentSession() ?: return
        if (state.connectLinkBusy || !state.canManageConnectLinks()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.loadingConnectLinks()
        viewModelScope.launch {
            val result = captureRequest { api.connectLinks() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            state = state.withConnectLinksAnswer(result, ::connectLinkError)
        }
    }

    /**
     * Make a connect link for [participantId]'s Android phone. A plugin whose list says webCodes
     * (0.1.230) is told the device and decides from the person whether the link is a publisher's
     * or an administrator's; an older one is sent the participant alone and makes a publisher's.
     */
    fun createConnectLink(participantId: String) {
        val session = api.currentSession() ?: return
        if (state.connectLinkBusy || !state.canManageConnectLinks() || !state.mayConnect(participantId)) return
        if (blockInsecureAdminAccess(session.mode)) return
        val namesDevice = state.connectNamesDevice()
        state = state.creatingConnect()
        viewModelScope.launch {
            val created = captureRequest { api.createConnectLink(participantId, namesDevice) }
            created.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // The list then shows the new link as waiting, or one not shown here as revoked.
            val overview = if (connectListChangedBy(created)) captureRequest { api.connectLinks() }.getOrNull() else null
            if (answerArrivedTooLate(session)) return@launch
            state = state.withConnectLinkAnswer(created, overview, ::connectCreateError)
        }
    }

    /**
     * Make a one-time code for [participantId]'s iPhone/iPad web app (plugin 0.1.230): only on a
     * site whose overview says it can serve the web app, so an older plugin is never asked.
     * WordPress decides from the person whether it is a publisher's or an administrator's.
     */
    fun createWebCode(participantId: String) {
        val session = api.currentSession() ?: return
        if (state.connectLinkBusy || !state.canCreateWebCodes() || !state.mayConnect(participantId)) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.creatingConnect()
        viewModelScope.launch {
            val created = captureRequest { api.createWebCode(participantId) }
            created.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // The list then shows the new code as waiting, or one not shown here as revoked.
            val overview = if (connectListChangedBy(created)) captureRequest { api.connectLinks() }.getOrNull() else null
            if (answerArrivedTooLate(session)) return@launch
            state = state.withWebCodeAnswer(created, overview, ::connectCreateError)
        }
    }

    fun revokeConnectLink(linkId: String) {
        val session = api.currentSession() ?: return
        if (state.connectLinkBusy || !state.canManageConnectLinks()) return
        if (blockInsecureAdminAccess(session.mode)) return
        // A link or a code, a publisher's or an administrator's: the same route revokes each; the
        // words say which.
        val listed = state.connectLinks?.links?.firstOrNull { it.id == linkId }
        val madeLink = state.createdConnectLink?.takeIf { it.id == linkId }
        val madeCode = state.createdWebCode?.takeIf { it.id == linkId }
        val clientType = listed?.clientType ?: if (madeCode != null) ConnectClientType.WEB else ConnectClientType.ANDROID
        val kind = listed?.kind ?: madeLink?.kind ?: madeCode?.kind ?: ConnectKind.PUBLISHER
        state = state.copy(connectLinkBusy = true, error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { api.revokeConnectLink(linkId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // A refused revoke (the link was used meanwhile, say) shows the list as it is now.
            val overview = result.getOrNull() ?: captureRequest { api.connectLinks() }.getOrNull()
            if (answerArrivedTooLate(session)) return@launch
            state = state.copy(
                connectLinkBusy = false,
                connectLinks = overview ?: state.connectLinks,
                connectLinksError = state.connectLinksError.takeIf { overview == null },
                createdConnectLink = state.createdConnectLink?.takeUnless { it.id == linkId && result.isSuccess },
                createdWebCode = state.createdWebCode?.takeUnless { it.id == linkId && result.isSuccess },
                notice = connectRevokedNotice(clientType, kind).takeIf { result.isSuccess },
                error = result.exceptionOrNull()?.let { connectRevokeFailureMessage(it, clientType, kind) ?: connectLinkError(it) },
            )
        }
    }

    /** Forget the link or code just made once its card is closed. */
    fun dismissCreatedConnectLink() {
        if (state.createdConnectLink != null || state.createdWebCode != null) {
            state = state.copy(createdConnectLink = null, createdWebCode = null)
        }
    }

    private fun connectLinkError(error: Throwable): String =
        if (error.isMissingRoute()) CONNECT_LINKS_UPDATE_MESSAGE else readable(error)

    private fun connectCreateError(error: Throwable): String =
        connectCreateFailureMessage(error) ?: connectLinkError(error)

    /**
     * More > Connect, opened or pulled down: its connect links (when this phone makes them) and
     * its app connections. Asked for by the person, so the banner goes, as other screens' do;
     * each part then shows its own failure.
     */
    fun refreshConnect() {
        if (state.error != null) state = state.copy(error = null)
        if (state.canManageConnectLinks()) refreshConnectLinks()
        refreshConnections()
    }

    /**
     * Whether an answer that just arrived must be dropped: the connection was cleared or
     * replaced meanwhile, or this administrator phone lost its screen lock (or its key) while
     * the request ran. A lost lock then clears the screens, as [blockInsecureAdminAccess] does
     * before a request, so no late answer refills a screen it emptied.
     */
    private suspend fun answerArrivedTooLate(session: MobileSession): Boolean {
        val accessBlocked = withContext(Dispatchers.IO) { insecureAdminAccessMessage(session.mode) } != null &&
            state.session?.deviceId == session.deviceId &&
            adminAccess.blocksOnceAsked(session.mode)
        return !connectedAnswerStillWanted(session.deviceId, state.session?.deviceId, accessBlocked)
    }

    /** The app connections this phone's account may manage, as WordPress's Mobile App page lists them. */
    fun refreshConnections() {
        val session = api.currentSession() ?: return
        if (state.connectionsBusy || !state.canManageConnections()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(connectionsBusy = true, connectionsError = null)
        viewModelScope.launch {
            val result = captureRequest { api.appConnections() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val failure = result.exceptionOrNull()
            state = state.copy(
                connectionsBusy = false,
                // A refusal or an older plugin shows no list it no longer stands behind.
                appConnections = result.getOrNull()
                    ?: state.appConnections.takeUnless { failure != null && connectionsWithdrawn(failure) },
                connectionsError = failure?.let(::connectionsError),
            )
        }
    }

    /**
     * Disconnect one app connection after the screen's two warnings. WordPress refuses this
     * phone itself; the list shows what is current afterwards, whatever WordPress answered.
     */
    fun revokeAppConnection(deviceId: String) {
        val session = api.currentSession() ?: return
        if (state.connectionsBusy || !state.canManageConnections()) return
        val target = state.appConnections?.devices?.firstOrNull { it.id == deviceId } ?: return
        if (target.thisDevice || target.status == AppConnectionStatus.DISCONNECTED) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(connectionsBusy = true, connectionsError = null, error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { api.revokeAppConnection(deviceId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // Refused (gone meanwhile, no longer this account's, or the account itself refused):
            // the list is asked for again, and says which.
            val relisted = if (result.isSuccess) null else captureRequest { api.appConnections() }
            relisted?.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val refusal = result.exceptionOrNull()?.let { connectionRevokeRefusal(relisted?.exceptionOrNull()) }
            state = state.copy(
                connectionsBusy = false,
                appConnections = when {
                    result.isSuccess -> result.getOrNull()
                    // WordPress no longer lets this account manage any: nothing stays to disconnect.
                    refusal == ConnectionRevokeRefusal.ACCOUNT -> null
                    else -> relisted?.getOrNull() ?: state.appConnections
                },
                // An account refusal is said once, where the list was.
                connectionsError = relisted?.exceptionOrNull()?.let(::connectionsError),
                notice = appConnectionRevokedNotice(target).takeIf { result.isSuccess },
                error = result.exceptionOrNull()?.takeUnless { refusal == ConnectionRevokeRefusal.ACCOUNT }?.let(::readable),
            )
        }
    }

    private fun connectionsError(error: Throwable): String = when {
        error.isMissingRoute() -> APP_CONNECTIONS_UPDATE_MESSAGE
        error is ApiException && error.status == 403 -> APP_CONNECTIONS_FORBIDDEN_MESSAGE
        else -> readable(error)
    }

    /** Keeps the Requests screen's answers in order with this phone's own Mark handled. */
    private val requestsOrder = RequestsRefreshOrder()

    /**
     * More > Requests: the open notices (also saved into the schedule, which shows the same
     * list) and those handled lately. An older plugin has no list of handled ones. A refresh
     * asked for while one runs runs after it, and an answer asked for before this phone
     * marked a notice handled is not shown: it still lists that notice as open.
     */
    fun refreshRequests() {
        val session = api.currentSession() ?: return
        if (!state.canSeeRequests()) return
        if (blockInsecureAdminAccess(session.mode)) return
        // The applications have their own list; an account that schedules no part has only that.
        refreshAuxiliaryApplications()
        if (!state.showsPublisherNotices()) return
        val ticket = requestsOrder.begin(session.deviceId) ?: return
        state = state.copy(requestsBusy = true, error = null)
        val sent = state.adminOverview.changes
        viewModelScope.launch {
            var outcome: RequestsRefreshOrder.Outcome? = null
            try {
                val result = captureRequest { api.publisherRequests() }
                result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
                if (answerArrivedTooLate(session)) return@launch
                val finished = requestsOrder.finish(ticket) ?: return@launch
                outcome = finished
                state = state.withRequestsAnswer(finished, result, ::readable)
                if (finished.show && result.isSuccess) state = state.withNumbersRead(AdminNumber.PUBLISHER_NOTICES, sent = sent)
            } finally {
                // Ended without an answer to show (disconnected, locked, cancelled): nothing waits.
                if (outcome == null) requestsOrder.abandon(ticket)
            }
            // Only an answer reaches here. Asked for before a notice was marked handled here, or
            // asked for again meanwhile: it starts the spinner itself if it can run.
            if (outcome.again) refreshRequests()
        }
    }

    fun openAssignmentOverview() {
        if (state.connectionReading) {
            overviewWhileReading = true
            return
        }
        selectTab(AppTab.ASSIGNMENTS)
    }

    /**
     * A message notification, tapped at [askedAt], opens the Notice board and reads the messages
     * however recent the last load is: a general card says only that there is one, and the tap
     * takes it away. Not the Overview, which has only the notices not opened yet, and on an
     * administrator's phone under everything else. The load the app starts as it opens reads the
     * messages itself, and comes back to this if it could not.
     */
    fun openMessages(askedAt: Long) {
        messagesAskedAt = askedAt
        // Still reading the connection: the board opens once that is known.
        if (state.connectionReading) return
        openAskedNotices()
        readAskedMessages()
    }

    /**
     * Opens the Notice board if a tapped notification asked for it and this phone is connected by
     * now. The board then brings its notices into view once they have been read.
     */
    private fun openAskedNotices() {
        if (messagesAskedAt != null && state.session != null) selectTab(state.noticesTab())
        if (messagesAskedAt != null && state.tab == AppTab.MESSAGES) state = state.copy(tappedNotices = TappedNotices.READING)
    }

    /** The Notice board has brought the notices into view, or left them because the person writes or scrolls. */
    fun tappedNoticesShown() {
        if (state.tappedNotices != TappedNotices.NONE) state = state.copy(tappedNotices = TappedNotices.NONE)
    }

    /** As a read of the messages ends: the one a tapped notification asked for, unless another is to come. */
    private fun endAskedRead() {
        if (messagesAskedAt == null && !messagesReading && fullLoadsRunning == 0) state = state.withTappedNoticesRead()
    }

    /** Reads the messages a tapped notification asked for, once no read from before the tap can still answer. */
    private fun readAskedMessages() {
        val askedAt = messagesAskedAt ?: return
        if (!messagesReadNeeded(askedAt, messagesReadStartedAt)) {
            messagesAskedAt = null
            return
        }
        // Its end comes back here.
        if (fullLoadsRunning > 0 || messagesReading) return
        // Locked, or not connected yet: the connection's first load reads them.
        val session = api.currentSession() ?: return
        if (state.session?.deviceId != session.deviceId) return
        messagesAskedAt = null
        if (
            blockInsecureAdminAccess(session.mode) {
                messagesAskedAt = askedAt
                readAskedMessages()
            }
        ) {
            return
        }
        readMessages(session.deviceId) { messagesIfChanged(session.server) }
    }

    fun openFieldService() {
        if (state.connectionReading) {
            fieldServiceWhileReading = true
            return
        }
        selectTab(AppTab.FIELD_SERVICE)
    }

    fun openMore() {
        // More shows a pioneer's hours this month. Asked before More opens: a phone that has lost
        // its screen lock has its screens emptied by the question, and still gets to Settings.
        if (!state.moreOpen) {
            loadPioneerHoursSummary()
            readOutdatedNumbers(alsoMissed = true)
        }
        state = state.withoutPendingInboxRequest().copy(
            moreOpen = true,
            inboxOpen = false,
            inboxError = null,
        )
    }

    fun openInbox() {
        if (state.connectionReading) {
            inboxWhileReading = true
            return
        }
        val session = state.session ?: return
        if (!canViewOwnAssignments(state.profile?.scopes ?: session.scopes)) return
        if (blockInsecureAdminAccess(session.mode, ::openInbox)) return
        state = state.copy(inboxOpen = true, moreOpen = false)
        refreshInbox()
    }

    fun closeInbox() {
        if (state.inboxOpen) {
            state = state.withoutPendingInboxRequest().copy(inboxOpen = false, moreOpen = false, inboxError = null)
            // A load that ended while the Inbox was open left out what waits on the board under it.
            refreshNoticeProposalsOnBoard()
        }
    }

    fun refreshInbox() {
        val deviceId = state.session?.deviceId ?: return
        if (state.inboxLoading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        state = state.copy(inboxLoading = true, inboxError = null)
        val ticket = inboxFeedOrder.ticket()
        viewModelScope.launch {
            val result = captureRequest { api.inbox() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != deviceId) return@launch
            if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
            result.getOrNull()?.let { showInbox(deviceId, it, ticket) }
            state = state.copy(
                inboxLoading = false,
                inboxError = result.exceptionOrNull()?.let(::readable),
            )
        }
    }

    /**
     * After a change that may have answered a request: WordPress then takes the items about it
     * that were not read out of every Inbox, this phone's too. So the Inbox is read again, or its
     * badge and its notification would go on telling of it until the next load. The background
     * check may have notified of one that the app has not read yet, so its last answer counts too.
     */
    private fun rereadInboxWithRequests() {
        val newest = state.session?.deviceId?.let(inboxFeedOrder::newestFeed)
        if (state.inbox.tellsOfRequests() || newest.tellsOfRequests()) refreshInbox()
    }

    fun markInboxNotificationRead(
        notificationId: String,
        targetTab: String,
        alreadyRead: Boolean,
        /** The month and year a report alert is about; null for other alerts. */
        month: Int? = null,
        year: Int? = null,
        /** What the alert is about, as WordPress names it. */
        kind: String? = null,
        /** The day it is about, "yyyy-MM-dd". */
        date: String? = null,
        /** The assignment of a task card it is about. */
        assignmentId: String? = null,
    ) {
        val deviceId = state.session?.deviceId ?: return
        if (kind != null && isRequestInboxKind(kind)) {
            openInboxRequest(PendingInboxRequest(kind, notificationId, alreadyRead))
            return
        }
        val scopes = state.profile?.scopes ?: state.session?.scopes.orEmpty()
        if (asksWhetherMaintenanceOpens(kind, state.tabsFor(scopes))) {
            openMaintenanceFromInbox(notificationId, alreadyRead, kind, assignmentId)
            return
        }
        val destinationTab = inboxDestinationTab(targetTab, state.tabsFor(scopes), state.tab, kind)
        // An alert about an auxiliary pioneer application also names a month, but not a report's.
        val reportAlert = targetTab == "field_service" && destinationTab == AppTab.FIELD_SERVICE &&
            state.isGroupLeaderPhone() && !isAuxiliaryPioneerInboxKind(kind)
        state = state.copy(inboxError = null)
        // A report alert on a group leader's phone opens his group's reports on the alert's
        // month, unless reports typed and not saved yet keep theirs.
        if (reportAlert) state = state.withReportAlertMonth(month, year, YearMonth.now())
        val readingBefore = state.fieldServiceLoading
        if (destinationTab == AppTab.MAINTENANCE) {
            state = state.copy(maintenance = state.maintenance.openedFromInbox(kind, assignmentId))
        }
        // As from the bottom bar, so the tab loads what it opens on (the phone's own
        // report on Field service) and the one left drops what it holds. It closes the Inbox itself,
        // and goes by it: the Notice board under the Inbox opens again, and reads what waits.
        selectTab(destinationTab)
        // Also over a tab this account may not open any more.
        state = state.copy(inboxOpen = false, moreOpen = false)
        // The Schedule opens at the week of the first name that waits, where its Publish is.
        if (kind == SCHEDULE_DRAFT_INBOX_KIND && state.tab == AppTab.SCHEDULE) {
            state = state.copy(scheduleAsked = date?.let(::parseScheduleDateOrNull))
        }
        // The family's emergency info is where this one is answered.
        if (kind == EMERGENCY_INFO_REQUEST_INBOX_KIND && state.tab == AppTab.ASSIGNMENTS) {
            openSelfEmergencyInfo()
            // Still unread, so not answered yet: GET /me says it too, and brings "Still up to date".
            if (!alreadyRead && state.profile?.emergencyInfoRequest == null) refresh()
        }
        // ... and his group's month is read again, so the report it is about shows; once the
        // read under way ends if there is one, and not twice when opening the page just read it.
        val openingRead = state.fieldServiceLoading && !readingBefore
        if (reportAlert && state.tab == AppTab.FIELD_SERVICE && state.isGroupLeaderPhone() && !openingRead) {
            refreshGroupFieldService()
        }
        if (!alreadyRead) markInboxItemRead(deviceId, notificationId)
    }

    /** Asks WordPress whether this publisher has a task card by now, and opens Maintenance if so. */
    private fun openMaintenanceFromInbox(notificationId: String, alreadyRead: Boolean, kind: String?, assignmentId: String?) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(notice = TASK_CARDS_LOADING_NOTICE, error = null)
        viewModelScope.launch {
            val result = captureRequest { api.profile() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val fresh = result.getOrNull()
            state = state.copy(
                profile = if (fresh == null) state.profile else state.profile?.copy(maintenance = fresh.maintenance) ?: fresh,
                notice = state.notice.takeUnless { it == TASK_CARDS_LOADING_NOTICE },
            )
            if (fresh != null && !alreadyRead) markInboxItemRead(session.deviceId, notificationId)
            // The Inbox was closed, or something else opened from it, meanwhile.
            if (!state.inboxOpen) return@launch
            when {
                fresh == null -> state = state.copy(error = result.exceptionOrNull()?.let(::readable))
                fresh.maintenance -> {
                    state = state.copy(maintenance = state.maintenance.openedFromInbox(kind, assignmentId))
                    selectTab(AppTab.MAINTENANCE)
                }
                else -> state = state.copy(notice = NO_TASK_CARDS_NOTICE)
            }
        }
    }

    /** The notification of such an item was tapped: the same as opening the item in the Inbox. */
    fun openScheduleItem(item: ScheduleItemLink) {
        if (state.connectionReading) {
            scheduleItemWhileReading = item
            return
        }
        val session = state.session ?: return
        if (blockInsecureAdminAccess(session.mode) { openScheduleItem(item) }) return
        markInboxNotificationRead(
            notificationId = item.itemId,
            targetTab = "assignments",
            alreadyRead = false,
            kind = SCHEDULE_DRAFT_INBOX_KIND,
            date = item.date.toString(),
        )
    }

    /** The Schedule shows the week it was asked to open at. */
    fun scheduleOpenedAsAsked() {
        if (state.scheduleAsked != null) state = state.copy(scheduleAsked = null)
    }

    private fun markInboxItemRead(deviceId: String, notificationId: String) {
        viewModelScope.launch {
            val result = captureRequest { api.markInboxRead(notificationId) }
            // Answered or withdrawn since the Inbox was read, so it is gone: read the Inbox again.
            if ((result.exceptionOrNull() as? ApiException)?.status == 404 && state.session?.deviceId == deviceId) {
                refreshInbox()
                return@launch
            }
            // Stamped once answered: it wins over every read that started before then.
            val ticket = inboxFeedOrder.ticket()
            if (state.session?.deviceId != deviceId) return@launch
            result.getOrNull()?.let { showInbox(deviceId, it, ticket) }
        }
    }

    /**
     * Opens an Inbox item about a waiting request where it is answered, or says that this phone
     * does not answer it. While WordPress has not said which, the Inbox stays open and the item
     * unread: the connected load under way says it, and for a card request WordPress is asked if
     * that load did not. A part's notice comes only with that load, so a tap after one that
     * failed starts it again; [afterLoad], as it ends, says so when it failed too.
     */
    private fun openInboxRequest(request: PendingInboxRequest, afterLoad: Boolean = false) {
        val session = state.session ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        when (state.inboxRequestRoute(request.kind, loadRunning = fullLoadsRunning > 0, afterLoad = afterLoad)) {
            InboxRequestRoute.OPEN -> {
                if (request.kind == TERRITORY_REQUEST_INBOX_KIND) {
                    openCardRequests()
                    viewModelScope.launch { showCardRequestsAnswer(readCardRequests(session.deviceId)) }
                } else {
                    selectTab(AppTab.REQUESTS)
                }
                requestOpened(request, session.deviceId)
            }
            InboxRequestRoute.ASK -> {
                state = state.withPendingInboxRequest(request)
                if (fullLoadsRunning == 0) askAboutCardRequests(request, session.deviceId)
            }
            InboxRequestRoute.LOAD -> {
                // Busy without a load (Attendance or Messages is being read, or the phone is being
                // disconnected): no load would start, so the tap says so instead of doing nothing.
                if (state.loading) {
                    requestUnknown()
                    return
                }
                state = state.withPendingInboxRequest(request)
                refresh()
            }
            InboxRequestRoute.NOT_HERE -> requestNotAnsweredHere(request, session.deviceId)
            InboxRequestRoute.UNKNOWN -> requestUnknown()
        }
    }

    /** The connected load that an opened Inbox request waited for has ended, and no other runs. */
    private fun continueInboxRequest() {
        if (fullLoadsRunning == 0) state.pendingInboxRequest?.let { openInboxRequest(it, afterLoad = true) }
    }

    /** Asks WordPress whether this phone answers card requests, and opens [request] as it says. */
    private fun askAboutCardRequests(request: PendingInboxRequest, deviceId: String) {
        viewModelScope.launch {
            val answer = readCardRequests(deviceId)
            // The Inbox was closed, or another item opened, meanwhile.
            if (state.session?.deviceId != deviceId || state.pendingInboxRequest != request) return@launch
            when (answer) {
                CardRequestsAnswer.SHOWN -> {
                    openCardRequests()
                    showCardRequestsAnswer(answer)
                    requestOpened(request, deviceId)
                }
                CardRequestsAnswer.NOT_HERE -> requestNotAnsweredHere(request, deviceId)
                CardRequestsAnswer.UNREAD -> requestUnknown()
                CardRequestsAnswer.GONE -> Unit
            }
        }
    }

    private fun requestOpened(request: PendingInboxRequest, deviceId: String) {
        if (!request.alreadyRead) markInboxItemRead(deviceId, request.notificationId)
    }

    private fun requestNotAnsweredHere(request: PendingInboxRequest, deviceId: String) {
        val tabs = state.tabsFor(state.effectiveScopes())
        selectTab(inboxDestinationTab("assignments", tabs, state.tab))
        state = state.copy(inboxOpen = false, moreOpen = false, notice = REQUEST_NOT_ANSWERED_HERE_NOTICE)
        requestOpened(request, deviceId)
    }

    private fun requestUnknown() {
        state = state.copy(pendingInboxRequest = null, notice = null, error = INBOX_REQUEST_UNKNOWN_MESSAGE)
    }

    /** Territories on its card requests. One card left open there would stay in front of them. */
    private fun openCardRequests() {
        selectTab(AppTab.TERRITORIES)
        closeTerritoryCard()
        state = state.withCardRequestsOpening()
    }

    /** What came of reading the card requests again, while Territories still shows them first. */
    private fun showCardRequestsAnswer(answer: CardRequestsAnswer) {
        if (state.cardRequests == null) return
        state = state.copy(
            cardRequests = when (answer) {
                CardRequestsAnswer.SHOWN -> CardRequestsRead.LOADED
                CardRequestsAnswer.UNREAD -> CardRequestsRead.FAILED
                // The tools went meanwhile, and that was said.
                CardRequestsAnswer.NOT_HERE, CardRequestsAnswer.GONE -> null
            },
        )
    }

    private enum class CardRequestsAnswer { SHOWN, NOT_HERE, UNREAD, GONE }

    /**
     * Reads the card requests this phone answers: a territory servant's, with the tools, or those
     * of the groups an administrator's account manages. The list the phone has is from before the
     * request that its Inbox tells about.
     */
    private suspend fun readCardRequests(deviceId: String): CardRequestsAnswer {
        if (state.isTerritoryServant()) {
            return when {
                !reloadTerritoryServant(deviceId) -> CardRequestsAnswer.UNREAD
                state.isTerritoryServant() -> CardRequestsAnswer.SHOWN
                else -> CardRequestsAnswer.GONE
            }
        }
        val sent = state.adminOverview.changes
        val servant = captureRequest { api.territoryServant() }
        servant.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return CardRequestsAnswer.GONE }
        if (state.session?.deviceId != deviceId) return CardRequestsAnswer.GONE
        servant.getOrNull()?.let {
            showTerritoryServant(it, sent)
            return CardRequestsAnswer.SHOWN
        }
        val failure = servant.exceptionOrNull()
        if (
            failure != null && !failure.isMissingRoute() &&
            territoryServantFailure(failure) != TerritoryServantFailure.NOT_SERVANT
        ) {
            return CardRequestsAnswer.UNREAD
        }
        state = state.copy(territoryServantUnanswered = false)
        if (!canManageTerritories(state.effectiveScopes())) {
            // It has none, which is an answer as well.
            state = state.withNumbersRead(AdminNumber.CARD_REQUESTS, sent = sent)
            return CardRequestsAnswer.NOT_HERE
        }
        val requests = captureRequest { api.territoryRequests() }
        requests.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return CardRequestsAnswer.GONE }
        if (state.session?.deviceId != deviceId) return CardRequestsAnswer.GONE
        val list = requests.getOrNull() ?: return CardRequestsAnswer.UNREAD
        state = state.copy(territoryRequests = list.requests, territoryRequestCards = list.cards)
            .withNumbersRead(AdminNumber.CARD_REQUESTS, sent = sent)
        return CardRequestsAnswer.SHOWN
    }

    fun markAllInboxRead() {
        val deviceId = state.session?.deviceId ?: return
        if (state.inboxLoading) return
        state = state.copy(inboxLoading = true, inboxError = null)
        viewModelScope.launch {
            val result = captureRequest { api.markAllInboxRead() }
            // Stamped once answered: it wins over every read that started before then.
            val ticket = inboxFeedOrder.ticket()
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != deviceId) return@launch
            result.getOrNull()?.let { showInbox(deviceId, it, ticket) }
            state = state.copy(
                inboxLoading = false,
                inboxError = result.exceptionOrNull()?.let(::readable),
            )
        }
    }

    fun openTerritoryCard(territoryId: String) {
        val session = api.currentSession() ?: return
        // A territory servant's phone opens the card through the servant's own routes; WordPress
        // checks the tick there. A publisher's own card comes from the personal routes. Any other
        // card needs the card scope.
        val servant = state.isTerritoryServant()
        val personal = state.personalTerritories?.cards?.any { it.territoryId == territoryId } == true
        val usePersonalRoute = personal && !servant
        if (!state.mayOpenTerritoryCard(territoryId, session.scopes)) return
        if (blockInsecureAdminAccess(session.mode)) return

        closeTerritoryCard()
        val deviceId = session.deviceId
        state = state.copy(
            territoryDetail = TerritoryDetailUiState(territoryId = territoryId),
            error = null,
            notice = null,
        )
        jobs.replace(
            ViewModelJobSlot.TERRITORY_DETAIL,
            viewModelScope.launch {
            var image: ByteArray? = null
            var detailRevealed = false
            try {
                val detail = when {
                    usePersonalRoute -> api.personalTerritoryCard(territoryId)
                    servant -> api.territoryServantCard(territoryId)
                    else -> api.territoryCard(territoryId)
                }
                require(detail.territoryId == territoryId) {
                    "The territory-card response did not match the requested card."
                }
                if (!territoryDetailRequestIsCurrent(deviceId, territoryId)) return@launch
                detailRevealed = true

                state = state.copy(
                    territoryDetail = TerritoryDetailUiState(
                        territoryId = territoryId,
                        detail = detail,
                        loading = detail.mapCard != null,
                    ),
                )
                val reference = detail.mapCard ?: return@launch
                image = when {
                    usePersonalRoute -> api.personalTerritoryMapCard(territoryId, reference)
                    servant -> api.territoryServantMapCard(territoryId, reference)
                    else -> api.territoryMapCard(territoryId, reference)
                }
                if (!territoryDetailRequestIsCurrent(deviceId, territoryId)) return@launch

                val acceptedImage = image
                image = null
                state = state.copy(
                    territoryDetail = TerritoryDetailUiState(
                        territoryId = territoryId,
                        detail = detail,
                        mapImage = acceptedImage,
                        loading = false,
                    ),
                )
                // After the map is on screen. The copy survives the screen
                // zeroing its own buffer when the card closes. Only a phone that
                // can save maps offline has any to keep current.
                if (canViewTerritoryCards(session.scopes)) {
                    refreshSavedTerritoryMap(deviceId, detail, acceptedImage.copyOf())
                }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                if (
                    !detailRevealed &&
                    error is IOException &&
                    showSavedTerritoryMap(deviceId, territoryId, offlineMessage = readable(error))
                ) {
                    return@launch
                }
                if (servant && territoryServantFailure(error) == TerritoryServantFailure.NOT_SERVANT) {
                    disposeTerritoryDetail(cancelRequest = false)
                    leaveTerritoryServantTools(session.deviceId)
                    return@launch
                }
                // A publisher's own card that WordPress no longer gives (returned meanwhile, say)
                // is refused on the first read; the list that still offers it is read again.
                if (
                    (detailRevealed || usePersonalRoute) &&
                    error is ApiException &&
                    (error.status == 401 || error.status == 403 || error.status == 404)
                ) {
                    disposeTerritoryDetail(cancelRequest = false)
                    state = state.copy(
                        loading = true,
                        error = null,
                        notice = if (servant) {
                            TERRITORY_SERVANT_CHANGED_NOTICE
                        } else if (usePersonalRoute) {
                            PERSONAL_TERRITORY_GONE_NOTICE
                        } else {
                            "That territory card changed or is no longer allocated to you. " +
                                "The card list has been refreshed."
                        },
                    )
                    loadConnectedData(keepNotice = true)
                    return@launch
                }
                if (territoryDetailRequestIsCurrent(deviceId, territoryId)) {
                    val currentDetail = state.territoryDetail
                    state = state.copy(
                        territoryDetail = currentDetail?.copy(
                            loading = false,
                            error = readable(error),
                        ),
                    )
                }
            } finally {
                image?.fill(0)
            }
        },
        )
    }

    /**
     * A copy saved on this phone stands in when the server can't be reached. Its note gives
     * only when it was saved, so [offlineMessage] goes in the banner above it to say why.
     */
    private suspend fun showSavedTerritoryMap(deviceId: String, territoryId: String, offlineMessage: String): Boolean {
        val saved = withContext(Dispatchers.IO) { offlineMaps.load(deviceId, territoryId) } ?: return false
        if (!territoryDetailRequestIsCurrent(deviceId, territoryId)) {
            saved.second.fill(0)
            return false
        }
        state = state.copy(
            territoryDetail = TerritoryDetailUiState(
                territoryId = territoryId,
                detail = saved.first.detail,
                mapImage = saved.second,
                loading = false,
                offlineSavedAt = saved.first.savedAt,
                offlineMessage = offlineMessage,
            ),
        )
        return true
    }

    /**
     * Opening a saved card online keeps its offline copy current, with no extra
     * request. Takes [image] and zeroes it when done.
     */
    private suspend fun refreshSavedTerritoryMap(deviceId: String, detail: TerritoryCardDetail, image: ByteArray) {
        try {
            withContext(Dispatchers.IO) {
                runCatching {
                    when (offlineMaps.savedRevision(deviceId, detail.territoryId)) {
                        null -> Unit
                        detail.mapCard?.revision -> offlineMaps.updateDetail(deviceId, detail, wordPressUtcNow())
                        else -> offlineMaps.save(deviceId, detail, image, wordPressUtcNow())
                    }
                }
            }
        } finally {
            image.fill(0)
        }
    }

    fun closeTerritoryCard() {
        disposeTerritoryDetail(cancelRequest = true)
    }

    /** Saves the next batch of this phone's territory maps for offline use. */
    fun saveTerritoryMapsOffline() {
        val session = api.currentSession() ?: return
        val portfolio = state.territories ?: return
        if (state.offlineMaps.saving || state.loading) return
        if (!canViewTerritoryCards(session.scopes) || !hasCurrentScope(TERRITORY_CARDS_READ_SCOPE)) return
        if (blockInsecureAdminAccess(session.mode)) return
        val deviceId = session.deviceId
        // Noted with the list it goes with: a card that a later refresh finds gone
        // from the list is not saved, even when its map was already on its way.
        val retainCount = offlineMaps.retainCount()
        // Marked before anything suspends, so a second tap can't start another run.
        state = state.copy(
            offlineMaps = state.offlineMaps.copy(
                saving = true,
                progressDone = 0,
                progressTotal = 0,
                message = null,
            ),
        )
        jobs.replace(ViewModelJobSlot.OFFLINE_MAPS_SAVE, viewModelScope.launch {
            // An administrator phone that lost its screen lock meanwhile stops
            // here, and its saved cards are not listed again.
            suspend fun stoppedWithoutScreenLock(): Boolean {
                if (!adminAccess.blocksOnceAsked(session.mode)) return false
                state = state.copy(offlineMaps = state.offlineMaps.copy(saving = false))
                return true
            }
            // A Remove just before this tap finishes first.
            offlineMapsRemoval?.join()
            // Noted before the list is read: a map still downloading when the
            // saved maps are erased (access withdrawn, connection removed) is
            // not written back afterwards.
            val eraseCount = offlineMaps.eraseCount()
            val savedAt = withContext(Dispatchers.IO) { offlineMaps.cards(deviceId) }
                .associate { it.detail.territoryId to it.savedAt }
            val batch = offlineSaveBatch(portfolio.cards, savedAt)
            if (batch.isEmpty()) {
                state = state.copy(offlineMaps = state.offlineMaps.copy(saving = false))
                return@launch
            }
            state = state.copy(offlineMaps = state.offlineMaps.copy(progressTotal = batch.size))
            var stopMessage: String? = null
            var connectionCleared = false
            var screenLockLost = false
            // A few cards at a time; the client's own limit still caps the requests
            // in flight. Each card is saved and listed as it arrives, so the ones
            // already done are kept when the rest are interrupted.
            runBoundedOfflineBatch(
                items = batch,
                concurrency = MobileApiClient.MAX_PARALLEL_REQUESTS,
                shouldStop = {
                    when {
                        connectionCleared || screenLockLost -> true
                        api.currentSession()?.deviceId != deviceId -> {
                            connectionCleared = true
                            true
                        }
                        adminAccess.blocksOnceAsked(session.mode) -> {
                            screenLockLost = true
                            true
                        }
                        // Erased meanwhile: nothing more would be saved.
                        else -> offlineMaps.eraseCount() != eraseCount
                    }
                },
                // A card that just left this phone's list is skipped, not fatal.
                isSkippableError = { error ->
                    error is ApiException && (error.status == 403 || error.status == 404)
                },
                onItemComplete = {
                    state = state.copy(
                        offlineMaps = state.offlineMaps.copy(
                            progressDone = state.offlineMaps.progressDone + 1,
                        ),
                    )
                },
                onFatalError = { error ->
                    if (connectionCleared || returnToPairingIfConnectionWasCleared(error)) {
                        connectionCleared = true
                    } else if (stopMessage == null) {
                        stopMessage = when {
                            error.isRateLimited() -> OFFLINE_MAPS_RATE_LIMIT_MESSAGE
                            error is OfflineMapStorageException -> OFFLINE_MAPS_STORAGE_MESSAGE
                            else -> readable(error)
                        }
                    }
                },
            ) { card ->
                saveOneTerritoryMapOffline(deviceId, card.territoryId, eraseCount, retainCount)
            }
            if (connectionCleared || api.currentSession()?.deviceId != deviceId) return@launch
            if (screenLockLost || stoppedWithoutScreenLock()) {
                state = state.copy(offlineMaps = state.offlineMaps.copy(saving = false))
                return@launch
            }
            // Read back from the phone: only what is really saved is listed.
            val cards = withContext(Dispatchers.IO) { offlineMaps.cards(deviceId) }
            if (stoppedWithoutScreenLock()) return@launch
            val savedNow = cards.mapTo(mutableSetOf()) { it.detail.territoryId }
            val missing = portfolio.cards.count { it.hasPreview && it.territoryId !in savedNow }
            state = state.copy(
                offlineMaps = OfflineMapsUiState(
                    savedCount = cards.size,
                    message = stopMessage ?: offlineSaveSummary(cards.size, missing),
                ),
                offlineCards = cards,
            )
        })
    }

    fun removeOfflineTerritoryMaps() {
        if (state.offlineMaps.saving) return
        state = state.copy(offlineMaps = OfflineMapsUiState(), offlineCards = emptyList())
        offlineMapsRemoval = viewModelScope.launch { withContext(Dispatchers.IO) { offlineMaps.clear() } }
    }

    private suspend fun saveOneTerritoryMapOffline(
        deviceId: String,
        territoryId: String,
        eraseCount: Long,
        retainCount: Long,
    ) {
        val detail = api.territoryCard(territoryId)
        require(detail.territoryId == territoryId) {
            "The territory-card response did not match the requested card."
        }
        val reference = detail.mapCard ?: return
        val savedAt = wordPressUtcNow()
        // An unchanged map needs only its details refreshed: one request, not two.
        val refreshed = withContext(Dispatchers.IO) {
            offlineMaps.updateDetail(deviceId, detail, savedAt, eraseCount, retainCount)
        }
        if (refreshed) return
        val image = api.territoryMapCard(territoryId, reference)
        try {
            withContext(Dispatchers.IO) {
                offlineMaps.save(deviceId, detail, image, savedAt, eraseCount, retainCount)
            }
        } finally {
            image.fill(0)
        }
    }

    /** Keep saved maps in step with the card list this phone may see. */
    private suspend fun syncOfflineMaps(
        deviceId: String,
        territoriesPermitted: Boolean,
        loadedTerritories: TerritoryPortfolio?,
    ) {
        val saving = jobs.isActive(ViewModelJobSlot.OFFLINE_MAPS_SAVE)
        val territoryIds = loadedTerritories?.cards?.mapTo(mutableSetOf()) { it.territoryId }
        val cards = syncOfflineTerritoryMaps(
            store = offlineMaps,
            deviceId = deviceId,
            territoriesPermitted = territoriesPermitted,
            territoryIds = territoryIds,
            saving = saving,
        )
        if (cards == null) {
            if (state.offlineMaps.savedCount != 0 || state.offlineCards.isNotEmpty()) {
                state = state.copy(offlineMaps = OfflineMapsUiState(), offlineCards = emptyList())
            }
            return
        }
        state = state.copy(
            offlineMaps = state.offlineMaps.copy(savedCount = cards.size),
            offlineCards = cards,
        )
    }

    /** Everything this phone keeps for its connection goes when the connection does. */
    private fun clearConnectionLocalData() {
        messagesAskedAt = null
        messagesReadStartedAt = null
        jobs.cancelAll(includeAdminCredentialRefresh = true)
        // A dialog asked for by the connection that is going answers its own launcher, which
        // goes with it: don't let the next connection wait for that answer forever.
        notificationRequestOpen = false
        offlineMaps.markErased()
        offlineSnapshot.markErased()
        pinnedFileIds = null
        // The next person paired on this phone sees the report card and the missing reports again.
        monthlyReportPromptHiddenFor = null
        missingReportsHiddenFor = null
        if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
        val app = getApplication<Application>()
        val previousCleanup = connectionCleanup
        val previousMapsRemoval = offlineMapsRemoval
        // Not cancellable: closing the app while Disconnect is still running cancels this scope, and
        // a plain launch would then never start and leave connection data and keys on the phone.
        val cleanup = viewModelScope.launch(NonCancellable + Dispatchers.IO) {
            previousCleanup?.join()
            if (previousMapsRemoval != null && previousMapsRemoval !== previousCleanup) {
                previousMapsRemoval.join()
            }
            runCatching { notificationCoordinator.clearForDisconnect() }.onFailure {}
            runCatching { offlineMaps.clear() }.onFailure {}
            runCatching { offlineSnapshot.clear() }.onFailure {}
            runCatching { SharedReportFiles.purge(app.cacheDir) }.onFailure {}
            runCatching { CongregationMessageWorkScheduler.cancel(app) }.onFailure {}
            runCatching { CongregationMessageInbox.clear(app) }.onFailure {}
            runCatching { InboxNotificationWorkScheduler.cancel(app) }.onFailure {}
            runCatching { InboxNotificationCoordinator.clear(app) }.onFailure {}
            runCatching { PushSync.clear(app) }.onFailure {}
            runCatching { monthlyReportPrompt.clear() }.onFailure {}
        }
        connectionCleanup = cleanup
        offlineMapsRemoval = cleanup
    }

    fun refreshMessages() {
        val deviceId = state.session?.deviceId ?: return
        if (state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        state = state.copy(loading = true, error = null)
        readMessages(deviceId, endsLoading = true) { freshNotices(deviceId) }
    }

    private suspend fun freshNotices(deviceId: String): CongregationMessages {
        val response = api.messagesWithRaw()
        keepSavedNotices(deviceId, response.raw)
        return response.value
    }

    private fun readMessages(
        deviceId: String,
        /** The read shows the loading bar, which goes as it ends. */
        endsLoading: Boolean = false,
        read: suspend () -> CongregationMessages,
    ) {
        messagesReading = true
        val startedAt = SystemClock.elapsedRealtime()
        val sent = state.adminOverview.changes
        viewModelScope.launch {
            try {
                val result = captureRequest { read() }
                if (result.isSuccess) messagesReadStartedAt = startedAt
                result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
                if (state.session?.deviceId != deviceId) return@launch
                if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                result.getOrNull()?.let { showMessages(deviceId, it, sent) }
                if (result.exceptionOrNull()?.isMissingRoute() == true) state = state.withoutNoticeBoard()
                val error = result.exceptionOrNull()?.let(::messageError)
                state = if (endsLoading) state.copy(loading = false, error = error) else state.copy(error = error ?: state.error)
                if (result.isSuccess) refreshNoticeProposalsOnBoard()
            } finally {
                messagesReading = false
                readAskedMessages()
                endAskedRead()
            }
        }
    }

    /** Posts a notice with [files], those added to it; they go together or not at all. */
    fun sendNotice(draft: NoticeDraft, files: List<NoticeFile>) =
        changeNotices(done = NOTICE_POSTED, savesForm = true, sent = files) { api.sendNotice(draft, files) }

    fun updateNotice(noticeId: String, draft: NoticeDraft) =
        changeNotices(done = "Notice changed.", savesForm = true) { api.updateNotice(noticeId, draft) }

    fun setNoticePinned(noticeId: String, pinned: Boolean) =
        changeNotices(done = noticePinnedText(state.messages?.messages.orEmpty(), noticeId, pinned)) { api.setNoticePinned(noticeId, pinned) }

    fun turnOffNotice(noticeId: String) = changeNotices(done = "Notice turned off.") { api.turnOffNotice(noticeId) }

    fun removeNoticeFile(noticeId: String, fileId: String) =
        changeNotices(done = "File removed.") { api.removeNoticeFile(noticeId, fileId) }

    /** One change to the notice board; WordPress answers with the board as it is now. */
    private fun changeNotices(
        done: String,
        /** The form on screen has been saved, so it is emptied. */
        savesForm: Boolean = false,
        sent: List<NoticeFile> = emptyList(),
        change: suspend () -> DecodedResponse<CongregationMessages>,
    ) {
        if (state.messageSending || !state.canSendMessages()) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(messageSending = true, error = null, notice = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.NOTICE_BOARD) { change() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            result.getOrNull()?.let { showChangedNotices(session.deviceId, it) }
            state = state.copy(
                messageSending = false,
                messageSentCount = state.messageSentCount + if (savesForm && result.isSuccess) 1 else 0,
                noticeFiles = if (result.isSuccess) state.noticeFiles - sent.toSet() else state.noticeFiles,
                notice = done.takeIf { result.isSuccess },
                error = result.exceptionOrNull()?.let(::messageError),
            )
            if (result.exceptionOrNull()?.showsOutdatedNotices() == true) readNoticesAgain(session.deviceId)
        }
    }

    /** WordPress refused a change because the notice was changed or turned off meanwhile: the list shows it so, under the refusal. */
    private fun readNoticesAgain(deviceId: String) {
        if (messagesReading) return
        readMessages(deviceId) { freshNotices(deviceId) }
    }

    private suspend fun showChangedNotices(deviceId: String, answer: DecodedResponse<CongregationMessages>) {
        keepSavedNotices(deviceId, answer.raw)
        showMessages(deviceId, answer.value, sent = state.adminOverview.changes)
        // An elder's change to a notice that was changed or turned off just now can't be approved any more.
        if (state.noticeProposals.held?.proposals?.waiting.orEmpty().any { it.isChange }) refreshNoticeProposals()
    }

    /**
     * The Notice board opens. Its notices are read first when they are from before this account
     * could approve any: only they say so, and their version stays the same when it becomes so.
     */
    private fun readNoticeProposalsAsBoardOpens() {
        val deviceId = state.session?.deviceId
        val busy = state.loading || messagesReading || fullLoadsRunning > 0
        if (deviceId != null && !busy && state.approvesNoticesUnknownToBoard()) {
            // Its end reads what waits.
            readMessages(deviceId) { freshNotices(deviceId) }
        } else {
            refreshNoticeProposals()
        }
    }

    /** After the board was read again, or everything was, while it is on screen. */
    private fun refreshNoticeProposalsOnBoard() {
        if (state.tab == AppTab.MESSAGES && !state.moreOpen && !state.inboxOpen) refreshNoticeProposals()
    }

    /**
     * Reads what waits for approval, on the phone of who writes such notices or approves them. A
     * failure shows on the board itself, which stays usable without it.
     */
    fun refreshNoticeProposals() {
        // Under the saved copy it is not known what this phone may do; the load on its way comes back here.
        if (state.messages?.hasProposals != true || state.messagesFromSavedCopy) return
        // What is being sent is answered with the whole list.
        if (state.noticeProposals.saving) return
        val session = api.currentSession() ?: return
        if (state.session?.deviceId != session.deviceId) return
        if (blockInsecureAdminAccess(session.mode) { refreshNoticeProposals() }) return
        val generation = ++noticeProposalsGeneration
        val participantId = state.profile?.participant?.id
        val sent = state.adminOverview.changes
        state = state.copy(noticeProposals = state.noticeProposals.copy(reading = true))
        viewModelScope.launch {
            val result = captureRequest { api.noticeProposals() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // Asked for again meanwhile, or something was sent: that answer knows more.
            if (generation != noticeProposalsGeneration) return@launch
            result.exceptionOrNull()?.let { error ->
                state = state.copy(noticeProposals = state.noticeProposals.afterFailedRead(error))
                // Refused: what this phone may do has changed, which the notices say.
                if (state.noticeProposals.unavailable && !error.isMissingRoute()) readBoardForProposals(session, fresh = true)
            }
            result.getOrNull()?.let { list ->
                val rightsChanged = state.noticeRightsChanged(list)
                state = state.withNoticeProposals(HeldNoticeProposals(session.deviceId, participantId, list), sent)
                readBoardForProposals(session, fresh = rightsChanged)
            }
        }
    }

    /**
     * Reads the notices on the board after the list of what waits, so that the text a change starts
     * with is never older than the revision the list has for it. Nothing is read when they already
     * go together. [fresh]: they are known to be others by now.
     */
    private suspend fun readBoardForProposals(session: MobileSession, fresh: Boolean) {
        val held = state.noticeProposals.held
        val known = state.noticeProposals.boardVersion == state.messages?.version || held?.proposals?.revisions.isNullOrEmpty()
        if (known && !fresh) return
        val sent = state.adminOverview.changes
        val board = captureRequest { if (fresh) freshNotices(session.deviceId) else messagesIfChanged(session.server) }
            .getOrNull() ?: return
        if (answerArrivedTooLate(session)) return
        showMessages(session.deviceId, board, sent)
        // Another list came meanwhile: its own read of the board is on its way.
        if (state.noticeProposals.held === held) {
            state = state.copy(noticeProposals = state.noticeProposals.copy(boardVersion = board.version))
        }
    }

    /**
     * Sends a new notice, or a change to [noticeId], to the Coordinator and Secretary. The form
     * keeps its text until WordPress has it, and sends it again under the same id ([attempt]).
     */
    fun proposeNotice(attempt: NoticeProposalAttempt, draft: NoticeDraft, noticeId: String?) {
        changeNoticeProposals(
            done = "Sent for approval.",
            change = { api.proposeNotice(attempt.id, draft, noticeId) },
            saved = { afterSending(attempt, it) },
            failed = { afterFailedSending(attempt, it) },
            failure = { error -> messageError(error) + if (error.mayHaveBeenSaved()) NOTICE_KEPT_AFTER_LOST_ANSWER else "" },
        )
    }

    /** Takes back this phone's own notice while it waits; its text then goes back into the form. */
    fun takeBackNotice(id: String) {
        val item = state.noticeApprovals()?.list?.waiting?.firstOrNull { it.id == id && it.mine } ?: return
        changeNoticeProposals(
            done = null,
            start = { whileTakingBack(item) },
            change = { api.withdrawNoticeProposal(id) },
            saved = { copy(saving = false).withList(it) },
            failed = { afterFailedTakingBack(id, it) },
        )
    }

    /** The form has the text of what was taken back. */
    fun takenBackNoticesShown() {
        if (state.noticeProposals.takenBack.isEmpty()) return
        state = state.copy(noticeProposals = state.noticeProposals.copy(takenBack = emptyList()))
    }

    /** The Coordinator's or Secretary's answer. An approved notice is on the board from then on, which is read again. */
    fun decideNotice(id: String, approve: Boolean, reason: String?) {
        val item = state.noticeApprovals()?.takeIf { it.canApprove }?.list?.waiting?.firstOrNull { it.id == id } ?: return
        changeNoticeProposals(
            done = noticeDecisionDone(item, approve),
            numbers = arrayOf(AdminNumber.NOTICES_TO_APPROVE) + if (approve) arrayOf(AdminNumber.NOTICE_BOARD) else emptyArray(),
            change = { api.decideNoticeProposal(id, approve, reason, shownFiles = item.attachments.map { it.id }) },
            saved = { copy(saving = false).withList(it) },
            failed = { copy(saving = false) },
            changesBoard = approve,
        )
    }

    /** One change to what waits; WordPress answers with all of it as it is now. */
    private fun changeNoticeProposals(
        done: String?,
        change: suspend () -> NoticeProposals,
        saved: NoticeProposalsUiState.(HeldNoticeProposals) -> NoticeProposalsUiState,
        failed: NoticeProposalsUiState.(Throwable) -> NoticeProposalsUiState,
        start: NoticeProposalsUiState.() -> NoticeProposalsUiState = NoticeProposalsUiState::whileSaving,
        failure: (Throwable) -> String = ::messageError,
        numbers: Array<AdminNumber> = emptyArray(),
        /** An approval: the notices on the board are others after it. */
        changesBoard: Boolean = false,
    ) {
        if (state.noticeProposals.saving || state.noticeApprovals() == null) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val participantId = state.profile?.participant?.id
        val overtaken = state.noticeProposals.reading
        noticeProposalsGeneration += 1
        state = state.copy(noticeProposals = state.noticeProposals.start(), error = null, notice = null)
        viewModelScope.launch {
            val result = if (numbers.isEmpty()) captureRequest(change) else captureChange(*numbers, block = change)
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            result.getOrNull()?.let { list ->
                val rightsChanged = state.noticeRightsChanged(list)
                state = state
                    .withNoticeProposals(HeldNoticeProposals(session.deviceId, participantId, list), state.adminOverview.changes, saved)
                    .copy(notice = done)
                rereadInboxWithRequests()
                readBoardForProposals(session, fresh = changesBoard || rightsChanged)
            }
            result.exceptionOrNull()?.let { error ->
                state = state.copy(noticeProposals = state.noticeProposals.failed(error), error = failure(error))
                // The list, and the board under it, show what has changed meanwhile, under the refusal.
                if (error.leavesProposalsUnknown() || overtaken) {
                    if (changesBoard || error.showsOutdatedProposals()) readBoardForProposals(session, fresh = true)
                    refreshNoticeProposals()
                }
            }
        }
    }

    /**
     * Adds the picked files: to the notice being written, which posts with them, or straight to
     * [noticeId], one showing already, as [revision] has it. The files that can't be added are named;
     * the others are.
     */
    fun addNoticeFiles(picked: List<Uri>, noticeId: String?, revision: String?) {
        if (state.messageSending || !state.canSendMessages()) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val board = state.messages ?: return
        val resolver = getApplication<Application>().contentResolver
        state = state.copy(messageSending = true, error = null, notice = null)
        viewModelScope.launch {
            val held = if (noticeId == null) {
                state.noticeFiles.map { it.bytes.size.toLong() }.toMutableList()
            } else {
                board.messages.firstOrNull { it.id == noticeId }?.attachments.orEmpty().map { it.byteSize }.toMutableList()
            }
            var added = 0
            var error: String? = null
            var outdated = false
            for (uri in picked) {
                val file = withContext(Dispatchers.IO) { readNoticeFile(resolver, uri, board.attachmentMaxBytes) }
                if (state.session?.deviceId != session.deviceId) return@launch
                val problem = noticeFileProblem(file, held, board)
                if (file == null || problem != null) {
                    error = problem
                    continue
                }
                if (noticeId == null) {
                    state = state.copy(noticeFiles = state.noticeFiles + file)
                } else {
                    val result = captureRequest { api.addNoticeFile(noticeId, file, revision) }
                    result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
                    if (state.session?.deviceId != session.deviceId) return@launch
                    val answer = result.getOrNull()
                    if (answer == null) {
                        error = result.exceptionOrNull()?.let(::messageError)
                        outdated = result.exceptionOrNull()?.showsOutdatedNotices() == true
                        break
                    }
                    showChangedNotices(session.deviceId, answer)
                }
                held += file.bytes.size.toLong()
                added += 1
            }
            state = state.copy(
                messageSending = false,
                notice = (if (added == 1) "File added." else "$added files added.").takeIf { added > 0 && noticeId != null },
                error = error,
            )
            if (outdated) readNoticesAgain(session.deviceId)
        }
    }

    /** Takes a file off the notice being written. */
    fun dropNoticeFile(file: NoticeFile) {
        if (!state.messageSending) state = state.copy(noticeFiles = state.noticeFiles - file)
    }

    /**
     * Adds the picked files to the notice being written for approval in the form with [formId], which
     * has files of these sizes from an earlier one ([kept]). They go with it when it is sent. The files
     * that can't be added are named; the others are.
     */
    fun addProposalFiles(picked: List<Uri>, formId: String, kept: List<Long>) {
        val limits = state.noticeApprovals()?.list?.fileLimits ?: return
        if (state.readingProposalFiles || state.noticeProposals.saving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val resolver = getApplication<Application>().contentResolver
        state = state.copy(readingProposalFiles = true, error = null, notice = null)
        viewModelScope.launch {
            var error: String? = null
            for (uri in picked) {
                val file = withContext(Dispatchers.IO) { readNoticeFile(resolver, uri, limits.attachmentMaxBytes) }
                if (state.session?.deviceId != session.deviceId) return@launch
                val before = state.proposalFiles[formId].orEmpty()
                val problem = noticeFileProblem(file, kept + before.map { it.bytes.size.toLong() }, limits)
                if (file == null || problem != null) {
                    error = problem
                } else {
                    state = state.copy(proposalFiles = state.proposalFiles + (formId to before + file))
                }
            }
            state = state.copy(readingProposalFiles = false, error = error)
        }
    }

    /** Takes a file off the notice being written for approval in the form with [formId]. */
    fun dropProposalFile(formId: String, file: NoticeFile) {
        if (state.noticeProposals.saving) return
        state = state.copy(proposalFiles = state.proposalFiles + (formId to state.proposalFiles[formId].orEmpty() - file))
    }

    /** Only these forms are left: the files picked for another, which was sent or discarded, go with it. */
    fun keepProposalFilesOf(formIds: Set<String>) {
        if (!formIds.containsAll(state.proposalFiles.keys)) {
            state = state.copy(proposalFiles = state.proposalFiles.filterKeys { it in formIds })
        }
    }

    /**
     * A notice was closed: what its window said about a file is not repeated behind it. Also when one is
     * opened: a file that failed after its notice was closed is not what the next opening is about.
     */
    fun clearNoticeFileError() {
        val shown = state.noticeFileError ?: return
        state = state.copy(noticeFileError = null, error = state.error.takeIf { it != shown.message })
    }

    /**
     * Downloads a notice's file and opens it in the app the phone uses for its type. [inDialog]: the
     * notice is open in a window of its own, which says why it did not work. A notice that is open in
     * the page itself has the error banner above it. [forApproval]: it waits for approval, or was not
     * approved.
     */
    fun openNoticeFile(noticeId: String, file: NoticeAttachment, inDialog: Boolean = true, forApproval: Boolean = false) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(
                error = PDF_ALREADY_PREPARING_MESSAGE,
                noticeFileError = NoticeFileError(noticeId, PDF_ALREADY_PREPARING_MESSAGE).takeIf { inDialog },
            )
            return
        }
        state = state.copy(openingNoticeFile = file.id, error = null, noticeFileError = null, notice = null, pdfShare = null)
        jobs.replace(
            ViewModelJobSlot.NOTICE_FILE,
            launchPdfShare(
                download = {
                    // The one that is shown is here already.
                    state.noticePreviews[file.id]?.let { NoticeFileDownload(noticeFileShareName(file), it.bytes.copyOf()) }
                        ?: api.noticeFile(noticeId, file, forApproval)
                },
                stillWanted = { pdfShareStillLive(session) && state.openingNoticeFile == file.id },
                onDownloadFailure = { failure ->
                    val message = messageError(failure)
                    state = state.copy(
                        openingNoticeFile = null,
                        error = message,
                        noticeFileError = NoticeFileError(noticeId, message).takeIf { inDialog },
                    )
                    // It was answered or taken back meanwhile, and its file went with it.
                    if (forApproval && failure.showsOutdatedProposals()) refreshNoticeProposals()
                },
                onStaged = { download, uri ->
                    if (uri != null) {
                        state.copy(
                            openingNoticeFile = null,
                            noticeFileError = null,
                            pdfShare = PdfShare(
                                uri = uri,
                                fileName = download.fileName,
                                periodLabel = "",
                                subject = file.fileName,
                                openAs = file.mimeType,
                                noticeId = noticeId.takeIf { inDialog },
                            ),
                        )
                    } else {
                        val message = "The file could not be opened on this phone."
                        state.copy(
                            openingNoticeFile = null,
                            error = message,
                            noticeFileError = NoticeFileError(noticeId, message).takeIf { inDialog },
                        )
                    }
                },
            ),
        )
    }

    /**
     * What an open notice shows of its files. One is read at a time: WordPress.com refuses many requests
     * at once. A file that does not come says nothing here: its row stays, and a tap on it says why.
     * Those of the pinned notice go before what else waits, and come from this phone when it has them.
     */
    internal val noticePreviews = object : NoticePreviewSource {
        private val turn = Mutex()

        override fun kept(file: NoticeAttachment): ImageBitmap? = state.noticePreviews[file.id]?.image

        override suspend fun read(noticeId: String, file: NoticeAttachment, forApproval: Boolean): ImageBitmap? = turn.withLock {
            state.noticePreviews[file.id]?.let { return it.image }
            val session = api.currentSession() ?: return null
            if (blockInsecureAdminAccess(session.mode)) return null
            val kept = withContext(Dispatchers.IO) { keptPinnedFile(session.deviceId, file) }
            val bytes = kept ?: run {
                val result = captureRequest { api.noticeFile(noticeId, file, forApproval, first = file.id in pinnedFileIds.orEmpty()) }
                result.exceptionOrNull()?.let { returnToPairingIfConnectionWasCleared(it) }
                result.getOrNull()?.bytes ?: return null
            }
            val image = withContext(Dispatchers.Default) { drawNoticePreview(file, bytes, getApplication<Application>().cacheDir) }
            if (!coroutineScope { pdfShareStillLive(session) }) return null
            state = state.copy(noticePreviews = state.noticePreviews.keeping(file.id, NoticePreview(image, bytes)))
            if (kept == null) keepPinnedFile(session.deviceId, file.id, bytes)
            image
        }
    }

    /** The newest notices are [messages]: what is kept of another pinned one goes, and what is here already of this one stays. */
    private fun keepOnlyPinnedFiles(deviceId: String, messages: CongregationMessages) {
        val ids = messages.pinnedFiles().map { (_, file) -> file.id }.toSet()
        pinnedFileIds = ids
        viewModelScope.launch(Dispatchers.IO) {
            try {
                offlineSnapshot.keepOnlyPinnedFiles(pinnedFileIds.orEmpty())
            } catch (_: Exception) {
                // The next answer with the notices tries again.
            }
        }
        ids.forEach { id -> state.noticePreviews[id]?.let { keepPinnedFile(deviceId, id, it.bytes) } }
    }

    /** As [keepSavedCopy], for a file of the pinned notice. */
    private fun keepPinnedFile(deviceId: String, fileId: String, bytes: ByteArray) {
        if (!state.storage.keepOfflineCopy) return
        val eraseCount = offlineSnapshot.eraseCount()
        viewModelScope.launch(Dispatchers.IO) {
            try {
                fun wanted() = state.storage.keepOfflineCopy && fileId in pinnedFileIds.orEmpty()
                if (!wanted() || state.session?.deviceId != deviceId) return@launch
                val written = offlineSnapshot.keepPinnedFile(deviceId, fileId, bytes, ifEraseCount = eraseCount)
                if (written && (!wanted() || api.currentSession()?.deviceId != deviceId)) {
                    offlineSnapshot.keepOnlyPinnedFiles(pinnedFileIds.orEmpty() - fileId)
                }
            } catch (_: Exception) {
                // It is read from WordPress again the next time.
            }
        }
    }

    private fun keptPinnedFile(deviceId: String, file: NoticeAttachment): ByteArray? {
        if (!state.storage.keepOfflineCopy) return null
        return runCatching { offlineSnapshot.pinnedFile(deviceId, file.id) }.getOrNull()?.takeIf { it.size.toLong() == file.byteSize }
    }

    /**
     * Offer (true) or withdraw this phone's own offer (false) to take a
     * visiting speaker for coffee or a meal. The first offer wins.
     */
    fun setPublicTalkHospitality(talkId: String, offer: Boolean) {
        if (state.publicTalkSaving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(publicTalkSaving = true, error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { api.setPublicTalkHospitality(talkId, offer) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val hospitality = result.getOrNull()
            state = state.copy(
                publicTalkSaving = false,
                schedule = hospitality?.let { saved ->
                    state.schedule?.withPublicTalk(talkId) { it.copy(hospitality = saved) }
                } ?: state.schedule,
                notice = when {
                    hospitality == null -> null
                    offer -> "Thank you. The coordinator can see that you'll provide hospitality."
                    else -> "Your hospitality offer was withdrawn."
                },
                error = result.exceptionOrNull()?.let(::readable),
            )
            // Saved: the person's own assignments and the talk's version changed with it. Refused:
            // someone may have offered first, or the groups who may offer changed. Keep the thanks
            // or the reason, and show what is current.
            if (reloadsAfterHospitality(result.exceptionOrNull())) {
                state = state.copy(loading = true, adminDataFresh = false)
                loadConnectedData(keepNotice = true, keepError = true, scheduleOnly = true)
            }
        }
    }

    /**
     * A group chosen under Hospitality from was retired or combined since the schedule
     * loaded. Load the schedule again, keeping the editor open with WordPress's reason, so
     * the boxes show the groups as they are now and the next Save sends only those.
     */
    private suspend fun reloadAfterRefusedTalkSave(error: Throwable?) {
        if (!reloadsAfterPublicTalkSaveFailure(error)) return
        state = state.copy(loading = true, adminDataFresh = false)
        loadConnectedData(scheduleOnly = true)
    }

    /** Open the Away dates screen and load the publisher's away dates. */
    fun openAwayDates() {
        if (!state.canUseAwayDates()) return
        val current = state.awayDates
        if (current?.loading == true || current?.saving == true) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(awayDates = AwayDatesUiState(dates = current?.dates, loading = true))
        loadAwayDates(session)
    }

    fun closeAwayDates() {
        if (state.awayDates?.saving == true) return
        state = state.copy(awayDates = null)
    }

    /** Load the away dates again, after a failed load. */
    fun reloadAwayDates() {
        val current = state.awayDates ?: return
        if (current.loading || current.saving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(awayDates = current.copy(loading = true, error = null))
        loadAwayDates(session)
    }

    private fun loadAwayDates(session: MobileSession) {
        viewModelScope.launch {
            val result = captureRequest { api.awayDates() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val current = state.awayDates ?: return@launch
            state = state.copy(
                awayDates = result.fold(
                    onSuccess = { current.copy(dates = it, loading = false, error = null) },
                    onFailure = { current.copy(loading = false, error = readable(it)) },
                ),
            )
        }
    }

    /**
     * Add an away period. WordPress refuses one that covers a part the
     * publisher already has, and says which.
     */
    fun addAwayDate(request: AwayPeriodRequest) {
        val current = state.awayDates ?: return
        if (current.saving || current.loading) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(awayDates = current.copy(saving = true, saveError = null, saved = null))
        viewModelScope.launch {
            val result = captureRequest { api.addAwayDate(request) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val open = state.awayDates ?: return@launch
            state = result.fold(
                onSuccess = {
                    state.copy(
                        awayDates = open.copy(
                            dates = it,
                            saving = false,
                            error = null,
                            saved = "Your away dates were saved.",
                            addedCount = open.addedCount + 1,
                        ),
                    )
                },
                onFailure = { state.copy(awayDates = open.copy(saving = false, saveError = readable(it))) },
            )
            reloadAwayDatesAfterConflict(session, result)
        }
    }

    /** Remove an away period the publisher added in the app. */
    fun removeAwayDate(key: String) {
        val current = state.awayDates ?: return
        if (current.saving || current.loading) return
        if (current.dates?.periods?.none { it.key == key && it.addedInApp } != false) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(awayDates = current.copy(saving = true, saveError = null, saved = null))
        viewModelScope.launch {
            val result = captureRequest { api.removeAwayDate(key) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val open = state.awayDates ?: return@launch
            state = result.fold(
                onSuccess = {
                    state.copy(
                        awayDates = open.copy(dates = it, saving = false, error = null, saved = "The away dates were removed."),
                    )
                },
                onFailure = { state.copy(awayDates = open.copy(saving = false, saveError = readable(it))) },
            )
            reloadAwayDatesAfterConflict(session, result)
        }
    }

    /**
     * WordPress refused an add or remove because the saved dates aren't what
     * the screen shows: an earlier answer was lost, or the secretary changed
     * them. Show what is saved. A clash with a part changes nothing saved.
     */
    private fun reloadAwayDatesAfterConflict(session: MobileSession, result: Result<*>) {
        val refusal = result.exceptionOrNull() as? ApiException ?: return
        if (refusal.status != 409 || refusal.code == "clm_away_period_clashes") return
        val open = state.awayDates ?: return
        if (open.loading || open.saving) return
        state = state.copy(awayDates = open.copy(loading = true))
        loadAwayDates(session)
    }

    /** Clear the reason the last notice could not be sent, when its dialog opens or closes. */
    fun clearNoticeError() {
        if (state.noticeError != null) state = state.copy(noticeError = null)
    }

    /**
     * Tell whoever schedules a part that this publisher can't do it. The part
     * stays theirs until it is given to someone else.
     */
    fun sendAssignmentNotice(target: String, reason: String) {
        if (state.noticeSaving) return
        val selfService = state.ownAssignments?.selfService ?: return
        if (target !in selfService.noticeTargets) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(noticeSaving = true, noticeError = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.PUBLISHER_NOTICES) { api.sendAssignmentNotice(target, reason.trim()) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val notices = result.getOrNull()
            // The part moved to someone else (404), or the notice, the date or the meeting
            // changed (409): reload, which can close the dialog, so say why on the screen as well.
            val stale = (result.exceptionOrNull() as? ApiException)?.status.let { it == 404 || it == 409 }
            state = if (notices != null) {
                state.copy(
                    noticeSaving = false,
                    noticeSentCount = state.noticeSentCount + 1,
                    ownAssignments = state.ownAssignments.withOwnNotices(notices),
                    notice = "Sent. They can see that you can't do this part.",
                    error = null,
                )
            } else {
                val reason = result.exceptionOrNull()?.let(::readable)
                state.copy(noticeSaving = false, noticeError = reason, error = if (stale) reason else state.error)
            }
            if (stale) {
                state = state.copy(loading = true, adminDataFresh = false)
                loadConnectedData(keepError = true, scheduleOnly = true)
            }
            // One more waits, on a phone that receives them as well.
            if (notices != null) readOutdatedNumbers()
        }
    }

    /**
     * Take back a notice this publisher sent ("I can do it after all"), while nobody has
     * handled it. Less than a week before the part WordPress refuses it in its own words
     * (409 clm_notice_too_late), and the reload below brings the card up to date.
     */
    fun withdrawAssignmentNotice(noticeId: String) {
        if (state.noticeSaving) return
        if (state.ownAssignments?.selfService?.notices?.none { it.id == noticeId && !it.seen } != false) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(noticeSaving = true, error = null, notice = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.PUBLISHER_NOTICES) { api.withdrawAssignmentNotice(noticeId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val notices = result.getOrNull()
            val status = (result.exceptionOrNull() as? ApiException)?.status
            state = state.copy(
                noticeSaving = false,
                ownAssignments = notices?.let { state.ownAssignments.withOwnNotices(it) } ?: state.ownAssignments,
                notice = notices?.let { NOTICE_TAKEN_BACK_NOTICE },
                error = when {
                    notices != null -> null
                    status == 404 -> "This notice is no longer there."
                    else -> result.exceptionOrNull()?.let(::readable)
                },
            )
            // Someone may have handled it meanwhile, or it is gone: show what is current.
            if (status == 404 || status == 409) {
                state = state.copy(loading = true, adminDataFresh = false)
                loadConnectedData(keepError = true, scheduleOnly = true)
            }
            if (notices != null) readOutdatedNumbers()
        }
    }

    /** Mark a publisher's notice handled, on a phone whose account schedules that part. */
    fun markAssignmentNoticeHandled(noticeId: String) {
        if (state.noticeSaving) return
        if (state.schedule?.publisherNotices?.none { it.id == noticeId } != false) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(noticeSaving = true, error = null, notice = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.PUBLISHER_NOTICES) { api.markAssignmentNoticeHandled(noticeId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val notices = result.getOrNull()
            // A Requests answer asked for before this still lists the notice as open.
            if (notices != null) requestsOrder.markedHandled()
            val status = (result.exceptionOrNull() as? ApiException)?.status
            state = state.copy(
                noticeSaving = false,
                schedule = when {
                    notices != null -> state.schedule?.copy(publisherNotices = notices)
                    // The notice is gone (its publisher was removed): drop it now.
                    status == 404 -> state.schedule?.let { schedule ->
                        schedule.copy(publisherNotices = schedule.publisherNotices?.filterNot { it.id == noticeId })
                    }
                    else -> state.schedule
                },
                notice = notices?.let { "Marked handled." },
                error = when {
                    notices != null -> null
                    status == 404 -> "This notice is no longer there."
                    else -> result.exceptionOrNull()?.let(::readable)
                },
            )
            if (notices != null) state = state.withNumbersRead(AdminNumber.PUBLISHER_NOTICES)
            if (notices != null || status == 404 || status == 409) rereadInboxWithRequests()
            // Withdrawn, gone, or no longer this phone's to handle: show what is current.
            if (status == 403 || status == 404 || status == 409) {
                state = state.copy(loading = true, adminDataFresh = false)
                loadConnectedData(keepError = true, scheduleOnly = true)
            }
            // More > Requests now lists it among those handled.
            if (notices != null && (state.publisherRequests != null || state.tab == AppTab.REQUESTS)) refreshRequests()
        }
    }

    // ---- More > Field service meetings ----------------------------------------------

    /** A load asked for while one runs: it runs again when that one ends, so a save is never shown undone. */
    private var fieldServiceMeetingsReloadWanted = false
    private var shepherdingReloadWanted = false
    private var lastVisitsReloadWanted = false
    private var groupVisitsReloadWanted = false
    private var specialEventsReloadWanted = false
    private var familiesReloadWanted = false

    /**
     * The congregation's date, as the last schedule said, or else as [lastLoaded] (the screen's
     * own last answer) said: a territory-only Group Overseer phone has no schedule. The phone's
     * own date until either has.
     */
    private fun congregationToday(lastLoaded: String?): LocalDate =
        state.schedule?.siteToday?.let(::parseScheduleDateOrNull)
            ?: lastLoaded?.let(::parseScheduleDateOrNull)
            ?: LocalDate.now()

    /** Load the six weeks of meetings, keeping what is shown if that fails. */
    fun refreshFieldServiceMeetings() {
        val session = api.currentSession() ?: return
        if (!state.canManageFieldServiceMeetings()) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.fieldServiceMeetings ?: FieldServiceMeetingsUiState()
        if (shown.loading) {
            fieldServiceMeetingsReloadWanted = true
            return
        }
        fieldServiceMeetingsReloadWanted = false
        val (from, to) = fieldServiceMeetingsRange(congregationToday(shown.bundle?.today))
        state = state.copy(fieldServiceMeetings = shown.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.fieldServiceMeetings(from, to) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // The screen went meanwhile (WordPress no longer offers it): nothing to show.
            val current = state.fieldServiceMeetings ?: return@launch
            val failure = result.exceptionOrNull()
            // Refused: what WordPress no longer stands behind is not shown any longer.
            val refused = failure?.refusesTheScreen() == true
            val bundle = result.getOrNull() ?: current.bundle.takeUnless { refused }
            val noticeTarget = current.overseerFor
                ?.takeIf { failure == null && state.activeSurface() == ConnectedSurface.Tab(AppTab.FIELD_SERVICE_MEETINGS) }
            val reloaded = current.withReloadedBundle(bundle)
            val dialog = reloaded.dialog
                // Requests > Change overseer: the date it was tapped for, while its screen is still in front,
                // with neither More nor the Inbox over it.
                ?: noticeTarget?.let { target -> bundle?.overseerDialogFor(target) }
            val overseerNotice = if (current.dialog == null && dialog == null && noticeTarget != null) {
                bundle?.overseerNoticeProblem(noticeTarget)
            } else {
                null
            }
            if (current.pdfBusy && dialog == null) {
                // The Export dialog went with what it listed: nothing is shared.
                jobs.cancel(ViewModelJobSlot.FIELD_SERVICE_MEETINGS_PDF)
            }
            state = state.copy(
                fieldServiceMeetings = reloaded.copy(
                    loading = false,
                    loadError = failure?.let { fieldServiceMeetingProblem(it) ?: readable(it) },
                    dialog = dialog,
                    overseerFor = null,
                    pdfBusy = current.pdfBusy && dialog != null,
                ),
                // What a closed dialog had to say is said above the screen instead.
                error = current.dialogError.takeIf { current.dialog != null && dialog == null && !refused } ?: state.error,
                notice = overseerNotice ?: state.notice,
            )
            if (fieldServiceMeetingsReloadWanted) {
                refreshFieldServiceMeetings()
            } else if (refused) {
                // No longer this account's: WordPress says again whether the screen stays.
                reloadScheduleAfterRefusal(withFieldService = true)
            }
        }
    }

    /** Requests > Change overseer: the date [noticeTarget] names opens once the meetings, shown next, have loaded. */
    fun changeOverseerWhenLoaded(noticeTarget: String) {
        val meetings = state.fieldServiceMeetings ?: FieldServiceMeetingsUiState()
        state = state.copy(fieldServiceMeetings = meetings.copy(overseerFor = noticeTarget))
    }

    fun openFieldServiceMeetingDialog(dialog: FieldServiceMeetingDialog) {
        val meetings = state.fieldServiceMeetings ?: return
        if (meetings.saving || meetings.pdfBusy) return
        if (!fieldServiceMeetingDialogStillOpen(dialog, meetings.bundle)) {
            // Every coming date of the meeting is cancelled.
            if (dialog is FieldServiceMeetingDialog.ChangeOverseer) state = state.copy(notice = OVERSEER_NO_DATES_MESSAGE)
            return
        }
        state = state.copy(fieldServiceMeetings = meetings.withDialogOpened(dialog))
    }

    /**
     * Closes the open dialog, or goes back to Whose turn when it was opened from there; while the
     * PDF is being prepared, this stops it and nothing is shared.
     */
    fun closeFieldServiceMeetingDialog() {
        val meetings = state.fieldServiceMeetings ?: return
        if (meetings.saving) return
        if (meetings.pdfBusy) {
            jobs.cancel(ViewModelJobSlot.FIELD_SERVICE_MEETINGS_PDF)
        }
        state = state.copy(fieldServiceMeetings = meetings.withDialogClosed().copy(pdfBusy = false))
    }

    /** Add a repeating meeting from [dialog] (Add), or save the changes made in it (Edit). */
    fun saveFieldServiceArrangement(dialog: FieldServiceMeetingDialog, save: FieldServiceArrangementSave) {
        val matches = when (dialog) {
            FieldServiceMeetingDialog.AddArrangement -> save.id == null
            is FieldServiceMeetingDialog.EditArrangement -> save.id == dialog.arrangementId
            else -> false
        }
        if (!matches) return
        // Weekly or monthly as the save leaves it: what it says, else what is stored.
        val repeat = save.repeat
            ?: save.id?.let { state.fieldServiceMeetings?.bundle?.arrangement(it)?.repeat }
            ?: FieldServiceRepeat.WEEKLY
        writeFieldServiceMeeting(dialog, if (save.id == null) repeatingMeetingAddedNotice(repeat) else repeatingMeetingSavedNotice(repeat)) {
            api.saveFieldServiceArrangement(save)
        }
    }

    fun retireFieldServiceArrangement(dialog: FieldServiceMeetingDialog.RetireArrangement) {
        val arrangement = state.fieldServiceMeetings?.bundle?.arrangement(dialog.arrangementId) ?: return
        writeFieldServiceMeeting(dialog, repeatingMeetingRetiredNotice(arrangement.repeat)) {
            api.retireFieldServiceArrangement(arrangement.id, arrangement.rowVersion)
        }
    }

    /** Change one date (Change overseer, Change this date, or Change and restore), or add a one-off meeting (Add one-off). */
    fun saveFieldServiceDate(dialog: FieldServiceMeetingDialog, save: FieldServiceDateSave) {
        val bundle = state.fieldServiceMeetings?.bundle ?: return
        if (dialog is FieldServiceMeetingDialog.ChangeOverseer) {
            // Another brother and nothing else, for one of the dates the dialog offers.
            val brother = save.conductorParticipantId?.value ?: return
            val meeting = bundle.overseerDates(dialog).firstOrNull { overseerSave(it, brother) == save } ?: return
            writeFieldServiceMeeting(dialog, bundle.overseerSavedNotice(meeting, save)) { api.saveFieldServiceDate(save) }
            return
        }
        val matches = when (dialog) {
            FieldServiceMeetingDialog.AddOneOff -> save.overrideId == null && save.arrangementId == null
            // Its stored change, or its repeating meeting's date. One the editor opened before a stored
            // change was made meanwhile is still sent: WordPress refuses it as changed meanwhile.
            is FieldServiceMeetingDialog.ChangeDate -> bundle.meeting(dialog.meetingKey)?.let { meeting ->
                if (save.overrideId != null) {
                    save.overrideId == meeting.overrideId
                } else {
                    meeting.arrangementId != null && save.arrangementId == meeting.arrangementId && save.date == meeting.date
                }
            } == true
            else -> false
        }
        if (!matches) return
        val notice = when {
            dialog == FieldServiceMeetingDialog.AddOneOff -> "Meeting added."
            save.status == FieldServiceMeetingStatus.SCHEDULED -> "Meeting restored."
            else -> "Meeting saved for that date."
        }
        writeFieldServiceMeeting(dialog, notice) { api.saveFieldServiceDate(save) }
    }

    /**
     * Do what [dialog] asked about to its date: cancel, restore, delete, skip or hold it. [turnMovesOn]
     * is the choice made in the question before a date is skipped, whose groups take turns.
     */
    fun confirmFieldServiceDate(dialog: FieldServiceMeetingDialog.ConfirmDate, turnMovesOn: Boolean = true) {
        val meeting = state.fieldServiceMeetings?.bundle?.meeting(dialog.meetingKey) ?: return
        val write = fieldServiceDateWrite(meeting, dialog.action, turnMovesOn) ?: return
        writeFieldServiceMeeting(dialog, fieldServiceDateNotice(meeting, dialog.action)) {
            when (write) {
                is FieldServiceDateWrite.Save -> api.saveFieldServiceDate(write.save)
                is FieldServiceDateWrite.Remove -> api.removeFieldServiceDate(write.overrideId, write.rowVersion, write.turnGroupId)
            }
        }
    }

    /**
     * Downloads the field service meetings of [months] months (1 to 3) from [month] of [year] as
     * the PDF WordPress makes, stages it in the app cache, and asks the screen to open the share
     * sheet. Signed with the scope that reads the meetings; WordPress checks the account. The
     * Export dialog shows what goes wrong, and closing it stops the PDF.
     */
    fun shareFieldServiceMeetingsPdf(month: Int, year: Int, months: Int) {
        val current = state.fieldServiceMeetings ?: return
        if (current.dialog != FieldServiceMeetingDialog.ExportPdf || current.pdfBusy || current.saving) return
        val session = api.currentSession() ?: return
        if (!state.canManageFieldServiceMeetings()) return
        if (blockInsecureAdminAccess(session.mode)) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(fieldServiceMeetings = current.copy(dialogError = PDF_ALREADY_PREPARING_MESSAGE))
            return
        }
        state = state.copy(fieldServiceMeetings = current.copy(pdfBusy = true, dialogError = null), pdfShare = null)
        jobs.replace(ViewModelJobSlot.FIELD_SERVICE_MEETINGS_PDF, launchPdfShare(
            download = { api.fieldServiceMeetingsSchedulePdf(month, year, months) },
            // Closed meanwhile (Cancel, a lock, or the connection changed): share nothing.
            stillWanted = { pdfShareStillLive(session) && state.fieldServiceMeetings?.pdfBusy == true },
            onDownloadFailure = { failure ->
                val shown = state.fieldServiceMeetings ?: return@launchPdfShare
                state = state.copy(
                    fieldServiceMeetings = shown.copy(
                        pdfBusy = false,
                        dialogError = fieldServiceMeetingsPdfFailureMessage(failure) ?: readable(failure),
                    ),
                )
            },
            onStaged = { pdf, uri ->
                // The screen as it is now, not as it was before the file was written: a refresh that
                // ended meanwhile keeps its meetings and stays ended.
                val shown = state.fieldServiceMeetings ?: return@launchPdfShare null
                if (uri != null) {
                    val period = publicTalkSchedulePeriodLabel(month, year, months)
                    state.copy(
                        fieldServiceMeetings = shown.copy(pdfBusy = false, dialog = null, dialogError = null),
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = pdf.fileName,
                            periodLabel = period,
                            subject = "Field service meetings, $period",
                            chooserTitle = "Share field service meetings",
                        ),
                    )
                } else {
                    state.copy(
                        fieldServiceMeetings = shown.copy(
                            pdfBusy = false,
                            dialogError = "The PDF could not be prepared for sharing on this phone.",
                        ),
                    )
                }
            },
        ))
    }

    /**
     * Send one change while [dialog] is the one open (it can't change while this runs), then
     * show the meetings as WordPress has them. A refusal stays in the dialog; one that means
     * the list was out of date loads it again. One that means the phone may no longer arrange
     * meetings at all drops what was shown, and WordPress says again whether the screen stays.
     */
    private fun writeFieldServiceMeeting(dialog: FieldServiceMeetingDialog, notice: String, write: suspend () -> Unit) {
        val meetings = state.fieldServiceMeetings ?: return
        if (meetings.saving || meetings.dialog != dialog) return
        val session = api.currentSession() ?: return
        if (!state.canManageFieldServiceMeetings()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(fieldServiceMeetings = meetings.copy(saving = true, dialogError = null), error = null, notice = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.PUBLISHER_NOTICES) { write() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.fieldServiceMeetings ?: return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                val saved = current.withDialogSaved(notice)
                // Said in Whose turn when that shows again, else above the screen.
                state = state.copy(fieldServiceMeetings = saved, notice = notice.takeIf { saved.turnNotice == null })
                refreshFieldServiceMeetings()
                // Whose meeting it is decides what the person's own week says, and which notices are open.
                state = state.copy(loading = true, adminDataFresh = false)
                loadConnectedData(keepNotice = true, keepError = true, scheduleOnly = true)
                return@launch
            }
            val refusal = fieldServiceMeetingWriteRefusal(dialog, failure)
            val problem = refusal.message ?: readable(failure)
            if (refusal.accessLost) {
                state = state.copy(
                    fieldServiceMeetings = current.copy(
                        bundle = null,
                        saving = false,
                        loadError = problem,
                        dialog = null,
                        returnTo = null,
                        turnNotice = null,
                        dialogError = null,
                        detailsUnreadable = false,
                    ),
                )
                reloadScheduleAfterRefusal(withFieldService = true)
                return@launch
            }
            state = state.copy(
                fieldServiceMeetings = current.copy(
                    saving = false,
                    dialogError = problem,
                    detailsUnreadable = current.detailsUnreadable || refusal.detailsUnreadable,
                ),
            )
            if (refusal.reload) refreshFieldServiceMeetings()
        }
    }

    // ---- More > Shepherding ------------------------------------------------------------

    /**
     * Load the calls from a year back to 180 days ahead, keeping what is shown if that fails,
     * unless WordPress refused: then what it no longer stands behind (the notes too) goes.
     */
    fun refreshShepherding() {
        val session = api.currentSession() ?: return
        recheckShepherdingScreenLock()
        if (!state.canManageShepherding()) return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.shepherding?.lastVisitsShown == true) refreshLastVisits()
        val shown = state.shepherding ?: ShepherdingUiState()
        if (shown.loading) {
            shepherdingReloadWanted = true
            return
        }
        shepherdingReloadWanted = false
        val (from, to) = shepherdingRange(congregationToday(shown.bundle?.today))
        state = state.copy(shepherding = shown.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.shepherdingCalls(from, to) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.shepherding ?: return@launch
            val failure = result.exceptionOrNull()
            val refused = failure?.refusesTheScreen() == true
            val bundle: ShepherdingBundle? = result.getOrNull() ?: current.bundle.takeUnless { refused }
            val dialog = current.dialog?.takeIf { shepherdingDialogStillOpen(it, bundle) }
            state = state.copy(
                shepherding = current.copy(
                    bundle = bundle,
                    loading = false,
                    loadError = failure?.let { shepherdingProblem(it) ?: readable(it) },
                    dialog = dialog,
                    dialogError = current.dialogError.takeIf { dialog != null },
                    lastVisits = current.lastVisits.takeUnless { refused },
                ),
                error = current.dialogError.takeIf { current.dialog != null && dialog == null && !refused } ?: state.error,
            )
            if (shepherdingReloadWanted) {
                refreshShepherding()
            } else if (refused) {
                reloadScheduleAfterRefusal()
            }
        }
    }

    /** The page turned to Last visits, which are then read afresh, or away from them. */
    fun showLastVisits(shown: Boolean) {
        val shepherding = state.shepherding ?: return
        if (shepherding.lastVisitsShown == shown) return
        state = state.copy(shepherding = shepherding.copy(lastVisitsShown = shown))
        if (shown) refreshLastVisits()
    }

    /** Read when each publisher was last visited, keeping what is shown if that fails (see [withLastVisits]). */
    private fun refreshLastVisits() {
        val session = api.currentSession() ?: return
        recheckShepherdingScreenLock()
        if (!state.canManageShepherding()) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.shepherding ?: return
        if (shown.lastVisitsLoading) {
            lastVisitsReloadWanted = true
            return
        }
        lastVisitsReloadWanted = false
        state = state.copy(shepherding = shown.copy(lastVisitsLoading = true, lastVisitsError = null))
        viewModelScope.launch {
            val result = captureRequest { api.shepherdingOverview() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.shepherding ?: return@launch
            val failure = result.exceptionOrNull()
            state = state.copy(
                shepherding = current.withLastVisits(result.getOrNull(), failure, failure?.let(::readable)),
                error = if (lastVisitsReloadWanted) state.error else skipChangedFirstAfterReading(state.error, read = failure == null),
            )
            if (failure?.refusesTheScreen() == true) {
                reloadScheduleAfterRefusal()
            } else if (lastVisitsReloadWanted) {
                refreshLastVisits()
            }
        }
    }

    fun openShepherdingDialog(dialog: ShepherdingDialog) {
        val shepherding = state.shepherding ?: return
        if (shepherding.saving || !shepherdingDialogStillOpen(dialog, shepherding.bundle)) return
        state = state.copy(shepherding = shepherding.copy(dialog = dialog, dialogError = null))
    }

    fun closeShepherdingDialog() {
        val shepherding = state.shepherding ?: return
        if (shepherding.saving) return
        state = state.copy(shepherding = shepherding.copy(dialog = null, dialogError = null))
    }

    /** Add a call from [dialog] (Add or AddFor), or save the changes made in it (Edit). */
    fun saveShepherdingCall(dialog: ShepherdingDialog, save: ShepherdingCallSave) {
        val matches = when (dialog) {
            ShepherdingDialog.Add, is ShepherdingDialog.AddFor -> save.id == null
            is ShepherdingDialog.Edit -> save.id == dialog.callId
            is ShepherdingDialog.ConfirmDelete, is ShepherdingDialog.ConfirmSkip -> false
        }
        if (!matches) return
        writeShepherding(dialog, if (save.id == null) "Shepherding call added." else "Shepherding call saved.") {
            api.saveShepherdingCall(save)
            null
        }
    }

    /** Mark a planned or postponed call done, from its card. */
    fun markShepherdingCallDone(callId: String) {
        val call = state.shepherding?.bundle?.call(callId) ?: return
        if (!call.canMarkDone()) return
        writeShepherding(null, "Marked done.") {
            api.saveShepherdingCall(markDoneSave(call))
            null
        }
    }

    fun deleteShepherdingCall(dialog: ShepherdingDialog.ConfirmDelete) {
        if (state.shepherding?.bundle?.canDelete != true) return
        val call = state.shepherding?.bundle?.call(dialog.callId) ?: return
        writeShepherding(dialog, "Shepherding call deleted.") {
            api.deleteShepherdingCall(call.id, call.rowVersion)
            null
        }
    }

    /** Skip a publisher in the last visits, once its question is answered. */
    fun skipShepherdingVisit(dialog: ShepherdingDialog.ConfirmSkip) {
        writeShepherding(dialog, skippedNotice(dialog)) { api.saveShepherdingSkip(dialog.skip) }
    }

    /** Undo a skip in the last visits, from its card. */
    fun undoShepherdingSkip(publisherId: String) {
        val person = state.shepherding?.lastVisits?.publishers?.firstOrNull { it.id == publisherId } ?: return
        val until = person.skippedUntil ?: return
        writeShepherding(null, "${person.displayName} is no longer skipped.", SKIP_CHANGED_FIRST_READING) {
            api.saveShepherdingSkip(ShepherdingSkip(publisherId, skip = false, skippedUntil = until))
        }
    }

    /**
     * As [writeFieldServiceMeeting]; [dialog] null for a change made from a card, whose refusal shows above the screen.
     * [write] gives the last visits when WordPress answers with them: they are shown, and nothing else has changed.
     */
    private fun writeShepherding(
        dialog: ShepherdingDialog?,
        notice: String,
        changedFirst: String? = SKIP_CHANGED_FIRST_READING.takeIf { dialog is ShepherdingDialog.ConfirmSkip },
        write: suspend () -> ShepherdingOverview?,
    ) {
        val shepherding = state.shepherding ?: return
        if (shepherding.saving || shepherding.dialog != dialog) return
        val session = api.currentSession() ?: return
        recheckShepherdingScreenLock()
        if (!state.canManageShepherding()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(shepherding = shepherding.copy(saving = true, dialogError = null), error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { write() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.shepherding ?: return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                val saved = current.copy(saving = false, dialog = null, dialogError = null)
                result.getOrNull()?.let { lastVisits ->
                    state = state.copy(shepherding = saved.copy(lastVisits = lastVisits, lastVisitsError = null), notice = notice)
                    // An answer still on its way was asked for before this change.
                    if (current.lastVisitsLoading) lastVisitsReloadWanted = true
                    return@launch
                }
                state = state.copy(shepherding = saved, notice = notice)
                refreshShepherding()
                if (state.reloadsOverviewAfterShepherdingWrite()) {
                    state = state.copy(loading = true, adminDataFresh = false)
                    loadConnectedData(keepNotice = true, scheduleOnly = true)
                }
                return@launch
            }
            val refusal = shepherdingWriteRefusal(failure)
            val outdatedSkip = changedFirst.takeIf { refusal.reload }
            val problem = outdatedSkip ?: refusal.message ?: readable(failure)
            state = when {
                // No longer this phone's to arrange: the calls and their notes go at once.
                refusal.accessLost -> state.copy(
                    shepherding = current.copy(
                        bundle = null, saving = false, loadError = problem, dialog = null, dialogError = null, lastVisits = null,
                    ),
                )
                dialog == null || outdatedSkip != null ->
                    state.copy(shepherding = current.copy(saving = false, dialog = null, dialogError = null), error = problem)
                else -> state.copy(shepherding = current.copy(saving = false, dialogError = problem))
            }
            when {
                refusal.accessLost -> reloadScheduleAfterRefusal()
                refusal.reload -> refreshShepherding()
            }
        }
    }

    // ---- More > Shepherding > Group visits --------------------------------------------

    fun refreshGroupVisits() {
        val session = api.currentSession() ?: return
        if (!state.canManageGroupVisits()) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.groupVisits ?: GroupVisitsUiState()
        if (shown.loading) {
            groupVisitsReloadWanted = true
            return
        }
        groupVisitsReloadWanted = false
        val (from, to) = groupVisitsRange(congregationToday(shown.bundle?.today))
        state = state.copy(groupVisits = shown.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.groupVisits(from, to) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.groupVisits ?: return@launch
            val failure = result.exceptionOrNull()
            val refused = failure?.refusesTheScreen() == true
            val bundle: GroupVisitsBundle? = result.getOrNull() ?: current.bundle.takeUnless { refused }
            val dialog = current.dialog?.takeIf { groupVisitDialogStillOpen(it, bundle) }
            if (current.pdfBusy && dialog == null) {
                // The Export dialog went with what it listed: nothing is shared.
                jobs.cancel(ViewModelJobSlot.GROUP_VISITS_PDF)
            }
            state = state.copy(
                groupVisits = current.copy(
                    bundle = bundle,
                    loading = false,
                    loadError = failure?.let { groupVisitProblem(it) ?: readable(it) },
                    dialog = dialog,
                    dialogError = current.dialogError.takeIf { dialog != null },
                    pdfBusy = current.pdfBusy && dialog != null,
                    preview = current.preview.takeIf { dialog == GroupVisitDialog.Generate },
                ),
                error = current.dialogError.takeIf { current.dialog != null && dialog == null && !refused } ?: state.error,
            )
            if (groupVisitsReloadWanted) {
                refreshGroupVisits()
            } else if (refused) {
                reloadScheduleAfterRefusal()
            }
        }
    }

    fun openGroupVisitDialog(dialog: GroupVisitDialog) {
        val groupVisits = state.groupVisits ?: return
        if (groupVisits.saving || groupVisits.pdfBusy || !groupVisitDialogStillOpen(dialog, groupVisits.bundle)) return
        state = state.copy(
            groupVisits = groupVisits.copy(
                dialog = dialog,
                dialogError = null,
                preview = null,
                previewBusy = false,
            ),
        )
    }

    fun closeGroupVisitDialog() {
        val groupVisits = state.groupVisits ?: return
        if (groupVisits.saving || groupVisits.pdfBusy || groupVisits.previewBusy) return
        state = state.copy(
            groupVisits = groupVisits.copy(dialog = null, dialogError = null, preview = null),
        )
    }

    fun saveGroupVisit(dialog: GroupVisitDialog, save: GroupVisitSave) {
        val matches = when (dialog) {
            GroupVisitDialog.Add -> save.id == null
            is GroupVisitDialog.Edit -> save.id == dialog.visitId
            else -> false
        }
        if (!matches) return
        writeGroupVisit(dialog, if (save.id == null) "Group visit added." else "Group visit saved.") {
            api.saveGroupVisit(save)
            null
        }
    }

    fun markGroupVisitDone(visitId: String) {
        val visit = state.groupVisits?.bundle?.visit(visitId) ?: return
        if (!visit.canMarkDone()) return
        writeGroupVisit(null, "Marked done.") {
            api.saveGroupVisit(markGroupVisitDoneSave(visit))
            null
        }
    }

    fun deleteGroupVisit(dialog: GroupVisitDialog.ConfirmDelete) {
        val visit = state.groupVisits?.bundle?.visit(dialog.visitId) ?: return
        writeGroupVisit(dialog, "Group visit deleted.") {
            api.deleteGroupVisit(visit.id, visit.rowVersion)
            null
        }
    }

    fun previewGroupVisits(request: GroupVisitGenerateRequest) {
        val current = state.groupVisits ?: return
        if (current.dialog != GroupVisitDialog.Generate || current.saving || current.previewBusy) return
        val session = api.currentSession() ?: return
        if (!state.canManageGroupVisits()) return
        if (blockInsecureAdminAccess(session.mode)) return
        // The last preview goes while this one runs, so it is never shown for other choices.
        state = state.copy(groupVisits = current.copy(previewBusy = true, preview = null, dialogError = null))
        viewModelScope.launch {
            val result = captureRequest { api.generateGroupVisits(request.copy(save = false)) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val latest = state.groupVisits ?: return@launch
            if (latest.dialog != GroupVisitDialog.Generate) return@launch
            val preview = result.getOrNull()
            if (preview != null) {
                state = state.copy(groupVisits = latest.copy(previewBusy = false, preview = preview, dialogError = null))
            } else {
                val failure = result.exceptionOrNull() ?: return@launch
                state = state.copy(
                    groupVisits = latest.copy(
                        previewBusy = false,
                        dialogError = groupVisitProblem(failure) ?: readable(failure),
                    ),
                )
            }
        }
    }

    fun generateGroupVisits(request: GroupVisitGenerateRequest) {
        writeGroupVisit(GroupVisitDialog.Generate, "Group visits added.") {
            generatedGroupVisitsNotice(api.generateGroupVisits(request.copy(save = true)))
        }
    }

    fun shareGroupVisitsPdf(from: LocalDate, to: LocalDate) {
        val current = state.groupVisits ?: return
        if (current.dialog != GroupVisitDialog.ExportPdf || current.pdfBusy || current.saving) return
        val session = api.currentSession() ?: return
        if (!state.canManageGroupVisits()) return
        if (blockInsecureAdminAccess(session.mode)) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(groupVisits = current.copy(dialogError = PDF_ALREADY_PREPARING_MESSAGE))
            return
        }
        state = state.copy(groupVisits = current.copy(pdfBusy = true, dialogError = null), pdfShare = null)
        jobs.replace(ViewModelJobSlot.GROUP_VISITS_PDF, launchPdfShare(
            download = { api.groupVisitsSchedulePdf(from, to) },
            stillWanted = { pdfShareStillLive(session) && state.groupVisits?.pdfBusy == true },
            onDownloadFailure = { failure ->
                val latest = state.groupVisits ?: return@launchPdfShare
                state = state.copy(
                    groupVisits = latest.copy(
                        pdfBusy = false,
                        dialogError = groupVisitProblem(failure) ?: readable(failure),
                    ),
                )
            },
            onStaged = { pdf, uri ->
                val latest = state.groupVisits ?: return@launchPdfShare null
                if (uri != null) {
                    state.copy(
                        groupVisits = latest.copy(pdfBusy = false, dialog = null, dialogError = null),
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = pdf.fileName,
                            periodLabel = "$from to $to",
                            subject = "Service Overseer group visits",
                            chooserTitle = "Share group visits schedule",
                        ),
                    )
                } else {
                    state.copy(
                        groupVisits = latest.copy(
                            pdfBusy = false,
                            dialogError = "The PDF could not be prepared for sharing on this phone.",
                        ),
                    )
                }
            },
        ))
    }

    /** [write] answers the notice to show, or null for [notice]. */
    private fun writeGroupVisit(dialog: GroupVisitDialog?, notice: String, write: suspend () -> String?) {
        val groupVisits = state.groupVisits ?: return
        if (groupVisits.saving || groupVisits.dialog != dialog) return
        val session = api.currentSession() ?: return
        if (!state.canManageGroupVisits()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(groupVisits = groupVisits.copy(saving = true, dialogError = null), error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { write() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.groupVisits ?: return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                state = state.copy(
                    groupVisits = current.copy(saving = false, dialog = null, dialogError = null, preview = null),
                    notice = result.getOrNull() ?: notice,
                )
                refreshGroupVisits()
                return@launch
            }
            val refusal = groupVisitWriteRefusal(failure)
            val problem = refusal.message ?: readable(failure)
            state = when {
                refusal.accessLost -> state.copy(
                    groupVisits = current.copy(bundle = null, saving = false, loadError = problem, dialog = null, dialogError = null, preview = null),
                )
                dialog == null -> state.copy(groupVisits = current.copy(saving = false), error = problem)
                else -> state.copy(groupVisits = current.copy(saving = false, dialogError = problem))
            }
            when {
                refusal.accessLost -> reloadScheduleAfterRefusal()
                refusal.reload -> refreshGroupVisits()
            }
        }
    }

    // ---- More > Special events (Coordinator) -------------------------------------------

    fun refreshSpecialEvents() {
        val session = api.currentSession() ?: return
        if (!state.canManageSpecialEvents()) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.specialEvents ?: SpecialEventsUiState()
        if (shown.loading) {
            specialEventsReloadWanted = true
            return
        }
        specialEventsReloadWanted = false
        state = state.copy(specialEvents = shown.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.specialEvents() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.specialEvents ?: return@launch
            val failure = result.exceptionOrNull()
            val refused = failure?.refusesTheScreen() == true
            val bundle: SpecialEventsBundle? = result.getOrNull() ?: current.bundle.takeUnless { refused }
            val dialog = current.dialog?.takeIf { specialEventDialogStillOpen(it, bundle) }
            state = state.copy(
                specialEvents = current.copy(
                    bundle = bundle,
                    loading = false,
                    loadError = failure?.let { specialEventProblem(it) ?: readable(it) },
                    dialog = dialog,
                    dialogError = current.dialogError.takeIf { dialog != null },
                ),
                error = current.dialogError.takeIf { current.dialog != null && dialog == null && !refused } ?: state.error,
            )
            if (specialEventsReloadWanted) {
                refreshSpecialEvents()
            } else if (refused) {
                reloadScheduleAfterRefusal()
            }
        }
    }

    fun openSpecialEventDialog(dialog: SpecialEventDialog) {
        val special = state.specialEvents ?: return
        if (special.saving || !specialEventDialogStillOpen(dialog, special.bundle)) return
        state = state.copy(specialEvents = special.copy(dialog = dialog, dialogError = null))
    }

    fun closeSpecialEventDialog() {
        val special = state.specialEvents ?: return
        if (special.saving) return
        state = state.copy(specialEvents = special.copy(dialog = null, dialogError = null))
    }

    fun saveSpecialEvent(dialog: SpecialEventDialog, save: SpecialEventSave) {
        val valid = when (dialog) {
            SpecialEventDialog.Add -> save.id == null
            is SpecialEventDialog.Edit -> save.id == dialog.eventId
            is SpecialEventDialog.ConfirmDelete -> false
        }
        if (!valid) return
        val noticeText = if (save.id == null) "Special event added." else "Special event updated."
        writeSpecialEvent(dialog, noticeText) {
            val id = save.id
            (if (id == null) api.createSpecialEvent(save) else api.updateSpecialEvent(id, save)).talkNotice
        }
    }

    fun deleteSpecialEvent(dialog: SpecialEventDialog.ConfirmDelete) {
        writeSpecialEvent(dialog, "Special event deleted.") {
            api.deleteSpecialEvent(dialog.eventId)
            null
        }
    }

    /** [write] answers what WordPress adds to [notice], if anything: a public talk that has to be moved. */
    private fun writeSpecialEvent(dialog: SpecialEventDialog, notice: String, write: suspend () -> String?) {
        val special = state.specialEvents ?: return
        if (special.saving || special.dialog != dialog) return
        val session = api.currentSession() ?: return
        if (!state.canManageSpecialEvents()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(
            specialEvents = special.copy(saving = true, dialogError = null),
            error = null,
            notice = null,
            noticeWarning = false,
        )
        viewModelScope.launch {
            val result = captureChange(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) { write() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.specialEvents ?: return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                val talkNotice = result.getOrNull()?.trim()?.takeIf { it.isNotEmpty() }
                state = state.copy(
                    specialEvents = current.copy(saving = false, dialog = null, dialogError = null),
                    notice = listOfNotNull(notice, talkNotice).joinToString(" "),
                    noticeWarning = talkNotice != null,
                    loading = true,
                    adminDataFresh = false,
                )
                refreshSpecialEvents()
                // As other schedule edits: only the schedule and Overview carry the events'
                // banners, and the notice stays up after the reload.
                loadConnectedData(keepNotice = true, keepError = true, scheduleOnly = true)
                return@launch
            }
            val refusal = specialEventWriteRefusal(failure)
            val problem = refusal.message ?: readable(failure)
            state = state.copy(
                specialEvents = if (refusal.accessLost) {
                    current.copy(bundle = null, saving = false, loadError = problem, dialog = null, dialogError = null)
                } else {
                    current.copy(saving = false, dialogError = problem)
                },
            )
            when {
                refusal.accessLost -> reloadScheduleAfterRefusal()
                refusal.reload -> refreshSpecialEvents()
            }
        }
    }

    // ---- People > Families (an account that manages them) --------------------------------

    fun refreshFamilies() {
        val session = api.currentSession() ?: return
        if (!state.canManageFamilies()) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.families ?: FamiliesUiState()
        if (shown.loading) {
            familiesReloadWanted = true
            return
        }
        familiesReloadWanted = false
        state = state.copy(families = shown.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.families() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.families ?: return@launch
            val failure = result.exceptionOrNull()
            val refused = failure?.refusesTheScreen() == true
            val list = result.getOrNull() ?: current.list.takeUnless { refused }
            val read = current.copy(list = list, loading = false, loadError = failure?.let { familyProblem(it) ?: readable(it) })
            val dialogStays = current.dialog?.let { familyDialogStillOpen(it, list) } != false
            state = state.copy(
                families = if (dialogStays) read else read.withoutDialog(),
                error = current.dialogError.takeIf { !dialogStays && !refused } ?: state.error,
            )
            if (familiesReloadWanted) {
                refreshFamilies()
            } else if (refused) {
                rereadEmergencyFamilies(session)
            }
        }
    }

    fun openFamilyDialog(dialog: FamilyDialog) {
        val families = state.families ?: return
        if (families.saving || !familyDialogStillOpen(dialog, families.list)) return
        state = state.copy(families = families.withoutDialog().copy(dialog = dialog))
        if (dialog !is FamilyDialog.ConfirmDelete) loadFamilyPublishers()
        if (dialog is FamilyDialog.Edit) loadEditedFamily()
    }

    fun closeFamilyDialog() {
        val families = state.families ?: return
        if (families.saving) return
        state = state.copy(families = families.withoutDialog())
    }

    /** The family as WordPress has it now, with its notes; never its emergency record. */
    fun loadEditedFamily() {
        val session = api.currentSession() ?: return
        val families = state.families ?: return
        val dialog = families.dialog as? FamilyDialog.Edit ?: return
        if (families.editing != null || families.editingLoading) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(families = families.copy(editingLoading = true, dialogError = null))
        viewModelScope.launch {
            val result = captureRequest { api.family(dialog.familyId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // Closed, or another family opened, while this one was read.
            val current = state.families?.takeIf { it.dialog == dialog && it.editing == null } ?: return@launch
            val failure = result.exceptionOrNull()
            state = state.copy(
                families = current.copy(
                    editing = result.getOrNull(),
                    editingLoading = false,
                    dialogError = failure?.let { familyProblem(it) ?: readable(it) },
                ),
            )
            if (failure?.showsOutdatedList() == true || failure?.refusesTheScreen() == true) refreshFamilies()
        }
    }

    /** Who can be a member, read again each time: somebody may have joined or moved to another group since. */
    fun loadFamilyPublishers() {
        val session = api.currentSession() ?: return
        val families = state.families ?: return
        val dialog = families.dialog ?: return
        if (families.publishersLoading) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(families = families.copy(publishersLoading = true, publishersError = null))
        viewModelScope.launch {
            val result = captureRequest { api.emergencyParticipants() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.families?.takeIf { it.dialog == dialog } ?: return@launch
            state = state.copy(
                families = current.copy(
                    publishers = result.getOrNull() ?: current.publishers,
                    publishersLoading = false,
                    publishersError = result.exceptionOrNull()?.let(::readable),
                ),
            )
        }
    }

    fun saveFamily(existingId: String?, request: EmergencyFamilyWriteRequest) {
        val dialog = if (existingId == null) FamilyDialog.Add else FamilyDialog.Edit(existingId)
        val notice = if (existingId == null) "Family added." else "Family updated."
        writeFamily(dialog, notice, letsMembersReport = request.members.any { it.canReportForFamily }) {
            if (existingId == null) api.createFamily(request) else api.updateFamily(existingId, request)
        }
    }

    fun deleteFamily(dialog: FamilyDialog.ConfirmDelete) {
        writeFamily(dialog, "Family deleted.") { api.deleteFamily(dialog.familyId) }
    }

    private fun writeFamily(dialog: FamilyDialog, notice: String, letsMembersReport: Boolean = false, write: suspend () -> Unit) {
        val families = state.families ?: return
        if (families.saving || families.dialog != dialog) return
        val session = api.currentSession() ?: return
        if (!state.canManageFamilies()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(families = families.copy(saving = true, dialogError = null), error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { write() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.families ?: return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                val deletedId = (dialog as? FamilyDialog.ConfirmDelete)?.familyId
                state = state.copy(
                    families = current.copy(
                        // Gone at once; the other changes show when the list has been read again.
                        list = current.list?.let { list -> list.copy(families = list.families.filterNot { it.id == deletedId }) },
                        saving = false,
                    ).withoutDialog(),
                    notice = notice,
                )
                refreshFamilies()
                rereadEmergencyFamilies(session)
                return@launch
            }
            val refusal = familyWriteRefusal(failure, letsMembersReport)
            val problem = refusal.message ?: readable(failure)
            // A refresh may have closed the dialog meanwhile: then the app's error message says it.
            val dialogStays = current.dialog == dialog
            state = state.copy(
                families = if (refusal.accessLost) {
                    current.copy(list = null, saving = false, loadError = problem).withoutDialog()
                } else {
                    current.copy(saving = false, dialogError = problem.takeIf { dialogStays })
                },
                error = problem.takeIf { !refusal.accessLost && !dialogStays } ?: state.error,
            )
            when {
                refusal.accessLost -> rereadEmergencyFamilies(session)
                refusal.reload -> refreshFamilies()
            }
        }
    }

    /**
     * A family was changed on its own page, or WordPress refused that page: Emergency info lists the
     * families too, and its answer says whether this account still manages them. Only this is read
     * again, not the whole app: whoever sets the families up makes many changes in a row.
     */
    private fun rereadEmergencyFamilies(session: MobileSession) {
        viewModelScope.launch {
            val result = captureRequest { api.emergencyFamilies() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            result.getOrNull()?.let { state = state.withEmergencyFamilies(it) }
        }
    }

    // ---- More > Public witnessing (a publisher approved for it) -------------------------

    /**
     * Raised as each booking or cancellation is sent and again as it is done, and when the page shows
     * that the shifts changed elsewhere: a list or assignments read before that are not shown after it.
     */
    private var witnessingChanges = 0

    /** What the page and the assignments still said differently after the last read for it. */
    private var witnessingDifferenceLeft: WitnessingDifference? = null

    fun refreshPublicWitnessing() {
        val session = api.currentSession() ?: return
        if (state.profile?.publicWitnessing != true) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.publicWitnessing ?: PublicWitnessingUiState()
        // A change on its way reads the list again when it is answered.
        if (shown.loading || shown.busy != null) return
        val changesBefore = witnessingChanges
        state = state.copy(publicWitnessing = shown.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.publicWitnessing() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.publicWitnessing ?: return@launch
            if (witnessingChanges != changesBefore) {
                state = state.copy(publicWitnessing = current.copy(loading = false))
                refreshPublicWitnessing()
                return@launch
            }
            val failure = result.exceptionOrNull()
            if (failure?.refusesTheScreen() == true) {
                endPublicWitnessing(readable(failure))
                return@launch
            }
            val bundle = result.getOrNull() ?: current.bundle
            state = state.copy(
                publicWitnessing = current.copy(
                    bundle = bundle,
                    loading = false,
                    loadError = failure?.let(::readable),
                    // The question goes with a shift that is no longer there.
                    question = current.question?.takeIf { bundle?.shift(it.key) != null },
                ),
            )
            result.getOrNull()?.let { followShiftsOnPage(session, it) }
        }
    }

    /**
     * An overseer booked, moved or cancelled this publisher's shift, or their away dates changed: the
     * page has just read it, so the Overview and More say it too, and the assignments are read again
     * for the saved copy and the reminders.
     */
    private suspend fun followShiftsOnPage(session: MobileSession, page: PublicWitnessingBundle) {
        fun difference() =
            witnessingDifference(page, state.ownAssignments, state.ownAssignments.siteTime(Instant.now(), ZoneId.systemDefault()))
        val found = difference()
        if (found.asksForRead(witnessingDifferenceLeft)) {
            witnessingChanges += 1
            state = state.copy(ownAssignments = state.ownAssignments?.withShiftsOnPage(page))
            rereadOwnAssignments(session)
            witnessingDifferenceLeft = difference()
        } else {
            witnessingDifferenceLeft = found
        }
    }

    /** Book this shift; during the publisher's away dates the page asks first. */
    fun bookWitnessingShift(key: WitnessingShiftKey) {
        val witnessing = state.publicWitnessing ?: return
        val shift = witnessing.bundle?.shift(key) ?: return
        if (witnessing.busy != null || !shift.canBook) return
        if (shift.away) {
            state = state.copy(publicWitnessing = witnessing.copy(question = WitnessingQuestion.BookWhileAway(key)))
        } else {
            changeWitnessingShift(key, "You are booked: ") { api.bookWitnessingShift(key, awayConfirmed = false) }
        }
    }

    fun askToCancelWitnessingShift(key: WitnessingShiftKey) {
        val witnessing = state.publicWitnessing ?: return
        if (witnessing.busy != null || witnessing.bundle?.shift(key)?.canCancel != true) return
        state = state.copy(publicWitnessing = witnessing.copy(question = WitnessingQuestion.Cancel(key)))
    }

    fun closeWitnessingQuestion() {
        state = state.copy(publicWitnessing = state.publicWitnessing?.copy(question = null))
    }

    /** Yes to the question the page asked. */
    fun confirmWitnessingQuestion(question: WitnessingQuestion) {
        if (state.publicWitnessing?.question != question) return
        when (question) {
            is WitnessingQuestion.BookWhileAway ->
                changeWitnessingShift(question.key, "You are booked: ") { api.bookWitnessingShift(question.key, awayConfirmed = true) }
            is WitnessingQuestion.Cancel ->
                changeWitnessingShift(question.key, "Your booking is cancelled: ") { api.cancelWitnessingShift(question.key) }
        }
    }

    private fun changeWitnessingShift(
        key: WitnessingShiftKey,
        /** What the notice says before the shift, once WordPress has done it. */
        done: String,
        send: suspend () -> PublicWitnessingShift?,
    ) {
        val session = api.currentSession() ?: return
        val witnessing = state.publicWitnessing ?: return
        val shift = witnessing.bundle?.shift(key) ?: return
        if (witnessing.busy != null || state.profile?.publicWitnessing != true) return
        if (blockInsecureAdminAccess(session.mode)) return
        witnessingChanges += 1
        state = state.copy(publicWitnessing = witnessing.copy(busy = key, question = null), error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { send() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.publicWitnessing?.copy(busy = null) ?: return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                // A load sent while this was on its way may have read the shifts from before it.
                witnessingChanges += 1
                state = state.copy(
                    publicWitnessing = current.copy(bundle = current.bundle?.withShift(key, result.getOrNull())),
                    ownAssignments = state.ownAssignments.withWitnessingAnswer(key, result.getOrNull()),
                    notice = "$done${witnessingShiftText(shift, friendlyDate(shift.date))}.",
                )
                // The other shifts at that time change with it.
                refreshPublicWitnessing()
                rereadOwnAssignments(session)
                return@launch
            }
            when (witnessingRefusal(failure)) {
                WitnessingRefusal.ASK_ABOUT_AWAY ->
                    state = state.copy(publicWitnessing = current.copy(question = WitnessingQuestion.BookWhileAway(key)))
                WitnessingRefusal.END -> endPublicWitnessing(readable(failure))
                WitnessingRefusal.RELOAD -> {
                    state = state.copy(publicWitnessing = current, error = witnessingProblem(failure) ?: readable(failure))
                    refreshPublicWitnessing()
                }
                WitnessingRefusal.SAY -> state = state.copy(publicWitnessing = current, error = readable(failure))
            }
        }
    }

    /**
     * This phone's own assignments alone, after the publisher's shifts changed: the Overview, its
     * saved copy and the reminders follow. When it fails, the next load brings them.
     */
    private suspend fun rereadOwnAssignments(session: MobileSession) {
        val (from, to) = mobileScheduleDateRange(LocalDate.now())
        val read = readAfterLastChange({ witnessingChanges }) {
            captureRequest { fetchOwnAssignments(session.deviceId, from, to) }.getOrNull()
        } ?: return
        if (answerArrivedTooLate(session)) return
        state = state.copy(ownAssignments = state.schedule?.let { read.withScheduleContext(it) } ?: read)
        withContext(Dispatchers.IO) {
            notificationCoordinator.refreshNow(loadedOwnAssignments(read, from, to), loadedFor = session.deviceId)
        }
    }

    private fun endPublicWitnessing(message: String) {
        val next = state.withoutPublicWitnessing(message)
        val scopes = next.effectiveScopes()
        state = next.copy(tab = next.tab.takeIf { it in next.tabsFor(scopes) } ?: defaultTab(scopes, next.isAdministratorPhone()))
    }

    /**
     * WordPress refused this account a screen it offered: the schedule says again whether it
     * stays, and [withFieldService] the group reports too, which say it for a phone without a
     * schedule (meetings for field service).
     */
    private fun reloadScheduleAfterRefusal(withFieldService: Boolean = false) {
        if (state.loading) return
        state = state.copy(loading = true, adminDataFresh = false)
        viewModelScope.launch { loadConnectedData(keepError = true, scheduleOnly = true, withFieldService = withFieldService) }
    }

    /** Open one week of the hall cleaning plan to change it. */
    fun openHallWeek(weekStart: String) {
        val plan = state.hallDuties ?: return
        if (!plan.canEdit || plan.weeks.none { it.weekStart == weekStart }) return
        state = state.copy(editingHallWeek = weekStart, hallDutyError = null)
    }

    fun closeHallWeek() {
        if (state.hallDutySaving) return
        state = state.copy(editingHallWeek = null, hallDutyError = null)
    }

    /** Save one week's hall cleaning and gardening; WordPress answers the whole plan. */
    fun saveHallWeek(change: HallDutyWeekChange) {
        if (state.hallDutySaving || state.editingHallWeek != change.weekStart) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(hallDutySaving = true, hallDutyError = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.HALL_CLEANING) { api.saveHallDuties(listOf(change)) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val saved = result.getOrNull()
            state = if (saved == null) {
                state.copy(
                    hallDutySaving = false,
                    hallDutyError = result.exceptionOrNull()?.let(::readable),
                )
            } else {
                state.copy(
                    hallDutySaving = false,
                    hallDuties = saved,
                    editingHallWeek = null,
                    notice = HALL_WEEK_SAVED_NOTICE,
                    tab = state.tab.takeIf { it != AppTab.HALL_DUTIES || saved.canEdit } ?: AppTab.SETTINGS,
                ).withNumbersRead(AdminNumber.HALL_CLEANING)
            }
        }
    }

    /** Open the rotation helper, on a phone that plans hall cleaning. */
    fun openHallDutyFill() {
        if (state.hallDuties?.canEdit != true) return
        state = state.copy(hallDutyFill = HallDutyFillUiState())
    }

    fun closeHallDutyFill() {
        if (state.hallDutyFill?.saving == true) return
        state = state.copy(hallDutyFill = null)
    }

    /** Fill the unplanned duties of a run of weeks with a repeating pattern; WordPress answers the plan. */
    fun fillHallDuties(fill: HallDutyFill) {
        val dialog = state.hallDutyFill ?: return
        if (dialog.saving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val checked = runCatching { JsonCodec.checkedHallDutyFill(fill) }.getOrElse { failure ->
            state = state.copy(hallDutyFill = dialog.copy(error = readable(failure)))
            return
        }
        state = state.copy(hallDutyFill = HallDutyFillUiState(saving = true))
        viewModelScope.launch {
            val result = captureChange(AdminNumber.HALL_CLEANING) { api.fillHallDuties(checked) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId || state.hallDutyFill == null) return@launch
            val filled = result.getOrNull()
            state = if (filled == null) {
                val failure = result.exceptionOrNull()
                state.copy(
                    hallDutyFill = HallDutyFillUiState(
                        error = failure?.let { if (it.isMissingRoute()) HALL_DUTY_FILL_UPDATE_MESSAGE else readable(it) },
                    ),
                )
            } else {
                // The answer starts at the run's first week; the tab shows the plan from this week,
                // so load that again rather than show the run's weeks alone.
                state.copy(
                    hallDutyFill = null,
                    hallDuties = if (filled.from == state.hallDuties?.from) filled.copy(filled = null) else state.hallDuties,
                    notice = hallDutyFillNotice(filled.filled ?: 0),
                    tab = state.tab.takeIf { it != AppTab.HALL_DUTIES || filled.canEdit } ?: AppTab.SETTINGS,
                )
            }
            if (filled == null) return@launch
            if (filled.from == state.hallDuties?.from) {
                state = state.withNumbersRead(AdminNumber.HALL_CLEANING)
            } else {
                refreshHallDutiesQuietly(session.deviceId)
            }
        }
    }

    /** Load the hall plan from this week again, keeping what is shown if that fails. */
    private fun refreshHallDutiesQuietly(deviceId: String) {
        val sent = state.adminOverview.changes
        viewModelScope.launch {
            val result = captureRequest { api.hallDuties() }
            if (state.session?.deviceId != deviceId) return@launch
            result.getOrNull()?.let { plan ->
                state = state.copy(hallDuties = plan).withNumbersRead(AdminNumber.HALL_CLEANING, sent = sent)
            }
        }
    }

    /** Share the hall rota (congregation names only) from this week as a PDF. */
    fun shareHallRota() {
        val plan = state.hallDuties ?: return
        if (!plan.canEdit || state.hallRotaPdfBusy) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(error = PDF_ALREADY_PREPARING_MESSAGE)
            return
        }
        val from = plan.thisWeek
        state = state.copy(hallRotaPdfBusy = true, error = null, notice = null, pdfShare = null)
        jobs.replace(ViewModelJobSlot.HALL_ROTA_PDF, launchPdfShare(
            download = { api.hallRotaPdf(from, HALL_ROTA_PDF_WEEKS) },
            stillWanted = { pdfShareStillLive(session) && state.hallRotaPdfBusy },
            onDownloadFailure = { failure ->
                state = state.copy(
                    hallRotaPdfBusy = false,
                    error = if (failure.isMissingRoute()) HALL_ROTA_PDF_UPDATE_MESSAGE else readable(failure),
                )
            },
            onStaged = { rota, uri ->
                if (uri != null) {
                    state.copy(
                        hallRotaPdfBusy = false,
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = rota.fileName,
                            periodLabel = "from ${hallRotaStartLabel(from)}",
                            subject = "Hall cleaning rota",
                            chooserTitle = "Share hall rota",
                        ),
                    )
                } else {
                    state.copy(hallRotaPdfBusy = false, error = "The rota could not be prepared for sharing on this phone.")
                }
            },
        ))
    }

    /** Open the detail editor for a talk, on a phone that manages public talks. */
    fun openPublicTalkEditor(talkId: String) {
        if (state.schedule?.canManagePublicTalks != true) return
        if (state.schedule?.publicTalks?.any { it.id == talkId } != true) return
        state = state.withPublicTalkEditor(talkId)
        showPublicTalkProgramme()
    }

    fun closePublicTalkEditor() {
        if (state.publicTalkSaving) return
        state = state.withPublicTalkEditor(null)
    }

    /**
     * Save a talk's number, title, song, visiting speaker, media and
     * hospitality. The schedule is reloaded afterwards: a new speaker releases
     * any hospitality offer, which the saved talk does not carry.
     */
    fun savePublicTalkDetails(request: PublicTalkDetailsRequest) {
        if (state.publicTalkSaving || state.editingPublicTalkId != request.talkId) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(publicTalkSaving = true, publicTalkEditError = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) { api.updatePublicTalkDetails(request) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val saved = result.getOrNull()
            if (saved == null) {
                state = state.copy(
                    publicTalkSaving = false,
                    publicTalkEditError = result.exceptionOrNull()?.let(::readable),
                )
                reloadAfterRefusedTalkSave(result.exceptionOrNull())
                return@launch
            }
            state = state.withPublicTalkEditor(null).copy(
                publicTalkSaving = false,
                schedule = state.schedule?.withPublicTalk(saved.id) { saved.copy(hospitality = it.hospitality) },
                notice = "Public talk updated.",
                error = null,
                loading = true,
                adminDataFresh = false,
            )
            loadConnectedData(keepNotice = true, scheduleOnly = true)
        }
    }

    /**
     * Delete the talk open in the editor, as WordPress's Delete does. WordPress
     * keeps a talk that changed after this phone showed it, and says so; the
     * schedule then reloads so the editor shows the talk as it is now. A talk
     * already gone counts as deleted, so a retry never fails the same way.
     */
    fun deletePublicTalk(request: PublicTalkDeleteRequest) {
        if (state.publicTalkSaving || state.editingPublicTalkId != request.talkId) return
        if (state.schedule?.canManagePublicTalks != true) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(publicTalkSaving = true, publicTalkEditError = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) { api.deletePublicTalk(request) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val failure = result.exceptionOrNull()
            when (val outcome = publicTalkDeleteOutcome(failure)) {
                PublicTalkDeleteOutcome.DELETED, PublicTalkDeleteOutcome.ALREADY_GONE -> {
                    state = state.withPublicTalkEditor(null).copy(
                        publicTalkSaving = false,
                        schedule = state.schedule?.withoutPublicTalk(request.talkId),
                        notice = if (outcome == PublicTalkDeleteOutcome.DELETED) {
                            PUBLIC_TALK_DELETED_NOTICE
                        } else {
                            PUBLIC_TALK_ALREADY_DELETED_NOTICE
                        },
                        error = null,
                        loading = true,
                        adminDataFresh = false,
                    )
                    loadConnectedData(keepNotice = true, scheduleOnly = true)
                }
                // The editor stays open on the talk as it is now; its question closes.
                PublicTalkDeleteOutcome.CHANGED -> {
                    state = state.copy(
                        publicTalkSaving = false,
                        publicTalkEditError = PUBLIC_TALK_DELETE_CHANGED_MESSAGE,
                        loading = true,
                        adminDataFresh = false,
                    )
                    loadConnectedData(scheduleOnly = true)
                }
                PublicTalkDeleteOutcome.NEEDS_PLUGIN_UPDATE -> state = state.copy(
                    publicTalkSaving = false,
                    publicTalkEditError = PUBLIC_TALK_DELETE_UPDATE_MESSAGE,
                )
                PublicTalkDeleteOutcome.NOT_DELETED -> state = state.copy(
                    publicTalkSaving = false,
                    publicTalkEditError = failure?.let(::readable),
                )
            }
        }
    }

    fun openPublicTalkProgramme() {
        if (state.schedule?.canManagePublicTalkProgramme != true) return
        // Not "loading" yet: the reload below refuses to start while one runs.
        state = state.copy(publicTalkProgramme = PublicTalkProgrammeUiState(loading = false))
        reloadPublicTalkProgramme()
    }

    /**
     * The Away talks or Programme section was opened, or pulled to refresh, or a talk's dialog
     * was opened: load the talk programme, or load it again when it is already there, so it is
     * never a stale copy. The dialogs say when an outline was last given, a talk just added included.
     */
    fun showPublicTalkProgramme() {
        if (state.schedule?.canManagePublicTalkProgramme != true) return
        if (state.publicTalkProgramme == null) openPublicTalkProgramme() else reloadPublicTalkProgramme()
    }

    fun reloadPublicTalkProgramme() {
        val shown = state.publicTalkProgramme ?: return
        if (shown.loading || shown.saving) return
        val session = api.currentSession() ?: return
        state = state.copy(publicTalkProgramme = shown.copy(loading = true, error = null))
        viewModelScope.launch {
            val loaded = captureRequest { api.publicTalkProgramme() }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.publicTalkProgramme ?: return@launch
            state = state.copy(
                publicTalkProgramme = current.copy(
                    // Not `saving`: a save can have started since, and only its own answer ends it.
                    loading = false,
                    programme = loaded.getOrNull() ?: current.programme,
                    error = loaded.exceptionOrNull()?.let(::readable),
                ),
            )
        }
    }

    fun saveProgrammeOutline(id: String?, number: Int, title: String, active: Boolean) {
        mutateProgramme(notice = if (id == null) "Outline added." else "Outline saved.") {
            api.saveTalkOutline(id, number, title, active)
        }
    }

    fun saveProgrammeSpeaker(speaker: ProgrammeSpeaker, outlineIds: List<String>) {
        mutateProgramme(notice = "Speaker outlines saved.") { api.savePublicTalkSpeaker(speaker.id, outlineIds) }
    }

    fun saveProgrammeVisiting(
        id: String?,
        name: String,
        congregation: String,
        contact: String,
        active: Boolean,
        outlineIds: List<String>,
    ) {
        mutateProgramme(notice = if (id == null) "Visiting speaker added." else "Visiting speaker saved.") {
            api.saveVisitingSpeaker(id, name, congregation, contact, active, outlineIds)
        }
    }

    fun saveProgrammeAway(
        talk: AwayTalk?,
        date: String,
        participantId: String,
        outlineId: String?,
        customTitle: String,
        destination: String,
        notes: String,
    ) {
        mutateProgramme(
            refreshSchedule = true,
            notice = if (talk == null) "Away talk added." else "Away talk saved.",
        ) {
            api.saveAwayTalk(talk?.id, date, participantId, outlineId, customTitle, destination, notes, talk?.rowVersion)
        }
    }

    fun deleteProgrammeAway(talk: AwayTalk) {
        mutateProgramme(refreshSchedule = true, notice = "Away talk deleted.") { api.deleteAwayTalk(talk.id) }
    }

    fun clearProgrammeMutationError() {
        val current = state.publicTalkProgramme ?: return
        if (current.mutationError != null) {
            state = state.copy(publicTalkProgramme = current.copy(mutationError = null))
        }
    }

    /**
     * A failed preview or import keeps the loaded programme and shows WordPress's own
     * message in mutationError: [PublicTalkProgrammeUiState.error] is only for a load
     * that failed, which the screen offers to reload.
     */
    fun previewProgrammeAutoFill(from: String, weeks: Int, repeatWeeks: Int, replaceUnlocked: Boolean) {
        val current = state.publicTalkProgramme ?: return
        if (current.saving) return
        val session = api.currentSession() ?: return
        state = state.copy(publicTalkProgramme = current.copy(saving = true, mutationError = null))
        viewModelScope.launch {
            val result = captureRequest { api.previewPublicTalkAutoFill(from, weeks, repeatWeeks, replaceUnlocked) }
            if (answerArrivedTooLate(session)) return@launch
            val latest = state.publicTalkProgramme ?: return@launch
            state = state.copy(
                publicTalkProgramme = latest.copy(
                    saving = false,
                    preview = result.getOrNull() ?: latest.preview,
                    mutationError = result.exceptionOrNull()?.let(::readable),
                ),
            )
        }
    }

    fun applyProgrammeAutoFill(from: String, weeks: Int, repeatWeeks: Int, replaceUnlocked: Boolean) {
        val preview = state.publicTalkProgramme?.preview ?: return
        // An older plugin published them at once.
        val draftText = if (state.schedule?.drafts != null) " $AUTO_FILL_DRAFT_TEXT" else ""
        mutateProgramme(refreshSchedule = true, notice = "Auto-fill applied.$draftText") {
            api.applyPublicTalkAutoFill(from, weeks, repeatWeeks, replaceUnlocked, preview.proposals)
        }
    }

    fun importProgrammeCsv(csv: String, mode: String, conflictPolicy: String) {
        val current = state.publicTalkProgramme ?: return
        if (current.saving) return
        val session = api.currentSession() ?: return
        state = state.copy(publicTalkProgramme = current.copy(saving = true, mutationError = null))
        viewModelScope.launch {
            val changes = if (mode == "commit") arrayOf(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) else emptyArray()
            val result = captureChange(*changes) { api.importPublicTalks(csv, mode, conflictPolicy) }
            if (answerArrivedTooLate(session)) return@launch
            val latest = state.publicTalkProgramme ?: return@launch
            val imported = result.getOrNull()
            state = state.copy(
                publicTalkProgramme = latest.copy(
                    saving = false,
                    importResult = imported ?: latest.importResult,
                    mutationError = result.exceptionOrNull()?.let(::readable),
                ),
                notice = if (imported != null && mode == "commit") "Import completed." else state.notice,
            )
            if (imported != null && mode == "commit") {
                reloadPublicTalkProgramme()
                reloadScheduleAfterProgrammeWrite()
            }
        }
    }

    fun toggleOutlineSuggestions(enabled: Boolean) {
        mutateProgramme(
            notice = if (enabled) "Outline suggestions turned on." else "Outline suggestions turned off.",
        ) { api.setOutlineSuggestionsEnabled(enabled) }
    }

    fun reviewOutlineSuggestion(id: String, decision: String) {
        mutateProgramme(
            // The words WordPress's console uses (admin-app.js); WordPress accepts only accept or reject.
            notice = if (decision == "accept") "Suggestion accepted." else "Suggestion rejected.",
        ) { api.reviewOutlineSuggestion(id, decision) }
    }

    fun openOwnOutlineSuggestion() {
        if (!state.canChooseOwnTalkOutlines()) return
        val session = api.currentSession() ?: return
        state = state.copy(ownOutlineSuggestion = OwnOutlineSuggestionUiState())
        viewModelScope.launch {
            val loaded = captureRequest { api.ownPublicTalkOutlines() }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.ownOutlineSuggestion ?: return@launch
            state = state.copy(
                ownOutlineSuggestion = current.copy(
                    loading = false,
                    outlines = loaded.getOrNull(),
                    error = loaded.exceptionOrNull()?.let(::readable),
                ),
            )
        }
    }

    fun closeOwnOutlineSuggestion() {
        if (state.ownOutlineSuggestion?.saving == true) return
        state = state.copy(ownOutlineSuggestion = null)
    }

    fun submitOwnOutlineSuggestion(outlineIds: List<String>) {
        val current = state.ownOutlineSuggestion ?: return
        if (current.saving) return
        val session = api.currentSession() ?: return
        state = state.copy(ownOutlineSuggestion = current.copy(saving = true, error = null))
        viewModelScope.launch {
            val result = captureRequest { api.submitOwnPublicTalkOutlines(outlineIds) }
            if (answerArrivedTooLate(session)) return@launch
            val latest = state.ownOutlineSuggestion ?: return@launch
            val saved = result.getOrNull()
            state = state.copy(
                ownOutlineSuggestion = latest.copy(
                    saving = false,
                    outlines = saved ?: latest.outlines,
                    error = result.exceptionOrNull()?.let(::readable),
                ),
                notice = if (saved == null) state.notice else "Outline suggestion sent.",
            )
        }
    }

    /**
     * Auto-fill and a committed CSV import write public talks, so the Public
     * talks list and the Overview reload the schedule as other talk saves do.
     */
    private suspend fun reloadScheduleAfterProgrammeWrite() {
        if (state.loading) return
        state = state.copy(loading = true, adminDataFresh = false)
        loadConnectedData(keepNotice = true, scheduleOnly = true)
    }

    private fun mutateProgramme(
        refreshSchedule: Boolean = false,
        notice: String? = null,
        block: suspend () -> Any?,
    ) {
        val current = state.publicTalkProgramme ?: return
        if (current.saving) return
        val session = api.currentSession() ?: return
        state = state.copy(publicTalkProgramme = current.copy(saving = true, error = null, mutationError = null))
        viewModelScope.launch {
            val result = if (refreshSchedule) {
                captureChange(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) { block() }
            } else {
                captureRequest { block() }
            }
            if (answerArrivedTooLate(session)) return@launch
            val afterMutation = state.publicTalkProgramme ?: return@launch
            if (result.isFailure) {
                val message = result.exceptionOrNull()?.let(::readable)
                state = state.copy(
                    publicTalkProgramme = afterMutation.copy(
                        saving = false,
                        mutationError = message,
                    ),
                )
                return@launch
            }
            val loaded = captureRequest { api.publicTalkProgramme() }
            if (answerArrivedTooLate(session)) return@launch
            val latest = state.publicTalkProgramme ?: return@launch
            state = state.copy(
                publicTalkProgramme = latest.copy(
                    saving = false,
                    loading = false,
                    programme = loaded.getOrNull() ?: latest.programme,
                    preview = null,
                    error = loaded.exceptionOrNull()?.let(::readable),
                    mutationError = null,
                    mutationSuccessCount = latest.mutationSuccessCount + 1,
                ),
                notice = notice ?: state.notice,
            )
            if (refreshSchedule) reloadScheduleAfterProgrammeWrite()
        }
    }

    /** Open Add public talk, on a phone that manages public talks; [start] is what it is filled in with. */
    fun openPublicTalkCreator(start: PublicTalkStart? = null) {
        if (state.schedule?.canManagePublicTalks != true) return
        state = state.copy(
            addingPublicTalk = true,
            newPublicTalkStart = start,
            visitPeopleStart = null,
            publicTalkEditError = null,
            publicTalkPeople = null,
        )
        showPublicTalkProgramme()
    }

    /** Open the focused chairman and Watchtower reader dialog for the circuit overseer's visit weekend. */
    fun openVisitTalkCreator(weekend: WeekendMeeting) {
        if (state.schedule?.canManagePublicTalks != true) return
        val visitStart = visitPeopleStart(weekend) ?: return
        state = state.copy(
            addingPublicTalk = true,
            newPublicTalkStart = null,
            visitPeopleStart = visitStart,
            publicTalkEditError = null,
            publicTalkPeople = null,
        )
    }

    fun closePublicTalkCreator() {
        if (state.publicTalkSaving) return
        state = state.copy(
            addingPublicTalk = false,
            newPublicTalkStart = null,
            visitPeopleStart = null,
            publicTalkEditError = null,
            publicTalkPeople = null,
        )
    }

    /** Opens the talk schedule export, on a phone that manages public talks with a plugin that has it. */
    fun openPublicTalkExport() {
        if (state.schedule?.canExportPublicTalks != true) return
        state = state.copy(publicTalkExport = PublicTalkExportUiState())
    }

    /** Closes the export; while it is being prepared, this stops it and nothing is shared. */
    fun closePublicTalkExport() {
        jobs.cancel(ViewModelJobSlot.PUBLIC_TALK_EXPORT)
        if (state.publicTalkExport != null) state = state.copy(publicTalkExport = null)
    }

    /**
     * Downloads the talk schedule for [months] months from [month] of [year], the PDF
     * WordPress's own Public Talks export makes, stages it in the app cache, and asks the
     * screen to open the share sheet. Same scope as editing talks.
     */
    fun sharePublicTalkSchedule(month: Int, year: Int, months: Int) {
        val export = state.publicTalkExport ?: return
        if (export.busy) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.schedule?.canExportPublicTalks != true || !hasCurrentScope(PUBLIC_TALKS_SWAP_SCOPE)) {
            state = state.copy(publicTalkExport = export.copy(error = "This phone is no longer allowed to export the public talk schedule."))
            return
        }
        if (isAnyPdfExportBusy()) {
            state = state.copy(publicTalkExport = export.copy(error = PDF_ALREADY_PREPARING_MESSAGE))
            return
        }
        state = state.copy(publicTalkExport = PublicTalkExportUiState(busy = true), pdfShare = null)
        jobs.replace(ViewModelJobSlot.PUBLIC_TALK_EXPORT, launchPdfShare(
            download = { api.publicTalkSchedulePdf(month, year, months) },
            // Closed meanwhile (a lock, or the connection changed): share nothing.
            stillWanted = { state.publicTalkExport?.busy == true && state.session?.deviceId == session.deviceId },
            onDownloadFailure = { failure ->
                val message = publicTalkExportFailureMessage(failure) ?: readable(failure)
                state = state.copy(publicTalkExport = PublicTalkExportUiState(error = message))
            },
            onStaged = { schedule, uri ->
                if (uri != null) {
                    val period = publicTalkSchedulePeriodLabel(month, year, months)
                    state.copy(
                        publicTalkExport = null,
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = schedule.fileName,
                            periodLabel = period,
                            subject = "Public talks, $period",
                            chooserTitle = "Share public talk schedule",
                        ),
                    )
                } else {
                    state.copy(
                        publicTalkExport = PublicTalkExportUiState(error = "The schedule could not be prepared for sharing on this phone."),
                    )
                }
            },
        ))
    }

    /** Opens the away talks schedule PDF export, on a phone that manages public talks. */
    fun openAwayTalkExport() {
        if (state.schedule?.canExportPublicTalks != true) return
        state = state.copy(awayTalkExport = PublicTalkExportUiState())
    }

    /** Closes the away talks PDF export; while it is being prepared, cancels it and shares nothing. */
    fun closeAwayTalkExport() {
        jobs.cancel(ViewModelJobSlot.AWAY_TALK_EXPORT)
        if (state.awayTalkExport != null) state = state.copy(awayTalkExport = null)
    }

    /**
     * Downloads the away public talks schedule PDF for [from]..[to], stages it in cache,
     * and opens the Android share sheet. Uses the existing `public-talks:swap` scope.
     */
    fun shareAwayTalkSchedule(from: LocalDate, to: LocalDate) {
        val export = state.awayTalkExport ?: return
        if (export.busy) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.schedule?.canExportPublicTalks != true || !hasCurrentScope(PUBLIC_TALKS_SWAP_SCOPE)) {
            state = state.copy(awayTalkExport = export.copy(error = "This phone is no longer allowed to export away public talks."))
            return
        }
        if (isAnyPdfExportBusy()) {
            state = state.copy(awayTalkExport = export.copy(error = PDF_ALREADY_PREPARING_MESSAGE))
            return
        }
        state = state.copy(awayTalkExport = PublicTalkExportUiState(busy = true), pdfShare = null)
        jobs.replace(ViewModelJobSlot.AWAY_TALK_EXPORT, launchPdfShare(
            download = { api.awayTalkSchedulePdf(from, to) },
            stillWanted = { state.awayTalkExport?.busy == true && state.session?.deviceId == session.deviceId },
            onDownloadFailure = { failure ->
                val message = when {
                    failure.isMissingRoute() -> "Update the WordPress plugin to export the away talks schedule as a PDF."
                    failure is java.net.SocketTimeoutException -> PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE
                    else -> readable(failure)
                }
                state = state.copy(awayTalkExport = PublicTalkExportUiState(error = message))
            },
            onStaged = { schedule, uri ->
                if (uri != null) {
                    state.copy(
                        awayTalkExport = null,
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = schedule.fileName,
                            periodLabel = "$from to $to",
                            subject = "Away public talks",
                            chooserTitle = "Share away talks schedule",
                        ),
                    )
                } else {
                    state.copy(
                        awayTalkExport = PublicTalkExportUiState(error = "The schedule could not be prepared for sharing on this phone."),
                    )
                }
            },
        ))
    }

    /** Share one standalone single-page S-89 student assignment slip PDF via the OS share sheet. */
    fun shareStudentSlipPdf(slip: za.org.congregationassistant.data.StudentSlip) {
        if (state.studentSlipPdfBusy) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(SCHEDULE_SWAP_SCOPE)) {
            state = state.copy(error = "This phone is not allowed to export student assignment slips.")
            return
        }
        if (isAnyPdfExportBusy()) {
            state = state.copy(error = PDF_ALREADY_PREPARING_MESSAGE)
            return
        }
        state = state.copy(studentSlipPdfBusy = true, error = null, notice = null, pdfShare = null)
        jobs.replace(ViewModelJobSlot.STUDENT_SLIP_PDF, launchPdfShare(
            download = {
                api.scheduleSlipPdf(
                    month = slip.month,
                    year = slip.year,
                    weekId = slip.weekId,
                    partId = slip.partId,
                    classroom = slip.classroom,
                    partNumber = slip.partNumber,
                    fingerprint = slip.fingerprint,
                )
            },
            stillWanted = { pdfShareStillLive(session) && state.studentSlipPdfBusy },
            onDownloadFailure = { failure ->
                state = state.copy(
                    studentSlipPdfBusy = false,
                    error = studentSlipRefusal(failure) ?: readable(failure),
                )
            },
            onStaged = { pdf, uri ->
                if (uri != null) {
                    val label = if (slip.partNumber > 0) "Part ${slip.partNumber}: ${slip.title}" else slip.title
                    state.copy(
                        studentSlipPdfBusy = false,
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = pdf.fileName,
                            periodLabel = label,
                            subject = "S-89 Assignment — $label",
                            chooserTitle = "Share S-89 assignment slip",
                        ),
                    )
                } else {
                    state.copy(
                        studentSlipPdfBusy = false,
                        error = "The S-89 slip PDF could not be prepared for sharing on this phone.",
                    )
                }
            },
        ))
    }

    // ---- Maintenance task cards (plugin 0.1.346) --------------------------------------

    fun refreshMaintenance() {
        if (state.maintenance?.loading != true) loadMaintenance()
    }

    /** Counts the reads of the Maintenance page: only the newest one's answer is shown. */
    private var maintenanceReads = 0

    /** Reads the page again, also while an older read, from before a change, is still running. */
    private fun loadMaintenance() {
        val session = api.currentSession() ?: return
        if (state.profile?.maintenance != true) return
        if (blockInsecureAdminAccess(session.mode)) return
        val read = ++maintenanceReads
        state = state.copy(maintenance = (state.maintenance ?: MaintenanceUiState()).copy(loading = true, error = null))
        viewModelScope.launch {
            val result = captureRequest { api.maintenanceOverview() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session) || read != maintenanceReads) return@launch
            result.fold(
                onSuccess = { overview ->
                    val before = state.maintenance ?: MaintenanceUiState()
                    val gone = before.askedForId != null && overview.assignment(before.askedForId) == null
                    state = state.copy(
                        maintenance = before.withOverview(overview),
                        notice = if (gone) TASK_CARD_GONE_NOTICE else state.notice,
                    )
                },
                onFailure = { failure ->
                    state = state.copy(
                        maintenance = (state.maintenance ?: MaintenanceUiState()).copy(
                            loading = false,
                            error = maintenanceRefusal(failure) ?: readable(failure),
                        ),
                    )
                },
            )
        }
    }

    fun selectMaintenanceAssignment(assignmentId: String?) {
        state = state.withMaintenanceCard(assignmentId)
    }

    fun showMaintenanceManage(manage: Boolean) {
        state = state.copy(maintenance = state.maintenance?.copy(manageShown = manage))
    }

    /** The ticks on their way: each gives its card a new version, so completing or cancelling waits for them. */
    private val maintenanceTicks = mutableListOf<Job>()

    private suspend fun maintenanceVersionAfterTicks(assignmentId: String, shown: Int): Int {
        val running = maintenanceTicks.filter { it.isActive }
        if (running.isEmpty()) return shown
        running.joinAll()
        val overview = state.maintenance?.overview ?: return shown
        return (overview.myAssignments + overview.managedAssignments).firstOrNull { it.id == assignmentId }?.rowVersion ?: shown
    }

    /** A tick has no dialog and blocks nothing: what is being saved meanwhile is not touched. */
    fun toggleMaintenanceChecklist(assignmentId: String, itemId: String, status: String) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(error = null)
        maintenanceTicks.removeAll { !it.isActive }
        maintenanceTicks += viewModelScope.launch {
            val result = captureRequest { api.updateMaintenanceChecklist(assignmentId, itemId, status) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            result.fold(
                onSuccess = { updated -> state = state.copy(maintenance = state.maintenance?.withAssignment(updated)) },
                onFailure = { failure ->
                    state = state.copy(error = maintenanceRefusal(failure) ?: readable(failure))
                    if (maintenanceChangedMeanwhile(failure)) loadMaintenance()
                },
            )
        }
    }

    fun loadMaintenanceCandidates(assignmentId: String?) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val current = state.maintenance ?: return
        state = state.copy(maintenance = current.copy(candidatesLoading = true, candidatesError = null))
        viewModelScope.launch {
            val result = captureRequest { api.maintenanceCandidates(assignmentId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            result.fold(
                onSuccess = { people ->
                    state = state.copy(
                        maintenance = state.maintenance?.copy(
                            candidatesLoading = false,
                            candidates = people,
                            candidatesError = null,
                        ),
                    )
                },
                onFailure = { failure ->
                    state = state.copy(
                        maintenance = state.maintenance?.copy(
                            candidatesLoading = false,
                            candidates = emptyList(),
                            candidatesError = maintenanceRefusal(failure) ?: readable(failure),
                        ),
                    )
                },
            )
        }
    }

    /**
     * Sends one change of the Maintenance page. A failure is said above the page, or, with
     * [inForm], in the dialog it was sent from, which stays open until the change is saved.
     * When somebody else changed the same thing first, the page is read again as well. Either may
     * have settled a request for helpers, which the Inbox then no longer tells of.
     */
    private fun saveMaintenance(
        inForm: Boolean,
        notice: String,
        reload: Boolean = false,
        send: suspend () -> MaintenanceAssignment?,
    ) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(maintenance = state.maintenance?.copy(saving = true, saveError = null), error = null)
        viewModelScope.launch {
            val result = captureRequest { send() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            result.fold(
                onSuccess = { updated ->
                    state = state.copy(maintenance = state.maintenance?.saved(updated, inForm), notice = notice)
                    if (reload) loadMaintenance()
                    rereadInboxWithRequests()
                },
                onFailure = { failure ->
                    val message = maintenanceRefusal(failure) ?: readable(failure)
                    val changed = maintenanceChangedMeanwhile(failure)
                    state = state.copy(
                        maintenance = state.maintenance?.copy(saving = false, saveError = message.takeIf { inForm }),
                        // The dialog closes by itself when what it was about is gone after the reload.
                        error = if (!inForm || changed) message else state.error,
                    )
                    if (changed) {
                        loadMaintenance()
                        rereadInboxWithRequests()
                    }
                },
            )
        }
    }

    fun submitMaintenanceHelperRequest(assignmentId: String, requestedIds: List<String>, note: String) =
        saveMaintenance(inForm = true, notice = "Helper request sent.") {
            api.createMaintenanceHelperRequest(assignmentId, requestedIds, note)
        }

    fun completeMaintenanceAssignment(
        assignmentId: String,
        completedDate: String,
        durationMinutes: Int?,
        volunteerCount: Int?,
        repairNotes: String,
        rowVersion: Int,
    ) = saveMaintenance(inForm = true, notice = "Task card completed. Its PDF is ready.", reload = true) {
        val version = maintenanceVersionAfterTicks(assignmentId, rowVersion)
        api.completeMaintenanceAssignment(assignmentId, completedDate, durationMinutes, volunteerCount, repairNotes, version)
    }

    /** A manager takes a card back, for example after giving it to the wrong publisher. */
    fun cancelMaintenanceAssignment(assignmentId: String, rowVersion: Int) =
        saveMaintenance(inForm = false, notice = "Assignment cancelled.", reload = true) {
            api.cancelMaintenanceAssignment(assignmentId, maintenanceVersionAfterTicks(assignmentId, rowVersion))
        }

    fun recordMaintenanceAssignment(assignmentId: String) =
        saveMaintenance(inForm = false, notice = "Marked as recorded in the portal.") {
            api.recordMaintenanceAssignment(assignmentId)
        }

    fun createMaintenanceAssignment(
        cardId: String,
        mainAssigneeId: String,
        dueDate: String?,
        scheduledMonth: String?,
        note: String,
        congregationId: Int? = null,
    ) = saveMaintenance(inForm = true, notice = "Task card assigned.", reload = true) {
        api.createMaintenanceAssignment(cardId, mainAssigneeId, emptyList(), dueDate, scheduledMonth, note, congregationId)
    }

    /** A manager takes one planned month of a card off the Due list without doing it. */
    fun skipMaintenanceMonth(cardId: String, month: String, rowVersion: Int?) =
        saveMaintenance(inForm = true, notice = "Skipped ${maintenanceMonthLabel(month)}.", reload = true) {
            api.skipMaintenanceMonth(cardId, month, rowVersion)
            null
        }

    fun handleMaintenanceHelperRequest(requestId: String, decision: String, addHelperIds: List<String>) {
        val approve = decision == "approve"
        saveMaintenance(
            inForm = approve,
            notice = if (approve) "Helpers added." else "Helper request declined.",
            reload = true,
        ) { api.handleMaintenanceHelperRequest(requestId, decision, addHelperIds) }
    }

    fun openMaintenanceAssignmentPdf(assignmentId: String, share: Boolean) {
        launchMaintenancePdf(
            subject = "Maintenance task card",
            openAs = if (share) null else "application/pdf",
            download = { api.maintenanceAssignmentPdf(assignmentId) },
        )
    }

    fun openMaintenanceCardPdf(cardId: String) {
        launchMaintenancePdf(
            subject = "Original task card",
            openAs = "application/pdf",
            download = { api.maintenanceCardPdf(cardId) },
        )
    }

    fun openMaintenanceYearlySchedulePdf() {
        launchMaintenancePdf(
            subject = "Yearly maintenance plan",
            openAs = "application/pdf",
            download = { api.maintenanceYearlySchedulePdf() },
        )
    }

    private fun launchMaintenancePdf(
        subject: String,
        openAs: String?,
        download: suspend () -> SharedPdfFile,
    ) {
        if (state.maintenancePdfBusy) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(error = PDF_ALREADY_PREPARING_MESSAGE)
            return
        }
        state = state.copy(maintenancePdfBusy = true, error = null, notice = null, pdfShare = null)
        jobs.replace(
            ViewModelJobSlot.MAINTENANCE_PDF,
            launchPdfShare(
                download = download,
                stillWanted = { pdfShareStillLive(session) && state.maintenancePdfBusy },
                onDownloadFailure = { failure ->
                    state = state.copy(maintenancePdfBusy = false, error = maintenanceRefusal(failure) ?: readable(failure))
                },
                onStaged = { pdf, uri ->
                    if (uri != null) {
                        state.copy(
                            maintenancePdfBusy = false,
                            pdfShare = PdfShare(
                                uri = uri,
                                fileName = pdf.fileName,
                                periodLabel = "",
                                subject = subject,
                                chooserTitle = subject,
                                openAs = openAs,
                            ),
                        )
                    } else {
                        state.copy(maintenancePdfBusy = false, error = "The PDF could not be opened on this phone.")
                    }
                },
            ),
        )
    }

    /** Whether a PDF export or a notice's file is being prepared in the shared cache folder. */
    private fun isAnyPdfExportBusy(): Boolean =
        state.fieldServiceReportBusy ||
            state.publicTalkExport?.busy == true ||
            state.awayTalkExport?.busy == true ||
            state.territoryRecord?.busy == true ||
            state.hallRotaPdfBusy ||
            state.studentSlipPdfBusy ||
            state.maintenancePdfBusy ||
            state.openingNoticeFile != null ||
            state.groupVisits?.pdfBusy == true ||
            state.fieldServiceMeetings?.pdfBusy == true

    /**
     * Checks session liveness without letting cancellation interrupt the check half-way, so the
     * caller's busy flag can still be read afterwards and downloaded bytes or staged files are
     * always wiped before returning.
     */
    private suspend fun CoroutineScope.pdfShareStillLive(session: MobileSession): Boolean {
        val late = withContext(NonCancellable) { answerArrivedTooLate(session) }
        return !late && isActive
    }

    /**
     * Shared coroutine pipeline for all PDF exports: downloads the PDF, handles a cleared
     * connection, checks [stillWanted] (wiping bytes if abandoned), stages the file in the app
     * cache, rechecks [stillWanted] (deleting the staged file if abandoned or if [onStaged]
     * returns null), and applies the resulting state.
     */
    private fun launchPdfShare(
        download: suspend () -> SharedPdfFile,
        stillWanted: suspend CoroutineScope.() -> Boolean,
        onDownloadFailure: suspend (Throwable) -> Unit,
        onStaged: (pdf: SharedPdfFile, uri: String?) -> AppUiState?,
    ): Job = viewModelScope.launch {
        val result = captureRequest { download() }
        result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
        val pdf = result.getOrNull()
        if (!stillWanted()) {
            pdf?.bytes?.fill(0)
            return@launch
        }
        if (pdf == null) {
            val failure = result.exceptionOrNull() ?: return@launch
            onDownloadFailure(failure)
            return@launch
        }
        val uri = stagePdfForSharing(pdf).getOrNull()
        val nextState = if (stillWanted()) onStaged(pdf, uri) else null
        if (nextState == null) {
            if (uri != null) discardStagedPdf(pdf)
            return@launch
        }
        state = nextState
    }

    /**
     * Writes [pdf] where the share sheet can read it and returns its content URI. The
     * downloaded bytes are wiped either way; if this is stopped while writing, the
     * file is deleted again so no copy of the names is left behind.
     */
    private suspend fun stagePdfForSharing(pdf: SharedPdfFile): Result<String> {
        val application = getApplication<Application>()
        return try {
            captureRequest {
                withContext(Dispatchers.IO) {
                    val file = SharedReportFiles.stage(application.cacheDir, pdf)
                    androidx.core.content.FileProvider.getUriForFile(
                        application,
                        application.packageName + SHARED_REPORTS_AUTHORITY_SUFFIX,
                        file,
                    ).toString()
                }
            }
        } catch (stopped: CancellationException) {
            discardStagedPdf(pdf)
            throw stopped
        } finally {
            pdf.bytes.fill(0)
        }
    }

    private suspend fun discardStagedPdf(pdf: SharedPdfFile) {
        val cacheDir = getApplication<Application>().cacheDir
        withContext(NonCancellable + Dispatchers.IO) { SharedReportFiles.discard(cacheDir, pdf.fileName) }
    }

    /**
     * Load who may give, chair and read at a talk on [date], and who can host its visiting
     * speaker. Add public talk asks whenever its date changes, the editor for the talk it shows.
     */
    fun loadPublicTalkPeople(date: String, retry: Boolean = false) {
        if (!state.wantsPublicTalkPeople(date)) return
        val current = state.publicTalkPeople
        if (current?.date == date && !retry && (current.loading || current.error == null)) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(
            publicTalkPeople = PublicTalkPeopleChoices(date),
            // For a new talk, a refusal for another date (that date already has a talk, say) no longer applies.
            publicTalkEditError = state.publicTalkEditError.takeIf { !state.addingPublicTalk || current?.date == date },
        )
        viewModelScope.launch {
            val result = captureRequest { api.publicTalkPeople(date) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            // A later date or a closed dialog makes this answer stale.
            if (state.session?.deviceId != session.deviceId || state.publicTalkPeople?.date != date) return@launch
            state = state.copy(
                publicTalkPeople = PublicTalkPeopleChoices(
                    date = date,
                    people = result.getOrNull() ?: PublicTalkPeople(emptyList(), emptyList(), emptyList()),
                    loading = false,
                    error = result.exceptionOrNull()?.let(::readable),
                ),
            )
        }
    }

    /** Add a public talk, then reload the schedule so it shows with its meeting roles. */
    fun createPublicTalk(request: PublicTalkCreateRequest) {
        if (state.publicTalkSaving || !state.addingPublicTalk) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(publicTalkSaving = true, publicTalkEditError = null)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES) { api.createPublicTalk(request) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            if (result.getOrNull() == null) {
                val failure = result.exceptionOrNull()
                if (dismissesPublicTalkCreatorOnFailure(failure, forVisit = state.visitPeopleStart != null)) {
                    state = state.copy(
                        publicTalkSaving = false,
                        addingPublicTalk = false,
                        newPublicTalkStart = null,
                        visitPeopleStart = null,
                        publicTalkPeople = null,
                        publicTalkEditError = null,
                        notice = failure?.let(::readable),
                        loading = true,
                        adminDataFresh = false,
                    )
                    loadConnectedData(keepNotice = true, scheduleOnly = true)
                    return@launch
                }
                state = state.copy(
                    publicTalkSaving = false,
                    publicTalkEditError = failure?.let(::readable),
                )
                reloadAfterRefusedTalkSave(failure)
                return@launch
            }
            state = state.copy(
                publicTalkSaving = false,
                addingPublicTalk = false,
                newPublicTalkStart = null,
                visitPeopleStart = null,
                publicTalkPeople = null,
                notice = PUBLIC_TALK_ADDED_NOTICE,
                error = null,
                loading = true,
                adminDataFresh = false,
            )
            loadConnectedData(keepNotice = true, scheduleOnly = true)
        }
    }

    /** A message was opened, or hidden from the top of the screen: it is no longer new, and its notification goes. */
    fun hideMessage(messageId: String) {
        val deviceId = state.session?.deviceId ?: return
        val showing = state.messages?.messages.orEmpty()
        val message = showing.firstOrNull { it.id == messageId } ?: return
        CongregationMessageInbox.open(getApplication(), deviceId, message, showing)
        state = state.copy(hiddenMessageIds = state.hiddenMessageIds + messageId)
    }

    /** "Not now" on the Overview's notification prompt; Settings still has the switch. */
    fun dismissMessageNotificationPrompt() {
        CongregationMessageStore(getApplication()).dismissNotificationPrompt()
        refreshMessageNotificationState()
    }

    fun setMessageNotificationsEnabled(enabled: Boolean) {
        val app = getApplication<Application>()
        if (!CongregationMessageStore(app).setNotificationsEnabled(enabled)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        if (enabled && state.session != null) {
            CongregationMessageWorkScheduler.schedule(app)
        } else {
            CongregationMessageWorkScheduler.cancel(app)
        }
        refreshMessageNotificationState()
        syncPush()
    }

    private fun readMessageNotificationState(): MessageNotificationUiState {
        val app = getApplication<Application>()
        val store = CongregationMessageStore(app)
        return MessageNotificationUiState(
            enabled = store.notificationsEnabled(),
            promptDismissed = store.notificationPromptDismissed(),
            permission = when (CongregationMessagePublisher(app).permissionState()) {
                NotificationPermissionState.GRANTED -> ReminderPermissionUiState.GRANTED
                NotificationPermissionState.RUNTIME_PERMISSION_REQUIRED ->
                    ReminderPermissionUiState.NEEDS_ANDROID_PERMISSION
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS ->
                    ReminderPermissionUiState.BLOCKED_IN_ANDROID_SETTINGS
            },
        )
    }

    private fun refreshMessageNotificationState() {
        val next = readMessageNotificationState()
        if (state.messageNotifications != next) state = state.copy(messageNotifications = next)
    }

    fun setInboxNotificationsEnabled(enabled: Boolean) {
        val app = getApplication<Application>()
        if (!InboxNotificationStore(app).setNotificationsEnabled(enabled)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        if (enabled && state.session != null && canViewOwnAssignments(state.session?.scopes.orEmpty())) {
            InboxNotificationWorkScheduler.schedule(app)
        } else {
            InboxNotificationWorkScheduler.cancel(app)
        }
        refreshInboxNotificationState()
        syncPush()
    }

    /** "Instant alerts" in Settings: off, the phone only checks for news every 15 minutes. */
    fun setInstantAlertsEnabled(enabled: Boolean) {
        if (!PushStore(getApplication<Application>()).setEnabled(enabled)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        refreshInstantAlertState()
        syncPush()
    }

    private fun readInstantAlertState(): InstantAlertUiState {
        val app = getApplication<Application>()
        return InstantAlertUiState(enabled = PushStore(app).enabled(), available = GooglePush.available(app))
    }

    private fun refreshInstantAlertState() {
        val next = readInstantAlertState()
        if (state.instantAlerts != next) state = state.copy(instantAlerts = next)
    }

    /** Tells WordPress, in the background, when this phone's push address or its choices changed. */
    private fun syncPush() {
        if (state.session != null) PushSync.request(getApplication())
    }

    /**
     * A load read the reports for the Overview card: the congregation's reminder days, hour
     * and switch go to the report reminder at once, as when the report form is opened, so
     * its next check is planned on the days that count now. After the load's own switch-on
     * ([onAssignmentsRead]), which plans the reminder's first check.
     */
    private suspend fun syncReportReminderAfterLoad(
        deviceId: String,
        result: Result<SelfReportOverview>?,
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ) {
        val overview = result?.getOrNull() ?: return
        withContext(Dispatchers.IO) {
            notificationCoordinator.syncReportReminderOverview(overview, credentialAccessState, loadedFor = deviceId)
        }
    }

    /**
     * Plans the 15-minute inbox check for a phone that reads its person's assignments,
     * as its load ends and whatever the inbox request answered: territory card reminders
     * and the other inbox items then reach a phone whose Inbox was never opened. A check
     * that was skipped while the phone was locked is made up for now.
     */
    private fun scheduleInboxCheck() {
        val app = getApplication<Application>()
        val scopes = api.currentSession()?.scopes ?: return
        if (!inboxCheckWanted(enabled = InboxNotificationStore(app).notificationsEnabled(), scopes = scopes)) return
        InboxNotificationWorkScheduler.schedule(app)
        InboxNotificationWorkScheduler.catchUpAfterUnlock(app)
    }

    private fun readInboxNotificationState(): InboxNotificationUiState {
        val app = getApplication<Application>()
        val store = InboxNotificationStore(app)
        return InboxNotificationUiState(
            enabled = store.notificationsEnabled(),
            permission = when (InboxNotificationPublisher(app).permissionState()) {
                NotificationPermissionState.GRANTED -> ReminderPermissionUiState.GRANTED
                NotificationPermissionState.RUNTIME_PERMISSION_REQUIRED ->
                    ReminderPermissionUiState.NEEDS_ANDROID_PERMISSION
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS ->
                    ReminderPermissionUiState.BLOCKED_IN_ANDROID_SETTINGS
            },
        )
    }

    private fun refreshInboxNotificationState() {
        val next = readInboxNotificationState()
        if (state.inboxNotifications != next) state = state.copy(inboxNotifications = next)
    }

    private suspend fun inboxIfChanged(server: String, deviceId: String): InboxFeed {
        val shown = state.inbox
        val token = shown?.versionToken ?: InboxNotificationStore(getApplication<Application>()).versionToken(deviceId)
        val cachedVersion = shown?.version ?: InboxNotificationStore(getApplication<Application>()).lastVersion(deviceId)
        if (shown != null && token != null && cachedVersion != null && api.inboxVersion(server, token) == cachedVersion) {
            return shown
        }
        return api.inbox()
    }

    /**
     * Shows the inbox answer stamped [ticket], unless a later-stamped answer, the app's
     * or the background check's, was applied first ([InboxFeedOrder]); its version is
     * then not saved either, so the background check does not fetch again for nothing,
     * and the screen shows that later answer's feed instead, as the phone has it.
     */
    private suspend fun showInbox(deviceId: String, feed: InboxFeed, ticket: Long) {
        val app = getApplication<Application>()
        val applied = withContext(Dispatchers.IO) {
            InboxNotificationCoordinator.apply(app, deviceId, feed, notify = false, stamp = ticket).also { applied ->
                if (applied && InboxNotificationStore(app).notificationsEnabled()) {
                    InboxNotificationWorkScheduler.schedule(app)
                }
            }
        }
        if (state.session?.deviceId != deviceId) return
        val shown = if (applied && inboxFeedOrder.isNewest(ticket)) feed else inboxFeedOrder.newestFeed(deviceId)
        if (shown != null) state = state.copy(inbox = shown)
    }

    /**
     * The messages, signing in for them only when they changed. Once the app
     * has them, an unsigned version check decides, so a refresh with no new
     * message spends nothing from the phone's request budget.
     */
    private suspend fun messagesIfChanged(server: String): CongregationMessages {
        // A saved copy has no version to compare.
        val shown = state.messages.takeUnless { state.messagesFromSavedCopy }
        val eraseCount = offlineSnapshot.eraseCount().takeIf { state.storage.keepOfflineCopy }
        // Erased, or not kept until now: unchanged notices are read again once, to be saved again.
        val saved = eraseCount == null || eraseCount == noticesSavedAtErase
        if (shown != null && saved && api.messagesVersion(server) == shown.version) return shown
        val response = api.messagesWithRaw()
        noticesSavedAtErase = eraseCount
        state.session?.deviceId?.let { deviceId ->
            keepSavedNotices(deviceId, response.raw)
            keepOnlyPinnedFiles(deviceId, response.value)
            // Now, and not once the whole load has ended and the notice is drawn.
            response.value.pinnedFiles().forEach { (noticeId, file) ->
                viewModelScope.launch { noticePreviews.read(noticeId, file, forApproval = false) }
            }
        }
        return response.value
    }

    /**
     * Show the messages, and remember them as seen so the background check
     * doesn't notify about what is already on screen. They answer a request that was sent after
     * [sent] changes made here (see [AdminOverviewUiState]).
     */
    private suspend fun showMessages(deviceId: String, messages: CongregationMessages, sent: Int) {
        val app = getApplication<Application>()
        val opened = withContext(Dispatchers.IO) {
            CongregationMessageInbox.apply(app, deviceId, messages, notify = false)
            if (CongregationMessageStore(app).notificationsEnabled()) {
                CongregationMessageWorkScheduler.schedule(app)
            }
            CongregationMessageInbox.opened(app, deviceId, messages)
        }
        if (state.session?.deviceId != deviceId) return
        keepOnlyPinnedFiles(deviceId, messages)
        // Every connected load ends here: WordPress hears of this phone's push address once, and again when it changes.
        syncPush()
        state = state.copy(
            messages = messages,
            messagesFromSavedCopy = false,
            noticesMissing = false,
            hiddenMessageIds = opened,
            // Nothing of what waits stays with somebody who may no longer read it.
            noticeProposals = if (messages.hasProposals) state.noticeProposals else NoticeProposalsUiState(),
        ).withNumbersRead(AdminNumber.NOTICE_BOARD, sent = sent)
    }

    private fun messageError(error: Throwable): String =
        when {
            error.isMissingRoute() -> MESSAGES_UPDATE_MESSAGE
            else -> noticeRefusal(error) ?: readable(error)
        }

    fun selectFieldServicePeriod(year: Int, month: Int) {
        if (!fieldServicePeriodKnown(year, month)) return
        if (state.fieldServiceYear == year && state.fieldServiceMonthValue == month) return
        if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
        state = state.copy(
            fieldServiceYear = year,
            fieldServiceMonthValue = month,
            fieldServicePickedIn = YearMonth.now(),
            fieldService = null,
            fieldServiceUnsaved = false,
        )
        refreshGroupFieldService()
    }

    /** The Field service page reports whether it holds typed reports that are not saved yet. */
    fun fieldServiceEditsChanged(unsaved: Boolean) {
        if (state.fieldServiceUnsaved != unsaved) state = state.copy(fieldServiceUnsaved = unsaved)
    }

    /** Stores or removes one publisher's pending group report edit in memory. */
    fun updateFieldServiceDraft(month: FieldServiceMonth, updated: EditableReport) {
        val next = fieldServiceDraftState.withDraft(month, updated)
        fieldServiceDraftState = next
        val unsaved = next.hasUnsaved()
        if (state.fieldServiceUnsaved != unsaved) state = state.copy(fieldServiceUnsaved = unsaved)
    }

    /** Discards all pending in-memory group report edits for the current period. */
    fun discardFieldServiceDrafts() {
        if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
        if (state.fieldServiceUnsaved) state = state.copy(fieldServiceUnsaved = false)
    }

    /** Reloads the phone's own reports and, for a group manager, the group's. */
    fun refreshFieldService() {
        loadSelfReports()
        loadAuxiliaryPioneerForm()
        loadPioneerHoursSummary()
        refreshGroupFieldService()
    }

    /**
     * As Field service is opened from a row that counts the due month's reports: that month is
     * picked, as for a report alert, or the page could still have an earlier one on it.
     */
    fun pickDueReportsMonth() {
        val due = state.adminOverview.numbers?.reports ?: return
        state = state.withReportAlertMonth(due.month, due.year, YearMonth.now())
        // Another month went from the page, or none could be read before.
        if (state.fieldService == null) refreshGroupFieldService()
    }

    private fun refreshGroupFieldService() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        recheckGroupLeaderScreenLock()
        // A field-service scope on an administrator phone; WordPress's groupLeader on a publisher's.
        if (!state.canViewGroupReports()) return
        // A read of the month, a save or a full load under way: the month is read once it is
        // over, never skipped. Another screen's load (Attendance, Messages) holds nothing up.
        if (fullLoadsRunning > 0 || state.fieldServiceLoading || state.fieldServiceSaving) {
            groupMonthReadPending = true
            return
        }
        groupMonthReadPending = false
        val deviceId = session.deviceId
        // Marked before the request goes, so a caller sees at once that the month is on its way.
        state = state.copy(fieldServiceLoading = true, error = null)
        val sent = state.adminOverview.changes
        viewModelScope.launch {
            try {
                val request = fieldServiceRequest(state, YearMonth.now())
                val result = captureRequest { fetchFieldService(request.period) }
                result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
                if (api.currentSession()?.deviceId != deviceId) return@launch
                // This refresh's own load is over, so a refusal may start the next one.
                result.exceptionOrNull()?.let { failure -> if (handleGroupLeaderRefusal(failure, ownLoad = true)) return@launch }
                // Asked for again meanwhile (another month, or a report sent): that read follows
                // at once, so this answer is not shown in its place.
                if (groupMonthReadPending && result.isSuccess) return@launch
                // The screen lock may have gone while the month was on its way: it is not shown then.
                recheckGroupLeaderScreenLock()
                state.afterFieldServiceRefresh(
                    deviceId,
                    api.currentSession()?.deviceId,
                    result,
                    request.picked,
                    ::readable,
                    stillAllowed = state.canViewGroupReports(),
                    drafts = fieldServiceDraftState,
                )
                    // The group reports also say whether a phone without a schedule arranges meetings.
                    ?.let { refreshed ->
                        if (state.canViewGroupReports()) {
                            result.getOrNull()?.let { fieldServiceDraftState = fieldServiceDraftState.prunedFor(it) }
                        }
                        state = refreshed.withFieldServiceMeetingsAccessChecked()
                    }
                if (result.isSuccess) state = state.withGroupReportsRead(sent).withoutOldReminders(System.currentTimeMillis())
            } finally {
                if (state.fieldServiceLoading) state = state.copy(fieldServiceLoading = false)
                readPendingGroupMonth()
            }
        }
    }

    /**
     * Reads the group's month asked for while a read of it, a save or a full load was under way,
     * once none is. A group leader's month is read only while his page is open.
     */
    private fun readPendingGroupMonth() {
        if (!groupMonthReadPending) return
        if (fullLoadsRunning > 0 || state.fieldServiceLoading || state.fieldServiceSaving) return
        groupMonthReadPending = false
        if (state.isGroupLeaderPhone() && !state.groupMonthWantedOnPage()) return
        refreshGroupFieldService()
    }

    fun saveFieldServiceReports(reports: List<FieldServiceReportInput>) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        recheckGroupLeaderScreenLock()
        if (!state.canEnterGroupReports()) {
            state = state.copy(error = "This phone is no longer allowed to save field-service reports.")
            return
        }
        if (state.fieldServiceSaving) return
        // The reports are saved to the month they were loaded for, which is the month shown.
        val (month, year) = loadedFieldServicePeriod(state) ?: return
        // A group leader sends only the reports he filled in for publishers who had none saved.
        val leader = state.isGroupLeaderPhone()
        val sending = state.fieldService?.takeIf { leader }?.let { groupLeaderSaveInputs(it, reports) } ?: reports
        if (leader && sending.isEmpty()) {
            state = state.copy(error = "No changes to save.", notice = null)
            return
        }
        viewModelScope.launch {
            state = state.copy(fieldServiceSaving = true, error = null, notice = null)
            val result = captureChange(AdminNumber.REPORTS) { api.saveFieldService(month, year, sending) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (leader) {
                result.exceptionOrNull()?.let { failure ->
                    state = state.copy(fieldServiceSaving = false)
                    if (handleGroupLeaderRefusal(failure, ownLoad = false)) return@launch
                }
            }
            val saved = result.getOrNull()
            if (result.isSuccess && saved != null) {
                val savedIds = sending.map { it.participantId }.toSet()
                fieldServiceDraftState = fieldServiceDraftState.withSaved(savedIds)
                state = state.copy(
                    fieldServiceSaving = false,
                    notice = "Saved ${saved.saved} report(s)" +
                        if (saved.cleared > 0) " and cleared ${saved.cleared}." else ".",
                )
                refreshFieldService()
                readAdminOverview()
            } else {
                val failure = result.exceptionOrNull() ?: return@launch
                state = state.copy(fieldServiceSaving = false)
                // A read of the month asked for while this save ran starts first: it clears the
                // page's message as it starts, and this one must stay to say why nothing was saved.
                readPendingGroupMonth()
                // What he typed stays on the page; WordPress says what to change in it.
                state = state.copy(error = groupLeaderSaveFailureMessage(failure).takeIf { leader } ?: readable(failure))
                // Without an answer they may have been saved all the same.
                if (state.adminOverview.outdated(AdminNumber.REPORTS)) readAdminOverview()
            }
        }
    }

    /** Reminds one publisher, whose card offers it, of the report that is due and not in yet. */
    fun remindFieldServicePublisher(participantId: String, displayName: String) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        recheckGroupLeaderScreenLock()
        if (!state.canEnterGroupReports()) {
            state = state.copy(error = "This phone is no longer allowed to send field-service reminders.")
            return
        }
        if (participantId in state.fieldServiceRemindingIds) return
        val (month, year) = loadedFieldServicePeriod(state) ?: return
        val key = "$year-$month:$participantId"
        state = state.copy(
            fieldServiceRemindingIds = state.fieldServiceRemindingIds + participantId,
            error = null,
            notice = null,
        )
        viewModelScope.launch {
            val result = captureRequest { api.remindFieldService(month, year, listOf(participantId)) }
            state = state.copy(fieldServiceRemindingIds = state.fieldServiceRemindingIds - participantId)
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            result.exceptionOrNull()?.let { failure ->
                if (!handleGroupLeaderRefusal(failure, ownLoad = false)) state = state.copy(error = readable(failure))
                return@launch
            }
            val answer = result.getOrNull() ?: return@launch
            if (answer.sent > 0 || answer.rateLimited > 0) {
                state = state.withFieldServiceRemindStatus(month, year, participantId, "reminded").copy(
                    fieldServiceRemindedAt = state.fieldServiceRemindedAt + (key to System.currentTimeMillis()),
                    notice = if (answer.sent > 0) {
                        "Reminder sent to $displayName."
                    } else {
                        "$displayName was already reminded in the last 24 hours."
                    },
                )
                return@launch
            }
            val status = answer.statuses[participantId]
            val updatedState = when (status) {
                "no_app" -> state.withFieldServiceRemindStatus(month, year, participantId, "no_app")
                "self" -> state.withFieldServiceRemindStatus(month, year, participantId, null)
                else -> state
            }
            state = updatedState.copy(notice = reportNotRemindedNotice(status, displayName))
            if (status == "already_reported") refreshGroupFieldService()
        }
    }

    private fun AppUiState.withFieldServiceRemindStatus(
        month: Int,
        year: Int,
        participantId: String,
        nextStatus: String?,
    ): AppUiState {
        val current = fieldService ?: return this
        if (current.month != month || current.year != year) return this
        val updatedReports = current.reports.map { report ->
            if (report.participantId == participantId) {
                report.copy(
                    canRemind = nextStatus == "ready",
                    remindStatus = nextStatus,
                )
            } else {
                report
            }
        }
        return copy(fieldService = current.copy(reports = updatedReports))
    }

    /**
     * Downloads the shown month's report PDF (one group, or every group this phone manages
     * when [groupId] is null), stages it in the app cache, and asks the screen to open the
     * share sheet. Same scope as viewing the reports.
     */
    fun shareFieldServiceReport(groupId: Int?) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        recheckGroupLeaderScreenLock()
        if (!state.canViewGroupReports()) {
            state = state.copy(error = "This phone is no longer allowed to export field-service reports.")
            return
        }
        if (state.fieldServiceReportBusy) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(error = PDF_ALREADY_PREPARING_MESSAGE)
            return
        }
        // The PDF is for the month whose reports are on screen.
        val (month, year) = loadedFieldServicePeriod(state) ?: return
        state = state.copy(fieldServiceReportBusy = true, error = null, notice = null, pdfShare = null)
        jobs.replace(ViewModelJobSlot.FIELD_SERVICE_REPORT, launchPdfShare(
            download = { api.fieldServiceReportPdf(month, year, groupId) },
            // Dropping the group's reports (a lost lock or leadership, a load's end) cancels this
            // job and can land while the check waits, so the check is not stopped half-way, as
            // for the meetings PDF: what was downloaded is still wiped and what was staged is
            // still deleted, and never left in the cache.
            stillWanted = {
                if (!state.fieldServiceReportBusy) {
                    false
                } else if (!pdfShareStillLive(session)) {
                    false
                } else {
                    // A group leader's screen lock may have gone meanwhile; that stops this request.
                    recheckGroupLeaderScreenLock()
                    isActive && state.fieldServiceReportBusy && state.canViewGroupReports()
                }
            },
            onDownloadFailure = { failure ->
                state = state.copy(fieldServiceReportBusy = false)
                if (handleGroupLeaderRefusal(failure, ownLoad = false)) return@launchPdfShare
                state = state.copy(
                    fieldServiceReportBusy = false,
                    error = reportShareFailureMessage(failure) ?: readable(failure),
                )
            },
            onStaged = { report, uri ->
                if (uri != null) {
                    state.copy(
                        fieldServiceReportBusy = false,
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = report.fileName,
                            periodLabel = fieldServicePeriodLabel(year, month),
                            fieldServiceReport = true,
                        ),
                    )
                } else {
                    state.copy(
                        fieldServiceReportBusy = false,
                        error = "The report could not be prepared for sharing on this phone.",
                    )
                }
            },
        ))
    }

    /**
     * Reads Android's screen lock again on a publisher phone. An elder's Shepherding calls show
     * only while there is one: without it they and their notes leave memory at once and the
     * page asks for a lock.
     */
    private fun recheckShepherdingScreenLock() {
        if (state.session?.mode != DeviceMode.PARTICIPANT) return
        val secure = deviceSecurityPolicy.isDeviceSecure()
        if (secure != state.deviceSecure) state = state.copy(deviceSecure = secure)
        if (state.shepherding != null && !state.canManageShepherding()) state = state.copy(shepherding = null)
    }

    /**
     * Reads Android's screen lock again on a publisher phone. A group leader's reports show only
     * while there is one: without it they leave memory at once and the page asks for a lock.
     */
    private fun recheckGroupLeaderScreenLock() {
        if (state.session?.mode != DeviceMode.PARTICIPANT) return
        val secure = deviceSecurityPolicy.isDeviceSecure()
        if (secure != state.deviceSecure) state = state.copy(deviceSecure = secure)
        if (!secure && state.isGroupLeaderPhone() && state.holdsGroupReports(fieldServiceDraftState)) {
            dropGroupReports(dropLeadership = false)
        }
    }

    /**
     * The phone may no longer see the group's reports (the screen lock or the leadership went):
     * the month leaves memory, a report PDF being prepared is stopped, and one waiting for the
     * share sheet is deleted. Another PDF waiting for the share sheet stays.
     */
    private fun dropGroupReports(dropLeadership: Boolean) {
        jobs.cancel(ViewModelJobSlot.FIELD_SERVICE_REPORT)
        val staged = state.pdfShare?.takeIf { it.fieldServiceReport }
        if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
        state = state.withoutGroupLeaderReports(dropLeadership)
        if (staged != null) {
            val cacheDir = getApplication<Application>().cacheDir
            viewModelScope.launch(NonCancellable + Dispatchers.IO) { SharedReportFiles.discard(cacheDir, staged.fileName) }
        }
    }

    /**
     * A group leader's request was refused; true when that was handled here. WordPress no longer
     * counting him as a group's overseer or assistant hides the section and reads GET /me again;
     * a report sent meanwhile, or a publisher who left his group, reloads the month with a note.
     * [ownLoad] says the refused request was the month's own refresh. Only a full load under way
     * is left to read GET /me or the month again; otherwise the read needed starts here (see
     * [afterGroupLeaderRefusal]). Administrator phones are untouched: their refusals show as before.
     */
    private fun handleGroupLeaderRefusal(failure: Throwable, ownLoad: Boolean): Boolean {
        if (!state.isGroupLeaderPhone()) return false
        val kind = groupLeaderFailure(failure)
        val outcome = state.afterGroupLeaderRefusal(kind, ownLoad, fullLoadRunning = fullLoadsRunning > 0) ?: return false
        // Not a leader any more: a report PDF on its way or waiting goes with the month.
        if (kind == GroupLeaderFailure.NOT_LEADER) {
            dropGroupReports(dropLeadership = true)
            groupMonthRefusedBeforeLoad = true
            groupLeaderRefusals += 1
        }
        state = outcome.state
        when (outcome.followUp) {
            GroupLeaderFollowUp.RELOAD_ALL -> viewModelScope.launch { loadConnectedData(keepError = true) }
            GroupLeaderFollowUp.RELOAD_MONTH -> refreshGroupFieldService()
            GroupLeaderFollowUp.NONE -> Unit
        }
        return true
    }

    /** The screen has opened the share sheet for the staged report. */
    fun pdfShareHandled() {
        if (state.pdfShare != null) state = state.copy(pdfShare = null)
    }

    /** No app could be opened to share the staged report. */
    fun pdfShareFailed() {
        if (state.pdfShare == null) return
        SharedReportFiles.purge(getApplication<Application>().cacheDir)
        state = state.withoutAppForPdf()
    }

    /** Shows one week, loading only the months it needs that are not loaded yet. */
    fun selectAttendanceWeek(weekStart: LocalDate) {
        val monday = scheduleWeekStart(weekStart)
        if (monday.year !in 2000..2200) return
        state = state.copy(attendanceWeekStart = monday)
        loadAttendanceMonths(force = false)
    }

    /** Reloads what Attendance shows from WordPress: the week's months, or the graph. */
    fun refreshAttendance() {
        if (state.attendanceGraphShown && state.canShowAttendanceGraph()) {
            loadAttendanceGraph(force = true)
        } else {
            loadAttendanceMonths(force = true)
        }
    }

    /** Shows the Graph side of Attendance, or the week's counts again. */
    fun showAttendanceGraph(show: Boolean) {
        if (show && !state.canShowAttendanceGraph()) return
        if (state.attendanceGraphShown != show) state = state.copy(attendanceGraphShown = show)
        if (show) loadAttendanceGraph(force = false)
    }

    fun selectAttendanceGraphView(view: AttendanceGraphView) {
        val graph = state.attendanceGraph
        if (graph.view == view) return
        // An error belonged to the other graph; one of this graph's own shows if it fails too.
        state = state.copy(attendanceGraph = graph.copy(view = view, error = null))
        loadAttendanceGraph(force = false)
    }

    /** Shows another service year; quick taps are read in one go once the running request answers. */
    fun selectAttendanceServiceYear(serviceYear: Int) {
        val graph = state.attendanceGraph
        val current = graph.currentServiceYear ?: return
        if (serviceYear !in attendanceServiceYearRange(current) || serviceYear == graph.selectedServiceYear) return
        state = state.copy(attendanceGraph = graph.copy(selectedServiceYear = serviceYear, error = null))
        loadAttendanceGraph(force = false)
    }

    /** Every meeting over the last 3, 6 or 12 months: cut from the loaded answer, never a request. */
    fun selectAttendanceRecentMonths(months: Int) {
        if (months !in ATTENDANCE_RECENT_MONTH_CHOICES) return
        state = state.copy(attendanceGraph = state.attendanceGraph.copy(recentMonths = months))
    }

    /**
     * Loads what the shown graph needs, one request at a time. A choice made
     * while a request runs is read when it answers, so quick taps never send
     * requests side by side. Its own loading flag and error, so the week's
     * counts and the app's banners are left alone.
     */
    private fun loadAttendanceGraph(force: Boolean) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!state.canShowAttendanceGraph()) return
        if (jobs.isActive(ViewModelJobSlot.ATTENDANCE_GRAPH)) {
            if (attendanceGraphDeviceId == session.deviceId) {
                // The running load reads the latest choice before it finishes.
                if (force) attendanceGraphReloadRequested = true
                return
            }
            jobs.cancel(ViewModelJobSlot.ATTENDANCE_GRAPH)
        }
        attendanceGraphDeviceId = session.deviceId
        attendanceGraphReloadRequested = force
        jobs.replace(ViewModelJobSlot.ATTENDANCE_GRAPH, viewModelScope.launch {
            while (true) {
                val reload = attendanceGraphReloadRequested
                val request = state.attendanceGraph.neededRequest(reload) ?: break
                attendanceGraphReloadRequested = false
                state = state.copy(
                    attendanceGraph = state.attendanceGraph.copy(loading = true, error = null, needsPluginUpdate = false),
                )
                val result = captureRequest {
                    when (request) {
                        is AttendanceGraphRequest.ServiceYear -> api.attendanceServiceYear(request.serviceYear)
                        AttendanceGraphRequest.Recent -> api.recentAttendance()
                    }
                }
                result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
                // Another phone connected meanwhile: nothing here is its.
                if (state.session?.deviceId != session.deviceId) return@launch
                // The screen lock went, or the phone may no longer read attendance: the graph was cleared.
                if (!state.canShowAttendanceGraph()) break
                val graph = state.attendanceGraph
                val failure = result.exceptionOrNull()
                if (failure != null) {
                    // A different year or graph was chosen meanwhile: read that one instead.
                    val wanted = graph.neededRequest(reload = false)
                    if (wanted != null && wanted != request) continue
                    attendanceGraphReloadRequested = false
                    state = state.copy(
                        attendanceGraph = graph.copy(
                            loading = false,
                            error = if (failure.isMissingRoute()) null else readable(failure),
                            needsPluginUpdate = failure.isMissingRoute(),
                        ),
                    )
                    return@launch
                }
                state = state.copy(
                    attendanceGraph = when (val answer = result.getOrNull()) {
                        is AttendanceServiceYear -> graph.withServiceYear(answer, reload)
                        is RecentAttendance -> graph.withRecent(answer, reload)
                        else -> graph
                    },
                )
            }
            attendanceGraphReloadRequested = false
            state = state.copy(attendanceGraph = state.attendanceGraph.copy(loading = false))
        })
    }

    private fun loadAttendanceMonths(force: Boolean) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        // A phone holding the scope reads its months as before, whatever its mode; an elder's
        // phone reads them on WordPress's word. The server decides either way.
        if (!hasCurrentScope(ATTENDANCE_READ_SCOPE) && !state.canOpenAttendance()) return
        if (state.attendanceSaving) return
        if (jobs.isActive(ViewModelJobSlot.ATTENDANCE_LOAD)) {
            // The running load reads the latest week before it finishes.
            if (force) attendanceReloadRequested = true
            return
        }
        attendanceReloadRequested = force
        jobs.replace(ViewModelJobSlot.ATTENDANCE_LOAD, viewModelScope.launch {
            state = state.copy(loading = true, error = null)
            val loadedThisRun = mutableSetOf<YearMonth>()
            while (true) {
                val week = attendanceWeek()
                val reload = attendanceReloadRequested
                val missing = attendanceMonthsForWeek(week).filter { month ->
                    month !in loadedThisRun &&
                        (reload || state.attendanceMonths[month].needsAttendanceRead(LocalDate.now()))
                }
                val month = missing.firstOrNull() ?: break
                val access = state.attendanceAccess()
                val result = captureRequest { api.attendance(month.monthValue, month.year) }
                result.exceptionOrNull()?.let { error ->
                    if (returnToPairingIfConnectionWasCleared(error)) return@launch
                    state = state.copy(loading = false, error = readable(error))
                    attendanceReloadRequested = false
                    return@launch
                }
                val loaded = result.getOrNull() ?: break
                // The access changed while WordPress answered: ask again for what this phone may see now.
                if (state.attendanceAccess() != access) {
                    if (state.canOpenAttendance()) continue else break
                }
                loadedThisRun += month
                state = state.withAttendanceMonth(month, loaded.copy(readOn = LocalDate.now()))
            }
            attendanceReloadRequested = false
            state = state.copy(loading = false)
        })
    }

    /** Keeps a meeting's card as the person has it now, until it is saved or discarded. */
    fun typeAttendance(card: EditableMeeting) {
        if (state.attendanceSaving || !hasAttendanceWriteScope(state)) return
        state = state.copy(attendanceTyped = state.attendanceTyped.withTyped(card))
    }

    /** Drops what was typed for a week, so its cards show what WordPress has. */
    fun discardAttendance(weekStart: LocalDate) {
        if (state.attendanceSaving) return
        state = state.copy(attendanceTyped = state.attendanceTyped.filterNot { it.meeting.weekStart == weekStart.toString() })
    }

    fun saveAttendance(meetings: List<AttendanceMeetingInput>) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasAttendanceWriteScope(state)) {
            state = state.copy(error = "This phone is no longer allowed to save attendance.")
            return
        }
        if (state.attendanceSaving || state.loading) return
        val week = attendanceWeek()
        val batches = attendanceWeekMeetings(state.attendanceMonths, week)
            ?.let { attendanceSaveBatches(meetings, it) }
            ?: run {
                state = state.copy(error = "Refresh attendance, then try saving again.")
                return
            }
        val access = state.attendanceAccess()
        state = state.copy(attendanceSaving = true, error = null, notice = null)
        viewModelScope.launch {
            for ((month, inputs) in batches) {
                val result = captureChange(AdminNumber.ATTENDANCE) { api.saveAttendance(month.monthValue, month.year, inputs) }
                result.exceptionOrNull()?.let { error ->
                    if (returnToPairingIfConnectionWasCleared(error)) return@launch
                    state = state.copy(attendanceSaving = false, error = readable(error))
                    // The other month of the week was saved before this one was refused, or nobody
                    // knows whether this one was.
                    if (state.adminOverview.outdated(AdminNumber.ATTENDANCE)) readAdminOverview()
                    return@launch
                }
                // An answer for the access of before is not what this phone may see now.
                result.getOrNull()?.takeIf { state.attendanceAccess() == access }?.let { saved ->
                    // The graphs counted the meetings as they were: read them again when shown.
                    state = state.withAttendanceSaved(inputs).withAttendanceMonth(month, saved.copy(readOn = LocalDate.now()))
                        .copy(attendanceGraph = state.attendanceGraph.afterAttendanceSaved())
                    // A graph answer on its way was made before this save: ask once more after it.
                    if (jobs.isActive(ViewModelJobSlot.ATTENDANCE_GRAPH)) attendanceGraphReloadRequested = true
                }
            }
            state = state.copy(attendanceSaving = false, notice = "Attendance saved.")
            readAdminOverview()
            if (state.attendanceStillToLoad(attendanceWeek(), LocalDate.now())) loadAttendanceMonths(force = false)
        }
    }

    /** Reads one year's Memorial, and opens its dialog once WordPress has answered. */
    fun openMemorial(year: Int) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!state.canOpenAttendance() || state.memorial != null) return
        state = state.copy(memorial = MemorialUiState(year), error = null)
        viewModelScope.launch {
            val result = captureRequest { api.memorialAttendance(year) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // Gone with the access it was asked for in the meantime.
            if (state.memorial?.let { it.year == year && it.attendance == null } != true) return@launch
            state = result.fold(
                onSuccess = { state.copy(memorial = MemorialUiState(year, it)) },
                onFailure = { state.copy(memorial = null, error = readable(it)) },
            )
        }
    }

    fun closeMemorial() {
        if (state.memorial?.saving != true) state = state.copy(memorial = null)
    }

    fun saveMemorial(counts: MemorialCounts) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val open = state.memorial ?: return
        val shown = open.attendance ?: return
        if (open.saving) return
        if (!hasAttendanceWriteScope(state)) {
            state = state.copy(memorial = open.copy(error = "This phone is no longer allowed to save attendance."))
            return
        }
        state = state.copy(memorial = open.copy(saving = true, error = null), error = null, notice = null)
        viewModelScope.launch {
            val result = captureRequest { api.saveMemorialAttendance(open.year, counts, shown.counts) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // Its access went meanwhile, and the dialog with it.
            val current = state.memorial ?: return@launch
            state = result.fold(
                onSuccess = { state.copy(memorial = null, notice = memorialSavedText(counts, it.counts)) },
                onFailure = { state.copy(memorial = current.copy(saving = false, error = readable(it))) },
            )
        }
    }

    /** Reads one family's contacts, read-only. WordPress audits each read. */
    fun openEmergencyContacts(family: EmergencyFamily) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(EMERGENCY_READ_SCOPE) || !family.hasRecord) return
        if (state.emergencyContacts?.let { it.family.id == family.id && it.loading } == true) return
        state = state.copy(emergencyContacts = EmergencyContactsUiState(family))
        viewModelScope.launch {
            val result = captureRequest { api.emergencyContacts(family.id) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            // Closed, or another family opened, in the meantime.
            val current = state.emergencyContacts?.takeIf { it.family.id == family.id } ?: return@launch
            state = state.copy(
                emergencyContacts = result.fold(
                    onSuccess = { current.copy(loading = false, contacts = it, error = null) },
                    onFailure = {
                        current.copy(
                            loading = false,
                            error = if (it.isMissingRoute()) EMERGENCY_CONTACTS_UPDATE_MESSAGE else readable(it),
                        )
                    },
                ),
            )
        }
    }

    fun closeEmergencyContacts() {
        state = state.copy(emergencyContacts = null)
    }

    fun dismissEmergencyManageMessage() {
        state = state.copy(emergencyManage = state.emergencyManage.copy(message = null, error = null))
    }

    private fun updateEmergencyManage(transform: (EmergencyManageUiState) -> EmergencyManageUiState) {
        state = state.copy(emergencyManage = transform(state.emergencyManage))
    }

    private fun ensureCanManageEmergency(): Boolean {
        val session = api.currentSession() ?: return false
        if (blockInsecureAdminAccess(session.mode)) return false
        if (!hasCurrentScope(EMERGENCY_READ_SCOPE) || state.emergency?.canManageEmergency != true) return false
        return true
    }

    /**
     * The publishers who can be members, read again each time a family is added or edited: somebody
     * may have joined or moved to another group since. Those read before show until then.
     */
    private fun loadEmergencyParticipants() {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.participantsLoading) return
        updateEmergencyManage { it.copy(participantsLoading = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.emergencyParticipants() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            updateEmergencyManage { st ->
                result.fold(
                    onSuccess = { st.copy(participants = it, participantsLoading = false) },
                    onFailure = { st.copy(participantsLoading = false, error = readable(it)) },
                )
            }
        }
    }

    fun openAddEmergencyFamily() {
        if (!ensureCanManageEmergency()) return
        updateEmergencyManage {
            it.copy(showFamilyEditor = true, editingExistingFamily = null, error = null, message = null)
        }
        loadEmergencyParticipants()
    }

    fun openEditEmergencyFamily() {
        if (!ensureCanManageEmergency()) return
        val active = state.emergencyManage.activeFamily ?: return
        updateEmergencyManage {
            it.copy(showFamilyEditor = true, editingExistingFamily = active, error = null, message = null)
        }
        loadEmergencyParticipants()
    }

    fun closeEmergencyFamilyEditor() {
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(showFamilyEditor = false, editingExistingFamily = null, error = null) }
    }

    fun saveEmergencyFamily(existingId: String?, request: EmergencyFamilyWriteRequest) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null, message = null) }
        viewModelScope.launch {
            val result = captureRequest {
                if (existingId == null) {
                    api.createEmergencyFamily(request)
                } else {
                    api.updateEmergencyFamily(existingId, request)
                }
            }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = { saved ->
                    updateEmergencyManage { st ->
                        st.copy(
                            busy = false,
                            showFamilyEditor = false,
                            editingExistingFamily = null,
                            activeFamily = if (st.activeFamilyId == saved.id) saved else st.activeFamily,
                            error = null,
                            message = if (existingId == null) "Created ${saved.name}." else "Updated ${saved.name}.",
                        )
                    }
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                    // Behind the editor, so that opening it again starts from what is saved now.
                    if (existingId != null && err.isStaleRow()) reloadEmergencyFamilyDetailInPlace(existingId)
                },
            )
        }
    }

    fun openManageEmergencyFamily(familyId: String) {
        if (!ensureCanManageEmergency()) return
        updateEmergencyManage {
            it.copy(
                activeFamilyId = familyId,
                activeFamily = null,
                familyLoading = true,
                createdInvite = null,
                error = null,
                message = null,
            )
        }
        viewModelScope.launch {
            val result = captureRequest { api.emergencyFamilyDetail(familyId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            updateEmergencyManage { st ->
                if (st.activeFamilyId != familyId) st
                else result.fold(
                    onSuccess = { st.copy(activeFamily = it, familyLoading = false, error = null) },
                    onFailure = { st.copy(familyLoading = false, error = readable(it)) },
                )
            }
        }
    }

    fun closeManageEmergencyFamily() {
        if (state.emergencyManage.busy) return
        updateEmergencyManage {
            it.copy(
                activeFamilyId = null,
                activeFamily = null,
                familyLoading = false,
                createdInvite = null,
                revealedRecord = null,
                showRecordEditor = false,
                error = null,
            )
        }
    }

    fun deleteEmergencyFamily(familyId: String) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.deleteEmergencyFamily(familyId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = {
                    updateEmergencyManage { st ->
                        st.copy(
                            busy = false,
                            activeFamilyId = null,
                            activeFamily = null,
                            createdInvite = null,
                            error = null,
                            message = "Family deleted.",
                        )
                    }
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                },
            )
        }
    }

    fun openEmergencyRecordEditor(recordId: String?) {
        if (!ensureCanManageEmergency()) return
        if (recordId == null) {
            updateEmergencyManage {
                it.copy(revealedRecord = null, showRecordEditor = true, error = null)
            }
            return
        }
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.revealEmergencyRecord(recordId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            updateEmergencyManage { st ->
                result.fold(
                    onSuccess = { st.copy(busy = false, revealedRecord = it, showRecordEditor = true, error = null) },
                    onFailure = { st.copy(busy = false, error = readable(it)) },
                )
            }
        }
    }

    fun closeEmergencyRecordEditor() {
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(showRecordEditor = false, revealedRecord = null, error = null) }
    }

    private suspend fun reloadEmergencyFamilyDetailInPlace(familyId: String) {
        val detailResult = captureRequest { api.emergencyFamilyDetail(familyId) }
        detailResult.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return }
        detailResult.fold(
            onSuccess = { detail ->
                updateEmergencyManage { st ->
                    if (st.activeFamilyId == familyId) st.copy(activeFamily = detail) else st
                }
            },
            onFailure = { err ->
                updateEmergencyManage { st ->
                    if (st.activeFamilyId == familyId) st.copy(error = readable(err)) else st
                }
            },
        )
    }

    fun saveEmergencyRecord(familyId: String, payload: PublisherEmergencyPayload) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        // The family can have saved newer details itself since; WordPress then refuses this.
        val version = state.emergencyManage.openedRecordVersion()
        updateEmergencyManage { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.upsertEmergencyRecord(familyId, payload, version) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = {
                    updateEmergencyManage {
                        it.copy(busy = false, showRecordEditor = false, revealedRecord = null, error = null, message = "Saved emergency record.")
                    }
                    reloadEmergencyFamilyDetailInPlace(familyId)
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                    // Behind the editor, so that opening it again starts from what is saved now.
                    if (err.isStaleRow()) reloadEmergencyFamilyDetailInPlace(familyId)
                },
            )
        }
    }

    fun deleteEmergencyRecord(recordId: String, familyId: String) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.deleteEmergencyRecord(recordId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = {
                    updateEmergencyManage { it.copy(busy = false, error = null, message = "Deleted emergency record.") }
                    reloadEmergencyFamilyDetailInPlace(familyId)
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                },
            )
        }
    }

    fun createEmergencyInvite(familyId: String, label: String, expiresAt: String?, maxUses: Int) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null, createdInvite = null) }
        viewModelScope.launch {
            val result = captureRequest { api.createEmergencyInvite(familyId, label, expiresAt, maxUses) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = { created ->
                    updateEmergencyManage { it.copy(busy = false, createdInvite = created, error = null, message = "Invite created.") }
                    reloadEmergencyFamilyDetailInPlace(familyId)
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                },
            )
        }
    }

    fun revokeEmergencyInvite(inviteId: String, familyId: String) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.revokeEmergencyInvite(inviteId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = {
                    updateEmergencyManage { st ->
                        st.copy(
                            busy = false,
                            // The link just shown no longer works once its invite is revoked.
                            createdInvite = st.createdInvite?.takeIf { it.id != inviteId },
                            error = null,
                            message = "Invite revoked.",
                        )
                    }
                    reloadEmergencyFamilyDetailInPlace(familyId)
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                },
            )
        }
    }

    fun loadEmergencyDeletionRequests() {
        if (!ensureCanManageEmergency()) return
        updateEmergencyManage { it.copy(deletionRequestsLoading = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.emergencyDeletionRequests() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            updateEmergencyManage { st ->
                result.fold(
                    onSuccess = { st.copy(deletionRequests = it, deletionRequestsLoading = false, error = null) },
                    onFailure = { st.copy(deletionRequestsLoading = false, error = readable(it)) },
                )
            }
        }
    }

    /** The deletion request being read for its dialog; null once it is shown or closed. */
    private var pendingEmergencyDeletionRequestId: String? = null

    fun openEmergencyDeletionRequest(requestId: String) {
        if (!ensureCanManageEmergency()) return
        pendingEmergencyDeletionRequestId = requestId
        updateEmergencyManage { it.copy(deletionRequestLoading = true, activeDeletionRequest = null, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.revealEmergencyDeletionRequest(requestId) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            // Closed, or another request opened, while this one was read: do not show it.
            if (pendingEmergencyDeletionRequestId != requestId) return@launch
            pendingEmergencyDeletionRequestId = null
            updateEmergencyManage { st ->
                result.fold(
                    onSuccess = { st.copy(deletionRequestLoading = false, activeDeletionRequest = it, error = null) },
                    onFailure = { st.copy(deletionRequestLoading = false, error = readable(it)) },
                )
            }
        }
    }

    fun closeEmergencyDeletionRequest() {
        if (state.emergencyManage.busy) return
        pendingEmergencyDeletionRequestId = null
        updateEmergencyManage { it.copy(activeDeletionRequest = null, deletionRequestLoading = false, error = null) }
    }

    fun resolveEmergencyDeletionRequest(requestId: String, deleteRecord: Boolean) {
        if (!ensureCanManageEmergency()) return
        if (state.emergencyManage.busy) return
        updateEmergencyManage { it.copy(busy = true, error = null) }
        viewModelScope.launch {
            val result = captureRequest { api.resolveEmergencyDeletionRequest(requestId, deleteRecord) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            result.fold(
                onSuccess = {
                    updateEmergencyManage {
                        it.copy(
                            busy = false,
                            activeDeletionRequest = null,
                            error = null,
                            message = if (deleteRecord) "Resolved request and deleted record." else "Resolved request and kept record.",
                        )
                    }
                    loadEmergencyDeletionRequests()
                    refresh()
                },
                onFailure = { err ->
                    updateEmergencyManage { it.copy(busy = false, error = readable(err)) }
                },
            )
        }
    }

    /**
     * More > Emergency info, or the Overview's card: opens the family's record over the screen the
     * person is on and reads it (it is never part of a refresh).
     */
    fun openSelfEmergencyInfo() {
        if (state.selfEmergency != null) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        state = state.copy(selfEmergency = SelfEmergencyUiState(overOverview = !state.moreOpen))
        loadSelfEmergencyInfo()
    }

    /** Closes it; the record is kept only while it is open. */
    fun closeSelfEmergencyInfo() {
        if (state.selfEmergency?.saving == true) return
        selfEmergencyGeneration += 1
        state = state.copy(selfEmergency = null)
    }

    /** Reads the family's open record again (its Refresh and Try again). */
    fun loadSelfEmergencyInfo() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        // Only while it is open.
        val current = state.selfEmergency ?: return
        // A save in progress reads the record itself when it ends.
        if (current.saving) return
        val generation = ++selfEmergencyGeneration
        state = state.copy(selfEmergency = current.copy(loading = true, loadError = null))
        viewModelScope.launch {
            val result = captureRequest { api.selfEmergencyInfo() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (generation != selfEmergencyGeneration) return@launch
            val latest = state.selfEmergency ?: return@launch
            state = state.copy(selfEmergency = selfEmergencyAfterLoad(latest, result, ::readable))
        }
    }

    fun submitSelfEmergencyInfo(payload: PublisherEmergencyPayload) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        val current = state.selfEmergency ?: return
        // Only a record read successfully, that this phone may change, is ever saved over.
        val info = current.info
        if (info?.canEdit != true || current.needsUpdate || current.saving) return
        val generation = ++selfEmergencyGeneration
        val sent = current.sent + payload
        state = state.copy(selfEmergency = current.copy(saving = true, saveError = null, message = null, sent = sent))
        viewModelScope.launch {
            val change = changeSelfEmergency(
                shown = info,
                send = { version -> captureRequest { api.submitSelfEmergencyInfo(payload, version) } },
                read = { captureRequest { api.selfEmergencyInfo() } },
                stillOpen = { generation == selfEmergencyGeneration },
                sent = sent,
            )
            val saved = change.result
            val failure = saved.exceptionOrNull()
            (change.reread?.exceptionOrNull() ?: failure)?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (generation != selfEmergencyGeneration) return@launch
            val latest = state.selfEmergency ?: return@launch
            val afterSave = latest.copy(
                saving = false,
                saveError = failure?.let { change.refusal(info, SELF_EMERGENCY_CHANGED_MESSAGE, ::readable) },
                message = SELF_EMERGENCY_SAVED_MESSAGE.takeIf { failure == null },
                savedCount = if (failure == null) latest.savedCount + 1 else latest.savedCount,
            )
            // A save answers with the record as saved, in the GET's shape.
            val answer = if (failure == null) saved else change.reread
            state = state.withSavedHouseholdEmergency(
                answer?.let { selfEmergencyAfterLoad(afterSave, it, ::readable) } ?: afterSave,
            )
            if (failure == null) emergencyInfoAnswered()
        }
    }

    /**
     * The family has saved or confirmed its record, so the Overview's card goes at once, and the
     * bell and the notification once the Inbox has been read again: a read of its own, which can
     * fail without a word here.
     */
    private fun emergencyInfoAnswered() {
        emergencyInfoAnswers += 1
        state = state.copy(profile = state.profile?.copy(emergencyInfoRequest = null))
        rereadInboxWithRequests()
    }

    /** "Still up to date": the record is right as it is, which answers the congregation's request too. */
    fun confirmSelfEmergencyInfo() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        val current = state.selfEmergency ?: return
        val info = current.info ?: return
        val shownVersion = info.updatedAt ?: return
        if (!info.canEdit || !info.hasRecord || current.needsUpdate || current.saving) return
        val generation = ++selfEmergencyGeneration
        state = state.copy(selfEmergency = current.copy(saving = true, saveError = null, message = null))
        viewModelScope.launch {
            val change = changeSelfEmergency(
                shown = info,
                send = { version -> captureRequest { api.confirmSelfEmergencyInfo(version ?: shownVersion) } },
                read = { captureRequest { api.selfEmergencyInfo() } },
                stillOpen = { generation == selfEmergencyGeneration },
            )
            val confirmed = change.result
            (change.reread?.exceptionOrNull() ?: confirmed.exceptionOrNull())
                ?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (generation != selfEmergencyGeneration) return@launch
            val latest = state.selfEmergency ?: return@launch
            val refusal = change.refusal(info, SELF_EMERGENCY_CONFIRM_CHANGED_MESSAGE, ::readable)
            val answered = latest.afterConfirm(confirmed.getOrNull(), refusal)
            state = state.withSavedHouseholdEmergency(
                change.reread?.let { selfEmergencyAfterLoad(answered, it, ::readable) } ?: answered,
            )
            if (confirmed.isSuccess) emergencyInfoAnswered()
        }
    }

    /** As the form opens or closes: it starts from the record again, so what it sent before is no part of it. */
    fun dismissSelfEmergencyMessage() {
        state = state.copy(selfEmergency = state.selfEmergency?.copy(message = null, saveError = null, sent = emptyList()))
    }

    /** The Overview's report shortcut: the Field service page, on this phone's own report. */
    fun openSelfReports() {
        selectTab(AppTab.FIELD_SERVICE)
        if (state.tab == AppTab.FIELD_SERVICE) loadSelfReports()
    }

    // ---- Pioneer hours (a regular or auxiliary pioneer's own day-by-day log) ---------

    /**
     * Read this month's total for the Field service goal card: once each time the page opens, is
     * refreshed or comes back to the front, and never unless GET /me says the publisher is a
     * regular pioneer or has auxiliary pioneer months. Only the month's total is kept from the answer.
     */
    private fun loadPioneerHoursSummary() {
        if (!state.canUsePioneerHours()) {
            // No longer a pioneer's phone: what an earlier read brought goes too.
            if (state.pioneerHoursSummary != null) state = state.copy(pioneerHoursSummary = null)
            return
        }
        // The open Pioneer hours screen reads the log itself, and its answers reach the card too.
        if (state.pioneerHours != null) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        loadPioneerHours(session, serviceYear = null)
    }

    /** Open the Pioneer hours screen on the current service year. */
    fun openPioneerHours() {
        if (!state.canUsePioneerHours()) return
        val current = state.pioneerHours
        if (current?.loading == true || current?.saving == true) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(pioneerHours = PioneerHoursUiState(loading = true))
        loadPioneerHours(session, serviceYear = null)
    }

    fun closePioneerHours() {
        if (state.pioneerHours?.saving == true) return
        // A read still on its way belongs to the screen being closed, not to one opened after it.
        pioneerHoursGeneration += 1
        state = state.copy(pioneerHours = null)
    }

    fun dismissPioneerHoursResult() {
        val current = state.pioneerHours ?: return
        if (current.saving) return
        state = state.copy(pioneerHours = current.copy(saved = null, saveError = null))
    }

    /**
     * Back in the app with Pioneer hours open: the shown service year is read again, so the
     * congregation's date (the last day that can be entered, and the day a new entry starts
     * on) and the two service years are current after a night or a 1 September.
     */
    private fun refreshOpenPioneerHours() {
        val current = state.pioneerHours ?: return
        if (current.needsUpdate || current.notEligible) return
        reloadPioneerHours()
    }

    /** Read the shown service year again: after a failed load, or back in the app. */
    fun reloadPioneerHours() {
        val current = state.pioneerHours ?: return
        if (current.loading || current.saving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(pioneerHours = current.copy(loading = true, error = null))
        loadPioneerHours(session, current.requestedYear)
    }

    /** Show this service year or the last one: the two WordPress keeps. */
    fun selectPioneerServiceYear(serviceYear: Int) {
        val current = state.pioneerHours ?: return
        if (current.loading || current.saving) return
        val shown = current.year ?: return
        if (serviceYear == shown.serviceYear || serviceYear !in shown.serviceYears) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(
            pioneerHours = current.copy(requestedYear = serviceYear, loading = true, error = null, saved = null, saveError = null),
        )
        loadPioneerHours(session, serviceYear)
    }

    private fun loadPioneerHours(session: MobileSession, serviceYear: Int?) {
        val generation = ++pioneerHoursGeneration
        val summaryRequest = pioneerSummaryAnswers.next()
        // Only as GET /me said: an auxiliary pioneer's months are asked for, a regular pioneer's request is unchanged.
        val auxiliary = state.asksAuxiliaryPioneerHours()
        val totals = state.asksPioneerHoursTotals()
        viewModelScope.launch {
            try {
                // Null: an answer for an earlier connection, or for a phone that lost its lock, goes no further.
                val result = readPioneerHours(session, serviceYear, auxiliary, totals) ?: return@launch
                // The goal card takes the answer whether or not the screen was opened or closed
                // meanwhile: it is this connection's log either way, unless something newer is shown.
                if (pioneerSummaryAnswers.accepts(summaryRequest, success = result.isSuccess)) {
                    val summary = pioneerHoursSummaryAfterLoad(
                        state.pioneerHoursSummary,
                        result,
                        currentYearAsked = serviceYear == null,
                    )
                    val notEligible = (result.isSuccess && result.getOrNull() == null) ||
                        result.exceptionOrNull()?.refusesPioneerHours() == true
                    state = state.copy(pioneerHoursSummary = summary).withoutPioneerHoursEntryIf(notEligible)
                }
                // Closed, or opened again, meanwhile: this answer is not that screen's.
                if (generation != pioneerHoursGeneration) return@launch
                val current = state.pioneerHours ?: return@launch
                val after = pioneerHoursAfterLoad(current, result, ::readable)
                state = state.copy(pioneerHours = after).withoutPioneerHoursEntryIf(after.notEligible)
            } finally {
                // However it ended: the card is no longer waiting for this read.
                pioneerSummaryAnswers.answered()
            }
        }
    }

    /**
     * The one request for the log. "No log" for a request sent as a regular pioneer's is not
     * believed at once: he may have become an auxiliary or special pioneer or a field missionary
     * since GET /me was read, so GET /me is read again, and only if it now says
     * pioneerHoursAuxiliary or pioneerHoursTotals is the log asked for with that parameter. Null when the answer is no longer this connection's.
     */
    private suspend fun readPioneerHours(
        session: MobileSession,
        serviceYear: Int?,
        auxiliary: Boolean,
        totals: Boolean,
    ): Result<PioneerHoursYear?>? {
        val result = captureRequest { api.pioneerHours(serviceYear, auxiliary, totals) }
        result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return null }
        if (answerArrivedTooLate(session)) return null
        if (!pioneerHoursNeedFreshProfile(auxiliary || totals, result)) return result
        val fresh = captureRequest { api.profile() }
        fresh.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return null }
        if (answerArrivedTooLate(session)) return null
        // Still "no log" unless GET /me itself names him one of the others who keep one now.
        val auxiliaryNow = fresh.getOrNull()?.asksAuxiliaryPioneerHours() == true
        val totalsNow = fresh.getOrNull()?.asksPioneerHoursTotals() == true
        if (!auxiliaryNow && !totalsNow) return result
        state = state.copy(
            profile = state.profile?.copy(
                pioneerHours = false,
                pioneerHoursAuxiliary = auxiliaryNow,
                pioneerHoursTotals = totalsNow,
            ),
        )
        return readPioneerHours(session, serviceYear, auxiliaryNow, totalsNow)
    }

    /** Save one day's hours. A day has one entry, so saving it again replaces it. */
    fun savePioneerHours(input: PioneerHoursInput) {
        changePioneerHours("Hours saved for ${pioneerDayLabel(input.date)}.", creditKind = input.creditKind) {
            api.savePioneerHours(input)
        }
    }

    /** Remove one day's hours. */
    fun deletePioneerHours(date: LocalDate) {
        changePioneerHours("Hours removed for ${pioneerDayLabel(date)}.") { api.deletePioneerHours(date) }
    }

    /**
     * Choose 30 or 15 hours as an auxiliary pioneer's goal for a month he is approved for. It is
     * sent like a day: one change at a time, for the connection and the open screen it was
     * tapped on, with the buttons waiting meanwhile and a refusal said on the screen.
     */
    fun savePioneerHoursGoal(year: Int, month: Int, goalHours: Int) {
        val shown = state.pioneerHours?.year ?: return
        if (!shown.canChooseMonthGoal(year, month, goalHours)) return
        changePioneerHours("Goal set to $goalHours hours for ${auxiliaryMonthLabel(month, year)}.") {
            api.savePioneerHoursGoal(year, month, goalHours)
        }
    }

    /**
     * The person's own log for one month, read only when he taps "Use my pioneer log". Null when
     * WordPress keeps no log for that month. Nothing of it is kept beyond the report form.
     */
    suspend fun loadPioneerHoursForReport(year: Int, month: Int): Result<PioneerLogPrefill?> {
        val session = api.currentSession()
        if (!state.canUsePioneerHours() || session == null || adminAccess.blocksOnceAsked(session.mode)) {
            return Result.failure(IllegalStateException(PIONEER_HOURS_NOT_ELIGIBLE_MESSAGE))
        }
        val result = captureRequest {
            api.pioneerHours(
                pioneerServiceYearForMonth(year, month),
                auxiliary = state.asksAuxiliaryPioneerHours(),
                totals = state.asksPioneerHoursTotals(),
            )
        }
        result.exceptionOrNull()?.let { error ->
            returnToPairingIfConnectionWasCleared(error)
            return Result.failure(IllegalStateException(readable(error)))
        }
        if (answerArrivedTooLate(session)) return Result.success(null)
        return Result.success(result.getOrNull()?.let { pioneerLogPrefill(it, year, month) })
    }

    /** Move the month's left-over minutes to the 1st of the next month. */
    suspend fun carryForwardPioneerHoursForReport(year: Int, month: Int): Result<PioneerHoursCarryForward> {
        val session = api.currentSession()
        if (!state.canUsePioneerHours() || session == null || adminAccess.blocksOnceAsked(session.mode)) {
            return Result.failure(IllegalStateException(PIONEER_HOURS_NOT_ELIGIBLE_MESSAGE))
        }
        // With a box for credit hours on the report, credit time is no part of what is left over.
        val separateCredit = state.selfReports?.overview?.people?.firstOrNull { it.isSelf }?.reportsCredit == true
        val result = captureRequest { api.carryForwardPioneerHours(year, month, separateCredit) }
        result.exceptionOrNull()?.let { error ->
            returnToPairingIfConnectionWasCleared(error)
            // WordPress older than the carry-forward route says to update, not "not found".
            val message = if (error.isMissingRoute()) PIONEER_HOURS_UPDATE_MESSAGE else readable(error)
            return Result.failure(IllegalStateException(message))
        }
        if (!answerArrivedTooLate(session)) {
            // Two months changed: the goal card and an open Pioneer hours screen read the log again.
            pioneerSummaryAnswers.changed()
            loadPioneerHoursSummary()
            reloadPioneerHours()
        }
        return result
    }

    private fun changePioneerHours(done: String, creditKind: String? = null, request: suspend () -> PioneerHoursChange) {
        val current = state.pioneerHours ?: return
        if (!current.canChange) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(pioneerHours = current.copy(saving = true, saveError = null, saved = null))
        viewModelScope.launch {
            val result = captureRequest { request() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val open = state.pioneerHours ?: return@launch
            val after = pioneerHoursAfterChange(open, result, done, creditKind, ::readable)
            if (result.isSuccess) pioneerSummaryAnswers.changed()
            val summary = pioneerHoursSummaryAfterChange(state.pioneerHoursSummary, result, after)
            state = state.copy(pioneerHours = after, pioneerHoursSummary = summary)
                .withoutPioneerHoursEntryIf(after.notEligible)
            // Another device filled the month, or the month or the publisher's standing changed:
            // WordPress's sentence stays, and the screen shows the log as it now is.
            if (result.exceptionOrNull().pioneerHoursAreStale()) reloadPioneerHours()
            // The last day of an auxiliary pioneer's last month went: WordPress says whether a log is left.
            if (result.isSuccess && after.hasNoMonthLeft()) reloadCurrentPioneerHours()
        }
    }

    /** Read the log again from the service year WordPress opens it on, when the shown one may be gone. */
    private fun reloadCurrentPioneerHours() {
        val current = state.pioneerHours ?: return
        if (current.loading || current.saving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(pioneerHours = current.copy(requestedYear = null, loading = true, error = null))
        loadPioneerHours(session, serviceYear = null)
    }

    /** WordPress said the publisher has no pioneer hours (any more): the entry point goes until GET /me says otherwise. */
    private fun AppUiState.withoutPioneerHoursEntryIf(notEligible: Boolean): AppUiState =
        if (notEligible) {
            copy(
                profile = profile?.copy(pioneerHours = false, pioneerHoursAuxiliary = false, pioneerHoursTotals = false),
                pioneerHoursSummary = null,
            )
        } else {
            this
        }

    // ---- Application for auxiliary pioneer service (Field service page) --------------

    /** Read whether this phone's publisher may apply, and the applications he sent. */
    private fun loadAuxiliaryPioneerForm() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        val current = state.auxiliaryPioneer ?: AuxiliaryPioneerUiState()
        // One read or send at a time.
        if (current.loading || current.saving) return
        state = state.copy(auxiliaryPioneer = current.copy(loading = true))
        viewModelScope.launch {
            val result = captureRequest { api.auxiliaryPioneerForm() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val shown = state.auxiliaryPioneer ?: return@launch
            state = state.copy(auxiliaryPioneer = auxiliaryPioneerAfterLoad(shown, result))
        }
    }

    /** Send the application for one month. The form's declaration was ticked. */
    fun applyAuxiliaryPioneer(year: Int, month: Int, continuous: Boolean) {
        changeAuxiliaryPioneer(AUXILIARY_PIONEER_SENT_NOTICE) { api.applyAuxiliaryPioneer(year, month, continuous) }
    }

    /** Take back an application that is still waiting for approval. */
    fun withdrawAuxiliaryPioneer(applicationId: String) {
        val open = state.auxiliaryPioneer?.form?.applications?.any { it.id == applicationId && it.status == "open" }
        if (open != true) return
        changeAuxiliaryPioneer(AUXILIARY_PIONEER_WITHDRAWN_NOTICE) { api.withdrawAuxiliaryPioneer(applicationId) }
    }

    private fun changeAuxiliaryPioneer(done: String, request: suspend () -> AuxiliaryPioneerForm) {
        val current = state.auxiliaryPioneer ?: return
        if (current.saving || current.loading) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        state = state.copy(auxiliaryPioneer = current.copy(saving = true, saveError = null, message = null))
        viewModelScope.launch {
            val result = captureChange(AdminNumber.APPLICATIONS) { request() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // One more waits, or one fewer, on a phone that answers them as well.
            if (result.isSuccess) readOutdatedNumbers()
            val shown = state.auxiliaryPioneer ?: return@launch
            state = state.copy(auxiliaryPioneer = auxiliaryPioneerAfterChange(shown, result, done, ::readable))
            // Answered or changed meanwhile: show what WordPress holds now, under the refusal.
            if (result.exceptionOrNull().auxiliaryPioneerFormIsStale()) loadAuxiliaryPioneerForm()
        }
    }

    fun dismissAuxiliaryPioneerMessage() {
        val current = state.auxiliaryPioneer ?: return
        if (current.saving) return
        state = state.copy(auxiliaryPioneer = current.copy(message = null, saveError = null))
    }

    // ---- More > Requests: auxiliary pioneer applications ----------------------------

    /** The applications waiting for an answer and those answered lately, on a phone that answers them. */
    fun refreshAuxiliaryApplications() = loadAuxiliaryApplications(keepError = false)

    /**
     * [keepError] is for the read that follows a refused answer: what WordPress said (someone
     * else answered first, the application was withdrawn) stays above the lists as they now are.
     */
    private fun loadAuxiliaryApplications(keepError: Boolean) {
        val session = api.currentSession() ?: return
        if (!state.canDecideAuxiliaryPioneer()) return
        if (blockInsecureAdminAccess(session.mode)) return
        val shown = state.auxiliaryApplications ?: AuxiliaryApplicationsUiState()
        if (shown.loading || shown.saving) return
        state = state.copy(auxiliaryApplications = shown.copy(loading = true, error = shown.error.takeIf { keepError }))
        val sent = state.adminOverview.changes
        viewModelScope.launch {
            val result = captureRequest { api.auxiliaryPioneerApplications() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.auxiliaryApplications ?: return@launch
            state = state.withAuxiliaryApplications(
                auxiliaryApplicationsAfterLoad(current, result, keepError = keepError, describe = ::readable),
            )
            if (result.isSuccess) state = state.withNumbersRead(AdminNumber.APPLICATIONS, sent = sent)
        }
    }

    /** Approve an application, or answer that it is not approved. */
    fun decideAuxiliaryPioneer(applicationId: String, approve: Boolean) {
        val shown = state.auxiliaryApplications ?: return
        if (!shown.canDecide) return
        val asked = shown.applications?.open?.firstOrNull { it.id == applicationId } ?: return
        // Another approver answers one's own application; WordPress refuses it too.
        if (asked.own) return
        val session = api.currentSession() ?: return
        if (!state.canDecideAuxiliaryPioneer()) return
        if (blockInsecureAdminAccess(session.mode)) return
        state = state.copy(auxiliaryApplications = shown.copy(saving = true, error = null, message = null))
        viewModelScope.launch {
            val result = captureChange(AdminNumber.APPLICATIONS) { api.decideAuxiliaryPioneer(applicationId, approve) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val current = state.auxiliaryApplications ?: return@launch
            state = state.withAuxiliaryApplications(
                auxiliaryApplicationsAfterDecision(current, asked, approve, result, ::readable),
            )
            if (result.isSuccess) state = state.withNumbersRead(AdminNumber.APPLICATIONS)
            // Answered by someone else, withdrawn, or no longer this account's to answer: show
            // what is current, under what WordPress said.
            if (result.exceptionOrNull().auxiliaryApplicationsAreStale()) loadAuxiliaryApplications(keepError = true)
        }
    }


    fun openSelfReportEditor(key: String, initialDraft: SelfReportDraftState) {
        val current = state.selfReports ?: return
        state = state.copy(selfReports = current.withOpenedEditor(key, initialDraft))
    }

    fun updateSelfReportDraft(key: String, draft: SelfReportDraftState) {
        val current = state.selfReports ?: return
        state = state.copy(selfReports = current.withUpdatedDraft(key, draft))
    }

    /** Changes the open draft as it is at this moment; see [withTransformedDraft]. */
    fun transformSelfReportDraft(key: String, change: (SelfReportDraftState) -> SelfReportDraftState) {
        val current = state.selfReports ?: return
        state = state.copy(selfReports = current.withTransformedDraft(key, change))
    }

    fun cancelSelfReportEditor() {
        val current = state.selfReports ?: return
        state = state.copy(selfReports = current.withCancelledEditor())
    }

    private fun loadSelfReports() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) return
        val current = state.selfReports
        // One load or send at a time.
        if (current?.saving == true || current?.loading == true) return
        state = state.copy(
            selfReports = SelfReportUiState(
                overview = current?.overview,
                sentCount = current?.sentCount ?: 0,
                editingKey = current?.editingKey,
                drafts = current?.drafts.orEmpty(),
            ),
        )
        viewModelScope.launch {
            val result = captureRequest { api.selfReports() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            val current = state.selfReports ?: return@launch
            state = state.copy(
                selfReports = result.fold(
                    onSuccess = {
                        current.withLoadedOverview(it).copy(loading = false, error = null)
                    },
                    onFailure = { current.copy(loading = false, error = selfReportError(it)) },
                ),
            )
            result.getOrNull()?.let { overview ->
                withContext(Dispatchers.IO) {
                    notificationCoordinator.syncReportReminderOverview(overview, loadedFor = session.deviceId)
                }
            }
        }
    }

    fun submitSelfReport(input: SelfReportInput) {
        val current = state.selfReports ?: return
        if (current.saving) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(ASSIGNMENTS_SELF_SCOPE)) {
            state = state.copy(selfReports = current.copy(error = "This phone is no longer allowed to send reports."))
            return
        }
        state = state.copy(selfReports = current.copy(saving = true, error = null, message = null))
        val submittedKey = selfReportDraftKey(input.participantId, input.year, input.month)
        viewModelScope.launch {
            val result = captureChange(AdminNumber.REPORTS) { api.submitSelfReport(input) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            val latest = state.selfReports ?: return@launch
            state = state.copy(
                selfReports = result.fold(
                    onSuccess = {
                        latest.withSubmittedDraftCleared(submittedKey).withLoadedOverview(it).copy(
                            saving = false,
                            message = "Report for ${selfReportMonthLabel(input.month, input.year)} sent.",
                            sentCount = latest.sentCount + 1,
                        )
                    },
                    onFailure = { latest.copy(saving = false, error = selfReportError(it)) },
                ),
            )
            result.getOrNull()?.let { overview ->
                withContext(Dispatchers.IO) {
                    notificationCoordinator.syncReportReminderOverview(overview, loadedFor = session.deviceId)
                }
            }
            // The sender's own report, or one sent for his family, is in the group's month too, on
            // a group leader's phone and an administrator's alike: it is read again so that row
            // shows what was sent (after a read or save under way). On an administrator phone not
            // while reports typed there are unsaved: a read would start that page afresh, and
            // Save reads it again.
            if (result.isSuccess && state.groupMonthReadAfterOwnReport()) refreshGroupFieldService()
            // It is one more of the reports that are in, on an administrator's Overview; without an
            // answer it may be.
            if (state.adminOverview.outdated(AdminNumber.REPORTS)) readAdminOverview()
        }
    }

    private fun selfReportError(error: Throwable): String =
        if (error.isMissingRoute()) SELF_REPORT_UPDATE_MESSAGE else readable(error)

    fun openTerritoryDialog(dialog: TerritoryDialog) {
        if (state.territoryActionSaving) return
        state = state.copy(territoryDialog = TerritoryDialogUiState(dialog = dialog))
    }

    fun closeTerritoryDialog() {
        if (state.territoryActionSaving || state.territoryDialog?.saving == true) return
        if (state.territoryDialog != null) {
            state = state.copy(territoryDialog = null)
        }
    }

    fun clearTerritoryDialogError() {
        val current = state.territoryDialog ?: return
        if (current.error != null) {
            state = state.copy(territoryDialog = current.copy(error = null))
        }
    }

    private fun failTerritoryWrite(message: String) {
        state = state.withFailedTerritoryWrite(message)
    }

    fun requestTerritoryCard(input: TerritoryRequestInput) {
        territoryAdminWrite(
            scope = TERRITORY_REQUEST_SCOPE,
            deniedMessage = "This phone is no longer allowed to request territory cards.",
            execute = { captureChange(AdminNumber.CARD_REQUESTS) { api.requestTerritory(input) } },
            notice = { created ->
                if (created.territoryNumber != null) {
                    "Requested territory ${created.territoryNumber}. A territory manager will review it."
                } else {
                    "Requested a territory card. A territory manager will review it."
                }
            },
        )
    }

    fun completeTerritoryCard(territoryId: String, dateCompleted: String?) {
        territoryAdminWrite(
            scope = TERRITORY_COMPLETE_SCOPE,
            deniedMessage = "This phone is no longer allowed to complete territory cards.",
            execute = {
                captureRequest {
                    api.completeTerritory(TerritoryCompletionInput(territoryId, dateCompleted))
                }
            },
            onSuccess = { disposeTerritoryDetail(cancelRequest = true) },
            notice = { completed -> "Territory marked complete on ${completed.dateCompleted}." },
        )
    }

    /**
     * Approve [request]. On a territory servant's phone this goes through the servant's own
     * route, which also takes the card chosen for a request that names none ([territoryId]).
     */
    fun approveTerritoryRequest(
        request: TerritoryRequest,
        assigneeType: String,
        circuitOverseerName: String?,
        dateAssigned: String?,
        territoryId: String? = null,
        participantId: String? = null,
    ) {
        if (state.isTerritoryServant()) {
            val chosen = if (request.territoryId == null) territoryId else null
            if (request.territoryId == null && chosen == null) {
                val message = if (request.participantId != null) {
                    "Choose a free card before approving the request."
                } else {
                    "Choose a free card for this group before approving the request."
                }
                failTerritoryWrite(message)
                return
            }
            territoryServantWrite(
                request = {
                    api.approveTerritoryRequestAsServant(
                        TerritoryServantApprovalInput(
                            requestId = request.id,
                            assigneeType = assigneeType,
                            circuitOverseerName = circuitOverseerName,
                            dateAssigned = dateAssigned,
                            territoryId = chosen,
                            participantId = participantId,
                        ),
                    )
                },
                notice = { "Approved: the card was given out." },
            )
            return
        }
        territoryAdminWrite(
            scope = TERRITORY_MANAGE_SCOPE,
            deniedMessage = "This phone is no longer allowed to approve territory requests.",
            preCheckError = if (request.territoryId == null) {
                "Choose a specific card in WordPress before approving this request."
            } else {
                null
            },
            execute = { captureChange(AdminNumber.CARD_REQUESTS) {
                api.approveTerritoryRequest(
                    TerritoryApprovalInput(
                        requestId = request.id,
                        assigneeType = assigneeType,
                        circuitOverseerName = circuitOverseerName,
                        dateAssigned = dateAssigned,
                    ),
                )
            } },
            notice = { "Approved: territory card assigned." },
        )
    }

    fun declineTerritoryRequest(requestId: String) {
        if (state.isTerritoryServant()) {
            territoryServantWrite(
                request = { api.declineTerritoryRequestAsServant(requestId) },
                notice = { "The territory request was declined." },
            )
            return
        }
        territoryAdminWrite(
            scope = TERRITORY_MANAGE_SCOPE,
            deniedMessage = "This phone is no longer allowed to decline territory requests.",
            execute = { captureChange(AdminNumber.CARD_REQUESTS) { api.declineTerritoryRequest(requestId) } },
            notice = { "The territory request was declined." },
        )
    }

    private fun <T> territoryAdminWrite(
        scope: String,
        deniedMessage: String,
        preCheckError: String? = null,
        execute: suspend () -> Result<T>,
        onSuccess: () -> Unit = {},
        notice: (T) -> String,
    ) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(scope)) {
            state = state.copy(
                territoryDialog = null,
                error = deniedMessage,
            )
            return
        }
        if (preCheckError != null) {
            failTerritoryWrite(preCheckError)
            return
        }
        if (state.territoryActionSaving) return
        viewModelScope.launch {
            state = state.copy(
                territoryActionSaving = true,
                territoryDialog = state.territoryDialog?.copy(saving = true, error = null),
                error = null,
                notice = null,
            )
            val result = execute()
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            val value = result.getOrNull()
            if (result.isSuccess && value != null) {
                onSuccess()
                state = state.copy(
                    territoryActionSaving = false,
                    territoryDialog = null,
                    notice = notice(value),
                )
                refresh()
            } else {
                failTerritoryWrite(readable(result.exceptionOrNull() ?: return@launch))
            }
        }
    }

    /** Give a card out to its group, an active publisher, or the circuit overseer, on a territory servant's phone. */
    fun giveOutTerritoryCard(input: TerritoryIssueInput) {
        territoryServantWrite(
            request = { api.giveOutTerritoryCard(input) },
            notice = { "Card given out." },
        )
    }

    /** Self-return an open personal territory card. */
    fun returnPersonalTerritoryCard(territoryId: String, dateCompleted: String) {
        personalTerritoryWrite(
            request = { api.returnPersonalTerritoryCard(territoryId, dateCompleted) },
            notice = "Territory card returned. Thank you.",
            refusal = ::personalTerritoryReturnRefusal,
            afterSuccess = { list ->
                disposeTerritoryDetail(cancelRequest = true)
                // The reload failed: at least the returned card leaves the list.
                list ?: state.personalTerritories?.let {
                    it.copy(cards = it.cards.filterNot { card -> card.territoryId == territoryId })
                }
            },
        )
    }

    /** Submit a personal territory card request as an active publisher. */
    fun requestPersonalTerritory(note: String?) {
        personalTerritoryWrite(
            request = { captureChange(AdminNumber.CARD_REQUESTS) { api.requestPersonalTerritory(note) }.getOrThrow() },
            notice = "Your personal territory request was sent.",
            refusal = ::personalTerritoryRequestRefusal,
            afterSuccess = { list -> list ?: state.personalTerritories },
        )
    }

    /**
     * Sends a publisher's own return or request, then reads GET /my-territories again. A refusal
     * (403, 404, 409) means the list on screen was out of date: it is read again too, so the
     * screen stops offering what was refused, and [refusal] says what happened.
     */
    private fun <T> personalTerritoryWrite(
        request: suspend () -> T,
        notice: String,
        refusal: (Throwable?) -> String?,
        afterSuccess: (PersonalTerritoriesState?) -> PersonalTerritoriesState?,
    ) {
        val session = api.currentSession() ?: return
        if (state.territoryActionSaving) return
        // Before the POST: a full load already under way may hold an older list.
        personalTerritoriesGeneration += 1
        state = state.copy(
            territoryActionSaving = true,
            territoryDialog = state.territoryDialog?.copy(saving = true, error = null),
            error = null,
            notice = null,
        )
        viewModelScope.launch {
            val result = captureRequest { request() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val failure = result.exceptionOrNull()
            if (failure != null && !personalTerritoryRefused(failure)) {
                failTerritoryWrite(readable(failure))
                return@launch
            }
            val reload = captureRequest { api.personalTerritories() }
            reload.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            if (failure == null) {
                showPersonalTerritories(afterSuccess(reload.getOrNull()))
                state = state.copy(territoryActionSaving = false, territoryDialog = null, notice = notice)
                // One more waits, on a phone that answers them as well.
                readOutdatedNumbers()
                return@launch
            }
            // A reload that is refused as well takes the cards away, as a full load would.
            val reloadFailure = reload.exceptionOrNull()
            val refreshed = reloadFailure == null || personalTerritoryRefused(reloadFailure)
            if (refreshed) showPersonalTerritories(personalTerritoriesAfterLoad(state.personalTerritories, reload))
            state = state.copy(
                territoryActionSaving = false,
                territoryDialog = null,
                error = personalTerritoryRefusalMessage(refusal(failure) ?: readable(failure), refreshed),
            )
        }
    }

    /**
     * Shows the publisher's own cards as just read ([list] null: WordPress offers none now). An
     * open card that left the list closes, and so does Territories on a phone that only had it
     * for these cards.
     */
    private fun showPersonalTerritories(list: PersonalTerritoriesState?) {
        // A full load already under way keeps this rather than its own older answer.
        personalTerritoriesGeneration += 1
        val openId = state.territoryDetail?.territoryId
        if (personalTerritoryDetailLeft(state.personalTerritories, list, openId) && !state.isTerritoryServant()) {
            disposeTerritoryDetail(cancelRequest = true)
        }
        val scopes = state.effectiveScopes()
        val next = state.copy(personalTerritories = list).withValidatedTerritoryDialog()
        state = next.copy(tab = next.tab.takeIf { it in next.tabsFor(scopes) } ?: defaultTab(scopes, next.isAdministratorPhone()))
    }

    /** Mark a card returned, whoever has it, on a territory servant's phone. */
    fun returnTerritoryCard(input: TerritoryReturnInput) {
        territoryServantWrite(
            request = { api.returnTerritoryCard(input) },
            notice = { "Card marked returned." },
        )
    }

    /**
     * Sends one territory servant change. The tick is checked here first, as the scope is for
     * other phones' actions, and WordPress checks it again. Afterwards the servant's list is
     * read again, so every card shows who has it now.
     */
    private fun <T> territoryServantWrite(request: suspend () -> T, notice: (T) -> String) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!state.isTerritoryServant()) {
            state = state.copy(territoryDialog = null, error = TERRITORY_SERVANT_LOST_MESSAGE)
            return
        }
        if (state.territoryActionSaving) return
        territoryServantGeneration += 1
        state = state.copy(
            territoryActionSaving = true,
            territoryDialog = state.territoryDialog?.copy(saving = true, error = null),
            error = null,
            notice = null,
        )
        viewModelScope.launch {
            val result = captureChange(AdminNumber.CARD_REQUESTS) { request() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val failure = result.exceptionOrNull()
            if (failure == null) {
                val done = notice(result.getOrThrow())
                // The actions stay off until the list shows the change, so the same card
                // can't be given out or returned twice from an out-of-date list.
                val refreshed = reloadTerritoryServant(session.deviceId)
                if (state.session?.deviceId != session.deviceId) return@launch
                state = state.copy(
                    territoryActionSaving = false,
                    territoryDialog = null,
                    notice = if (refreshed) done else "$done $TERRITORY_SERVANT_NOT_REFRESHED_NOTE",
                )
                rereadInboxWithRequests()
                return@launch
            }
            when (territoryServantFailure(failure)) {
                TerritoryServantFailure.NOT_SERVANT -> {
                    state = state.copy(territoryActionSaving = false, territoryDialog = null)
                    leaveTerritoryServantTools(session.deviceId)
                }
                TerritoryServantFailure.CHANGED -> {
                    val refreshed = reloadTerritoryServant(session.deviceId)
                    if (state.session?.deviceId != session.deviceId) return@launch
                    state = state.copy(
                        territoryActionSaving = false,
                        territoryDialog = null,
                        notice = if (refreshed) {
                            TERRITORY_SERVANT_CHANGED_NOTICE
                        } else {
                            "Something changed. $TERRITORY_SERVANT_NOT_REFRESHED_NOTE"
                        },
                    )
                    rereadInboxWithRequests()
                }
                TerritoryServantFailure.OTHER -> failTerritoryWrite(readable(failure))
            }
        }
    }

    /**
     * Reads the territory servant's list again. A failure keeps what is shown, unless it says the
     * tools are gone. True when the screen now shows WordPress's answer (or the tools closed);
     * false when the list could not be read and may be out of date.
     */
    private suspend fun reloadTerritoryServant(deviceId: String): Boolean {
        val sent = state.adminOverview.changes
        val result = captureRequest { api.territoryServant() }
        result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return true }
        if (state.session?.deviceId != deviceId) return true
        val failure = result.exceptionOrNull()
        when {
            // Unticked meanwhile: WordPress now says this is not a territory servant's phone.
            failure == null -> result.getOrNull()?.let { showTerritoryServant(it, sent) } ?: leaveTerritoryServantTools(deviceId)
            territoryServantFailure(failure) == TerritoryServantFailure.NOT_SERVANT -> leaveTerritoryServantTools(deviceId)
            failure.isMissingRoute() -> showTerritoryServant(null)
            // The next load brings it up to date.
            else -> return false
        }
        return true
    }

    /**
     * Shows [servant] (null: this phone no longer has the tools). A card that left the list
     * closes, and so does Territories on a phone that only had it as territory servant. It answers
     * a request that was sent after [sent] changes made here (see [AdminOverviewUiState]).
     */
    private fun showTerritoryServant(servant: TerritoryServantState?, sent: Int = 0) {
        // A full load already under way keeps this rather than its own older answer.
        territoryServantGeneration += 1
        val scopes = state.effectiveScopes()
        val detailKept = if (servant != null) {
            territoryDetailStillAllocated(servant.portfolio, state.territoryDetail)
        } else {
            canViewTerritoryCards(scopes)
        }
        if (!detailKept) disposeTerritoryDetail(cancelRequest = true)
        if (servant == null) {
            jobs.cancel(ViewModelJobSlot.TERRITORY_RECORD)
        }
        val next = state.copy(
            territoryServant = servant,
            territoryServantUnanswered = false,
            cardRequests = state.cardRequests.afterLoad(read = servant != null),
            territoryRecord = state.territoryRecord.takeIf { servant != null },
        ).withNumbersRead(AdminNumber.CARD_REQUESTS, sent = sent).withValidatedTerritoryDialog()
        state = next.copy(tab = next.tab.takeIf { it in next.tabsFor(scopes) } ?: defaultTab(scopes, next.isAdministratorPhone()))
    }

    /** WordPress no longer counts this phone as a territory servant's: the tools close and everything reloads. */
    private suspend fun leaveTerritoryServantTools(deviceId: String) {
        if (state.session?.deviceId != deviceId) return
        showTerritoryServant(null)
        state = state.copy(error = TERRITORY_SERVANT_LOST_MESSAGE, notice = null)
        if (state.loading) return
        state = state.copy(loading = true)
        loadConnectedData(keepError = true)
    }

    /** Opens the S-13 territory record export on a territory servant's phone. */
    fun openTerritoryRecord() {
        if (state.territoryServant?.recordServiceYears.isNullOrEmpty()) return
        state = state.copy(territoryRecord = TerritoryRecordUiState())
    }

    /** Closes the S-13 export; while it is being prepared, this stops it and nothing is shared. */
    fun closeTerritoryRecord() {
        jobs.cancel(ViewModelJobSlot.TERRITORY_RECORD)
        if (state.territoryRecord != null) state = state.copy(territoryRecord = null)
    }

    /**
     * Downloads the S-13 territory record for [serviceYear], the PDF WordPress's own territory
     * record export makes, stages it in the app cache, and asks the screen to open the share sheet.
     */
    fun shareTerritoryRecord(serviceYear: Int) {
        val record = state.territoryRecord ?: return
        if (record.busy) return
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        val servant = state.territoryServant
        if (servant == null) {
            state = state.copy(territoryRecord = record.copy(error = TERRITORY_SERVANT_LOST_MESSAGE))
            return
        }
        if (serviceYear !in servant.recordServiceYears) return
        if (isAnyPdfExportBusy()) {
            state = state.copy(territoryRecord = record.copy(error = PDF_ALREADY_PREPARING_MESSAGE))
            return
        }
        state = state.copy(territoryRecord = TerritoryRecordUiState(busy = true), pdfShare = null)
        jobs.replace(ViewModelJobSlot.TERRITORY_RECORD, launchPdfShare(
            download = { api.territoryRecordPdf(serviceYear) },
            // Closed meanwhile (a lock, or the connection changed): share nothing.
            stillWanted = { state.territoryRecord?.busy == true && state.session?.deviceId == session.deviceId },
            onDownloadFailure = { failure ->
                if (territoryServantFailure(failure) == TerritoryServantFailure.NOT_SERVANT) {
                    jobs.detach(ViewModelJobSlot.TERRITORY_RECORD)
                    leaveTerritoryServantTools(session.deviceId)
                    return@launchPdfShare
                }
                val message = territoryRecordFailureMessage(failure) ?: readable(failure)
                state = state.copy(territoryRecord = TerritoryRecordUiState(error = message))
            },
            onStaged = { pdf, uri ->
                if (uri != null) {
                    val period = territoryRecordPeriodLabel(serviceYear)
                    state.copy(
                        territoryRecord = null,
                        pdfShare = PdfShare(
                            uri = uri,
                            fileName = pdf.fileName,
                            periodLabel = period,
                            subject = "S-13 territory record, $period",
                            chooserTitle = "Share S-13 territory record",
                        ),
                    )
                } else {
                    state.copy(
                        territoryRecord = TerritoryRecordUiState(
                            error = "The S-13 territory record could not be prepared for sharing on this phone.",
                        ),
                    )
                }
            },
        ))
    }

    /** Open the add-publisher dialog in the Directory screen. */
    fun openDirectoryCreateDialog() {
        state = state.withOpenedDirectoryDialog(DirectoryDialog.Create)
    }

    /** Open the edit-publisher dialog for [entryId] in the Directory screen. */
    fun openDirectoryEditDialog(entryId: String) {
        state = state.withOpenedDirectoryDialog(DirectoryDialog.Edit(entryId))
    }

    /** Close the publisher dialog unless a save is currently in flight. */
    fun closeDirectoryDialog() {
        state = state.withClosedDirectoryDialog()
    }

    /** Save a publisher's names and group; brother or sister is changed only in WordPress. */
    fun saveParticipant(entryId: String, input: ParticipantInput) =
        writeParticipant(added = false) { api.updateParticipant(entryId, input) }

    /** Add a publisher, with whether they are a brother or a sister. */
    fun addParticipant(input: NewParticipantInput) =
        writeParticipant(added = true) { api.createParticipant(input) }

    private fun writeParticipant(added: Boolean, request: suspend () -> SavedParticipant) {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (!hasCurrentScope(PARTICIPANTS_WRITE_SCOPE)) {
            state = state.withDirectoryWriteScopeLost()
            return
        }
        if (state.directorySaving) return
        state = state.withDirectoryWriteStarted()
        viewModelScope.launch {
            val result = captureRequest { request() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (state.session?.deviceId != session.deviceId) return@launch
            val saved = result.getOrNull()
            if (result.isSuccess && saved != null) {
                state = state.withDirectoryWriteSucceeded(added = added, savedDisplayName = saved.displayName)
                refresh()
            } else {
                val message = result.exceptionOrNull()
                    ?.let { publisherNotSavedMessage(readable(it), it, added) }
                    ?: "Couldn't save the publisher record."
                state = state.withDirectoryWriteFailed(message)
            }
        }
    }

    fun setSevenDaysBeforeReminderEnabled(enabled: Boolean) {
        updateReminderSettings(sevenDaysBeforeEnabled = enabled)
    }

    fun setOneDayBeforeReminderEnabled(enabled: Boolean) {
        updateReminderSettings(oneDayBeforeEnabled = enabled)
    }

    fun setDailyReminderEnabled(enabled: Boolean) {
        updateReminderSettings(dailyEnabled = enabled)
    }

    fun setWeeklyReminderEnabled(enabled: Boolean) {
        updateReminderSettings(weeklyEnabled = enabled)
    }

    fun setMonthlyReportReminderEnabled(enabled: Boolean) {
        updateReminderSettings(monthlyReportEnabled = enabled)
    }

    fun setReminderTime(hour: Int, minute: Int) {
        if (hour !in 0..23 || minute !in 0..59) return
        updateReminderSettings(reminderHour = hour, reminderMinute = minute)
    }

    fun onNotificationPermissionChanged() {
        refreshMessageNotificationState()
        refreshInboxNotificationState()
        syncPush()
        if (state.reminders.available) {
            lastObservedNotificationPermission = notificationCoordinator.permissionState()
            val expectedDeviceId = state.session?.deviceId
            val exactLeadTimesSupported = state.reminders.exactLeadTimesSupported
            val ticket = reminderReads.send()
            viewModelScope.launch {
                // Never cancelled: this plans the checks Android has just allowed, and the return
                // to the app that follows its dialog reads the switches again at once.
                val (session, result, reminders) = withContext(NonCancellable + Dispatchers.IO) {
                    val activeSession = api.currentSession()
                    val accessState = activeSession?.let { api.backgroundCredentialAccessState() }
                    val updateResult = notificationCoordinator.onNotificationPermissionChanged(accessState)
                    val refreshedReminders = activeSession?.let {
                        currentReminderUiState(
                            session = it,
                            exactLeadTimesSupported = exactLeadTimesSupported,
                            credentialAccessState = accessState,
                        )
                    } ?: ParticipantReminderUiState()
                    Triple(activeSession, updateResult, refreshedReminders)
                }
                if (state.session?.deviceId != expectedDeviceId) return@launch
                if (session != null && session.deviceId != expectedDeviceId) return@launch
                val failure = reminderSettingsError(result)
                state = state.copy(
                    reminders = reminderReads.shownAfter(ticket, state.reminders, reminders),
                    error = failure ?: state.error,
                    notice = state.notice.takeIf { failure == null },
                )
            }
        }
        refreshNotificationAccess()
    }

    /**
     * Android's answer to "show a rationale?" for notifications, which only an
     * activity can ask: read on every return to the app and after each answer.
     */
    fun setNotificationRationale(showRationale: Boolean) {
        val changed = notificationRationale != showRationale
        notificationRationale = showRationale
        if (state.connectionReading) return
        if (justOpenedConnection && !changed) return
        refreshNotificationAccess()
    }

    /**
     * Settings, a switch or the Overview is about to show Android's dialog;
     * [showRationale] is Android's answer just before. False while Android's
     * dialog is already asked for: the caller then shows nothing.
     */
    fun onNotificationPermissionRequested(showRationale: Boolean): Boolean {
        if (notificationRequestOpen) return false
        notificationRequestOpen = true
        notificationRationale = showRationale
        notificationPrompts.beginRequest(rationaleBefore = showRationale, connectionAsk = false)
        state = state.copy(
            notificationAccess = state.notificationAccess.copy(askedOnConnection = true, askedThisRun = true),
        )
        return true
    }

    /**
     * Android answered a request from this app; [showRationale] is read just
     * after. True means Android showed nothing for a request from Settings, a
     * switch or the Overview, or its dialog was closed unanswered: the caller
     * then opens Android's settings, where notifications can always be allowed.
     */
    fun onNotificationPermissionResult(granted: Boolean, showRationale: Boolean): Boolean {
        notificationRequestOpen = false
        notificationRationale = showRationale
        val request = notificationPrompts.finishRequest()
        if (request == null) {
            // No request on record to read the answer against: only show where things stand.
            onNotificationPermissionChanged()
            return false
        }
        val outcome = notificationRequestOutcome(granted, request.rationaleBefore, showRationale)
        when (outcome) {
            NotificationRequestOutcome.REFUSED_FOR_GOOD -> notificationPrompts.recordAndroidStoppedAsking()
            // After the one-time ask, say once where to turn them on.
            NotificationRequestOutcome.NOTHING_SHOWN ->
                if (request.connectionAsk) notificationPrompts.showSettingsCard()
            else -> Unit
        }
        onNotificationPermissionChanged()
        // Allowing notifications in the dialog shown after connecting also turns
        // on the reminders a phone starts with; any choice already made stays.
        if (request.connectionAsk && granted) {
            if (assignmentsReadFor != null && assignmentsReadFor == state.session?.deviceId) {
                // The app comes back from Android's dialog next; a reload then keeps the notice.
                keepNoticeOnResume = true
                viewModelScope.launch { turnOnReminderDefaults() }
            } else {
                // The first load didn't read the assignments: the next load that does turns them on.
                viewModelScope.launch(NonCancellable + Dispatchers.IO) {
                    notificationCoordinator.setReminderDefaultsDue(true)
                }
            }
        }
        return outcome == NotificationRequestOutcome.NOTHING_SHOWN && !request.connectionAsk
    }

    /** The one-time card was answered: "Not now", or Android's settings were opened from it. */
    fun endNotificationSettingsCard() {
        notificationPrompts.endSettingsCard()
        refreshNotificationAccess()
    }

    /**
     * Whether the one-time dialog after connecting should show now. The app
     * calls this while connected; true means it is recorded and the caller
     * shows Android's dialog. [otherPromptOpen] is true while one of the app's
     * own dialogs is open, so the two never show together.
     */
    fun takeConnectionNotificationAsk(otherPromptOpen: Boolean, showRationale: Boolean): Boolean {
        val session = state.session ?: return false
        if (state.connectionTemporarilyLocked) return false
        // Android's dialog is already up for a request from Settings, a switch or the Overview.
        if (notificationRequestOpen) return false
        notificationRationale = showRationale
        refreshNotificationAccess()
        val decision = connectionNotificationAsk(
            sdkInt = Build.VERSION.SDK_INT,
            askedOnConnection = notificationPrompts.askedOnConnection(),
            askedBefore = notificationPrompts.asked(),
            access = state.notificationAccess.status,
            // An administrator phone without a screen lock shows only how to fix that.
            firstLoadFinished = connectedLoadFinished &&
                !state.loading &&
                insecureAdminAccessMessage(session.mode) == null,
            otherPromptOpen = otherPromptOpen,
        )
        when (decision) {
            ConnectionNotificationAsk.ASK -> {
                if (!notificationPrompts.beginRequest(rationaleBefore = notificationRationale, connectionAsk = true)) {
                    return false
                }
                notificationRequestOpen = true
                state = state.copy(
                    notificationAccess = state.notificationAccess.copy(
                        askedOnConnection = true,
                        askedThisRun = true,
                    ),
                )
                return true
            }
            ConnectionNotificationAsk.SKIP -> {
                notificationPrompts.skipConnectionAsk()
                refreshNotificationAccess()
            }
            ConnectionNotificationAsk.WAIT,
            ConnectionNotificationAsk.NO_DIALOG,
            ConnectionNotificationAsk.DONE -> Unit
        }
        return false
    }

    /**
     * A load read this connection's assignments, so whether the plugin sends
     * "1 day before" is known. A phone that has just connected starts with "1
     * day before" and "On the day" if notifications are allowed by then; so
     * does one whose person tapped Allow in the dialog after connecting before
     * any load had read them. Runs in the load itself, so it never waits for
     * the screen, and the stored flag outlasts the app being ended.
     */
    private suspend fun onAssignmentsRead(
        deviceId: String,
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ) {
        assignmentsReadFor = deviceId
        // The monthly report reminder starts on, once per connection: for a phone that has
        // just connected and for one connected before 0.75.2. The switches are read again
        // when this load switched it on, and when a background check did so since they
        // were read, so the screen shows what is stored.
        val remindersAvailable = state.reminders.available
        val shownMonthlyReportOn = state.reminders.monthlyReportEnabled
        val (accessState, needsReading, defaultsDue) = withContext(Dispatchers.IO) {
            val resolvedAccessState = credentialAccessState ?: api.backgroundCredentialAccessState()
            val reportReminderSwitchedOn = notificationCoordinator.applyMonthlyReportDefault(resolvedAccessState)
            val reread = reportReminderSwitchNeedsReading(
                switchedOnNow = reportReminderSwitchedOn,
                remindersShown = remindersAvailable,
                shownOn = shownMonthlyReportOn,
                storedOn = notificationCoordinator::monthlyReportReminderStoredOn,
            )
            Triple(resolvedAccessState, reread, notificationCoordinator.reminderDefaultsDue(resolvedAccessState))
        }
        if (state.session?.deviceId != deviceId) return
        scheduleInboxCheck()
        if (needsReading) {
            refreshReminderStateNow(accessState)
        }
        if (!defaultsDue) return
        refreshNotificationAccess()
        if (state.notificationAccess.status == NotificationAccess.ALLOWED) {
            turnOnReminderDefaults(accessState)
        }
        // Last: if the app is ended before they are on, the next load still turns them on.
        if (state.session?.deviceId != deviceId) return
        withContext(Dispatchers.IO) {
            notificationCoordinator.setReminderDefaultsDue(false, accessState)
        }
    }

    /**
     * Turns on "1 day before" and "On the day" when every reminder is off, and
     * says so in a notice. The person didn't flip a switch, so an error already
     * on screen stays. True when they were turned on.
     */
    private suspend fun turnOnReminderDefaults(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        val resolvedAccessState = refreshReminderStateNow(credentialAccessState)
        val reminders = state.reminders
        val defaults = connectionReminderDefaults(
            available = reminders.available,
            reconnectRequired = reminders.reconnectRequired,
            anyReminderOn = reminders.sevenDaysBeforeEnabled ||
                reminders.oneDayBeforeEnabled ||
                reminders.dailyEnabled ||
                reminders.weeklyEnabled,
            exactLeadTimesSupported = reminders.exactLeadTimesSupported,
        ) ?: return false
        val saved = saveReminderSettings(
            oneDayBeforeEnabled = defaults.oneDayBefore,
            dailyEnabled = defaults.onTheDay,
            keepBanners = true,
            credentialAccessState = resolvedAccessState,
        )
        val turnedOn = saved && (state.reminders.oneDayBeforeEnabled || state.reminders.dailyEnabled)
        if (turnedOn) state = state.copy(notice = reminderDefaultsNotice(state.reminders.oneDayBeforeEnabled))
        return turnedOn
    }

    /** What Settings and the prompts show about Android's permission for notifications. */
    private fun readNotificationAccessState(
        current: NotificationAccessUiState,
        remindersAvailable: Boolean,
        sessionScopes: List<String>?,
        showRationale: Boolean,
    ): NotificationAccessUiState {
        val app = getApplication<Application>()
        val permissionGranted = ParticipantNotificationPublisher.hasRuntimePermission(app)
        // Allowed since a second refusal: whether Android would ask again is not known any more.
        if (permissionGranted && notificationPrompts.androidStoppedAsking()) {
            notificationPrompts.forgetAndroidStoppedAsking()
        }
        val status = notificationAccess(
            sdkInt = Build.VERSION.SDK_INT,
            permissionGranted = permissionGranted,
            notificationsEnabled = NotificationManagerCompat.from(app).areNotificationsEnabled(),
            showRationale = showRationale,
            androidStoppedAsking = notificationPrompts.androidStoppedAsking(),
        )
        val allowed = status == NotificationAccess.ALLOWED
        // Once notifications are allowed the one-time card has done its job, even if they go off later.
        if (allowed && notificationPrompts.settingsCardDue()) notificationPrompts.endSettingsCard()
        return current.copy(
            status = status,
            // With the app allowed, a blocked reminder, message or inbox channel was turned off on its own.
            remindersChannelOff = allowed &&
                remindersAvailable &&
                notificationCoordinator.permissionState() == NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS,
            messagesChannelOff = allowed &&
                CongregationMessagePublisher(app).permissionState() ==
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS,
            inboxChannelOff = allowed &&
                sessionScopes != null &&
                canViewOwnAssignments(sessionScopes) &&
                InboxNotificationPublisher(app).permissionState() ==
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS,
            // A dialog asked for first takes the one-time ask's place.
            askedOnConnection = notificationPrompts.askedOnConnection() || notificationPrompts.asked(),
            offerSettingsCard = !allowed && notificationPrompts.settingsCardDue(),
        )
    }

    /** What Settings and the prompts show about Android's permission for notifications. */
    private fun refreshNotificationAccess() {
        val next = readNotificationAccessState(
            current = state.notificationAccess,
            remindersAvailable = state.reminders.available,
            sessionScopes = state.session?.scopes,
            showRationale = notificationRationale,
        )
        if (next != state.notificationAccess) state = state.copy(notificationAccess = next)
    }

    fun beginSwap(part: MeetingPart, slot: AssignmentSlot) {
        if (state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!requireFreshAdminData()) return
        if (!hasCurrentScope("schedule:swap")) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        if (!slot.canChange && !(slot.canClear && slot.assignment != null)) return
        val target = meetingSwapTarget(part, slot)
        state = state.copy(
            swap = SwapUiState(target = target, loading = slot.canChange),
            error = null,
            notice = null,
        )
        if (!slot.canChange) return
        viewModelScope.launch {
            try {
                if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                val candidates = api.candidates(part.id, slot.role, slot.classroom)
                updateSwapIfCurrent(target.key) { it.copy(candidates = candidates, loading = false) }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                updateSwapIfCurrent(target.key) { it.copy(loading = false, error = readable(error)) }
            }
        }
    }

    fun beginServiceSwap(assignment: ServiceAssignment) {
        if (state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!requireFreshAdminData()) return
        if (!hasCurrentScope("service-schedule:swap")) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        if (assignment.expectedToken == null) {
            state = state.copy(error = MOBILE_SERVICE_STATE_MESSAGE, notice = null)
            return
        }
        if (!assignment.canEdit && !assignment.canClear) return
        val target = serviceSwapTarget(assignment)
        state = state.copy(
            swap = SwapUiState(target = target, loading = assignment.canEdit),
            error = null,
            notice = null,
        )
        if (!assignment.canEdit) return

        viewModelScope.launch {
            try {
                if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                val candidates = api.serviceCandidates(assignment.kind, assignment.date)
                updateSwapIfCurrent(target.key) { it.copy(candidates = candidates, loading = false) }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                updateSwapIfCurrent(target.key) { it.copy(loading = false, error = readable(error)) }
            }
        }
    }

    fun beginSupportSwap(week: MeetingWeek, assignment: SupportAssignment, alsoChanges: String? = null) {
        openSupportSwap(supportSwapTarget(week, assignment, alsoChanges) ?: return)
    }

    private fun openSupportSwap(target: SwapTarget) {
        val weekId = target.supportWeekId ?: return
        if (state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!requireFreshAdminData()) return
        if (!hasCurrentScope("support-roster:swap")) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        state = state.copy(
            swap = SwapUiState(target = target, loading = target.allowChange),
            error = null,
            notice = null,
        )
        if (!target.allowChange) return
        viewModelScope.launch {
            try {
                if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                val candidates = api.supportCandidates(weekId, target.role)
                updateSwapIfCurrent(target.key) { it.copy(candidates = candidates, loading = false) }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                updateSwapIfCurrent(target.key) { it.copy(loading = false, error = readable(error)) }
            }
        }
    }

    fun beginPublicTalkSwap(talk: PublicTalk, role: String) {
        if (state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!requireFreshAdminData()) return
        if (!hasCurrentScope("public-talks:swap")) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        if (!talk.actionStateValid) {
            state = state.copy(
                error = "Refresh the schedule before changing this public-talk assignment.",
                notice = null,
            )
            return
        }
        if (state.schedule?.canManagePublicTalks != true) {
            state = state.copy(
                error = "This phone is no longer allowed to change public-talk assignments.",
                notice = null,
            )
            return
        }
        val target = publicTalkSwapTarget(talk, role)
        state = state.copy(swap = SwapUiState(target = target), error = null, notice = null)
        viewModelScope.launch {
            try {
                if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                val candidates = api.publicTalkCandidates(talk.id, role)
                updateSwapIfCurrent(target.key) { it.copy(candidates = candidates, loading = false) }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                updateSwapIfCurrent(target.key) { it.copy(loading = false, error = readable(error)) }
            }
        }
    }

    /** Another brother conducts the Watchtower study on that one weekend, or the regular conductor again. */
    fun beginConductorSwap(weekend: WeekendMeeting) {
        if (state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!requireFreshAdminData()) return
        if (!hasCurrentScope("public-talks:swap")) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        if (state.schedule?.canManagePublicTalks != true) {
            state = state.copy(error = CONDUCTOR_NOT_ALLOWED_MESSAGE, notice = null)
            return
        }
        val target = conductorSwapTarget(weekend)
        state = state.copy(swap = SwapUiState(target = target), error = null, notice = null)
        viewModelScope.launch {
            try {
                if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                val choices = api.conductorChoices(weekend.date)
                // Who conducts, and the version a change is checked against, as WordPress has them now.
                val now = conductorSwapTarget(weekend.copy(conductor = choices.conductor))
                updateSwapIfCurrent(target.key) { it.copy(target = now, candidates = choices.candidates, loading = false) }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                updateSwapIfCurrent(target.key) { it.copy(loading = false, error = readable(error)) }
            }
        }
    }

    fun retrySwapCandidates() {
        if (!requireFreshAdminData()) return
        val swap = state.swap ?: return
        if (swap.loading || swap.saving || !swap.target.allowChange) return
        when (swap.target.kind) {
            SwapKind.MEETING -> {
                val part = swap.target.part ?: return
                val slot = swap.target.meetingSlot ?: return
                beginSwap(part, slot)
            }
            SwapKind.SERVICE -> {
                val assignment = swap.target.serviceAssignment ?: return
                beginServiceSwap(assignment)
            }
            SwapKind.SUPPORT -> {
                val target = (state.schedule ?: return).supportSwapTargetAgain(swap.target)
                if (target == null) {
                    state = state.copy(
                        swap = null,
                        error = "This support role has changed. Check the schedule and try again.",
                        notice = null,
                    )
                    return
                }
                openSupportSwap(target)
            }
            SwapKind.PUBLIC_TALK -> {
                val talk = swap.target.publicTalk ?: return
                beginPublicTalkSwap(talk, swap.target.role)
            }
            SwapKind.CONDUCTOR -> beginConductorSwap(swap.target.weekend ?: return)
        }
    }

    fun completeSwap(participantId: String?) {
        val swap = state.swap ?: return
        if (swap.saving) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (state.loading) {
            state = state.copy(
                swap = swap.copy(
                    error = "Wait for the schedule to finish refreshing, then review this change again.",
                ),
            )
            return
        }
        if (!requireFreshAdminData()) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(swap = null, error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        val requiredScope = when (swap.target.kind) {
            SwapKind.MEETING -> "schedule:swap"
            SwapKind.SERVICE -> "service-schedule:swap"
            SwapKind.PUBLIC_TALK, SwapKind.CONDUCTOR -> "public-talks:swap"
            SwapKind.SUPPORT -> "support-roster:swap"
        }
        if (!hasCurrentScope(requiredScope)) {
            state = state.copy(
                swap = null,
                error = "This phone is no longer allowed to make that change.",
                notice = null,
            )
            return
        }
        if (
            swap.target.kind == SwapKind.SERVICE &&
            swap.target.serviceAssignment?.expectedToken == null
        ) {
            state = state.copy(
                swap = null,
                error = MOBILE_SERVICE_STATE_MESSAGE,
                notice = null,
            )
            return
        }
        if (
            swap.target.kind == SwapKind.PUBLIC_TALK &&
            state.schedule?.canManagePublicTalks != true
        ) {
            state = state.copy(
                swap = null,
                error = "This phone is no longer allowed to change public-talk assignments.",
                notice = null,
            )
            return
        }
        if (swap.target.kind == SwapKind.CONDUCTOR && state.schedule?.canManagePublicTalks != true) {
            state = state.copy(swap = null, error = CONDUCTOR_NOT_ALLOWED_MESSAGE, notice = null)
            return
        }
        if (
            swap.target.kind == SwapKind.PUBLIC_TALK &&
            swap.target.publicTalk?.actionStateValid != true
        ) {
            state = state.copy(
                swap = null,
                error = "Refresh the schedule before changing this public-talk assignment.",
                notice = null,
            )
            return
        }
        if (participantId == null && !swap.target.allowClear) {
            state = state.copy(
                swap = swap.copy(error = "This assignment cannot be cleared from the app."),
            )
            return
        }
        if (participantId != null && !swap.target.allowChange) {
            state = state.copy(
                swap = swap.copy(error = "This assignment cannot be changed from the app."),
            )
            return
        }
        executeSwap(swap, participantId)
    }

    private fun executeSwap(swap: SwapUiState, participantId: String?) {
        state = state.copy(swap = swap.copy(saving = true, error = null))
        viewModelScope.launch {
            try {
                // Public talks and their conductors keep no revision history, so they offer no Undo.
                var undo: ScheduleUndoReceipt? = null
                when (swap.target.kind) {
                    SwapKind.MEETING -> {
                        val part = requireNotNull(swap.target.part)
                        val slot = requireNotNull(swap.target.meetingSlot)
                        val assignment = slot.assignment
                        val candidate = swap.candidates.firstOrNull { it.id == participantId }
                        if (candidate?.sameWeekConflict == true && candidate.sameWeekConflictToken == null) {
                            state = state.copy(
                                swap = state.swap?.copy(
                                    saving = false,
                                    error = "This exception could not be verified safely. Reload the schedule and try again.",
                                ),
                            )
                            return@launch
                        }
                        if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                        undo = api.swap(
                            SwapRequest(
                                meetingPartId = part.id,
                                role = slot.role,
                                participantId = participantId,
                                expectedAssignmentId = assignment?.id,
                                expectedParticipantId = assignment?.participantId,
                                allowSameWeekConflict = candidate?.sameWeekConflict == true,
                                sameWeekConflictToken = candidate?.sameWeekConflictToken,
                                classroom = slot.classroom,
                            ),
                        )
                    }
                    SwapKind.SERVICE -> {
                        val assignment = requireNotNull(swap.target.serviceAssignment)
                        val candidate = swap.candidates.firstOrNull { it.id == participantId }
                        val groupAssignment = assignment.kind == "cart_group"
                        if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                        undo = api.swapService(
                            ServiceSwapRequest(
                                kind = assignment.kind,
                                date = assignment.date,
                                groupId = if (participantId == null) assignment.groupId else requireNotNull(candidate?.groupId),
                                participantId = if (groupAssignment) null else participantId,
                                expectedVersion = assignment.version,
                                clear = participantId == null,
                                expectedToken = assignment.expectedToken,
                            ),
                        )
                    }
                    SwapKind.PUBLIC_TALK -> {
                        val talk = requireNotNull(swap.target.publicTalk)
                        if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                        api.swapPublicTalk(
                            PublicTalkSwapRequest(
                                talkId = talk.id,
                                role = swap.target.role,
                                participantId = participantId,
                                expectedVersion = talk.rowVersion,
                            ),
                        )
                    }
                    SwapKind.CONDUCTOR -> {
                        val weekend = requireNotNull(swap.target.weekend)
                        val version = requireNotNull(weekend.conductor?.version)
                        if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                        api.chooseConductor(weekend.date, participantId, version)
                    }
                    SwapKind.SUPPORT -> {
                        val weekId = requireNotNull(swap.target.supportWeekId)
                        if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
                        val receipt = api.swapSupport(
                            SupportSwapRequest(
                                weekId = weekId,
                                role = swap.target.role,
                                participantId = participantId,
                                expectedParticipantId = swap.target.currentParticipantId,
                                clear = participantId == null,
                            ),
                        )
                        // A role cleared where nobody new can take it (a cancelled week, or a role
                        // disabled in WordPress's settings) can't be put back: restoring the saved
                        // version checks each assignment again and refuses it. So no Undo then.
                        undo = receipt.takeIf { swap.target.allowChange }
                    }
                }
                val notice = swapSavedNotice(swap.target, cleared = participantId == null)
                state = state.copy(
                    swap = null,
                    notice = notice,
                    undo = undo?.let { ScheduleUndoUiState(it, notice) },
                    loading = true,
                    adminDataFresh = false,
                )
                reloadAfterScheduleChange(keepNotice = true)
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                val message = readable(error)
                state = state.copy(
                    swap = null,
                    error = message,
                    loading = true,
                    adminDataFresh = false,
                )
                reloadAfterScheduleChange(changed = error.mayHaveBeenSaved(), keepError = true)
            }
        }
    }

    fun dismissSwap() {
        if (state.swap?.saving != true) state = state.copy(swap = null)
    }

    fun disconnect() {
        if (state.loading) return
        closeTerritoryCard()
        viewModelScope.launch {
            state = state.copy(
                loading = true,
                error = null,
                notice = null,
                swap = null,
                adminDataFresh = false,
            )
            try {
                api.disconnect()
                clearConnectionLocalData()
                state = AppUiState(textScale = state.textScale)
            } catch (error: CancellationException) {
                if (api.currentSession() == null) {
                    clearConnectionLocalData()
                }
                throw error
            } catch (error: Exception) {
                val session = api.currentSession()?.toAppSession()
                state = if (session == null) {
                    disposeTerritoryDetail(cancelRequest = true)
                    clearConnectionLocalData()
                    AppUiState(textScale = state.textScale, error = readable(error))
                } else {
                    state.copy(loading = false, error = readable(error), session = session)
                }
            }
        }
    }

    /**
     * The button under the privacy notice: tell WordPress this phone's person has read it. On
     * success the notice leaves this phone at once, and a later GET /me that fails cannot bring
     * it back. When WordPress says the notice is out of date, GET /me is read again and what it
     * says is shown; if that fails, the button reads it again without sending anything. Any other
     * failure stays on the notice's screen, where the button tries again.
     */
    fun acknowledgePrivacyNotice() {
        // A disconnect in flight (it holds `loading`) must not be followed by a confirmation
        // signed with the connection it is taking down.
        if (state.loading) return
        val session = api.currentSession() ?: return
        val reloadOnly = state.privacyNotice?.outOfDate == true
        val sending = privacyNoticeSending(state.privacyNotice) ?: return
        val revision = sending.notice.revision
        state = state.copy(privacyNotice = sending, error = null)
        viewModelScope.launch {
            if (!reloadOnly) {
                val sent = captureRequest { api.acknowledgePrivacyNotice(revision) }
                // Disconnected meanwhile with the screen's other button: nothing is left to update.
                if (state.session?.deviceId != session.deviceId) return@launch
                val failure = sent.exceptionOrNull()
                if (failure != null && returnToPairingIfConnectionWasCleared(failure)) return@launch
                if (sent.getOrNull() == PrivacyNoticeAnswer.ACKNOWLEDGED) {
                    state = state.copy(
                        privacyNotice = privacyNoticeAfterAcknowledged(state.privacyNotice, revision),
                        privacyNoticeAcknowledgedRevision = revision,
                    )
                    return@launch
                }
                if (failure != null && !privacyNoticeIsOutOfDate(failure)) {
                    state = state.copy(
                        privacyNotice = privacyNoticeAfterFailure(state.privacyNotice, revision, readable(failure)),
                    )
                    return@launch
                }
            }
            // Changed or switched off in WordPress: what GET /me says now is shown.
            val reloaded = captureRequest { api.profile() }
            if (state.session?.deviceId != session.deviceId) return@launch
            reloaded.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            state = state.copy(
                privacyNotice = privacyNoticeAfterReload(
                    shown = state.privacyNotice,
                    revision = revision,
                    reloaded = reloaded.getOrNull(),
                    acknowledgedRevision = state.privacyNoticeAcknowledgedRevision,
                ),
            )
        }
    }

    fun dismissMessage() {
        state = state.copy(
            error = null,
            offlineMessage = null,
            // A warning has a Dismiss of its own, and stays until that is tapped.
            notice = state.notice.takeIf { state.noticeWarning },
            undo = null,
            territoryDetail = state.territoryDetail?.copy(offlineMessage = null),
        )
    }

    fun dismissNotice() {
        state = state.copy(
            notice = null,
            noticeWarning = false,
            undo = null,
        )
    }

    fun openScheduleHistory(target: ScheduleHistoryTarget) {
        if (state.scheduleHistory != null || !hasCurrentScope(target.kind.swapScope())) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        state = state.copy(scheduleHistory = ScheduleHistoryUiState(target))
        loadScheduleHistory(target)
    }

    fun retryScheduleHistory() {
        val current = state.scheduleHistory ?: return
        if (current.loading || current.restoringRevisionId != null) return
        state = state.copy(scheduleHistory = current.copy(loading = true, error = null))
        loadScheduleHistory(current.target)
    }

    fun closeScheduleHistory() {
        if (state.scheduleHistory?.restoringRevisionId == null) {
            state = state.copy(scheduleHistory = null)
        }
    }

    fun restoreScheduleRevision(revisionId: String) {
        val current = state.scheduleHistory ?: return
        val history = current.history ?: return
        if (current.loading || current.restoringRevisionId != null || history.readOnly) return
        val revision = history.revisions.firstOrNull { it.id == revisionId && it.restorable } ?: return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        state = state.copy(
            scheduleHistory = current.copy(restoringRevisionId = revisionId, error = null),
        )
        viewModelScope.launch {
            try {
                val undo = restoreRevision(current.target.kind, current.target.weekId, revisionId, history.stateToken)
                val notice = "Restored the version saved ${scheduleRevisionTime(revision.createdAt)}."
                state = state.copy(
                    scheduleHistory = null,
                    notice = notice,
                    error = null,
                    undo = undo?.let { ScheduleUndoUiState(it, notice) },
                    loading = true,
                    adminDataFresh = false,
                )
                reloadAfterScheduleChange(keepNotice = true)
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                // The schedule is not read again here.
                if (error.mayHaveBeenSaved()) numbersChangedHere(AdminNumber.SCHEDULE, AdminNumber.PUBLISHER_NOTICES)
                val message = readable(error)
                updateScheduleHistoryIfCurrent(current.target) {
                    it.copy(restoringRevisionId = null, loading = true, error = message)
                }
                // Someone changed it meanwhile: show the latest versions, keep the reason.
                loadScheduleHistory(current.target, keepError = true)
            }
        }
    }

    /** Opens the names that wait in one month of a schedule this account plans, to publish them. */
    fun openScheduleDraft(kind: DraftKind, month: YearMonth) {
        if (state.scheduleDraft != null || state.loading) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!requireFreshAdminData()) return
        if (!hasCurrentScope(kind.publishScope) || state.schedule?.drafts == null) return
        if (!canUseMobileAdminChanges(state.schedule)) {
            state = state.copy(error = MOBILE_ADMIN_UPDATE_MESSAGE, notice = null)
            return
        }
        state = state.copy(scheduleDraft = ScheduleDraftUiState(kind, month), error = null, notice = null)
        loadScheduleDraft(kind, month)
    }

    fun retryScheduleDraft() {
        val current = state.scheduleDraft ?: return
        if (current.loading || current.publishing) return
        state = state.copy(scheduleDraft = current.copy(loading = true, error = null))
        loadScheduleDraft(current.kind, current.month)
    }

    fun closeScheduleDraft() {
        if (state.scheduleDraft?.publishing == false) state = state.copy(scheduleDraft = null)
    }

    private fun loadScheduleDraft(kind: DraftKind, month: YearMonth) {
        viewModelScope.launch {
            if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
            val result = captureRequest { api.scheduleDraft(kind, month) }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            updateScheduleDraftIfCurrent(kind, month) {
                it.copy(
                    loading = false,
                    detail = result.getOrNull() ?: it.detail,
                    error = result.exceptionOrNull()?.let(::readable),
                )
            }
        }
    }

    private fun updateScheduleDraftIfCurrent(
        kind: DraftKind,
        month: YearMonth,
        transform: (ScheduleDraftUiState) -> ScheduleDraftUiState,
    ) {
        val current = state.scheduleDraft ?: return
        if (current.kind == kind && current.month == month) state = state.copy(scheduleDraft = transform(current))
    }

    /**
     * Publishes the month as it is shown. WordPress goes by the token of what was shown: a draft that
     * changed since is shown again first, and one that was published meanwhile says so. When no answer
     * came it is asked what came of it, so the same month is never thought unpublished when it is not.
     */
    fun publishScheduleDraft() {
        val current = state.scheduleDraft ?: return
        val token = current.detail?.stateToken ?: return
        if (!current.canPublish) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        if (!hasCurrentScope(current.kind.publishScope)) {
            state = state.copy(scheduleDraft = null, error = "This phone is no longer allowed to make that change.", notice = null)
            return
        }
        state = state.copy(scheduleDraft = current.copy(publishing = true, error = null, changed = false))
        viewModelScope.launch {
            if (adminAccess.blocksOnceAsked(state.session?.mode)) return@launch
            val result = captureRequest { api.publishScheduleDraft(current.kind, current.month, token) }
            val published = result.getOrNull()
            if (published != null) {
                if (published.detail.offlineFollowUp.isNotEmpty() || published.detail.withoutApp > 0) {
                    val groups = offlineFollowUpGroups(published.detail.offlineFollowUp)
                    val handoff = PublishedDraftHandoff(
                        told = published.told,
                        withoutApp = published.detail.withoutApp,
                        offlineGroups = groups,
                        copyText = formatOfflineFollowUpText(groups),
                    )
                    // Refresh the underlying schedule before showing the handoff so no stale draft bars remain.
                    state = state.copy(
                        notice = draftPublishedNotice(published.told),
                        error = null,
                        undo = null,
                        loading = true,
                        adminDataFresh = false,
                    )
                    reloadAfterScheduleChange(keepNotice = true)
                    updateScheduleDraftIfCurrent(current.kind, current.month) {
                        it.copy(publishing = false, error = null, changed = false, publishedHandoff = handoff)
                    }
                } else {
                    endScheduleDraft(draftPublishedNotice(published.told))
                }
                return@launch
            }
            val failure = result.exceptionOrNull() ?: return@launch
            if (returnToPairingIfConnectionWasCleared(failure)) return@launch
            when (publishDraftFailure(failure)) {
                PublishDraftFailure.PUBLISHED_ALREADY -> endScheduleDraft(PUBLISHED_ALREADY_TEXT)
                PublishDraftFailure.CHANGED -> showDraftAgain(current) { it.copy(changed = true) }
                PublishDraftFailure.UNCERTAIN -> showDraftAgain(current, uncertain = true) { it.copy(error = readable(failure)) }
                PublishDraftFailure.REFUSED -> updateScheduleDraftIfCurrent(current.kind, current.month) {
                    it.copy(publishing = false, error = readable(failure))
                }
            }
        }
    }

    /** Reads the names again after a Publish that did not end well, and shows them as [with] says why. */
    private suspend fun showDraftAgain(
        shown: ScheduleDraftUiState,
        /** The answer to Publish did not come, so it may have gone through. */
        uncertain: Boolean = false,
        with: (ScheduleDraftUiState) -> ScheduleDraftUiState,
    ) {
        if (adminAccess.blocksOnceAsked(state.session?.mode)) return
        val result = captureRequest { api.scheduleDraft(shown.kind, shown.month) }
        result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return }
        val detail = result.getOrNull()
        if (uncertain && detail != null && wentThrough(detail)) {
            endScheduleDraft(draftPublishedNotice(told = 0))
            return
        }
        // What the Overview and the Schedule hold may be from before the Publish.
        if (uncertain && detail == null) numbersChangedHere(AdminNumber.SCHEDULE)
        updateScheduleDraftIfCurrent(shown.kind, shown.month) {
            val again = it.copy(publishing = false, detail = detail ?: it.detail)
            when {
                detail != null -> with(again)
                uncertain -> again.copy(error = PUBLISH_UNCERTAIN_TEXT)
                else -> again.copy(error = result.exceptionOrNull()?.let(::readable))
            }
        }
    }

    /** The month is published: the dialog closes, and the schedule is read again as everybody sees it now. */
    private suspend fun endScheduleDraft(notice: String) {
        state = state.copy(
            scheduleDraft = null,
            notice = notice,
            error = null,
            undo = null,
            loading = true,
            adminDataFresh = false,
        )
        reloadAfterScheduleChange(keepNotice = true)
    }

    fun undoLastScheduleChange() {
        val undo = state.undo?.takeIf { it.notice == state.notice } ?: return
        if (state.loading || !hasCurrentScope(undo.receipt.kind.swapScope())) return
        if (blockInsecureAdminAccess(state.session?.mode)) return
        state = state.copy(undo = null, notice = null, error = null, loading = true)
        viewModelScope.launch {
            try {
                val receipt = undo.receipt
                val redo = restoreRevision(receipt.kind, receipt.weekId, receipt.revisionId, receipt.stateToken)
                val notice = "The change was undone."
                state = state.copy(
                    notice = notice,
                    undo = redo?.let { ScheduleUndoUiState(it, notice) },
                    adminDataFresh = false,
                )
                reloadAfterScheduleChange(keepNotice = true)
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                state = state.copy(
                    error = scheduleUndoFailureMessage(error) ?: readable(error),
                    adminDataFresh = false,
                )
                reloadAfterScheduleChange(changed = error.mayHaveBeenSaved(), keepError = true)
            }
        }
    }

    private suspend fun restoreRevision(
        kind: ScheduleHistoryKind,
        weekId: String?,
        revisionId: String,
        expectedToken: String,
    ): ScheduleUndoReceipt? = when (kind) {
        ScheduleHistoryKind.MEETING_WEEK ->
            api.restoreWeekRevision(requireNotNull(weekId), revisionId, expectedToken)
        ScheduleHistoryKind.SERVICE_MONTH -> api.restoreServiceRevision(revisionId, expectedToken)
        ScheduleHistoryKind.SUPPORT_MONTH -> api.restoreSupportRevision(revisionId, expectedToken)
    }

    /**
     * Reads the schedule again after a choice, a restore or an undo; [changed] unless WordPress
     * refused it. Until then Requests keeps its number, so its row on the Overview does not go and
     * come back at every choice. Without an answer the number is not known: a choice for a part
     * somebody can't do closes their notice. Nor is the schedule when an older load is still under
     * way, which brings it as it was before the choice.
     */
    private suspend fun reloadAfterScheduleChange(changed: Boolean = true, keepNotice: Boolean = false, keepError: Boolean = false) {
        val before = scheduleReads.sent
        loadConnectedData(keepNotice = keepNotice, keepError = keepError, scheduleOnly = true)
        if (!changed || scheduleReads.shown > before) return
        numbersChangedHere(AdminNumber.PUBLISHER_NOTICES)
        if (fullLoadsRunning > 0) numbersChangedHere(AdminNumber.SCHEDULE)
    }

    private fun loadScheduleHistory(target: ScheduleHistoryTarget, keepError: Boolean = false) {
        viewModelScope.launch {
            try {
                val history = when (target.kind) {
                    ScheduleHistoryKind.MEETING_WEEK -> api.weekRevisions(requireNotNull(target.weekId))
                    ScheduleHistoryKind.SERVICE_MONTH ->
                        api.serviceRevisions(requireNotNull(target.month), requireNotNull(target.year))
                    ScheduleHistoryKind.SUPPORT_MONTH ->
                        api.supportRevisions(requireNotNull(target.month), requireNotNull(target.year))
                }
                updateScheduleHistoryIfCurrent(target) {
                    it.copy(loading = false, history = history, error = it.error.takeIf { keepError })
                }
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                if (returnToPairingIfConnectionWasCleared(error)) return@launch
                // A plugin without the history routes answers WordPress's own 404.
                val message = if (error.isMissingRoute()) {
                    SCHEDULE_HISTORY_UPDATE_MESSAGE
                } else {
                    readable(error)
                }
                updateScheduleHistoryIfCurrent(target) {
                    it.copy(loading = false, error = if (keepError) it.error ?: message else message)
                }
            }
        }
    }

    private fun updateScheduleHistoryIfCurrent(
        target: ScheduleHistoryTarget,
        transform: (ScheduleHistoryUiState) -> ScheduleHistoryUiState,
    ) {
        val current = state.scheduleHistory ?: return
        if (current.target == target) state = state.copy(scheduleHistory = transform(current))
    }

    private suspend fun loadConnectedData(
        keepNotice: Boolean = false,
        keepError: Boolean = false,
        automatic: Boolean = false,
        /**
         * After a schedule edit only the profile, schedule and own assignments
         * can have changed. Reloading just those keeps an edit to about five
         * requests instead of the ten to fifteen of a full load. The server
         * allows each phone 480 reads and 60 changes per 15 minutes.
         */
        scheduleOnly: Boolean = false,
        /** With [scheduleOnly]: the group reports are loaded too (they carry a flag a phone without a schedule needs). */
        withFieldService: Boolean = false,
    ) {
        val sent = state.adminOverview.changes
        changesAtLastLoad = sent
        fullLoadsRunning += 1
        try {
            loadConnectedDataNow(keepNotice, keepError, automatic, scheduleOnly, withFieldService)
        } finally {
            fullLoadsRunning -= 1
            // Whatever the outcome, the person has now seen the connected app
            // load once, so the one-time notification ask may follow.
            connectedLoadFinished = true
            // The group's month asked for meanwhile (or by the load itself as it ended) is read now.
            readPendingGroupMonth()
            continueInboxRequest()
            readAskedMessages()
            endAskedRead()
            // Beside the load, so that the notices never wait for what is to be approved.
            if (!scheduleOnly) refreshNoticeProposalsOnBoard()
            // Beside the load, not in it: the screens never wait for these numbers.
            if (!scheduleOnly) readAdminOverview(askOlderPlugin = !automatic)
            // What was changed here while it ran is not in its answers.
            if (state.adminOverview.changes > sent) readOutdatedNumbers()
        }
    }

    /**
     * Reads again, quietly, what the Overview and More say of which the last read failed, or that was
     * changed here since it was read ([AdminOverviewUiState.outdated]). As More opens, and after a
     * change whose answer does not bring the number that goes with it. [alsoMissed], as More opens:
     * also what the last load asked for and did not get ([AdminOverviewUiState.missed]).
     */
    private fun readOutdatedNumbers(alsoMissed: Boolean = false) {
        val overview = state.adminOverview
        // A load that is under way asks for those again itself.
        val missed = if (alsoMissed && fullLoadsRunning == 0) overview.missed else emptySet()
        val readAgain = overview.read == AdminOverviewRead.FAILED ||
            overview.outdated(AdminNumber.ATTENDANCE) || overview.outdated(AdminNumber.REPORTS) ||
            overview.outdated(AdminNumber.NOTICES_TO_APPROVE)
        if (!readAgain && missed.isEmpty() && AdminNumber.entries.none(overview::outdated)) return
        val session = api.currentSession() ?: return
        if (state.session?.deviceId != session.deviceId) return
        if (blockInsecureAdminAccess(session.mode)) return
        // Every change to these is followed by a read, so one under way knows of the last.
        if (readAgain && !jobs.isActive(ViewModelJobSlot.ADMIN_OVERVIEW)) readAdminOverview()
        val loading = readOutdatedSchedule(missed = AdminNumber.SCHEDULE in missed)
        // A publisher's phone reads everything with its schedule.
        if (loading && session.mode == DeviceMode.PARTICIPANT) return
        fun again(number: AdminNumber) = overview.outdated(number) || number in missed
        if (again(AdminNumber.HALL_CLEANING)) refreshHallDutiesQuietly(session.deviceId)
        val cardRequests = AdminNumber.CARD_REQUESTS in missed ||
            (overview.outdated(AdminNumber.CARD_REQUESTS) && state.answersCardRequests())
        if (cardRequests && !state.territoryActionSaving) readCardRequestsAgain(session.deviceId)
        if (again(AdminNumber.NOTICE_BOARD)) {
            viewModelScope.launch {
                val messages = captureRequest { messagesIfChanged(session.server) }.getOrNull() ?: return@launch
                if (!answerArrivedTooLate(session)) showMessages(session.deviceId, messages, overview.changes)
            }
        }
    }

    /**
     * The part of [readOutdatedNumbers] that is the schedule, with which both numbers of Requests
     * come, or the last load [missed] it. Not while a load runs: as it ends it looks here again,
     * unless it was sent after the change. True when it is being read again now.
     */
    private fun readOutdatedSchedule(missed: Boolean = false): Boolean {
        val overview = state.adminOverview
        if (!missed && !overview.outdated(AdminNumber.SCHEDULE) && !state.requestsOutdated()) return false
        val onItsWay = fullLoadsRunning > 0 && changesAtLastLoad >= overview.changes
        if (state.loading || onItsWay) return false
        state = state.copy(loading = true, adminDataFresh = false)
        viewModelScope.launch { loadConnectedData(keepNotice = true, keepError = true, scheduleOnly = true) }
        return true
    }

    /** [readCardRequests] on its own; the Overview says meanwhile that it is checking. */
    private fun readCardRequestsAgain(deviceId: String) {
        fun reading(count: Int) {
            cardRequestReads = count
            state = state.copy(adminOverview = state.adminOverview.copy(cardRequestsReading = count > 0))
        }
        reading(cardRequestReads + 1)
        viewModelScope.launch {
            try {
                readCardRequests(deviceId)
            } finally {
                reading(cardRequestReads - 1)
            }
        }
    }

    /**
     * Reads the numbers of an administrator's Overview and More screens, quietly: no loading bar
     * and no error, since each screen says for itself when a number is missing. Read as a full
     * load ends, and after a save that changes one of them. A plugin that has no such route is
     * asked again only by a refresh the person starts ([askOlderPlugin]).
     */
    private fun readAdminOverview(askOlderPlugin: Boolean = false) {
        val session = api.currentSession() ?: return
        if (session.mode != DeviceMode.ADMIN || state.session?.deviceId != session.deviceId) return
        if (state.adminOverview.read == AdminOverviewRead.OLDER_PLUGIN && !askOlderPlugin) return
        if (blockInsecureAdminAccess(session.mode) { readAdminOverview(askOlderPlugin) }) return
        val generation = ++adminOverviewGeneration
        val sent = state.adminOverview.changes
        jobs.replace(ViewModelJobSlot.ADMIN_OVERVIEW, viewModelScope.launch {
            val result = captureRequest { api.adminOverview() }
            result.exceptionOrNull()?.let { if (returnToPairingIfConnectionWasCleared(it)) return@launch }
            if (answerArrivedTooLate(session)) return@launch
            // Asked for again meanwhile: that answer knows more.
            if (generation != adminOverviewGeneration) return@launch
            state = state.copy(adminOverview = state.adminOverview.afterRead(result, sent))
        })
    }

    private suspend fun loadConnectedDataNow(
        keepNotice: Boolean,
        keepError: Boolean,
        automatic: Boolean,
        scheduleOnly: Boolean,
        withFieldService: Boolean,
    ) {
        lastLoadStartedAt = SystemClock.elapsedRealtime()
        val loadStartedAt = lastLoadStartedAt
        // Before GET /territory-servant goes out: a servant change after this point is newer.
        val servantGeneration = territoryServantGeneration
        // The same for GET /my-territories and a publisher's own return or request.
        val personalGeneration = personalTerritoriesGeneration
        // And for GET /assignments and the publisher's own public witnessing shifts.
        val witnessingChangesBefore = witnessingChanges
        // And for GET /me and the family's answer to the request for its emergency info.
        val emergencyAnswersBefore = emergencyInfoAnswers
        // And for the numbers of the Overview and More that are changed here.
        val sent = state.adminOverview.changes
        val scheduleRead = scheduleReads.send()
        val session = api.currentSession()
        if (session == null) {
            disposeTerritoryDetail(cancelRequest = true)
            clearConnectionLocalData()
            state = AppUiState(
                textScale = state.textScale,
                error = api.startupRecoveryError?.userMessage
                    ?: MOBILE_PAIRING_REQUIRED_MESSAGE,
            )
            return
        }
        if (adminAccess.blocksOnceAsked(session.mode)) return
        if (state.startupLoad) {
            // restoreSavedCopy clears savedCopyPending as it settles, so that alone says where the
            // saved copy is; an earlier load's finished meter says nothing about this one.
            startupMeter = startupMeterAtLoadStart(
                savedCopyPending = state.savedCopyPending,
                scheduleApplies = session.mode == DeviceMode.PARTICIPANT || canViewSchedule(session.scopes),
                assignmentsApply = canViewOwnAssignments(session.scopes),
            )
        }
        try {
            // The congregation/site date can be one day ahead of or behind a
            // travelling phone. Fetch that guard band as complete Monday–Sunday
            // weeks, then let the signed assignment overview's site timezone
            // choose "today".
            val deviceToday = LocalDate.now()
            val (from, to) = mobileScheduleDateRange(deviceToday)
            coroutineScope {
                if (session.mode == DeviceMode.PARTICIPANT) {
                    loadParticipantData(
                        deviceId = session.deviceId,
                        from = from,
                        to = to,
                        includeOwnAssignments = canViewOwnAssignments(session.scopes),
                        keepNotice = keepNotice,
                        keepError = keepError,
                        automatic = automatic,
                        servantGeneration = servantGeneration,
                        personalGeneration = personalGeneration,
                        witnessingChangesBefore = witnessingChangesBefore,
                        emergencyAnswersBefore = emergencyAnswersBefore,
                        sent = sent,
                        scheduleRead = scheduleRead,
                        scheduleOnly = scheduleOnly,
                    )
                } else {
                    // A successful /me response may narrow the live scopes before the
                    // stored credential expires. Keep honoring that narrower view on
                    // later refreshes, including when /me is temporarily unavailable.
                    val priorEffectiveScopes = state.profile?.scopes ?: session.scopes
                    val loadPlan = connectedLoadPlan(priorEffectiveScopes).let { plan ->
                        if (scheduleOnly) plan.afterScheduleEdit(withFieldService) else plan
                    }
                    val wantSelfReports = if (!scheduleOnly && loadPlan.ownAssignments && reportPromptWanted()) {
                        true
                    } else {
                        false
                    }
                    val wavePlan = adminStartupWavePlan(
                        loadPlan = loadPlan,
                        scheduleOnly = scheduleOnly,
                        withFieldService = withFieldService,
                        wantSelfReports = wantSelfReports,
                    )
                    if (!scheduleOnly) {
                        jobs.cancel(ViewModelJobSlot.SECONDARY_LOAD)
                    }
                    // Wave 1: at most MAX_PARALLEL_REQUESTS (4) critical requests so Overview and
                    // Schedule commit in one network round trip before secondary tabs settle.
                    val profileRequest = async { captureRequest { fetchProfile(session.deviceId) } }
                    val scheduleRequest = if (wavePlan.wave1Schedule) {
                        async { captureRequest { fetchSchedule(session.deviceId, from, to, scheduleRead) } }
                    } else {
                        null
                    }
                    val assignmentsRequest = if (wavePlan.wave1OwnAssignments) {
                        async { captureRequest { fetchOwnAssignments(session.deviceId, from, to) } }
                    } else {
                        null
                    }
                    // Among the first four, which go at once: the pinned notice's files come after it.
                    val messagesRequest = if (wavePlan.wave1Messages) {
                        async { captureRequest { messagesIfChanged(session.server) } }
                    } else {
                        null
                    }
                    val fieldServiceAsk = fieldServiceRequest(state, YearMonth.now())
                    val fieldServiceRequest = if (wavePlan.wave1FieldService) {
                        async { captureRequest { fetchFieldService(fieldServiceAsk.period) } }
                    } else {
                        null
                    }
                    val profileResult = profileRequest.await()
                    val scheduleResult = scheduleRequest?.await()
                    noteStartupMeter { it.copy(scheduleSettled = true) }
                    val assignmentsResult = assignmentsRequest?.await()
                    noteStartupMeter { it.copy(assignmentsSettled = true) }
                    val messagesResult = messagesRequest?.await()
                    val fieldServiceResult = fieldServiceRequest?.await()
                    val remindersRead = readRemindersForLoad(session.deviceId, assignmentsResult)
                    val current = api.currentSession()
                    if (current == null) {
                        disposeTerritoryDetail(cancelRequest = true)
                        clearConnectionLocalData()
                        state = AppUiState(
                            textScale = state.textScale,
                            error = api.startupRecoveryError?.userMessage
                                ?: MOBILE_PAIRING_REQUIRED_MESSAGE,
                        )
                        return@coroutineScope
                    }
                    if (current.deviceId != session.deviceId) return@coroutineScope
                    if (adminAccess.blocksOnceAsked(session.mode)) return@coroutineScope

                    val loadedProfile = profileAfterEmergencyAnswer(
                        profileResult.getOrNull(),
                        answeredSince = emergencyInfoAnswers != emergencyAnswersBefore,
                    )
                    val effectiveScopes = loadedProfile?.scopes
                        ?: state.profile?.scopes
                        ?: current.scopes
                    val schedulePermitted = canViewSchedule(effectiveScopes)
                    val assignmentsPermitted = canViewOwnAssignments(effectiveScopes)
                    val territoriesPermitted = canViewTerritoryCards(effectiveScopes)
                    val fieldServicePermitted = canViewFieldService(effectiveScopes)
                    val territoryRequestsPermitted = canRequestTerritories(effectiveScopes)
                    val fieldServiceFailure = fieldServiceResult?.exceptionOrNull()
                    val fieldServiceAuthorizationLost = fieldServiceFailure is ApiException &&
                        (
                            fieldServiceFailure.status == 401 ||
                                fieldServiceFailure.status == 403 ||
                                fieldServiceFailure.status == 404
                        )
                    val directoryPermitted = canViewDirectory(effectiveScopes)
                    val emergencyPermitted = canViewEmergency(effectiveScopes)
                    val openPersonalId = state.territoryDetail?.territoryId
                    val personalDetailKept = openPersonalId != null &&
                        state.personalTerritories?.cards?.any { it.territoryId == openPersonalId } == true
                    val territoryDetailKept = when {
                        state.territoryServant != null -> territoryDetailStillAllocated(state.territoryServant!!.portfolio, state.territoryDetail)
                        personalDetailKept -> true
                        else -> territoriesPermitted
                    }
                    if (!territoryDetailKept) {
                        disposeTerritoryDetail(cancelRequest = true)
                    }

                    // A load sent later, after a choice say, is shown already: this one's schedule and
                    // own assignments are from before it.
                    val olderSchedule = state.schedule != null && scheduleReads.isOlder(scheduleRead)
                    // So are the publisher's shifts when they changed meanwhile; they are read again below.
                    val shiftsChanged = witnessingChanges != witnessingChangesBefore
                    val olderAssignments = loadKeepsShownAssignments(state.ownAssignments, olderSchedule, shiftsChanged)
                    val scheduleLoaded = scheduleResult?.isSuccess == true && !olderSchedule
                    if (scheduleLoaded) scheduleReads.show(scheduleRead)
                    val loadedSchedule = scheduleResult?.getOrNull()
                        ?.takeIf { schedulePermitted && !olderSchedule }
                    val contextualAssignmentsResult = assignmentsResult?.map { assignments ->
                        loadedSchedule?.let { schedule ->
                            assignments.withScheduleContext(schedule)
                        } ?: assignments
                    }
                    val firstFailure = listOf(
                        fieldServiceFailure,
                        assignmentsResult?.exceptionOrNull().takeUnless { olderAssignments },
                        scheduleResult?.exceptionOrNull().takeUnless { olderSchedule },
                        profileResult.exceptionOrNull(),
                    ).firstOrNull { it != null }
                    // Messages are extra: a failure keeps the last ones, and only the Notice board says so.
                    val loadedMessages = messagesResult?.getOrNull()
                    val noticesMissing = noticesMissingAfterLoad(state.noticesMissing, messagesResult)
                    if (loadedMessages != null) messagesReadStartedAt = loadStartedAt
                    val scheduleAfterLoad = when {
                        !schedulePermitted -> null
                        loadedSchedule != null -> loadedSchedule
                        else -> state.schedule
                    }
                    // Keep existing secondary state between Wave 1 and Wave 2 unless scope was revoked.
                    val fieldServiceAfterLoad = when {
                        !fieldServicePermitted || fieldServiceAuthorizationLost -> null
                        else -> fieldServiceResult?.getOrNull() ?: state.fieldService
                    }
                    val emergencyAfterWave1 = if (emergencyPermitted) state.emergency else null
                    val available = availableTabs(
                        effectiveScopes,
                        loadedMessages?.canSend ?: state.canSendMessages(),
                        current.mode == DeviceMode.ADMIN,
                        canPlanHallDuties = state.hallDuties?.canEdit == true,
                        // Without this a reload hid the Coordinator's or Secretary's connect links.
                        canManageConnectLinks = current.mode == DeviceMode.ADMIN &&
                            (loadedProfile ?: state.profile)?.appRole in CONNECT_LINK_ROLES,
                        isTerritoryServant = state.territoryServant != null,
                        hasPersonalTerritories = state.personalTerritories != null,
                        canUsePublicWitnessing = (loadedProfile ?: state.profile)?.publicWitnessing == true,
                        canUseMaintenance = (loadedProfile ?: state.profile)?.maintenance == true,
                        // Requests stays while WordPress still sends this phone notices with the
                        // schedule (or should have), or still says its account answers auxiliary
                        // pioneer applications.
                        canSeeRequests = requestsShownAfterLoad(
                            administrator = current.mode == DeviceMode.ADMIN,
                            scopes = effectiveScopes,
                            schedule = scheduleAfterLoad,
                            profile = loadedProfile ?: state.profile,
                            overview = state.adminOverview,
                        ),
                        canManageConnections = current.mode == DeviceMode.ADMIN,
                        // Both stay while WordPress still says so with the schedule (or, for the
                        // meetings, with the group reports a phone without a schedule loads).
                        canManageFieldServiceMeetings = current.mode == DeviceMode.ADMIN &&
                            (
                                scheduleAfterLoad?.canManageFieldServiceMeetings == true ||
                                    fieldServiceAfterLoad?.canManageFieldServiceMeetings == true
                                ),
                        canManageShepherding = shepherdingAccess(
                            administrator = current.mode == DeviceMode.ADMIN,
                            profileSays = (loadedProfile ?: state.profile)?.canManageShepherding == true,
                            scheduleSays = scheduleAfterLoad?.canManageShepherding == true,
                            deviceSecure = state.deviceSecure,
                        ) != ShepherdingAccess.NONE,
                        canManageGroupVisits = current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.canManageGroupVisits == true,
                        canViewAttendance = (loadedProfile ?: state.profile).opensAttendance(),
                        // Without this a reload moved the Coordinator off Special events.
                        canManageSpecialEvents = current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.canManageSpecialEvents == true,
                        // Or someone who only reads it off the Notice board.
                        canReadNotices = loadedMessages != null ||
                            state.copy(noticesMissing = noticesMissing).canReadNotices(effectiveScopes),
                        // Without this a reload moved the account off Families.
                        canManageFamilies = emergencyAfterWave1?.canManageEmergency == true,
                    )
                    val nextProfile = loadedProfile ?: state.profile
                    val wave2Tabs = if (wavePlan.hasWave2) wavePlan.wave2Tabs else emptySet()
                    state = state.withAttendanceFor(
                        administrator = current.mode == DeviceMode.ADMIN,
                        scopes = effectiveScopes,
                        profile = nextProfile,
                    ).copy(
                        session = current.toAppSession(),
                        profile = loadedProfile ?: state.profile,
                        noticesMissing = noticesMissing,
                        privacyNotice = privacyNoticeAfterProfile(
                            shown = state.privacyNotice,
                            loaded = loadedProfile,
                            acknowledgedRevision = state.privacyNoticeAcknowledgedRevision,
                        ),
                        savedParticipantId = state.savedParticipantId.takeIf { loadedProfile == null },
                        schedule = scheduleAfterLoad,
                        scheduleRevision = if (scheduleLoaded) {
                            nextScheduleRevision(state.scheduleRevision)
                        } else {
                            state.scheduleRevision
                        },
                        ownAssignments = when {
                            !assignmentsPermitted -> null
                            olderAssignments -> state.ownAssignments
                            contextualAssignmentsResult?.isSuccess == true ->
                                contextualAssignmentsResult.getOrNull()
                            else -> state.ownAssignments.afterFailedRead(loadedProfile)
                        },
                        territories = state.territories.takeIf { territoriesPermitted },
                        territoryRequests = state.territoryRequests.takeIf { territoryRequestsPermitted },
                        territoryRequestCards = state.territoryRequestCards.takeIf { territoryRequestsPermitted },
                        directory = state.directory.takeIf { directoryPermitted },
                        emergency = emergencyAfterWave1,
                        emergencyManage = if (emergencyAfterWave1?.canManageEmergency == true) {
                            state.emergencyManage
                        } else {
                            EmergencyManageUiState()
                        },
                        families = state.families.takeIf { AppTab.FAMILIES in available },
                        territoryDetail = state.territoryDetail.takeIf { territoryDetailKept },
                        editingPublicTalkId = state.editingPublicTalkId.takeIf { id ->
                            scheduleAfterLoad?.canManagePublicTalks == true &&
                                scheduleAfterLoad.publicTalks.any { it.id == id }
                        },
                        addingPublicTalk = state.addingPublicTalk && scheduleAfterLoad?.canManagePublicTalks == true,
                        visitPeopleStart = state.visitPeopleStart.takeIf { state.addingPublicTalk && scheduleAfterLoad?.canManagePublicTalks == true },
                        // One that is being published hears WordPress's own answer.
                        scheduleDraft = state.scheduleDraft?.takeIf { it.publishing || scheduleAfterLoad?.drafts != null },
                        publicTalkExport = state.publicTalkExport.takeIf { scheduleAfterLoad?.canExportPublicTalks == true },
                        awayTalkExport = state.awayTalkExport.takeIf { scheduleAfterLoad?.canExportPublicTalks == true },
                        publicTalkProgramme = state.publicTalkProgramme.takeIf {
                            scheduleAfterLoad?.canManagePublicTalkProgramme == true
                        },
                        // Gone with their screens, open dialogs included.
                        fieldServiceMeetings = state.fieldServiceMeetings.takeIf { AppTab.FIELD_SERVICE_MEETINGS in available },
                        shepherding = state.shepherding.takeIf {
                            shepherdingAccess(
                                administrator = current.mode == DeviceMode.ADMIN,
                                profileSays = nextProfile?.canManageShepherding == true,
                                scheduleSays = scheduleAfterLoad?.canManageShepherding == true,
                                deviceSecure = state.deviceSecure,
                            ) == ShepherdingAccess.SHOWN
                        },
                        groupVisits = state.groupVisits.takeIf { current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.canManageGroupVisits == true },
                        specialEvents = state.specialEvents.takeIf { AppTab.SPECIAL_EVENTS in available },
                        publicWitnessing = state.publicWitnessing.takeIf { AppTab.PUBLIC_WITNESSING in available },
                        maintenance = state.maintenance.takeIf { AppTab.MAINTENANCE in available },
                        tab = state.tab.takeIf { it in available }
                            ?: defaultTab(effectiveScopes, administrator = current.mode == DeviceMode.ADMIN),
                        loading = false,
                        startupLoad = false,
                        fieldServiceLoading = if (wavePlan.wave2FieldService) true else state.fieldServiceLoading,
                        secondaryTabsLoading = state.secondaryTabsLoading + wave2Tabs,
                        secondaryTabErrors = state.secondaryTabErrors - wave2Tabs,
                        pairing = false,
                        error = if (keepError) {
                            state.error
                        } else {
                            firstFailure?.takeUnless { it is IOException }?.let { loadFailureMessage(it, automatic) }
                        },
                        offlineMessage = (firstFailure as? IOException)?.let { loadFailureMessage(it, automatic) },
                        offline = firstFailure is IOException,
                        // A warning stays until it is dismissed, also when the app refreshes by itself.
                        notice = if (keepNotice || state.noticeWarning) state.notice else null,
                        noticeWarning = state.noticeWarning,
                        savedScheduleAt = savedCopyTimeAfterLoad(
                            state.savedScheduleAt,
                            permitted = schedulePermitted,
                            loaded = scheduleResult?.isSuccess == true,
                        ),
                        savedOverviewAt = savedCopyTimeAfterLoad(
                            state.savedOverviewAt,
                            permitted = assignmentsPermitted,
                            loaded = assignmentsResult?.isSuccess == true,
                        ),
                        adminDataFresh = profileResult.isSuccess &&
                            (scheduleLoaded || (olderSchedule && state.adminDataFresh)),
                        reminders = remindersShownAfterLoad(remindersRead),
                    ).withFullLoadFieldService(
                        allowed = fieldServicePermitted && !fieldServiceAuthorizationLost,
                        answer = fieldServiceResult,
                        picked = fieldServiceAsk.picked,
                        drafts = fieldServiceDraftState,
                    ).withNumbersRead(
                        *numbersLoaded(
                            schedule = scheduleLoaded,
                            hallCleaning = false,
                            cardRequests = false,
                        ),
                        sent = sent,
                    ).withNumbersMissed(
                        AdminNumber.SCHEDULE to scheduleResult?.takeUnless { olderSchedule },
                        AdminNumber.NOTICE_BOARD to messagesResult,
                    ).withValidatedTerritoryDialog().withValidatedDirectoryDialog()
                    if (!(fieldServicePermitted && !fieldServiceAuthorizationLost)) {
                        if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
                    } else {
                        fieldServiceResult?.getOrNull()?.let { fieldServiceDraftState = fieldServiceDraftState.prunedFor(it) }
                    }
                    // At once, so that no screen says in between that a number could not be loaded.
                    if (state.adminOverview.changes > sent) readOutdatedSchedule()
                    if (fieldServiceResult?.isSuccess == true) {
                        state = state.withGroupReportsRead(sent).withoutOldReminders(System.currentTimeMillis())
                    }
                    loadedMessages?.let { showMessages(current.deviceId, it, sent) }
                    // Connect opened before the profile said this phone makes connect links.
                    if (state.connectLinksStillToLoad()) refreshConnectLinks()
                    if (state.attendanceStillToLoad(attendanceWeek(), LocalDate.now())) loadAttendanceMonths(force = false)
                    // A full reload (back to the app, say) brings an open meetings or calls screen up to date too.
                    if (!scheduleOnly) {
                        if (state.tab == AppTab.FIELD_SERVICE_MEETINGS) refreshFieldServiceMeetings()
                        if (state.tab == AppTab.SHEPHERDING) {
                            if (state.canManageShepherding()) refreshShepherding()
                            if (state.canManageGroupVisits()) refreshGroupVisits()
                        }
                        if (state.tab == AppTab.SPECIAL_EVENTS) refreshSpecialEvents()
                        if (state.tab == AppTab.FAMILIES) refreshFamilies()
                        if (state.tab == AppTab.PUBLIC_WITNESSING) refreshPublicWitnessing()
                        if (state.tab == AppTab.MAINTENANCE) refreshMaintenance()
                        // The notices came with the schedule; the applications have their own list.
                        if (state.tab == AppTab.REQUESTS) refreshAuxiliaryApplications()
                    }
                    if (state.pioneerSummaryReadAfterLoad(scheduleOnly, pioneerSummaryAnswers.awaiting)) loadPioneerHoursSummary()
                    forgetSavedCopiesNotPermitted(schedulePermitted, assignmentsPermitted)
                    if (assignmentsPermitted && assignmentsResult?.isSuccess == true && !olderAssignments) {
                        onAssignmentsRead(current.deviceId, remindersRead?.accessState)
                        val loadedAssignments = loadedOwnAssignments(assignmentsResult.getOrNull(), from, to)
                        withContext(Dispatchers.IO) {
                            notificationCoordinator.refreshNow(loadedAssignments, remindersRead?.accessState, current.deviceId)
                        }
                    }
                    if (shiftsChanged && assignmentsPermitted) viewModelScope.launch { rereadOwnAssignments(session) }
                    if (state.session?.deviceId != current.deviceId) return@coroutineScope
                    // Wave 2: non-blocking secondary tab load after Wave 1 commits.
                    if (wavePlan.hasWave2) {
                        val secondaryJob = viewModelScope.launch {
                            loadAdminSecondaryData(
                                session = current,
                                loadPlan = loadPlan,
                                scheduleOnly = scheduleOnly,
                                fieldServiceAsk = fieldServiceAsk,
                                wavePlan = wavePlan,
                                profileResult = profileResult,
                                servantGeneration = servantGeneration,
                                personalGeneration = personalGeneration,
                                sent = sent,
                                automatic = automatic,
                                remindersAccessState = remindersRead?.accessState,
                            )
                        }
                        jobs.replace(ViewModelJobSlot.SECONDARY_LOAD, secondaryJob)
                    }
                }
            }
        } catch (error: CancellationException) {
            throw error
        } catch (error: Exception) {
            val current = api.currentSession()
            if (current != null && current.deviceId != session.deviceId) return
            state = if (current == null) {
                disposeTerritoryDetail(cancelRequest = true)
                clearConnectionLocalData()
                AppUiState(
                    textScale = state.textScale,
                    error = api.startupRecoveryError?.userMessage ?: readable(error),
                )
            } else {
                if (adminAccess.blocksOnceAsked(current.mode)) return
                state.copy(
                    session = current.toAppSession(),
                    loading = false,
                    startupLoad = false,
                    secondaryTabsLoading = emptySet(),
                    pairing = false,
                    error = error.takeUnless { it is IOException }?.let { loadFailureMessage(it, automatic) },
                    offlineMessage = (error as? IOException)?.let { loadFailureMessage(it, automatic) },
                    offline = error is IOException,
                    swap = null,
                    adminDataFresh = false,
                )
            }
            if (current != null && state.session != null) {
                syncOfflineMaps(current.deviceId, canViewTerritoryCards(current.scopes), loadedTerritories = null)
            }
        }
    }

    /**
     * Wave 2 of an administrator load: fetches secondary tabs and background feeds without
     * blocking Wave 1's Overview/Schedule commit. Failures stay scoped to their own tabs and
     * never disturb primary screens or active user edits.
     */
    private suspend fun loadAdminSecondaryData(
        session: MobileSession,
        loadPlan: ConnectedLoadPlan,
        scheduleOnly: Boolean,
        fieldServiceAsk: FieldServiceRequest,
        wavePlan: StartupWavePlan,
        profileResult: Result<DeviceProfile>,
        servantGeneration: Long,
        personalGeneration: Long,
        sent: Int,
        automatic: Boolean,
        remindersAccessState: BackgroundCredentialAccessState?,
    ) {
        val wave2Tabs = wavePlan.wave2Tabs
        try {
            coroutineScope {
                val territoriesRequest = if (wavePlan.wave2Territories) {
                    async { captureRequest { api.territoryPortfolio() } }
                } else {
                    null
                }
                val fieldServiceRequest = if (wavePlan.wave2FieldService) {
                    async { captureRequest { fetchFieldService(fieldServiceAsk.period) } }
                } else {
                    null
                }
                val territoryRequestsRequest = if (wavePlan.wave2TerritoryRequests) {
                    async { captureRequest { api.territoryRequests() } }
                } else {
                    null
                }
                val directoryRequest = if (wavePlan.wave2Directory) {
                    async { captureRequest { api.directory() } }
                } else {
                    null
                }
                val emergencyRequest = if (wavePlan.wave2Emergency) {
                    async { captureRequest { api.emergencyFamilies() } }
                } else {
                    null
                }
                val inboxTicket = inboxFeedOrder.ticket()
                val inboxRequest = if (!scheduleOnly && loadPlan.ownAssignments) {
                    async { captureRequest { inboxIfChanged(session.server, session.deviceId) } }
                } else {
                    null
                }
                val hallDutiesRequest = if (wavePlan.wave2HallDuties) {
                    async { captureRequest { api.hallDuties() } }
                } else {
                    null
                }
                val territoryServantRequest = if (wavePlan.wave2TerritoryServant) {
                    async { captureRequest { api.territoryServant() } }
                } else {
                    null
                }
                val personalTerritoriesRequest = if (wavePlan.wave2PersonalTerritories) {
                    async { personalTerritoriesIfOffered(profileResult) }
                } else {
                    null
                }
                val selfReportsRequest = if (wavePlan.wave2SelfReports) {
                    async { captureRequest { api.selfReports() } }
                } else {
                    null
                }
                val territoriesResult = territoriesRequest?.await()
                val fieldServiceResult = fieldServiceRequest?.await()
                val territoryRequestsResult = territoryRequestsRequest?.await()
                val directoryResult = directoryRequest?.await()
                val emergencyResult = emergencyRequest?.await()
                val inboxResult = inboxRequest?.await()
                val hallDutiesResult = hallDutiesRequest?.await()
                val territoryServantResult = territoryServantRequest?.await()
                val personalTerritoriesResult = personalTerritoriesRequest?.await()
                val selfReportsResult = selfReportsRequest?.await()

                val current = api.currentSession()
                if (current == null) {
                    disposeTerritoryDetail(cancelRequest = true)
                    clearConnectionLocalData()
                    state = AppUiState(
                        textScale = state.textScale,
                        error = api.startupRecoveryError?.userMessage
                            ?: MOBILE_PAIRING_REQUIRED_MESSAGE,
                    )
                    return@coroutineScope
                }
                if (current.deviceId != session.deviceId) return@coroutineScope
                if (adminAccess.blocksOnceAsked(session.mode)) return@coroutineScope

                val effectiveScopes = state.profile?.scopes ?: current.scopes
                val territoriesPermitted = canViewTerritoryCards(effectiveScopes)
                val fieldServicePermitted = canViewFieldService(effectiveScopes)
                val territoryRequestsPermitted = canRequestTerritories(effectiveScopes)
                val directoryPermitted = canViewDirectory(effectiveScopes)
                val emergencyPermitted = canViewEmergency(effectiveScopes)
                val territoryFailure = territoriesResult?.exceptionOrNull()
                val territoryAuthorizationLost = territoryFailure is ApiException &&
                    (
                        territoryFailure.status == 401 ||
                            territoryFailure.status == 403 ||
                            territoryFailure.status == 404
                    )
                val fieldServiceFailure = fieldServiceResult?.exceptionOrNull()
                val fieldServiceAuthorizationLost = fieldServiceFailure is ApiException &&
                    (
                        fieldServiceFailure.status == 401 ||
                            fieldServiceFailure.status == 403 ||
                            fieldServiceFailure.status == 404
                    )
                val territoryRequestsFailure = territoryRequestsResult?.exceptionOrNull()
                val territoryRequestsAuthorizationLost = territoryRequestsFailure is ApiException &&
                    (
                        territoryRequestsFailure.status == 401 ||
                            territoryRequestsFailure.status == 403 ||
                            territoryRequestsFailure.status == 404
                    )
                val directoryFailure = directoryResult?.exceptionOrNull()
                val directoryAuthorizationLost = directoryFailure is ApiException &&
                    (
                        directoryFailure.status == 401 ||
                            directoryFailure.status == 403 ||
                            directoryFailure.status == 404
                    )
                val emergencyFailure = emergencyResult?.exceptionOrNull()
                val emergencyAuthorizationLost = emergencyFailure is ApiException &&
                    (
                        emergencyFailure.status == 401 ||
                            emergencyFailure.status == 403 ||
                            emergencyFailure.status == 404
                    )
                val loadedTerritories = territoriesResult?.getOrNull()
                    ?.takeIf { territoriesPermitted }
                val detailStillAllocated = territoryDetailStillAllocated(
                    portfolio = loadedTerritories,
                    detail = state.territoryDetail,
                )
                val territoryServant = loadedTerritoryServant(territoryServantResult, servantGeneration)
                val cardRequestsResult = if (territoryServant != null) territoryServantResult else territoryRequestsResult
                val personalTerritories = loadedPersonalTerritories(personalTerritoriesResult, personalGeneration)
                val openPersonalId = state.territoryDetail?.territoryId
                val personalDetailKept = openPersonalId != null &&
                    personalTerritories?.cards?.any { it.territoryId == openPersonalId } == true
                val territoryDetailKept = when {
                    territoryServant != null -> territoryDetailStillAllocated(territoryServant.portfolio, state.territoryDetail)
                    personalDetailKept -> true
                    else -> territoriesPermitted &&
                        !territoryAuthorizationLost &&
                        !(territoriesResult?.isSuccess == true && !detailStillAllocated)
                }
                if (!territoryDetailKept) {
                    disposeTerritoryDetail(cancelRequest = true)
                }
                if (territoryServant == null) {
                    jobs.cancel(ViewModelJobSlot.TERRITORY_RECORD)
                }
                val hallDuties = hallDutiesAfterLoad(state.hallDuties, hallDutiesResult)
                val scheduleAfterLoad = state.schedule
                val currentMonth = YearMonth.now()
                val fieldServicePeriodUnchanged =
                    fieldServiceRequest(state, currentMonth).period == fieldServiceAsk.period
                val effectiveFieldServiceResult = fieldServiceResult.takeIf { fieldServicePeriodUnchanged }
                val fieldServiceAfterLoad = when {
                    !fieldServicePermitted || fieldServiceAuthorizationLost -> null
                    else -> effectiveFieldServiceResult?.getOrNull() ?: state.fieldService
                }
                val emergencyAfterLoad = when {
                    !emergencyPermitted || emergencyAuthorizationLost -> null
                    else -> emergencyResult?.getOrNull() ?: state.emergency
                }
                val available = availableTabs(
                    effectiveScopes,
                    state.canSendMessages(),
                    current.mode == DeviceMode.ADMIN,
                    canPlanHallDuties = hallDuties?.canEdit == true,
                    canManageConnectLinks = current.mode == DeviceMode.ADMIN &&
                        state.profile?.appRole in CONNECT_LINK_ROLES,
                    isTerritoryServant = territoryServant != null,
                    hasPersonalTerritories = personalTerritories != null,
                    canUsePublicWitnessing = state.profile?.publicWitnessing == true,
                    canUseMaintenance = state.profile?.maintenance == true,
                    canSeeRequests = requestsShownAfterLoad(
                        administrator = current.mode == DeviceMode.ADMIN,
                        scopes = effectiveScopes,
                        schedule = scheduleAfterLoad,
                        profile = state.profile,
                        overview = state.adminOverview,
                    ),
                    canManageConnections = current.mode == DeviceMode.ADMIN,
                    canManageFieldServiceMeetings = current.mode == DeviceMode.ADMIN &&
                        (
                            scheduleAfterLoad?.canManageFieldServiceMeetings == true ||
                                fieldServiceAfterLoad?.canManageFieldServiceMeetings == true
                            ),
                    canManageShepherding = shepherdingAccess(
                        administrator = current.mode == DeviceMode.ADMIN,
                        profileSays = state.profile?.canManageShepherding == true,
                        scheduleSays = scheduleAfterLoad?.canManageShepherding == true,
                        deviceSecure = state.deviceSecure,
                    ) != ShepherdingAccess.NONE,
                    canManageGroupVisits = current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.canManageGroupVisits == true,
                    canViewAttendance = state.profile.opensAttendance(),
                    canManageSpecialEvents = current.mode == DeviceMode.ADMIN && scheduleAfterLoad?.canManageSpecialEvents == true,
                    canReadNotices = state.canReadNotices(effectiveScopes),
                    canManageFamilies = emergencyAfterLoad?.canManageEmergency == true,
                )
                val tabErrorUpdates = buildMap<AppTab, String?> {
                    if (territoriesResult != null || territoryRequestsResult != null) {
                        val failure = territoryFailure.takeUnless { territoryAuthorizationLost }
                            ?: territoryRequestsFailure.takeUnless { territoryRequestsAuthorizationLost }
                        put(AppTab.TERRITORIES, failure?.let { loadFailureMessage(it, automatic) })
                    }
                    if (effectiveFieldServiceResult != null) {
                        val failure = fieldServiceFailure.takeUnless { fieldServiceAuthorizationLost }
                        put(AppTab.FIELD_SERVICE, failure?.let { loadFailureMessage(it, automatic) })
                    }
                    if (directoryResult != null) {
                        val failure = directoryFailure.takeUnless { directoryAuthorizationLost }
                        put(AppTab.DIRECTORY, failure?.let { loadFailureMessage(it, automatic) })
                    }
                    if (emergencyResult != null) {
                        val failure = emergencyFailure.takeUnless { emergencyAuthorizationLost }
                        put(AppTab.EMERGENCY, failure?.let { loadFailureMessage(it, automatic) })
                    }
                    if (hallDutiesResult != null) {
                        val hallFailure = hallDutiesResult.exceptionOrNull()
                            ?.takeUnless { it is ApiException && it.status == 404 }
                        put(AppTab.HALL_DUTIES, hallFailure?.let { loadFailureMessage(it, automatic) })
                    }
                }
                state = state.copy(
                    territories = when {
                        !territoriesPermitted || territoryAuthorizationLost -> null
                        territoriesResult?.isSuccess == true -> loadedTerritories
                        else -> state.territories
                    },
                    territoryRequests = when {
                        !territoryRequestsPermitted || territoryRequestsAuthorizationLost -> null
                        territoryRequestsResult?.isSuccess == true ->
                            territoryRequestsResult.getOrNull()?.requests
                        else -> state.territoryRequests
                    },
                    territoryRequestCards = when {
                        !territoryRequestsPermitted || territoryRequestsAuthorizationLost -> null
                        territoryRequestsResult?.isSuccess == true ->
                            territoryRequestsResult.getOrNull()?.cards
                        else -> state.territoryRequestCards
                    },
                    directory = when {
                        !directoryPermitted || directoryAuthorizationLost -> null
                        directoryResult?.isSuccess == true ->
                            directoryResult.getOrNull()
                        else -> state.directory
                    },
                    emergency = emergencyAfterLoad,
                    emergencyManage = if (emergencyAfterLoad?.canManageEmergency == true) {
                        state.emergencyManage
                    } else {
                        EmergencyManageUiState()
                    },
                    families = state.families.takeIf { AppTab.FAMILIES in available },
                    territoryDetail = state.territoryDetail.takeIf { territoryDetailKept },
                    territoryServant = territoryServant,
                    territoryServantUnanswered = territoryServantUnanswered(territoryServantResult),
                    cardRequests = state.cardRequests.afterLoad(read = cardRequestsResult?.isSuccess == true),
                    personalTerritories = personalTerritories,
                    territoryRecord = state.territoryRecord.takeIf { territoryServant != null },
                    selfReports = selfReportsAfterLoad(
                        state.selfReports,
                        selfReportsResult,
                        canSendOwnReports(effectiveScopes),
                    ),
                    hallDuties = hallDuties,
                    editingHallWeek = state.editingHallWeek.takeIf { week ->
                        hallDuties?.canEdit == true && hallDuties.weeks.any { it.weekStart == week }
                    },
                    hallDutyFill = state.hallDutyFill.takeIf { hallDuties?.canEdit == true },
                    fieldServiceMeetings = state.fieldServiceMeetings.takeIf { AppTab.FIELD_SERVICE_MEETINGS in available },
                    tab = resolveSecondaryWaveTab(
                        currentTab = state.tab,
                        available = available,
                        scopes = effectiveScopes,
                        administrator = current.mode == DeviceMode.ADMIN,
                    ),
                    fieldServiceLoading = if (wavePlan.wave2FieldService) false else state.fieldServiceLoading,
                    secondaryTabsLoading = state.secondaryTabsLoading - wave2Tabs,
                    secondaryTabErrors = mergeSecondaryTabErrors(state.secondaryTabErrors, tabErrorUpdates),
                ).withFullLoadFieldService(
                    allowed = fieldServicePermitted && !fieldServiceAuthorizationLost,
                    answer = effectiveFieldServiceResult,
                    picked = fieldServiceAsk.picked,
                    drafts = fieldServiceDraftState,
                ).withNumbersRead(
                    *numbersLoaded(
                        schedule = false,
                        hallCleaning = hallDutiesResult?.isSuccess == true,
                        // A servant's list that was changed or read meanwhile is newer than this load's.
                        cardRequests = cardRequestsResult?.isSuccess == true &&
                            (territoryServant == null || territoryServantGeneration == servantGeneration),
                    ),
                    sent = sent,
                ).withNumbersMissed(
                    AdminNumber.HALL_CLEANING to hallDutiesResult,
                    AdminNumber.CARD_REQUESTS to
                        (territoryServantResult?.takeIf(::territoryServantUnanswered) ?: cardRequestsResult),
                ).withValidatedTerritoryDialog().withValidatedDirectoryDialog()
                if (!(fieldServicePermitted && !fieldServiceAuthorizationLost)) {
                    if (fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
                } else {
                    effectiveFieldServiceResult?.getOrNull()?.let { fieldServiceDraftState = fieldServiceDraftState.prunedFor(it) }
                }
                if (effectiveFieldServiceResult?.isSuccess == true) {
                    state = state.withGroupReportsRead(sent).withoutOldReminders(System.currentTimeMillis())
                }
                inboxResult?.getOrNull()?.let { showInbox(current.deviceId, it, inboxTicket) }
                if (state.tab == AppTab.FAMILIES && AppTab.FAMILIES in available && state.families == null) {
                    refreshFamilies()
                }
                syncReportReminderAfterLoad(current.deviceId, selfReportsResult, remindersAccessState)
                if (state.session?.deviceId != current.deviceId) return@coroutineScope
                syncOfflineMaps(
                    deviceId = current.deviceId,
                    territoriesPermitted = territoriesPermitted && !territoryAuthorizationLost,
                    loadedTerritories = loadedTerritories.takeIf { territoriesResult?.isSuccess == true },
                )
            }
        } catch (error: CancellationException) {
            throw error
        } finally {
            if (state.session?.deviceId == session.deviceId && (wave2Tabs.any { it in state.secondaryTabsLoading } || (wavePlan.wave2FieldService && state.fieldServiceLoading))) {
                state = state.copy(
                    fieldServiceLoading = if (wavePlan.wave2FieldService) false else state.fieldServiceLoading,
                    secondaryTabsLoading = state.secondaryTabsLoading - wave2Tabs,
                )
            }
        }
    }

    /** Loads territory portfolio/requests/servant on demand when Territories opens before Wave 2 settles. */
    private fun refreshTerritoriesTab() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.loading || AppTab.TERRITORIES in state.secondaryTabsLoading) return
        val scopes = state.effectiveScopes()
        val servantGeneration = territoryServantGeneration
        val personalGeneration = personalTerritoriesGeneration
        val sent = state.adminOverview.changes
        state = state.copy(
            secondaryTabsLoading = state.secondaryTabsLoading + AppTab.TERRITORIES,
            secondaryTabErrors = state.secondaryTabErrors - AppTab.TERRITORIES,
        )
        viewModelScope.launch {
            try {
                coroutineScope {
                    val territoriesRequest = if (canViewTerritoryCards(scopes)) {
                        async { captureRequest { api.territoryPortfolio() } }
                    } else {
                        null
                    }
                    val requestsRequest = if (canRequestTerritories(scopes)) {
                        async { captureRequest { api.territoryRequests() } }
                    } else {
                        null
                    }
                    val servantRequest = async { captureRequest { api.territoryServant() } }
                    val territoriesResult = territoriesRequest?.await()
                    val requestsResult = requestsRequest?.await()
                    val servantResult = servantRequest.await()
                    val current = api.currentSession()
                    if (current == null || current.deviceId != session.deviceId) return@coroutineScope
                    if (adminAccess.blocksOnceAsked(session.mode)) return@coroutineScope
                    val effectiveScopes = state.profile?.scopes ?: current.scopes
                    val permitted = canViewTerritoryCards(effectiveScopes)
                    val requestsPermitted = canRequestTerritories(effectiveScopes)
                    val failure = territoriesResult?.exceptionOrNull()
                    val authLost = failure is ApiException && (failure.status == 401 || failure.status == 403 || failure.status == 404)
                    val reqFailure = requestsResult?.exceptionOrNull()
                    val reqAuthLost = reqFailure is ApiException && (reqFailure.status == 401 || reqFailure.status == 403 || reqFailure.status == 404)
                    val loadedTerritories = territoriesResult?.getOrNull()?.takeIf { permitted }
                    val territoryServant = loadedTerritoryServant(servantResult, servantGeneration)
                    val cardRequestsResult = if (territoryServant != null) servantResult else requestsResult
                    val personalTerritories = state.personalTerritories
                    val openPersonalId = state.territoryDetail?.territoryId
                    val personalDetailKept = openPersonalId != null &&
                        personalTerritories?.cards?.any { it.territoryId == openPersonalId } == true
                    val detailStillAllocated = territoryDetailStillAllocated(loadedTerritories, state.territoryDetail)
                    val territoryDetailKept = when {
                        territoryServant != null -> territoryDetailStillAllocated(territoryServant.portfolio, state.territoryDetail)
                        personalDetailKept -> true
                        else -> permitted && !authLost && !(territoriesResult?.isSuccess == true && !detailStillAllocated)
                    }
                    if (!territoryDetailKept) disposeTerritoryDetail(cancelRequest = true)
                    if (territoryServant == null) jobs.cancel(ViewModelJobSlot.TERRITORY_RECORD)
                    val tabError = (failure.takeUnless { authLost } ?: reqFailure.takeUnless { reqAuthLost })
                        ?.let { loadFailureMessage(it, automatic = false) }
                    val keepPersonal = personalTerritories.takeIf { personalTerritoriesGeneration == personalGeneration }
                        ?: state.personalTerritories
                    state = state.copy(
                        territories = when {
                            !permitted || authLost -> null
                            territoriesResult?.isSuccess == true -> loadedTerritories
                            else -> state.territories
                        },
                        territoryRequests = when {
                            !requestsPermitted || reqAuthLost -> null
                            requestsResult?.isSuccess == true -> requestsResult.getOrNull()?.requests
                            else -> state.territoryRequests
                        },
                        territoryRequestCards = when {
                            !requestsPermitted || reqAuthLost -> null
                            requestsResult?.isSuccess == true -> requestsResult.getOrNull()?.cards
                            else -> state.territoryRequestCards
                        },
                        territoryDetail = state.territoryDetail.takeIf { territoryDetailKept },
                        territoryServant = territoryServant,
                        territoryServantUnanswered = territoryServantUnanswered(servantResult),
                        cardRequests = state.cardRequests.afterLoad(read = cardRequestsResult?.isSuccess == true),
                        personalTerritories = keepPersonal,
                        territoryRecord = state.territoryRecord.takeIf { territoryServant != null },
                        secondaryTabsLoading = state.secondaryTabsLoading - AppTab.TERRITORIES,
                        secondaryTabErrors = mergeSecondaryTabErrors(
                            state.secondaryTabErrors,
                            mapOf(AppTab.TERRITORIES to tabError),
                        ),
                    ).withNumbersRead(
                        *numbersLoaded(
                            schedule = false,
                            hallCleaning = false,
                            cardRequests = cardRequestsResult?.isSuccess == true &&
                                (territoryServant == null || territoryServantGeneration == servantGeneration),
                        ),
                        sent = sent,
                    ).withValidatedTerritoryDialog()
                }
            } finally {
                if (state.session?.deviceId == session.deviceId && AppTab.TERRITORIES in state.secondaryTabsLoading) {
                    state = state.copy(secondaryTabsLoading = state.secondaryTabsLoading - AppTab.TERRITORIES)
                }
            }
        }
    }

    /** Loads the publisher directory on demand when Directory opens before Wave 2 settles. */
    private fun refreshDirectoryTab() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.loading || AppTab.DIRECTORY in state.secondaryTabsLoading) return
        if (!canViewDirectory(state.effectiveScopes())) return
        state = state.copy(
            secondaryTabsLoading = state.secondaryTabsLoading + AppTab.DIRECTORY,
            secondaryTabErrors = state.secondaryTabErrors - AppTab.DIRECTORY,
        )
        viewModelScope.launch {
            try {
                val result = captureRequest { api.directory() }
                val current = api.currentSession()
                if (current == null || current.deviceId != session.deviceId) return@launch
                if (adminAccess.blocksOnceAsked(session.mode)) return@launch
                val permitted = canViewDirectory(state.profile?.scopes ?: current.scopes)
                val failure = result.exceptionOrNull()
                val authLost = failure is ApiException && (failure.status == 401 || failure.status == 403 || failure.status == 404)
                val tabError = failure.takeUnless { authLost }?.let { loadFailureMessage(it, automatic = false) }
                state = state.copy(
                    directory = when {
                        !permitted || authLost -> null
                        result.isSuccess -> result.getOrNull()
                        else -> state.directory
                    },
                    secondaryTabsLoading = state.secondaryTabsLoading - AppTab.DIRECTORY,
                    secondaryTabErrors = mergeSecondaryTabErrors(
                        state.secondaryTabErrors,
                        mapOf(AppTab.DIRECTORY to tabError),
                    ),
                ).withValidatedDirectoryDialog()
            } finally {
                if (state.session?.deviceId == session.deviceId && AppTab.DIRECTORY in state.secondaryTabsLoading) {
                    state = state.copy(secondaryTabsLoading = state.secondaryTabsLoading - AppTab.DIRECTORY)
                }
            }
        }
    }

    /** Loads emergency families on demand when Emergency opens before Wave 2 settles. */
    private fun refreshEmergencyTab() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.loading || AppTab.EMERGENCY in state.secondaryTabsLoading) return
        if (!canViewEmergency(state.effectiveScopes())) return
        state = state.copy(
            secondaryTabsLoading = state.secondaryTabsLoading + AppTab.EMERGENCY,
            secondaryTabErrors = state.secondaryTabErrors - AppTab.EMERGENCY,
        )
        viewModelScope.launch {
            try {
                val result = captureRequest { api.emergencyFamilies() }
                val current = api.currentSession()
                if (current == null || current.deviceId != session.deviceId) return@launch
                if (adminAccess.blocksOnceAsked(session.mode)) return@launch
                val permitted = canViewEmergency(state.profile?.scopes ?: current.scopes)
                val failure = result.exceptionOrNull()
                val authLost = failure is ApiException && (failure.status == 401 || failure.status == 403 || failure.status == 404)
                val emergencyAfter = when {
                    !permitted || authLost -> null
                    else -> result.getOrNull() ?: state.emergency
                }
                val tabError = failure.takeUnless { authLost }?.let { loadFailureMessage(it, automatic = false) }
                state = state.copy(
                    emergency = emergencyAfter,
                    emergencyManage = if (emergencyAfter?.canManageEmergency == true) {
                        state.emergencyManage
                    } else {
                        EmergencyManageUiState()
                    },
                    secondaryTabsLoading = state.secondaryTabsLoading - AppTab.EMERGENCY,
                    secondaryTabErrors = mergeSecondaryTabErrors(
                        state.secondaryTabErrors,
                        mapOf(AppTab.EMERGENCY to tabError),
                    ),
                )
            } finally {
                if (state.session?.deviceId == session.deviceId && AppTab.EMERGENCY in state.secondaryTabsLoading) {
                    state = state.copy(secondaryTabsLoading = state.secondaryTabsLoading - AppTab.EMERGENCY)
                }
            }
        }
    }

    /** Loads the hall cleaning plan on demand when Hall duties opens before Wave 2 settles. */
    private fun refreshHallDutiesTab() {
        val session = api.currentSession() ?: return
        if (blockInsecureAdminAccess(session.mode)) return
        if (state.loading || AppTab.HALL_DUTIES in state.secondaryTabsLoading) return
        val sent = state.adminOverview.changes
        state = state.copy(
            secondaryTabsLoading = state.secondaryTabsLoading + AppTab.HALL_DUTIES,
            secondaryTabErrors = state.secondaryTabErrors - AppTab.HALL_DUTIES,
        )
        viewModelScope.launch {
            try {
                val result = captureRequest { api.hallDuties() }
                val current = api.currentSession()
                if (current == null || current.deviceId != session.deviceId) return@launch
                if (adminAccess.blocksOnceAsked(session.mode)) return@launch
                val hallDuties = hallDutiesAfterLoad(state.hallDuties, result)
                val tabError = result.exceptionOrNull()
                    ?.takeUnless { it is ApiException && it.status == 404 }
                    ?.let { loadFailureMessage(it, automatic = false) }
                state = state.copy(
                    hallDuties = hallDuties,
                    editingHallWeek = state.editingHallWeek.takeIf { week ->
                        hallDuties?.canEdit == true && hallDuties.weeks.any { it.weekStart == week }
                    },
                    hallDutyFill = state.hallDutyFill.takeIf { hallDuties?.canEdit == true },
                    secondaryTabsLoading = state.secondaryTabsLoading - AppTab.HALL_DUTIES,
                    secondaryTabErrors = mergeSecondaryTabErrors(
                        state.secondaryTabErrors,
                        mapOf(AppTab.HALL_DUTIES to tabError),
                    ),
                ).withNumbersRead(
                    *numbersLoaded(
                        schedule = false,
                        hallCleaning = result.isSuccess,
                        cardRequests = false,
                    ),
                    sent = sent,
                ).withNumbersMissed(AdminNumber.HALL_CLEANING to result)
            } finally {
                if (state.session?.deviceId == session.deviceId && AppTab.HALL_DUTIES in state.secondaryTabsLoading) {
                    state = state.copy(secondaryTabsLoading = state.secondaryTabsLoading - AppTab.HALL_DUTIES)
                }
            }
        }
    }

    /**
     * This phone's profile. While it may see the schedule, its participant id is kept with
     * the saved copy, so its own rows are marked when it next starts offline; a phone linked
     * to nobody keeps none.
     */
    private suspend fun fetchProfile(deviceId: String): DeviceProfile =
        api.profile().also { profile ->
            val participantId = profile.participant.id?.trim()?.takeIf {
                it.isNotEmpty() && canViewSchedule(profile.scopes)
            }
            if (participantId != null) {
                keepSavedCopy(deviceId, OfflineSnapshotStore.Kind.PARTICIPANT, participantId)
            } else {
                viewModelScope.launch(Dispatchers.IO) {
                    try {
                        offlineSnapshot.remove(OfflineSnapshotStore.Kind.PARTICIPANT)
                    } catch (_: Throwable) {
                        // Best-effort cleanup of a stale offline participant snapshot.
                    }
                }
            }
        }

    /** The schedule, also kept as this phone's saved copy, unless a [read] sent later is shown already. */
    private suspend fun fetchSchedule(deviceId: String, from: String, to: String, read: Long): Schedule {
        val response = api.scheduleWithRaw(from, to)
        if (!scheduleReads.isOlder(read)) keepSavedCopy(deviceId, OfflineSnapshotStore.Kind.SCHEDULE, response.raw)
        return response.value
    }

    /** The phone's own assignments, also kept as the Overview's saved copy. */
    private suspend fun fetchOwnAssignments(deviceId: String, from: String, to: String): OwnAssignments {
        val changesBefore = witnessingChanges
        val response = api.ownAssignmentsWithRaw(from, to)
        // The publisher's shifts changed meanwhile: they are read again, and that answer is kept.
        if (witnessingChanges == changesBefore) keepSavedCopy(deviceId, OfflineSnapshotStore.Kind.ASSIGNMENTS, response.raw)
        return response.value
    }

    /**
     * Keep [raw] as the saved copy in the background, so the load never waits
     * on Keystore. Only while [deviceId] is still this phone's connection: a
     * disconnect or new pairing during the load must not leave its data behind.
     */
    /** Keeps the notices for offline use, without the elders' ones ([JsonCodec.messagesForSavedCopy]). */
    private fun keepSavedNotices(deviceId: String, raw: String) {
        runCatching { JsonCodec.messagesForSavedCopy(raw) }.getOrNull()
            ?.let { keepSavedCopy(deviceId, OfflineSnapshotStore.Kind.MESSAGES, it) }
    }

    private fun keepSavedCopy(deviceId: String, kind: OfflineSnapshotStore.Kind, raw: String) {
        if (!state.storage.keepOfflineCopy) return
        val eraseCount = offlineSnapshot.eraseCount()
        viewModelScope.launch(Dispatchers.IO) {
            // Only a copy the phone can keep helps; a storage problem never fails the load.
            try {
                // Turned off meanwhile, or another connection now: keep nothing. The
                // connection on screen tells cheaply before saving; only a copy actually
                // written is rechecked against the stored session (a Keystore decrypt),
                // since a disconnect erases local data before it replaces the screen.
                if (!state.storage.keepOfflineCopy || state.session?.deviceId != deviceId) return@launch
                val written = offlineSnapshot.save(deviceId, kind, raw, ifEraseCount = eraseCount)
                if (written && api.currentSession()?.deviceId != deviceId) offlineSnapshot.remove(kind)
            } catch (_: Throwable) {
                // Storage trouble must not fail the load.
            }
        }
    }

    private suspend fun forgetSavedCopiesNotPermitted(schedulePermitted: Boolean, assignmentsPermitted: Boolean) {
        withContext(Dispatchers.IO) {
            if (!schedulePermitted) {
                offlineSnapshot.remove(OfflineSnapshotStore.Kind.SCHEDULE)
                // Whose rows the saved schedule marks goes with the schedule itself.
                offlineSnapshot.remove(OfflineSnapshotStore.Kind.PARTICIPANT)
            }
            if (!assignmentsPermitted) offlineSnapshot.remove(OfflineSnapshotStore.Kind.ASSIGNMENTS)
        }
    }

    /**
     * Show the copy saved on this phone while the first load runs, so the
     * Overview and schedule open with a weak or no connection. A fresh answer
     * that arrives first wins; changes still need fresh data (adminDataFresh).
     */
    /** Move the first load's progress bar. A later refresh leaves it alone. */
    private fun noteStartupMeter(transform: (StartupMeter) -> StartupMeter) {
        if (!state.startupLoad) return
        val next = transform(startupMeter)
        if (next != startupMeter) startupMeter = next
    }

    private fun restoreSavedCopy(session: MobileSession) {
        if (!state.storage.keepOfflineCopy) {
            // Left by a run that ended before it was erased, or by an older version.
            viewModelScope.launch(Dispatchers.IO) {
                try {
                    if (offlineSnapshot.sizeBytes() > 0 && !state.storage.keepOfflineCopy) offlineSnapshot.clear()
                } catch (_: Exception) {
                    // The next start tries again.
                }
            }
            return
        }
        // Only the schedule and the Overview are saved; a phone allowed neither has nothing to wait for.
        if (!canViewSchedule(session.scopes) && !canViewOwnAssignments(session.scopes)) return
        // Until it has been read, a start screen waits for it rather than starting its animation.
        state = state.copy(savedCopyPending = true)
        viewModelScope.launch {
            try {
                val noticesRead = async { restoredNotices(session.deviceId) }
                val restored = withContext(Dispatchers.IO) {
                    fun <T> read(kind: OfflineSnapshotStore.Kind, permitted: Boolean, parse: (String) -> T): Pair<T, String>? {
                        if (!permitted) return null
                        val saved = runCatching { offlineSnapshot.load(session.deviceId, kind) }.getOrNull() ?: return null
                        // A copy this app version can no longer read is dropped, not shown.
                        return runCatching { parse(saved.raw) to saved.savedAt }
                            .onFailure { offlineSnapshot.remove(kind) }
                            .getOrNull()
                    }
                    Triple(
                        read(OfflineSnapshotStore.Kind.SCHEDULE, canViewSchedule(session.scopes)) { JsonCodec.schedule(it) },
                        read(OfflineSnapshotStore.Kind.ASSIGNMENTS, canViewOwnAssignments(session.scopes)) {
                            JsonCodec.ownAssignments(it)
                        },
                        read(OfflineSnapshotStore.Kind.PARTICIPANT, canViewSchedule(session.scopes)) {
                            it.trim().also { id -> require(id.isNotEmpty()) }
                        },
                    )
                }
                val (restoredMessages, restoredPreviews) = noticesRead.await()
                // Known at once, or a notice this person opened would show again until the next load.
                val restoredOpened = if (restoredMessages == null) {
                    emptySet()
                } else {
                    withContext(Dispatchers.IO) { CongregationMessageInbox.opened(getApplication(), session.deviceId, restoredMessages) }
                }
                val (schedule, assignments, participant) = restored
                if (schedule == null && assignments == null && participant == null && restoredMessages == null) return@launch
                if (state.session?.deviceId != session.deviceId) return@launch
                if (
                    withContext(Dispatchers.IO) { insecureAdminAccessMessage(session.mode) } != null &&
                    adminAccess.reasonOnceAsked(session.mode) != null
                ) {
                    return@launch
                }
                // Checked again after the last suspension: a disconnect meanwhile replaced the state.
                if (state.session?.deviceId != session.deviceId) return@launch
                val plan = planSavedCopyRestore(state, session.scopes, schedule, assignments, participant?.first)
                if (plan == null && (restoredMessages == null || state.messages != null)) return@launch
                state = state.copy(
                    schedule = plan?.schedule ?: state.schedule,
                    scheduleRevision = if (plan?.schedule != null) {
                        nextScheduleRevision(state.scheduleRevision)
                    } else {
                        state.scheduleRevision
                    },
                    ownAssignments = plan?.assignments
                        ?.let { own -> plan.context?.let { own.withScheduleContext(it) } ?: own }
                        ?: state.ownAssignments,
                    messages = state.messages ?: restoredMessages,
                    noticePreviews = restoredPreviews + state.noticePreviews,
                    messagesFromSavedCopy = state.messagesFromSavedCopy || (state.messages == null && restoredMessages != null),
                    hiddenMessageIds = if (state.messages == null) state.hiddenMessageIds + restoredOpened else state.hiddenMessageIds,
                    savedScheduleAt = plan?.scheduleSavedAt ?: state.savedScheduleAt,
                    savedOverviewAt = plan?.overviewSavedAt ?: state.savedOverviewAt,
                    savedParticipantId = plan?.participantId ?: state.savedParticipantId,
                    adminDataFresh = state.adminDataFresh && plan?.schedule == null,
                )
            } finally {
                noteStartupMeter { it.copy(savedCopySettled = true) }
                state = state.copy(savedCopyPending = false)
            }
        }
    }

    /** The saved notices, and the pinned one's files with them, so that they stand there at once and nothing moves down for them. */
    private suspend fun restoredNotices(deviceId: String): Pair<CongregationMessages?, Map<String, NoticePreview>> {
        val messages = withContext(Dispatchers.IO) {
            val saved = runCatching { offlineSnapshot.load(deviceId, OfflineSnapshotStore.Kind.MESSAGES) }.getOrNull()
                ?: return@withContext null
            runCatching { JsonCodec.congregationMessages(saved.raw).stillShowing(wordPressUtcNow()) }
                .onFailure { offlineSnapshot.remove(OfflineSnapshotStore.Kind.MESSAGES) }
                .getOrNull()
        }
        if (messages == null) {
            // Without the notice its files are not shown, and nothing else would take them away.
            withContext(Dispatchers.IO) { runCatching { offlineSnapshot.keepOnlyPinnedFiles(pinnedFileIds.orEmpty()) } }
            return null to emptyMap()
        }
        // WordPress's own answer can be here first, and knows better what is pinned.
        if (state.session?.deviceId == deviceId && pinnedFileIds == null) keepOnlyPinnedFiles(deviceId, messages)
        val drawing = viewModelScope.async(Dispatchers.IO) {
            messages.pinnedFiles().mapNotNull { (_, file) ->
                keptPinnedFile(deviceId, file)?.let { file.id to NoticePreview(drawNoticePreview(file, it, getApplication<Application>().cacheDir), it) }
            }.toMap()
        }
        return messages to withTimeoutOrNull(PINNED_FILES_WAIT_MILLIS) { drawing.await() }.orEmpty()
    }

    /** Sizes for Settings' Storage on this phone. */
    fun refreshStorage() {
        viewModelScope.launch {
            val (copy, maps) = withContext(Dispatchers.IO) { offlineSnapshot.sizeBytes() to offlineMaps.sizeBytes() }
            state = state.copy(storage = state.storage.copy(savedCopyBytes = copy, mapsBytes = maps))
        }
    }

    /** Turn the saved copy on or off; off also erases it. */
    fun setKeepOfflineCopy(keep: Boolean) {
        if (!offlineCopyPreference.setKeepCopy(keep)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        val hadSavedCopy = state.storage.savedCopyBytes > 0
        state = state.copy(storage = state.storage.copy(keepOfflineCopy = keep))
        if (!keep) clearSavedCopy(announce = hadSavedCopy)
    }

    /** Change the text size multiplier for the app. */
    fun setTextScale(scale: TextScale) {
        if (state.textScale == scale) return
        if (!textScalePreference.setTextScale(scale)) {
            state = state.copy(error = "The setting could not be saved. Please try again.")
            return
        }
        state = state.copy(textScale = scale)
    }

    /** Erase the saved schedule and Overview; what is on screen stays until the next load. */
    fun clearSavedCopy(announce: Boolean = true) {
        offlineSnapshot.markErased()
        viewModelScope.launch {
            withContext(Dispatchers.IO) { offlineSnapshot.clear() }
            state = state.copy(
                storage = state.storage.copy(savedCopyBytes = 0),
                notice = if (!announce) {
                    state.notice
                } else if (state.storage.keepOfflineCopy) {
                    SAVED_COPY_CLEARED_NOTICE
                } else {
                    SAVED_COPY_OFF_NOTICE
                },
            )
        }
    }

    /** Settings' Delete downloaded maps. */
    fun deleteDownloadedMaps() {
        if (state.offlineMaps.saving) {
            state = state.copy(notice = DOWNLOADED_MAPS_BUSY_NOTICE)
            return
        }
        removeOfflineTerritoryMaps()
        viewModelScope.launch {
            offlineMapsRemoval?.join()
            state = state.copy(storage = state.storage.copy(mapsBytes = 0), notice = DOWNLOADED_MAPS_DELETED_NOTICE)
        }
    }

    private suspend fun loadParticipantData(
        deviceId: String,
        from: String,
        to: String,
        includeOwnAssignments: Boolean,
        keepNotice: Boolean,
        keepError: Boolean,
        automatic: Boolean,
        servantGeneration: Long,
        personalGeneration: Long,
        /** [witnessingChanges] before this load's requests went out. */
        witnessingChangesBefore: Int,
        /** [emergencyInfoAnswers] before this load's requests went out. */
        emergencyAnswersBefore: Int,
        /** How many changes had been made here as the load began (see [AdminOverviewUiState]). */
        sent: Int,
        /** This load's read of the schedule, in the order they were sent (see [ScheduleReadOrder]). */
        scheduleRead: Long,
        /** A reload after a change or a refusal: an open Shepherding page is not read again here. */
        scheduleOnly: Boolean = false,
    ) = coroutineScope {
        val loadStartedAt = lastLoadStartedAt
        val wavePlan = participantStartupWavePlan(
            includeOwnAssignments = includeOwnAssignments,
            scheduleOnly = scheduleOnly,
            wantSelfReports = reportPromptWanted(),
        )
        if (!scheduleOnly) {
            jobs.cancel(ViewModelJobSlot.SECONDARY_LOAD)
        }
        // Which group-leader refusals had come in when GET /me answered (see [groupLeaderRefusals]).
        var refusalsWhenProfileAnswered = groupLeaderRefusals
        // Wave 1: at most 4 critical requests so Overview and Schedule render in one network wave.
        val profileRequest = async {
            captureRequest { fetchProfile(deviceId) }.also { refusalsWhenProfileAnswered = groupLeaderRefusals }
        }
        val scheduleRequest = async { captureRequest { fetchSchedule(deviceId, from, to, scheduleRead) } }
        val assignmentsRequest = if (wavePlan.wave1OwnAssignments) {
            async { captureRequest { fetchOwnAssignments(deviceId, from, to) } }
        } else {
            null
        }
        val messagesRequest = async {
            captureRequest { messagesIfChanged(requireNotNull(api.currentSession()).server) }
        }
        val profileResult = profileRequest.await()
        val scheduleResult = scheduleRequest.await()
        noteStartupMeter { it.copy(scheduleSettled = true) }
        val assignmentsResult = assignmentsRequest?.await()
        noteStartupMeter { it.copy(assignmentsSettled = true) }
        val messagesResult = messagesRequest.await()
        if (messagesResult.isSuccess) messagesReadStartedAt = loadStartedAt
        val remindersRead = readRemindersForLoad(deviceId, assignmentsResult)
        val current = api.currentSession()
        if (current == null) {
            clearConnectionLocalData()
            state = AppUiState(
                textScale = state.textScale,
                error = api.startupRecoveryError?.userMessage
                    ?: MOBILE_PAIRING_REQUIRED_MESSAGE,
            )
            return@coroutineScope
        }
        // Another connection replaced this one while it loaded: its answers aren't this phone's now.
        if (current.deviceId != deviceId) return@coroutineScope
        // As in the administrator's load: one sent later is shown already.
        val olderSchedule = state.schedule != null && scheduleReads.isOlder(scheduleRead)
        val shiftsChanged = witnessingChanges != witnessingChangesBefore
        val olderAssignments = loadKeepsShownAssignments(state.ownAssignments, olderSchedule, shiftsChanged)
        val scheduleLoaded = scheduleResult.isSuccess && !olderSchedule
        if (scheduleLoaded) scheduleReads.show(scheduleRead)
        val loadedSchedule = scheduleResult.getOrNull()?.takeUnless { olderSchedule }
        val loadedAssignments = assignmentsResult?.getOrNull()?.let { assignments ->
            loadedSchedule?.let { schedule ->
                assignments.withScheduleContext(schedule)
            } ?: assignments
        }
        val firstFailure = listOf(
            assignmentsResult?.exceptionOrNull().takeUnless { olderAssignments },
            scheduleResult.exceptionOrNull().takeUnless { olderSchedule },
            profileResult.exceptionOrNull(),
        ).firstOrNull { it != null }
        val noticesMissing = noticesMissingAfterLoad(state.noticesMissing, messagesResult)
        // A group's overseer or assistant sees its reports once GET /me has said he leads it, and
        // only while the phone has a screen lock, read as this load ends; a failed /me keeps the
        // profile shown. The month itself is not part of this load: the Field service page reads
        // it when open (below, and as it opens), so opening the app on his phone waits for
        // nothing extra. It stays in memory, never on the phone.
        val deviceSecure = deviceSecurityPolicy.isDeviceSecure()
        val (loadedProfile, groupReportsAllowed) = participantLoadGroupReports(
            answer = profileResult.getOrNull(),
            shown = state.profile,
            refusedSinceAnswer = refusalsWhenProfileAnswered != groupLeaderRefusals,
            sessionScopes = current.scopes,
            deviceSecure = deviceSecure,
        )
        val nextProfile = profileAfterEmergencyAnswer(
            loadedProfile,
            answeredSince = emergencyInfoAnswers != emergencyAnswersBefore,
        )
        val participantScopes = nextProfile?.scopes ?: current.scopes
        // A report PDF on its way or waiting for the share sheet goes with the month.
        if (!groupReportsAllowed && state.holdsGroupReports()) dropGroupReports(dropLeadership = false)
        if (!groupReportsAllowed && fieldServiceDraftState.isNotEmpty()) fieldServiceDraftState = FieldServiceDraftState()
        // An active elder's Shepherding calls, as GET /me says, only while the phone has a screen lock.
        // Preserve previously known secondary-tab visibility while Wave 2 is in flight so open tabs
        // do not jump or close between Wave 1 and Wave 2.
        val shepherdingAfterLoad = shepherdingAccess(
            administrator = current.mode == DeviceMode.ADMIN,
            profileSays = nextProfile?.canManageShepherding == true,
            scheduleSays = false,
            deviceSecure = deviceSecure,
        )
        val available = availableTabs(
            participantScopes,
            messagesResult.getOrNull()?.canSend ?: state.canSendMessages(),
            current.mode == DeviceMode.ADMIN,
            canPlanHallDuties = state.hallDuties?.canEdit == true,
            isTerritoryServant = state.territoryServant != null,
            hasPersonalTerritories = state.personalTerritories != null,
            canUsePublicWitnessing = nextProfile?.publicWitnessing == true,
            canUseMaintenance = nextProfile?.maintenance == true,
            canManageShepherding = shepherdingAfterLoad != ShepherdingAccess.NONE,
            canViewAttendance = nextProfile.opensAttendance(),
            canReadNotices = messagesResult.isSuccess ||
                state.copy(noticesMissing = noticesMissing).canReadNotices(participantScopes),
        )
        state = state.withAttendanceFor(
            administrator = current.mode == DeviceMode.ADMIN,
            scopes = participantScopes,
            profile = nextProfile,
        ).copy(
            session = current.toAppSession(),
            editingPublicTalkId = state.editingPublicTalkId.takeIf { id ->
                val nextSchedule = loadedSchedule ?: state.schedule
                nextSchedule?.canManagePublicTalks == true &&
                    nextSchedule.publicTalks.any { it.id == id }
            },
            addingPublicTalk = state.addingPublicTalk && (loadedSchedule ?: state.schedule)?.canManagePublicTalks == true,
            visitPeopleStart = state.visitPeopleStart.takeIf { state.addingPublicTalk && (loadedSchedule ?: state.schedule)?.canManagePublicTalks == true },
            publicTalkExport = state.publicTalkExport.takeIf { (loadedSchedule ?: state.schedule)?.canExportPublicTalks == true },
            awayTalkExport = state.awayTalkExport.takeIf { (loadedSchedule ?: state.schedule)?.canExportPublicTalks == true },
            publicTalkProgramme = state.publicTalkProgramme.takeIf {
                (loadedSchedule ?: state.schedule)?.canManagePublicTalkProgramme == true
            },
            // The calls and their notes leave memory with the elder's access or the screen lock.
            shepherding = state.shepherding.takeIf { shepherdingAfterLoad == ShepherdingAccess.SHOWN },
            publicWitnessing = state.publicWitnessing.takeIf { AppTab.PUBLIC_WITNESSING in available },
            maintenance = state.maintenance.takeIf { AppTab.MAINTENANCE in available },
            tab = state.tab.takeIf { it in available } ?: defaultTab(participantScopes, administrator = current.mode == DeviceMode.ADMIN),
            profile = nextProfile,
            noticesMissing = noticesMissing,
            privacyNotice = privacyNoticeAfterProfile(
                shown = state.privacyNotice,
                loaded = profileResult.getOrNull(),
                acknowledgedRevision = state.privacyNoticeAcknowledgedRevision,
            ),
            deviceSecure = deviceSecure,
            savedParticipantId = state.savedParticipantId.takeIf { profileResult.isFailure },
            schedule = loadedSchedule ?: state.schedule,
            scheduleRevision = if (scheduleLoaded) {
                nextScheduleRevision(state.scheduleRevision)
            } else {
                state.scheduleRevision
            },
            ownAssignments = when {
                assignmentsRequest == null -> null
                olderAssignments -> state.ownAssignments
                loadedAssignments != null -> loadedAssignments
                else -> state.ownAssignments.afterFailedRead(profileResult.getOrNull())
            },
            loading = false,
            startupLoad = false,
            secondaryTabsLoading = if (wavePlan.hasWave2) {
                state.secondaryTabsLoading + wavePlan.wave2Tabs
            } else {
                state.secondaryTabsLoading
            },
            pairing = false,
            error = if (keepError) {
                state.error
            } else {
                firstFailure?.takeUnless { it is IOException }?.let { loadFailureMessage(it, automatic) }
            },
            offlineMessage = (firstFailure as? IOException)?.let { loadFailureMessage(it, automatic) },
            offline = firstFailure is IOException,
            // A warning stays until it is dismissed, also when the app refreshes by itself.
            notice = if (keepNotice || state.noticeWarning) state.notice else null,
            noticeWarning = state.noticeWarning,
            savedScheduleAt = savedCopyTimeAfterLoad(
                state.savedScheduleAt,
                permitted = true,
                loaded = scheduleResult.isSuccess,
            ),
            savedOverviewAt = savedCopyTimeAfterLoad(
                state.savedOverviewAt,
                permitted = assignmentsRequest != null,
                loaded = assignmentsResult?.isSuccess == true,
            ),
            adminDataFresh = false,
            reminders = remindersShownAfterLoad(remindersRead),
        ).withFullLoadFieldService(allowed = groupReportsAllowed, answer = null, picked = null)
            .withNumbersRead(
                *numbersLoaded(
                    schedule = scheduleLoaded,
                    hallCleaning = false,
                    cardRequests = false,
                ),
                sent = sent,
            )
            .withNumbersMissed(
                AdminNumber.SCHEDULE to scheduleResult.takeUnless { olderSchedule },
                AdminNumber.NOTICE_BOARD to messagesResult,
            )
            .withValidatedTerritoryDialog()
            .withValidatedDirectoryDialog()
        messagesResult.getOrNull()?.let { showMessages(current.deviceId, it, sent) }
        if (assignmentsResult?.isSuccess == true && !olderAssignments) {
            onAssignmentsRead(current.deviceId, remindersRead?.accessState)
            val loadedOwn = loadedOwnAssignments(assignmentsResult.getOrNull(), from, to)
            withContext(Dispatchers.IO) {
                notificationCoordinator.refreshNow(loadedOwn, remindersRead?.accessState, current.deviceId)
            }
        }
        if (shiftsChanged && includeOwnAssignments) viewModelScope.launch { rereadOwnAssignments(current) }
        if (state.session?.deviceId != current.deviceId) return@coroutineScope
        // A full reload (back to the app, say) brings an open Shepherding page up to date too.
        if (!scheduleOnly && state.tab == AppTab.SHEPHERDING && state.canManageShepherding()) refreshShepherding()
        if (!scheduleOnly && state.tab == AppTab.PUBLIC_WITNESSING) refreshPublicWitnessing()
        if (!scheduleOnly && state.tab == AppTab.MAINTENANCE) refreshMaintenance()
        if (state.attendanceStillToLoad(attendanceWeek(), LocalDate.now())) loadAttendanceMonths(force = false)
        if (state.pioneerSummaryReadAfterLoad(scheduleOnly, pioneerSummaryAnswers.awaiting)) loadPioneerHoursSummary()
        // The Field service page is open on a leader's phone: its month is read once this load
        // is over (a refresh never runs beside a load), while the profile kept (GET /me's answer,
        // or the one shown when /me failed) still names his group. Not after WordPress said he
        // leads no group, which could only start a loop of refusals.
        val refusedBefore = groupMonthRefusedBeforeLoad
        groupMonthRefusedBeforeLoad = false
        groupMonthReadPending = !refusedBefore && (groupMonthReadPending || state.groupMonthWantedOnPage())
        if (wavePlan.hasWave2) {
            loadParticipantSecondaryData(
                deviceId = current.deviceId,
                server = current.server,
                includeOwnAssignments = includeOwnAssignments,
                automatic = automatic,
                servantGeneration = servantGeneration,
                personalGeneration = personalGeneration,
                sent = sent,
                profileResult = profileResult,
                accessState = remindersRead?.accessState,
                wavePlan = wavePlan,
            )
        }
    }

    /**
     * Wave 2 of participant startup: loads deferred secondary endpoints (inbox, territory servant,
     * personal territories, hall duties, self reports) without blocking the landing Overview or
     * Schedule screens. Cancellable via [ViewModelJobSlot.SECONDARY_LOAD] on session changes.
     */
    private fun loadParticipantSecondaryData(
        deviceId: String,
        server: String,
        includeOwnAssignments: Boolean,
        automatic: Boolean,
        servantGeneration: Long,
        personalGeneration: Long,
        sent: Int,
        profileResult: Result<DeviceProfile>,
        accessState: BackgroundCredentialAccessState?,
        wavePlan: StartupWavePlan,
    ) {
        jobs.replace(
            ViewModelJobSlot.SECONDARY_LOAD,
            viewModelScope.launch {
                try {
                    coroutineScope {
                        val inboxTicket = inboxFeedOrder.ticket()
                        val inboxRequest = if (includeOwnAssignments) {
                            async { captureRequest { inboxIfChanged(server, deviceId) } }
                        } else {
                            null
                        }
                        val territoryServantRequest = if (wavePlan.wave2TerritoryServant) {
                            async { captureRequest { api.territoryServant() } }
                        } else {
                            null
                        }
                        val personalTerritoriesRequest = if (wavePlan.wave2PersonalTerritories) {
                            async { personalTerritoriesIfOffered(profileResult) }
                        } else {
                            null
                        }
                        // A cleaning coordinator plans hall cleaning on a participant phone too.
                        val hallDutiesRequest = if (wavePlan.wave2HallDuties) {
                            async { captureRequest { api.hallDuties() } }
                        } else {
                            null
                        }
                        val selfReportsRequest = if (includeOwnAssignments && reportPromptWanted()) {
                            async { captureRequest { api.selfReports() } }
                        } else {
                            null
                        }
                        val inboxResult = inboxRequest?.await()
                        val territoryServantResult = territoryServantRequest?.await()
                        val personalTerritoriesResult = personalTerritoriesRequest?.await()
                        val hallDutiesResult = hallDutiesRequest?.await()
                        val selfReportsResult = selfReportsRequest?.await()

                        val current = api.currentSession()
                        if (current == null || current.deviceId != deviceId || state.session?.deviceId != deviceId) {
                            return@coroutineScope
                        }
                        // A publisher ticked as territory servant gets Territories on this participant phone.
                        val territoryServant = loadedTerritoryServant(territoryServantResult, servantGeneration)
                        val personalTerritories = loadedPersonalTerritories(personalTerritoriesResult, personalGeneration)
                        val openPersonalId = state.territoryDetail?.territoryId
                        val personalDetailKept = openPersonalId != null &&
                            personalTerritories?.cards?.any { it.territoryId == openPersonalId } == true
                        if (
                            !personalDetailKept && (
                                territoryServant == null ||
                                    !territoryDetailStillAllocated(territoryServant.portfolio, state.territoryDetail)
                                )
                        ) {
                            disposeTerritoryDetail(cancelRequest = true)
                        }
                        if (territoryServant == null) {
                            jobs.cancel(ViewModelJobSlot.TERRITORY_RECORD)
                        }
                        val hallDuties = hallDutiesAfterLoad(state.hallDuties, hallDutiesResult)
                        val participantScopes = state.profile?.scopes ?: current.scopes
                        val shepherdingAfterLoad = shepherdingAccess(
                            administrator = current.mode == DeviceMode.ADMIN,
                            profileSays = state.profile?.canManageShepherding == true,
                            scheduleSays = false,
                            deviceSecure = state.deviceSecure,
                        )
                        val available = availableTabs(
                            participantScopes,
                            state.canSendMessages(),
                            current.mode == DeviceMode.ADMIN,
                            canPlanHallDuties = hallDuties?.canEdit == true,
                            isTerritoryServant = territoryServant != null,
                            hasPersonalTerritories = personalTerritories != null,
                            canUsePublicWitnessing = state.profile?.publicWitnessing == true,
                            canUseMaintenance = state.profile?.maintenance == true,
                            canManageShepherding = shepherdingAfterLoad != ShepherdingAccess.NONE,
                            canViewAttendance = state.profile.opensAttendance(),
                            canReadNotices = state.canReadNotices(participantScopes),
                        )
                        val secondaryTabOutcomes = buildMap<AppTab, String?> {
                            if (hallDutiesRequest != null) {
                                put(
                                    AppTab.HALL_DUTIES,
                                    hallDutiesResult?.exceptionOrNull()?.let { loadFailureMessage(it, automatic) },
                                )
                            }
                            if (territoryServantRequest != null || personalTerritoriesRequest != null) {
                                val territoriesFailure = territoryServantResult?.exceptionOrNull()
                                    ?: personalTerritoriesResult?.exceptionOrNull()
                                put(
                                    AppTab.TERRITORIES,
                                    territoriesFailure?.let { loadFailureMessage(it, automatic) },
                                )
                            }
                        }
                        state = state.copy(
                            hallDuties = hallDuties,
                            editingHallWeek = state.editingHallWeek.takeIf { week ->
                                hallDuties?.canEdit == true && hallDuties.weeks.any { it.weekStart == week }
                            },
                            hallDutyFill = state.hallDutyFill.takeIf { hallDuties?.canEdit == true },
                            selfReports = selfReportsAfterLoad(state.selfReports, selfReportsResult, canSendOwnReports(participantScopes)),
                            territoryServant = territoryServant,
                            cardRequests = state.cardRequests.afterLoad(read = territoryServantResult?.isSuccess == true),
                            personalTerritories = personalTerritories,
                            territoryRecord = state.territoryRecord.takeIf { territoryServant != null },
                            tab = resolveSecondaryWaveTab(
                                currentTab = state.tab,
                                available = available,
                                scopes = participantScopes,
                                administrator = current.mode == DeviceMode.ADMIN,
                            ),
                            secondaryTabErrors = mergeSecondaryTabErrors(state.secondaryTabErrors, secondaryTabOutcomes),
                        ).withNumbersRead(
                            *numbersLoaded(
                                schedule = false,
                                hallCleaning = hallDutiesResult?.isSuccess == true,
                                cardRequests = territoryServantResult?.isSuccess == true && territoryServantGeneration == servantGeneration,
                            ),
                            sent = sent,
                        ).withNumbersMissed(
                            AdminNumber.HALL_CLEANING to hallDutiesResult,
                            AdminNumber.CARD_REQUESTS to territoryServantResult,
                        ).withValidatedTerritoryDialog()
                        inboxResult?.getOrNull()?.let { showInbox(current.deviceId, it, inboxTicket) }
                        syncReportReminderAfterLoad(current.deviceId, selfReportsResult, accessState)
                    }
                } finally {
                    if (state.session?.deviceId == deviceId) {
                        state = state.copy(secondaryTabsLoading = state.secondaryTabsLoading - wavePlan.wave2Tabs)
                    }
                }
            },
        )
    }

    /** The reminder switches a load read, and the answer about the keys the rest of that load goes by. */
    private class RemindersRead(
        val ticket: Long,
        val reportedSupport: Boolean?,
        val reminders: ParticipantReminderUiState,
        val accessState: BackgroundCredentialAccessState,
    )

    /**
     * Read before a load looks at what is shown now: once it has, it goes on to fill the screens
     * without a wait, so nothing changed meanwhile is overwritten and no emptied screen refilled.
     * Null when the phone is not on [deviceId] any more.
     */
    private suspend fun readRemindersForLoad(
        deviceId: String,
        assignments: Result<OwnAssignments>?,
    ): RemindersRead? {
        val reportedSupport = assignments?.getOrNull()?.let { it.overview != null }
        val support = reportedSupport ?: state.reminders.exactLeadTimesSupported
        val ticket = reminderReads.send()
        return withContext(Dispatchers.IO) {
            val session = api.currentSession()?.takeIf { it.deviceId == deviceId } ?: return@withContext null
            val accessState = api.backgroundCredentialAccessState()
            RemindersRead(ticket, reportedSupport, currentReminderUiState(session, support, accessState), accessState)
        }
    }

    private fun remindersShownAfterLoad(read: RemindersRead?): ParticipantReminderUiState =
        if (read == null) {
            state.reminders
        } else {
            reminderReads.shownAfter(read.ticket, state.reminders, read.reminders, read.reportedSupport)
        }

    /** The territory servant's tools from a full load that started at [startedAt]: see [territoryServantAfterLoad]. */
    private fun loadedTerritoryServant(
        result: Result<TerritoryServantState?>?,
        startedAt: Long,
    ): TerritoryServantState? = territoryServantAfterLoad(
        shown = state.territoryServant,
        result = result,
        changedMeanwhile = territoryServantGeneration != startedAt,
    )

    /** The publisher's own cards from a full load that started at [startedAt]: see [personalTerritoriesAfterLoad]. */
    private fun loadedPersonalTerritories(
        result: Result<PersonalTerritoriesState?>?,
        startedAt: Long,
    ): PersonalTerritoriesState? = personalTerritoriesAfterLoad(
        shown = state.personalTerritories,
        result = result,
        changedMeanwhile = personalTerritoriesGeneration != startedAt,
    )

    /** GET /my-territories when GET /me offers it; null when nothing is known either way. */
    private suspend fun personalTerritoriesIfOffered(
        profile: Result<DeviceProfile>,
    ): Result<PersonalTerritoriesState?>? {
        val loaded = profile.getOrNull() ?: return null
        if (!loaded.personalTerritories) return Result.success(null)
        return captureRequest { api.personalTerritories() }
    }

    private suspend fun <T> captureRequest(block: suspend () -> T): Result<T> = try {
        Result.success(block())
    } catch (error: CancellationException) {
        throw error
    } catch (error: Exception) {
        Result.failure(error)
    }

    /**
     * As [captureRequest], for a request that changes [numbers]: saved, or ended without an answer
     * that says it was not, what the phone has of them is out of date until it is read again.
     */
    private suspend fun <T> captureChange(vararg numbers: AdminNumber, block: suspend () -> T): Result<T> {
        val deviceId = state.session?.deviceId
        val result = captureRequest(block)
        val changed = result.exceptionOrNull()?.mayHaveBeenSaved() ?: true
        if (changed && state.session?.deviceId == deviceId) numbersChangedHere(*numbers)
        return result
    }

    private fun numbersChangedHere(vararg numbers: AdminNumber) {
        state = state.copy(adminOverview = state.adminOverview.changedHere(*numbers))
    }

    private suspend fun rejectInsecureAdminPairing(session: MobileSession): Boolean {
        val blockReason = adminPairingBlockReason(
            mode = session.mode,
            sdkInt = Build.VERSION.SDK_INT,
            deviceSecure = deviceSecurityPolicy.isDeviceSecure(),
        )
        if (blockReason == null) {
            return false
        }
        val cleanupWarning = try {
            api.disconnect()
            clearConnectionLocalData()
            null
        } catch (error: CancellationException) {
            throw error
        } catch (error: Exception) {
            readable(error)
        }
        state = AppUiState(
            textScale = state.textScale,
            error = buildString {
                append(
                    when (blockReason) {
                        AdminPairingBlockReason.ANDROID_VERSION ->
                            ADMIN_ANDROID_VERSION_MESSAGE
                        AdminPairingBlockReason.SCREEN_LOCK ->
                            ADMIN_DEVICE_SECURITY_MESSAGE
                    },
                )
                append(" This admin pairing was cancelled. Ask for a new pairing code after fixing this requirement.")
                if (cleanupWarning != null) {
                    append(' ')
                    append(cleanupWarning)
                }
            },
        )
        return true
    }

    private fun refreshAdminCredentialAccessOnResume(session: MobileSession) {
        jobs.replace(ViewModelJobSlot.ADMIN_CREDENTIAL_ACCESS_REFRESH, viewModelScope.launch {
            val accessState = withContext(Dispatchers.IO) {
                api.backgroundCredentialAccessState()
            }
            if (
                accessState != BackgroundCredentialAccessState.COMPATIBLE &&
                state.session?.deviceId == session.deviceId
            ) {
                blockInsecureAdminAccess(session.mode)
            }
        })
    }

    /**
     * Why this administrator phone may not show its data, or null when it may.
     * No side effects and no wait: it goes by what the key store last answered,
     * so [adminAccess] asks again before it acts on a key that is not good.
     */
    private fun insecureAdminAccessMessage(mode: DeviceMode?): String? {
        if (mode != DeviceMode.ADMIN) {
            return null
        }
        // minSdk (29) already equals LEGACY_ADMIN_MIN_SDK, so no OS-version
        // branch is needed here; pairing-time checks still go through
        // adminPairingBlockReason(sdkInt = ...) for testability.
        return when {
            adminSessionRequiresSecureDevice(
                mode = mode,
                deviceSecure = deviceSecurityPolicy.isDeviceSecure(),
            ) -> ADMIN_DEVICE_SECURITY_MESSAGE
            api.cachedBackgroundCredentialAccessState(mode) !=
                BackgroundCredentialAccessState.COMPATIBLE ->
                ADMIN_CREDENTIAL_REPAIR_MESSAGE
            else -> null
        }
    }

    /**
     * Whether the caller must stop. Keys that the key store did not last call good are asked about
     * again off the main thread before the screens are emptied, and [startAgain] runs if they are
     * good after all. A coroutine waits for that instead: see [AdminAccessGuard.blocksOnceAsked].
     */
    private fun blockInsecureAdminAccess(mode: DeviceMode?, startAgain: () -> Unit = {}): Boolean =
        adminAccess.blocks(mode, startAgain)

    private fun clearInsecureAdminScreens(message: String) {
        disposeTerritoryDetail(cancelRequest = true)
        // A PDF waiting for the share sheet holds names.
        jobs.cancelAll(includeAdminCredentialRefresh = false)
        // The cancelled save can't reset its own progress, and the offline-map
        // state outlives the wipe below; a stuck "Saving" would refuse every
        // later save and removal.
        if (state.offlineMaps.saving) {
            state = state.copy(offlineMaps = state.offlineMaps.copy(saving = false))
        }
        if (state.pdfShare != null || isAnyPdfExportBusy()) {
            SharedReportFiles.purge(getApplication<Application>().cacheDir)
        }
        // What was typed into the group's reports is not in the state, and the session stays.
        fieldServiceDraftState = FieldServiceDraftState()
        // Everything loaded goes, not only the schedule: the directory, emergency
        // contacts, reports, attendance, messages and open dialogs with it.
        state = state.withoutConnectedData().copy(error = message)
    }

    private fun requireFreshAdminData(): Boolean {
        if (state.adminDataFresh) return true
        state = state.copy(
            swap = null,
            error = ADMIN_DATA_REFRESH_MESSAGE,
            notice = null,
        )
        return false
    }

    // Any loaded tab counts: some phones see only the directory or emergency info.
    private fun hasConnectedData(): Boolean =
        state.profile != null ||
            state.schedule != null ||
            state.ownAssignments != null ||
            state.territories != null ||
            state.territoryServant != null ||
            state.fieldService != null ||
            state.attendanceMonths.isNotEmpty() ||
            state.attendanceGraph.serviceYears.isNotEmpty() ||
            state.attendanceGraph.recent != null ||
            state.directory != null ||
            state.emergency != null ||
            state.selfEmergency != null

    /** An automatic reload that hits the request limit keeps the data on screen quietly. */
    private fun loadFailureMessage(error: Throwable, automatic: Boolean): String? =
        if (automatic && error.isRateLimited() && hasConnectedData()) null else readable(error)

    private fun readable(error: Throwable): String = when (error) {
        is ApiException -> error.userMessage
        is CredentialDeviceLockedException ->
            adminDeviceLockedMessage()
        is IOException -> "Could not reach the congregation server. Check your internet connection and try again."
        is IllegalArgumentException -> error.message ?: "Please check the information and try again."
        else -> "Something went wrong. Please try again."
    }

    private fun updateSwapIfCurrent(key: String, transform: (SwapUiState) -> SwapUiState) {
        val current = state.swap ?: return
        if (current.target.key == key) state = state.copy(swap = transform(current))
    }

    private fun returnToPairingIfConnectionWasCleared(error: Throwable): Boolean {
        if (api.currentSession() != null) return false
        disposeTerritoryDetail(cancelRequest = false)
        clearConnectionLocalData()
        state = AppUiState(textScale = state.textScale, error = readable(error))
        return true
    }

    /**
     * Saves reminder choices off the main thread. A switch the person flips
     * clears the banners first. With [keepBanners] (a change the person didn't
     * make), an error or notice already on screen stays, and a failure shows
     * only when no error is showing.
     */
    private fun updateReminderSettings(
        sevenDaysBeforeEnabled: Boolean? = null,
        oneDayBeforeEnabled: Boolean? = null,
        dailyEnabled: Boolean? = null,
        weeklyEnabled: Boolean? = null,
        monthlyReportEnabled: Boolean? = null,
        reminderHour: Int? = null,
        reminderMinute: Int? = null,
        keepBanners: Boolean = false,
    ) {
        val currentUi = state.reminders
        if (!currentUi.available || currentUi.reconnectRequired || currentUi.updating) return
        viewModelScope.launch {
            saveReminderSettings(
                sevenDaysBeforeEnabled = sevenDaysBeforeEnabled,
                oneDayBeforeEnabled = oneDayBeforeEnabled,
                dailyEnabled = dailyEnabled,
                weeklyEnabled = weeklyEnabled,
                monthlyReportEnabled = monthlyReportEnabled,
                reminderHour = reminderHour,
                reminderMinute = reminderMinute,
                keepBanners = keepBanners,
            )
        }
    }

    private suspend fun saveReminderSettings(
        sevenDaysBeforeEnabled: Boolean? = null,
        oneDayBeforeEnabled: Boolean? = null,
        dailyEnabled: Boolean? = null,
        weeklyEnabled: Boolean? = null,
        monthlyReportEnabled: Boolean? = null,
        reminderHour: Int? = null,
        reminderMinute: Int? = null,
        keepBanners: Boolean = false,
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        val currentUi = state.reminders
        if (!currentUi.available || currentUi.reconnectRequired || currentUi.updating) return false
        if (
            currentUi.exactLeadTimesSupported != true &&
            (sevenDaysBeforeEnabled == true || oneDayBeforeEnabled == true)
        ) {
            val message = if (currentUi.exactLeadTimesSupported == false) {
                EXACT_LEAD_REMINDER_UPDATE_MESSAGE
            } else {
                EXACT_LEAD_REMINDER_CHECK_MESSAGE
            }
            state = if (keepBanners) {
                state.copy(error = state.error ?: message)
            } else {
                state.copy(error = message, notice = null)
            }
            return false
        }
        val expectedDeviceId = state.session?.deviceId
        val requested = currentUi.copy(
            sevenDaysBeforeEnabled = sevenDaysBeforeEnabled ?: currentUi.sevenDaysBeforeEnabled,
            oneDayBeforeEnabled = oneDayBeforeEnabled ?: currentUi.oneDayBeforeEnabled,
            dailyEnabled = dailyEnabled ?: currentUi.dailyEnabled,
            weeklyEnabled = weeklyEnabled ?: currentUi.weeklyEnabled,
            monthlyReportEnabled = monthlyReportEnabled ?: currentUi.monthlyReportEnabled,
            reminderHour = reminderHour ?: currentUi.reminderHour,
            reminderMinute = reminderMinute ?: currentUi.reminderMinute,
        )
        state = if (keepBanners) {
            state.copy(reminders = requested.copy(updating = true))
        } else {
            state.copy(reminders = requested.copy(updating = true), error = null, notice = null)
        }
        // Never cancelled: a switch the person has flipped is stored even if the app closes at once.
        val outcome = withContext(NonCancellable + Dispatchers.IO) {
            val session = api.currentSession()
            if (session == null || !ParticipantNotificationContract.canReceiveReminders(session)) {
                notificationCoordinator.clearForDisconnect()
                return@withContext null
            }
            val resolvedAccessState = credentialAccessState ?: api.backgroundCredentialAccessState()
            // What is stored is the truth: a background check may have switched the report
            // reminder on since the screen's copy was read. Only the switches this call
            // names are changed, so a switch the person did not touch is never stored
            // from an old copy.
            val result = notificationCoordinator.changeSettings(resolvedAccessState) { stored ->
                stored.withReminderChoices(
                    sevenDaysBeforeEnabled = sevenDaysBeforeEnabled,
                    oneDayBeforeEnabled = oneDayBeforeEnabled,
                    dailyEnabled = dailyEnabled,
                    weeklyEnabled = weeklyEnabled,
                    monthlyReportEnabled = monthlyReportEnabled,
                    reminderHour = reminderHour,
                    reminderMinute = reminderMinute,
                )
            }
            val updatedReminders = currentReminderUiState(
                session = session,
                exactLeadTimesSupported = currentUi.exactLeadTimesSupported,
                credentialAccessState = resolvedAccessState,
            )
            Triple(session, result, updatedReminders)
        }
        if (outcome == null) {
            if (expectedDeviceId == null || state.session?.deviceId == expectedDeviceId) {
                state = state.copy(reminders = ParticipantReminderUiState())
            }
            return false
        }
        val (session, result, updatedReminders) = outcome
        if (state.session?.deviceId != session.deviceId) return false
        syncPush()
        val failure = reminderSettingsError(result)
        reminderReads.saved()
        state = state.copy(
            reminders = updatedReminders,
            error = if (keepBanners) state.error ?: failure else failure,
        )
        return failure == null
    }

    private fun refreshReminderState() {
        jobs.replace(ViewModelJobSlot.REMINDER_STATE_REFRESH, viewModelScope.launch {
            refreshReminderStateNow()
        })
    }

    private suspend fun refreshReminderStateNow(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): BackgroundCredentialAccessState? {
        val expectedDeviceId = state.session?.deviceId
        val exactLeadTimesSupported = state.reminders.exactLeadTimesSupported
        val ticket = reminderReads.send()
        val (session, resolvedAccessState, reminders) = withContext(Dispatchers.IO) {
            val activeSession = api.currentSession()
            if (activeSession == null) {
                Triple(null, null, ParticipantReminderUiState())
            } else {
                val accessState = credentialAccessState ?: api.backgroundCredentialAccessState()
                val nextReminders = currentReminderUiState(
                    session = activeSession,
                    exactLeadTimesSupported = exactLeadTimesSupported,
                    credentialAccessState = accessState,
                )
                Triple(activeSession, accessState, nextReminders)
            }
        }
        if (session == null) {
            if (expectedDeviceId == null && state.session == null && state.reminders != reminders) {
                state = state.copy(reminders = reminders)
            }
            return null
        }
        if (state.session?.deviceId != session.deviceId) return resolvedAccessState
        val next = reminderReads.shownAfter(ticket, state.reminders, reminders)
        if (state.reminders != next) state = state.copy(reminders = next)
        return resolvedAccessState
    }

    private fun currentReminderUiState(
        session: MobileSession,
        exactLeadTimesSupported: Boolean?,
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): ParticipantReminderUiState {
        if (!ParticipantNotificationContract.canReceiveReminders(session)) {
            return ParticipantReminderUiState()
        }
        val resolvedAccessState = credentialAccessState ?: api.backgroundCredentialAccessState()
        val reconnectRequired = notificationCoordinator.requiresSecureRepair(resolvedAccessState)
        val settings = notificationCoordinator.currentSettings(resolvedAccessState)
        val persistedExactLeadSupport =
            notificationCoordinator.exactLeadTimesSupport(resolvedAccessState)
        val resolvedExactLeadSupport = resolveExactLeadTimesSupport(
            reportedSupport = exactLeadTimesSupported ?: persistedExactLeadSupport,
            persistedLeadChoiceEnabled =
                settings.sevenDaysBeforeEnabled || settings.oneDayBeforeEnabled,
        )
        if (
            resolvedExactLeadSupport != null &&
            resolvedExactLeadSupport != persistedExactLeadSupport
        ) {
            // A successful response is authoritative, while an enabled legacy
            // lead choice proves that this paired session supported the field
            // before the durable capability marker existed.
            notificationCoordinator.recordExactLeadTimesSupport(
                resolvedExactLeadSupport,
                resolvedAccessState,
            )
        }
        return ParticipantReminderUiState(
            available = true,
            exactLeadTimesSupported = resolvedExactLeadSupport,
            sevenDaysBeforeEnabled = settings.sevenDaysBeforeEnabled,
            oneDayBeforeEnabled = settings.oneDayBeforeEnabled,
            dailyEnabled = settings.dailyEnabled,
            weeklyEnabled = settings.weeklyEnabled,
            monthlyReportEnabled = settings.monthlyReportEnabled,
            reconnectRequired = reconnectRequired,
            reminderHour = settings.reminderHour,
            reminderMinute = settings.reminderMinute,
            checksAfterUnlock = session.mode == DeviceMode.ADMIN,
            permission = when (notificationCoordinator.permissionState()) {
                NotificationPermissionState.GRANTED -> ReminderPermissionUiState.GRANTED
                NotificationPermissionState.RUNTIME_PERMISSION_REQUIRED ->
                    ReminderPermissionUiState.NEEDS_ANDROID_PERMISSION
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS ->
                    ReminderPermissionUiState.BLOCKED_IN_ANDROID_SETTINGS
            },
        )
    }

    private fun reminderDefaultsNotice(oneDayBefore: Boolean): String =
        if (oneDayBefore) {
            "Reminders are on for the day before and the day of each assignment. You can change them in Settings."
        } else {
            "Reminders are on for the day of each assignment. You can change them in Settings."
        }

    private fun reminderSettingsError(result: NotificationSettingsUpdateResult): String? =
        when (result) {
            NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE ->
                "Reminder settings could not be saved securely. Please try again."
            NotificationSettingsUpdateResult.REPAIR_REQUIRED ->
                "Reconnect this phone before turning on assignment reminders."
            else -> null
        }

    private fun territoryDetailRequestIsCurrent(
        deviceId: String,
        territoryId: String,
    ): Boolean {
        val current = api.currentSession() ?: return false
        return current.deviceId == deviceId &&
            state.session?.deviceId == deviceId &&
            state.territoryDetail?.territoryId == territoryId &&
            state.mayOpenTerritoryCard(territoryId, current.scopes)
    }

    private fun disposeTerritoryDetail(cancelRequest: Boolean) {
        if (cancelRequest) {
            jobs.cancel(ViewModelJobSlot.TERRITORY_DETAIL)
        } else {
            jobs.detach(ViewModelJobSlot.TERRITORY_DETAIL)
        }
        state = state.withoutTerritoryDetail()
    }

    private fun hasCurrentScope(scope: String): Boolean =
        scope in (state.profile?.scopes ?: state.session?.scopes.orEmpty())

    /** The week the Attendance page shows, starting on this week. */
    internal fun attendanceWeek(): LocalDate {
        val week = state.attendanceWeekStart ?: scheduleWeekStart(attendanceToday())
        val days = state.attendanceEntryDays() ?: return week
        return week.coerceIn(scheduleWeekStart(days.from), scheduleWeekStart(days.to))
    }

    /** The congregation's today when the schedule says it, else this phone's. */
    private fun attendanceToday(): LocalDate =
        state.schedule?.siteToday?.let { runCatching { LocalDate.parse(it) }.getOrNull() } ?: LocalDate.now()

    /** One month of group reports as (month, year), or, for null, WordPress's latest due month. */
    private suspend fun fetchFieldService(period: Pair<Int, Int>?): FieldServiceMonth =
        if (period == null) api.latestDueFieldService() else api.fieldService(period.first, period.second)

    override fun onCleared() {
        jobs.cancelAll(includeAdminCredentialRefresh = true)
        state.territoryDetail?.mapImage?.fill(0)
    }

    private fun OwnAssignments.withScheduleContext(schedule: Schedule): OwnAssignments {
        val weeksById = schedule.weeks.associateBy { it.id }
        val kindsById = schedule.serviceAssignments.associateBy { it.id }
        return copy(
            contractVersion = maxOf(contractVersion, schedule.contractVersion),
            terminology = schedule.terminology,
            assignments = assignments.map { assignment ->
                val week = weeksById[assignment.weekId]
                if (week == null) {
                    assignment
                } else {
                    assignment.copy(
                        meetingDate = week.meetingDate,
                        cancelled = week.cancels(MIDWEEK_MEETING),
                        nominalMeetingDate = week.nominalMeetingDate,
                        circuitVisit = week.circuitVisit,
                        rescheduled = week.rescheduled,
                    )
                }
            },
            supportAssignments = supportAssignments.map { assignment ->
                val week = weeksById[assignment.weekId]
                val configuredRole = schedule.supportRoles[assignment.role]
                assignment.copy(
                    meetingDate = week?.meetingDate ?: assignment.meetingDate,
                    sundayDate = week?.sundayDate ?: assignment.sundayDate,
                    weekendDate = week?.weekendDate ?: assignment.weekendDate,
                    cancelled = week?.let { supportRoleMeetings(configuredRole?.meetingScope ?: assignment.meetingScope).all(it::cancels) }
                        ?: assignment.cancelled,
                    roleLabel = configuredRole?.label ?: assignment.roleLabel,
                    nominalMeetingDate = week?.nominalMeetingDate ?: assignment.nominalMeetingDate,
                    circuitVisit = week?.circuitVisit ?: assignment.circuitVisit,
                    rescheduled = week?.rescheduled ?: assignment.rescheduled,
                    meetingScope = configuredRole?.meetingScope ?: assignment.meetingScope,
                )
            },
            serviceAssignments = serviceAssignments.map { assignment ->
                kindsById[assignment.id] ?: assignment.copy(
                    kindLabel = schedule.serviceKinds[assignment.kind]?.label ?: assignment.kindLabel,
                    kindEnabled = schedule.serviceKinds[assignment.kind]?.enabled ?: assignment.kindEnabled,
                )
            },
        )
    }
}
