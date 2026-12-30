package za.org.congregationassistant.notifications

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import androidx.core.content.ContextCompat
import za.org.congregationassistant.notifications.push.PushSync

/**
 * Listens for one unlock at a time. [register] starts listening and returns how to stop;
 * the unlock it reports stops the listening and runs [onUnlock] once. Armed again while
 * it listens, it does nothing; armed after an unlock, it listens for the next one.
 */
internal class OneShotUnlockListener(
    private val register: (unlocked: () -> Unit) -> (() -> Unit),
    private val onUnlock: () -> Unit,
) {
    private var stop: (() -> Unit)? = null

    @Synchronized
    fun arm() {
        if (stop != null) return
        stop = register(::unlocked)
    }

    val armed: Boolean
        @Synchronized get() = stop != null

    private fun unlocked() {
        val stopListening = synchronized(this) {
            stop.also { stop = null }
        } ?: return
        stopListening()
        onUnlock()
    }
}

/**
 * Makes up for background checks that met a locked phone. An administrator phone's keys
 * work only while it is unlocked, so its inbox check, its report reminder and the sync of
 * its push address do nothing when they run behind the lock screen. Two things then bring
 * them back without waiting for the next planned check: opening the app (its load asks for
 * all of them), and, as a best effort, the unlock itself.
 *
 * Android does not start an app for an unlock, and a receiver in the manifest is not
 * sent [Intent.ACTION_USER_PRESENT]. So the check that was skipped registers a receiver
 * in its own process, which hears the unlock only if Android has kept that process alive
 * until then, and Android may hold the broadcast back while the process is cached. It
 * needs no permission and is removed after one unlock. When the unlock is not heard, the
 * app's next opening or the next planned check does the same.
 */
internal object UnlockCatchUp {
    /**
     * Android's lock screen sends the unlock broadcast, and it is not part of the system
     * process, so a receiver that is not exported would not be sent it. Exported is safe
     * here: Android lets no ordinary app send this protected broadcast, the receiver acts
     * on that one action only, and all it does is ask for checks that run at most once
     * and decide everything else themselves.
     */
    const val RECEIVER_FLAGS: Int = ContextCompat.RECEIVER_EXPORTED

    private var listener: OneShotUnlockListener? = null

    /** A check was skipped behind the lock screen: listen for the next unlock, once. */
    @Synchronized
    fun arm(context: Context) {
        val application = context.applicationContext
        val current = listener ?: OneShotUnlockListener(
            register = { unlocked -> listenForUnlock(application, unlocked) },
            onUnlock = { run(application) },
        ).also { listener = it }
        current.arm()
    }

    private fun listenForUnlock(application: Context, unlocked: () -> Unit): () -> Unit {
        val receiver = object : BroadcastReceiver() {
            override fun onReceive(received: Context, intent: Intent) {
                if (intent.action == Intent.ACTION_USER_PRESENT) unlocked()
            }
        }
        ContextCompat.registerReceiver(
            application,
            receiver,
            IntentFilter(Intent.ACTION_USER_PRESENT),
            RECEIVER_FLAGS,
        )
        return {
            // Already removed, or the process is ending: nothing is left to do.
            try {
                application.unregisterReceiver(receiver)
            } catch (_: IllegalArgumentException) {
            }
        }
    }

    /**
     * The phone is in use: one inbox check if one was skipped while it was locked, the
     * report reminder if its hours are open and a reminder day is not finished, and the sync
     * of the push address if one is owed. All only enqueue work, and the workers check
     * everything else themselves.
     */
    fun run(context: Context) {
        val application = context.applicationContext
        InboxNotificationWorkScheduler.catchUpAfterUnlock(application)
        MonthlyReportReminderWorkScheduler.enqueueCatchUpIfDue(application)
        PushSync.requestIfOwed(application)
    }
}
