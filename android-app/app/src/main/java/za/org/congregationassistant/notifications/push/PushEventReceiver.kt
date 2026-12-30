package za.org.congregationassistant.notifications.push

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.Build
import android.os.PowerManager
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.notifications.CongregationMessagePublisher
import za.org.congregationassistant.notifications.CongregationMessageStore
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.InboxNotificationPublisher
import za.org.congregationassistant.notifications.InboxNotificationStore
import za.org.congregationassistant.notifications.InboxNotificationWorkScheduler
import za.org.congregationassistant.notifications.NotificationPermissionState
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator

/**
 * Hears the push library inside this app (the receiver is not exported): a push address
 * from Google, and a push. A push says only which kind of notice it is; everything shown
 * is read from WordPress, or is a general card when that is not possible just now.
 */
internal class PushEventReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val application = context.applicationContext
        val channel = intent.getStringExtra(EXTRA_TOKEN) ?: return
        val action = intent.action
        val endpoint = intent.getStringExtra(EXTRA_ENDPOINT)
        val body = intent.getByteArrayExtra(EXTRA_BYTES_MESSAGE)
        val pendingResult = goAsync()
        scope.launch {
            try {
                when (action) {
                    ACTION_NEW_ENDPOINT -> saveEndpoint(application, channel, endpoint)
                    ACTION_MESSAGE -> if (body != null) receive(application, channel, body)
                }
            } catch (_: RuntimeException) {
                // Nothing to show or save now; the 15-minute checks still run.
            } finally {
                pendingResult.finish()
            }
        }
    }

    private fun saveEndpoint(context: Context, channel: String, endpoint: String?) {
        if (endpoint == null || !isGooglePushEndpoint(endpoint)) return
        // Google may change the address at any time: WordPress is told each time it does.
        if (PushStore(context).saveEndpoint(channel, endpoint)) PushSync.request(context)
    }

    /** A push for a kind this phone may not show any more asks for a sync, so that WordPress stops sending it. */
    private suspend fun receive(context: Context, channel: String, body: ByteArray) {
        val registration = PushStore(context).listeningOn(channel) ?: return
        when (val kind = PushKind.fromPayload(WebPushCrypto.decrypt(registration.keys, body))) {
            PushKind.MESSAGE -> {
                if (!CongregationMessageStore(context).notificationsEnabled() || !CongregationMessagePublisher(context).canPost()) {
                    return PushSync.request(context)
                }
                tell(context, kind) { cardShown -> CongregationMessageWorkScheduler.checkNow(context, cardShown) }
            }
            PushKind.INBOX -> {
                if (!InboxNotificationStore(context).notificationsEnabled() || !InboxNotificationPublisher(context).canPost()) {
                    return PushSync.request(context)
                }
                tell(context, kind) { cardShown -> InboxNotificationWorkScheduler.checkNow(context, cardShown) }
            }
            // The phone's own reminders decide the days, the hour and the words: this only wakes them.
            PushKind.ASSIGNMENT, PushKind.REPORT -> {
                val reminders = ParticipantNotificationCoordinator(context)
                if (reminders.permissionState() == NotificationPermissionState.GRANTED) reminders.refreshNow() else PushSync.request(context)
            }
            null -> Unit
        }
    }

    /**
     * Posts the general card when the check may have to wait, and asks for the check. While the
     * phone is in use the card is kept back when the site says that this phone has read
     * everything: the app may be open on it. With the screen off nothing waits for the network:
     * nobody is reading, and the phone may fall asleep before the answer comes.
     */
    private suspend fun tell(context: Context, kind: PushKind, check: (cardShown: Boolean) -> Unit) {
        val api = MobileApiProvider.get(context)
        val session = api.currentSession()
        val connectivity = context.getSystemService(ConnectivityManager::class.java)
        val online = connectivity.getNetworkCapabilities(connectivity.activeNetwork)
            ?.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET) == true
        val power = context.getSystemService(PowerManager::class.java)
        val cardFirst = pushShowsCardFirst(
            // Read after the session, which is what sets it.
            credentialsLocked = api.isCredentialDeviceLocked(),
            online = online,
            sleeping = power.isDeviceIdleMode,
            canRunAtOnce = Build.VERSION.SDK_INT >= Build.VERSION_CODES.S,
        )
        if (cardFirst && online && power.isInteractive && session != null && nothingNew(context, api, session, kind)) return
        check(cardFirst && PushNoticeCard(context, kind).post())
    }

    /**
     * The check's own unsigned question, so it works on a locked phone too, with little time:
     * Android ends a receiver that takes long, and the person is waiting for the card.
     */
    private suspend fun nothingNew(context: Context, api: MobileApiClient, session: MobileSession, kind: PushKind): Boolean {
        val answer = scope.async {
            when (kind) {
                // What the phone has read is looked up after the answer: the open app may be reading the news just now.
                PushKind.MESSAGE -> {
                    val remote = api.messagesVersion(session.server)
                    pushHasNothingNew(remote, CongregationMessageStore(context).lastVersion(session.deviceId))
                }
                PushKind.INBOX -> {
                    val store = InboxNotificationStore(context)
                    val token = store.versionToken(session.deviceId)
                    token != null && pushHasNothingNew(api.inboxVersion(session.server, token), store.lastVersion(session.deviceId))
                }
                PushKind.ASSIGNMENT, PushKind.REPORT -> false
            }
        }
        // Awaited, not run here: a request that hangs never holds the card back longer.
        val nothing = try {
            withTimeoutOrNull(VERSION_WAIT_MILLIS) { answer.await() } == true
        } catch (_: Exception) {
            false
        }
        answer.cancel()
        return nothing
    }

    internal companion object {
        const val ACTION_NEW_ENDPOINT = "org.unifiedpush.android.connector.NEW_ENDPOINT"
        const val ACTION_MESSAGE = "org.unifiedpush.android.connector.MESSAGE"
        const val EXTRA_TOKEN = "token"
        const val EXTRA_ENDPOINT = "endpoint"
        const val EXTRA_BYTES_MESSAGE = "bytesMessage"
        private const val VERSION_WAIT_MILLIS = 5_000L

        private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    }
}
