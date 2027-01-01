package za.org.congregationassistant.ui.screens

import android.app.NotificationManager
import android.text.format.DateFormat
import android.text.format.Formatter
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyItemScope
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TimePicker
import za.org.congregationassistant.ui.components.AppPullToRefreshBox
import androidx.compose.material3.rememberTimePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import za.org.congregationassistant.ui.TextScale
import za.org.congregationassistant.ui.components.ChoiceSwitcher
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import java.time.LocalTime
import java.time.format.DateTimeFormatter
import java.util.Locale
import kotlinx.coroutines.flow.first
import za.org.congregationassistant.BuildConfig
import za.org.congregationassistant.R
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.appRoleLabel
import za.org.congregationassistant.notifications.CongregationMessagePublisher
import za.org.congregationassistant.notifications.InboxNotificationPublisher
import za.org.congregationassistant.notifications.NotificationAccess
import za.org.congregationassistant.notifications.openNotificationSettings
import za.org.congregationassistant.notifications.reminderChannelId
import za.org.congregationassistant.ui.InboxNotificationUiState
import za.org.congregationassistant.ui.InstantAlertUiState
import za.org.congregationassistant.ui.NotificationAccessUiState
import za.org.congregationassistant.ui.ParticipantReminderUiState
import za.org.congregationassistant.ui.MessageNotificationUiState
import za.org.congregationassistant.ui.ReminderPermissionUiState
import za.org.congregationassistant.ui.StorageUiState
import za.org.congregationassistant.ui.components.AppCard
import za.org.congregationassistant.ui.components.InfoTip
import za.org.congregationassistant.ui.components.InfoPanel
import za.org.congregationassistant.ui.components.InfoPanelSeverity
import za.org.congregationassistant.ui.components.StatusBadge
import za.org.congregationassistant.ui.components.StatusKind
import za.org.congregationassistant.ui.components.ToggleRow
import za.org.congregationassistant.ui.theme.Dimens

internal const val SETTINGS_PULL_TO_REFRESH_TAG = "settings-pull-to-refresh"
internal const val MONTHLY_REPORT_REMINDER_TOGGLE_TAG = "monthly-report-reminder-toggle"

/** A card of Settings that a row of More opens it at. */
internal enum class SettingsSection { REMINDERS, TEXT_SIZE }

@Composable
internal fun SettingsScreen(
    profile: DeviceProfile?,
    loading: Boolean,
    onRefresh: () -> Unit,
    onDisconnect: () -> Unit,
    reminders: ParticipantReminderUiState = ParticipantReminderUiState(),
    onSevenDaysBeforeReminderChanged: (Boolean) -> Unit = {},
    onOneDayBeforeReminderChanged: (Boolean) -> Unit = {},
    onDailyReminderChanged: (Boolean) -> Unit = {},
    onWeeklyReminderChanged: (Boolean) -> Unit = {},
    onMonthlyReportReminderChanged: (Boolean) -> Unit = {},
    onReminderTimeChanged: (hour: Int, minute: Int) -> Unit = { _, _ -> },
    /** Whether Android lets this app show notifications, and what can be done about it. */
    notificationAccess: NotificationAccessUiState = NotificationAccessUiState(),
    /** Shows Android's "Allow notifications?" dialog; the app records the answer. */
    onAllowNotifications: () -> Unit = {},
    messageNotifications: MessageNotificationUiState = MessageNotificationUiState(),
    onMessageNotificationsChanged: (Boolean) -> Unit = {},
    showInboxNotifications: Boolean = false,
    inboxNotifications: InboxNotificationUiState = InboxNotificationUiState(),
    onInboxNotificationsChanged: (Boolean) -> Unit = {},
    instantAlerts: InstantAlertUiState = InstantAlertUiState(),
    onInstantAlertsChanged: (Boolean) -> Unit = {},
    textScale: TextScale = TextScale.DEFAULT,
    onTextScaleChanged: (TextScale) -> Unit = {},
    storage: StorageUiState = StorageUiState(),
    /** Downloaded maps are listed only on a phone that can see territory cards, or still has some. */
    showDownloadedMaps: Boolean = false,
    downloadedMapCount: Int = 0,
    onShowStorage: () -> Unit = {},
    onKeepOfflineCopyChanged: (Boolean) -> Unit = {},
    onClearSavedCopy: () -> Unit = {},
    onDeleteDownloadedMaps: () -> Unit = {},
    /** The card to open at, once; [onOpenedAt] says it was done. */
    openAt: SettingsSection? = null,
    onOpenedAt: () -> Unit = {},
) {
    var confirmDisconnect by remember { mutableStateOf(false) }
    var confirmDisableOfflineCopy by remember { mutableStateOf(false) }
    var confirmClearSavedCopy by remember { mutableStateOf(false) }
    var confirmDeleteMaps by remember { mutableStateOf(false) }
    LaunchedEffect(Unit) { onShowStorage() }
    var showOpenSourceNotices by remember { mutableStateOf(false) }
    var editingReminderTime by remember { mutableStateOf(false) }
    val context = LocalContext.current
    val is24HourClock = DateFormat.is24HourFormat(context)
    val reminderTime = reminderTimeLabel(
        hour = reminders.reminderHour,
        minute = reminders.reminderMinute,
        is24Hour = is24HourClock,
    )
    // A reminder or message switch turned on asks Android only while its dialog can still show.
    val askIfAndroidWillShowItsDialog = {
        if (notificationAccess.status == NotificationAccess.ASK) onAllowNotifications()
    }
    val anyAssignmentReminderOn = reminders.sevenDaysBeforeEnabled ||
        reminders.oneDayBeforeEnabled ||
        reminders.dailyEnabled ||
        reminders.weeklyEnabled
    // The monthly report reminder starts on, so this alone does not say an assignment reminder is on.
    val anyReminderOn = anyAssignmentReminderOn || reminders.monthlyReportEnabled
    val listState = rememberLazyListState()
    // Where the cards More opens stand in the list: not every phone has every card above them.
    val places = remember { mutableMapOf<SettingsSection, Int>() }
    LaunchedEffect(openAt) {
        if (openAt == null) return@LaunchedEffect
        // The list says where they are once it has been laid out.
        snapshotFlow { listState.layoutInfo.totalItemsCount }.first { it > 0 }
        places[openAt]?.let { listState.scrollToItem(it) }
        onOpenedAt()
    }

    AppPullToRefreshBox(
        isRefreshing = loading,
        onRefresh = { if (!loading) onRefresh() },
        modifier = Modifier
            .fillMaxSize()
            .testTag(SETTINGS_PULL_TO_REFRESH_TAG),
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
            var count = 0
            fun card(section: SettingsSection? = null, content: @Composable LazyItemScope.() -> Unit) {
                if (section != null) places[section] = count
                count += 1
                item(content = content)
            }
            card {
                AppCard {
                    HeadingWithInfo(
                        title = secureConnectionHeading(profile != null, loading),
                        info = CONNECTION_INFO,
                        topic = "this connection",
                    )
                    Text(
                        connectionIdentity(profile, loading),
                        style = MaterialTheme.typography.bodyLarge,
                    )
                    Text(
                        "App version ${BuildConfig.VERSION_NAME}",
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                }
            }
            card {
                NotificationsCard(
                    content = notificationsCardContent(
                        access = notificationAccess,
                        remindersAvailable = reminders.available,
                        anyReminderOn = anyReminderOn,
                        anyAssignmentReminderOn = anyAssignmentReminderOn,
                        messagesOn = messageNotifications.enabled,
                        inboxAvailable = showInboxNotifications,
                        inboxOn = inboxNotifications.enabled,
                    ),
                    onAction = { action ->
                        when (action) {
                            NotificationsCardAction.ALLOW -> onAllowNotifications()
                            NotificationsCardAction.OPEN_SETTINGS -> openNotificationSettings(context)
                            NotificationsCardAction.OPEN_REMINDER_SETTINGS -> openNotificationSettings(
                                context,
                                reminderChannelId(context.getSystemService(NotificationManager::class.java)),
                            )
                            NotificationsCardAction.OPEN_MESSAGE_SETTINGS -> openNotificationSettings(
                                context,
                                CongregationMessagePublisher.CHANNEL_ID,
                            )
                            NotificationsCardAction.OPEN_INBOX_SETTINGS -> openNotificationSettings(
                                context,
                                InboxNotificationPublisher.CHANNEL_ID,
                            )
                        }
                    },
                )
            }
            if (reminders.available) {
                card(SettingsSection.REMINDERS) {
                    AppCard(
                        contentPadding = PaddingValues(vertical = Dimens.cardPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                    ) {
                        Column(
                            modifier = Modifier.padding(horizontal = Dimens.cardPadding),
                            verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                        ) {
                            HeadingWithInfo(
                                title = "Assignment reminders",
                                info = reminderInfo(reminders.checksAfterUnlock),
                                topic = "assignment reminders",
                            )
                        }
                        if (reminders.reconnectRequired) {
                            InfoPanel(
                                title = "Pair again to use reminders",
                                message = "This phone was paired before reminders were available.",
                                severity = InfoPanelSeverity.Warning,
                                modifier = Modifier.padding(horizontal = Dimens.cardPadding),
                                extraContent = {
                                    Button(
                                        onClick = { confirmDisconnect = true },
                                        enabled = !loading,
                                        modifier = Modifier
                                            .fillMaxWidth()
                                            .heightIn(min = Dimens.buttonHeight),
                                    ) {
                                        Text("Disconnect and pair again")
                                    }
                                },
                            )
                        }
                        ToggleRow(
                            title = "Weekly overview",
                            explanation = null,
                            checked = reminders.weeklyEnabled,
                            enabled = !reminders.updating && !reminders.reconnectRequired,
                            onCheckedChange = { enabled ->
                                onWeeklyReminderChanged(enabled)
                                if (enabled) askIfAndroidWillShowItsDialog()
                            },
                        )
                        HorizontalDivider(modifier = Modifier.padding(horizontal = Dimens.cardPadding))
                        ToggleRow(
                            title = "7 days before",
                            explanation = advanceReminderStatus(reminders.exactLeadTimesSupported),
                            checked = reminders.sevenDaysBeforeEnabled,
                            enabled = !reminders.updating &&
                                !reminders.reconnectRequired &&
                                (
                                    reminders.exactLeadTimesSupported == true ||
                                        reminders.sevenDaysBeforeEnabled
                                ),
                            onCheckedChange = { enabled ->
                                onSevenDaysBeforeReminderChanged(enabled)
                                if (enabled) askIfAndroidWillShowItsDialog()
                            },
                        )
                        HorizontalDivider(modifier = Modifier.padding(horizontal = Dimens.cardPadding))
                        ToggleRow(
                            title = "1 day before",
                            explanation = advanceReminderStatus(reminders.exactLeadTimesSupported),
                            checked = reminders.oneDayBeforeEnabled,
                            enabled = !reminders.updating &&
                                !reminders.reconnectRequired &&
                                (
                                    reminders.exactLeadTimesSupported == true ||
                                        reminders.oneDayBeforeEnabled
                                ),
                            onCheckedChange = { enabled ->
                                onOneDayBeforeReminderChanged(enabled)
                                if (enabled) askIfAndroidWillShowItsDialog()
                            },
                        )
                        HorizontalDivider(modifier = Modifier.padding(horizontal = Dimens.cardPadding))
                        ToggleRow(
                            title = "On the day",
                            explanation = null,
                            checked = reminders.dailyEnabled,
                            enabled = !reminders.updating && !reminders.reconnectRequired,
                            onCheckedChange = { enabled ->
                                onDailyReminderChanged(enabled)
                                if (enabled) askIfAndroidWillShowItsDialog()
                            },
                        )
                        HorizontalDivider(modifier = Modifier.padding(horizontal = Dimens.cardPadding))
                        ReminderTimeRow(
                            timeLabel = reminderTime,
                            enabled = !reminders.updating && !reminders.reconnectRequired,
                            onClick = { editingReminderTime = true },
                        )
                        HorizontalDivider(modifier = Modifier.padding(horizontal = Dimens.cardPadding))
                        ToggleRow(
                            title = "Monthly field service report",
                            explanation = MONTHLY_REPORT_REMINDER_EXPLANATION,
                            checked = reminders.monthlyReportEnabled,
                            enabled = !reminders.updating && !reminders.reconnectRequired,
                            onCheckedChange = { enabled ->
                                onMonthlyReportReminderChanged(enabled)
                                if (enabled) askIfAndroidWillShowItsDialog()
                            },
                            modifier = Modifier.testTag(MONTHLY_REPORT_REMINDER_TOGGLE_TAG),
                        )
                        if (reminders.permission != ReminderPermissionUiState.GRANTED && anyReminderOn) {
                            NotificationsOffHint(
                                deliveryBlockedHint("Reminders", notificationAccess.status),
                            )
                        }
                    }
                }
            }
            card {
                AppCard(
                    contentPadding = PaddingValues(vertical = Dimens.cardPadding),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                ) {
                    Column(
                        modifier = Modifier.padding(horizontal = Dimens.cardPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                    ) {
                        HeadingWithInfo(
                            title = "Notice board",
                            info = MESSAGE_NOTIFICATION_INFO,
                            topic = "notice board alerts",
                        )
                    }
                    ToggleRow(
                        title = "Notify me about new notices",
                        explanation = null,
                        checked = messageNotifications.enabled,
                        enabled = true,
                        onCheckedChange = { enabled ->
                            onMessageNotificationsChanged(enabled)
                            if (enabled) askIfAndroidWillShowItsDialog()
                        },
                        modifier = Modifier.testTag(MESSAGE_NOTIFICATIONS_TOGGLE_TAG),
                    )
                    if (
                        messageNotifications.enabled &&
                        messageNotifications.permission != ReminderPermissionUiState.GRANTED
                    ) {
                        NotificationsOffHint(
                            deliveryBlockedHint("Notices", notificationAccess.status),
                        )
                    }
                }
            }
            if (showInboxNotifications) {
                card {
                    AppCard(
                        contentPadding = PaddingValues(vertical = Dimens.cardPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                    ) {
                        Column(
                            modifier = Modifier.padding(horizontal = Dimens.cardPadding),
                            verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                        ) {
                            HeadingWithInfo(
                                title = "Inbox updates",
                                info = INBOX_NOTIFICATION_INFO,
                                topic = "inbox updates",
                            )
                        }
                        ToggleRow(
                            title = "Notify me about inbox updates",
                            explanation = INBOX_NOTIFICATION_EXPLANATION,
                            checked = inboxNotifications.enabled,
                            enabled = true,
                            onCheckedChange = { enabled ->
                                onInboxNotificationsChanged(enabled)
                                if (enabled) askIfAndroidWillShowItsDialog()
                            },
                            modifier = Modifier.testTag(INBOX_NOTIFICATIONS_TOGGLE_TAG),
                        )
                        if (
                            inboxNotifications.enabled &&
                            inboxNotifications.permission != ReminderPermissionUiState.GRANTED
                        ) {
                            NotificationsOffHint(
                                text = deliveryBlockedHint(
                                    what = "Inbox updates",
                                    access = notificationAccess.status,
                                    hasInlineAction = true,
                                ),
                                // Android still shows its own dialog then, not the settings.
                                actionLabel = if (notificationAccess.status == NotificationAccess.ASK) {
                                    "Allow notifications"
                                } else {
                                    "Open notification settings"
                                },
                                actionTag = INBOX_NOTIFICATIONS_OPEN_SETTINGS_TAG,
                                onAction = {
                                    when (inboxRecoveryAction(notificationAccess.status)) {
                                        InboxRecoveryAction.OPEN_INBOX_CHANNEL_SETTINGS -> openNotificationSettings(
                                            context,
                                            InboxNotificationPublisher.CHANNEL_ID,
                                        )
                                        InboxRecoveryAction.OPEN_APP_NOTIFICATION_SETTINGS ->
                                            openNotificationSettings(context)
                                        InboxRecoveryAction.ALLOW_NOTIFICATIONS -> onAllowNotifications()
                                    }
                                },
                            )
                        }
                    }
                }
            }
            card {
                AppCard(
                    contentPadding = PaddingValues(vertical = Dimens.cardPadding),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                ) {
                    Column(
                        modifier = Modifier.padding(horizontal = Dimens.cardPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
                    ) {
                        HeadingWithInfo(
                            title = "Instant alerts",
                            info = INSTANT_ALERTS_INFO,
                            topic = "instant alerts",
                        )
                    }
                    ToggleRow(
                        title = "Alert me as soon as there is news",
                        explanation = if (instantAlerts.available) null else INSTANT_ALERTS_UNAVAILABLE,
                        checked = instantAlerts.enabled && instantAlerts.available,
                        enabled = instantAlerts.available,
                        onCheckedChange = onInstantAlertsChanged,
                        modifier = Modifier.testTag(INSTANT_ALERTS_TOGGLE_TAG),
                    )
                }
            }
            card(SettingsSection.TEXT_SIZE) {
                AppCard(
                    contentPadding = PaddingValues(vertical = Dimens.cardPadding),
                    verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
                ) {
                    Column(
                        modifier = Modifier.padding(horizontal = Dimens.cardPadding),
                        verticalArrangement = Arrangement.spacedBy(Dimens.spaceXs),
                    ) {
                        HeadingWithInfo(
                            title = "Text size",
                            info = TEXT_SIZE_INFO,
                            topic = "text size",
                        )
                    }
                    Box(modifier = Modifier.padding(horizontal = Dimens.cardPadding)) {
                        ChoiceSwitcher(
                            options = TextScale.entries.map { it.label },
                            selectedIndex = TextScale.entries.indexOf(textScale),
                            onSelect = { index -> onTextScaleChanged(TextScale.entries[index]) },
                        )
                    }
                }
            }
            card {
                StorageCard(
                    storage = storage,
                    showDownloadedMaps = showDownloadedMaps || downloadedMapCount > 0 || storage.mapsBytes > 0,
                    downloadedMapCount = downloadedMapCount,
                    onKeepOfflineCopyChanged = { keep ->
                        if (shouldConfirmDisableOfflineCopy(keep, storage.savedCopyBytes)) {
                            confirmDisableOfflineCopy = true
                        } else {
                            onKeepOfflineCopyChanged(keep)
                        }
                    },
                    onClearSavedCopy = { confirmClearSavedCopy = true },
                    onDeleteDownloadedMaps = { confirmDeleteMaps = true },
                )
            }
            card { PrivacyPolicyButton(outlined = true) }
            card {
                OutlinedButton(
                    onClick = { showOpenSourceNotices = true },
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) {
                    Text("Open-source licenses")
                }
            }
            card {
                Button(
                    onClick = { confirmDisconnect = true },
                    enabled = !loading,
                    colors = ButtonDefaults.buttonColors(
                        containerColor = MaterialTheme.colorScheme.error,
                        contentColor = MaterialTheme.colorScheme.onError,
                    ),
                    modifier = Modifier.fillMaxWidth().heightIn(min = Dimens.buttonHeight),
                ) {
                    Text("Disconnect this phone")
                }
            }
        }
    }

    if (confirmDisconnect) {
        DisconnectConfirmDialog(
            onDismiss = { confirmDisconnect = false },
            onDisconnect = {
                confirmDisconnect = false
                onDisconnect()
            },
        )
    }

    if (confirmDisableOfflineCopy) {
        ConfirmStorageDialog(
            title = "Turn off offline copy?",
            message = disableOfflineCopyMessage(storage.savedCopyBytes) { bytes ->
                Formatter.formatShortFileSize(context, bytes)
            },
            confirmLabel = "Turn off and erase",
            danger = true,
            onConfirm = {
                confirmDisableOfflineCopy = false
                onKeepOfflineCopyChanged(false)
            },
            onDismiss = { confirmDisableOfflineCopy = false },
        )
    }

    if (confirmClearSavedCopy) {
        ConfirmStorageDialog(
            title = "Clear the saved copy?",
            message = if (storage.keepOfflineCopy) {
                "The Overview, schedule and notices saved on this phone are erased. A new copy is kept the next time they load."
            } else {
                "The Overview, schedule and notices saved on this phone are erased."
            },
            confirmLabel = "Clear",
            onConfirm = {
                confirmClearSavedCopy = false
                onClearSavedCopy()
            },
            onDismiss = { confirmClearSavedCopy = false },
        )
    }

    if (confirmDeleteMaps) {
        ConfirmStorageDialog(
            title = "Delete downloaded maps?",
            message = "The territory maps saved on this phone are erased. You can save them again from Maps.",
            confirmLabel = "Delete",
            onConfirm = {
                confirmDeleteMaps = false
                onDeleteDownloadedMaps()
            },
            onDismiss = { confirmDeleteMaps = false },
        )
    }

    if (showOpenSourceNotices) {
        OpenSourceNoticesDialog(onDismiss = { showOpenSourceNotices = false })
    }

    if (editingReminderTime) {
        ReminderTimeDialog(
            initialHour = reminders.reminderHour,
            initialMinute = reminders.reminderMinute,
            is24Hour = is24HourClock,
            onDismiss = { editingReminderTime = false },
            onConfirm = { hour, minute ->
                editingReminderTime = false
                onReminderTimeChanged(hour, minute)
            },
        )
    }
}

internal const val MESSAGE_NOTIFICATIONS_TOGGLE_TAG = "message-notifications-toggle"
internal const val INBOX_NOTIFICATIONS_TOGGLE_TAG = "inbox-notifications-toggle"
internal const val INBOX_NOTIFICATIONS_OPEN_SETTINGS_TAG = "inbox-notifications-open-settings"
internal const val INSTANT_ALERTS_TOGGLE_TAG = "instant-alerts-toggle"

internal const val INSTANT_ALERTS_INFO =
    "Your congregation's website tells this phone the moment there is news, through Google's push " +
        "service on your phone. Google sees that something new arrived for this phone, and the " +
        "address of your congregation's website, but never what it says or any name. Turned off, " +
        "the phone still checks about every 15 minutes."

internal const val INSTANT_ALERTS_UNAVAILABLE =
    "This phone has no Google Play services, so it checks for news about every 15 minutes"

internal const val TEXT_SIZE_INFO =
    "Adjust the size of text throughout the app. You can also adjust text size in your phone's Android settings."

internal const val MESSAGE_NOTIFICATION_INFO =
    "The Coordinator or Secretary posts notices on the notice board, and approves those that elders " +
        "write. A new one stands at the top of your Overview until you open it, and the pinned one stays there. " +
        "All of them are under More, Notice board. " +
        "With instant alerts on a new one reaches this phone right away; " +
        "otherwise the phone checks about every 15 minutes. " +
        "A phone without a PIN, pattern or password, or one that shows all notification content, can " +
        "show a notice's title and text on its lock screen. For a notice to the elders, the alert " +
        "says only that there is a new notice."

internal const val INBOX_NOTIFICATION_INFO =
    "Notifies you when you are assigned, moved or removed from a part or talk, when a member " +
        "of a group you oversee sends a field service report, and with territory card " +
        "reminders: a card you hold is due back, or its holder has left. If you answer " +
        "requests, it also tells you when one arrives. With instant alerts on they arrive " +
        "right away; otherwise this phone checks about every 15 minutes, and Android can make " +
        "one late. A " +
        "locked phone with a PIN, pattern or password hides them; unlock it to read them."

/** Under the inbox switch: what it covers that its title does not say. */
internal const val INBOX_NOTIFICATION_EXPLANATION = "Also territory card reminders"

/** Under the monthly report switch: it starts on, and the congregation decides whether any is sent. */
internal const val MONTHLY_REPORT_REMINDER_EXPLANATION =
    "On when your congregation uses report reminders, on its days and at its time"

internal const val CONNECTION_INFO =
    "This phone can only do what its pairing allows. Cloud backup, advertising and analytics " +
        "are off. Anything saved for offline use is encrypted and erased when the " +
        "phone disconnects. If the phone is lost, ask an administrator to revoke it in WordPress."

internal const val STORAGE_INFO =
    "With Keep a copy on, the Overview, schedule and notices this phone last loaded are saved on it, " +
        "encrypted, with the files of the pinned notice, so they open with a weak or no connection. " +
        "Notices for the elders, and the other files of notices, are never saved. The copy updates whenever the phone is " +
        "online, and changes still need a connection. A copy older than 30 days, and everything " +
        "saved when the phone disconnects, is erased."

internal const val KEEP_OFFLINE_COPY_TAG = "keep-offline-copy"
internal const val CLEAR_SAVED_COPY_TAG = "clear-saved-copy"
internal const val DELETE_DOWNLOADED_MAPS_TAG = "delete-downloaded-maps"

/** Whether disabling the offline copy switch should ask before erasing the saved copy. */
internal fun shouldConfirmDisableOfflineCopy(keep: Boolean, savedCopyBytes: Long): Boolean =
    !keep && savedCopyBytes > 0

/** Confirmation wording before turning off offline copy when a saved copy is stored on the phone. */
internal fun disableOfflineCopyMessage(savedCopyBytes: Long, size: (Long) -> String): String =
    "Turning off offline copy erases your saved copy (${size(savedCopyBytes)}) from this phone. " +
        "Getting it back needs a network connection."

/** "Saved copy: 84 kB" and the like, or that there is none. */
internal fun savedCopySummary(bytes: Long, size: (Long) -> String): String =
    if (bytes > 0) "Saved copy: ${size(bytes)}" else "No saved copy yet"

/**
 * The count comes from the last load; until one finishes it can be 0 while
 * maps are on the phone, so their size alone still says there are some.
 */
internal fun downloadedMapsSummary(count: Int, bytes: Long, size: (Long) -> String): String = when {
    count <= 0 && bytes > 0 -> "Downloaded maps: ${size(bytes)}"
    count <= 0 -> "No downloaded maps"
    count == 1 -> "1 downloaded map, ${size(bytes)}"
    else -> "$count downloaded maps, ${size(bytes)}"
}

@Composable
private fun StorageCard(
    storage: StorageUiState,
    showDownloadedMaps: Boolean,
    downloadedMapCount: Int,
    onKeepOfflineCopyChanged: (Boolean) -> Unit,
    onClearSavedCopy: () -> Unit,
    onDeleteDownloadedMaps: () -> Unit,
) {
    val context = LocalContext.current
    val size = { bytes: Long -> Formatter.formatShortFileSize(context, bytes) }
    AppCard(
        contentPadding = PaddingValues(vertical = Dimens.cardPadding),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
    ) {
        Column(
            modifier = Modifier.padding(horizontal = Dimens.cardPadding),
            verticalArrangement = Arrangement.spacedBy(Dimens.itemSpacing),
        ) {
            HeadingWithInfo(title = "Storage on this phone", info = STORAGE_INFO, topic = "storage on this phone")
        }
        ToggleRow(
            title = "Keep a copy for offline use",
            explanation = "The Overview and schedule open without a connection",
            checked = storage.keepOfflineCopy,
            enabled = true,
            onCheckedChange = onKeepOfflineCopyChanged,
            modifier = Modifier.testTag(KEEP_OFFLINE_COPY_TAG),
        )
        Column(
            modifier = Modifier.padding(horizontal = Dimens.cardPadding),
            verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
        ) {
            Text(savedCopySummary(storage.savedCopyBytes, size), style = MaterialTheme.typography.bodyMedium)
            OutlinedButton(
                onClick = onClearSavedCopy,
                enabled = storage.savedCopyBytes > 0,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(CLEAR_SAVED_COPY_TAG),
            ) { Text("Clear saved copy") }
            if (showDownloadedMaps) {
                HorizontalDivider()
                Text(
                    downloadedMapsSummary(downloadedMapCount, storage.mapsBytes, size),
                    style = MaterialTheme.typography.bodyMedium,
                )
                OutlinedButton(
                    onClick = onDeleteDownloadedMaps,
                    enabled = downloadedMapCount > 0 || storage.mapsBytes > 0,
                    modifier = Modifier
                        .fillMaxWidth()
                        .heightIn(min = Dimens.buttonHeight)
                        .testTag(DELETE_DOWNLOADED_MAPS_TAG),
                ) { Text("Delete downloaded maps") }
            }
        }
    }
}

@Composable
private fun ConfirmStorageDialog(
    title: String,
    message: String,
    confirmLabel: String,
    danger: Boolean = false,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text(title)
        },
        text = { Text(message) },
        confirmButton = {
            TextButton(
                onClick = onConfirm,
                colors = if (danger) {
                    ButtonDefaults.textButtonColors(contentColor = MaterialTheme.colorScheme.error)
                } else {
                    ButtonDefaults.textButtonColors()
                },
            ) { Text(confirmLabel) }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } },
    )
}

internal fun reminderInfo(checksAfterUnlock: Boolean): String = buildString {
    append(
        "Reminders arrive around your reminder time. If Android or the network delays one, " +
            "it arrives later without a sound. They show counts, never names, and a locked phone " +
            "with a PIN, pattern or password hides them.",
    )
    if (checksAfterUnlock) append(" On this phone they appear after you unlock it.")
}

/** Why an advance reminder can't be switched on yet, or null when it can. */
internal fun advanceReminderStatus(supported: Boolean?): String? = when (supported) {
    true -> null
    false -> "Needs a WordPress plugin update"
    null -> "Checking the connection…"
}

@Composable
private fun HeadingWithInfo(title: String, info: String, topic: String) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Text(
            title,
            style = MaterialTheme.typography.titleMedium,
            modifier = Modifier
                .weight(1f)
                .semantics { heading() },
        )
        InfoTip(text = info, topic = topic)
    }
}

internal fun reminderTimeLabel(hour: Int, minute: Int, is24Hour: Boolean): String =
    LocalTime.of(hour, minute).format(
        DateTimeFormatter.ofPattern(if (is24Hour) "HH:mm" else "h:mm a", Locale.ENGLISH),
    )

@Composable
private fun ReminderTimeRow(
    timeLabel: String,
    enabled: Boolean,
    onClick: () -> Unit,
) {
    Row(
        modifier = Modifier
            .fillMaxWidth()
            .heightIn(min = Dimens.rowHeight)
            .clickable(
                enabled = enabled,
                role = Role.Button,
                onClickLabel = "Change reminder time",
                onClick = onClick,
            )
            .padding(horizontal = Dimens.cardPadding, vertical = Dimens.spaceSm),
        horizontalArrangement = Arrangement.spacedBy(Dimens.spaceLg),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(
            modifier = Modifier.weight(1f),
            verticalArrangement = Arrangement.spacedBy(2.dp),
        ) {
            Text("Reminder time", style = MaterialTheme.typography.bodyLarge)
        }
        Text(
            timeLabel,
            style = MaterialTheme.typography.titleMedium,
            color = if (enabled) {
                MaterialTheme.colorScheme.primary
            } else {
                MaterialTheme.colorScheme.onSurfaceVariant
            },
        )
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun ReminderTimeDialog(
    initialHour: Int,
    initialMinute: Int,
    is24Hour: Boolean,
    onDismiss: () -> Unit,
    onConfirm: (hour: Int, minute: Int) -> Unit,
) {
    val pickerState = rememberTimePickerState(
        initialHour = initialHour,
        initialMinute = initialMinute,
        is24Hour = is24Hour,
    )
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("Reminder time")
        },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                horizontalAlignment = Alignment.CenterHorizontally,
            ) {
                TimePicker(state = pickerState)
            }
        },
        confirmButton = {
            TextButton(onClick = { onConfirm(pickerState.hour, pickerState.minute) }) {
                Text("Save")
            }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Cancel") }
        },
    )
}

internal const val NOTIFICATIONS_CARD_TAG = "notifications-card"
internal const val NOTIFICATIONS_STATUS_TAG = "notifications-status"

/** A button in Settings' Notifications card. */
internal enum class NotificationsCardAction(val label: String, val tag: String) {
    ALLOW("Allow notifications", "notifications-allow"),
    OPEN_SETTINGS("Open Android settings", "notifications-open-settings"),
    OPEN_REMINDER_SETTINGS("Open Android settings for reminders", "notifications-open-reminder-settings"),
    OPEN_MESSAGE_SETTINGS("Open Android settings for notices", "notifications-open-message-settings"),
    OPEN_INBOX_SETTINGS("Open Android settings for inbox updates", "notifications-open-inbox-settings"),
}

/** What the inline recovery button in the Inbox updates card opens. */
internal enum class InboxRecoveryAction {
    OPEN_INBOX_CHANNEL_SETTINGS,
    OPEN_APP_NOTIFICATION_SETTINGS,
    ALLOW_NOTIFICATIONS,
}

internal fun inboxRecoveryAction(access: NotificationAccess): InboxRecoveryAction = when (access) {
    NotificationAccess.ALLOWED -> InboxRecoveryAction.OPEN_INBOX_CHANNEL_SETTINGS
    NotificationAccess.ASK -> InboxRecoveryAction.ALLOW_NOTIFICATIONS
    NotificationAccess.REFUSED,
    NotificationAccess.TURNED_OFF,
    -> InboxRecoveryAction.OPEN_APP_NOTIFICATION_SETTINGS
}

/** What Settings' Notifications card says, and the buttons it offers. */
internal data class NotificationsCardContent(
    val status: String,
    val statusKind: StatusKind,
    val message: String,
    val actions: List<NotificationsCardAction>,
)

/**
 * Whether notifications are allowed, in one place: a button that asks while
 * Android will still show its dialog, Android's settings once it won't, and a
 * way to a reminder, message or inbox channel the person turned off on its own.
 *
 * [anyReminderOn] counts the monthly report reminder, which uses the reminders' channel
 * and starts on; [anyAssignmentReminderOn] is the four assignment reminders alone, so
 * the card still says when none of those is on.
 */
internal fun notificationsCardContent(
    access: NotificationAccessUiState,
    remindersAvailable: Boolean,
    anyReminderOn: Boolean,
    anyAssignmentReminderOn: Boolean,
    messagesOn: Boolean,
    inboxAvailable: Boolean = false,
    inboxOn: Boolean = false,
): NotificationsCardContent {
    val what = if (remindersAvailable) "assignment reminders and notice board alerts" else "notice board alerts"
    return when (access.status) {
        NotificationAccess.ALLOWED -> {
            val remindersOff = anyReminderOn && access.remindersChannelOff
            val messagesOff = messagesOn && access.messagesChannelOff
            val inboxOff = inboxAvailable && inboxOn && access.inboxChannelOff
            // Only the report reminder is on: the card does not speak of assignment reminders.
            val remindersName = if (anyAssignmentReminderOn) "Assignment reminders" else "Report reminders"
            val offChannels = buildList {
                if (remindersOff) add(remindersName)
                if (messagesOff) add("notice board alerts")
                if (inboxOff) add("inbox updates")
            }
            when {
                offChannels.isNotEmpty() -> {
                    val subject = when (offChannels.size) {
                        1 -> offChannels[0].replaceFirstChar { it.uppercase(Locale.ENGLISH) }
                        2 -> "${offChannels[0].replaceFirstChar { it.uppercase(Locale.ENGLISH) }} and ${offChannels[1]}"
                        else ->
                            "${offChannels[0].replaceFirstChar { it.uppercase(Locale.ENGLISH) }}, " +
                                "${offChannels[1]} and ${offChannels[2]}"
                    }
                    NotificationsCardContent(
                        status = "Partly off",
                        statusKind = StatusKind.NeedsReview,
                        message = "$subject are turned off in Android's settings.",
                        actions = listOfNotNull(
                            NotificationsCardAction.OPEN_REMINDER_SETTINGS.takeIf { remindersOff },
                            NotificationsCardAction.OPEN_MESSAGE_SETTINGS.takeIf { messagesOff },
                            NotificationsCardAction.OPEN_INBOX_SETTINGS.takeIf { inboxOff },
                        ),
                    )
                }
                remindersAvailable && !anyAssignmentReminderOn -> NotificationsCardContent(
                    status = "Allowed",
                    statusKind = StatusKind.Active,
                    message = "Android shows this app's notifications, but your assignment reminders are " +
                        "all off. Turn on the ones you want below.",
                    actions = emptyList(),
                )
                else -> NotificationsCardContent(
                    status = "Allowed",
                    statusKind = StatusKind.Active,
                    message = "Android shows this app's $what.",
                    actions = emptyList(),
                )
            }
        }
        NotificationAccess.ASK -> NotificationsCardContent(
            status = "Off",
            statusKind = StatusKind.Cancelled,
            message = "Allow notifications so $what can reach this phone.",
            actions = listOf(NotificationsCardAction.ALLOW),
        )
        NotificationAccess.REFUSED -> NotificationsCardContent(
            status = "Off",
            statusKind = StatusKind.Cancelled,
            message = "Android won't ask again. To get $what, turn on notifications for this app in " +
                "Android's settings.",
            actions = listOf(NotificationsCardAction.OPEN_SETTINGS),
        )
        NotificationAccess.TURNED_OFF -> NotificationsCardContent(
            status = "Off",
            statusKind = StatusKind.Cancelled,
            message = "Notifications for this app are turned off in Android's settings, so $what can't " +
                "reach this phone.",
            actions = listOf(NotificationsCardAction.OPEN_SETTINGS),
        )
    }
}

/** Why a reminder, message or inbox switch that is on delivers nothing. */
internal fun deliveryBlockedHint(
    what: String,
    access: NotificationAccess,
    hasInlineAction: Boolean = false,
): String {
    val message = if (access == NotificationAccess.ALLOWED) {
        "$what are turned off in Android's settings."
    } else {
        "Notifications are off, so ${what.lowercase(Locale.ENGLISH)} can't arrive."
    }
    return if (hasInlineAction) message else "$message See Notifications above."
}

@Composable
private fun NotificationsCard(
    content: NotificationsCardContent,
    onAction: (NotificationsCardAction) -> Unit,
) {
    AppCard(modifier = Modifier.testTag(NOTIFICATIONS_CARD_TAG)) {
        Row(
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
        ) {
            Text(
                "Notifications",
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier
                    .weight(1f)
                    .semantics { heading() },
            )
            // Read out when it changes, such as on the way back from Android's settings.
            StatusBadge(
                kind = content.statusKind,
                label = content.status,
                modifier = Modifier
                    .testTag(NOTIFICATIONS_STATUS_TAG)
                    .semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite },
            )
        }
        Text(content.message, style = MaterialTheme.typography.bodyLarge)
        content.actions.forEach { action ->
            Button(
                onClick = { onAction(action) },
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .testTag(action.tag),
            ) {
                Text(action.label)
            }
        }
    }
}

@Composable
private fun NotificationsOffHint(
    text: String,
    actionLabel: String? = null,
    actionTag: String? = null,
    onAction: (() -> Unit)? = null,
) {
    Column(
        modifier = Modifier.padding(horizontal = Dimens.cardPadding),
        verticalArrangement = Arrangement.spacedBy(Dimens.spaceSm),
    ) {
        Text(
            text,
            style = MaterialTheme.typography.bodyLarge,
            color = MaterialTheme.colorScheme.error,
        )
        if (actionLabel != null && onAction != null) {
            OutlinedButton(
                onClick = onAction,
                modifier = Modifier
                    .fillMaxWidth()
                    .heightIn(min = Dimens.buttonHeight)
                    .let { if (actionTag != null) it.testTag(actionTag) else it },
            ) {
                Text(actionLabel)
            }
        }
    }
}

internal fun secureConnectionHeading(
    profileAvailable: Boolean,
    loading: Boolean,
): String = when {
    profileAvailable -> "Connected securely"
    loading -> "Checking secure connection…"
    else -> "Secure connection saved"
}

internal fun connectionIdentity(
    profile: DeviceProfile?,
    loading: Boolean,
): String {
    val participantName = profile?.participant?.displayName?.trim().orEmpty()
    return when {
        profile == null && loading -> "Checking this phone…"
        profile == null -> "Profile details aren’t available yet."
        profile.mode == DeviceMode.ADMIN && participantName.isNotEmpty() ->
            "${appRoleLabel(profile.appRole)} access — linked to $participantName"
        profile.mode == DeviceMode.ADMIN -> "${appRoleLabel(profile.appRole)} access"
        participantName.isNotEmpty() -> participantName
        else -> "Participant access"
    }
}

@Composable
private fun OpenSourceNoticesDialog(onDismiss: () -> Unit) {
    val resources = LocalResources.current
    val notices = remember(resources) {
        resources.openRawResource(R.raw.third_party_notices).bufferedReader().use { it.readText() }
    }
    val apacheLicense = remember(resources) {
        resources.openRawResource(R.raw.apache_license_2_0).bufferedReader().use { it.readText() }
    }

    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("Open-source notices")
        },
        text = {
            Column(
                modifier = Modifier
                    .heightIn(max = 520.dp)
                    .verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(Dimens.spaceMd),
            ) {
                Text(notices, style = MaterialTheme.typography.bodyLarge)
                Text(
                    "Apache License 2.0",
                    style = MaterialTheme.typography.titleMedium,
                    modifier = Modifier.semantics { heading() },
                )
                Text(
                    apacheLicense,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        },
        confirmButton = {
            TextButton(onClick = onDismiss) { Text("Close") }
        },
    )
}

/** The question before this phone is disconnected, on Settings and on the privacy notice's screen. */
@Composable
internal fun DisconnectConfirmDialog(
    onDismiss: () -> Unit,
    onDisconnect: () -> Unit,
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        properties = secureDialogProperties(),
        title = {
            SecureDialogWindow()
            Text("Disconnect this phone?")
        },
        text = { Text("You’ll need a new pairing code to connect again.") },
        confirmButton = {
            TextButton(onClick = onDisconnect) { Text("Disconnect") }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) { Text("Keep connected") }
        },
    )
}
