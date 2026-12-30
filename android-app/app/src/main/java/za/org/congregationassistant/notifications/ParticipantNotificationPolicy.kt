package za.org.congregationassistant.notifications

import java.security.MessageDigest
import java.time.DayOfWeek
import java.time.Duration
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.temporal.TemporalAdjusters

internal const val DEFAULT_REMINDER_HOUR = 7
internal const val DEFAULT_REMINDER_MINUTE = 0
internal const val REMINDER_WINDOW_HOURS = 6L
internal const val MIN_NOTIFICATION_TIMEOUT_MILLIS = 1L
internal const val MAX_LEAD_REMINDER_CATCH_UP_DAYS = 7L
internal const val UNLOCK_RETRY_INTERVAL_MINUTES = 15L

/**
 * Serializes the final worker delivery claim with foreground settings changes.
 * All code inside this monitor is synchronous; network requests remain outside.
 */
internal object ParticipantNotificationStateLock {
    val monitor = Any()
}

internal data class ParticipantNotificationSettings(
    val sevenDaysBeforeEnabled: Boolean = false,
    val oneDayBeforeEnabled: Boolean = false,
    val dailyEnabled: Boolean = false,
    val weeklyEnabled: Boolean = false,
    val monthlyReportEnabled: Boolean = false,
    val reminderHour: Int = DEFAULT_REMINDER_HOUR,
    val reminderMinute: Int = DEFAULT_REMINDER_MINUTE,
) {
    init {
        require(reminderHour in 0..23) { "Reminder hour must be between 0 and 23" }
        require(reminderMinute in 0..59) { "Reminder minute must be between 0 and 59" }
    }

    val assignmentRemindersEnabled: Boolean
        get() =
            sevenDaysBeforeEnabled ||
                oneDayBeforeEnabled ||
                dailyEnabled ||
                weeklyEnabled

    val enabled: Boolean
        get() = assignmentRemindersEnabled || monthlyReportEnabled

    val reminderTime: LocalTime
        get() = LocalTime.of(reminderHour, reminderMinute)
}

/**
 * These settings with only the named choices changed: a choice left out (null) keeps
 * what is stored. A change to one switch is built from the stored settings with this,
 * never from a copy read earlier, which a background check may have outdated.
 */
internal fun ParticipantNotificationSettings.withReminderChoices(
    sevenDaysBeforeEnabled: Boolean? = null,
    oneDayBeforeEnabled: Boolean? = null,
    dailyEnabled: Boolean? = null,
    weeklyEnabled: Boolean? = null,
    monthlyReportEnabled: Boolean? = null,
    reminderHour: Int? = null,
    reminderMinute: Int? = null,
): ParticipantNotificationSettings = copy(
    sevenDaysBeforeEnabled = sevenDaysBeforeEnabled ?: this.sevenDaysBeforeEnabled,
    oneDayBeforeEnabled = oneDayBeforeEnabled ?: this.oneDayBeforeEnabled,
    dailyEnabled = dailyEnabled ?: this.dailyEnabled,
    weeklyEnabled = weeklyEnabled ?: this.weeklyEnabled,
    monthlyReportEnabled = monthlyReportEnabled ?: this.monthlyReportEnabled,
    reminderHour = reminderHour ?: this.reminderHour,
    reminderMinute = reminderMinute ?: this.reminderMinute,
)

internal data class ReminderOccurrenceKey(
    val stableId: String,
    val date: LocalDate,
)

internal data class WeeklyReminderProjection(
    val digest: String,
    val count: Int,
)

internal data class ReminderDeliveryAnchors(
    val sevenDaysBeforeDate: LocalDate? = null,
    val sevenDaysBeforeDigest: String? = null,
    val sevenDaysBeforeEvaluationStart: LocalDate? = null,
    val sevenDaysBeforeEvaluatedThrough: LocalDate? = null,
    val sevenDaysBeforeEvaluationReferenceDate: LocalDate? = null,
    val oneDayBeforeDate: LocalDate? = null,
    val oneDayBeforeDigest: String? = null,
    val oneDayBeforeEvaluationStart: LocalDate? = null,
    val oneDayBeforeEvaluatedThrough: LocalDate? = null,
    val oneDayBeforeEvaluationReferenceDate: LocalDate? = null,
    val dailyDate: LocalDate? = null,
    val dailyDigest: String? = null,
    val weeklyWeekStart: LocalDate? = null,
    val weeklyReferenceDate: LocalDate? = null,
    val weeklyDigest: String? = null,
    val weeklyVisibleDigest: String? = null,
    val weeklyCount: Int? = null,
    val weeklyProjections: Map<LocalDate, WeeklyReminderProjection>? = null,
)

internal sealed interface SignedReminderDeliveryPlan {
    data class Current(val plan: ReminderDeliveryPlan) : SignedReminderDeliveryPlan
    data object Stale : SignedReminderDeliveryPlan
}

internal data class ReminderDeliveryPlan(
    val sevenDaysBeforeCount: Int = 0,
    val oneDayBeforeCount: Int = 0,
    val dailyCount: Int = 0,
    val weeklyCount: Int = 0,
    val sevenDaysBeforeDigest: String? = null,
    val oneDayBeforeDigest: String? = null,
    val dailyDigest: String? = null,
    val weeklyDigest: String? = null,
    val weeklyVisibleDigest: String? = null,
    val weeklyProjections: Map<LocalDate, WeeklyReminderProjection> = emptyMap(),
    val sevenDaysBeforeTimeoutMillis: Long = Duration.ofDays(1).toMillis(),
    val oneDayBeforeTimeoutMillis: Long = Duration.ofDays(1).toMillis(),
    val dailyTimeoutMillis: Long = Duration.ofDays(1).toMillis(),
    val weeklyTimeoutMillis: Long = Duration.ofDays(7).toMillis(),
    val deliverSevenDaysBefore: Boolean = false,
    val deliverOneDayBefore: Boolean = false,
    val deliverDaily: Boolean = false,
    val deliverWeekly: Boolean = false,
    val audibleWindowOpen: Boolean = true,
    val exactLeadContentKnown: Boolean = false,
    val reconcileSevenDaysBefore: Boolean = false,
    val reconcileOneDayBefore: Boolean = false,
    val sevenDaysBeforeEvaluationStart: LocalDate? = null,
    val sevenDaysBeforeEvaluatedThrough: LocalDate? = null,
    val sevenDaysBeforeEvaluationReferenceDate: LocalDate? = null,
    val oneDayBeforeEvaluationStart: LocalDate? = null,
    val oneDayBeforeEvaluatedThrough: LocalDate? = null,
    val oneDayBeforeEvaluationReferenceDate: LocalDate? = null,
    val sevenDaysBeforeIsCatchUp: Boolean = false,
    val oneDayBeforeIsCatchUp: Boolean = false,
    val sevenDaysBeforeHasCurrentTrigger: Boolean = false,
    val oneDayBeforeHasCurrentTrigger: Boolean = false,
    val reconcileWeeklyState: Boolean = false,
    val weeklyRepresentationOnlyRefresh: Boolean = false,
) {
    val shouldNotify: Boolean
        get() =
            deliverSevenDaysBefore ||
                deliverOneDayBefore ||
                deliverDaily ||
                deliverWeekly
}

/**
 * Validates that a signed response still belongs to the congregation day
 * before exposing a plan that is allowed to mutate notification state. The
 * exhaustive result forces the Worker to make the stale-response retry an
 * explicit, compile-checked branch.
 */
internal fun buildSignedReminderDeliveryPlan(
    now: ZonedDateTime,
    settings: ParticipantNotificationSettings,
    occurrences: List<ReminderOccurrenceKey>,
    anchors: ReminderDeliveryAnchors,
    exactLeadTimesAvailable: Boolean,
    referenceDate: LocalDate,
    startOfWeek: LocalDate,
    endOfWeek: LocalDate,
    boundaryZone: ZoneId,
): SignedReminderDeliveryPlan =
    if (now.withZoneSameInstant(boundaryZone).toLocalDate() != referenceDate) {
        SignedReminderDeliveryPlan.Stale
    } else {
        SignedReminderDeliveryPlan.Current(
            buildReminderDeliveryPlan(
                now = now,
                settings = settings,
                occurrences = occurrences,
                anchors = anchors,
                exactLeadTimesAvailable = exactLeadTimesAvailable,
                referenceDate = referenceDate,
                startOfWeek = startOfWeek,
                endOfWeek = endOfWeek,
                boundaryZone = boundaryZone,
            ),
        )
    }

internal fun buildReminderDeliveryPlan(
    now: ZonedDateTime,
    settings: ParticipantNotificationSettings,
    occurrences: List<ReminderOccurrenceKey>,
    anchors: ReminderDeliveryAnchors,
    exactLeadTimesAvailable: Boolean,
    referenceDate: LocalDate = now.toLocalDate(),
    startOfWeek: LocalDate = referenceDate.with(
        TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY),
    ),
    endOfWeek: LocalDate = referenceDate.with(
        TemporalAdjusters.nextOrSame(DayOfWeek.SUNDAY),
    ),
    boundaryZone: ZoneId = now.zone,
): ReminderDeliveryPlan {
    if (!settings.assignmentRemindersEnabled) {
        return ReminderDeliveryPlan(
            exactLeadContentKnown = exactLeadTimesAvailable,
        )
    }

    val validOccurrences = occurrences
        .filter { it.stableId.isNotBlank() }
        .distinctBy { it.stableId to it.date }
    // Resolve one stable phone-local target inside the signed congregation day.
    // It never changes at device midnight, so eligibility cannot open, reset,
    // and silently consume the eventual alert while travelling.
    val reminderStart = reminderStartForSignedDate(
        referenceDate = referenceDate,
        reminderTime = settings.reminderTime,
        deviceZone = now.zone,
        boundaryZone = boundaryZone,
    )
    val hasReachedReminderTime = !now.isBefore(reminderStart)
    val sevenDaysBeforeEvaluation = leadReminderEvaluation(
        enabled = settings.sevenDaysBeforeEnabled,
        contentKnown = exactLeadTimesAvailable,
        referenceDate = referenceDate,
        hasReachedReminderTime = hasReachedReminderTime,
        previousWindowStart = anchors.sevenDaysBeforeEvaluationStart,
        previouslyEvaluatedThrough =
            anchors.sevenDaysBeforeEvaluatedThrough ?: anchors.sevenDaysBeforeDate,
        previousEvaluationReferenceDate =
            anchors.sevenDaysBeforeEvaluationReferenceDate,
    )
    val oneDayBeforeEvaluation = leadReminderEvaluation(
        enabled = settings.oneDayBeforeEnabled,
        contentKnown = exactLeadTimesAvailable,
        referenceDate = referenceDate,
        hasReachedReminderTime = hasReachedReminderTime,
        previousWindowStart = anchors.oneDayBeforeEvaluationStart,
        previouslyEvaluatedThrough =
            anchors.oneDayBeforeEvaluatedThrough ?: anchors.oneDayBeforeDate,
        previousEvaluationReferenceDate =
            anchors.oneDayBeforeEvaluationReferenceDate,
    )
    val sevenDaysBefore = leadReminderOccurrences(
        occurrences = validOccurrences,
        evaluation = sevenDaysBeforeEvaluation,
        offsetDays = SEVEN_DAYS_BEFORE_OFFSET,
        referenceDate = referenceDate,
    )
    val oneDayBefore = leadReminderOccurrences(
        occurrences = validOccurrences,
        evaluation = oneDayBeforeEvaluation,
        offsetDays = ONE_DAY_BEFORE_OFFSET,
        referenceDate = referenceDate,
    )
    val daily = validOccurrences.filter { it.date == referenceDate }
    val completeWeek = validOccurrences.filter { it.date in startOfWeek..endOfWeek }
    val remainingWeek = completeWeek.filter { !it.date.isBefore(referenceDate) }
    val sevenDaysBeforeDigest = sevenDaysBefore
        .takeIf { sevenDaysBeforeEvaluation.reconcile }
        ?.let(::occurrenceDigest)
    val oneDayBeforeDigest = oneDayBefore
        .takeIf { oneDayBeforeEvaluation.reconcile }
        ?.let(::occurrenceDigest)
    val dailyDigest = occurrenceDigest(daily)
    val weeklyDigest = occurrenceDigest(completeWeek)
    val weeklyVisibleDigest = occurrenceDigest(remainingWeek)
    val weeklyProjections = weeklyReminderProjections(
        completeWeek = completeWeek,
        referenceDate = referenceDate,
        endOfWeek = endOfWeek,
    )
    val isDueWindow = isWithinReminderWindow(now, reminderStart)

    val dailyBoundaryTimeout = timeoutUntilDateBoundaryMillis(
        now = now,
        boundaryDate = referenceDate.plusDays(1),
        boundaryZone = boundaryZone,
    )
    val weeklySourceContentChanged =
        anchors.weeklyWeekStart != startOfWeek || anchors.weeklyDigest != weeklyDigest
    val weeklyPreviouslyVisible =
        anchors.weeklyWeekStart == startOfWeek && anchors.weeklyDigest != null
    val weeklyReferenceDateNeedsSeed =
        weeklyPreviouslyVisible && anchors.weeklyReferenceDate == null
    val weeklyReferenceDateChanged =
        weeklyPreviouslyVisible &&
            anchors.weeklyReferenceDate != null &&
            anchors.weeklyReferenceDate != referenceDate
    val weeklyProjectionsNeedSeed =
        weeklyPreviouslyVisible && anchors.weeklyProjections == null
    val expectedVisibleProjection = anchors.weeklyProjections?.get(referenceDate)
    val weeklyMatchesExpectedProjection =
        expectedVisibleProjection?.digest == weeklyVisibleDigest &&
            expectedVisibleProjection.count == remainingWeek.size
    val weeklyVisibleDigestNeedsSeed =
        anchors.weeklyWeekStart == startOfWeek &&
            anchors.weeklyDigest != null &&
            anchors.weeklyVisibleDigest == null
    val weeklyVisibleContentChanged =
        anchors.weeklyWeekStart != startOfWeek ||
            anchors.weeklyVisibleDigest != weeklyVisibleDigest
    val weeklyCountChanged =
        anchors.weeklyWeekStart == startOfWeek &&
            anchors.weeklyCount != remainingWeek.size
    val deliverWeekly = settings.weeklyEnabled &&
        remainingWeek.isNotEmpty() &&
        (
            weeklyCountChanged ||
                weeklyVisibleContentChanged && (isDueWindow || weeklyPreviouslyVisible)
        )

    return ReminderDeliveryPlan(
        sevenDaysBeforeCount = sevenDaysBefore.size,
        oneDayBeforeCount = oneDayBefore.size,
        dailyCount = daily.size,
        weeklyCount = remainingWeek.size,
        sevenDaysBeforeDigest = sevenDaysBeforeDigest,
        oneDayBeforeDigest = oneDayBeforeDigest,
        dailyDigest = dailyDigest,
        weeklyDigest = weeklyDigest,
        weeklyVisibleDigest = weeklyVisibleDigest,
        weeklyProjections = weeklyProjections,
        sevenDaysBeforeTimeoutMillis = dailyBoundaryTimeout,
        oneDayBeforeTimeoutMillis = dailyBoundaryTimeout,
        dailyTimeoutMillis = dailyBoundaryTimeout,
        weeklyTimeoutMillis = timeoutUntilDateBoundaryMillis(
            now = now,
            boundaryDate = endOfWeek.plusDays(1),
            boundaryZone = boundaryZone,
        ),
        // Exact lead reminders remain useful for the rest of their signed
        // congregation-calendar day if Android or the network delayed the
        // morning check. reminderAudibleKind() keeps a late delivery silent.
        deliverSevenDaysBefore = sevenDaysBeforeEvaluation.reconcile &&
            sevenDaysBefore.isNotEmpty() &&
            anchors.sevenDaysBeforeDigest != sevenDaysBeforeDigest,
        deliverOneDayBefore = oneDayBeforeEvaluation.reconcile &&
            oneDayBefore.isNotEmpty() &&
            anchors.oneDayBeforeDigest != oneDayBeforeDigest,
        deliverDaily = settings.dailyEnabled &&
            daily.isNotEmpty() &&
            (anchors.dailyDate != referenceDate || anchors.dailyDigest != dailyDigest) &&
            (
                isDueWindow ||
                    anchors.dailyDate == referenceDate && anchors.dailyDigest != null
            ),
        // Keep the digest over the complete signed site week so it stays stable
        // as days pass. Count only referenceDate onward so notification copy
        // matches the Overview screen, which deliberately hides past items.
        // The digest still changes after assignment movement, cancellation, or
        // a newly added/removed assignment.
        deliverWeekly = deliverWeekly,
        audibleWindowOpen = isDueWindow,
        exactLeadContentKnown = exactLeadTimesAvailable,
        reconcileSevenDaysBefore = sevenDaysBeforeEvaluation.reconcile,
        reconcileOneDayBefore = oneDayBeforeEvaluation.reconcile,
        sevenDaysBeforeEvaluationStart = sevenDaysBeforeEvaluation.windowStart,
        sevenDaysBeforeEvaluatedThrough = sevenDaysBeforeEvaluation.evaluatedThrough,
        sevenDaysBeforeEvaluationReferenceDate =
            sevenDaysBeforeEvaluation.referenceDate,
        oneDayBeforeEvaluationStart = oneDayBeforeEvaluation.windowStart,
        oneDayBeforeEvaluatedThrough = oneDayBeforeEvaluation.evaluatedThrough,
        oneDayBeforeEvaluationReferenceDate = oneDayBeforeEvaluation.referenceDate,
        sevenDaysBeforeIsCatchUp = containsMissedLeadTrigger(
            occurrences = sevenDaysBefore,
            offsetDays = SEVEN_DAYS_BEFORE_OFFSET,
            referenceDate = referenceDate,
        ),
        oneDayBeforeIsCatchUp = containsMissedLeadTrigger(
            occurrences = oneDayBefore,
            offsetDays = ONE_DAY_BEFORE_OFFSET,
            referenceDate = referenceDate,
        ),
        sevenDaysBeforeHasCurrentTrigger = containsCurrentLeadTrigger(
            occurrences = sevenDaysBefore,
            offsetDays = SEVEN_DAYS_BEFORE_OFFSET,
            referenceDate = referenceDate,
        ),
        oneDayBeforeHasCurrentTrigger = containsCurrentLeadTrigger(
            occurrences = oneDayBefore,
            offsetDays = ONE_DAY_BEFORE_OFFSET,
            referenceDate = referenceDate,
        ),
        reconcileWeeklyState = settings.weeklyEnabled &&
            remainingWeek.isNotEmpty() &&
            weeklyPreviouslyVisible &&
            !deliverWeekly &&
            (
                weeklySourceContentChanged ||
                    weeklyReferenceDateNeedsSeed ||
                    weeklyReferenceDateChanged ||
                    weeklyProjectionsNeedSeed
            ),
        weeklyRepresentationOnlyRefresh =
            deliverWeekly &&
                (
                        weeklyVisibleDigestNeedsSeed ||
                        weeklyReferenceDateNeedsSeed ||
                        weeklyProjectionsNeedSeed ||
                        weeklyMatchesExpectedProjection ||
                        !weeklySourceContentChanged &&
                        (weeklyCountChanged || weeklyVisibleContentChanged)
                ),
    )
}

private data class LeadReminderEvaluation(
    val referenceDate: LocalDate? = null,
    val windowStart: LocalDate? = null,
    val evaluatedThrough: LocalDate? = null,
    val reconcile: Boolean = false,
)

private fun leadReminderEvaluation(
    enabled: Boolean,
    contentKnown: Boolean,
    referenceDate: LocalDate,
    hasReachedReminderTime: Boolean,
    previousWindowStart: LocalDate?,
    previouslyEvaluatedThrough: LocalDate?,
    previousEvaluationReferenceDate: LocalDate?,
): LeadReminderEvaluation {
    if (!enabled || !contentKnown) return LeadReminderEvaluation()
    val dueThrough = if (hasReachedReminderTime) {
        referenceDate
    } else {
        referenceDate.minusDays(1)
    }
    if (previouslyEvaluatedThrough == null) {
        // A new opt-in starts with today's useful reminder, never a historical
        // flood. Before the chosen time, remember yesterday as the baseline so
        // the same day's later check evaluates exactly once.
        return if (hasReachedReminderTime) {
            LeadReminderEvaluation(
                referenceDate = referenceDate,
                windowStart = referenceDate,
                evaluatedThrough = referenceDate,
                reconcile = true,
            )
        } else {
            LeadReminderEvaluation(evaluatedThrough = dueThrough)
        }
    }
    if (previouslyEvaluatedThrough.isAfter(dueThrough)) {
        // A manual clock/zone rollback must not replay a future site date.
        return LeadReminderEvaluation()
    }
    if (previouslyEvaluatedThrough == dueThrough) {
        // Re-evaluate the current signed date so same-day swaps can update or
        // clear a visible reminder. Do not resurrect yesterday's window during
        // the next signed day before this phone reaches its chosen time.
        val reusingCurrentWindow = previousEvaluationReferenceDate == referenceDate
        if (!reusingCurrentWindow && referenceDate != dueThrough) {
            return LeadReminderEvaluation()
        }
        val start = when {
            reusingCurrentWindow && previousWindowStart != null ->
                previousWindowStart.takeUnless { it.isAfter(dueThrough) }
                    ?: return LeadReminderEvaluation()
            referenceDate == dueThrough -> dueThrough
            else -> return LeadReminderEvaluation()
        }
        return LeadReminderEvaluation(
            referenceDate = referenceDate,
            windowStart = start,
            evaluatedThrough = dueThrough,
            reconcile = true,
        )
    }
    val earliestUsefulTrigger = dueThrough.minusDays(MAX_LEAD_REMINDER_CATCH_UP_DAYS)
    val continuingSameSignedDay = previousEvaluationReferenceDate == referenceDate
    val unboundedStart = if (continuingSameSignedDay) {
        previousWindowStart
            ?.takeUnless { it.isAfter(previouslyEvaluatedThrough) }
            ?: return LeadReminderEvaluation()
    } else {
        previouslyEvaluatedThrough.plusDays(1)
    }
    val start = unboundedStart.coerceAtLeast(earliestUsefulTrigger)
    return LeadReminderEvaluation(
        referenceDate = referenceDate,
        windowStart = start,
        evaluatedThrough = dueThrough,
        reconcile = true,
    )
}

private fun containsMissedLeadTrigger(
    occurrences: List<ReminderOccurrenceKey>,
    offsetDays: Long,
    referenceDate: LocalDate,
): Boolean = occurrences.any { occurrence ->
    occurrence.date.minusDays(offsetDays).isBefore(referenceDate)
}

private fun containsCurrentLeadTrigger(
    occurrences: List<ReminderOccurrenceKey>,
    offsetDays: Long,
    referenceDate: LocalDate,
): Boolean = occurrences.any { occurrence ->
    occurrence.date.minusDays(offsetDays) == referenceDate
}

private fun leadReminderOccurrences(
    occurrences: List<ReminderOccurrenceKey>,
    evaluation: LeadReminderEvaluation,
    offsetDays: Long,
    referenceDate: LocalDate,
): List<ReminderOccurrenceKey> {
    val start = evaluation.windowStart ?: return emptyList()
    val end = evaluation.evaluatedThrough ?: return emptyList()
    if (!evaluation.reconcile) return emptyList()
    return occurrences.filter { occurrence ->
        val triggerDate = occurrence.date.minusDays(offsetDays)
        triggerDate in start..end && !occurrence.date.isBefore(referenceDate)
    }
}

/**
 * Resolves the phone-local reminder time for a server-signed congregation day.
 *
 * A signed site day can begin on the phone's previous or following local date.
 * Using the phone's current date would reopen the gate at device midnight, so
 * enumerate every fixed phone date intersecting the signed day. Ambiguous
 * fall-back times are checked under both offsets and nonexistent spring-forward
 * times retain java.time's forward adjustment. If no selected local time exists
 * in the half-open site day, site midnight is the deterministic safe fallback.
 */
internal fun reminderStartForSignedDate(
    referenceDate: LocalDate,
    reminderTime: LocalTime,
    deviceZone: ZoneId,
    boundaryZone: ZoneId,
): ZonedDateTime {
    val siteStart = referenceDate.atStartOfDay(boundaryZone)
        .withZoneSameInstant(deviceZone)
    val siteEnd = referenceDate.plusDays(1).atStartOfDay(boundaryZone)
        .withZoneSameInstant(deviceZone)
    val candidates = buildList {
        var deviceDate = siteStart.toLocalDate()
        val lastDeviceDate = siteEnd.toLocalDate()
        while (!deviceDate.isAfter(lastDeviceDate)) {
            addAll(
                deviceReminderCandidates(
                    date = deviceDate,
                    reminderTime = reminderTime,
                    deviceZone = deviceZone,
                ),
            )
            deviceDate = deviceDate.plusDays(1)
        }
    }
    return candidates.sorted().firstOrNull { candidate ->
        !candidate.isBefore(siteStart) && candidate.isBefore(siteEnd)
    } ?: siteStart
}

private fun deviceReminderCandidates(
    date: LocalDate,
    reminderTime: LocalTime,
    deviceZone: ZoneId,
): List<ZonedDateTime> {
    val localDateTime = date.atTime(reminderTime)
    val offsets = deviceZone.rules.getValidOffsets(localDateTime)
    return if (offsets.isEmpty()) {
        listOf(localDateTime.atZone(deviceZone))
    } else {
        offsets.map { offset ->
            ZonedDateTime.ofStrict(localDateTime, offset, deviceZone)
        }
    }
}

internal fun notificationBoundaryZone(
    signedOverviewTimezone: String?,
    fallback: ZoneId,
): ZoneId =
    signedOverviewTimezone
        ?.let { runCatching { ZoneId.of(it) }.getOrNull() }
        ?: fallback

internal fun timeoutUntilDateBoundaryMillis(
    now: ZonedDateTime,
    boundaryDate: LocalDate,
    boundaryZone: ZoneId,
): Long {
    val boundary = boundaryDate.atStartOfDay(boundaryZone)
    val nowAtBoundaryZone = now.withZoneSameInstant(boundaryZone)
    if (!boundary.isAfter(nowAtBoundaryZone)) {
        return MIN_NOTIFICATION_TIMEOUT_MILLIS
    }
    return try {
        Duration.between(nowAtBoundaryZone, boundary)
            .toMillis()
            .coerceAtLeast(MIN_NOTIFICATION_TIMEOUT_MILLIS)
    } catch (_: ArithmeticException) {
        Long.MAX_VALUE
    }
}

internal fun isWithinReminderWindow(
    now: ZonedDateTime,
    reminderStart: ZonedDateTime,
): Boolean {
    val end = reminderStart.plusHours(REMINDER_WINDOW_HOURS)
    return !now.isBefore(reminderStart) && now.isBefore(end)
}

internal fun delayUntilNextReminder(
    now: ZonedDateTime,
    reminderTime: LocalTime,
): Duration {
    var next = now.toLocalDate().atTime(reminderTime).atZone(now.zone)
    if (!next.isAfter(now)) {
        next = now.toLocalDate().plusDays(1).atTime(reminderTime).atZone(now.zone)
    }
    return Duration.between(now, next).coerceAtLeast(Duration.ZERO)
}

/**
 * An administrator phone cannot authenticate while Android is locked. Retry a
 * locked check while the phone-local alert window is still open, so the
 * reminder appears soon after the next unlock. Outside that window the next
 * scheduled check (or opening the app) catches up, so no retry is needed.
 */
internal fun delayUntilUnlockRetry(
    now: ZonedDateTime,
    reminderTime: LocalTime,
): Duration? {
    val retryAt = now.plusMinutes(UNLOCK_RETRY_INTERVAL_MINUTES)
    val sameDayStart = retryAt.toLocalDate().atTime(reminderTime).atZone(retryAt.zone)
    val windowStart = if (sameDayStart.isAfter(retryAt)) {
        sameDayStart.minusDays(1)
    } else {
        sameDayStart
    }
    return if (isWithinReminderWindow(retryAt, windowStart)) {
        Duration.between(now, retryAt)
    } else {
        null
    }
}

internal fun delayUntilVerifiedSiteBoundary(
    now: ZonedDateTime,
    nextSiteBoundary: ZonedDateTime,
): Duration = Duration.between(
    now,
    nextSiteBoundary.plusMinutes(
        ParticipantNotificationWorkScheduler.SITE_BOUNDARY_GRACE_MINUTES,
    ),
).coerceAtLeast(Duration.ZERO)

/**
 * A combined delivery contains both reminder types in independent timeout
 * slots. When only one digest changes, republish the complete current
 * representation so the unchanged half is not accidentally removed from the
 * notification shade.
 */
internal fun completeCombinedReplacement(
    plan: ReminderDeliveryPlan,
    settings: ParticipantNotificationSettings,
    previousDeliveryWasCombined: Boolean,
): ReminderDeliveryPlan {
    val contentReplacementRequired = combinedContentReplacementRequired(
        plan = plan,
        settings = settings,
        previousDeliveryWasCombined = previousDeliveryWasCombined,
    )
    if (
        !previousDeliveryWasCombined ||
        (
            !plan.deliverDaily &&
                !plan.deliverWeekly &&
                !contentReplacementRequired
        ) ||
        !settings.dailyEnabled ||
        !settings.weeklyEnabled
    ) {
        return plan
    }
    return plan.copy(
        deliverDaily = plan.dailyCount > 0,
        deliverWeekly = plan.weeklyCount > 0,
    )
}

/**
 * A combined delivery becomes factually stale when one of its two content
 * halves disappears after a swap or cancellation. Rebuild the surviving half
 * even outside the normal alert window; the worker publishes that
 * representation-only update silently and only then removes the obsolete slot.
 */
internal fun combinedContentReplacementRequired(
    plan: ReminderDeliveryPlan,
    settings: ParticipantNotificationSettings,
    previousDeliveryWasCombined: Boolean,
): Boolean =
    previousDeliveryWasCombined &&
        settings.dailyEnabled &&
        settings.weeklyEnabled &&
        (plan.dailyCount > 0) != (plan.weeklyCount > 0)

/**
 * When one half of a visible combined delivery is disabled, the remaining
 * reminder must be rebuilt even outside the normal alert window. The publisher
 * performs this representation-only update silently.
 */
internal fun forceStandaloneReplacement(
    plan: ReminderDeliveryPlan,
    settings: ParticipantNotificationSettings,
    replacementRequired: Boolean,
): ReminderDeliveryPlan {
    if (
        !replacementRequired ||
        settings.dailyEnabled == settings.weeklyEnabled
    ) {
        return plan
    }
    return when {
        settings.dailyEnabled && plan.dailyCount > 0 -> plan.copy(
            deliverDaily = true,
            deliverWeekly = false,
        )
        settings.weeklyEnabled && plan.weeklyCount > 0 -> plan.copy(
            deliverDaily = false,
            deliverWeekly = true,
        )
        else -> plan.copy(
            deliverDaily = false,
            deliverWeekly = false,
        )
    }
}

/**
 * Earlier 0.3.0 builds represented a combined reminder in the daily
 * notification slot. Rebuild every still-enabled half once so an updated
 * 0.3.0 build cannot inherit that slot's 18-hour timeout for weekly content.
 */
internal fun forceLegacyCombinedRepresentationMigration(
    plan: ReminderDeliveryPlan,
    settings: ParticipantNotificationSettings,
    migrationRequired: Boolean,
): ReminderDeliveryPlan {
    if (!migrationRequired) return plan
    return plan.copy(
        deliverDaily = settings.dailyEnabled && plan.dailyCount > 0,
        deliverWeekly = settings.weeklyEnabled && plan.weeklyCount > 0,
    )
}

internal fun reminderAudibleKind(
    basePlan: ReminderDeliveryPlan,
    suppressAlert: Boolean,
    suppressLegacyPairAlert: Boolean,
): ParticipantReminderKind? = when {
    suppressAlert || !basePlan.audibleWindowOpen -> null
    basePlan.deliverDaily && !suppressLegacyPairAlert -> ParticipantReminderKind.ON_DAY
    basePlan.deliverOneDayBefore && basePlan.oneDayBeforeHasCurrentTrigger ->
        ParticipantReminderKind.ONE_DAY_BEFORE
    basePlan.deliverSevenDaysBefore && basePlan.sevenDaysBeforeHasCurrentTrigger ->
        ParticipantReminderKind.SEVEN_DAYS_BEFORE
    basePlan.deliverWeekly &&
        !basePlan.weeklyRepresentationOnlyRefresh &&
        !suppressLegacyPairAlert ->
        ParticipantReminderKind.WEEKLY_OVERVIEW
    else -> null
}

/**
 * The persisted combined-representation flags belong only to the historical
 * on-day/weekly pair. Independent lead-time content must never keep that
 * migration state alive after both legacy slots become empty.
 */
internal fun hasEnabledLegacyPairContent(
    plan: ReminderDeliveryPlan,
    settings: ParticipantNotificationSettings,
): Boolean =
    settings.dailyEnabled && plan.dailyCount > 0 ||
        settings.weeklyEnabled && plan.weeklyCount > 0

private fun weeklyReminderProjections(
    completeWeek: List<ReminderOccurrenceKey>,
    referenceDate: LocalDate,
    endOfWeek: LocalDate,
): Map<LocalDate, WeeklyReminderProjection> = buildMap {
    var projectedDate = referenceDate.plusDays(1)
    while (!projectedDate.isAfter(endOfWeek)) {
        val projectedVisible = completeWeek.filter {
            !it.date.isBefore(projectedDate)
        }
        put(
            projectedDate,
            WeeklyReminderProjection(
                digest = occurrenceDigest(projectedVisible),
                count = projectedVisible.size,
            ),
        )
        projectedDate = projectedDate.plusDays(1)
    }
}

internal fun occurrenceDigest(occurrences: List<ReminderOccurrenceKey>): String {
    val digest = MessageDigest.getInstance("SHA-256")
    occurrences
        .distinctBy { it.stableId to it.date }
        .sortedWith(compareBy(ReminderOccurrenceKey::date, ReminderOccurrenceKey::stableId))
        .forEach { occurrence ->
            digest.update(occurrence.date.toString().toByteArray(Charsets.UTF_8))
            digest.update(0)
            digest.update(occurrence.stableId.toByteArray(Charsets.UTF_8))
            digest.update(0)
        }
    return digest.digest().joinToString(separator = "") { byte ->
        (byte.toInt() and 0xff).toString(16).padStart(2, '0')
    }
}

private const val SEVEN_DAYS_BEFORE_OFFSET = 7L
private const val ONE_DAY_BEFORE_OFFSET = 1L
