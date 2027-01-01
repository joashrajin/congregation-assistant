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

internal class ParticipantNotificationCoordinator internal constructor(
    context: Context,
    private val preferencesProvider: () -> ParticipantNotificationPreferences,
    private val schedulerProvider: () -> ParticipantNotificationWorkScheduler,
    private val publisherProvider: () -> ParticipantNotificationPublisher,
    private val credentialAccessStateProvider: () -> BackgroundCredentialAccessState,
    private val currentSessionProvider: () -> MobileSession?,
    private val permissionStateProvider: (() -> NotificationPermissionState)? = null,
    private val cancelAllNotifications: (() -> Unit)? = null,
    private val cancelDisabledNotifications: ((ParticipantNotificationSettings, Boolean) -> Unit)? = null,
    private val cancelMonthlyReportNotification: (() -> Unit)? = null,
    private val enqueueImmediateAssignmentWork: ((Long) -> Unit)? = null,
    private val enqueueSuccessorAssignmentWork: ((ParticipantNotificationSettings, ParticipantNotificationWorkOrigin, Long) -> Unit)? = null,
    private val enqueueReportCatchUp: (() -> Unit)? = null,
    private val scheduleMonthlyReportWork: ((MonthlyReportReminderConfig, Long, ZonedDateTime, Boolean) -> Unit)? = null,
    private val enqueueImmediateMonthlyReportWork: ((Long) -> Unit)? = null,
    private val cancelMonthlyReportWork: (() -> Unit)? = null,
) {
    constructor(context: Context) : this(
        context = context,
        preferencesProvider = { ParticipantNotificationPreferences(context.applicationContext) },
        schedulerProvider = { ParticipantNotificationWorkScheduler(context.applicationContext) },
        publisherProvider = { ParticipantNotificationPublisher(context.applicationContext) },
        credentialAccessStateProvider = {
            MobileApiProvider.get(context.applicationContext).backgroundCredentialAccessState()
        },
        currentSessionProvider = {
            MobileApiProvider.get(context.applicationContext).currentSession()
        },
    )

    private val applicationContext = context.applicationContext
    private val preferences by lazy { preferencesProvider() }
    private val scheduler by lazy { schedulerProvider() }
    private val publisher by lazy { publisherProvider() }

    private fun resolveCredentialAccessState(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): BackgroundCredentialAccessState =
        credentialAccessState ?: credentialAccessStateProvider()

    private fun cancelAllPostedNotifications() {
        cancelAllNotifications?.invoke() ?: publisher.cancelAll()
    }

    private fun cancelDisabledPostedNotifications(
        settings: ParticipantNotificationSettings,
        previousDeliveryWasCombined: Boolean,
    ) {
        cancelDisabledNotifications?.invoke(settings, previousDeliveryWasCombined)
            ?: publisher.cancelDisabledReminders(settings, previousDeliveryWasCombined)
    }

    private fun cancelMonthlyReportPostedNotification() {
        cancelMonthlyReportNotification?.invoke() ?: publisher.cancelMonthlyReportReminder()
    }

    private fun enqueueImmediateAssignment(generation: Long) {
        enqueueImmediateAssignmentWork?.invoke(generation) ?: scheduler.enqueueImmediate(generation)
    }

    private fun enqueueSuccessorAssignment(
        settings: ParticipantNotificationSettings,
        origin: ParticipantNotificationWorkOrigin,
        generation: Long,
    ) {
        enqueueSuccessorAssignmentWork?.invoke(settings, origin, generation)
            ?: scheduler.enqueueSuccessor(
                settings,
                origin,
                generation,
                nextSiteBoundary = null,
            )
    }

    private fun scheduleNextMonthlyReport(
        config: MonthlyReportReminderConfig,
        generation: Long,
        now: ZonedDateTime,
        catchUpPending: Boolean,
    ) {
        scheduleMonthlyReportWork?.invoke(config, generation, now, catchUpPending)
            ?: MonthlyReportReminderWorkScheduler.scheduleNext(
                context = applicationContext,
                config = config,
                generation = generation,
                now = now,
                catchUpPending = catchUpPending,
            )
    }

    private fun enqueueImmediateMonthlyReport(generation: Long) {
        enqueueImmediateMonthlyReportWork?.invoke(generation)
            ?: MonthlyReportReminderWorkScheduler.enqueueImmediate(
                context = applicationContext,
                generation = generation,
            )
    }

    private fun cancelScheduledMonthlyReport() {
        cancelMonthlyReportWork?.invoke() ?: MonthlyReportReminderWorkScheduler.cancel(applicationContext)
    }

    fun reconcilePendingCleanup() {
        publisher.reconcilePendingCleanup()
    }

    private data class ReconciliationDecision(
        val result: NotificationSettingsUpdateResult,
        val settings: ParticipantNotificationSettings? = null,
        val generation: Long? = null,
    )

    fun currentSettings(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): ParticipantNotificationSettings =
        synchronized(ParticipantNotificationStateLock.monitor) {
            val resolvedAccessState = resolveCredentialAccessState(credentialAccessState)
            if (requiresSecureRepair(resolvedAccessState)) {
                preferences.clearAll()
                cancelAllPostedNotifications()
                return@synchronized ParticipantNotificationSettings()
            }
            val session = currentSessionProvider()
            if (session == null || !ParticipantNotificationContract.canReceiveReminders(session)) {
                preferences.clearAll()
                cancelAllPostedNotifications()
                return@synchronized ParticipantNotificationSettings()
            }
            when (preferences.bindSession(session.deviceId)) {
                SessionBindingResult.BOUND,
                SessionBindingResult.MATCHED -> preferences.settings()
                SessionBindingResult.DIFFERENT_SESSION_CLEARED,
                SessionBindingResult.STORAGE_FAILURE -> {
                    cancelAllPostedNotifications()
                    ParticipantNotificationSettings()
                }
            }
        }

    fun permissionState(): NotificationPermissionState {
        permissionStateProvider?.let { return it() }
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
    fun exactLeadTimesSupport(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean? {
        if (!bindCurrentParticipantSession(credentialAccessState)) return null
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.exactLeadTimesSupport()
        }
    }

    fun recordExactLeadTimesSupport(
        supported: Boolean,
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        if (!bindCurrentParticipantSession(credentialAccessState)) return false
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.recordExactLeadTimesSupport(supported)
        }
    }

    /**
     * The starting reminders wait for a load that reads the assignments. Bound
     * to the session like the choices, so it survives the app being ended and
     * never passes to another connection.
     */
    fun reminderDefaultsDue(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        // Every load asks, and nearly always nothing is due: read the flag before binding the
        // session, which reads the Keystore. A flag from another connection is cleared by the
        // binding, so it is read again after it.
        val due = synchronized(ParticipantNotificationStateLock.monitor) { preferences.reminderDefaultsDue() }
        if (!due || !bindCurrentParticipantSession(credentialAccessState)) return false
        return synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.reminderDefaultsDue()
        }
    }

    fun setReminderDefaultsDue(
        due: Boolean,
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        if (!bindCurrentParticipantSession(credentialAccessState)) return false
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
    fun applyMonthlyReportDefault(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        // Every load asks, and nearly always it is done: read the marker before binding the
        // session, which reads the Keystore (a marker from another connection goes with the
        // binding every reminder state read makes, and the next load then switches it on).
        val done = synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.monthlyReportDefaultDone()
        }
        if (done) return false
        val resolvedAccessState = resolveCredentialAccessState(credentialAccessState)
        if (!bindCurrentParticipantSession(resolvedAccessState)) return false
        val switchedOn = synchronized(ParticipantNotificationStateLock.monitor) {
            preferences.applyMonthlyReportDefault()
        }
        if (switchedOn) reconcile(resolvedAccessState)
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
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): NotificationSettingsUpdateResult =
        storeSettings(settings, resolveCredentialAccessState(credentialAccessState)) { settings }

    /**
     * Changes only what [change] changes of the stored settings. It is applied again to what is
     * stored at the moment of writing: a load or a background check can switch the report
     * reminder on between the read and the write, and that must not be stored as switched off.
     */
    fun changeSettings(
        credentialAccessState: BackgroundCredentialAccessState? = null,
        change: (ParticipantNotificationSettings) -> ParticipantNotificationSettings,
    ): NotificationSettingsUpdateResult {
        val resolvedAccessState = resolveCredentialAccessState(credentialAccessState)
        return storeSettings(change(currentSettings(resolvedAccessState)), resolvedAccessState, change)
    }

    private fun storeSettings(
        asked: ParticipantNotificationSettings,
        resolvedAccessState: BackgroundCredentialAccessState,
        change: (ParticipantNotificationSettings) -> ParticipantNotificationSettings,
    ): NotificationSettingsUpdateResult {
        if (asked.enabled && requiresSecureRepair(resolvedAccessState)) {
            synchronized(ParticipantNotificationStateLock.monitor) {
                preferences.clearAll()
                cancelAllPostedNotifications()
            }
            return NotificationSettingsUpdateResult.REPAIR_REQUIRED
        }
        if (asked.enabled && !bindCurrentParticipantSession(resolvedAccessState)) {
            synchronized(ParticipantNotificationStateLock.monitor) {
                cancelAllPostedNotifications()
            }
            return NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE
        }
        val updateState = synchronized(ParticipantNotificationStateLock.monitor) {
            val previousSettings = preferences.settings()
            val settings = change(previousSettings)
            val previouslyAssignmentEnabled = previousSettings.assignmentRemindersEnabled
            val previousDeliveryWasCombined = preferences.lastDeliveryWasCombined()
            if (!preferences.updateSettings(settings)) {
                cancelAllPostedNotifications()
                return@synchronized null
            }
            cancelDisabledPostedNotifications(settings, previousDeliveryWasCombined)
            if (!settings.monthlyReportEnabled) {
                cancelMonthlyReportPostedNotification()
            }
            Triple(
                settings,
                !previouslyAssignmentEnabled && settings.assignmentRemindersEnabled,
                preferences.workGeneration(),
            )
        }
        if (updateState == null) {
            return NotificationSettingsUpdateResult.PREFERENCES_UNAVAILABLE
        }
        val (settings, activationRequired, activationGeneration) = updateState
        if (activationRequired) {
            // A generation-scoped chain starts independently of stale work,
            // whose prerequisite/delay state cannot postpone this activation.
            enqueueSuccessorAssignment(
                settings,
                ParticipantNotificationWorkOrigin.CHAIN,
                activationGeneration,
            )
        }
        if (!settings.monthlyReportEnabled) {
            cancelScheduledMonthlyReport()
        }
        return reconcile(resolvedAccessState)
    }

    fun onNotificationPermissionChanged(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): NotificationSettingsUpdateResult = reconcile(credentialAccessState)

    /**
     * Re-checks current assignments in background. The Worker enforces the
     * configured reminder window and delivery digest, so a foreground refresh
     * cannot produce an out-of-hours or duplicate alert. [justLoaded], the
     * assignments the app has just fetched, saves that check a request. Nothing is done when
     * the phone is no longer on the connection they were [loadedFor].
     */
    fun refreshNow(
        justLoaded: LoadedOwnAssignments? = null,
        credentialAccessState: BackgroundCredentialAccessState? = null,
        loadedFor: String? = null,
    ) {
        val resolvedAccessState = resolveCredentialAccessState(credentialAccessState)
        if (requiresSecureRepair(resolvedAccessState)) return
        val session = currentSessionProvider()
        if (loadedFor != null && session?.deviceId != loadedFor) return
        if (
            justLoaded != null &&
            session != null &&
            ParticipantNotificationContract.canReceiveReminders(session)
        ) {
            ParticipantReminderHandoff.offer(session.deviceId, justLoaded)
        }
        if (
            currentSettings(resolvedAccessState).assignmentRemindersEnabled &&
            permissionState() == NotificationPermissionState.GRANTED
        ) {
            enqueueImmediateAssignment(preferences.workGeneration())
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
        enqueueReportCatchUp?.invoke()
            ?: MonthlyReportReminderWorkScheduler.enqueueCatchUpIfDue(applicationContext)
    }

    fun syncReportReminderOverview(
        overview: SelfReportOverview,
        credentialAccessState: BackgroundCredentialAccessState? = null,
        loadedFor: String? = null,
    ) {
        val resolvedAccessState = resolveCredentialAccessState(credentialAccessState)
        if (requiresSecureRepair(resolvedAccessState)) return
        val session = currentSessionProvider() ?: return
        if (loadedFor != null && session.deviceId != loadedFor) return
        if (!ParticipantNotificationContract.canReceiveReminders(session)) return
        val now = ZonedDateTime.now()
        val reschedule = synchronized(ParticipantNotificationStateLock.monitor) {
            if (!hasUnsubmittedDueReport(overview)) {
                cancelMonthlyReportPostedNotification()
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
            scheduleNextMonthlyReport(
                config = config,
                generation = generation,
                now = now,
                catchUpPending = owed,
            )
            if (owed && isReportReminderHours(now, config)) {
                enqueueImmediateMonthlyReport(generation)
            }
        }
    }

    fun requiresSecureRepair(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean =
        resolveCredentialAccessState(credentialAccessState) !=
            BackgroundCredentialAccessState.COMPATIBLE

    fun clearForDisconnect(): Boolean {
        ParticipantReminderHandoff.clear()
        val cleared = synchronized(ParticipantNotificationStateLock.monitor) {
            val result = preferences.clearAll()
            cancelAllPostedNotifications()
            result
        }
        // Disconnect intentionally invalidates local credentials, so it is the
        // one lifecycle boundary where cancelling an authenticated run is safe.
        scheduler.cancel()
        cancelScheduledMonthlyReport()
        return cleared
    }

    private fun reconcile(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): NotificationSettingsUpdateResult {
        val resolvedAccessState = resolveCredentialAccessState(credentialAccessState)
        if (requiresSecureRepair(resolvedAccessState)) {
            synchronized(ParticipantNotificationStateLock.monitor) {
                preferences.clearAll()
                cancelAllPostedNotifications()
            }
            return NotificationSettingsUpdateResult.REPAIR_REQUIRED
        }
        val decision = synchronized(ParticipantNotificationStateLock.monitor) {
            val currentSettings = currentSettings(resolvedAccessState)
            if (!currentSettings.enabled) {
                // Do not cancel a RUNNING authenticated worker: cancellation
                // while a one-use refresh token rotates invalidates the whole
                // pairing. It re-checks this disabled state before publishing
                // and exits without a successor. A delayed request is a no-op.
                cancelAllPostedNotifications()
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
                        cancelAllPostedNotifications()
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
                    cancelAllPostedNotifications()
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
                    cancelAllPostedNotifications()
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
                enqueueSuccessorAssignment(
                    scheduledSettings,
                    ParticipantNotificationWorkOrigin.IMMEDIATE,
                    generation,
                )
                if (decision.result == NotificationSettingsUpdateResult.SCHEDULED) {
                    enqueueImmediateAssignment(generation)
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
                scheduleNextMonthlyReport(
                    config = config,
                    generation = generation,
                    now = now,
                    catchUpPending = dayOpen,
                )
                // This runs each time the app comes back and at every switch change. A signed
                // request is made only when a reminder may be owed, or to read the
                // congregation's days and hour the first time.
                if (decision.result == NotificationSettingsUpdateResult.SCHEDULED && checkNow) {
                    enqueueImmediateMonthlyReport(generation)
                }
            } else {
                cancelScheduledMonthlyReport()
            }
        } else {
            cancelScheduledMonthlyReport()
        }
        return decision.result
    }

    private fun bindCurrentParticipantSession(
        credentialAccessState: BackgroundCredentialAccessState? = null,
    ): Boolean {
        if (requiresSecureRepair(credentialAccessState)) return false
        val session = currentSessionProvider() ?: return false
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
