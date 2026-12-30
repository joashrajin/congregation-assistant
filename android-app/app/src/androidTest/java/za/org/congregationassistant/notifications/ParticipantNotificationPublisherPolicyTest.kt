package za.org.congregationassistant.notifications

import android.app.Notification
import android.content.Context
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.ZoneId
import java.time.ZonedDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.R

@RunWith(AndroidJUnit4::class)
class ParticipantNotificationPublisherPolicyTest {
    @Test
    fun fourReminderKindsBuildUniqueSecretCountOnlyNotificationsAndCleanupStates() {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val publisher = ParticipantNotificationPublisher(context)
        val sevenDaysBeforeTimeout = 23L * 60L * 60L * 1_000L
        val oneDayBeforeTimeout = 17L * 60L * 60L * 1_000L
        val dailyTimeout = 11L * 60L * 60L * 1_000L
        val weeklyTimeout = 5L * 24L * 60L * 60L * 1_000L
        val plan = ReminderDeliveryPlan(
            sevenDaysBeforeCount = 1,
            oneDayBeforeCount = 2,
            dailyCount = 3,
            weeklyCount = 4,
            sevenDaysBeforeTimeoutMillis = sevenDaysBeforeTimeout,
            oneDayBeforeTimeoutMillis = oneDayBeforeTimeout,
            dailyTimeoutMillis = dailyTimeout,
            weeklyTimeoutMillis = weeklyTimeout,
            deliverSevenDaysBefore = true,
            deliverOneDayBefore = true,
            deliverDaily = true,
            deliverWeekly = true,
        )
        val publications = ParticipantNotificationPublisher.publicationSpecs(
            plan = plan,
            audibleKind = ParticipantReminderKind.ON_DAY,
        )
        val notifications = publications.associate { publication ->
            publication.kind to (publication to publisher.buildNotification(plan, publication))
        }
        val expectedIds = mapOf(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE to
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
            ParticipantReminderKind.ONE_DAY_BEFORE to
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
            ParticipantReminderKind.ON_DAY to
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
            ParticipantReminderKind.WEEKLY_OVERVIEW to
                ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
        )
        val expectedTimeouts = mapOf(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE to sevenDaysBeforeTimeout,
            ParticipantReminderKind.ONE_DAY_BEFORE to oneDayBeforeTimeout,
            ParticipantReminderKind.ON_DAY to dailyTimeout,
            ParticipantReminderKind.WEEKLY_OVERVIEW to weeklyTimeout,
        )
        val expectedTitles = mapOf(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE to context.getString(
                R.string.assignment_seven_days_before_notification_title,
            ),
            ParticipantReminderKind.ONE_DAY_BEFORE to context.getString(
                R.string.assignment_one_day_before_notification_title,
            ),
            ParticipantReminderKind.ON_DAY to context.getString(
                R.string.assignment_today_notification_title,
            ),
            ParticipantReminderKind.WEEKLY_OVERVIEW to context.getString(
                R.string.assignment_week_notification_title,
            ),
        )
        val expectedTexts = mapOf(
            ParticipantReminderKind.SEVEN_DAYS_BEFORE to
                context.resources.getQuantityString(
                    R.plurals.assignment_seven_days_before_notification_text,
                    1,
                    1,
                ),
            ParticipantReminderKind.ONE_DAY_BEFORE to context.resources.getQuantityString(
                R.plurals.assignment_one_day_before_notification_text,
                2,
                2,
            ),
            ParticipantReminderKind.ON_DAY to context.resources.getQuantityString(
                R.plurals.assignment_today_notification_text,
                3,
                3,
            ),
            ParticipantReminderKind.WEEKLY_OVERVIEW to context.resources.getQuantityString(
                R.plurals.assignment_week_notification_text,
                4,
                4,
            ),
        )

        // The monthly report reminder is not an assignment reminder: it has no place in a
        // delivery plan and is built on its own (checked at the end of this test).
        assertEquals(
            ParticipantReminderKind.entries.toSet() - ParticipantReminderKind.MONTHLY_REPORT_REMINDER,
            notifications.keys,
        )
        assertEquals(
            4,
            publications.map(NotificationPublicationSpec::notificationId).toSet().size,
        )
        // The four reminder slots, plus the group summary posted when two or more show.
        assertEquals(
            expectedIds.values.toSet() + ParticipantNotificationPublisher.SUMMARY_NOTIFICATION_ID,
            ALL_PARTICIPANT_NOTIFICATION_IDS,
        )
        val summary = publisher.buildSummaryNotification(plan, publications)
        assertEquals(Notification.VISIBILITY_SECRET, summary.visibility)
        assertTrue(summary.flags and Notification.FLAG_GROUP_SUMMARY != 0)
        assertEquals(ParticipantNotificationPublisher.GROUP_KEY_ASSIGNMENTS, summary.group)
        assertEquals(
            context.getString(R.string.assignment_public_notification_text),
            requireNotNull(summary.publicVersion).extras
                .getCharSequence(Notification.EXTRA_TEXT)?.toString(),
        )
        assertEquals(
            Notification.VISIBILITY_SECRET,
            publisher.notificationChannel().lockscreenVisibility,
        )
        assertEquals(
            ParticipantNotificationPublisher.CHANNEL_ID,
            publisher.notificationChannel().id,
        )
        assertFalse(
            ParticipantNotificationPublisher.CHANNEL_ID ==
                ParticipantNotificationPublisher.LEGACY_CHANNEL_ID,
        )
        notifications.forEach { (kind, publicationAndNotification) ->
            val (publication, notification) = publicationAndNotification
            assertEquals(expectedIds.getValue(kind), publication.notificationId)
            assertEquals(expectedTimeouts.getValue(kind), publication.timeoutMillis)
            assertEquals(expectedTimeouts.getValue(kind), notification.timeoutAfter)
            assertEquals(kind != ParticipantReminderKind.ON_DAY, publication.silent)
            assertEquals(Notification.VISIBILITY_SECRET, notification.visibility)
            assertEquals(
                expectedTitles.getValue(kind),
                notification.extras.getCharSequence(Notification.EXTRA_TITLE)?.toString(),
            )
            assertEquals(
                expectedTexts.getValue(kind),
                notification.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString(),
            )
            val publicVersion = requireNotNull(notification.publicVersion)
            assertEquals(Notification.VISIBILITY_PUBLIC, publicVersion.visibility)
            assertEquals(
                context.getString(R.string.app_name),
                publicVersion.extras.getCharSequence(Notification.EXTRA_TITLE)?.toString(),
            )
            assertEquals(
                context.getString(R.string.assignment_public_notification_text),
                publicVersion.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString(),
            )
        }
        assertEquals(4, expectedTitles.values.toSet().size)
        assertEquals(4, expectedTexts.values.toSet().size)

        val catchUpPlan = ReminderDeliveryPlan(
            oneDayBeforeCount = 2,
            deliverOneDayBefore = true,
            oneDayBeforeIsCatchUp = true,
        )
        val catchUpNotification = publisher.buildNotification(
            plan = catchUpPlan,
            publication = ParticipantNotificationPublisher.publicationSpecs(
                plan = catchUpPlan,
                audibleKind = null,
            ).single(),
        )
        assertEquals(
            context.getString(R.string.assignment_upcoming_notification_title),
            catchUpNotification.extras
                .getCharSequence(Notification.EXTRA_TITLE)
                ?.toString(),
        )
        assertEquals(
            context.resources.getQuantityString(
                R.plurals.assignment_upcoming_notification_text,
                2,
                2,
            ),
            catchUpNotification.extras
                .getCharSequence(Notification.EXTRA_TEXT)
                ?.toString(),
        )

        // Deterministic stale-cleanup interleaving: an earlier cancel failed,
        // then a valid publication reused every fixed reminder ID before the
        // cleanup Worker acquired the shared lock. ACTIVE ownership must make
        // every old token ineligible, so all four fresh cards survive.
        val cleanupStore = ParticipantNotificationCleanupStore(context)
        assertTrue(cleanupStore.clear())
        val staleDebts = publications.mapTo(mutableSetOf()) { publication ->
            ParticipantNotificationCleanupDebt(
                notificationId = publication.notificationId,
                token = "old-${publication.kind.name.lowercase()}",
            )
        }
        assertTrue(cleanupStore.markCleanup(staleDebts))
        assertEquals(staleDebts, cleanupStore.cleanupDebts())
        assertTrue(staleDebts.all(cleanupStore::shouldCancel))
        assertTrue(
            cleanupStore.markActive(
                notificationIds = ALL_PARTICIPANT_NOTIFICATION_IDS,
                token = "new-publication",
            ),
        )
        assertTrue(staleDebts.none(cleanupStore::shouldCancel))
        assertTrue(cleanupStore.cleanupDebts().isEmpty())

        val activeCleanupDebts = cleanupStore.cleanupAttemptDebts(
            notificationIds = ALL_PARTICIPANT_NOTIFICATION_IDS,
            cleanupToken = "current-cancel",
        )
        // The four reminders and their group summary.
        assertEquals(ALL_PARTICIPANT_NOTIFICATION_IDS.size, activeCleanupDebts.size)
        assertEquals(5, activeCleanupDebts.size)
        assertTrue(activeCleanupDebts.all { it.cancelIfActiveToken == "new-publication" })
        assertTrue(cleanupStore.markCleanup(activeCleanupDebts))
        assertTrue(activeCleanupDebts.all(cleanupStore::shouldCancel))
        assertTrue(cleanupStore.completeCleanup(activeCleanupDebts))
        assertTrue(cleanupStore.cleanupDebts().isEmpty())
        assertTrue(cleanupStore.clear())

        // The monthly report reminder: its own slot, as private as the others, gone at
        // midnight.
        val reportNow = ZonedDateTime.of(2030, 4, 8, 19, 0, 0, 0, ZoneId.of("Africa/Johannesburg"))
        val report = publisher.buildMonthlyReportReminderNotification(reportNow)
        assertFalse(
            ParticipantNotificationPublisher.MONTHLY_REPORT_REMINDER_NOTIFICATION_ID in
                ALL_PARTICIPANT_NOTIFICATION_IDS,
        )
        assertEquals(
            context.getString(R.string.monthly_report_reminder_notification_title),
            report.extras.getCharSequence(Notification.EXTRA_TITLE)?.toString(),
        )
        assertEquals(
            context.getString(R.string.monthly_report_reminder_notification_text),
            report.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString(),
        )
        assertEquals(Notification.VISIBILITY_SECRET, report.visibility)
        assertTrue(report.flags and Notification.FLAG_LOCAL_ONLY != 0)
        assertTrue(report.flags and Notification.FLAG_AUTO_CANCEL != 0)
        assertEquals(5L * 60L * 60L * 1_000L, report.timeoutAfter)
        val reportPublicVersion = requireNotNull(report.publicVersion)
        assertEquals(Notification.VISIBILITY_PUBLIC, reportPublicVersion.visibility)
        assertEquals(
            context.getString(R.string.assignment_public_notification_text),
            reportPublicVersion.extras.getCharSequence(Notification.EXTRA_TEXT)?.toString(),
        )
        // A tap opens the app (at Field service: MonthlyReportReminderTest reads the link).
        requireNotNull(report.contentIntent)
    }
}
