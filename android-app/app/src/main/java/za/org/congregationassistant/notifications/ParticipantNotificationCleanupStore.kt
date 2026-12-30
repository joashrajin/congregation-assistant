package za.org.congregationassistant.notifications

import android.annotation.SuppressLint
import android.content.Context
import android.content.SharedPreferences

internal data class ParticipantNotificationCleanupDebt(
    val notificationId: Int,
    val token: String,
    val cancelIfStateMissing: Boolean = false,
    val cancelIfActiveToken: String? = null,
) {
    init {
        require(isParticipantNotificationId(notificationId))
        require(isValidNotificationStateToken(token))
        require(
            cancelIfActiveToken == null ||
                isValidNotificationStateToken(cancelIfActiveToken),
        )
    }
}

/**
 * Session-independent, tokenized notification lifecycle state.
 *
 * A cleanup Worker may outlive an opt-out or disconnect. Each debt therefore
 * carries an opaque token, and every later successful publication first writes
 * a different ACTIVE token. Stale cleanup can never cancel a newly reused
 * reminder notification ID, even if the old Worker starts much later.
 */
@SuppressLint("UseKtx")
internal class ParticipantNotificationCleanupStore internal constructor(
    private val preferences: SharedPreferences,
) {
    constructor(context: Context) : this(
        context.applicationContext.getSharedPreferences(
            PREFERENCES_NAME,
            Context.MODE_PRIVATE,
        ),
    )

    fun cleanupDebts(): Set<ParticipantNotificationCleanupDebt> =
        synchronized(MONITOR) {
            if (preferences.contains(LEGACY_PENDING_IDS)) {
                return@synchronized malformedRecoveryDebts()
            }
            val states = ALL_PARTICIPANT_NOTIFICATION_IDS.associateWith(::state)
            if (states.values.any { it === StoredNotificationState.Malformed }) {
                return@synchronized malformedRecoveryDebts()
            }
            states.mapNotNullTo(mutableSetOf()) { (notificationId, storedState) ->
                (storedState as? StoredNotificationState.Cleanup)?.let {
                    ParticipantNotificationCleanupDebt(
                        notificationId = notificationId,
                        token = it.token,
                    )
                }
            }
        }

    /**
     * Captures the exact pre-cancel ACTIVE owner. If the following cleanup
     * commit fails, WorkManager may still cancel that old owner, while a later
     * publication's different ACTIVE token remains protected.
     */
    fun cleanupAttemptDebts(
        notificationIds: Set<Int>,
        cleanupToken: String,
    ): Set<ParticipantNotificationCleanupDebt> =
        synchronized(MONITOR) {
            require(notificationIds.all(::isParticipantNotificationId))
            require(isValidNotificationStateToken(cleanupToken))
            notificationIds.mapTo(mutableSetOf()) { notificationId ->
                when (val storedState = state(notificationId)) {
                    StoredNotificationState.Missing ->
                        ParticipantNotificationCleanupDebt(
                            notificationId = notificationId,
                            token = cleanupToken,
                            cancelIfStateMissing = true,
                        )
                    is StoredNotificationState.Active ->
                        ParticipantNotificationCleanupDebt(
                            notificationId = notificationId,
                            token = cleanupToken,
                            cancelIfActiveToken = storedState.token,
                        )
                    is StoredNotificationState.Cleanup,
                    StoredNotificationState.Malformed ->
                        ParticipantNotificationCleanupDebt(
                            notificationId = notificationId,
                            token = cleanupToken,
                        )
                }
            }
        }

    /**
     * Returns true only while this exact debt still owns the slot. ACTIVE state
     * always wins; missing state is accepted solely for an explicit WorkManager
     * fallback created after a failed synchronous preference commit.
     */
    fun shouldCancel(debt: ParticipantNotificationCleanupDebt): Boolean =
        synchronized(MONITOR) {
            when (val storedState = state(debt.notificationId)) {
                StoredNotificationState.Missing ->
                    debt.cancelIfStateMissing
                StoredNotificationState.Malformed -> true
                is StoredNotificationState.Active ->
                    debt.cancelIfActiveToken == storedState.token
                is StoredNotificationState.Cleanup ->
                    debt.token == MALFORMED_RECOVERY_TOKEN ||
                        debt.token == storedState.token
            }
        }

    @SuppressLint("ApplySharedPref")
    fun markCleanup(
        debts: Set<ParticipantNotificationCleanupDebt>,
    ): Boolean =
        synchronized(MONITOR) {
            require(debts.map { it.notificationId }.toSet().size == debts.size)
            val editor = preferences.edit().remove(LEGACY_PENDING_IDS)
            debts.forEach { debt ->
                editor.putString(
                    stateKey(debt.notificationId),
                    "$CLEANUP_PREFIX${debt.token}",
                )
            }
            editor.commit()
        }

    @SuppressLint("ApplySharedPref")
    fun markActive(
        notificationIds: Set<Int>,
        token: String,
    ): Boolean =
        synchronized(MONITOR) {
            require(notificationIds.all(::isParticipantNotificationId))
            require(isValidNotificationStateToken(token))
            val editor = preferences.edit().remove(LEGACY_PENDING_IDS)
            notificationIds.forEach { notificationId ->
                editor.putString(
                    stateKey(notificationId),
                    "$ACTIVE_PREFIX$token",
                )
            }
            editor.commit()
        }

    @SuppressLint("ApplySharedPref")
    fun completeCleanup(
        debts: Set<ParticipantNotificationCleanupDebt>,
    ): Boolean =
        synchronized(MONITOR) {
            if (debts.isEmpty()) return@synchronized true
            val editor = preferences.edit()
            var changed = false
            debts.forEach { debt ->
                when (val storedState = state(debt.notificationId)) {
                    StoredNotificationState.Malformed -> {
                        editor.remove(stateKey(debt.notificationId))
                        changed = true
                    }
                    is StoredNotificationState.Cleanup -> {
                        if (
                            debt.token == MALFORMED_RECOVERY_TOKEN ||
                            debt.token == storedState.token
                        ) {
                            editor.remove(stateKey(debt.notificationId))
                            changed = true
                        }
                    }
                    is StoredNotificationState.Active,
                    StoredNotificationState.Missing -> Unit
                }
            }
            if (
                debts.any { it.token == MALFORMED_RECOVERY_TOKEN } &&
                preferences.contains(LEGACY_PENDING_IDS)
            ) {
                editor.remove(LEGACY_PENDING_IDS)
                changed = true
            }
            !changed || editor.commit()
        }

    @SuppressLint("ApplySharedPref")
    fun clear(): Boolean =
        synchronized(MONITOR) {
            preferences.edit()
                .remove(LEGACY_PENDING_IDS)
                .remove(SEVEN_DAYS_BEFORE_STATE)
                .remove(ONE_DAY_BEFORE_STATE)
                .remove(DAILY_STATE)
                .remove(WEEKLY_STATE)
                .remove(SUMMARY_STATE)
                .commit()
        }

    private fun state(notificationId: Int): StoredNotificationState {
        val key = stateKey(notificationId)
        if (!preferences.contains(key)) return StoredNotificationState.Missing
        val raw = try {
            preferences.getString(key, null)
        } catch (_: ClassCastException) {
            return StoredNotificationState.Malformed
        }
        if (raw == null) return StoredNotificationState.Malformed
        return when {
            raw.startsWith(ACTIVE_PREFIX) -> {
                raw.removePrefix(ACTIVE_PREFIX)
                    .takeIf(::isValidNotificationStateToken)
                    ?.let(StoredNotificationState::Active)
                    ?: StoredNotificationState.Malformed
            }
            raw.startsWith(CLEANUP_PREFIX) -> {
                raw.removePrefix(CLEANUP_PREFIX)
                    .takeIf(::isValidNotificationStateToken)
                    ?.let(StoredNotificationState::Cleanup)
                    ?: StoredNotificationState.Malformed
            }
            else -> StoredNotificationState.Malformed
        }
    }

    private fun malformedRecoveryDebts(): Set<ParticipantNotificationCleanupDebt> =
        ALL_PARTICIPANT_NOTIFICATION_IDS.mapTo(mutableSetOf()) { notificationId ->
            ParticipantNotificationCleanupDebt(
                notificationId = notificationId,
                token = MALFORMED_RECOVERY_TOKEN,
                cancelIfStateMissing = true,
            )
        }

    private companion object {
        private const val PREFERENCES_NAME =
            "participant_notification_cleanup_v1"
        private const val LEGACY_PENDING_IDS = "pending_notification_ids"
        private const val SEVEN_DAYS_BEFORE_STATE =
            "seven_days_before_notification_state"
        private const val ONE_DAY_BEFORE_STATE = "one_day_before_notification_state"
        private const val DAILY_STATE = "daily_notification_state"
        private const val WEEKLY_STATE = "weekly_notification_state"
        private const val SUMMARY_STATE = "summary_notification_state"
        private const val ACTIVE_PREFIX = "active:"
        private const val CLEANUP_PREFIX = "cleanup:"
        private val MONITOR = Any()

        private fun stateKey(notificationId: Int): String =
            when (notificationId) {
                ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID ->
                    SEVEN_DAYS_BEFORE_STATE
                ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID ->
                    ONE_DAY_BEFORE_STATE
                ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID ->
                    DAILY_STATE
                ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID ->
                    WEEKLY_STATE
                ParticipantNotificationPublisher.SUMMARY_NOTIFICATION_ID ->
                    SUMMARY_STATE
                else -> error("Unexpected participant notification ID")
            }
    }
}

private sealed interface StoredNotificationState {
    data object Missing : StoredNotificationState
    data object Malformed : StoredNotificationState
    data class Active(val token: String) : StoredNotificationState
    data class Cleanup(val token: String) : StoredNotificationState
}

internal fun isParticipantNotificationId(notificationId: Int): Boolean =
    notificationId == ParticipantNotificationPublisher.SUMMARY_NOTIFICATION_ID ||
        notificationId == ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID ||
        notificationId == ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID ||
        notificationId == ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID ||
        notificationId == ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID

internal fun isValidNotificationStateToken(token: String): Boolean =
    token.isNotBlank() &&
        token.length <= MAX_NOTIFICATION_STATE_TOKEN_LENGTH &&
        ':' !in token &&
        '|' !in token

internal val ALL_PARTICIPANT_NOTIFICATION_IDS: Set<Int> = setOf(
    ParticipantNotificationPublisher.SUMMARY_NOTIFICATION_ID,
    ParticipantNotificationPublisher.SEVEN_DAYS_BEFORE_NOTIFICATION_ID,
    ParticipantNotificationPublisher.ONE_DAY_BEFORE_NOTIFICATION_ID,
    ParticipantNotificationPublisher.DAILY_NOTIFICATION_ID,
    ParticipantNotificationPublisher.WEEKLY_NOTIFICATION_ID,
)

internal const val MAX_NOTIFICATION_STATE_TOKEN_LENGTH = 64
internal const val MALFORMED_RECOVERY_TOKEN = "malformed-recovery"
