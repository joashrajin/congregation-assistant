package za.org.congregationassistant.notifications

import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import java.io.IOException
import java.time.Duration
import java.time.LocalTime
import java.time.YearMonth
import java.time.ZonedDateTime
import java.util.Locale
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.ReportReminderSchedule
import za.org.congregationassistant.data.SelfReportOverview

internal val DEFAULT_REPORT_REMINDER_DAYS: List<Int> = listOf(1, 8, 15)
internal const val DEFAULT_REPORT_REMINDER_HOUR = 19
internal const val MIN_REPORT_REMINDER_HOUR = 7
internal const val MAX_REPORT_REMINDER_HOUR = 20

internal data class MonthlyReportReminderConfig(
    val days: List<Int> = DEFAULT_REPORT_REMINDER_DAYS,
    val hour: Int = DEFAULT_REPORT_REMINDER_HOUR,
) {
    init {
        require(days.isNotEmpty() && days.size <= 10 && days.all { it in 1..28 }) {
            "Report reminder days must be 1 to 10 days between 1 and 28"
        }
        require(hour in MIN_REPORT_REMINDER_HOUR..MAX_REPORT_REMINDER_HOUR) {
            "Report reminder hour must be between $MIN_REPORT_REMINDER_HOUR and $MAX_REPORT_REMINDER_HOUR"
        }
    }

    internal companion object {
        fun fromServerSchedule(schedule: ReportReminderSchedule): MonthlyReportReminderConfig {
            val normalizedDays = schedule.days
                .filter { it in 1..28 }
                .distinct()
                .sorted()
                .take(10)
                .ifEmpty { DEFAULT_REPORT_REMINDER_DAYS }
            val normalizedHour = schedule.hour.coerceIn(
                MIN_REPORT_REMINDER_HOUR,
                MAX_REPORT_REMINDER_HOUR,
            )
            return MonthlyReportReminderConfig(
                days = normalizedDays,
                hour = normalizedHour,
            )
        }
    }
}

internal data class MonthlyReportReminderDecision(
    val shouldNotify: Boolean,
    val shouldCancelExisting: Boolean,
    val milestoneKey: String? = null,
    /** The reminder day this answer is about ([formatReportReminderDayKey]), once one has come this month. */
    val reminderDayKey: String? = null,
    /** Nothing is, or is any longer, to be shown for [reminderDayKey]: it is not tried again. */
    val settled: Boolean = false,
    /** A reminder is owed for [reminderDayKey], but not at this hour: the next opening of the hours shows it. */
    val catchUpPending: Boolean = false,
)

internal fun hasUnsubmittedDueReport(overview: SelfReportOverview): Boolean =
    overview.people.any { person ->
        person.months.any { month -> month.due && month.report == null }
    }

internal fun latestDueUnsubmittedPeriod(
    overview: SelfReportOverview,
    now: ZonedDateTime,
): YearMonth? =
    overview.people
        .asSequence()
        .flatMap { it.months.asSequence() }
        .filter { it.due && it.report == null }
        .map { YearMonth.of(it.year, it.month) }
        .maxOrNull()
        ?: if (hasUnsubmittedDueReport(overview)) YearMonth.from(now.toLocalDate()).minusMonths(1) else null

internal fun formatReportReminderMilestoneKey(
    duePeriod: YearMonth,
    milestoneDay: Int,
): String = String.format(
    Locale.US,
    "%04d-%02d:%02d",
    duePeriod.year,
    duePeriod.monthValue,
    milestoneDay,
)

/**
 * The reminder day that counts now: the latest of the congregation's days that has come
 * this month, or null before the first. A day the phone could not show (it ran late, was
 * offline or locked, or notifications were off) stays the one that counts on the days
 * after it, until the next reminder day comes or the month ends.
 */
internal fun currentReportReminderDay(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
): Int? = config.days.filter { it <= now.dayOfMonth }.maxOrNull()

/** Names a reminder day by the month it falls in, as "2026-04:08". */
internal fun formatReportReminderDayKey(
    now: ZonedDateTime,
    reminderDay: Int,
): String = formatReportReminderMilestoneKey(YearMonth.from(now.toLocalDate()), reminderDay)

/** The hours a report reminder may show in, on any day: the congregation's hour to 8:59 PM. */
internal fun isReportReminderHours(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
): Boolean = now.hour in config.hour..MAX_REPORT_REMINDER_HOUR

/**
 * Whether the reminder day that counts now is still to be finished: none of the phone's
 * checks has shown its reminder or found that none is owed ([handledDayKey] is the last
 * day one did). Read from what the phone stores, so it is known without the reports.
 */
internal fun reportReminderDayOpen(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
    handledDayKey: String?,
): Boolean {
    val day = currentReportReminderDay(now, config) ?: return false
    return handledDayKey != formatReportReminderDayKey(now, day)
}

/**
 * What to do about the report reminder now. A reminder is shown once for a reminder day:
 * on the day itself, or (the catch-up) on a later day of the month when the phone could
 * not show it then. Always inside the hours, never once the report was sent, never again
 * for a day already shown or finished ([lastDeliveredKey], [handledDayKey]), and only for
 * the latest reminder day, so a day that was missed is dropped once the next one has come.
 */
internal fun evaluateMonthlyReportReminder(
    now: ZonedDateTime,
    enabled: Boolean,
    config: MonthlyReportReminderConfig,
    overview: SelfReportOverview,
    lastDeliveredKey: String?,
    handledDayKey: String? = null,
): MonthlyReportReminderDecision {
    val reminderDay = currentReportReminderDay(now, config)
    val dayKey = reminderDay?.let { formatReportReminderDayKey(now, it) }
    // The congregation switches these on in WordPress; an older plugin sends no
    // schedule, which counts as off.
    if (!enabled || overview.reminderSchedule?.enabled != true) {
        return MonthlyReportReminderDecision(
            shouldNotify = false,
            shouldCancelExisting = true,
            reminderDayKey = dayKey,
            settled = dayKey != null,
        )
    }
    val duePeriod = latestDueUnsubmittedPeriod(overview, now)
        ?: return MonthlyReportReminderDecision(
            shouldNotify = false,
            shouldCancelExisting = true,
            reminderDayKey = dayKey,
            settled = dayKey != null,
        )
    if (reminderDay == null || dayKey == null) {
        return MonthlyReportReminderDecision(
            shouldNotify = false,
            shouldCancelExisting = false,
        )
    }
    val key = formatReportReminderMilestoneKey(duePeriod, reminderDay)
    if (handledDayKey == dayKey || lastDeliveredKey == key) {
        return MonthlyReportReminderDecision(
            shouldNotify = false,
            shouldCancelExisting = false,
            milestoneKey = key,
            reminderDayKey = dayKey,
            settled = true,
        )
    }
    if (!isReportReminderHours(now, config)) {
        return MonthlyReportReminderDecision(
            shouldNotify = false,
            shouldCancelExisting = false,
            milestoneKey = key,
            reminderDayKey = dayKey,
            catchUpPending = true,
        )
    }
    return MonthlyReportReminderDecision(
        shouldNotify = true,
        shouldCancelExisting = false,
        milestoneKey = key,
        reminderDayKey = dayKey,
    )
}

/**
 * Whether a reminder is still owed for the reminder day that counts now, going by reports
 * the app has just read: the congregation uses reminders, a due report is missing, and no
 * check has finished that day.
 */
internal fun reportReminderOwed(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
    overview: SelfReportOverview,
    handledDayKey: String?,
): Boolean =
    overview.reminderSchedule?.enabled == true &&
        hasUnsubmittedDueReport(overview) &&
        reportReminderDayOpen(now, config, handledDayKey)

/**
 * A locked phone cannot read the reports: how long until another try, or null when
 * the hours will have closed by then or no reminder day is waiting. The tries come as
 * often as the assignment reminders' do, so the reminder shows soon after the phone is
 * unlocked, on the reminder day or (the catch-up) on a later day of the month.
 */
internal fun delayUntilReportReminderUnlockRetry(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
    handledDayKey: String? = null,
): Duration? {
    val retry = now.plus(UNLOCK_RETRY_DELAY)
    return UNLOCK_RETRY_DELAY.takeIf {
        isReportReminderHours(now, config) &&
            reportReminderDayOpen(now, config, handledDayKey) &&
            retry.toLocalDate() == now.toLocalDate() &&
            retry.hour <= MAX_REPORT_REMINDER_HOUR
    }
}

private val UNLOCK_RETRY_DELAY: Duration = Duration.ofMinutes(UNLOCK_RETRY_INTERVAL_MINUTES)

/**
 * Whether opening the app, or unlocking the phone, should check for the report reminder
 * straight away: the hours are open and the reminder day that counts has not been
 * finished. An administrator phone that was locked at each planned try is unlocked now,
 * so this is its sure chance. The worker decides with the reports and shows nothing twice.
 */
internal fun reportReminderCatchUpDue(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
    handledDayKey: String?,
): Boolean =
    isReportReminderHours(now, config) && reportReminderDayOpen(now, config, handledDayKey)

/**
 * Whether a check that reads the reports should run now, when the reminder's work is
 * planned again (a switch or Android's permission changed, or the app came back): only
 * when a reminder may be owed ([reportReminderCatchUpDue]), or when the congregation's
 * days and hour were never read ([scheduleKnown] false), since the plan would then rest
 * on the app's own default. A day that is finished, or hours that are closed, ask the
 * server nothing: the planned check comes at its time.
 */
internal fun reportReminderImmediateCheckDue(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
    handledDayKey: String?,
    scheduleKnown: Boolean,
): Boolean = !scheduleKnown || reportReminderCatchUpDue(now, config, handledDayKey)

/**
 * The longest a phone waits between two checks. The congregation can change its days,
 * its hour or its switch in WordPress, and a phone that is not opened learns that only
 * from a check: with this it does so within a week, not only on its next reminder day.
 */
internal const val REPORT_REMINDER_MAX_WAIT_DAYS = 7L

/**
 * How long until the next planned check: the next reminder day at the congregation's
 * hour, and never more than [REPORT_REMINDER_MAX_WAIT_DAYS] days ahead. With
 * [catchUpPending] (a reminder day could not be finished) it is the next time the hours
 * open, today or tomorrow, when that is sooner: once a day, never at once, so a check
 * that keeps failing cannot run in a loop.
 */
internal fun delayUntilNextReportReminderCheck(
    now: ZonedDateTime,
    config: MonthlyReportReminderConfig,
    catchUpPending: Boolean = false,
): Duration {
    val sortedDays = config.days.distinct().sorted()
    val deliveryTime = LocalTime.of(config.hour, 0)
    val today = now.toLocalDate()
    val thisMonthCandidate = sortedDays
        .map { day -> today.withDayOfMonth(day).atTime(deliveryTime).atZone(now.zone) }
        .firstOrNull { candidate -> candidate.isAfter(now) }
    val nextReminderDay = thisMonthCandidate
        ?: today.plusMonths(1)
            .withDayOfMonth(sortedDays.first())
            .atTime(deliveryTime)
            .atZone(now.zone)
    val latest = today.plusDays(REPORT_REMINDER_MAX_WAIT_DAYS).atTime(deliveryTime).atZone(now.zone)
    val planned = if (catchUpPending) {
        val opensToday = today.atTime(deliveryTime).atZone(now.zone)
        val nextOpening = if (opensToday.isAfter(now)) {
            opensToday
        } else {
            today.plusDays(1).atTime(deliveryTime).atZone(now.zone)
        }
        minOf(nextOpening, nextReminderDay)
    } else {
        nextReminderDay
    }
    val next = minOf(planned, latest)
    return Duration.between(now, next).coerceAtLeast(Duration.ZERO)
}

/**
 * Stores the days and hour an answer of GET /reports gave, and returns what counts now.
 * An older plugin sends none: the app's default is then stored as what was read, so the
 * phone does not go on asking for a schedule that server will never send.
 */
internal fun storeReportReminderSchedule(
    preferences: ParticipantNotificationPreferences,
    overview: SelfReportOverview,
): MonthlyReportReminderConfig {
    val fromServer = overview.reminderSchedule?.let(MonthlyReportReminderConfig::fromServerSchedule)
    val config = fromServer ?: preferences.reportReminderConfig()
    if (fromServer != null || !preferences.reportReminderScheduleKnown()) {
        preferences.updateReportReminderConfig(config)
    }
    return config
}

/** The report reminder's work as what the phone stores says it should be planned. */
internal data class StoredReportReminderPlan(
    val config: MonthlyReportReminderConfig,
    /** The generation the work is planned in: work of an earlier one does nothing. */
    val generation: Long,
    /** The reminder day that counts is not finished: the next opening of the hours tries it. */
    val catchUpPending: Boolean,
    /** The hours are open for it now, so one check runs at once. */
    val checkNow: Boolean,
)

/**
 * Reads the plan for the generation current now, or null while the reminder is off. A
 * caller that has just moved the generation (Android's notifications found off, the
 * clock changed) plans this, so the reminder's checks do not end with the old generation.
 */
internal fun storedReportReminderPlan(
    preferences: ParticipantNotificationPreferences,
    now: ZonedDateTime,
): StoredReportReminderPlan? {
    if (!preferences.settings().monthlyReportEnabled) return null
    val config = preferences.reportReminderConfig()
    val handledDayKey = preferences.reportReminderHandledDayKey()
    return StoredReportReminderPlan(
        config = config,
        generation = preferences.workGeneration(),
        catchUpPending = reportReminderDayOpen(now, config, handledDayKey),
        checkNow = reportReminderCatchUpDue(now, config, handledDayKey),
    )
}

/**
 * Carries out what a check decided, and says whether the reminder day is still owed
 * (true: the next opening of the hours tries again). A reminder counts as shown only
 * when Android took it ([show]) and that was stored ([recordShown], its key and its day
 * together); a day with nothing to show is finished ([recordHandled]) and not asked
 * about again.
 */
internal fun finishReportReminderCheck(
    decision: MonthlyReportReminderDecision,
    show: () -> Boolean,
    recordShown: (milestoneKey: String, dayKey: String) -> Boolean,
    recordHandled: (dayKey: String) -> Unit,
): Boolean {
    val dayKey = decision.reminderDayKey
    val milestoneKey = decision.milestoneKey
    return when {
        decision.shouldNotify && milestoneKey != null && dayKey != null ->
            // Not shown after all: the next opening of the hours tries again.
            !(show() && recordShown(milestoneKey, dayKey))
        decision.settled && dayKey != null -> {
            recordHandled(dayKey)
            false
        }
        else -> decision.catchUpPending
    }
}

internal object MonthlyReportReminderWorkScheduler {
    const val WORK_TAG = "participant-monthly-report-reminder"
    const val WORK_GENERATION_KEY = "participant-monthly-report-reminder-generation"
    private const val NEXT_WORK_NAME_PREFIX = "participant-monthly-report-next-v1-generation"
    private const val IMMEDIATE_WORK_NAME_PREFIX = "participant-monthly-report-immediate-v1-generation"
    private const val MIN_BACKOFF_MINUTES = 15L

    fun scheduleNext(
        context: Context,
        config: MonthlyReportReminderConfig,
        generation: Long,
        now: ZonedDateTime = ZonedDateTime.now(),
        catchUpPending: Boolean = false,
        delay: Duration = delayUntilNextReportReminderCheck(now, config, catchUpPending),
    ) {
        val request = OneTimeWorkRequestBuilder<MonthlyReportReminderWorker>()
            .setInputData(workDataOf(WORK_GENERATION_KEY to generation))
            .setConstraints(
                Constraints.Builder()
                    .setRequiredNetworkType(NetworkType.CONNECTED)
                    .build(),
            )
            .setInitialDelay(delay.toMillis(), TimeUnit.MILLISECONDS)
            .setBackoffCriteria(
                BackoffPolicy.EXPONENTIAL,
                MIN_BACKOFF_MINUTES,
                TimeUnit.MINUTES,
            )
            .addTag(WORK_TAG)
            .build()
        WorkManager.getInstance(context.applicationContext).enqueueUniqueWork(
            "$NEXT_WORK_NAME_PREFIX-$generation",
            ExistingWorkPolicy.REPLACE,
            request,
        )
    }

    fun enqueueImmediate(
        context: Context,
        generation: Long,
    ) {
        val request = OneTimeWorkRequestBuilder<MonthlyReportReminderWorker>()
            .setInputData(workDataOf(WORK_GENERATION_KEY to generation))
            .setConstraints(
                Constraints.Builder()
                    .setRequiredNetworkType(NetworkType.CONNECTED)
                    .build(),
            )
            .setBackoffCriteria(
                BackoffPolicy.EXPONENTIAL,
                MIN_BACKOFF_MINUTES,
                TimeUnit.MINUTES,
            )
            .addTag(WORK_TAG)
            .build()
        WorkManager.getInstance(context.applicationContext).enqueueUniqueWork(
            "$IMMEDIATE_WORK_NAME_PREFIX-$generation",
            ExistingWorkPolicy.KEEP,
            request,
        )
    }

    /**
     * Plans the next check again in the current generation, when this reminder is on. A
     * reminder day that is not finished is tried at the next opening of the hours, and at
     * once while they are open.
     */
    fun rescheduleIfEnabled(context: Context) {
        val preferences = ParticipantNotificationPreferences(context.applicationContext)
        val now = ZonedDateTime.now()
        val plan = synchronized(ParticipantNotificationStateLock.monitor) {
            storedReportReminderPlan(preferences, now)
        } ?: return
        scheduleNext(
            context,
            config = plan.config,
            generation = plan.generation,
            now = now,
            catchUpPending = plan.catchUpPending,
        )
        if (plan.checkNow) {
            enqueueImmediate(context, plan.generation)
        }
    }

    /**
     * The phone is in use (the app was opened, or the phone unlocked while the app's
     * process was alive): checks now when the hours are open and a reminder day is not
     * finished. The worker itself checks that notifications are allowed.
     */
    fun enqueueCatchUpIfDue(context: Context) {
        val preferences = ParticipantNotificationPreferences(context.applicationContext)
        val generation = synchronized(ParticipantNotificationStateLock.monitor) {
            val due = preferences.settings().monthlyReportEnabled &&
                reportReminderCatchUpDue(
                    now = ZonedDateTime.now(),
                    config = preferences.reportReminderConfig(),
                    handledDayKey = preferences.reportReminderHandledDayKey(),
                )
            if (due) preferences.workGeneration() else null
        } ?: return
        enqueueImmediate(context, generation)
    }

    fun cancel(context: Context) {
        WorkManager.getInstance(context.applicationContext).cancelAllWorkByTag(WORK_TAG)
    }
}

internal object MonthlyReportReminderWorkerLock {
    val mutex = Mutex()
}

internal class MonthlyReportReminderWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : CoroutineWorker(applicationContext, parameters) {
    private val preferences = ParticipantNotificationPreferences(applicationContext)
    private val publisher = ParticipantNotificationPublisher(applicationContext)
    private val workGeneration = inputData.getLong(
        MonthlyReportReminderWorkScheduler.WORK_GENERATION_KEY,
        0L,
    )

    override suspend fun doWork(): Result =
        MonthlyReportReminderWorkerLock.mutex.withLock {
            runCheck()
        }

    private suspend fun runCheck(): Result {
        publisher.reconcilePendingCleanup()
        val initialSettings = preferences.settings()
        if (!ownsCurrentGeneration(initialSettings)) return Result.success()

        val api = MobileApiProvider.get(applicationContext)
        val session = api.currentSession()
        if (api.isCredentialDeviceLocked()) {
            rescheduleAfterLock()
            return Result.success()
        }
        if (
            session == null ||
            !ParticipantNotificationContract.canReceiveReminders(session) ||
            api.backgroundCredentialAccessState() != BackgroundCredentialAccessState.COMPATIBLE
        ) {
            return Result.success()
        }

        if (!publisher.canPost()) {
            rescheduleFromStoredIfOwned()
            return Result.success()
        }

        val overview = try {
            api.selfReports()
        } catch (error: CancellationException) {
            throw error
        } catch (_: CredentialDeviceLockedException) {
            rescheduleAfterLock()
            return Result.success()
        } catch (error: Exception) {
            if (isRetryable(error) && runAttemptCount < MAX_RETRY_ATTEMPTS) {
                return Result.retry()
            }
            rescheduleFromStoredIfOwned()
            return Result.success()
        }

        val now = ZonedDateTime.now()
        val catchUpPending = synchronized(ParticipantNotificationStateLock.monitor) {
            val latestSettings = preferences.settings()
            if (!ownsCurrentGeneration(latestSettings)) return@synchronized false
            val updatedConfig = storeReportReminderSchedule(preferences, overview)
            val decision = evaluateMonthlyReportReminder(
                now = now,
                enabled = latestSettings.monthlyReportEnabled,
                config = updatedConfig,
                overview = overview,
                lastDeliveredKey = preferences.lastReportReminderKey(),
                handledDayKey = preferences.reportReminderHandledDayKey(),
            )
            if (decision.shouldCancelExisting) {
                publisher.cancelMonthlyReportReminder()
            }
            finishReportReminderCheck(
                decision = decision,
                show = { publisher.publishMonthlyReportReminder(now) },
                recordShown = preferences::recordReportReminderShown,
                recordHandled = preferences::recordReportReminderHandledDay,
            )
        }

        rescheduleNextIfOwned(now, catchUpPending = catchUpPending)
        return Result.success()
    }

    private fun ownsCurrentGeneration(settings: ParticipantNotificationSettings): Boolean =
        settings.monthlyReportEnabled &&
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = workGeneration,
                currentGeneration = preferences.workGeneration(),
            )

    private fun rescheduleAfterLock() {
        // Best effort: an unlock while this process is still alive checks at once.
        UnlockCatchUp.arm(applicationContext)
        val now = ZonedDateTime.now()
        val retryIn = synchronized(ParticipantNotificationStateLock.monitor) {
            delayUntilReportReminderUnlockRetry(
                now,
                preferences.reportReminderConfig(),
                preferences.reportReminderHandledDayKey(),
            )
        }
        if (retryIn != null) {
            rescheduleNextIfOwned(now = now, retryIn = retryIn)
        } else {
            rescheduleFromStoredIfOwned(now)
        }
    }

    /**
     * The reports could not be read, or nothing can be shown: a reminder day that is not
     * finished is tried again when the hours next open, once a day.
     */
    private fun rescheduleFromStoredIfOwned(now: ZonedDateTime = ZonedDateTime.now()) {
        val open = synchronized(ParticipantNotificationStateLock.monitor) {
            reportReminderDayOpen(
                now,
                preferences.reportReminderConfig(),
                preferences.reportReminderHandledDayKey(),
            )
        }
        rescheduleNextIfOwned(now = now, catchUpPending = open)
    }

    private fun rescheduleNextIfOwned(
        now: ZonedDateTime = ZonedDateTime.now(),
        retryIn: Duration? = null,
        catchUpPending: Boolean = false,
    ) {
        val (config, generation) = synchronized(ParticipantNotificationStateLock.monitor) {
            val latest = preferences.settings()
            if (!ownsCurrentGeneration(latest)) return
            preferences.reportReminderConfig() to preferences.workGeneration()
        }
        MonthlyReportReminderWorkScheduler.scheduleNext(
            context = applicationContext,
            config = config,
            generation = generation,
            now = now,
            delay = retryIn ?: delayUntilNextReportReminderCheck(now, config, catchUpPending),
        )
    }

    private fun isRetryable(error: Exception): Boolean =
        error is IOException ||
            (error is ApiException && (error.status == 429 || error.status >= 500))

    private companion object {
        private const val MAX_RETRY_ATTEMPTS = 2
    }
}
