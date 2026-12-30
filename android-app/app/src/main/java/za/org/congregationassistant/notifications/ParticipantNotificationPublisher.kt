package za.org.congregationassistant.notifications

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import androidx.core.net.toUri
import za.org.congregationassistant.MainActivity
import za.org.congregationassistant.R
import java.time.ZonedDateTime
import java.util.UUID

internal class ParticipantNotificationPublisher(
    context: Context,
) {
    private val applicationContext = context.applicationContext
    private val notificationManager by lazy {
        applicationContext.getSystemService(NotificationManager::class.java)
    }
    private val cleanupStore by lazy {
        ParticipantNotificationCleanupStore(applicationContext)
    }
    private val cleanupScheduler by lazy {
        ParticipantNotificationCleanupScheduler(applicationContext)
    }

    fun reconcilePendingCleanup() {
        val cleanupDebts = synchronized(ParticipantNotificationStateLock.monitor) {
            cleanupStore.cleanupDebts()
        }
        if (cleanupDebts.isNotEmpty()) {
            ensureCleanupScheduled(cleanupDebts)
        }
    }

    fun canPost(): Boolean {
        if (!hasRuntimePermission(applicationContext)) return false
        return try {
            notificationManager.areNotificationsEnabled() && isChannelEnabled()
        } catch (_: RuntimeException) {
            false
        }
    }

    fun isChannelEnabled(): Boolean =
        try {
            channelAllowsPosting(
                activeImportance =
                    notificationManager.getNotificationChannel(CHANNEL_ID)?.importance,
                legacyImportance =
                    notificationManager.getNotificationChannel(LEGACY_CHANNEL_ID)?.importance,
            )
        } catch (_: RuntimeException) {
            false
        }

    fun publish(
        plan: ReminderDeliveryPlan,
        previousDeliveryWasCombined: Boolean,
        audibleKind: ParticipantReminderKind?,
    ): NotificationPublicationResult =
        synchronized(ParticipantNotificationStateLock.monitor) {
            if (!plan.shouldNotify || !canPost()) {
                return@synchronized NotificationPublicationResult.NOT_PUBLISHED
            }

            val publications = publicationSpecs(plan, audibleKind)
            val postsSummary = publications.size > 1
            // The group summary owns its own cleanup slot: a stale cleanup
            // debt must never cancel a summary that this publication posts.
            val publicationIds = publications.mapTo(mutableSetOf()) {
                it.notificationId
            }.apply { if (postsSummary) add(SUMMARY_NOTIFICATION_ID) }
            val supersededCleanupDebts = cleanupStore.cleanupDebts()
                .filterTo(mutableSetOf()) {
                    it.notificationId in publicationIds
                }
            if (
                !cleanupStore.markActive(
                    notificationIds = publicationIds,
                    token = UUID.randomUUID().toString(),
                )
            ) {
                return@synchronized NotificationPublicationResult.NOT_PUBLISHED
            }
            val result = publishReplacementSafely(
                redundantId = redundantNotificationId(
                    deliverDaily = plan.deliverDaily,
                    deliverWeekly = plan.deliverWeekly,
                    previousDeliveryWasCombined = previousDeliveryWasCombined,
                ),
                postReplacement = {
                    createChannel()
                    publications.forEach { publication ->
                        notificationManager.notify(
                            publication.notificationId,
                            buildNotification(plan, publication),
                        )
                    }
                    if (postsSummary) {
                        notificationManager.notify(
                            SUMMARY_NOTIFICATION_ID,
                            buildSummaryNotification(plan, publications),
                        )
                    } else {
                        cancelNotification(SUMMARY_NOTIFICATION_ID)
                    }
                },
                cancelRedundant = ::cancelNotification,
            )
            if (!result.replacementPosted && supersededCleanupDebts.isNotEmpty()) {
                val restored = cleanupStore.markCleanup(supersededCleanupDebts)
                ensureCleanupScheduled(
                    supersededCleanupDebts.mapTo(mutableSetOf()) {
                        it.copy(cancelIfStateMissing = !restored)
                    },
                )
            }
            if (result.replacementPosted) {
                deleteLegacyChannelSafely()
            }
            result
        }

    fun publishMonthlyReportReminder(
        now: ZonedDateTime = ZonedDateTime.now(),
    ): Boolean =
        synchronized(ParticipantNotificationStateLock.monitor) {
            if (!canPost()) return@synchronized false
            val posted = try {
                createChannel()
                notificationManager.notify(
                    MONTHLY_REPORT_REMINDER_NOTIFICATION_ID,
                    buildMonthlyReportReminderNotification(now),
                )
                true
            } catch (_: RuntimeException) {
                false
            }
            if (posted) {
                deleteLegacyChannelSafely()
            }
            posted
        }

    fun cancelMonthlyReportReminder(): Boolean =
        synchronized(ParticipantNotificationStateLock.monitor) {
            cancelNotificationIdsSafely(
                notificationIds = setOf(MONTHLY_REPORT_REMINDER_NOTIFICATION_ID),
                cancel = notificationManager::cancel,
            )
        }

    internal fun buildMonthlyReportReminderNotification(
        now: ZonedDateTime = ZonedDateTime.now(),
    ): Notification {
        val title = applicationContext.getString(
            R.string.monthly_report_reminder_notification_title,
        )
        val text = applicationContext.getString(
            R.string.monthly_report_reminder_notification_text,
        )
        val timeoutMillis = timeoutUntilDateBoundaryMillis(
            now = now,
            boundaryDate = now.toLocalDate().plusDays(1),
            boundaryZone = now.zone,
        )
        return NotificationCompat.Builder(applicationContext, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification_assignment)
            .setColor(ContextCompat.getColor(applicationContext, R.color.brand_primary))
            .setContentTitle(title)
            .setContentText(text)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
            .setAutoCancel(true)
            .setLocalOnly(true)
            .setTimeoutAfter(timeoutMillis)
            .setVisibility(NotificationCompat.VISIBILITY_SECRET)
            .setPublicVersion(publicNotification())
            .setContentIntent(contentIntent(ParticipantReminderKind.MONTHLY_REPORT_REMINDER))
            .build()
    }

    internal fun buildNotification(
        plan: ReminderDeliveryPlan,
        publication: NotificationPublicationSpec,
    ): Notification {
        val content = notificationContentFor(plan, publication.kind)
        return NotificationCompat.Builder(applicationContext, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification_assignment)
            .setColor(ContextCompat.getColor(applicationContext, R.color.brand_primary))
            .setContentTitle(content.title)
            .setContentText(content.text)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
            .setAutoCancel(true)
            .setLocalOnly(true)
            .setOnlyAlertOnce(publication.silent)
            .setSilent(publication.silent)
            .setTimeoutAfter(publication.timeoutMillis)
            .setVisibility(NotificationCompat.VISIBILITY_SECRET)
            .setPublicVersion(publicNotification())
            .setContentIntent(contentIntent(publication.kind))
            .setGroup(GROUP_KEY_ASSIGNMENTS)
            .build()
    }

    internal fun buildSummaryNotification(
        plan: ReminderDeliveryPlan,
        publications: List<NotificationPublicationSpec>,
    ): Notification {
        val title = applicationContext.getString(R.string.assignment_summary_notification_title)
        val text = applicationContext.resources.getQuantityString(
            R.plurals.assignment_summary_notification_text,
            publications.size,
            publications.size,
        )
        val inboxStyle = NotificationCompat.InboxStyle()
            .setBigContentTitle(title)
            .setSummaryText(text)
        publications.forEach { pub ->
            val content = notificationContentFor(plan, pub.kind)
            inboxStyle.addLine("${content.title}: ${content.text}")
        }
        val leadKind = publications.firstOrNull()?.kind ?: ParticipantReminderKind.WEEKLY_OVERVIEW
        return NotificationCompat.Builder(applicationContext, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification_assignment)
            .setColor(ContextCompat.getColor(applicationContext, R.color.brand_primary))
            .setContentTitle(title)
            .setContentText(text)
            .setStyle(inboxStyle)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
            .setAutoCancel(true)
            .setLocalOnly(true)
            .setGroup(GROUP_KEY_ASSIGNMENTS)
            .setGroupSummary(true)
            .setOnlyAlertOnce(true)
            .setVisibility(NotificationCompat.VISIBILITY_SECRET)
            .setPublicVersion(publicNotification())
            .setContentIntent(contentIntent(leadKind))
            .build()
    }

    private fun notificationContentFor(
        plan: ReminderDeliveryPlan,
        kind: ParticipantReminderKind,
    ): NotificationContent = when (kind) {
        ParticipantReminderKind.SEVEN_DAYS_BEFORE ->
            if (plan.sevenDaysBeforeIsCatchUp) {
                catchUpContent(plan.sevenDaysBeforeCount)
            } else {
                NotificationContent(
                    title = applicationContext.getString(
                        R.string.assignment_seven_days_before_notification_title,
                    ),
                    text = applicationContext.resources.getQuantityString(
                        R.plurals.assignment_seven_days_before_notification_text,
                        plan.sevenDaysBeforeCount,
                        plan.sevenDaysBeforeCount,
                    ),
                )
            }
        ParticipantReminderKind.ONE_DAY_BEFORE ->
            if (plan.oneDayBeforeIsCatchUp) {
                catchUpContent(plan.oneDayBeforeCount)
            } else {
                NotificationContent(
                    title = applicationContext.getString(
                        R.string.assignment_one_day_before_notification_title,
                    ),
                    text = applicationContext.resources.getQuantityString(
                        R.plurals.assignment_one_day_before_notification_text,
                        plan.oneDayBeforeCount,
                        plan.oneDayBeforeCount,
                    ),
                )
            }
        ParticipantReminderKind.ON_DAY -> NotificationContent(
            title = applicationContext.getString(R.string.assignment_today_notification_title),
            text = applicationContext.resources.getQuantityString(
                R.plurals.assignment_today_notification_text,
                plan.dailyCount,
                plan.dailyCount,
            ),
        )
        ParticipantReminderKind.WEEKLY_OVERVIEW -> NotificationContent(
            title = applicationContext.getString(R.string.assignment_week_notification_title),
            text = applicationContext.resources.getQuantityString(
                R.plurals.assignment_week_notification_text,
                plan.weeklyCount,
                plan.weeklyCount,
            ),
        )
        ParticipantReminderKind.MONTHLY_REPORT_REMINDER -> NotificationContent(
            title = applicationContext.getString(
                R.string.monthly_report_reminder_notification_title,
            ),
            text = applicationContext.getString(
                R.string.monthly_report_reminder_notification_text,
            ),
        )
    }

    private fun catchUpContent(count: Int): NotificationContent = NotificationContent(
        title = applicationContext.getString(R.string.assignment_upcoming_notification_title),
        text = applicationContext.resources.getQuantityString(
            R.plurals.assignment_upcoming_notification_text,
            count,
            count,
        ),
    )

    fun cancelNotification(notificationId: Int): Boolean =
        cancelWithDurableFallback(setOf(notificationId))

    fun cancelAll(): Boolean {
        val assignmentsCancelled = cancelWithDurableFallback(
            ALL_PARTICIPANT_NOTIFICATION_IDS,
        )
        val reportCancelled = cancelMonthlyReportReminder()
        return assignmentsCancelled && reportCancelled
    }

    fun cancelEmptyReminders(
        settings: ParticipantNotificationSettings,
        plan: ReminderDeliveryPlan,
        previousDeliveryWasCombined: Boolean,
    ): Boolean =
        cancelWithDurableFallback(
            emptyReminderNotificationIds(
                settings = settings,
                plan = plan,
                previousDeliveryWasCombined = previousDeliveryWasCombined,
            ),
        )

    fun cancelDisabledReminders(
        settings: ParticipantNotificationSettings,
        previousDeliveryWasCombined: Boolean,
    ): Boolean =
        cancelWithDurableFallback(
            disabledReminderNotificationIds(
                settings = settings,
                previousDeliveryWasCombined = previousDeliveryWasCombined,
            ),
        )

    private fun cancelWithDurableFallback(
        notificationIds: Set<Int>,
    ): Boolean =
        synchronized(ParticipantNotificationStateLock.monitor) {
            if (notificationIds.isEmpty()) return@synchronized true
            val token = UUID.randomUUID().toString()
            val cleanupDebts =
                cleanupStore.cleanupAttemptDebts(notificationIds, token)
            val intentStored = cleanupStore.markCleanup(cleanupDebts)
            val failedIds = failedNotificationIdsAfterBoundedAttempts(
                notificationIds = notificationIds,
                cancel = notificationManager::cancel,
            )
            val completedDebts = cleanupDebts.filterTo(mutableSetOf()) {
                it.notificationId !in failedIds
            }
            val completionStored = cleanupStore.completeCleanup(completedDebts)
            val failedDebts = cleanupDebts.filterTo(mutableSetOf()) {
                it.notificationId in failedIds
            }
            val failureStored =
                failedDebts.isEmpty() || cleanupStore.markCleanup(failedDebts)
            if (
                shouldScheduleCleanupFallback(
                    intentStored = intentStored,
                    completionStored = completionStored,
                    failureStored = failureStored,
                    failedDebtsCount = failedDebts.size,
                )
            ) {
                ensureCleanupScheduled(
                    cleanupDebts.mapTo(mutableSetOf()) {
                        it.copy(
                            cancelIfStateMissing =
                                !intentStored || !completionStored || !failureStored,
                        )
                    },
                )
            }
            failedIds.isEmpty() && completionStored
        }

    private fun ensureCleanupScheduled(
        fallbackDebts: Set<ParticipantNotificationCleanupDebt> = emptySet(),
    ) {
        try {
            cleanupScheduler.enqueue(fallbackDebts)
        } catch (_: RuntimeException) {
            // The durable ID queue survives. A later cleanup reconciliation or
            // cancellation attempt will hand it to WorkManager again.
        }
    }

    private fun createChannel() {
        val activeChannel =
            notificationManager.getNotificationChannel(CHANNEL_ID)
        val legacyChannel =
            notificationManager.getNotificationChannel(LEGACY_CHANNEL_ID)
        if (
            activeChannel == null &&
            legacyChannel?.importance == NotificationManager.IMPORTANCE_NONE
        ) {
            throw SecurityException(
                "The participant reminder channel was disabled before migration",
            )
        }
        notificationManager.createNotificationChannel(
            notificationChannel(activeChannel ?: legacyChannel),
        )
    }

    internal fun notificationChannel(
        source: NotificationChannel? = null,
    ): NotificationChannel =
        NotificationChannel(
            CHANNEL_ID,
            applicationContext.getString(R.string.assignment_notification_channel_name),
            source?.importance ?: NotificationManager.IMPORTANCE_DEFAULT,
        ).apply {
            description = applicationContext.getString(
                R.string.assignment_notification_channel_description,
            )
            lockscreenVisibility = Notification.VISIBILITY_SECRET
            source?.let { previous ->
                setSound(previous.sound, previous.audioAttributes)
                enableVibration(previous.shouldVibrate())
                previous.vibrationPattern?.let { vibrationPattern = it }
                enableLights(previous.shouldShowLights())
                lightColor = previous.lightColor
                setShowBadge(previous.canShowBadge())
            }
        }

    private fun deleteLegacyChannelSafely() {
        repeat(MAX_CANCEL_ATTEMPTS) {
            try {
                notificationManager.deleteNotificationChannel(LEGACY_CHANNEL_ID)
                return
            } catch (_: RuntimeException) {
                // Retry once; an unused legacy channel is harmless if the
                // remote service remains unavailable.
            }
        }
    }

    private fun publicNotification(): Notification =
        NotificationCompat.Builder(applicationContext, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification_assignment)
            .setContentTitle(applicationContext.getString(R.string.app_name))
            .setContentText(
                applicationContext.getString(R.string.assignment_public_notification_text),
            )
            .setLocalOnly(true)
            .setVisibility(NotificationCompat.VISIBILITY_PUBLIC)
            .build()

    private fun contentIntent(kind: ParticipantReminderKind): PendingIntent {
        val uri = when (kind) {
            ParticipantReminderKind.ON_DAY -> ParticipantNotificationDeepLink.TODAY_URI
            ParticipantReminderKind.SEVEN_DAYS_BEFORE,
            ParticipantReminderKind.ONE_DAY_BEFORE,
            ParticipantReminderKind.WEEKLY_OVERVIEW -> ParticipantNotificationDeepLink.WEEK_URI
            ParticipantReminderKind.MONTHLY_REPORT_REMINDER ->
                ParticipantNotificationDeepLink.FIELD_SERVICE_URI
        }
        val intent = Intent(applicationContext, MainActivity::class.java).apply {
            action = Intent.ACTION_VIEW
            data = uri.toUri()
            flags = Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP
        }
        return PendingIntent.getActivity(
            applicationContext,
            notificationId(kind),
            intent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
    }

    private fun notificationId(kind: ParticipantReminderKind): Int =
        when (kind) {
            ParticipantReminderKind.SEVEN_DAYS_BEFORE -> SEVEN_DAYS_BEFORE_NOTIFICATION_ID
            ParticipantReminderKind.ONE_DAY_BEFORE -> ONE_DAY_BEFORE_NOTIFICATION_ID
            ParticipantReminderKind.ON_DAY -> DAILY_NOTIFICATION_ID
            ParticipantReminderKind.WEEKLY_OVERVIEW -> WEEKLY_NOTIFICATION_ID
            ParticipantReminderKind.MONTHLY_REPORT_REMINDER ->
                MONTHLY_REPORT_REMINDER_NOTIFICATION_ID
        }

    private data class NotificationContent(
        val title: String,
        val text: String,
    )

    internal companion object {
        const val CHANNEL_ID = "participant_assignment_reminders_v2"
        const val LEGACY_CHANNEL_ID = "participant_assignment_reminders_v1"
        const val GROUP_KEY_ASSIGNMENTS = "za.org.congregationassistant.ASSIGNMENTS_GROUP"
        const val SUMMARY_NOTIFICATION_ID = 0x43414d00
        const val DAILY_NOTIFICATION_ID = 0x43414d01
        const val WEEKLY_NOTIFICATION_ID = 0x43414d02
        const val SEVEN_DAYS_BEFORE_NOTIFICATION_ID = 0x43414d03
        const val ONE_DAY_BEFORE_NOTIFICATION_ID = 0x43414d04
        const val MONTHLY_REPORT_REMINDER_NOTIFICATION_ID = 0x43414d05

        /**
         * Every reminder kind occupies an independent slot because
         * Android applies one timeout to an entire notification. Post every
         * silent representation before the single audible one so a partial
         * publication failure cannot record an alert before its companion
         * representation is safely in place.
         */
        fun publicationSpecs(
            plan: ReminderDeliveryPlan,
            audibleKind: ParticipantReminderKind?,
        ): List<NotificationPublicationSpec> = buildList {
            require(
                audibleKind == null ||
                    when (audibleKind) {
                        ParticipantReminderKind.SEVEN_DAYS_BEFORE ->
                            plan.deliverSevenDaysBefore
                        ParticipantReminderKind.ONE_DAY_BEFORE ->
                            plan.deliverOneDayBefore
                        ParticipantReminderKind.ON_DAY -> plan.deliverDaily
                        ParticipantReminderKind.WEEKLY_OVERVIEW -> plan.deliverWeekly
                        ParticipantReminderKind.MONTHLY_REPORT_REMINDER -> false
                    },
            ) {
                "The audible reminder kind must be part of the publication plan"
            }
            if (plan.deliverWeekly) {
                add(
                    NotificationPublicationSpec(
                        kind = ParticipantReminderKind.WEEKLY_OVERVIEW,
                        notificationId = WEEKLY_NOTIFICATION_ID,
                        timeoutMillis = plan.weeklyTimeoutMillis,
                        silent =
                            audibleKind != ParticipantReminderKind.WEEKLY_OVERVIEW,
                    ),
                )
            }
            if (plan.deliverSevenDaysBefore) {
                add(
                    NotificationPublicationSpec(
                        kind = ParticipantReminderKind.SEVEN_DAYS_BEFORE,
                        notificationId = SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
                        timeoutMillis = plan.sevenDaysBeforeTimeoutMillis,
                        silent =
                            audibleKind != ParticipantReminderKind.SEVEN_DAYS_BEFORE,
                    ),
                )
            }
            if (plan.deliverOneDayBefore) {
                add(
                    NotificationPublicationSpec(
                        kind = ParticipantReminderKind.ONE_DAY_BEFORE,
                        notificationId = ONE_DAY_BEFORE_NOTIFICATION_ID,
                        timeoutMillis = plan.oneDayBeforeTimeoutMillis,
                        silent =
                            audibleKind != ParticipantReminderKind.ONE_DAY_BEFORE,
                    ),
                )
            }
            if (plan.deliverDaily) {
                add(
                    NotificationPublicationSpec(
                        kind = ParticipantReminderKind.ON_DAY,
                        notificationId = DAILY_NOTIFICATION_ID,
                        timeoutMillis = plan.dailyTimeoutMillis,
                        silent =
                            audibleKind != ParticipantReminderKind.ON_DAY,
                    ),
                )
            }
        }.sortedByDescending(NotificationPublicationSpec::silent)

        fun redundantNotificationId(
            deliverDaily: Boolean,
            deliverWeekly: Boolean,
            previousDeliveryWasCombined: Boolean = false,
        ): Int? =
            when {
                deliverDaily && !deliverWeekly && previousDeliveryWasCombined ->
                    WEEKLY_NOTIFICATION_ID
                !deliverDaily && deliverWeekly && previousDeliveryWasCombined ->
                    DAILY_NOTIFICATION_ID
                else -> null
            }

        /**
         * A settings toggle controls future reminders. If the visible reminder
         * is combined, retain it until a fresh standalone representation can
         * safely replace it; otherwise cancelling its daily slot would also
         * erase a still-enabled weekly reminder (or vice versa).
         */
        fun disabledReminderNotificationIds(
            settings: ParticipantNotificationSettings,
            previousDeliveryWasCombined: Boolean,
        ): Set<Int> {
            if (!settings.enabled) {
                return ALL_PARTICIPANT_NOTIFICATION_IDS
            }
            return buildSet {
                if (!settings.sevenDaysBeforeEnabled) {
                    add(SEVEN_DAYS_BEFORE_NOTIFICATION_ID)
                }
                if (!settings.oneDayBeforeEnabled) {
                    add(ONE_DAY_BEFORE_NOTIFICATION_ID)
                }
                when {
                    !settings.dailyEnabled && !settings.weeklyEnabled -> {
                        add(DAILY_NOTIFICATION_ID)
                        add(WEEKLY_NOTIFICATION_ID)
                    }
                    previousDeliveryWasCombined -> Unit
                    else -> {
                        if (!settings.dailyEnabled) add(DAILY_NOTIFICATION_ID)
                        if (!settings.weeklyEnabled) add(WEEKLY_NOTIFICATION_ID)
                    }
                }
                if (
                    contains(SEVEN_DAYS_BEFORE_NOTIFICATION_ID) &&
                    contains(ONE_DAY_BEFORE_NOTIFICATION_ID) &&
                    contains(DAILY_NOTIFICATION_ID) &&
                    contains(WEEKLY_NOTIFICATION_ID)
                ) {
                    add(SUMMARY_NOTIFICATION_ID)
                }
            }
        }

        fun emptyReminderNotificationIds(
            settings: ParticipantNotificationSettings,
            plan: ReminderDeliveryPlan,
            previousDeliveryWasCombined: Boolean,
        ): Set<Int> {
            if (!settings.enabled) return ALL_PARTICIPANT_NOTIFICATION_IDS
            return buildSet {
                if (
                    !settings.sevenDaysBeforeEnabled ||
                    plan.reconcileSevenDaysBefore && plan.sevenDaysBeforeCount == 0
                ) {
                    add(SEVEN_DAYS_BEFORE_NOTIFICATION_ID)
                }
                if (
                    !settings.oneDayBeforeEnabled ||
                    plan.reconcileOneDayBefore && plan.oneDayBeforeCount == 0
                ) {
                    add(ONE_DAY_BEFORE_NOTIFICATION_ID)
                }
                val hasDailyContent = settings.dailyEnabled && plan.dailyCount > 0
                val hasWeeklyContent = settings.weeklyEnabled && plan.weeklyCount > 0
                when {
                    !hasDailyContent && !hasWeeklyContent -> {
                        add(DAILY_NOTIFICATION_ID)
                        add(WEEKLY_NOTIFICATION_ID)
                    }
                    previousDeliveryWasCombined -> Unit
                    else -> {
                        if (!hasDailyContent) add(DAILY_NOTIFICATION_ID)
                        if (!hasWeeklyContent) add(WEEKLY_NOTIFICATION_ID)
                    }
                }
                if (
                    contains(SEVEN_DAYS_BEFORE_NOTIFICATION_ID) &&
                    contains(ONE_DAY_BEFORE_NOTIFICATION_ID) &&
                    contains(DAILY_NOTIFICATION_ID) &&
                    contains(WEEKLY_NOTIFICATION_ID)
                ) {
                    add(SUMMARY_NOTIFICATION_ID)
                }
            }
        }

        fun channelAllowsPosting(
            activeImportance: Int?,
            legacyImportance: Int?,
        ): Boolean =
            when {
                activeImportance != null ->
                    activeImportance != NotificationManager.IMPORTANCE_NONE
                legacyImportance != null ->
                    legacyImportance != NotificationManager.IMPORTANCE_NONE
                else -> true
            }

        fun publishReplacementSafely(
            redundantId: Int?,
            postReplacement: () -> Unit,
            cancelRedundant: (Int) -> Boolean,
        ): NotificationPublicationResult {
            // Post the new representation before removing whichever
            // standalone/combined slot it supersedes, so a failure never
            // erases the participant's last live reminder.
            try {
                postReplacement()
            } catch (_: RuntimeException) {
                return NotificationPublicationResult.NOT_PUBLISHED
            }
            if (redundantId == null) return NotificationPublicationResult.PUBLISHED
            val cleanupSucceeded = try {
                cancelRedundant(redundantId)
            } catch (_: RuntimeException) {
                false
            }
            return if (cleanupSucceeded) {
                NotificationPublicationResult.PUBLISHED
            } else {
                NotificationPublicationResult(
                    replacementPosted = true,
                    pendingCleanupId = redundantId,
                )
            }
        }

        /**
         * NotificationManager is a remote system service and can fail even
         * after a permission pre-check. Try each independent slot twice, keep
         * going after one failure, and report any remaining cleanup debt
         * without allowing an exception to terminate the reminder chain.
         */
        fun cancelNotificationIdsSafely(
            notificationIds: Set<Int>,
            cancel: (Int) -> Unit,
        ): Boolean =
            failedNotificationIdsAfterBoundedAttempts(
                notificationIds = notificationIds,
                cancel = cancel,
            ).isEmpty()

        fun failedNotificationIdsAfterBoundedAttempts(
            notificationIds: Set<Int>,
            cancel: (Int) -> Unit,
        ): Set<Int> {
            val failedIds = mutableSetOf<Int>()
            notificationIds.forEach { notificationId ->
                var cancelled = false
                repeat(MAX_CANCEL_ATTEMPTS) {
                    if (!cancelled) {
                        cancelled = try {
                            cancel(notificationId)
                            true
                        } catch (_: RuntimeException) {
                            false
                        }
                    }
                }
                if (!cancelled) failedIds += notificationId
            }
            return failedIds
        }

        fun shouldScheduleCleanupFallback(
            intentStored: Boolean,
            completionStored: Boolean,
            failureStored: Boolean,
            failedDebtsCount: Int,
        ): Boolean =
            !intentStored || !completionStored || !failureStored || failedDebtsCount > 0

        fun hasRuntimePermission(context: Context): Boolean =
            Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU ||
                context.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) ==
                PackageManager.PERMISSION_GRANTED

        private const val MAX_CANCEL_ATTEMPTS = 2
    }
}

internal data class NotificationPublicationResult(
    val replacementPosted: Boolean,
    val pendingCleanupId: Int? = null,
) {
    init {
        require(replacementPosted || pendingCleanupId == null)
    }

    internal companion object {
        val NOT_PUBLISHED = NotificationPublicationResult(replacementPosted = false)
        val PUBLISHED = NotificationPublicationResult(replacementPosted = true)
    }
}
