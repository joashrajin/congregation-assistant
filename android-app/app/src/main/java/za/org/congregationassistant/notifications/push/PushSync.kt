package za.org.congregationassistant.notifications.push

import android.app.KeyguardManager
import android.content.Context
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.delay
import kotlinx.coroutines.withTimeoutOrNull
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CredentialDeviceLockedException
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.PushSubscriptionInput
import za.org.congregationassistant.notifications.CongregationMessagePublisher
import za.org.congregationassistant.notifications.CongregationMessageStore
import za.org.congregationassistant.notifications.InboxNotificationPublisher
import za.org.congregationassistant.notifications.InboxNotificationStore
import za.org.congregationassistant.notifications.NotificationPermissionState
import za.org.congregationassistant.notifications.ParticipantNotificationContract
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.notifications.UnlockCatchUp

/** Keeps WordPress's copy of this phone's push address and choices the same as the phone's. */
internal object PushSync {
    const val UNIQUE_WORK_NAME = "push-registration-sync"
    private const val BACKOFF_SECONDS = 60L

    /**
     * Asked for after every connected load, when a notification switch or Android's
     * permission changes, and when Google gives a new address. Nothing is sent when
     * WordPress already has what this phone wants ([pushCheckDue]). [policy]: a change is
     * sent after a sync that is under way, which may have read the choices before it.
     */
    fun request(context: Context, policy: ExistingWorkPolicy = ExistingWorkPolicy.APPEND_OR_REPLACE) {
        WorkManager.getInstance(context.applicationContext).enqueueUniqueWork(
            UNIQUE_WORK_NAME,
            policy,
            OneTimeWorkRequestBuilder<PushSyncWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, BACKOFF_SECONDS, TimeUnit.SECONDS)
                .build(),
        )
    }

    /**
     * The person is back in the app: a channel or the permission may have been changed in
     * Android's settings, where the app hears nothing of it. A sync that waits reads what is
     * true when it runs, and one that runs looks again at its end, so coming back often asks
     * for nothing more.
     */
    fun requestOnReturn(context: Context) = request(context, ExistingWorkPolicy.KEEP)

    /**
     * The phone can be used again: asks for the sync that met the lock, if one did. Looks at
     * the lock itself: before Android 15 only signing shows it, and the sync would come straight
     * back here as owed, at every check of a locked phone.
     */
    fun requestIfOwed(context: Context) {
        if (context.getSystemService(KeyguardManager::class.java).isDeviceLocked) return
        if (PushStore(context).takeSyncOwed()) request(context)
    }

    /** The connection is gone: Google forgets the address, and so does the phone. */
    fun clear(context: Context) {
        val application = context.applicationContext
        WorkManager.getInstance(application).cancelUniqueWork(UNIQUE_WORK_NAME)
        forget(application, PushStore(application))
        PushNoticeCard(application, PushKind.MESSAGE).cancel()
        PushNoticeCard(application, PushKind.INBOX).cancel()
    }

    /** Gives the channel back to Google and forgets it. The running sync stays untouched. */
    fun forget(context: Context, store: PushStore) {
        store.registration()?.let { GooglePush.unregister(context, it.channel) }
        store.clear()
    }

    fun choices(context: Context, session: MobileSession): PushChoices {
        val ownAssignments = ParticipantNotificationContract.canReceiveReminders(session)
        val coordinator = ParticipantNotificationCoordinator(context)
        return pushChoices(
            messages = CongregationMessageStore(context).notificationsEnabled() &&
                CongregationMessagePublisher(context).canPost(),
            inbox = ownAssignments && InboxNotificationStore(context).notificationsEnabled() &&
                InboxNotificationPublisher(context).canPost(),
            reminders = if (ownAssignments) coordinator.currentSettings() else null,
            remindersCanShow = coordinator.permissionState() == NotificationPermissionState.GRANTED,
        )
    }
}

internal class PushSyncWorker(
    applicationContext: Context,
    parameters: WorkerParameters,
) : CoroutineWorker(applicationContext, parameters) {
    override suspend fun doWork(): Result = try {
        sync()
    } catch (error: CancellationException) {
        throw error
    } catch (_: CredentialDeviceLockedException) {
        // Before Android 15 the lock shows only when the phone signs: nothing was sent.
        waitForUnlock()
    } catch (error: ApiException) {
        // A site whose plugin has no push, or cannot use it: the 15-minute checks do the work.
        if (error.status in 400..499 && error.status != 429) Result.success() else retryOrStop()
    } catch (_: Exception) {
        retryOrStop()
    }

    /** The next connected load asks again, so a phone that cannot register does not keep trying. */
    private fun retryOrStop(): Result = if (runAttemptCount < MAX_RETRIES) Result.retry() else Result.success()

    /**
     * An administrator phone cannot sign while it is locked. The sync is left as owed rather
     * than tried again and again, which could end before the unlock and would hold back any
     * later sync: the unlock asks for it while this process lives, and the next message or
     * inbox check on the unlocked phone, or the app being opened, does otherwise.
     */
    private fun waitForUnlock(): Result {
        PushStore(applicationContext).setSyncOwed(true)
        UnlockCatchUp.arm(applicationContext)
        return Result.success()
    }

    private suspend fun sync(): Result {
        val api = MobileApiProvider.get(applicationContext)
        val store = PushStore(applicationContext)
        val session = api.currentSession()
        // Read after the session, which is what sets it: a process started behind the lock reads no session.
        if (api.isCredentialDeviceLocked()) return waitForUnlock()
        if (session == null) return Result.success()
        store.setSyncOwed(false)
        if (store.registration()?.let { it.deviceId != session.deviceId } == true) PushSync.forget(applicationContext, store)
        val enabled = store.enabled()
        val choices = PushSync.choices(applicationContext, session)
        if (!enabled || !choices.any || !GooglePush.available(applicationContext)) {
            if (store.registration() == null) return Result.success()
            api.deletePushSubscription()
            PushSync.forget(applicationContext, store)
            return askAgainIfChanged(store, session, enabled, choices)
        }
        if (!pushCheckDue(store.registration(), choices, System.currentTimeMillis())) return Result.success()

        val status = api.pushSubscriptionStatus()
        if (pushNeedsNewChannel(store.registration(), status)) {
            store.registration()?.let { GooglePush.unregister(applicationContext, it.channel) }
            store.startChannel(session.deviceId, status.vapidPublicKey, WebPushCrypto.newKeys())
        }
        val registration = withEndpoint(store) ?: return retryOrStop()
        val endpoint = checkNotNull(registration.endpoint)
        val fingerprint = pushFingerprint(endpoint, choices)
        if (!status.subscribed || registration.accepted != fingerprint) {
            api.savePushSubscription(
                PushSubscriptionInput(
                    endpoint = endpoint,
                    publicKey = registration.keys.publicKey,
                    auth = registration.keys.auth,
                    messages = choices.messages,
                    assignments = choices.assignments,
                    inbox = choices.inbox,
                    // An older plugin refuses a choice it does not know.
                    reports = choices.reports.takeIf { status.knowsReports },
                ),
            )
        }
        // Disconnected meanwhile: the store was cleared, and this answers for a channel it no longer has.
        store.recordAccepted(registration.channel, fingerprint, System.currentTimeMillis())
        return askAgainIfChanged(store, session, enabled, choices)
    }

    /** Something the person changed while this sync was sending: a return to the app asked for nothing then ([PushSync.requestOnReturn]). */
    private fun askAgainIfChanged(store: PushStore, session: MobileSession, enabled: Boolean, sent: PushChoices): Result {
        if (store.enabled() != enabled || PushSync.choices(applicationContext, session) != sent) PushSync.request(applicationContext)
        return Result.success()
    }

    /** The registration with its address, asking Google for one and waiting a little when it has none. */
    private suspend fun withEndpoint(store: PushStore): PushRegistration? {
        val registration = store.registration() ?: return null
        if (registration.endpoint != null) return registration
        GooglePush.register(applicationContext, registration.channel, registration.vapid)
        return withTimeoutOrNull(ENDPOINT_WAIT_MILLIS) {
            while (store.registration()?.endpoint == null) delay(ENDPOINT_POLL_MILLIS)
            store.registration()
        }?.takeIf { it.channel == registration.channel }
    }

    private companion object {
        const val MAX_RETRIES = 5
        const val ENDPOINT_WAIT_MILLIS = 20_000L
        const val ENDPOINT_POLL_MILLIS = 250L
    }
}
