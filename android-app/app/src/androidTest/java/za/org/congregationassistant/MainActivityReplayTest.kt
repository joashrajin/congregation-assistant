package za.org.congregationassistant

import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performScrollToNode
import androidx.lifecycle.ViewModelProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.util.UUID
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.OfflineSnapshotStore
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.notifications.ParticipantNotificationDeepLink
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppUiState
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.screens.CONNECT_LINK_OPENED_STATUS
import za.org.congregationassistant.ui.screens.PAIRING_SCREEN_LIST_TAG

/**
 * The real activity, opened with the intent its task first began with. After an update Android 17
 * starts that intent again by itself, from System UI and on a cleared task: a connect link or a
 * notification tapped weeks ago must not act as if it were tapped now. Every start here is on a
 * cleared task, so only who started it differs.
 */
@RunWith(AndroidJUnit4::class)
class MainActivityReplayTest {
    @get:Rule
    val composeRule = createEmptyComposeRule()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val deviceId = "replay-${UUID.randomUUID().toString().take(8)}"

    @Before
    fun setUp() {
        // Android's one-time notification dialog would cover the app.
        NotificationPromptStore(context).skipConnectionAsk()
    }

    @After
    fun tearDown() {
        OfflineSnapshotStore(context).clear()
        context.getSharedPreferences(NotificationPromptStore.PREFERENCES_NAME, Context.MODE_PRIVATE)
            .edit().clear().commit()
        ParticipantNotificationCoordinator(context).clearForDisconnect()
        CongregationMessageWorkScheduler.cancel(context)
        MobileApiProvider.clearInstrumentationInstance()
    }

    @Test
    fun connectLink_isAnsweredWhenTappedAndNotWhenAnUpdateHandsItBack() {
        installServer(connected = true)
        // Tapped on the congregation's connect page: the phone says that the link was not used.
        open(CONNECT_LINK, startedBy = BROWSER) { state -> assertTrue(state.connectLinkNotUsed) }
        // The same link handed back after an update: the app opens as it does from its icon.
        open(CONNECT_LINK, startedBy = SYSTEM_UI) { state ->
            assertFalse(state.connectLinkNotUsed)
            assertNotNull(state.session)
            assertEquals(AppTab.ASSIGNMENTS, state.tab)
        }
    }

    @Test
    fun connectLink_reviewComesBackAfterAnUpdateOnAPhoneNotYetConnected() {
        installServer(connected = false)
        open(CONNECT_LINK, startedBy = SYSTEM_UI) { state ->
            assertEquals(null, state.session)
            assertFalse(state.connectLinkNotUsed)
            // The pairing screen has the link again, and still waits for a tap.
            composeRule.onNodeWithTag(PAIRING_SCREEN_LIST_TAG)
                .performScrollToNode(hasText(CONNECT_LINK_OPENED_STATUS))
        }
    }

    @Test
    fun notification_opensItsPageWhenTappedAndNotWhenAnUpdateHandsItBack() {
        installServer(connected = true)
        open(ParticipantNotificationDeepLink.MESSAGES_URI, startedBy = context.packageName) { state ->
            assertEquals(AppTab.MESSAGES, state.tab)
        }
        open(ParticipantNotificationDeepLink.MESSAGES_URI, startedBy = SYSTEM_UI) { state ->
            assertEquals(AppTab.ASSIGNMENTS, state.tab)
        }
    }

    /** Opens the app with [data] as [startedBy] would, and hands [check] its state once it has settled. */
    private fun open(data: String, startedBy: String, check: (AppUiState) -> Unit) {
        val intent = Intent(context, MainActivity::class.java)
            .setAction(Intent.ACTION_VIEW)
            .setData(Uri.parse(data))
            .setFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK)
            .putExtra(Intent.EXTRA_REFERRER, Uri.parse("android-app://$startedBy"))
        // Not ActivityScenario: it loses an activity that takes the link out of its own intent.
        val activity = instrumentation.startActivitySync(intent) as MainActivity
        try {
            lateinit var viewModel: AppViewModel
            instrumentation.runOnMainSync { viewModel = ViewModelProvider(activity)[AppViewModel::class.java] }
            viewModel.awaitConnectionRead()
            composeRule.waitForIdle()
            check(viewModel.state)
        } finally {
            instrumentation.runOnMainSync(activity::finishAndRemoveTask)
            instrumentation.waitForIdleSync()
        }
    }

    private fun installServer(connected: Boolean) {
        val session = MobileSession(
            server = SERVER,
            deviceId = deviceId,
            mode = DeviceMode.PARTICIPANT,
            scopes = SCOPES,
            accessToken = "access-token",
            accessExpiresAt = "2099-01-01 00:15:00",
            refreshToken = "refresh-token",
            refreshExpiresAt = "2099-01-31 00:00:00",
        )
        val profile = JSONObject()
            .put("deviceId", deviceId)
            .put("mode", DeviceMode.PARTICIPANT.wireValue)
            .put("scopes", JSONArray(SCOPES))
            .put("participant", JSONObject().put("participantId", "p-ruth").put("displayName", "Ruth Reader"))
            .put("accessExpiresAt", "2099-01-01 00:15:00")
            .put("refreshExpiresAt", "2099-01-31 00:00:00")
            .toString()
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = FakeSessionStore(session.takeIf { connected }),
                keyManager = FakeSigningKey,
                transport = { request ->
                    if (Uri.parse(request.url).path.orEmpty().endsWith("/me")) {
                        MobileHttpResponse(200, profile)
                    } else {
                        // Not a 404: that would say that the site has no notice board, and close it.
                        MobileHttpResponse(500, """{"code":"internal_error","message":"Please try again."}""")
                    }
                },
            ),
        )
    }

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        val SCOPES = listOf("session:self", "schedule:read", "assignments:self")
        const val BROWSER = "com.android.chrome"
        const val SYSTEM_UI = "com.android.systemui"

        /** The app link that the congregation's connect page opens, with a made-up code. */
        val CONNECT_LINK = "congregation-assistant://connect?server=${Uri.encode(SERVER)}&code=${"a".repeat(43)}"
    }
}
