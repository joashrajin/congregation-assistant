package za.org.congregationassistant.notifications

import android.content.Context
import androidx.work.CoroutineWorker
import androidx.work.WorkerParameters
import androidx.work.await
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.AssignmentStatus
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.HallDuty
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.toOverview
import za.org.congregationassistant.ui.isMissingRoute
import java.io.IOException
import java.time.LocalDate
import java.time.ZonedDateTime

internal const val PARTICIPANT_REMINDER_FETCH_GUARD_DAYS = 10L

internal fun participantReminderFetchRange(deviceToday: LocalDate): Pair<String, String> =
    deviceToday.minusDays(PARTICIPANT_REMINDER_FETCH_GUARD_DAYS).toString() to
        deviceToday.plusDays(PARTICIPANT_REMINDER_FETCH_GUARD_DAYS).toString()

internal fun exactLeadTimesAvailable(assignments: OwnAssignments): Boolean =
    assignments.overview != null

internal fun hallDutyReminderOccurrences(plan: HallDutyPlan?): List<ReminderOccurrenceKey> {
    val ownGroupId = plan?.ownGroupId?.takeIf { it > 0 } ?: return emptyList()
    return buildList {
        for (week in plan.weeks) {
            val weekStartDate = runCatching { LocalDate.parse(week.weekStart) }.getOrNull()
                ?: continue
            for (duty in HallDuty.entries) {
                val assignee = week.assignee(duty) ?: continue
                if (!assignee.shared && assignee.groupId == ownGroupId) {
                    add(
                        ReminderOccurrenceKey(
                            stableId = "hall_duty:${week.weekStart}:${duty.wire}",
                            date = weekStartDate,
                        ),
                    )
                }
            }
        }
    }
}

/** This publisher's own public witnessing shifts, which WordPress sends beside the Overview's items. */
internal fun witnessingReminderOccurrences(assignments: OwnAssignments): List<ReminderOccurrenceKey> =
    assignments.witnessingShifts.map { shift ->
        ReminderOccurrenceKey(
            stableId = "public_witnessing:${shift.shiftId}:${shift.date}",
            date = LocalDate.parse(shift.date),
        )
    }

/** What a reminder check does when it could not load the hall duties. */
internal enum class HallDutyFailureStep {
    /** Do as when the assignments could not be loaded. */
    LIKE_ASSIGNMENTS,

    /** Change nothing that is shown, and run this check again soon. */
    TRY_AGAIN,

    /** Go on with the assignments alone. */
    WITHOUT_HALL_DUTIES,
}

/**
 * A failure is not an answer: read as "no hall duties", it would remove a correct reminder and
 * alert the person again later. Only an older plugin, or the plugin's own refusal, says that
 * there are none for this phone. Any other lasting problem with the hall duties alone (an error
 * in that part of the plugin too) must not end the assignment reminders, so once the check can't
 * run again ([canTryAgain] is false) it goes on without them.
 */
internal fun hallDutyFailureStep(error: Exception, canTryAgain: Boolean): HallDutyFailureStep = when {
    error.isMissingRoute() -> HallDutyFailureStep.WITHOUT_HALL_DUTIES
    // The plugin's codes start with clm_; a firewall's 403 has none.
    error is ApiException && error.status == 403 && error.code.startsWith("clm_") ->
        HallDutyFailureStep.WITHOUT_HALL_DUTIES
    error is CredentialDeviceLockedException || concernsConnection(error) ||
        (isRetryable(error) && !isPluginError(error)) -> HallDutyFailureStep.LIKE_ASSIGNMENTS
    canTryAgain -> HallDutyFailureStep.TRY_AGAIN
    else -> HallDutyFailureStep.WITHOUT_HALL_DUTIES
}

/** WordPress ended this phone's login, or the app found it missing, changed or interrupted. */
private fun concernsConnection(error: Exception): Boolean =
    error is ApiException && (error.code == "clm_mobile_auth_failed" || error.code.startsWith("local_"))

/** WordPress ran and failed: the assignments, loaded just before, show that the site itself works. */
private fun isPluginError(error: Exception): Boolean = error is ApiException && error.status == 500

private fun isRetryable(error: Exception): Boolean =
    error is IOException ||
        (error is ApiException && (error.status == 429 || error.status >= 500))

/**
 * Coordinates pre-fetch checks and post-fetch commits across the independent
 * phone-time, immediate, and site-boundary WorkManager names without holding
 * [mutex] across network I/O. Each fetch claims a monotonic sequence before
 * releasing [mutex]; if a newer fetch commits first, the older response skips
 * publication instead of overwriting newer notification state.
 */
internal object ParticipantNotificationWorkerLock {
    val mutex = Mutex()

    private var nextSequence = 0L
    private var lastCommittedSequence = 0L

    @Synchronized
    fun claimFetchSequence(): Long = ++nextSequence

    @Synchronized
    fun isStale(sequence: Long): Boolean = sequence <= lastCommittedSequence

    @Synchronized
    fun markCommitted(sequence: Long) {
        if (sequence > lastCommittedSequence) {
            lastCommittedSequence = sequence
        }
    }

    @Synchronized
    fun resetForTest() {
        nextSequence = 0L
        lastCommittedSequence = 0L
    }
}

internal sealed interface ReminderFetchOutcome<out T> {
    data class Success<T>(val value: T) : ReminderFetchOutcome<T>
    data class Failure(val error: Exception) : ReminderFetchOutcome<Nothing>
}

internal data class ReminderFetchPayload(
    val assignments: ReminderFetchOutcome<OwnAssignments>,
    val hallDuties: ReminderFetchOutcome<HallDutyPlan>,
)

/**
 * Fetches assignments (when not handed off from a foreground load) and hall duties
 * in parallel. Non-cancellation failures are captured per branch so a hall-duty
 * failure never cancels the in-flight assignments request.
 */
internal suspend fun fetchReminderDataInParallel(
    handedOffAssignments: OwnAssignments?,
    fetchAssignments: suspend () -> OwnAssignments,
    fetchHallDuties: suspend () -> HallDutyPlan,
): ReminderFetchPayload = coroutineScope {
    val assignmentsDeferred = if (handedOffAssignments != null) {
        null
    } else {
        async {
            try {
                ReminderFetchOutcome.Success(fetchAssignments())
            } catch (error: CancellationException) {
                throw error
            } catch (error: Exception) {
                ReminderFetchOutcome.Failure(error)
            }
        }
    }
    val hallDutiesDeferred = async {
        try {
            ReminderFetchOutcome.Success(fetchHallDuties())
        } catch (error: CancellationException) {
            throw error
        } catch (error: Exception) {
            ReminderFetchOutcome.Failure(error)
        }
    }
    ReminderFetchPayload(
        assignments = if (handedOffAssignments != null) {
            ReminderFetchOutcome.Success(handedOffAssignments)
        } else {
            requireNotNull(assignmentsDeferred).await()
        },
        hallDuties = hallDutiesDeferred.await(),
    )
}

internal class ParticipantAssignmentNotificationWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : CoroutineWorker(applicationContext, parameters) {
    private sealed interface PreparedFetch {
        data class Complete(val result: Result) : PreparedFetch

        data class Ready(
            val api: MobileApiClient,
            val session: MobileSession,
            val fetchFrom: String,
            val fetchTo: String,
            val handedOffAssignments: OwnAssignments?,
            val fetchSequence: Long,
        ) : PreparedFetch
    }

    private data class PermissionGate(
        val canContinue: Boolean,
        val probeSettings: ParticipantNotificationSettings? = null,
        val probeGeneration: Long? = null,
        /** The generation moved, or Android allows notifications again: plan the report reminder. */
        val replanReportReminder: Boolean = false,
    )

    private data class Successor(
        val settings: ParticipantNotificationSettings,
        val origin: ParticipantNotificationWorkOrigin,
        val generation: Long,
        val nextSiteBoundary: ZonedDateTime?,
    )

    private val preferences = ParticipantNotificationPreferences(applicationContext)
    private val publisher = ParticipantNotificationPublisher(applicationContext)
    private val scheduler = ParticipantNotificationWorkScheduler(applicationContext)
    private val workOrigin = ParticipantNotificationWorkOrigin.fromStoredValue(
        inputData.getString(ParticipantNotificationWorkScheduler.WORK_ORIGIN_KEY),
    )
    private val workGeneration = inputData.getLong(
        ParticipantNotificationWorkScheduler.WORK_GENERATION_KEY,
        LEGACY_WORK_GENERATION,
    )

    override suspend fun doWork(): Result {
        val prepared = ParticipantNotificationWorkerLock.mutex.withLock {
            prepareFetch()
        }
        val fetchState = when (prepared) {
            is PreparedFetch.Complete -> return prepared.result
            is PreparedFetch.Ready -> prepared
        }

        // Network I/O runs outside ParticipantNotificationWorkerLock.mutex so
        // overlapping reminder triggers do not block on in-flight requests.
        val fetchPayload = fetchReminderDataInParallel(
            handedOffAssignments = fetchState.handedOffAssignments,
            fetchAssignments = {
                fetchState.api.ownAssignments(
                    from = fetchState.fetchFrom,
                    to = fetchState.fetchTo,
                )
            },
            // Never part of what a foreground load hands over, so always asked for here.
            fetchHallDuties = {
                fetchState.api.hallDuties()
            },
        )

        return ParticipantNotificationWorkerLock.mutex.withLock {
            commitFetchedData(fetchState, fetchPayload)
        }
    }

    private suspend fun prepareFetch(): PreparedFetch {
        publisher.reconcilePendingCleanup()
        val settings = preferences.settings()
        if (!ownsCurrentGeneration(settings)) return PreparedFetch.Complete(Result.success())
        val api = MobileApiProvider.get(applicationContext)
        // An administrator's credentials are deliberately unreadable while
        // Android is locked, so the session may load as null here. That is a
        // temporary state, not a disconnect or repair signal: wait for an
        // unlock instead of clearing the reminder choices.
        api.currentSession()
        if (api.isCredentialDeviceLocked()) return PreparedFetch.Complete(deferUntilUnlocked(settings))
        if (
            api.backgroundCredentialAccessState() !=
            BackgroundCredentialAccessState.COMPATIBLE
        ) {
            // Never try to decrypt or sign with a legacy Android 15+ alias
            // while the screen may be locked. Preserve the pairing for an
            // explicit foreground disconnect/re-pair repair.
            clearModuleStateIfOwned()
            return PreparedFetch.Complete(Result.success())
        }
        val permissionGate = synchronized(ParticipantNotificationStateLock.monitor) {
            if (!ownsCurrentGeneration(preferences.settings())) {
                PermissionGate(canContinue = false)
            } else if (publisher.canPost()) {
                val allowedAgain = preferences.deliveryBlocked()
                if (preferences.markDeliveryAvailable()) {
                    PermissionGate(canContinue = true, replanReportReminder = allowedAgain)
                } else {
                    publisher.cancelAll()
                    PermissionGate(
                        canContinue = false,
                        probeSettings = preferences.settings(),
                        probeGeneration = preferences.workGeneration(),
                    )
                }
            } else {
                // The permission observation and generation invalidation must be
                // one atomic transition with foreground reconciliation. A stale
                // pre-lock observation could otherwise invalidate work that was
                // just restored after the user granted permission.
                val generationMoved = blockDeliveryMovingGeneration(preferences, workGeneration)
                publisher.cancelAll()
                PermissionGate(
                    canContinue = false,
                    probeSettings = preferences.settings(),
                    probeGeneration = preferences.workGeneration(),
                    replanReportReminder = generationMoved,
                )
            }
        }
        if (permissionGate.replanReportReminder) {
            // Turning notifications off moved the generation, which ends the report reminder's
            // planned check: plan it again, so it goes on by itself once Android allows
            // notifications. Found allowed again: a reminder day that is owed is checked now.
            MonthlyReportReminderWorkScheduler.rescheduleIfEnabled(applicationContext)
        }
        if (!permissionGate.canContinue) {
            if (
                permissionGate.probeSettings != null &&
                permissionGate.probeGeneration != null
            ) {
                if (!scheduleSuccessor(
                    settings = permissionGate.probeSettings,
                    origin = ParticipantNotificationWorkOrigin.CHAIN,
                    generation = permissionGate.probeGeneration,
                    nextSiteBoundary = null,
                )) {
                    return PreparedFetch.Complete(Result.retry())
                }
            }
            return PreparedFetch.Complete(Result.success())
        }

        val session = api.currentSession()
        if (session == null || !ParticipantNotificationContract.canReceiveReminders(session)) {
            clearModuleStateIfOwned()
            return PreparedFetch.Complete(Result.success())
        }
        val bindingAccepted = synchronized(ParticipantNotificationStateLock.monitor) {
            if (!ownsCurrentGeneration(preferences.settings())) {
                false
            } else {
                when (preferences.bindSession(session.deviceId)) {
                    SessionBindingResult.BOUND,
                    SessionBindingResult.MATCHED -> true
                    SessionBindingResult.DIFFERENT_SESSION_CLEARED,
                    SessionBindingResult.STORAGE_FAILURE -> {
                        publisher.cancelAll()
                        false
                    }
                }
            }
        }
        if (!bindingAccepted) return PreparedFetch.Complete(Result.success())

        // A phone connected before 0.75.2 that has not been opened since the update: the
        // report reminder starts on here too, once, as in the app's own load. This check
        // keeps its generation, so only the report reminder's work is planned.
        val reportReminderSwitchedOn = synchronized(ParticipantNotificationStateLock.monitor) {
            ownsCurrentGeneration(preferences.settings()) &&
                preferences.applyMonthlyReportDefault(moveGeneration = false)
        }
        if (reportReminderSwitchedOn) {
            MonthlyReportReminderWorkScheduler.rescheduleIfEnabled(applicationContext)
        }

        val pendingCleanupCompleted: Boolean? =
            synchronized(ParticipantNotificationStateLock.monitor) {
                if (!ownsCurrentGeneration(preferences.settings())) {
                    null
                } else {
                    preferences.pendingNotificationCleanupId()?.let { notificationId ->
                        publisher.cancelNotification(notificationId) &&
                            preferences.completePendingNotificationCleanup(notificationId)
                    } ?: true
                }
            }
        if (pendingCleanupCompleted == null) return PreparedFetch.Complete(Result.success())
        if (!pendingCleanupCompleted) return PreparedFetch.Complete(Result.retry())

        val now = ZonedDateTime.now()
        val deviceToday = now.toLocalDate()
        val (fetchFrom, fetchTo) = participantReminderFetchRange(deviceToday)
        // A check started by a foreground load reuses what that load fetched.
        val handedOffAssignments = ParticipantReminderHandoff.take(session.deviceId, deviceToday)
        val fetchSequence = ParticipantNotificationWorkerLock.claimFetchSequence()
        return PreparedFetch.Ready(
            api = api,
            session = session,
            fetchFrom = fetchFrom,
            fetchTo = fetchTo,
            handedOffAssignments = handedOffAssignments,
            fetchSequence = fetchSequence,
        )
    }

    private suspend fun commitFetchedData(
        fetchState: PreparedFetch.Ready,
        fetchPayload: ReminderFetchPayload,
    ): Result {
        val assignments = when (val outcome = fetchPayload.assignments) {
            is ReminderFetchOutcome.Success -> outcome.value
            is ReminderFetchOutcome.Failure -> return handleFailure(outcome.error)
        }
        val hallDutyPlan = when (val outcome = fetchPayload.hallDuties) {
            is ReminderFetchOutcome.Success -> outcome.value
            is ReminderFetchOutcome.Failure -> {
                val error = outcome.error
                when (hallDutyFailureStep(error, canTryAgain = runAttemptCount < MAX_RETRY_ATTEMPTS)) {
                    HallDutyFailureStep.LIKE_ASSIGNMENTS -> return handleFailure(error)
                    HallDutyFailureStep.TRY_AGAIN -> return Result.retry()
                    HallDutyFailureStep.WITHOUT_HALL_DUTIES -> null
                }
            }
        }

        var replanReportReminder = false
        val successorSettings = synchronized(ParticipantNotificationStateLock.monitor) {
            // The recurring chain and on-demand work have different unique
            // names, so they may finish the same fetch concurrently. Serialize
            // the anchor read, publication, and durable anchor write so only
            // one can claim a reminder delivery.
            val latestSession = fetchState.api.currentSession()
            val latestSettings = preferences.settings()
            if (!latestSettings.enabled) {
                publisher.cancelAll()
                return@synchronized null
            }
            if (!ownsCurrentGeneration(latestSettings)) {
                return@synchronized null
            }
            if (
                latestSession?.deviceId != fetchState.session.deviceId ||
                !ParticipantNotificationContract.canReceiveReminders(latestSession)
            ) {
                clearModuleState()
                return@synchronized null
            }
            if (ParticipantNotificationWorkerLock.isStale(fetchState.fetchSequence)) {
                // A newer fetch already committed its notification state. Skip
                // publication so this older response cannot overwrite it, while
                // keeping this origin's successor chain alive. That includes the
                // next site midnight: while this check still ran under the
                // boundary's own name, the newer one could not add it.
                return@synchronized Successor(
                    settings = latestSettings,
                    origin = workOrigin,
                    generation = workGeneration,
                    nextSiteBoundary = nextSiteBoundaryAfter(assignments),
                )
            }
            if (!publisher.canPost()) {
                replanReportReminder = blockDeliveryMovingGeneration(preferences, workGeneration)
                publisher.cancelAll()
                return@synchronized Successor(
                    settings = preferences.settings(),
                    origin = ParticipantNotificationWorkOrigin.CHAIN,
                    generation = preferences.workGeneration(),
                    nextSiteBoundary = null,
                )
            }

            val deliveryNow = ZonedDateTime.now()
            val overview = assignments.toOverview()
            val startOfWeek = assignments.overview?.weekStart
                ?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
                ?: overview.referenceDate.with(java.time.DayOfWeek.MONDAY)
            val assignmentOccurrences = assignments.overview?.items?.asSequence()
                ?.filter { item -> item.status == "active" }
                ?.map { item ->
                    ReminderOccurrenceKey(
                        stableId = item.id,
                        date = LocalDate.parse(item.occurrenceDate),
                    )
                }
                ?.toList()
                ?: assignments.toOverview(startOfWeek)
                    .all
                    .asSequence()
                    // A needs-review service row is stale or invalid, not a
                    // current assignment that should prompt the participant.
                    .filter { it.status == AssignmentStatus.ACTIVE }
                    .map {
                        ReminderOccurrenceKey(
                            stableId = it.stableId,
                            date = it.date,
                        )
                    }
                    .toList()
            val occurrences = assignmentOccurrences + hallDutyReminderOccurrences(hallDutyPlan) +
                witnessingReminderOccurrences(assignments)
            val endOfWeek = assignments.overview?.weekEnd
                ?.let { runCatching { LocalDate.parse(it) }.getOrNull() }
                ?: overview.referenceDate.with(java.time.DayOfWeek.SUNDAY)
            val boundaryZone = notificationBoundaryZone(
                signedOverviewTimezone = assignments.overview?.timezone,
                fallback = deliveryNow.zone,
            )
            val previousDeliveryWasCombined = preferences.lastDeliveryWasCombined()
            val standaloneReplacementRequired =
                preferences.standaloneReplacementRequired()
            val legacyCombinedMigrationRequired =
                preferences.requiresLegacyCombinedRepresentationMigration()
            val basePlan = when (
                val signedPlan = buildSignedReminderDeliveryPlan(
                    now = deliveryNow,
                    settings = latestSettings,
                    occurrences = occurrences,
                    anchors = preferences.deliveryAnchors(),
                    referenceDate = overview.referenceDate,
                    startOfWeek = startOfWeek,
                    endOfWeek = endOfWeek,
                    boundaryZone = boundaryZone,
                    // Older servers do not sign a canonical site date. Keep the
                    // shipped day/week fallback, but fail closed for exact lead
                    // times instead of notifying on a traveller's phone date.
                    exactLeadTimesAvailable = exactLeadTimesAvailable(assignments),
                )
            ) {
                is SignedReminderDeliveryPlan.Current -> signedPlan.plan
                SignedReminderDeliveryPlan.Stale -> {
                    // The response crossed the congregation's midnight while
                    // in flight. The exhaustive branch prevents any stale
                    // plan from reaching a state-mutating call below.
                    return Result.retry()
                }
            }
            val contentReplacementRequired = combinedContentReplacementRequired(
                plan = basePlan,
                settings = latestSettings,
                previousDeliveryWasCombined = previousDeliveryWasCombined,
            )
            val plan = forceLegacyCombinedRepresentationMigration(
                plan = forceStandaloneReplacement(
                    plan = completeCombinedReplacement(
                        plan = basePlan,
                        settings = latestSettings,
                        previousDeliveryWasCombined = previousDeliveryWasCombined,
                    ),
                    settings = latestSettings,
                    replacementRequired = standaloneReplacementRequired,
                ),
                settings = latestSettings,
                migrationRequired = legacyCombinedMigrationRequired,
            )
            if (
                !preferences.clearEmptyContentAnchors(
                    plan = plan,
                )
            ) {
                // Do not remove the visible reminder while its empty-state
                // anchor transition is still only in memory. Retrying the same
                // work preserves the guarantee that restoring an identical
                // assignment later can alert again, even after process death.
                return Result.retry()
            }
            if (
                !publisher.cancelEmptyReminders(
                    settings = latestSettings,
                    plan = plan,
                    previousDeliveryWasCombined = previousDeliveryWasCombined,
                )
            ) {
                return Result.retry()
            }
            if (
                (
                    standaloneReplacementRequired ||
                        previousDeliveryWasCombined
                ) &&
                !hasEnabledLegacyPairContent(plan, latestSettings)
            ) {
                if (!preferences.clearVisibleRepresentationState()) {
                    return Result.retry()
                }
            }
            val publication = if (plan.shouldNotify) {
                val result = publisher.publish(
                    plan = plan,
                    previousDeliveryWasCombined = previousDeliveryWasCombined,
                    audibleKind = reminderAudibleKind(
                        basePlan = basePlan,
                        suppressAlert =
                            contentReplacementRequired && !basePlan.shouldNotify ||
                                legacyCombinedMigrationRequired && !basePlan.shouldNotify,
                        // A daily/weekly combined-to-standalone rebuild must
                        // remain silent, but it must not consume an unrelated
                        // lead reminder without giving that reminder its alert.
                        suppressLegacyPairAlert = standaloneReplacementRequired,
                    ),
                )
                if (!result.replacementPosted) return Result.retry()
                result
            } else {
                NotificationPublicationResult.NOT_PUBLISHED
            }
            // Reconciliation progress must also be durable for an empty known
            // lead window. Unknown overview data leaves those plan fields null,
            // so it cannot advance or erase exact-reminder state.
            if (
                !preferences.recordPlanState(
                    date = overview.referenceDate,
                    weekStart = startOfWeek,
                    plan = plan,
                    pendingCleanupId = publication.pendingCleanupId,
                )
            ) {
                return Result.retry()
            }
            // The reminder is shown and stored. Also when an obsolete notification must still go,
            // which the retry does, an older response may no longer replace what this one shows.
            ParticipantNotificationWorkerLock.markCommitted(fetchState.fetchSequence)
            if (publication.pendingCleanupId != null) return Result.retry()
            Successor(
                settings = preferences.settings(),
                origin = workOrigin,
                generation = workGeneration,
                nextSiteBoundary = nextSiteBoundaryAfter(assignments),
            )
        }
        if (replanReportReminder) {
            MonthlyReportReminderWorkScheduler.rescheduleIfEnabled(applicationContext)
        }
        if (successorSettings != null && !scheduleSuccessor(successorSettings)) {
            return Result.retry()
        }
        return Result.success()
    }

    /** The midnight after the day a signed answer is for, in the congregation's own time zone. */
    private fun nextSiteBoundaryAfter(assignments: OwnAssignments): ZonedDateTime? {
        val signed = assignments.overview ?: return null
        val zone = notificationBoundaryZone(
            signedOverviewTimezone = signed.timezone,
            fallback = ZonedDateTime.now().zone,
        )
        return assignments.toOverview().referenceDate.plusDays(1).atStartOfDay(zone)
    }

    private suspend fun handleFailure(error: Exception): Result {
        if (error is CredentialDeviceLockedException) {
            // Android locked while this check was starting. Signing fails
            // before any request leaves the phone, so a one-use refresh token
            // is still current and the check can safely resume after unlock.
            return deferUntilUnlocked(preferences.settings())
        }
        if (error is ApiException && error.status in setOf(401, 403)) {
            val api = MobileApiProvider.get(applicationContext)
            val currentSession = api.currentSession()
            if (api.isCredentialDeviceLocked()) {
                return deferUntilUnlocked(preferences.settings())
            }
            if (
                shouldClearRemindersOnAuthFailure(
                    session = currentSession,
                    credentialsLocked = false,
                    error = error,
                )
            ) {
                clearModuleStateIfOwned()
                return Result.success()
            }
        }
        val latestSettings = preferences.settings()
        if (!ownsCurrentGeneration(latestSettings)) {
            return Result.success()
        }
        if (isRetryable(error) && runAttemptCount < MAX_RETRY_ATTEMPTS) {
            return Result.retry()
        }
        if (!scheduleSuccessor(
            Successor(
                settings = latestSettings,
                origin = workOrigin,
                generation = workGeneration,
                nextSiteBoundary = null,
            ),
        )) {
            return Result.retry()
        }
        return Result.success()
    }

    private suspend fun deferUntilUnlocked(
        settings: ParticipantNotificationSettings,
    ): Result {
        if (!ownsCurrentGeneration(settings)) return Result.success()
        // Keep the recurring phone-time chain alive for tomorrow; auxiliary
        // origins only KEEP an already-pending chain.
        if (!scheduleSuccessor(
            settings = settings,
            origin = workOrigin,
            generation = workGeneration,
            nextSiteBoundary = null,
        )) {
            return Result.retry()
        }
        val delay = delayUntilUnlockRetry(ZonedDateTime.now(), settings.reminderTime)
            ?: return Result.success()
        return try {
            scheduler.enqueueUnlockRetry(workOrigin, workGeneration, delay).await()
            Result.success()
        } catch (error: CancellationException) {
            throw error
        } catch (_: Exception) {
            Result.retry()
        }
    }

    private suspend fun scheduleSuccessor(successor: Successor): Boolean =
        scheduleSuccessor(
            settings = successor.settings,
            origin = successor.origin,
            generation = successor.generation,
            nextSiteBoundary = successor.nextSiteBoundary,
        )

    private suspend fun scheduleSuccessor(
        settings: ParticipantNotificationSettings,
        origin: ParticipantNotificationWorkOrigin,
        generation: Long,
        nextSiteBoundary: ZonedDateTime?,
    ): Boolean {
        if (
            !settings.assignmentRemindersEnabled ||
            !ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = generation,
                currentGeneration = preferences.workGeneration(),
            )
        ) {
            return true
        }
        return try {
            val requests = scheduler.successorRequests(
                settings = settings,
                origin = origin,
                generation = generation,
                nextSiteBoundary = nextSiteBoundary,
            )
            // Persist idempotent KEEP work first. The current origin's
            // append-only successor is enqueued last, so retrying after a
            // partial auxiliary failure cannot multiply the recurring chain.
            persistDurableSuccessorRequests(requests) { request ->
                scheduler.enqueueSuccessorRequest(request).await()
            }
            true
        } catch (error: CancellationException) {
            throw error
        } catch (_: Exception) {
            false
        }
    }

    private fun ownsCurrentGeneration(
        settings: ParticipantNotificationSettings,
    ): Boolean =
        settings.assignmentRemindersEnabled &&
            ParticipantNotificationWorkScheduler.ownsCurrentGeneration(
                workerGeneration = workGeneration,
                currentGeneration = preferences.workGeneration(),
            )

    private fun clearModuleState() {
        synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.clearAll()
            publisher.cancelAll()
        }
    }

    private fun clearModuleStateIfOwned() {
        synchronized(ParticipantNotificationStateLock.monitor) {
            if (!ownsCurrentGeneration(preferences.settings())) return
            preferences.clearAll()
            publisher.cancelAll()
        }
    }

    private companion object {
        private const val MAX_RETRY_ATTEMPTS = 2
        private const val LEGACY_WORK_GENERATION = 0L
    }
}

/**
 * The daily check found that Android does not allow notifications: delivery is blocked
 * for [workerGeneration]. True when that moved the generation, which makes every check
 * planned in the old one do nothing, the monthly report reminder's too; the caller then
 * plans that reminder again in the new generation. False when the block was already
 * recorded, or when the worker no longer owns the generation.
 */
internal fun blockDeliveryMovingGeneration(
    preferences: ParticipantNotificationPreferences,
    workerGeneration: Long,
): Boolean {
    val before = preferences.workGeneration()
    preferences.blockDeliveryForGeneration(workerGeneration)
    return preferences.workGeneration() != before
}

internal fun shouldClearRemindersOnAuthFailure(
    session: za.org.congregationassistant.data.MobileSession?,
    credentialsLocked: Boolean,
    error: ApiException,
): Boolean {
    if (credentialsLocked) return false
    return session == null ||
        !ParticipantNotificationContract.canReceiveReminders(session) ||
        error.code == "clm_mobile_auth_failed" ||
        error.code == "clm_mobile_scope_forbidden"
}
