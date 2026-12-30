package za.org.congregationassistant.ui.screens

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.notifications.NotificationAccess
import za.org.congregationassistant.ui.NotificationAccessUiState
import za.org.congregationassistant.ui.components.StatusKind

class NotificationsCardTest {
    private fun content(
        status: NotificationAccess,
        remindersChannelOff: Boolean = false,
        messagesChannelOff: Boolean = false,
        inboxChannelOff: Boolean = false,
        remindersAvailable: Boolean = true,
        anyReminderOn: Boolean = true,
        anyAssignmentReminderOn: Boolean = anyReminderOn,
        messagesOn: Boolean = true,
        inboxAvailable: Boolean = false,
        inboxOn: Boolean = false,
    ) = notificationsCardContent(
        access = NotificationAccessUiState(
            status = status,
            remindersChannelOff = remindersChannelOff,
            messagesChannelOff = messagesChannelOff,
            inboxChannelOff = inboxChannelOff,
        ),
        remindersAvailable = remindersAvailable,
        anyReminderOn = anyReminderOn,
        anyAssignmentReminderOn = anyAssignmentReminderOn,
        messagesOn = messagesOn,
        inboxAvailable = inboxAvailable,
        inboxOn = inboxOn,
    )

    @Test
    fun whileAndroidWillShowItsDialogTheCardAsks() {
        val asking = content(NotificationAccess.ASK)
        assertEquals("Off", asking.status)
        assertEquals(StatusKind.Cancelled, asking.statusKind)
        assertEquals(listOf(NotificationsCardAction.ALLOW), asking.actions)
        assertEquals("Allow notifications", NotificationsCardAction.ALLOW.label)
    }

    @Test
    fun onceAndroidWontAskTheCardOpensAndroidsSettings() {
        val refused = content(NotificationAccess.REFUSED)
        assertEquals("Off", refused.status)
        assertEquals(listOf(NotificationsCardAction.OPEN_SETTINGS), refused.actions)
        assertTrue(refused.message, refused.message.startsWith("Android won't ask again."))

        // Android 12 and older, or blocked after being allowed: the same way back.
        val turnedOff = content(NotificationAccess.TURNED_OFF)
        assertEquals("Off", turnedOff.status)
        assertEquals(listOf(NotificationsCardAction.OPEN_SETTINGS), turnedOff.actions)
    }

    @Test
    fun allowedNeedsNoButton() {
        val allowed = content(NotificationAccess.ALLOWED)
        assertEquals("Allowed", allowed.status)
        assertEquals(StatusKind.Active, allowed.statusKind)
        assertEquals(emptyList<NotificationsCardAction>(), allowed.actions)
        assertEquals("Android shows this app's assignment reminders and notice board alerts.", allowed.message)
        // A phone without reminders (an administrator not linked to a person) gets only messages.
        assertEquals(
            "Android shows this app's notice board alerts.",
            content(NotificationAccess.ALLOWED, remindersAvailable = false, anyReminderOn = false).message,
        )
    }

    @Test
    fun allowedWithEveryReminderOffSaysSo() {
        val allowed = content(NotificationAccess.ALLOWED, anyReminderOn = false)
        assertEquals("Allowed", allowed.status)
        assertTrue(allowed.message, allowed.message.contains("assignment reminders are all off"))
    }

    @Test
    fun theReportReminderAloneDoesNotCountAsAnAssignmentReminder() {
        // The report reminder starts on by itself; all four assignment reminders are off.
        val allowed = content(NotificationAccess.ALLOWED, anyReminderOn = true, anyAssignmentReminderOn = false)
        assertEquals("Allowed", allowed.status)
        assertTrue(allowed.message, allowed.message.contains("assignment reminders are all off"))
        assertTrue(allowed.message, allowed.message.endsWith("Turn on the ones you want below."))

        // Its channel turned off in Android still matters, and is named for what is on.
        val channelOff = content(
            NotificationAccess.ALLOWED,
            remindersChannelOff = true,
            anyReminderOn = true,
            anyAssignmentReminderOn = false,
        )
        assertEquals("Partly off", channelOff.status)
        assertEquals("Report reminders are turned off in Android's settings.", channelOff.message)
        assertEquals(listOf(NotificationsCardAction.OPEN_REMINDER_SETTINGS), channelOff.actions)
        assertEquals(
            "Report reminders and notice board alerts are turned off in Android's settings.",
            content(
                NotificationAccess.ALLOWED,
                remindersChannelOff = true,
                messagesChannelOff = true,
                anyReminderOn = true,
                anyAssignmentReminderOn = false,
            ).message,
        )
        // With an assignment reminder on, the wording is as before.
        assertEquals(
            "Assignment reminders are turned off in Android's settings.",
            content(NotificationAccess.ALLOWED, remindersChannelOff = true).message,
        )
    }

    @Test
    fun aChannelTurnedOffOnItsOwnGetsItsOwnWayBack() {
        val reminders = content(NotificationAccess.ALLOWED, remindersChannelOff = true)
        assertEquals("Partly off", reminders.status)
        assertEquals(StatusKind.NeedsReview, reminders.statusKind)
        assertEquals(listOf(NotificationsCardAction.OPEN_REMINDER_SETTINGS), reminders.actions)

        val messages = content(NotificationAccess.ALLOWED, messagesChannelOff = true)
        assertEquals(listOf(NotificationsCardAction.OPEN_MESSAGE_SETTINGS), messages.actions)

        val both = content(NotificationAccess.ALLOWED, remindersChannelOff = true, messagesChannelOff = true)
        assertEquals(
            listOf(NotificationsCardAction.OPEN_REMINDER_SETTINGS, NotificationsCardAction.OPEN_MESSAGE_SETTINGS),
            both.actions,
        )
    }

    @Test
    fun aChannelThatIsOffMattersOnlyWhileItsSwitchIsOn() {
        val remindersUnused = content(NotificationAccess.ALLOWED, remindersChannelOff = true, anyReminderOn = false)
        assertEquals(emptyList<NotificationsCardAction>(), remindersUnused.actions)
        val messagesUnused = content(NotificationAccess.ALLOWED, messagesChannelOff = true, messagesOn = false)
        assertEquals("Allowed", messagesUnused.status)
        assertEquals(emptyList<NotificationsCardAction>(), messagesUnused.actions)
    }

    @Test
    fun theOneTimeCardNamesWhatCantArrive() {
        assertEquals(
            "Assignment reminders and notice board alerts can't reach this phone. To get them, turn on " +
                "notifications for this app in Android's settings.",
            notificationsOffText(remindersToo = true),
        )
        assertTrue(notificationsOffText(remindersToo = false).startsWith("Notice board alerts can't reach"))
    }

    @Test
    fun inboxChannelTurnedOffGetsItsOwnWayBackAloneAndCombined() {
        val inboxOnly = content(
            NotificationAccess.ALLOWED,
            inboxChannelOff = true,
            inboxAvailable = true,
            inboxOn = true,
        )
        assertEquals("Partly off", inboxOnly.status)
        assertEquals(StatusKind.NeedsReview, inboxOnly.statusKind)
        assertEquals("Inbox updates are turned off in Android's settings.", inboxOnly.message)
        assertEquals(listOf(NotificationsCardAction.OPEN_INBOX_SETTINGS), inboxOnly.actions)
        assertEquals("Open Android settings for inbox updates", NotificationsCardAction.OPEN_INBOX_SETTINGS.label)

        val remindersAndInbox = content(
            NotificationAccess.ALLOWED,
            remindersChannelOff = true,
            inboxChannelOff = true,
            inboxAvailable = true,
            inboxOn = true,
        )
        assertEquals(
            "Assignment reminders and inbox updates are turned off in Android's settings.",
            remindersAndInbox.message,
        )
        assertEquals(
            listOf(
                NotificationsCardAction.OPEN_REMINDER_SETTINGS,
                NotificationsCardAction.OPEN_INBOX_SETTINGS,
            ),
            remindersAndInbox.actions,
        )

        val messagesAndInbox = content(
            NotificationAccess.ALLOWED,
            messagesChannelOff = true,
            inboxChannelOff = true,
            inboxAvailable = true,
            inboxOn = true,
        )
        assertEquals(
            "Notice board alerts and inbox updates are turned off in Android's settings.",
            messagesAndInbox.message,
        )
        assertEquals(
            listOf(
                NotificationsCardAction.OPEN_MESSAGE_SETTINGS,
                NotificationsCardAction.OPEN_INBOX_SETTINGS,
            ),
            messagesAndInbox.actions,
        )

        val allThree = content(
            NotificationAccess.ALLOWED,
            remindersChannelOff = true,
            messagesChannelOff = true,
            inboxChannelOff = true,
            inboxAvailable = true,
            inboxOn = true,
        )
        assertEquals("Partly off", allThree.status)
        assertEquals(
            "Assignment reminders, notice board alerts and inbox updates are turned off in Android's settings.",
            allThree.message,
        )
        assertEquals(
            listOf(
                NotificationsCardAction.OPEN_REMINDER_SETTINGS,
                NotificationsCardAction.OPEN_MESSAGE_SETTINGS,
                NotificationsCardAction.OPEN_INBOX_SETTINGS,
            ),
            allThree.actions,
        )
    }

    @Test
    fun inboxChannelOffIsIgnoredWhenUnavailableOrSwitchedOff() {
        val inboxOffInApp = content(
            NotificationAccess.ALLOWED,
            inboxChannelOff = true,
            inboxAvailable = true,
            inboxOn = false,
        )
        assertEquals("Allowed", inboxOffInApp.status)
        assertEquals(StatusKind.Active, inboxOffInApp.statusKind)
        assertEquals(emptyList<NotificationsCardAction>(), inboxOffInApp.actions)

        val inboxUnavailable = content(
            NotificationAccess.ALLOWED,
            inboxChannelOff = true,
            inboxAvailable = false,
            inboxOn = true,
        )
        assertEquals("Allowed", inboxUnavailable.status)
        assertEquals(StatusKind.Active, inboxUnavailable.statusKind)
        assertEquals(emptyList<NotificationsCardAction>(), inboxUnavailable.actions)
    }

    @Test
    fun aSwitchThatDeliversNothingPointsAtTheCard() {
        assertEquals(
            "Notifications are off, so reminders can't arrive. See Notifications above.",
            deliveryBlockedHint("Reminders", NotificationAccess.ASK),
        )
        assertEquals(
            "Notices are turned off in Android's settings. See Notifications above.",
            deliveryBlockedHint("Notices", NotificationAccess.ALLOWED),
        )
        assertEquals(
            "Inbox updates are turned off in Android's settings.",
            deliveryBlockedHint("Inbox updates", NotificationAccess.ALLOWED, hasInlineAction = true),
        )
        assertEquals(
            "Notifications are off, so inbox updates can't arrive.",
            deliveryBlockedHint("Inbox updates", NotificationAccess.TURNED_OFF, hasInlineAction = true),
        )
    }

    @Test
    fun inboxInlineRecoveryRoutesToMatchingSettingsOrPermissionPrompt() {
        assertEquals(
            InboxRecoveryAction.OPEN_INBOX_CHANNEL_SETTINGS,
            inboxRecoveryAction(NotificationAccess.ALLOWED),
        )
        assertEquals(
            InboxRecoveryAction.ALLOW_NOTIFICATIONS,
            inboxRecoveryAction(NotificationAccess.ASK),
        )
        assertEquals(
            InboxRecoveryAction.OPEN_APP_NOTIFICATION_SETTINGS,
            inboxRecoveryAction(NotificationAccess.REFUSED),
        )
        assertEquals(
            InboxRecoveryAction.OPEN_APP_NOTIFICATION_SETTINGS,
            inboxRecoveryAction(NotificationAccess.TURNED_OFF),
        )
    }
}
