package za.org.congregationassistant.notifications

import android.app.NotificationManager
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import java.time.ZonedDateTime
import za.org.congregationassistant.data.BackgroundCredentialAccessState
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.SelfReportOverview

internal enum class NotificationPermissionState {
    GRANTED,
    RUNTIME_PERMISSION_REQUIRED,
    BLOCKED_IN_SYSTEM_SETTINGS,
}

internal enum class NotificationSettingsUpdateResult {
    SCHEDULED,
    DISABLED,
    RUNTIME_PERMISSION_REQUIRED,
    BLOCKED_IN_SYSTEM_SETTINGS,
    PREFERENCES_UNAVAILABLE,
    REPAIR_REQUIRED,
}

internal object ParticipantNotificationContract {
    // Literal form remains safe to read on Android 12 while the runtime check
    // is gated to Android 13+.
    const val PERMISSION: String = "android.permission.POST_NOTIFICATIONS"

    const val ASSIGNMENT_SCOPE: String = "assignments:self"

    /**
     * Reminders follow the person linked to this phone, not its pairing mode:
     * an administrator who also receives assignments holds the same scope.
     */
    fun canReceiveReminders(session: MobileSession?): Boolean =
        session != null && ASSIGNMENT_SCOPE in session.scopes
}

internal class ParticipantNotificationCoordinator(
    context: Context,
) {
    private val applicationContext = context.applicationContext
    private val preferences by lazy { ParticipantNotificationPreferences(applicationContext) }
    private val scheduler by lazy { ParticipantNotificationWorkScheduler(applicationContext) }
    private val publisher by lazy { ParticipantNotificationPublisher(applicationContext) }

    fun reconcilePendingCleanup() {
        publisher.reconcilePendingCleanup()
    }

    private data class ReconciliationDecision(
        val result: NotificationSettingsUpdateResult,
        val settings: ParticipantNotificationSettings? = null,
        val generation: Long? = null,
    )

    fun currentSettings(): ParticipantNotificationSettings =
        synchronized(ParticipantNotificationStateLock.monitor) {
            if (requiresSecureRepair()) {
                preferences.clearAll()
                publisher.cancelAll()
                return@synchronized ParticipantNotificationSettings()
            }
            val session = MobileApiProvider.get(applicationContext).currentSession()
            if (session == null || !ParticipantNotificationContract.canReceiveReminders(session)) {
                preferences.clearAll()
                publisher.cancelAll()
                return@synchronized ParticipantNotificationSettings()
            }
            when (preferences.bindSession(session.deviceId)) {
                SessionBindingResult.BOUND,
                SessionBindingResult.MATCHED -> preferences.settings()
                SessionBindingResult.DIFFERENT_SESSION_CLEARED,
                SessionBindingResult.STORAGE_FAILURE -> {
                    publisher.cancelAll()
                    ParticipantNotificationSettings()
                }
            }
        }

    fun permissionState(): NotificationPermissionState {
        if (
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU &&
            applicationContext.checkSelfPermission(ParticipantNotificationContract.PERMISSION) !=
            PackageManager.PERMISSION_GRANTED
        ) {
            return NotificationPermissionState.RUNTIME_PERMISSION_REQUIRED
        }
        val manager = applicationContext.getSystemService(NotificationManager::class.java)
        return if (manager.areNotificationsEnabled() && publisher.isChannelEnabled()) {
            NotificationPermissionState.GRANTED
        } else {
            NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS
        }
    }

    /**
     * Capability knowledge is bound to the same opaque participant session as
     * reminder choices. It survives an offline process restart, but re-pairing
     * clears it before a different participant can inherit the decision.
     */
    fun exactLeadTimesSupport(): Boolean? {
        if (!bindCurrentParticipantSession()) return null
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.exactLeadTimesSupport()
        }
    }

    fun recordExactLeadTimesSupport(supported: Boolean): Boolean {
        if (!bindCurrentParticipantSession()) return false
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.recordExactLeadTimesSupport(supported)
        }
    }

    /**
     * The starting reminders wait for a load that reads the assignments. Bound
     * to the session like the choices, so it survives the app being ended and
     * never passes to another connection.
     */
    fun reminderDefaultsDue(): Boolean {
        // Every load asks, and nearly always nothing is due: read the flag before binding the
        // session, which reads the Keystore. A flag from another connection is cleared by the
        // binding, so it is read again after it.
        val due = synchronized(ParticipantNotificationStateLock.monitor) { preferences.reminderDefaultsDue() }
        if (!due || !bindCurrentParticipantSession()) return false
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.reminderDefaultsDue()
        }
    }

    fun setReminderDefaultsDue(due: Boolean): Boolean {
        if (!bindCurrentParticipantSession()) return false
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.setReminderDefaultsDue(due)
        }
    }

    /**
     * Switches the monthly report reminder on for this connection, once: for a phone that
     * has just connected and for one connected before app 0.75.2. A switch the person has
     * changed is never touched. Nothing is asked: without Android's permission the switch
     * is on and the reminder starts when notifications are allowed. True when it was
     * switched on now.
     */
    fun applyMonthlyReportDefault(): Boolean {
        // Every load asks, and nearly always it is done: read the marker before binding the
        // session, which reads the Keystore (a marker from another connection goes with the
        // binding every reminder state read makes, and the next load then switches it on).
        val done = synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.monthlyReportDefaultDone()
        }
        if (done || !bindCurrentParticipantSession()) return false
        val switchedOn = synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.applyMonthlyReportDefault()
        }
        if (switchedOn) reconcile()
        return switchedOn
    }

    /**
     * The report reminder's switch as it is stored now, which a background check may have
     * switched on since the screen read it. Read without binding the session, as every
     * load asks.
     */
    fun monthlyReportReminderStoredOn(): Boolean =
        synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.settings().monthlyReportEnabled
        }

    fun updateSettings(
        settings: ParticipantNotificationSettings,
    ): NotificationSettingsUpdateResult {
        if (settings.enabled && requiresSecureRepair()) {
            synchronized(ParticipantNotificationStateLock.monitor) {
                preferences.clearAll()
                publisher.cancelAll()
            }
            return NotificationSettingsUpdateResult.REPAIR_REQUIRED
        }
        if (settings.enabled && !bindCurrentParticipantSession()) {
            synchronized(ParticipantNotificationStateLock.monitor) {
                publisher.cancelAll()
            }
            return NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE
        }
        val updateState = synchronized(ParticipantNotificationStateLock.monitor) {
            val previousSettings = preferences.settings()
            val previouslyAssignmentEnabled = previousSettings.assignmentRemindersEnabled
            val previousDeliveryWasCombined = preferences.lastDeliveryWasCombined()
            if (!preferences.updateSettings(settings)) {
                publisher.cancelAll()
                return@synchronized null
            }
            publisher.cancelDisabledReminders(settings, previousDeliveryWasCombined)
            if (!settings.monthlyReportEnabled) {
                publisher.cancelMonthlyReportReminder()
            }
            Pair(
                !previouslyAssignmentEnabled && settings.assignmentRemindersEnabled,
                preferences.workGeneration(),
            )
        }
        if (updateState == null) {
            return NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE
        }
        val (activationRequired, activationGeneration) = updateState
        if (activationRequired) {
            // A generation-scoped chain starts independently of stale work,
            // whose prerequisite/delay state cannot postpone this activation.
            scheduler.enqueueSuccessor(
                settings,
                ParticipantNotificationWorkOrigin.CHAIN,
                activationGeneration,
                nextSiteBoundary = null,
            )
        }
        if (!settings.monthlyReportEnabled) {
            MonthlyReportReminderWorkScheduler.cancel(applicationContext)
        }
        return reconcile()
    }

    fun onNotificationPermissionChanged(): NotificationSettingsUpdateResult = reconcile()

    /**
     * Re-checks current assignments in background. The Worker enforces the
     * configured reminder window and delivery digest, so a foreground refresh
     * cannot produce an out-of-hours or duplicate alert. [justLoaded], the
     * assignments the app has just fetched, saves that check a request.
     */
    fun refreshNow(justLoaded: LoadedOwnAssignments? = null) {
        if (requiresSecureRepair()) return
        val session = MobileApiProvider.get(applicationContext).currentSession()
        if (
            justLoaded != null &&
            session != null &&
            ParticipantNotificationContract.canReceiveReminders(session)
        ) {
            ParticipantReminderHandoff.offer(session.deviceId, justLoaded)
        }
        if (
            currentSettings().assignmentRemindersEnabled &&
            permissionState() == NotificationPermissionState.GRANTED
        ) {
            scheduler.enqueueImmediate(preferences.workGeneration())
        }
        enqueueReportReminderCatchUp()
    }

    /**
     * The app is open, so the phone is unlocked: check for the report reminder now rather
     * than at the next planned try, which an administrator phone may meet locked. This is
     * also where a reminder day the phone could not show is caught up.
     */
    private fun enqueueReportReminderCatchUp() {
        if (permissionState() != NotificationPermissionState.GRANTED) return
        MonthlyReportReminderWorkScheduler.enqueueCatchUpIfDue(applicationContext)
    }

    fun syncReportReminderOverview(overview: SelfReportOverview) {
        if (requiresSecureRepair()) return
        val session = MobileApiProvider.get(applicationContext).currentSession() ?: return
        if (!ParticipantNotificationContract.canReceiveReminders(session)) return
        val now = ZonedDateTime.now()
        val reschedule = synchronized(ParticipantNotificationStateLock.monitor) {
            if (!hasUnsubmittedDueReport(overview)) {
                publisher.cancelMonthlyReportReminder()
            }
            storeReportReminderSchedule(preferences, overview)
            val current = preferences.settings()
            if (current.monthlyReportEnabled && permissionState() == NotificationPermissionState.GRANTED) {
                val config = preferences.reportReminderConfig()
                // A reminder day that could not be shown stays planned for the next opening
                // of the hours while its report is missing, instead of the next reminder day.
                val owed = reportReminderOwed(now, config, overview, preferences.reportReminderHandledDayKey())
                Triple(config, preferences.workGeneration(), owed)
            } else {
                null
            }
        }
        if (reschedule != null) {
            val (config, generation, owed) = reschedule
            MonthlyReportReminderWorkScheduler.scheduleNext(
                context = applicationContext,
                config = config,
                generation = generation,
                now = now,
                catchUpPending = owed,
            )
            if (owed && isReportReminderHours(now, config)) {
                MonthlyReportReminderWorkScheduler.enqueueImmediate(applicationContext, generation)
            }
        }
    }

    fun requiresSecureRepair(): Boolean =
        MobileApiProvider.get(applicationContext).backgroundCredentialAccessState() !=
            BackgroundCredentialAccessState.COMPATIBLE

    fun clearForDisconnect(): Boolean {
        ParticipantReminderHandoff.clear()
        val cleared = synchronized(ParticipantNotificationStateLock.monitor) {
            val result = preferences.clearAll()
            publisher.cancelAll()
            result
        }
        // Disconnect intentionally invalidates local credentials, so it is the
        // one lifecycle boundary where cancelling an authenticated run is safe.
        scheduler.cancel()
        MonthlyReportReminderWorkScheduler.cancel(applicationContext)
        return cleared
    }

    private fun reconcile(): NotificationSettingsUpdateResult {
        if (requiresSecureRepair()) {
            synchronized(ParticipantNotificationStateLock.monitor) {
                preferences.clearAll()
                publisher.cancelAll()
            }
            return NotificationSettingsUpdateResult.REPAIR_REQUIRED
        }
        val decision = synchronized(ParticipantNotificationStateLock.monitor) {
            val currentSettings = currentSettings()
            if (!currentSettings.enabled) {
                // Do not cancel a RUNNING authenticated worker: cancellation
                // while a one-use refresh token rotates invalidates the whole
                // pairing. It re-checks this disabled state before publishing
                // and exits without a successor. A delayed request is a no-op.
                publisher.cancelAll()
                return@synchronized ReconciliationDecision(
                    NotificationSettingsUpdateResult.DISABLED,
                )
            }
            // Read the OS permission while holding the same monitor used by a
            // Worker that invalidates a blocked generation. This prevents an
            // older observation from undoing a newer grant reconciliation.
            when (permissionState()) {
                NotificationPermissionState.GRANTED -> {
                    if (!preferences.markDeliveryAvailable()) {
                        publisher.cancelAll()
                        ReconciliationDecision(
                            NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE,
                        )
                    } else {
                        ReconciliationDecision(
                            result = NotificationSettingsUpdateResult.SCHEDULED,
                            settings = preferences.settings(),
                            generation = preferences.workGeneration(),
                        )
                    }
                }
                NotificationPermissionState.RUNTIME_PERMISSION_REQUIRED -> {
                    val blocked = preferences.blockDeliveryForGeneration()
                    publisher.cancelAll()
                    ReconciliationDecision(
                        result = if (blocked) {
                            NotificationSettingsUpdateResult.RUNTIME_PERMISSION_REQUIRED
                        } else {
                            NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE
                        },
                        settings = preferences.settings().takeIf { blocked },
                        generation = preferences.workGeneration().takeIf { blocked },
                    )
                }
                NotificationPermissionState.BLOCKED_IN_SYSTEM_SETTINGS -> {
                    val stored = preferences.blockDeliveryForGeneration()
                    publisher.cancelAll()
                    ReconciliationDecision(
                        result = if (stored) {
                            NotificationSettingsUpdateResult.BLOCKED_IN_SYSTEM_SETTINGS
                        } else {
                            NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE
                        },
                        settings = preferences.settings().takeIf { stored },
                        generation = preferences.workGeneration().takeIf { stored },
                    )
                }
            }
        }
        if (decision.settings != null && decision.generation != null) {
            val scheduledSettings = requireNotNull(decision.settings)
            val generation = requireNotNull(decision.generation)
            if (scheduledSettings.assignmentRemindersEnabled) {
                // Establish the recurring chain independently of whether the
                // immediate request succeeds or is retried. While delivery is
                // blocked, retain one bounded daily probe so enabling notifications
                // directly in Android Settings can recover without reopening the
                // app. KEEP prevents repeated foreground reconciliations from
                // amplifying that probe chain.
                scheduler.enqueueSuccessor(
                    scheduledSettings,
                    ParticipantNotificationWorkOrigin.IMMEDIATE,
                    generation,
                    nextSiteBoundary = null,
                )
                if (decision.result == NotificationSettingsUpdateResult.SCHEDULED) {
                    scheduler.enqueueImmediate(generation)
                }
            }
            if (scheduledSettings.monthlyReportEnabled) {
                val now = ZonedDateTime.now()
                val (config, dayOpen, checkNow) = synchronized(ParticipantNotificationStateLock.monitor) {
                    val stored = preferences.reportReminderConfig()
                    val handledDayKey = preferences.reportReminderHandledDayKey()
                    Triple(
                        stored,
                        reportReminderDayOpen(now, stored, handledDayKey),
                        reportReminderImmediateCheckDue(
                            now = now,
                            config = stored,
                            handledDayKey = handledDayKey,
                            scheduleKnown = preferences.reportReminderScheduleKnown(),
                        ),
                    )
                }
                MonthlyReportReminderWorkScheduler.scheduleNext(
                    context = applicationContext,
                    config = config,
                    generation = generation,
                    now = now,
                    catchUpPending = dayOpen,
                )
                // This runs each time the app comes back and at every switch change. A signed
                // request is made only when a reminder may be owed, or to read the
                // congregation's days and hour the first time.
                if (decision.result == NotificationSettingsUpdateResult.SCHEDULED && checkNow) {
                    MonthlyReportReminderWorkScheduler.enqueueImmediate(
                        context = applicationContext,
                        generation = generation,
                    )
                }
            } else {
                MonthlyReportReminderWorkScheduler.cancel(applicationContext)
            }
        } else {
            MonthlyReportReminderWorkScheduler.cancel(applicationContext)
        }
        return decision.result
    }

    private fun bindCurrentParticipantSession(): Boolean {
        if (requiresSecureRepair()) return false
        val session = MobileApiProvider.get(applicationContext).currentSession() ?: return false
        if (!ParticipantNotificationContract.canReceiveReminders(session)) return false
        return synchronized(ParticipantNotificationStateLock.monitor) {
            when (preferences.bindSession(session.deviceId)) {
                SessionBindingResult.BOUND,
                SessionBindingResult.MATCHED -> true
                SessionBindingResult.DIFFERENT_SESSION_CLEARED ->
                    preferences.bindSession(session.deviceId) == SessionBindingResult.BOUND
                SessionBindingResult.STORAGE_FAILURE -> false
            }
        }
    }
}
