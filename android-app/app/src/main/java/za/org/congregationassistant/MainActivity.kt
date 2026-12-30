package za.org.congregationassistant

import android.annotation.SuppressLint
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.os.SystemClock
import android.view.MotionEvent
import android.view.View
import android.view.ViewTreeObserver
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewmodel.compose.viewModel
import za.org.congregationassistant.data.PairingPayloadParser
import za.org.congregationassistant.notifications.ParticipantNotificationDeepLink
import za.org.congregationassistant.notifications.ParticipantNotificationDestination
import za.org.congregationassistant.notifications.ScheduleItemLink
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The connect link in a VIEW intent's data, or null for anything else. A
 * launch from Recents replays the intent the task started with, so a link that
 * was already handled then is ignored.
 */
internal fun connectLinkFrom(action: String?, data: String?, flags: Int = 0): String? {
    if (action != Intent.ACTION_VIEW || data.isNullOrBlank()) return null
    if (flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY != 0) return null
    val prefix = "${PairingPayloadParser.CONNECT_LINK_SCHEME}://${PairingPayloadParser.CONNECT_LINK_HOST}"
    if (!data.startsWith(prefix, ignoreCase = true)) return null
    val next = data.getOrNull(prefix.length)
    if (next != null && next != '?' && next != '/' && next != '#') return null
    return data
}

/**
 * The reminder destination in a notification tap intent, or null for anything else.
 * A launch from Recents replays the original intent, so history launches are ignored.
 */
internal fun notificationDestinationFrom(
    data: String?,
    flags: Int = 0,
): ParticipantNotificationDestination? {
    if (flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY != 0) return null
    return ParticipantNotificationDeepLink.parse(data)
}

/**
 * Whether Android opened the updated app with the intent its task first began with, which nobody
 * tapped now. Android 17 does this after an update, when the app was open or is opened from
 * Recents: System UI starts that intent on a cleared task, without the history flag that every
 * other launch from Recents has. The app's notifications and the connect page never ask for a
 * cleared task, so a tap on them does not look like this.
 */
internal fun isReplayedAfterUpdate(flags: Int, referrerHost: String?): Boolean =
    flags and Intent.FLAG_ACTIVITY_CLEAR_TASK != 0 && referrerHost == SYSTEM_UI_PACKAGE

private const val SYSTEM_UI_PACKAGE = "com.android.systemui"

@SuppressLint("InlinedApi")
internal fun isObscuredTouch(flags: Int, supportsPartialObscuring: Boolean): Boolean =
    flags and MotionEvent.FLAG_WINDOW_IS_OBSCURED != 0 ||
        supportsPartialObscuring &&
        flags and MotionEvent.FLAG_WINDOW_IS_PARTIALLY_OBSCURED != 0

class MainActivity : ComponentActivity() {
    private var lastObscuredTouchNoticeAt = 0L
    private var notificationDestination:
        ParticipantNotificationDestination? by mutableStateOf(null)
    /** What the notification is about, with a [ParticipantNotificationDestination.SCHEDULE]. */
    private var notificationScheduleItem: ScheduleItemLink? = null
    /** When [notificationDestination] was asked for, on the clock the loads are timed by. */
    private var notificationAskedAt = 0L
    /** A connect link waiting for the view model; it only shows the pairing review. */
    private var connectLink: String? by mutableStateOf(null)
    /** Whether Android handed [connectLink] back (a recreated activity, an updated app), rather than a new tap. */
    private var connectLinkRestored = false

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        // A recreated activity, or an app that was updated, still holds the
        // intent it was opened with; read notification deep links only on a
        // fresh start.
        val handedBack = savedInstanceState != null ||
            isReplayedAfterUpdate(intent?.flags ?: 0, referrer?.host)
        if (!handedBack) {
            notificationDestination = takeNotificationDestination(intent)
        }
        // A connect link is read on a recreation too. The pairing review keeps
        // its one-time code out of saved state, so after Android closed the app
        // in the background the review comes back only from the intent Android
        // hands back. A link already taken in this process was removed from the
        // intent, so a rotation does not read it twice.
        connectLink = takeConnectLink(intent)
        connectLinkRestored = handedBack
        // Screenshots and the recent-apps preview are allowed. setHideOverlayWindows
        // exists on Android 12+. On 10-11 the obscured-touch rejection in
        // dispatchTouchEvent remains the compensating control.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            window.setHideOverlayWindows(true)
        }
        if (Build.VERSION.SDK_INT >= 37) {
            setAllowCrossUidActivitySwitchFromBelow(false)
        }
        window.decorView.apply {
            filterTouchesWhenObscured = true
            importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS
            // Content-capture exclusion needs Android 11+. Autofill exclusion
            // above already applies on Android 10.
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                importantForContentCapture =
                    View.IMPORTANT_FOR_CONTENT_CAPTURE_NO_EXCLUDE_DESCENDANTS
            }
        }
        setContent {
            CongregationAssistantTheme {
                val appViewModel: AppViewModel = viewModel()
                val destination = notificationDestination
                LaunchedEffect(destination) {
                    if (destination != null) {
                        when (destination) {
                            ParticipantNotificationDestination.INBOX -> appViewModel.openInbox()
                            ParticipantNotificationDestination.MESSAGES -> appViewModel.openMessages(notificationAskedAt)
                            ParticipantNotificationDestination.FIELD_SERVICE -> appViewModel.openFieldService()
                            ParticipantNotificationDestination.SCHEDULE -> notificationScheduleItem?.let(appViewModel::openScheduleItem)
                            else -> appViewModel.openAssignmentOverview()
                        }
                        notificationDestination = null
                    }
                }
                val link = connectLink
                LaunchedEffect(link) {
                    if (link != null) {
                        appViewModel.receiveConnectLink(link, restored = connectLinkRestored)
                        connectLink = null
                        connectLinkRestored = false
                    }
                }
                CongregationAssistantApp(appViewModel)
            }
        }
        // Only a launch has Android's icon screen (Android 12 and later) to keep up; a recreated
        // activity draws at once.
        if (savedInstanceState == null && Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            holdFirstFrameWhileOpening(ViewModelProvider(this)[AppViewModel::class.java])
        }
    }

    /**
     * Keeps the app's first frame back while it reads the connection saved on the phone, so
     * Android's own start-up screen (the app's icon) stays up instead of an empty background. When
     * the read takes a while ([AppViewModel.openingRevealed], the same clock the app's start-up
     * view follows) the app draws anyway, and that view says what it is waiting for. The view
     * model is the one the app's content uses.
     */
    private fun holdFirstFrameWhileOpening(viewModel: AppViewModel) {
        val content = findViewById<View>(android.R.id.content)
        content.viewTreeObserver.addOnPreDrawListener(
            object : ViewTreeObserver.OnPreDrawListener {
                override fun onPreDraw(): Boolean {
                    val ready = !viewModel.state.connectionReading || viewModel.openingRevealed
                    if (ready) content.viewTreeObserver.removeOnPreDrawListener(this)
                    return ready
                }
            },
        )
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        takeNotificationDestination(intent)?.let { notificationDestination = it }
        takeConnectLink(intent)?.let {
            connectLink = it
            connectLinkRestored = false
        }
    }

    /**
     * The notification destination an intent carries, once. It is removed from
     * the intent so a configuration change cannot jump back to Overview.
     */
    private fun takeNotificationDestination(intent: Intent?): ParticipantNotificationDestination? {
        val destination = notificationDestinationFrom(intent?.dataString, intent?.flags ?: 0)
            ?: return null
        notificationScheduleItem = ParticipantNotificationDeepLink.scheduleItem(intent?.dataString)
        intent?.data = null
        notificationAskedAt = SystemClock.elapsedRealtime()
        return destination
    }

    /**
     * The connect link an outside VIEW intent carries, once. It is removed
     * from the intent so a later recreation cannot show it again.
     */
    private fun takeConnectLink(intent: Intent?): String? {
        val link = connectLinkFrom(intent?.action, intent?.dataString, intent?.flags ?: 0) ?: return null
        intent?.data = null
        return link
    }

    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        if (
            isObscuredTouch(
                flags = event.flags,
                supportsPartialObscuring = true,
            )
        ) {
            if (event.actionMasked == MotionEvent.ACTION_DOWN) {
                announceBlockedOverlayTouch()
            } else if (event.actionMasked != MotionEvent.ACTION_CANCEL) {
                // A fresh event without the obscured flags, which the decor view's
                // filterTouchesWhenObscured would otherwise drop as well.
                val cancel = MotionEvent.obtain(
                    event.downTime,
                    event.eventTime,
                    MotionEvent.ACTION_CANCEL,
                    event.x,
                    event.y,
                    0,
                )
                try {
                    super.dispatchTouchEvent(cancel)
                } finally {
                    cancel.recycle()
                }
            }
            return true
        }
        return super.dispatchTouchEvent(event)
    }

    @Suppress("DEPRECATION")
    private fun announceBlockedOverlayTouch() {
        val now = SystemClock.elapsedRealtime()
        if (now - lastObscuredTouchNoticeAt < OBSCURED_TOUCH_NOTICE_INTERVAL_MS) return
        lastObscuredTouchNoticeAt = now
        Toast.makeText(this, OBSCURED_TOUCH_MESSAGE, Toast.LENGTH_LONG).show()
        window.decorView.announceForAccessibility(OBSCURED_TOUCH_MESSAGE)
    }

    private companion object {
        const val OBSCURED_TOUCH_NOTICE_INTERVAL_MS = 2_000L
        const val OBSCURED_TOUCH_MESSAGE =
            "Touch blocked because another app is covering this screen. Close the overlay and try again."
    }
}
