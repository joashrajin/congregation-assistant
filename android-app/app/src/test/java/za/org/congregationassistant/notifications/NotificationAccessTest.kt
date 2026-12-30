package za.org.congregationassistant.notifications

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class NotificationAccessTest {
    private val android12 = 32
    private val android13 = 33
    private val android15 = 35

    private fun access(
        sdkInt: Int = android13,
        permissionGranted: Boolean = false,
        notificationsEnabled: Boolean = permissionGranted,
        showRationale: Boolean = false,
        androidStoppedAsking: Boolean = false,
    ) = notificationAccess(sdkInt, permissionGranted, notificationsEnabled, showRationale, androidStoppedAsking)

    @Test
    fun androidTwelveAndOlderNeverAskAndOnlyTheirSettingsTurnNotificationsOff() {
        // There is no runtime permission before Android 13, and so no dialog to show.
        assertEquals(NotificationAccess.ALLOWED, access(sdkInt = android12, notificationsEnabled = true))
        assertEquals(NotificationAccess.TURNED_OFF, access(sdkInt = android12, notificationsEnabled = false))
        assertEquals(
            NotificationAccess.TURNED_OFF,
            access(sdkInt = 29, notificationsEnabled = false, showRationale = true, androidStoppedAsking = true),
        )
    }

    @Test
    fun androidThirteenAsksUntilTheAppSeesItsSecondRefusal() {
        // Never asked: Android shows its dialog.
        assertEquals(NotificationAccess.ASK, access())
        // One "Don't allow": Android says so through the rationale, and still shows its dialog.
        assertEquals(NotificationAccess.ASK, access(sdkInt = android15, showRationale = true))
        // A second "Don't allow" the app saw: only Android's settings can help now.
        assertEquals(NotificationAccess.REFUSED, access(sdkInt = android15, androidStoppedAsking = true))
        // Allowed again in Android's settings and taken back with one refusal: the rationale wins.
        assertEquals(NotificationAccess.ASK, access(showRationale = true, androidStoppedAsking = true))
    }

    @Test
    fun aDialogClosedWithBackKeepsAsking() {
        // Back changes nothing in Android: no rationale, and Android shows its dialog again,
        // so asking after a request is still right. Two refusals before this version look the
        // same; asking then shows nothing, and the app opens Android's settings instead.
        assertEquals(NotificationAccess.ASK, access(showRationale = false, androidStoppedAsking = false))
    }

    @Test
    fun grantedNotificationsCanStillBeTurnedOffInAndroidsSettings() {
        assertEquals(NotificationAccess.ALLOWED, access(permissionGranted = true, notificationsEnabled = true))
        assertEquals(
            NotificationAccess.TURNED_OFF,
            access(permissionGranted = true, notificationsEnabled = false, androidStoppedAsking = true),
        )
    }

    @Test
    fun androidsAnswerIsReadFromItsRationaleBeforeAndAfter() {
        assertEquals(NotificationRequestOutcome.ALLOWED, notificationRequestOutcome(true, false, false))
        assertEquals(NotificationRequestOutcome.ALLOWED, notificationRequestOutcome(true, true, false))
        // A first "Don't allow": Android can ask again.
        assertEquals(NotificationRequestOutcome.REFUSED_ONCE, notificationRequestOutcome(false, false, true))
        // Refused once before, then closed with Back: Android still can.
        assertEquals(NotificationRequestOutcome.REFUSED_ONCE, notificationRequestOutcome(false, true, true))
        // Refused once before and again now: Android won't ask again.
        assertEquals(NotificationRequestOutcome.REFUSED_FOR_GOOD, notificationRequestOutcome(false, true, false))
        // No rationale either side: Android showed nothing, or the dialog was closed unanswered.
        assertEquals(NotificationRequestOutcome.NOTHING_SHOWN, notificationRequestOutcome(false, false, false))
    }

    private fun ask(
        sdkInt: Int = android13,
        askedOnConnection: Boolean = false,
        askedBefore: Boolean = false,
        access: NotificationAccess = NotificationAccess.ASK,
        firstLoadFinished: Boolean = true,
        otherPromptOpen: Boolean = false,
    ) = connectionNotificationAsk(sdkInt, askedOnConnection, askedBefore, access, firstLoadFinished, otherPromptOpen)

    @Test
    fun theDialogShowsOnceAfterTheFirstLoadAndNeverOverAnotherPrompt() {
        assertEquals(ConnectionNotificationAsk.WAIT, ask(firstLoadFinished = false))
        assertEquals(ConnectionNotificationAsk.WAIT, ask(otherPromptOpen = true))
        assertEquals(ConnectionNotificationAsk.ASK, ask())
        assertEquals(ConnectionNotificationAsk.ASK, ask(sdkInt = android15))
        // Once per install, whatever was answered.
        assertEquals(ConnectionNotificationAsk.DONE, ask(askedOnConnection = true))
        assertEquals(
            ConnectionNotificationAsk.DONE,
            ask(askedOnConnection = true, access = NotificationAccess.REFUSED),
        )
    }

    @Test
    fun aDialogAskedForFirstTakesTheOneTimeAsksPlace() {
        // Settings or a switch asked while the first load was still running: refused once,
        // Android would still show its dialog, but the app doesn't show it again by itself.
        assertEquals(ConnectionNotificationAsk.DONE, ask(askedBefore = true))
        assertEquals(ConnectionNotificationAsk.DONE, ask(askedBefore = true, firstLoadFinished = false))
    }

    @Test
    fun nothingIsAskedWhenAndroidHasNothingToAsk() {
        assertEquals(ConnectionNotificationAsk.SKIP, ask(access = NotificationAccess.ALLOWED))
        assertEquals(ConnectionNotificationAsk.SKIP, ask(access = NotificationAccess.REFUSED))
        assertEquals(ConnectionNotificationAsk.SKIP, ask(access = NotificationAccess.TURNED_OFF))
    }

    @Test
    fun androidTwelveAndOlderAreAskedOnceTheyUpdateToThirteen() {
        // No dialog before Android 13, and nothing recorded: after an update to 13, which
        // doesn't allow notifications by itself for an app that hasn't shown one, the
        // one-time ask still comes. Nothing waits for the first load either.
        assertEquals(
            ConnectionNotificationAsk.NO_DIALOG,
            ask(sdkInt = android12, access = NotificationAccess.ALLOWED, firstLoadFinished = false),
        )
        assertEquals(ConnectionNotificationAsk.NO_DIALOG, ask(sdkInt = 29, access = NotificationAccess.TURNED_OFF))
        assertEquals(ConnectionNotificationAsk.ASK, ask(sdkInt = android13))
    }

    @Test
    fun aPhoneThatGetsAssignmentsStartsWithTheDayBeforeAndOnTheDay() {
        assertEquals(
            ReminderDefaults(oneDayBefore = true, onTheDay = true),
            connectionReminderDefaults(
                available = true,
                reconnectRequired = false,
                anyReminderOn = false,
                exactLeadTimesSupported = true,
            ),
        )
    }

    @Test
    fun theDayBeforeWaitsForAPluginKnownToSendIt() {
        // An enabled lead choice counts as proof of plugin support, so it is never guessed.
        val expected = ReminderDefaults(oneDayBefore = false, onTheDay = true)
        assertEquals(expected, connectionReminderDefaults(true, false, false, exactLeadTimesSupported = null))
        assertEquals(expected, connectionReminderDefaults(true, false, false, exactLeadTimesSupported = false))
    }

    @Test
    fun choicesAlreadyMadeAndPhonesWithoutRemindersAreLeftAlone() {
        assertNull(connectionReminderDefaults(true, false, anyReminderOn = true, exactLeadTimesSupported = true))
        assertNull(connectionReminderDefaults(available = false, reconnectRequired = false, anyReminderOn = false, exactLeadTimesSupported = true))
        assertNull(connectionReminderDefaults(available = true, reconnectRequired = true, anyReminderOn = false, exactLeadTimesSupported = true))
    }
}
