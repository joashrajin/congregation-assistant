package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import android.os.SystemClock
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotDisplayed
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.IOException
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.temporal.TemporalAdjusters
import java.util.UUID
import java.util.concurrent.atomic.AtomicInteger
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.ConnectedSurface
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.TappedNotices
import za.org.congregationassistant.ui.activeSurface
import za.org.congregationassistant.ui.canSendMessages
import za.org.congregationassistant.ui.components.STARTUP_LOADING_TAG
import za.org.congregationassistant.ui.screens.moreRowTag
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * Verifies unified top-level destination and overlay state across Inbox, More,
 * People switcher tabs, offline saved-copy banners, and notification deep links.
 */
@RunWith(AndroidJUnit4::class)
class InboxNavigationSurfaceTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)

    private val deviceId = "inbox-surface-${UUID.randomUUID().toString().take(8)}"
    private val inboxRequests = AtomicInteger(0)

    @Volatile
    private var offline = false

    /** What GET /messages answers; null on a site without notices. */
    @Volatile
    private var notices: JSONObject? = null

    private val today: LocalDate = LocalDate.now(SITE_ZONE)
    private val thisMonday: LocalDate = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))

    @Before
    fun setUp() {
        NotificationPromptStore(context).skipConnectionAsk()
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = FakeSessionStore(session()),
                keyManager = FakeSigningKey,
                transport = { request ->
                    if (offline) throw IOException("No network connection")
                    respond(request)
                },
            ),
        )
    }

    @After
    fun tearDown() {
        offline = false
        instrumentation.runOnMainSync {
            shown = null
            stores.forEach(ViewModelStore::clear)
        }
        context.getSharedPreferences(NotificationPromptStore.PREFERENCES_NAME, Context.MODE_PRIVATE)
            .edit().clear().commit()
        ParticipantNotificationCoordinator(context).clearForDisconnect()
        CongregationMessageWorkScheduler.cancel(context)
        MobileApiProvider.clearInstrumentationInstance()
    }

    @Test
    fun openingInboxFromPeopleTabHidesPeopleSwitcherAndBottomBarAndRefreshesInbox() {
        showApp()
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)

        // Open People slot -> Directory, then switch to Emergency info via PeopleSwitcher.
        composeRule.onNode(hasText("People") and hasClickAction()).performClick()
        waitFor("Directory tab") { viewModel.state.tab == AppTab.DIRECTORY }
        composeRule.onNode(hasText("Emergency info") and hasClickAction()).performClick()
        waitFor("Emergency info tab") { viewModel.state.tab == AppTab.EMERGENCY }

        val requestsBeforeInbox = inboxRequests.get()
        composeRule.onNode(hasContentDescription("Inbox") and hasClickAction()).performClick()
        waitFor("Inbox surface") { viewModel.state.activeSurface() == ConnectedSurface.Inbox }

        // Inbox header is shown with Back and Refresh inbox; PeopleSwitcher and bottom bar are hidden.
        composeRule.onNodeWithText("Inbox", useUnmergedTree = true).assertIsDisplayed()
        composeRule.onNodeWithText("Midweek assignment updated").assertIsDisplayed()
        composeRule.onNodeWithTag(CONNECTED_HEADER_BACK_TAG).assertIsDisplayed()
        composeRule.onNode(hasText("People") and hasClickAction()).assertDoesNotExist()
        composeRule.onNode(hasText("More") and hasClickAction()).assertDoesNotExist()
        composeRule.onNode(hasText("Directory") and hasClickAction()).assertDoesNotExist()
        composeRule.onNode(hasText("Emergency info") and hasClickAction()).assertDoesNotExist()

        // Header refresh button exposes "Refresh inbox" and triggers refreshInbox. It is off while opening still loads.
        waitFor("the Inbox to finish loading") { !viewModel.state.inboxLoading }
        val beforeManualRefresh = inboxRequests.get()
        assertTrue(beforeManualRefresh > requestsBeforeInbox)
        val refreshButton = composeRule.onNode(hasContentDescription("Refresh inbox") and hasClickAction())
        refreshButton.assertIsDisplayed()
        refreshButton.performClick()
        waitFor("manual inbox refresh") { inboxRequests.get() > beforeManualRefresh && !viewModel.state.inboxLoading }

        // Header Back returns to Emergency info with PeopleSwitcher and bottom bar restored.
        composeRule.onNodeWithTag(CONNECTED_HEADER_BACK_TAG).performClick()
        waitFor("return to Emergency info") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.EMERGENCY)
        }
        composeRule.onNode(hasText("Directory") and hasClickAction()).assertIsDisplayed()
        composeRule.onNode(hasText("More") and hasClickAction()).assertIsDisplayed()
    }

    @Test
    fun openingInboxOfflineHidesSavedCopyBannerButKeepsGlobalOfflineBanner() {
        showApp()
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        assertEquals(AppTab.ASSIGNMENTS, viewModel.state.tab)

        // Go offline and recreate ViewModel so Overview loads from the saved copy with offline banner.
        offline = true
        val offlineVm = showNewViewModel()
        waitFor("offline saved copy banner on Overview") {
            offlineVm.state.savedOverviewAt != null &&
                offlineVm.state.offlineMessage != null &&
                composeRule.onAllNodesWithTag(SAVED_COPY_NOTICE_TAG).fetchSemanticsNodes().isNotEmpty()
        }
        val offlineMessage = requireNotNull(offlineVm.state.offlineMessage)
        composeRule.onNodeWithTag(SAVED_COPY_NOTICE_TAG).assertIsDisplayed()
        // One slim line in the middle, no wider than its words.
        val screen = composeRule.onRoot().getUnclippedBoundsInRoot()
        val note = composeRule.onNodeWithTag(SAVED_COPY_NOTICE_TAG).getUnclippedBoundsInRoot()
        assertEquals((screen.left + screen.right).value, (note.left + note.right).value, 2f)
        assertTrue(note.right - note.left < screen.right - screen.left - 40.dp)
        composeRule.onNode(hasText(offlineMessage) and hasAnyAncestor(hasTestTag(ABOVE_SCREEN_TAG))).assertIsDisplayed()

        // Open Inbox while offline: Saved copy banner disappears, global offline banner stays.
        composeRule.onNode(hasContentDescription("Inbox") and hasClickAction()).performClick()
        waitFor("Inbox surface while offline") { offlineVm.state.activeSurface() == ConnectedSurface.Inbox }
        composeRule.onNodeWithTag(SAVED_COPY_NOTICE_TAG).assertDoesNotExist()
        composeRule.onNode(hasText(offlineMessage) and hasAnyAncestor(hasTestTag(ABOVE_SCREEN_TAG))).assertIsDisplayed()
        composeRule.onNode(hasText("More") and hasClickAction()).assertDoesNotExist()

        // System Back returns to Overview and restores the Saved copy banner.
        Espresso.pressBack()
        waitFor("Overview after closing Inbox") {
            offlineVm.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS)
        }
        composeRule.onNodeWithTag(SAVED_COPY_NOTICE_TAG).assertIsDisplayed()

        // More leaves out what the saved copy does not have, and says so, in place of the banner:
        // also once that was dismissed.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More while offline") { offlineVm.state.activeSurface() == ConnectedSurface.More }
        val moreNote = hasText(MORE_OFFLINE_MESSAGE) and hasAnyAncestor(hasTestTag(ABOVE_SCREEN_TAG))
        composeRule.onNode(moreNote).assertIsDisplayed()
        composeRule.onNodeWithText(offlineMessage).assertDoesNotExist()
        instrumentation.runOnMainSync { offlineVm.dismissMessage() }
        composeRule.onNode(moreNote).assertIsDisplayed()

        // Connected again, nothing is missing.
        offline = false
        instrumentation.runOnMainSync { offlineVm.refresh() }
        waitFor("a load that got through") { !offlineVm.state.loading && !offlineVm.state.offline }
        composeRule.waitForIdle()
        composeRule.onNodeWithText(MORE_OFFLINE_MESSAGE).assertDoesNotExist()
    }

    @Test
    fun notificationDeepLinksAndInboxItemsDismissMoreScreenAndBackFromMoreTabRestoresMore() {
        showApp()
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)

        // Open More, then trigger openFieldService() deep link: MoreScreen is dismissed immediately.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More surface") { viewModel.state.activeSurface() == ConnectedSurface.More }
        instrumentation.runOnMainSync { viewModel.openFieldService() }
        waitFor("Field service from deep link") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.FIELD_SERVICE)
        }
        assertFalse(viewModel.state.moreOpen)

        // Open More again, then trigger openAssignmentOverview(): MoreScreen is dismissed immediately.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More surface before overview deep link") { viewModel.state.activeSurface() == ConnectedSurface.More }
        instrumentation.runOnMainSync { viewModel.openAssignmentOverview() }
        waitFor("Overview from deep link") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS)
        }
        assertFalse(viewModel.state.moreOpen)

        // Open More again, then trigger openInbox() deep link: Back closes Inbox to Overview, not More.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More surface before inbox deep link") { viewModel.state.activeSurface() == ConnectedSurface.More }
        instrumentation.runOnMainSync { viewModel.openInbox() }
        waitFor("Inbox from deep link") { viewModel.state.activeSurface() == ConnectedSurface.Inbox }
        assertFalse(viewModel.state.moreOpen)
        Espresso.pressBack()
        waitFor("Overview after deep-linked Inbox back") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS)
        }

        // Open Settings from MoreScreen, open Inbox, press Back twice -> Settings -> MoreScreen.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More list") { viewModel.state.activeSurface() == ConnectedSurface.More }
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.SETTINGS)).performScrollTo().performClick()
        waitFor("Settings from More") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.SETTINGS)
        }
        composeRule.onNode(hasContentDescription("Inbox") and hasClickAction()).performClick()
        waitFor("Inbox over Settings") { viewModel.state.activeSurface() == ConnectedSurface.Inbox }
        Espresso.pressBack()
        waitFor("Settings after first back") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.SETTINGS)
        }
        Espresso.pressBack()
        waitFor("MoreScreen after second back") {
            viewModel.state.activeSurface() == ConnectedSurface.More
        }

        // The bell is on More too, and an Inbox it opened there goes back to More, not to the screen under it.
        composeRule.onNode(hasContentDescription("Inbox") and hasClickAction()).performClick()
        waitFor("Inbox from the bell on More") { viewModel.state.activeSurface() == ConnectedSurface.Inbox }
        Espresso.pressBack()
        waitFor("MoreScreen after the bell's Inbox") {
            viewModel.state.activeSurface() == ConnectedSurface.More
        }

        // Tapping an Inbox notification targeting field_service leaves neither Inbox nor More open.
        instrumentation.runOnMainSync { viewModel.openInbox() }
        waitFor("Inbox with notifications") {
            viewModel.state.activeSurface() == ConnectedSurface.Inbox &&
                composeRule.onAllNodesWithText("December report reminder").fetchSemanticsNodes().isNotEmpty()
        }
        composeRule.onNode(hasText("December report reminder") and hasClickAction()).performClick()
        waitFor("Field service from Inbox item") {
            viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.FIELD_SERVICE)
        }
        assertFalse(viewModel.state.inboxOpen)
        assertFalse(viewModel.state.moreOpen)
    }

    @Test
    fun aTappedNoticeNotificationBringsTheNoticesOfAPhoneThatPostsThemIntoView() {
        notices = noticesJson("v-one", "Accounts report")
        showApp()
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        waitFor("the notices") { viewModel.state.canSendMessages() }

        // An ordinary visit opens on the form, also when it is read again.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More surface") { viewModel.state.activeSurface() == ConnectedSurface.More }
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.NOTICE_BOARD)).performScrollTo().performClick()
        waitFor("Notice board from More") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.MESSAGES) }
        instrumentation.runOnMainSync { viewModel.refreshMessages() }
        waitFor("the notices read again") { !viewModel.state.loading }
        composeRule.onNodeWithText("New notice").assertIsDisplayed()
        composeRule.onNodeWithText("Showing now").assertIsNotDisplayed()
        composeRule.onNode(hasText("Overview") and hasClickAction()).performClick()
        waitFor("the Overview") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS) }

        // A new notice goes out, and its notification is tapped: the read brings it, under the form.
        notices = noticesJson("v-two", "Letter from the branch", "Accounts report")
        instrumentation.runOnMainSync { viewModel.openMessages(SystemClock.elapsedRealtime()) }
        waitFor("the notices in view") {
            viewModel.state.messages?.messages?.size == 2 && viewModel.state.tappedNotices == TappedNotices.NONE
        }
        assertEquals(ConnectedSurface.Tab(AppTab.MESSAGES), viewModel.state.activeSurface())
        composeRule.onNodeWithText("Showing now").assertIsDisplayed().assertIsFocused()
        composeRule.onNodeWithText("Letter from the branch").assertIsDisplayed()

        // The next read is not asked for by a tap, and leaves the person where they went.
        composeRule.onNode(hasScrollAction()).performScrollToIndex(0)
        notices = noticesJson("v-three", "Letter from the branch")
        instrumentation.runOnMainSync { viewModel.refreshMessages() }
        waitFor("the notices read once more") { viewModel.state.messages?.messages?.size == 1 && !viewModel.state.loading }
        composeRule.waitForIdle()
        composeRule.onNodeWithText("New notice").assertIsDisplayed()
    }

    private fun showApp() {
        composeRule.setContent {
            CongregationAssistantTheme {
                shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
            }
        }
    }

    private fun showNewViewModel(): AppViewModel {
        val store = ViewModelStore().also(stores::add)
        lateinit var viewModel: AppViewModel
        instrumentation.runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(
                context.applicationContext as Application,
            )
            viewModel = ViewModelProvider(store, factory)[AppViewModel::class.java]
            shown = viewModel
        }
        viewModel.awaitConnectionRead()
        composeRule.waitForIdle()
        return viewModel
    }

    private fun waitForFirstLoad(viewModel: AppViewModel) {
        waitFor("first load to finish") {
            !viewModel.state.loading &&
                viewModel.state.ownAssignments != null &&
                viewModel.state.inbox != null &&
                composeRule.onAllNodesWithTag(STARTUP_LOADING_TAG).fetchSemanticsNodes().isEmpty()
        }
    }

    private fun waitFor(description: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $description", timeout)
        }
    }

    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        val path = Uri.parse(request.url).path.orEmpty()
        val uri = Uri.parse(request.url)
        val from = uri.getQueryParameter("from").orEmpty()
        val to = uri.getQueryParameter("to").orEmpty()
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") -> MobileHttpResponse(200, schedule(from, to))
            path.endsWith("/assignments") -> MobileHttpResponse(200, assignments(from, to))
            path.endsWith("/inbox") -> {
                inboxRequests.incrementAndGet()
                MobileHttpResponse(200, inboxJson())
            }
            path.contains("/inbox/") && path.endsWith("/read") -> MobileHttpResponse(200, inboxJson(unread = false))
            path.endsWith("/directory") -> MobileHttpResponse(200, """{"items":[]}""")
            path.endsWith("/emergency") -> MobileHttpResponse(200, """{"contacts":[]}""")
            path.endsWith("/messages/version") && notices != null ->
                MobileHttpResponse(200, JSONObject().put("version", notices?.getString("version")).toString())
            path.endsWith("/messages") && notices != null -> MobileHttpResponse(200, notices.toString())
            path.endsWith("/territories") -> MobileHttpResponse(200, """{"congregationName":"Westside Congregation","cards":[]}""")
            else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
        }
    }

    private fun session(): MobileSession = MobileSession(
        server = SERVER,
        deviceId = deviceId,
        mode = DeviceMode.PARTICIPANT,
        scopes = SCOPES,
        accessToken = "access-token",
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private fun profile(): String = JSONObject()
        .put("deviceId", deviceId)
        .put("mode", "participant")
        .put("scopes", JSONArray(SCOPES))
        .put("participant", JSONObject().put("participantId", "p-1").put("displayName", "Ruth Reader"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .toString()

    private fun schedule(from: String, to: String): String = JSONObject()
        .put("contractVersion", 2)
        .put("congregationName", "Westside Congregation")
        .put("from", from)
        .put("to", to)
        .put("today", today.toString())
        .put("timezone", SITE_ZONE.id)
        .put("canManagePublicTalks", false)
        .put("canExportPublicTalks", false)
        .put(
            "terminology",
            terminology(),
        )
        .put(
            "weeks",
            JSONArray(),
        )
        .toString()

    private fun assignments(from: String, to: String): String = JSONObject()
        .put("contractVersion", 2)
        .put("from", from)
        .put("to", to)
        .put("terminology", terminology())
        .put("assignments", JSONArray())
        .put("supportAssignments", JSONArray())
        .put("serviceAssignments", JSONArray())
        .put("publicTalkAssignments", JSONArray())
        .put(
            "overview",
            JSONObject()
                .put("contractVersion", 1)
                .put("generatedAt", ZonedDateTime.now(SITE_ZONE).toOffsetDateTime().toString())
                .put("timezone", SITE_ZONE.id)
                .put("from", from)
                .put("to", to)
                .put("today", today.toString())
                .put("weekStart", thisMonday.toString())
                .put("weekEnd", thisMonday.plusDays(6).toString())
                .put("revision", "b".repeat(64))
                .put(
                    "counts",
                    JSONObject()
                        .put("today", 0)
                        .put("restOfWeek", 0)
                        .put("thisWeek", 0)
                        .put("upcoming", 0)
                        .put("past", 0)
                        .put("cancelled", 0)
                        .put("total", 0),
                )
                .put("items", JSONArray()),
        )
        .toString()

    private fun terminology(): JSONObject = JSONObject()
        .put("midweekMeetingLabel", "Thursday meeting")
        .put("weekendMeetingLabel", "Sunday meeting")
        .put("publicTalkLabel", "Public talk")

    private fun inboxJson(unread: Boolean = true): String = JSONObject()
        .put("version", (if (unread) "a" else "c").repeat(64))
        .put(
            "items",
            JSONArray()
                .put(
                    JSONObject()
                        .put("id", "notif-1")
                        .put("kind", "assignment_assigned")
                        .put("category", "midweek_part")
                        .put("title", "Midweek assignment updated")
                        .put("body", "You have been assigned Bible Reading for Thursday 24 Dec.")
                        .put("targetTab", "assignments")
                        .put("createdAt", "2026-12-19T09:15:00Z")
                        .put("readAt", if (unread) JSONObject.NULL else "2026-12-19T09:20:00Z"),
                )
                .put(
                    JSONObject()
                        .put("id", "notif-2")
                        .put("kind", "report_submitted")
                        .put("category", "field_service_report")
                        .put("title", "December report reminder")
                        .put("body", "Please submit your monthly field service report before 5 Jan.")
                        .put("targetTab", "field_service")
                        .put("month", 12)
                        .put("year", 2026)
                        .put("createdAt", "2026-12-18T17:40:00Z")
                        .put("readAt", if (unread) JSONObject.NULL else "2026-12-18T18:00:00Z"),
                ),
        )
        .put("unreadCount", if (unread) 2 else 0)
        .toString()

    /** A Notice board this phone may post on, with a notice for each of [titles], newest first. */
    private fun noticesJson(version: String, vararg titles: String): JSONObject = JSONObject()
        .put("version", version.map { "%02x".format(it.code) }.joinToString("").padEnd(32, '0').take(32))
        .put("canSend", true)
        .put("groups", JSONArray())
        .put(
            "messages",
            JSONArray(
                titles.map { title ->
                    JSONObject()
                        .put("id", "notice-" + title.filter(Char::isLetter))
                        .put("title", title)
                        .put("body", "Please read this before the meeting.")
                        .put("authorName", "Sam Example")
                        .put("createdAt", "2026-12-19 08:00:00")
                        .put("expiresAt", "2099-01-10 08:00:00")
                        .put("mine", false)
                },
            ),
        )

    private companion object {
        const val SERVER = "https://congregation.example"
        const val WAIT_MILLIS = 15_000L
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        val SCOPES = listOf(
            "session:self",
            "schedule:read",
            "assignments:self",
            "participants:read",
            "emergency:read",
        )
    }
}
