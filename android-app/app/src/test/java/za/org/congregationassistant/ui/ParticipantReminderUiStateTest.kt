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
    fun aReadFromBeforeASaveNeverBringsTheOldSwitchesBack() {
        val order = ReminderReadOrder()
        val before = ParticipantReminderUiState(available = true, dailyEnabled = false)
        val saving = before.copy(dailyEnabled = true, updating = true)
        val saved = before.copy(dailyEnabled = true)

        // A load reads the switches, and the person flips one before the load is shown.
        val ofTheLoad = order.send()
        assertEquals(saving, order.shownAfter(ofTheLoad, shown = saving, read = before))
        // So does the return to the app, which answers only once the save is shown.
        val ofTheReturn = order.send()
        order.saved()
        assertEquals(saved, order.shownAfter(ofTheLoad, shown = saved, read = before))
        assertEquals(saved, order.shownAfter(ofTheReturn, shown = saved, read = before))

        // What is read after the save counts again.
        val later = before.copy(monthlyReportEnabled = true)
        assertEquals(later, order.shownAfter(order.send(), shown = saved, read = later))
    }

    @Test
    fun theReadSentLastIsShownWhicheverAnswersFirst() {
        val order = ReminderReadOrder()
        val blocked = ParticipantReminderUiState(
            available = true,
            permission = ReminderPermissionUiState.BLOCKED_IN_ANDROID_SETTINGS,
        )
        val allowed = blocked.copy(permission = ReminderPermissionUiState.GRANTED)
        val first = order.send()
        val second = order.send()

        assertEquals(allowed, order.shownAfter(second, shown = blocked, read = allowed))
        assertEquals(allowed, order.shownAfter(first, shown = allowed, read = blocked))
    }

    @Test
    fun whatALoadLearnedOfTheDayBeforeReminderCountsEvenWhenItsSwitchesAreOlder() {
        val order = ReminderReadOrder()
        val ofTheLoad = order.send()
        order.saved()
        val shown = ParticipantReminderUiState(available = true, dailyEnabled = true)

        assertEquals(
            shown.copy(exactLeadTimesSupported = true),
            order.shownAfter(ofTheLoad, shown, ParticipantReminderUiState(available = true), reportedSupport = true),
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
