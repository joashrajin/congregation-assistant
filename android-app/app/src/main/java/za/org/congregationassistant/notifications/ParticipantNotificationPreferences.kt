package za.org.congregationassistant.notifications

import android.annotation.SuppressLint
import android.content.Context
import android.content.SharedPreferences
import java.security.MessageDigest
import java.time.LocalDate

/**
 * Stores only explicit user choices and non-sensitive delivery anchors.
 *
 * Assignment titles, roles, participant details, and API responses must never
 * be written here. Delivery/reconciliation dates are schedule-derived metadata
 * and can imply assignment timing, but never retain an assignment identifier.
 */
@SuppressLint("UseKtx")
internal class ParticipantNotificationPreferences internal constructor(
    private val preferences: SharedPreferences,
) {
    constructor(context: Context) : this(
        context.applicationContext.getSharedPreferences(
            PREFERENCES_NAME,
            Context.MODE_PRIVATE,
        ),
    )

    fun settings(): ParticipantNotificationSettings {
        val hour = preferences.safeInt(REMINDER_HOUR, DEFAULT_REMINDER_HOUR)
            .takeIf { it in 0..23 } ?: DEFAULT_REMINDER_HOUR
        val minute = preferences.safeInt(REMINDER_MINUTE, DEFAULT_REMINDER_MINUTE)
            .takeIf { it in 0..59 } ?: DEFAULT_REMINDER_MINUTE
        return ParticipantNotificationSettings(
            sevenDaysBeforeEnabled = preferences.safeBoolean(SEVEN_DAYS_BEFORE_ENABLED),
            oneDayBeforeEnabled = preferences.safeBoolean(ONE_DAY_BEFORE_ENABLED),
            dailyEnabled = preferences.safeBoolean(DAILY_ENABLED),
            weeklyEnabled = preferences.safeBoolean(WEEKLY_ENABLED),
            monthlyReportEnabled = preferences.safeBoolean(MONTHLY_REPORT_ENABLED),
            reminderHour = hour,
            reminderMinute = minute,
        )
    }

    fun exactLeadTimesSupport(): Boolean? =
        preferences.safeNullableBoolean(EXACT_LEAD_TIMES_SUPPORTED)

    @SuppressLint("ApplySharedPref")
    fun recordExactLeadTimesSupport(supported: Boolean): Boolean =
        preferences.edit()
            .putBoolean(EXACT_LEAD_TIMES_SUPPORTED, supported)
            .commit()

    /**
     * A new connection, or an "Allow" in the dialog after connecting, waits for
     * a load that reads the assignments before its starting reminders turn on.
     */
    fun reminderDefaultsDue(): Boolean = preferences.safeBoolean(REMINDER_DEFAULTS_DUE)

    @SuppressLint("ApplySharedPref")
    fun setReminderDefaultsDue(due: Boolean): Boolean {
        val editor = preferences.edit()
        if (due) editor.putBoolean(REMINDER_DEFAULTS_DUE, true) else editor.remove(REMINDER_DEFAULTS_DUE)
        return editor.commit()
    }

    fun workGeneration(): Long =
        preferences.safeLong(WORK_GENERATION, DEFAULT_WORK_GENERATION)
            .takeIf { it >= DEFAULT_WORK_GENERATION }
            ?: DEFAULT_WORK_GENERATION

    fun nextWorkGenerationForClockChange(): Long? =
        nextClockRebaseWorkGeneration(workGeneration())

    fun completedClockRebaseEventId(): String? =
        preferences.safeString(COMPLETED_CLOCK_REBASE_EVENT_ID)
            ?.takeIf {
                it.isNotBlank() &&
                    it.length <=
                    ParticipantNotificationWorkScheduler.MAX_CLOCK_REBASE_EVENT_ID_LENGTH
            }

    /**
     * Rewrites the completion marker synchronously when WorkManager restores a
     * coordinator that may have died after commit but before returning success.
     */
    @SuppressLint("ApplySharedPref")
    fun confirmCompletedClockRebase(eventId: String): Boolean =
        completedClockRebaseEventId() == eventId &&
            preferences.edit()
                .putString(COMPLETED_CLOCK_REBASE_EVENT_ID, eventId)
                .commit()

    /**
     * Accepts a prepared clock-change generation only after its replacement
     * WorkManager requests are durable. The expected generation and settings
     * make a concurrent opt-out, reminder-time change, or disconnect win.
     */
    @SuppressLint("ApplySharedPref")
    fun commitPreparedClockChangeGeneration(
        expectedGeneration: Long,
        expectedSettings: ParticipantNotificationSettings,
        preparedGeneration: Long,
        eventId: String,
    ): Boolean {
        if (
            workGeneration() != expectedGeneration ||
            settings() != expectedSettings ||
            !expectedSettings.enabled ||
            preparedGeneration != nextClockRebaseWorkGeneration(expectedGeneration) ||
            eventId.isBlank() ||
            eventId.length >
            ParticipantNotificationWorkScheduler.MAX_CLOCK_REBASE_EVENT_ID_LENGTH
        ) {
            return false
        }
        val editor = preferences.edit()
            .putLong(WORK_GENERATION, preparedGeneration)
            .putString(COMPLETED_CLOCK_REBASE_EVENT_ID, eventId)
        if (preferences.contains(BLOCKED_WORK_GENERATION)) {
            // Preserve the permission-blocked state in the new namespace so a
            // clock-change probe does not needlessly advance the epoch again.
            editor.putLong(BLOCKED_WORK_GENERATION, preparedGeneration)
        }
        return editor.commit()
    }

    /**
     * Invalidates every queued worker in the current generation exactly once
     * while delivery is blocked. This lets a later permission grant use fresh
     * generation-scoped unique work without cancelling an authenticated run.
     */
    @SuppressLint("ApplySharedPref")
    fun blockDeliveryForGeneration(expectedGeneration: Long? = null): Boolean {
        val current = workGeneration()
        if (expectedGeneration != null && expectedGeneration != current) return true
        val blockedGeneration = preferences.safeNullableLong(BLOCKED_WORK_GENERATION)
        val nextGeneration = if (blockedGeneration != current) {
            nextSettingsWorkGeneration(current) ?: return false
        } else {
            null
        }
        val editor = preferences.edit()
            .removeDeliveryState(includePendingCleanupId = false)
        if (nextGeneration != null) {
            editor
                .putLong(WORK_GENERATION, nextGeneration)
                .putLong(BLOCKED_WORK_GENERATION, nextGeneration)
        }
        return editor.commit()
    }

    /** Android was found not to allow this app's reminders, and has not been found to since. */
    fun deliveryBlocked(): Boolean = preferences.contains(BLOCKED_WORK_GENERATION)

    @SuppressLint("ApplySharedPref")
    fun markDeliveryAvailable(): Boolean {
        if (!preferences.contains(BLOCKED_WORK_GENERATION)) return true
        return preferences.edit().remove(BLOCKED_WORK_GENERATION).commit()
    }

    @SuppressLint("ApplySharedPref")
    fun updateSettings(settings: ParticipantNotificationSettings): Boolean {
        val previous = settings()
        val editor = preferences.edit()
            .putBoolean(SEVEN_DAYS_BEFORE_ENABLED, settings.sevenDaysBeforeEnabled)
            .putBoolean(ONE_DAY_BEFORE_ENABLED, settings.oneDayBeforeEnabled)
            .putBoolean(DAILY_ENABLED, settings.dailyEnabled)
            .putBoolean(WEEKLY_ENABLED, settings.weeklyEnabled)
            .putBoolean(MONTHLY_REPORT_ENABLED, settings.monthlyReportEnabled)
            .putInt(REMINDER_HOUR, settings.reminderHour)
            .putInt(REMINDER_MINUTE, settings.reminderMinute)
        if (previous.sevenDaysBeforeEnabled && !settings.sevenDaysBeforeEnabled) {
            editor.removeKeys(SEVEN_DAYS_BEFORE_STATE_KEYS)
        }
        if (previous.oneDayBeforeEnabled && !settings.oneDayBeforeEnabled) {
            editor.removeKeys(ONE_DAY_BEFORE_STATE_KEYS)
        }
        if (previous.dailyEnabled && !settings.dailyEnabled) {
            editor.removeKeys(DAILY_STATE_KEYS)
        }
        if (previous.weeklyEnabled && !settings.weeklyEnabled) {
            editor.removeKeys(WEEKLY_STATE_KEYS)
        }
        if (previous.monthlyReportEnabled && !settings.monthlyReportEnabled) {
            editor.remove(LAST_REPORT_REMINDER_KEY).remove(REPORT_REMINDER_HANDLED_DAY)
        }
        if (previous.monthlyReportEnabled != settings.monthlyReportEnabled) {
            // The person's own choice: the starting "on" never comes back over it.
            editor.putBoolean(MONTHLY_REPORT_DEFAULT_DONE, true)
        }
        if (
            !settings.enabled ||
            (!settings.dailyEnabled && !settings.weeklyEnabled)
        ) {
            editor.removeKeys(REPRESENTATION_STATE_KEYS)
        } else {
            val replacementRequired =
                settings.dailyEnabled != settings.weeklyEnabled &&
                    (
                        lastDeliveryWasCombined() ||
                            standaloneReplacementRequired()
                        )
            if (replacementRequired) {
                editor.putBoolean(STANDALONE_REPLACEMENT_REQUIRED, true)
            } else {
                editor.remove(STANDALONE_REPLACEMENT_REQUIRED)
            }
        }
        // Any changed setting invalidates the previous scheduling/publication
        // snapshot. In particular, a partial opt-out must get a distinct
        // immediate-work name so KEEP cannot coalesce its required silent
        // combined-to-standalone rebuild with a Worker that is finishing.
        if (previous != settings) {
            val nextGeneration =
                nextSettingsWorkGeneration(workGeneration()) ?: return false
            editor.putLong(WORK_GENERATION, nextGeneration)
        }
        return editor.commit()
    }

    fun deliveryAnchors(): ReminderDeliveryAnchors = ReminderDeliveryAnchors(
        sevenDaysBeforeDate = preferences.safeDate(SEVEN_DAYS_BEFORE_DATE),
        sevenDaysBeforeDigest = preferences.safeDigest(SEVEN_DAYS_BEFORE_DIGEST),
        sevenDaysBeforeEvaluationStart =
            preferences.safeDate(SEVEN_DAYS_BEFORE_EVALUATION_START),
        sevenDaysBeforeEvaluatedThrough =
            preferences.safeDate(SEVEN_DAYS_BEFORE_EVALUATED_THROUGH),
        sevenDaysBeforeEvaluationReferenceDate =
            preferences.safeDate(SEVEN_DAYS_BEFORE_EVALUATION_REFERENCE_DATE),
        oneDayBeforeDate = preferences.safeDate(ONE_DAY_BEFORE_DATE),
        oneDayBeforeDigest = preferences.safeDigest(ONE_DAY_BEFORE_DIGEST),
        oneDayBeforeEvaluationStart =
            preferences.safeDate(ONE_DAY_BEFORE_EVALUATION_START),
        oneDayBeforeEvaluatedThrough =
            preferences.safeDate(ONE_DAY_BEFORE_EVALUATED_THROUGH),
        oneDayBeforeEvaluationReferenceDate =
            preferences.safeDate(ONE_DAY_BEFORE_EVALUATION_REFERENCE_DATE),
        dailyDate = preferences.safeDate(DAILY_DATE),
        dailyDigest = preferences.safeDigest(DAILY_DIGEST),
        weeklyWeekStart = preferences.safeDate(WEEKLY_WEEK_START),
        weeklyReferenceDate = preferences.safeDate(WEEKLY_REFERENCE_DATE),
        weeklyDigest = preferences.safeDigest(WEEKLY_DIGEST),
        weeklyVisibleDigest = preferences.safeDigest(WEEKLY_VISIBLE_DIGEST),
        weeklyCount = preferences.safeNullableInt(WEEKLY_COUNT)?.takeIf { it >= 0 },
        weeklyProjections = preferences.safeWeeklyProjections(),
    )

    fun pendingNotificationCleanupId(): Int? =
        preferences.safeNullableInt(PENDING_NOTIFICATION_CLEANUP_ID)
            ?.takeIf(::isParticipantNotificationId)

    /**
     * Finishes a replacement whose new standalone notification and delivery
     * anchors were already stored. Cancellation is idempotent, so a failed
     * commit simply leaves the cleanup marker for the next Worker retry.
     */
    @SuppressLint("ApplySharedPref")
    fun completePendingNotificationCleanup(expectedId: Int): Boolean {
        val pendingId = pendingNotificationCleanupId()
        if (pendingId != expectedId) return pendingId == null
        return preferences.edit()
            .remove(PENDING_NOTIFICATION_CLEANUP_ID)
            .putBoolean(LAST_DELIVERY_WAS_COMBINED, false)
            .remove(STANDALONE_REPLACEMENT_REQUIRED)
            .putInt(
                NOTIFICATION_REPRESENTATION_VERSION,
                CURRENT_NOTIFICATION_REPRESENTATION_VERSION,
            )
            .commit()
    }

    /**
     * Once an enabled reminder set becomes empty, its previous digest must no
     * longer suppress a later restoration of the same assignment occurrence.
     */
    @SuppressLint("ApplySharedPref")
    fun clearEmptyContentAnchors(
        plan: ReminderDeliveryPlan,
    ): Boolean {
        require(
            plan.sevenDaysBeforeCount >= 0 &&
                plan.oneDayBeforeCount >= 0 &&
                plan.dailyCount >= 0 &&
                plan.weeklyCount >= 0,
        )
        val clearSevenDaysBefore =
            plan.reconcileSevenDaysBefore && plan.sevenDaysBeforeCount == 0
        val clearOneDayBefore =
            plan.reconcileOneDayBefore && plan.oneDayBeforeCount == 0
        val clearDaily = plan.dailyCount == 0
        val clearWeekly = plan.weeklyCount == 0
        if (
            !clearSevenDaysBefore &&
            !clearOneDayBefore &&
            !clearDaily &&
            !clearWeekly
        ) {
            return true
        }
        val editor = preferences.edit()
        if (clearSevenDaysBefore) {
            editor.removeKeys(SEVEN_DAYS_BEFORE_ANCHOR_KEYS)
        }
        if (clearOneDayBefore) {
            editor.removeKeys(ONE_DAY_BEFORE_ANCHOR_KEYS)
        }
        if (clearDaily) {
            editor.removeKeys(DAILY_STATE_KEYS)
        }
        if (clearWeekly) {
            editor.removeKeys(WEEKLY_STATE_KEYS)
        }
        return editor.commit()
    }

    /**
     * This legacy-named flag records that both fixed notification slots were
     * last published together. Remembering that representation lets a later
     * standalone update remove only the obsolete half.
     */
    fun lastDeliveryWasCombined(): Boolean =
        preferences.safeBoolean(LAST_DELIVERY_WAS_COMBINED)

    fun standaloneReplacementRequired(): Boolean =
        preferences.safeBoolean(STANDALONE_REPLACEMENT_REQUIRED)

    /**
     * Earlier 0.3.0 builds stored a combined daily+weekly reminder in the daily
     * slot. Updated builds use two independently expiring slots. The existing
     * LAST_DELIVERY_WAS_COMBINED bit cannot distinguish those representations,
     * so a durable version marker makes the one-time silent rebuild explicit.
     */
    fun requiresLegacyCombinedRepresentationMigration(): Boolean =
        lastDeliveryWasCombined() &&
            preferences.safeInt(
                NOTIFICATION_REPRESENTATION_VERSION,
                LEGACY_NOTIFICATION_REPRESENTATION_VERSION,
            ) != CURRENT_NOTIFICATION_REPRESENTATION_VERSION

    /**
     * Binds an opt-in to one opaque mobile device session without retaining
     * the device ID itself. A different pairing must make a fresh choice.
     */
    @SuppressLint("ApplySharedPref")
    fun bindSession(deviceId: String): SessionBindingResult {
        val digest = sessionDigest(deviceId)
        val existing = preferences.safeDigest(SESSION_BINDING_DIGEST)
        if (existing == digest) return SessionBindingResult.MATCHED
        if (
            existing != null ||
            preferences.contains(SESSION_BINDING_DIGEST) ||
            preferences.all.keys.any {
                it != SESSION_BINDING_DIGEST && it != WORK_GENERATION
            }
        ) {
            // A malformed/missing binding alongside reminder state is not a
            // fresh install. Fail closed so opt-in choices and delivery anchors
            // can never drift to a different participant after local damage.
            return if (clearAll()) {
                SessionBindingResult.DIFFERENT_SESSION_CLEARED
            } else {
                SessionBindingResult.STORAGE_FAILURE
            }
        }
        return if (
            preferences.edit().putString(SESSION_BINDING_DIGEST, digest).commit()
        ) {
            SessionBindingResult.BOUND
        } else {
            SessionBindingResult.STORAGE_FAILURE
        }
    }

    /**
     * Atomically advances non-content reconciliation dates and, when a card
     * was actually posted, its delivery digest. Empty and duplicate known
     * windows still need the former; unknown windows leave every lead field
     * absent from the plan and therefore preserve stored state.
     */
    @SuppressLint("ApplySharedPref")
    fun recordPlanState(
        date: LocalDate,
        weekStart: LocalDate,
        plan: ReminderDeliveryPlan,
        pendingCleanupId: Int? = null,
    ): Boolean {
        require(pendingCleanupId == null || isParticipantNotificationId(pendingCleanupId))
        val editor = preferences.edit()
        plan.sevenDaysBeforeEvaluatedThrough?.let { evaluatedThrough ->
            editor.putString(
                SEVEN_DAYS_BEFORE_EVALUATED_THROUGH,
                evaluatedThrough.toString(),
            )
            plan.sevenDaysBeforeEvaluationStart?.let { windowStart ->
                editor.putString(
                    SEVEN_DAYS_BEFORE_EVALUATION_START,
                    windowStart.toString(),
                )
            } ?: editor.remove(SEVEN_DAYS_BEFORE_EVALUATION_START)
            plan.sevenDaysBeforeEvaluationReferenceDate?.let { referenceDate ->
                editor.putString(
                    SEVEN_DAYS_BEFORE_EVALUATION_REFERENCE_DATE,
                    referenceDate.toString(),
                )
            } ?: editor.remove(SEVEN_DAYS_BEFORE_EVALUATION_REFERENCE_DATE)
        }
        plan.oneDayBeforeEvaluatedThrough?.let { evaluatedThrough ->
            editor.putString(
                ONE_DAY_BEFORE_EVALUATED_THROUGH,
                evaluatedThrough.toString(),
            )
            plan.oneDayBeforeEvaluationStart?.let { windowStart ->
                editor.putString(
                    ONE_DAY_BEFORE_EVALUATION_START,
                    windowStart.toString(),
                )
            } ?: editor.remove(ONE_DAY_BEFORE_EVALUATION_START)
            plan.oneDayBeforeEvaluationReferenceDate?.let { referenceDate ->
                editor.putString(
                    ONE_DAY_BEFORE_EVALUATION_REFERENCE_DATE,
                    referenceDate.toString(),
                )
            } ?: editor.remove(ONE_DAY_BEFORE_EVALUATION_REFERENCE_DATE)
        }
        if (plan.deliverSevenDaysBefore) {
            editor
                .putString(
                    SEVEN_DAYS_BEFORE_DATE,
                    requireNotNull(plan.sevenDaysBeforeEvaluatedThrough).toString(),
                )
                .putString(
                    SEVEN_DAYS_BEFORE_DIGEST,
                    requireNotNull(plan.sevenDaysBeforeDigest),
                )
        }
        if (plan.deliverOneDayBefore) {
            editor
                .putString(
                    ONE_DAY_BEFORE_DATE,
                    requireNotNull(plan.oneDayBeforeEvaluatedThrough).toString(),
                )
                .putString(
                    ONE_DAY_BEFORE_DIGEST,
                    requireNotNull(plan.oneDayBeforeDigest),
                )
        }
        if (plan.deliverDaily) {
            editor
                .putString(DAILY_DATE, date.toString())
                .putString(DAILY_DIGEST, requireNotNull(plan.dailyDigest))
        }
        if (plan.deliverWeekly || plan.reconcileWeeklyState) {
            editor
                .putString(WEEKLY_WEEK_START, weekStart.toString())
                .putString(WEEKLY_REFERENCE_DATE, date.toString())
                .putString(WEEKLY_DIGEST, requireNotNull(plan.weeklyDigest))
                .putString(
                    WEEKLY_VISIBLE_DIGEST,
                    requireNotNull(plan.weeklyVisibleDigest),
                )
                .putInt(WEEKLY_COUNT, plan.weeklyCount)
                .putString(
                    WEEKLY_PROJECTIONS,
                    encodeWeeklyProjections(plan.weeklyProjections),
                )
        }
        if (plan.deliverDaily || plan.deliverWeekly) {
            if (pendingCleanupId == null) {
                editor
                    .putBoolean(
                        LAST_DELIVERY_WAS_COMBINED,
                        plan.deliverDaily && plan.deliverWeekly,
                    )
                    .putInt(
                        NOTIFICATION_REPRESENTATION_VERSION,
                        CURRENT_NOTIFICATION_REPRESENTATION_VERSION,
                    )
                    .remove(STANDALONE_REPLACEMENT_REQUIRED)
                    .remove(PENDING_NOTIFICATION_CLEANUP_ID)
            } else {
                // The replacement is visible and its anchors must suppress a
                // duplicate alert, but retain the old representation marker
                // until the obsolete slot has actually been removed.
                editor.putInt(PENDING_NOTIFICATION_CLEANUP_ID, pendingCleanupId)
            }
        }
        return editor.commit()
    }

    @SuppressLint("ApplySharedPref")
    fun clearVisibleRepresentationState(): Boolean = preferences.edit()
        .removeKeys(REPRESENTATION_STATE_KEYS)
        .remove(PENDING_NOTIFICATION_CLEANUP_ID)
        .commit()

    @SuppressLint("ApplySharedPref")
    fun clearDeliveryState(): Boolean = preferences.edit()
        .removeDeliveryState(includePendingCleanupId = true)
        .commit()

    fun lastReportReminderKey(): String? =
        preferences.safeString(LAST_REPORT_REMINDER_KEY)
            ?.takeIf { REPORT_REMINDER_KEY_PATTERN.matches(it) }

    /**
     * The last reminder day ("2026-04:08", the month it fell in) a check finished: its
     * reminder was shown, or none was owed. Until then the day is tried again (the
     * catch-up). Unlike [lastReportReminderKey] it stays when notifications are turned
     * off and on again in Android, so that never shows a day's reminder a second time.
     */
    fun reportReminderHandledDayKey(): String? =
        preferences.safeString(REPORT_REMINDER_HANDLED_DAY)
            ?.takeIf { REPORT_REMINDER_KEY_PATTERN.matches(it) }

    @SuppressLint("ApplySharedPref")
    fun recordReportReminderHandledDay(dayKey: String): Boolean {
        require(REPORT_REMINDER_KEY_PATTERN.matches(dayKey)) { "Invalid report reminder day" }
        if (reportReminderHandledDayKey() == dayKey) return true
        return preferences.edit()
            .putString(REPORT_REMINDER_HANDLED_DAY, dayKey)
            .commit()
    }

    /** A reminder was shown: its key and its reminder day are stored together. */
    @SuppressLint("ApplySharedPref")
    fun recordReportReminderShown(key: String, dayKey: String): Boolean {
        require(REPORT_REMINDER_KEY_PATTERN.matches(key)) { "Invalid report reminder key" }
        require(REPORT_REMINDER_KEY_PATTERN.matches(dayKey)) { "Invalid report reminder day" }
        return preferences.edit()
            .putString(LAST_REPORT_REMINDER_KEY, key)
            .putString(REPORT_REMINDER_HANDLED_DAY, dayKey)
            .commit()
    }

    /**
     * Whether the monthly report reminder's starting "on" has been dealt with for this
     * connection: it was switched on by itself once, or the person changed the switch.
     */
    fun monthlyReportDefaultDone(): Boolean = preferences.safeBoolean(MONTHLY_REPORT_DEFAULT_DONE)

    /**
     * The monthly report reminder starts on for a phone linked to a person: once per
     * connection, for a new connection and for one made before app 0.75.2 alike. The
     * stored switch alone cannot tell "never chosen" from "switched off", so a marker
     * records that this ran, or that the person changed the switch ([updateSettings]);
     * after that the switch is never touched again. True when it was switched on now.
     *
     * The app's load takes a new generation with it ([moveGeneration]), as any changed
     * setting does, and plans all the work again. The daily assignment check keeps the
     * generation it is running in, so its own chain goes on, and plans only the report
     * reminder: none can be waiting for a switch that was never on.
     */
    @SuppressLint("ApplySharedPref")
    fun applyMonthlyReportDefault(moveGeneration: Boolean = true): Boolean {
        val switchOn = monthlyReportDefaultSwitchesOn(
            defaultDone = monthlyReportDefaultDone(),
            currentlyOn = settings().monthlyReportEnabled,
        )
        if (monthlyReportDefaultDone()) return false
        val editor = preferences.edit().putBoolean(MONTHLY_REPORT_DEFAULT_DONE, true)
        if (switchOn) {
            editor.putBoolean(MONTHLY_REPORT_ENABLED, true)
            if (moveGeneration) {
                // A changed setting takes a new generation, as in [updateSettings].
                val nextGeneration = nextSettingsWorkGeneration(workGeneration()) ?: return false
                editor.putLong(WORK_GENERATION, nextGeneration)
            }
        }
        return editor.commit() && switchOn
    }

    /**
     * Whether the congregation's reminder days and hour were ever read for this
     * connection. Until then [reportReminderConfig] is only the app's own default.
     */
    fun reportReminderScheduleKnown(): Boolean = preferences.contains(REPORT_REMINDER_DAYS)

    fun reportReminderConfig(): MonthlyReportReminderConfig {
        val rawDays = preferences.safeString(REPORT_REMINDER_DAYS)
        val parsedDays = rawDays
            ?.split(',')
            ?.mapNotNull { it.trim().toIntOrNull() }
            ?.filter { it in 1..28 }
            ?.distinct()
            ?.sorted()
            ?.takeIf { it.isNotEmpty() && it.size <= 10 }
            ?: DEFAULT_REPORT_REMINDER_DAYS
        val hour = preferences.safeInt(REPORT_REMINDER_HOUR, DEFAULT_REPORT_REMINDER_HOUR)
            .takeIf { it in MIN_REPORT_REMINDER_HOUR..MAX_REPORT_REMINDER_HOUR }
            ?: DEFAULT_REPORT_REMINDER_HOUR
        return MonthlyReportReminderConfig(
            days = parsedDays,
            hour = hour,
        )
    }

    @SuppressLint("ApplySharedPref")
    fun updateReportReminderConfig(config: MonthlyReportReminderConfig): Boolean =
        preferences.edit()
            .putString(REPORT_REMINDER_DAYS, config.days.joinToString(","))
            .putInt(REPORT_REMINDER_HOUR, config.hour)
            .commit()

    @SuppressLint("ApplySharedPref")
    fun clearAll(): Boolean {
        // Keep the monotonic ownership epoch across disconnect/re-pair so a
        // stale worker from the previous participant can never share a unique
        // work name with the next participant's first activation.
        val generation = workGeneration()
        return preferences.edit()
            .clear()
            .putLong(WORK_GENERATION, generation)
            .commit()
    }

    private fun encodeWeeklyProjections(
        projections: Map<LocalDate, WeeklyReminderProjection>,
    ): String {
        require(projections.size <= MAX_WEEKLY_PROJECTIONS)
        return projections.entries
            .sortedBy { it.key }
            .joinToString(separator = ";") { (date, projection) ->
                require(projection.count >= 0)
                require(SHA_256_PATTERN.matches(projection.digest))
                "$date,${projection.count},${projection.digest}"
            }
    }

    private fun SharedPreferences.safeWeeklyProjections():
        Map<LocalDate, WeeklyReminderProjection>? {
        if (!contains(WEEKLY_PROJECTIONS)) return null
        val encoded = safeString(WEEKLY_PROJECTIONS) ?: return null
        if (encoded.length > MAX_WEEKLY_PROJECTIONS_LENGTH) return null
        if (encoded.isEmpty()) return emptyMap()
        val records = encoded.split(';')
        if (records.size > MAX_WEEKLY_PROJECTIONS) return null
        val projections = linkedMapOf<LocalDate, WeeklyReminderProjection>()
        var previousDate: LocalDate? = null
        records.forEach { record ->
            val fields = record.split(',', limit = 3)
            if (fields.size != 3) return null
            val date = runCatching { LocalDate.parse(fields[0]) }.getOrNull()
                ?: return null
            val count = fields[1].toIntOrNull()?.takeIf { it >= 0 }
                ?: return null
            val digest = fields[2].takeIf(SHA_256_PATTERN::matches)
                ?: return null
            if (previousDate?.let { !date.isAfter(it) } == true) return null
            projections[date] = WeeklyReminderProjection(digest, count)
            previousDate = date
        }
        return projections
    }

    private fun SharedPreferences.safeBoolean(key: String): Boolean =
        try {
            getBoolean(key, false)
        } catch (_: ClassCastException) {
            false
        }

    private fun SharedPreferences.safeNullableBoolean(key: String): Boolean? =
        try {
            if (contains(key)) getBoolean(key, false) else null
        } catch (_: ClassCastException) {
            null
        }

    private fun SharedPreferences.safeInt(key: String, fallback: Int): Int =
        try {
            getInt(key, fallback)
        } catch (_: ClassCastException) {
            fallback
        }

    private fun SharedPreferences.safeLong(key: String, fallback: Long): Long =
        try {
            getLong(key, fallback)
        } catch (_: ClassCastException) {
            fallback
        }

    private fun SharedPreferences.safeNullableLong(key: String): Long? =
        try {
            if (contains(key)) getLong(key, DEFAULT_WORK_GENERATION) else null
        } catch (_: ClassCastException) {
            null
        }

    private fun SharedPreferences.safeNullableInt(key: String): Int? =
        try {
            if (contains(key)) getInt(key, 0) else null
        } catch (_: ClassCastException) {
            null
        }

    private fun SharedPreferences.safeDate(key: String): LocalDate? =
        safeString(key)?.let { runCatching { LocalDate.parse(it) }.getOrNull() }

    private fun SharedPreferences.safeDigest(key: String): String? =
        safeString(key)?.takeIf { SHA_256_PATTERN.matches(it) }

    private fun SharedPreferences.Editor.removeKeys(
        keys: List<String>,
    ): SharedPreferences.Editor {
        for (key in keys) {
            remove(key)
        }
        return this
    }

    private fun SharedPreferences.Editor.removeDeliveryState(
        includePendingCleanupId: Boolean,
    ): SharedPreferences.Editor {
        removeKeys(DELIVERY_STATE_KEYS)
        if (includePendingCleanupId) {
            remove(PENDING_NOTIFICATION_CLEANUP_ID)
        }
        return this
    }

    private fun SharedPreferences.safeString(key: String): String? =
        try {
            getString(key, null)
        } catch (_: ClassCastException) {
            null
        }

    private companion object {
        private const val PREFERENCES_NAME = "participant_notification_preferences_v1"
        private const val SEVEN_DAYS_BEFORE_ENABLED = "seven_days_before_enabled"
        private const val ONE_DAY_BEFORE_ENABLED = "one_day_before_enabled"
        private const val DAILY_ENABLED = "daily_enabled"
        private const val WEEKLY_ENABLED = "weekly_enabled"
        private const val MONTHLY_REPORT_ENABLED = "monthly_report_enabled"
        private const val MONTHLY_REPORT_DEFAULT_DONE = "monthly_report_default_done"
        private const val LAST_REPORT_REMINDER_KEY = "last_report_reminder_key"
        private const val REPORT_REMINDER_HANDLED_DAY = "report_reminder_handled_day"
        private const val REPORT_REMINDER_DAYS = "report_reminder_days"
        private const val REPORT_REMINDER_HOUR = "report_reminder_hour"
        private const val REMINDER_HOUR = "reminder_hour"
        private const val REMINDER_MINUTE = "reminder_minute"
        private const val EXACT_LEAD_TIMES_SUPPORTED = "exact_lead_times_supported"
        private const val REMINDER_DEFAULTS_DUE = "reminder_defaults_due"
        private const val SEVEN_DAYS_BEFORE_DATE = "seven_days_before_delivery_date"
        private const val SEVEN_DAYS_BEFORE_DIGEST = "seven_days_before_delivery_digest"
        private const val SEVEN_DAYS_BEFORE_EVALUATION_START =
            "seven_days_before_evaluation_start"
        private const val SEVEN_DAYS_BEFORE_EVALUATED_THROUGH =
            "seven_days_before_evaluated_through"
        private const val SEVEN_DAYS_BEFORE_EVALUATION_REFERENCE_DATE =
            "seven_days_before_evaluation_reference_date"
        private const val ONE_DAY_BEFORE_DATE = "one_day_before_delivery_date"
        private const val ONE_DAY_BEFORE_DIGEST = "one_day_before_delivery_digest"
        private const val ONE_DAY_BEFORE_EVALUATION_START =
            "one_day_before_evaluation_start"
        private const val ONE_DAY_BEFORE_EVALUATED_THROUGH =
            "one_day_before_evaluated_through"
        private const val ONE_DAY_BEFORE_EVALUATION_REFERENCE_DATE =
            "one_day_before_evaluation_reference_date"
        private const val DAILY_DATE = "daily_delivery_date"
        private const val DAILY_DIGEST = "daily_delivery_digest"
        private const val WEEKLY_WEEK_START = "weekly_delivery_week_start"
        private const val WEEKLY_REFERENCE_DATE = "weekly_delivery_reference_date"
        private const val WEEKLY_DIGEST = "weekly_delivery_digest"
        private const val WEEKLY_VISIBLE_DIGEST = "weekly_visible_delivery_digest"
        private const val WEEKLY_COUNT = "weekly_delivery_count"
        private const val WEEKLY_PROJECTIONS = "weekly_delivery_projections"
        private const val LAST_DELIVERY_WAS_COMBINED = "last_delivery_was_combined"
        private const val STANDALONE_REPLACEMENT_REQUIRED =
            "standalone_replacement_required"
        private const val NOTIFICATION_REPRESENTATION_VERSION =
            "notification_representation_version"
        private const val SESSION_BINDING_DIGEST = "session_binding_digest"
        private const val WORK_GENERATION = "work_generation"
        private const val BLOCKED_WORK_GENERATION = "blocked_work_generation"
        private const val COMPLETED_CLOCK_REBASE_EVENT_ID =
            "completed_clock_rebase_event_id"
        private const val PENDING_NOTIFICATION_CLEANUP_ID =
            "pending_notification_cleanup_id"
        private const val DEFAULT_WORK_GENERATION = 0L
        private const val LEGACY_NOTIFICATION_REPRESENTATION_VERSION = 1
        private const val CURRENT_NOTIFICATION_REPRESENTATION_VERSION = 2
        private const val MAX_WEEKLY_PROJECTIONS = 6
        private const val MAX_WEEKLY_PROJECTIONS_LENGTH = 640
        private val SHA_256_PATTERN = Regex("[0-9a-f]{64}")
        private val REPORT_REMINDER_KEY_PATTERN = Regex("\\d{4}-\\d{2}:\\d{2}")
        private val SEVEN_DAYS_BEFORE_ANCHOR_KEYS = listOf(
            SEVEN_DAYS_BEFORE_DATE,
            SEVEN_DAYS_BEFORE_DIGEST,
        )
        private val SEVEN_DAYS_BEFORE_STATE_KEYS = SEVEN_DAYS_BEFORE_ANCHOR_KEYS + listOf(
            SEVEN_DAYS_BEFORE_EVALUATION_START,
            SEVEN_DAYS_BEFORE_EVALUATED_THROUGH,
            SEVEN_DAYS_BEFORE_EVALUATION_REFERENCE_DATE,
        )
        private val ONE_DAY_BEFORE_ANCHOR_KEYS = listOf(
            ONE_DAY_BEFORE_DATE,
            ONE_DAY_BEFORE_DIGEST,
        )
        private val ONE_DAY_BEFORE_STATE_KEYS = ONE_DAY_BEFORE_ANCHOR_KEYS + listOf(
            ONE_DAY_BEFORE_EVALUATION_START,
            ONE_DAY_BEFORE_EVALUATED_THROUGH,
            ONE_DAY_BEFORE_EVALUATION_REFERENCE_DATE,
        )
        private val DAILY_STATE_KEYS = listOf(
            DAILY_DATE,
            DAILY_DIGEST,
        )
        private val WEEKLY_STATE_KEYS = listOf(
            WEEKLY_WEEK_START,
            WEEKLY_REFERENCE_DATE,
            WEEKLY_DIGEST,
            WEEKLY_VISIBLE_DIGEST,
            WEEKLY_COUNT,
            WEEKLY_PROJECTIONS,
        )
        private val REPRESENTATION_STATE_KEYS = listOf(
            LAST_DELIVERY_WAS_COMBINED,
            STANDALONE_REPLACEMENT_REQUIRED,
            NOTIFICATION_REPRESENTATION_VERSION,
        )
        private val DELIVERY_STATE_KEYS =
            SEVEN_DAYS_BEFORE_STATE_KEYS +
                ONE_DAY_BEFORE_STATE_KEYS +
                DAILY_STATE_KEYS +
                WEEKLY_STATE_KEYS +
                REPRESENTATION_STATE_KEYS +
                LAST_REPORT_REMINDER_KEY
    }
}

/**
 * Foreground settings/permission transitions own even generations; clock
 * rebases own odd generations. A clock receiver can therefore prepare and
 * persist its odd namespace without ever colliding with one or many concurrent
 * foreground writes, which advance only through even namespaces.
 *
 * Exhaustion fails closed instead of wrapping and reusing an ancient unique
 * work name. Reaching either boundary would require billions of writes per
 * second for centuries, but making it explicit keeps ownership unambiguous.
 */
internal fun nextSettingsWorkGeneration(current: Long): Long? =
    nextWorkGenerationWithParity(current, requiredParity = 0L)

internal fun nextClockRebaseWorkGeneration(current: Long): Long? =
    nextWorkGenerationWithParity(current, requiredParity = 1L)

private fun nextWorkGenerationWithParity(
    current: Long,
    requiredParity: Long,
): Long? {
    require(current >= 0L)
    require(requiredParity == 0L || requiredParity == 1L)
    val delta = if (current % 2L == requiredParity) 2L else 1L
    return if (current > Long.MAX_VALUE - delta) null else current + delta
}

/**
 * Whether the monthly report reminder is switched on by itself now: only while its
 * starting "on" has not been dealt with for this connection ([defaultDone]) and it is off.
 */
internal fun monthlyReportDefaultSwitchesOn(
    defaultDone: Boolean,
    currentlyOn: Boolean,
): Boolean = !defaultDone && !currentlyOn

internal enum class SessionBindingResult {
    BOUND,
    MATCHED,
    DIFFERENT_SESSION_CLEARED,
    STORAGE_FAILURE,
}

internal fun sessionDigest(deviceId: String): String {
    val digest = MessageDigest.getInstance("SHA-256")
        .digest(("participant-notifications\u0000" + deviceId).toByteArray(Charsets.UTF_8))
    return digest.joinToString(separator = "") { byte ->
        (byte.toInt() and 0xff).toString(16).padStart(2, '0')
    }
}
