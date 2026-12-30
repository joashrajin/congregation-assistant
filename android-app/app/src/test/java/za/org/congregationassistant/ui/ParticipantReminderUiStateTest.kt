package za.org.congregationassistant.ui

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.notifications.ParticipantNotificationSettings
import za.org.congregationassistant.notifications.withReminderChoices
import za.org.congregationassistant.ui.screens.advanceReminderStatus
import za.org.congregationassistant.ui.screens.reminderInfo
import za.org.congregationassistant.ui.screens.reminderTimeLabel

class ParticipantReminderUiStateTest {
    @Test
    fun persistedEnabledLeadChoicePreservesSupportThroughOffAndOnBeforeFetch() {
        val inferredSupport = resolveExactLeadTimesSupport(
            reportedSupport = null,
            persistedLeadChoiceEnabled = true,
        )

        assertEquals(true, inferredSupport)
        assertEquals(
            true,
            resolveExactLeadTimesSupport(
                reportedSupport = inferredSupport,
                persistedLeadChoiceEnabled = false,
            ),
        )
        assertEquals(
            null,
            resolveExactLeadTimesSupport(
                reportedSupport = null,
                persistedLeadChoiceEnabled = false,
            ),
        )
    }

    @Test
    fun explicitUnsupportedResponseOverridesPersistedLeadChoice() {
        assertEquals(
            false,
            resolveExactLeadTimesSupport(
                reportedSupport = false,
                persistedLeadChoiceEnabled = true,
            ),
        )
    }

    @Test
    fun eachReminderChoiceChangesOnlyItsOwnValue() {
        val stored = ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = false,
            oneDayBeforeEnabled = true,
            dailyEnabled = false,
            weeklyEnabled = true,
            monthlyReportEnabled = true,
            reminderHour = 18,
            reminderMinute = 45,
        )

        assertEquals(stored, stored.withReminderChoices())
        assertEquals(
            stored.copy(sevenDaysBeforeEnabled = true),
            stored.withReminderChoices(sevenDaysBeforeEnabled = true),
        )
        assertEquals(
            stored.copy(oneDayBeforeEnabled = false),
            stored.withReminderChoices(oneDayBeforeEnabled = false),
        )
        assertEquals(
            stored.copy(dailyEnabled = true),
            stored.withReminderChoices(dailyEnabled = true),
        )
        assertEquals(
            stored.copy(weeklyEnabled = false),
            stored.withReminderChoices(weeklyEnabled = false),
        )
        assertEquals(
            stored.copy(monthlyReportEnabled = false),
            stored.withReminderChoices(monthlyReportEnabled = false),
        )
    }

    @Test
    fun reminderTimeDefaultsToSevenAndChangesWithoutTouchingChoices() {
        val initial = ParticipantReminderUiState(available = true, dailyEnabled = true)
        assertEquals(7, initial.reminderHour)
        assertEquals(0, initial.reminderMinute)

        val stored = ParticipantNotificationSettings(dailyEnabled = true, monthlyReportEnabled = true)
        assertEquals(
            stored.copy(reminderHour = 18, reminderMinute = 45),
            stored.withReminderChoices(reminderHour = 18, reminderMinute = 45),
        )
    }

    @Test
    fun theScreenShowsWhatIsStoredWhileAChangeIsSaved() {
        // The screen's copy was read before a background check switched the report reminder on.
        val shown = ParticipantReminderUiState(
            available = true,
            exactLeadTimesSupported = true,
            dailyEnabled = true,
            checksAfterUnlock = true,
        )
        val stored = ParticipantNotificationSettings(
            oneDayBeforeEnabled = true,
            monthlyReportEnabled = true,
            reminderHour = 9,
            reminderMinute = 30,
        )

        assertEquals(
            shown.copy(
                oneDayBeforeEnabled = true,
                dailyEnabled = false,
                monthlyReportEnabled = true,
                reminderHour = 9,
                reminderMinute = 30,
            ),
            shown.showing(stored),
        )
    }

    @Test
    fun theSwitchesAreReadAgainWhenTheStoredReportReminderDiffersFromTheScreen() {
        // This load switched it on.
        assertTrue(reportReminderSwitchNeedsReading(true, remindersShown = true, shownOn = false) { true })
        // A background check switched it on since the screen read it.
        assertTrue(reportReminderSwitchNeedsReading(false, remindersShown = true, shownOn = false) { true })
        assertTrue(reportReminderSwitchNeedsReading(false, remindersShown = true, shownOn = true) { false })
        // Nothing changed: nothing is read again.
        assertFalse(reportReminderSwitchNeedsReading(false, remindersShown = true, shownOn = true) { true })
        assertFalse(reportReminderSwitchNeedsReading(false, remindersShown = true, shownOn = false) { false })
        // A phone without reminders shows none, and its storage is not read.
        assertFalse(
            reportReminderSwitchNeedsReading(false, remindersShown = false, shownOn = false) {
                error("Not read without reminders")
            },
        )
    }

    @Test
    fun reminderTimeLabelFollowsThePhoneClockFormat() {
        assertEquals("7:00 AM", reminderTimeLabel(hour = 7, minute = 0, is24Hour = false))
        assertEquals("07:00", reminderTimeLabel(hour = 7, minute = 0, is24Hour = true))
        assertEquals("6:45 PM", reminderTimeLabel(hour = 18, minute = 45, is24Hour = false))
        assertEquals("18:45", reminderTimeLabel(hour = 18, minute = 45, is24Hour = true))
        assertEquals("12:00 AM", reminderTimeLabel(hour = 0, minute = 0, is24Hour = false))
    }

    @Test
    fun advanceReminderRowsSayWhyTheyAreUnavailable() {
        assertEquals(null, advanceReminderStatus(true))
        assertEquals("Needs a WordPress plugin update", advanceReminderStatus(false))
        assertEquals("Checking the connection…", advanceReminderStatus(null))
    }

    @Test
    fun reminderTooltipAddsTheUnlockNoteOnlyForAdministratorPhones() {
        assertFalse(reminderInfo(checksAfterUnlock = false).contains("unlock"))
        assertTrue(reminderInfo(checksAfterUnlock = true).endsWith("On this phone they appear after you unlock it."))
    }
}
