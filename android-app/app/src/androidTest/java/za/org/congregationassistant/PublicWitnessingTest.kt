package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID
import java.util.concurrent.CopyOnWriteArrayList
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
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
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.screens.OVERVIEW_WITNESSING_SHIFT_TAG
import za.org.congregationassistant.ui.screens.SEE_ALL_SHIFTS_LABEL
import za.org.congregationassistant.ui.screens.WITNESSING_QUESTION_TAG
import za.org.congregationassistant.ui.screens.WITNESSING_SHIFT_TAG
import za.org.congregationassistant.ui.screens.friendlyDate
import za.org.congregationassistant.ui.screens.moreRowTag
import za.org.congregationassistant.ui.tabsFor
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The real view model, connected through a fake server that keeps the bookings: a publisher
 * approved for public witnessing books and cancels under More, and sees their shifts on the Overview.
 */
@RunWith(AndroidJUnit4::class)
class PublicWitnessingTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)
    private var fontScale by mutableFloatStateOf(1f)
    private val deviceId = "witnessing-${UUID.randomUUID().toString().take(8)}"
    private val today: LocalDate = LocalDate.now(SITE_ZONE)

    /** A shift the publisher can book, late to cancel, and one during their away dates. */
    private val soon = today.plusDays(1).toString()
    private val awayDay = today.plusDays(8).toString()
    private val booked = CopyOnWriteArrayList<String>()
    private val sent = CopyOnWriteArrayList<Pair<String, JSONObject>>()

    @Volatile private var approved = true

    @Volatile private var full = false

    @Before
    fun setUp() {
        NotificationPromptStore(context).skipConnectionAsk()
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = FakeSessionStore(session()),
                keyManager = FakeSigningKey,
                transport = { request -> respond(request) },
            ),
        )
    }

    @After
    fun tearDown() {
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
    fun aBookingShowsOnTheOverviewUntilItIsCancelledAfterAQuestion() {
        val viewModel = openPage()
        button("Book this shift", soon).performClick()
        waitFor("the booking") { viewModel.state.publicWitnessing?.bundle?.shifts?.any { it.booked } == true }
        waitFor("the Overview's list") { viewModel.state.ownAssignments?.witnessingShifts?.size == 1 }
        assertEquals(listOf("book"), sent.map { it.first })
        assertEquals(soon, sent.single().second.getString("date"))
        assertFalse(sent.single().second.has("awayConfirmed"))

        select(viewModel, AppTab.ASSIGNMENTS)
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(hasTestTag(OVERVIEW_WITNESSING_SHIFT_TAG))
        composeRule.onNodeWithTag(OVERVIEW_WITNESSING_SHIFT_TAG).assertIsDisplayed().performClick()
        composeRule.onNodeWithText("1 Rail Road").performScrollTo().assertIsDisplayed()
        // The page opened from the row goes back to the Overview.
        composeRule.onNodeWithText(SEE_ALL_SHIFTS_LABEL).performScrollTo().performClick()
        waitFor("the page") { viewModel.state.tab == AppTab.PUBLIC_WITNESSING }
        composeRule.onNodeWithTag(CONNECTED_HEADER_BACK_TAG).performClick()
        waitFor("the Overview") { viewModel.state.tab == AppTab.ASSIGNMENTS && !viewModel.state.moreOpen }

        composeRule.onNodeWithContentDescription("More").performClick()
        composeRule.onNode(hasTestTag(moreRowTag(MoreEntry.PUBLIC_WITNESSING)) and hasText("1 shift booked")).assertExists()
        openFromMore(viewModel)
        // Keeping the booking sends nothing.
        button("Cancel my booking", soon).performClick()
        composeRule.onNodeWithText("The Service Overseer and the Coordinator will be told", substring = true).assertIsDisplayed()
        composeRule.onNodeWithText("Keep my booking").performClick()
        composeRule.onNodeWithTag(WITNESSING_QUESTION_TAG).assertDoesNotExist()
        assertEquals(1, sent.size)

        button("Cancel my booking", soon).performClick()
        confirm("Cancel my booking")
        waitFor("the cancellation") { viewModel.state.ownAssignments?.witnessingShifts?.isEmpty() == true }
        assertEquals(listOf("book", "cancel"), sent.map { it.first })
        select(viewModel, AppTab.ASSIGNMENTS)
        composeRule.onAllNodesWithTag(OVERVIEW_WITNESSING_SHIFT_TAG).assertCountEquals(0)
    }

    @Test
    fun aShiftDuringAwayDatesIsBookedOnlyAfterAYes() {
        val viewModel = openPage()
        button("Book this shift", awayDay).performClick()
        composeRule.onNodeWithText("Book during your away dates?").assertIsDisplayed()
        composeRule.onNodeWithText("Don’t book").performClick()
        composeRule.onNodeWithTag(WITNESSING_QUESTION_TAG).assertDoesNotExist()
        assertTrue(sent.isEmpty())

        button("Book this shift", awayDay).performClick()
        confirm("Book anyway")
        waitFor("the booking") { viewModel.state.publicWitnessing?.bundle?.shifts?.any { it.booked } == true }
        assertTrue(sent.single().second.getBoolean("awayConfirmed"))
    }

    @Test
    fun aShiftFilledMeanwhileSaysSoAndTheListIsReadAgain() {
        val viewModel = openPage()
        full = true
        button("Book this shift", soon).performClick()
        waitFor("the refusal") { viewModel.state.error == FULL_MESSAGE }
        waitFor("the list as it is now") {
            viewModel.state.publicWitnessing?.let { !it.loading && it.bundle?.shifts?.none { shift -> shift.canBook } == true } == true
        }
        composeRule.onNodeWithText(FULL_MESSAGE).assertExists()
        assertTrue(booked.isEmpty())
    }

    @Test
    fun losingTheApprovalClosesThePageAndSaysWhy() {
        val viewModel = openPage()
        approved = false
        button("Book this shift", soon).performClick()
        waitForTheEnd(viewModel)

        // Approved again, and the approval ends while the page is only looked at: Refresh finds it out.
        approved = true
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the approval") { AppTab.PUBLIC_WITNESSING in viewModel.state.tabsFor(SCOPES) && !viewModel.state.loading }
        openFromMore(viewModel)
        composeRule.onAllNodesWithText(COMPANION, substring = true).onFirst().assertExists()
        approved = false
        composeRule.onNodeWithContentDescription(refreshDescription(AppTab.PUBLIC_WITNESSING)).performClick()
        waitForTheEnd(viewModel)
    }

    /** The page, the names on it and its place under More are gone, and the app says why. */
    private fun waitForTheEnd(viewModel: AppViewModel) {
        waitFor("the page to end") { viewModel.state.tab != AppTab.PUBLIC_WITNESSING }
        assertEquals(NOT_APPROVED_MESSAGE, viewModel.state.error)
        assertNull(viewModel.state.publicWitnessing)
        assertFalse(AppTab.PUBLIC_WITNESSING in viewModel.state.tabsFor(SCOPES))
        composeRule.onAllNodesWithText(COMPANION, substring = true).assertCountEquals(0)
    }

    @Test
    fun largeText_theButtonsAndTheQuestionStayReachable() {
        fontScale = 2f
        val viewModel = openPage()
        button("Book this shift", awayDay).performClick()
        composeRule.onNodeWithText("Book anyway").assertIsDisplayed()
        composeRule.onNodeWithText("Don’t book").assertIsDisplayed().performClick()
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(hasText("My shifts"))
        composeRule.onNodeWithText("My shifts").performClick()
        composeRule.onNodeWithText("You have not booked a shift.").assertIsDisplayed()
        composeRule.onAllNodesWithTag(WITNESSING_SHIFT_TAG).assertCountEquals(0)
        assertNull(viewModel.state.publicWitnessing?.question)
    }

    /** The button of the shift on [date], scrolled into view. */
    private fun button(label: String, date: String): SemanticsNodeInteraction {
        val named = hasContentDescription("$label: $LOCATION, ${friendlyDate(date)}", substring = true)
        composeRule.onNode(hasScrollToNodeAction()).performScrollToNode(named)
        return composeRule.onNode(named).assertIsDisplayed()
    }

    private fun confirm(label: String) {
        composeRule.onNode(
            hasText(label) and hasAnyAncestor(hasTestTag(WITNESSING_QUESTION_TAG)),
        ).performClick()
    }

    /** The publisher's phone with the page opened from More. */
    private fun openPage(): AppViewModel {
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale)) {
                CongregationAssistantTheme {
                    shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
                }
            }
        }
        val viewModel = showNewViewModel()
        waitFor("the first load") {
            viewModel.state.session != null && !viewModel.state.loading && viewModel.connectedLoadFinished
        }
        composeRule.onAllNodesWithTag(OVERVIEW_WITNESSING_SHIFT_TAG).assertCountEquals(0)
        // Under More; the other screens keep their places in the bar.
        composeRule.onNodeWithContentDescription("Field service").assertExists()
        openFromMore(viewModel)
        return viewModel
    }

    private fun openFromMore(viewModel: AppViewModel) {
        composeRule.onNodeWithContentDescription("More").performClick()
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.PUBLIC_WITNESSING)).performScrollTo().performClick()
        waitFor("the page") { viewModel.state.tab == AppTab.PUBLIC_WITNESSING }
        waitForList(viewModel)
    }

    private fun waitForList(viewModel: AppViewModel) =
        waitFor("the shifts") { viewModel.state.publicWitnessing?.let { it.bundle != null && !it.loading } == true }

    private fun select(viewModel: AppViewModel, tab: AppTab) {
        instrumentation.runOnMainSync { viewModel.selectTab(tab) }
        composeRule.waitForIdle()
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

    private fun waitFor(description: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $description", timeout)
        }
    }

    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        val uri = Uri.parse(request.url)
        val path = uri.path.orEmpty()
        val from = uri.getQueryParameter("from").orEmpty()
        val to = uri.getQueryParameter("to").orEmpty()
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") -> MobileHttpResponse(200, schedule(from, to))
            path.endsWith("/assignments") -> MobileHttpResponse(200, assignments(from, to))
            "/public-witnessing" !in path -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
            !approved -> refusal(403, "clm_public_witnessing_not_approved", NOT_APPROVED_MESSAGE)
            request.method == "GET" -> MobileHttpResponse(
                200,
                JSONObject().put("today", today.toString()).put("lateNoticeHours", 48)
                    .put("shifts", JSONArray(listOf(shift(soon), shift(awayDay)))).toString(),
            )
            else -> change(path.substringAfterLast('/'), JSONObject(String(request.body, Charsets.UTF_8)))
        }
    }

    private fun change(action: String, body: JSONObject): MobileHttpResponse {
        if (full) return refusal(409, "clm_public_witnessing_full", FULL_MESSAGE)
        sent += action to body
        val date = body.getString("date")
        if (action == "book") booked += date else booked -= date
        return MobileHttpResponse(200, JSONObject().put("shift", shift(date)).toString())
    }

    private fun refusal(status: Int, code: String, message: String) = MobileHttpResponse(
        status,
        JSONObject().put("code", code).put("message", message).put("data", JSONObject().put("status", status)).toString(),
    )

    private fun shift(date: String): JSONObject {
        val mine = date in booked
        return ownShift(date)
            .put("locationNotes", JSONObject.NULL)
            .put("shiftNotes", "Bring the banner.")
            .put("groupName", JSONObject.NULL)
            .put("freePlaces", if (full) 0 else if (mine) 1 else 2)
            .put("booked", mine)
            .put("names", JSONArray(listOf(COMPANION)))
            .put("overlapsOwn", false)
            .put("canBook", !mine && !full)
            .put("canCancel", mine)
            .put("lateToCancel", mine && date == soon)
    }

    private fun ownShift(date: String): JSONObject = JSONObject()
        .put("shiftId", "shift-1")
        .put("date", date)
        .put("startTime", "09:30")
        .put("endTime", "11:00")
        .put("locationName", LOCATION)
        .put("locationAddress", "1 Rail Road")
        .put("away", date == awayDay)

    private fun assignments(from: String, to: String): String = JSONObject()
        .put("contractVersion", 2)
        .put("from", from)
        .put("to", to)
        .put("assignments", JSONArray())
        .put("witnessingShifts", JSONArray(booked.map(::ownShift)))
        .toString()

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
        .put("participant", JSONObject().put("participantId", "p-ruth").put("displayName", "Ruth Moyo"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .put("publicWitnessing", approved)
        .toString()

    private fun schedule(from: String, to: String): String = JSONObject()
        .put("contractVersion", 2)
        .put("congregationName", "Riverside Congregation")
        .put("from", from)
        .put("to", to)
        .put("today", today.toString())
        .put("timezone", SITE_ZONE.id)
        .put(
            "terminology",
            JSONObject()
                .put("midweekMeetingLabel", "Thursday meeting")
                .put("weekendMeetingLabel", "Sunday meeting")
                .put("publicTalkLabel", "Public talk"),
        )
        .put("weeks", JSONArray())
        .toString()

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        const val LOCATION = "Station Square"
        const val COMPANION = "Daniel Osei"
        const val FULL_MESSAGE = "This shift is full. Someone else took the last place."
        const val NOT_APPROVED_MESSAGE = "You are not approved for public witnessing. Ask the Service Overseer."
        val SCOPES = listOf("assignments:self", "schedule:read")
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L
    }
}
