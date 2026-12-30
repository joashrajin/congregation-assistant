package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.TemporalAdjusters
import java.util.UUID
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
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
import za.org.congregationassistant.ui.AttendanceGraphUiState
import za.org.congregationassistant.ui.ConnectedSurface
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.activeSurface
import za.org.congregationassistant.ui.screens.ATTENDANCE_DISCARD_TAG
import za.org.congregationassistant.ui.screens.ATTENDANCE_SAVE_TAG
import za.org.congregationassistant.ui.screens.ATTENDANCE_WEEK_TAG
import za.org.congregationassistant.ui.screens.MEMORIAL_OPEN_TAG
import za.org.congregationassistant.ui.screens.moreRowTag
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The real view model, connected through a fake server, on a publisher ("participant") phone with
 * Attendance open. When GET /me says the person is no longer an elder but still a hall attendant,
 * the elder's months and graphs leave the phone's memory at once and the attendant's list is read,
 * and the other way round. For both the page is under More. A count that was typed stays while
 * they look at another page, and goes with the access it was typed under. The Memorial is offered only
 * from the week it is held in. The answers have the shapes of
 * contracts/fixtures/mobile-attendance-entry-v1.json and mobile-attendance-graphs-v1.json.
 */
@RunWith(AndroidJUnit4::class)
class AttendanceAccessChangeTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)
    private val deviceId = "attendance-${UUID.randomUUID().toString().take(8)}"
    private val today: LocalDate = LocalDate.now(SITE_ZONE)
    private val monday: LocalDate = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))

    /** What GET /me and GET /attendance say of the person: an elder, or only a hall attendant. */
    @Volatile
    private var elder = true

    /** While not an elder. */
    @Volatile
    private var attendant = true

    /** The Memorial's day; next week at first. */
    @Volatile
    private var memorialDay: LocalDate = monday.plusWeeks(1)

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
    fun elderWhoStaysAttendant_losesTheMonthsAndGraphsAndGetsThemBackAsElder() {
        val viewModel = openAttendance()
        assertOnlyUnderMore()

        // The Memorial waits for its own week.
        val memorial = hasTestTag(MEMORIAL_OPEN_TAG)
        assertThrows(AssertionError::class.java) {
            composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(memorial)
        }
        memorialDay = monday
        instrumentation.runOnMainSync { viewModel.refreshAttendance() }
        waitFor("the week of the Memorial") {
            !viewModel.state.loading && viewModel.state.attendanceMonths.values.any { it.memorial?.date == monday.toString() }
        }
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(memorial)
        composeRule.onNodeWithTag(MEMORIAL_OPEN_TAG).assertIsEnabled()

        // A count typed and not saved is still there after another page and a reload.
        val online = hasSetTextAction() and hasText("Online")
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(online)
        composeRule.onAllNodes(online).onFirst().performTextInput("9")
        composeRule.runOnIdle { assertEquals(listOf("9"), viewModel.state.attendanceTyped.map { it.online }) }
        composeRule.onNode(hasText("Overview") and hasClickAction()).performClick()
        waitFor("the Overview") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS) }
        openAttendanceFromMore(viewModel)
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the reload") { !viewModel.state.loading }
        week("Total: 80")
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(hasTestTag(ATTENDANCE_SAVE_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_SAVE_TAG).assertIsEnabled()

        // The graph waits for it: discarding asks once more, and the week is as WordPress has it.
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(hasTestTag(ATTENDANCE_DISCARD_TAG))
        composeRule.onNodeWithTag(ATTENDANCE_DISCARD_TAG).performClick()
        composeRule.onNode(hasText("Keep editing") and hasClickAction()).performClick()
        assertEquals(1, viewModel.state.attendanceTyped.size)
        composeRule.onNodeWithTag(ATTENDANCE_DISCARD_TAG).performClick()
        composeRule.onNode(hasText("Discard") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertTrue(viewModel.state.attendanceTyped.isEmpty()) }
        week("Total: 71")
        composeRule.onNodeWithTag(ATTENDANCE_DISCARD_TAG).assertDoesNotExist()

        // Typed again, for the elder who stops being one below.
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(online)
        composeRule.onAllNodes(online).onFirst().performTextInput("8")
        composeRule.runOnIdle { assertEquals(1, viewModel.state.attendanceTyped.size) }
        instrumentation.runOnMainSync { viewModel.showAttendanceGraph(true) }
        waitFor("the graph") { viewModel.state.attendanceGraph.serviceYears.isNotEmpty() && !viewModel.state.attendanceGraph.loading }
        assertTrue(viewModel.state.attendanceMonths.values.any { month -> month.meetings.any { it.skipReason != null } })

        elder = false
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the attendant's list") {
            viewModel.state.profile?.attendanceEntry != null && viewModel.state.attendanceMonths.isNotEmpty() && !viewModel.state.loading
        }
        assertEquals(AppTab.ATTENDANCE, viewModel.state.tab)
        assertFalse(viewModel.state.attendanceGraphShown)
        assertEquals(AttendanceGraphUiState(), viewModel.state.attendanceGraph)
        assertTrue(viewModel.state.attendanceTyped.isEmpty())
        viewModel.state.attendanceMonths.values.forEach { month ->
            assertTrue(month.attendanceEntry != null && !month.graphs)
            assertTrue(month.meetings.all { it.skipReason == null && it.inPersonLocked })
        }
        week("In person was entered by someone else, so you cannot change it.")
        topOfWeek()
        composeRule.onNode(hasText("Graph") and hasClickAction()).assertDoesNotExist()
        assertOnlyUnderMore()

        elder = true
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the elder's months") {
            viewModel.state.profile?.canViewAttendance == true && viewModel.state.attendanceMonths.isNotEmpty() && !viewModel.state.loading
        }
        viewModel.state.attendanceMonths.values.forEach { month ->
            assertNull(month.attendanceEntry)
            assertTrue(month.graphs && month.meetings.none { it.inPersonLocked })
        }
        week("No meeting held")
        topOfWeek()
        composeRule.onNode(hasText("Graph") and hasClickAction()).assertExists()
        assertOnlyUnderMore()

        // Neither any more: the page goes, and so does its row of More.
        elder = false
        attendant = false
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("another page") { viewModel.state.tab != AppTab.ATTENDANCE && !viewModel.state.loading }
        assertTrue(viewModel.state.attendanceMonths.isEmpty())
        openMore(viewModel)
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.SETTINGS)).assertExists()
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.ATTENDANCE)).assertDoesNotExist()
        composeRule.onNode(hasText("Service") and hasClickAction()).assertExists()
    }

    /** The bar has no Attendance, on nobody's phone; the monthly report keeps its place there. */
    private fun assertOnlyUnderMore() {
        composeRule.onNode(hasText("Attendance") and hasClickAction()).assertDoesNotExist()
        composeRule.onNode(hasText("Service") and hasClickAction()).assertExists()
        composeRule.onNode(hasText("More") and hasClickAction()).assertExists()
    }

    private fun openMore(viewModel: AppViewModel) {
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More") { viewModel.state.activeSurface() == ConnectedSurface.More }
        composeRule.waitForIdle()
    }

    private fun openAttendanceFromMore(viewModel: AppViewModel) {
        openMore(viewModel)
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.ATTENDANCE)).performScrollTo().performClick()
        waitFor("the elder's months") {
            viewModel.state.tab == AppTab.ATTENDANCE && viewModel.state.attendanceMonths.isNotEmpty() && !viewModel.state.loading
        }
        composeRule.waitForIdle()
    }

    /** Scrolls the week's list to [text]. */
    private fun week(text: String) {
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToNode(hasText(text))
    }

    /** Back to the first line of the week's list, where Graph is: a line scrolled away is not in the tree. */
    private fun topOfWeek() {
        composeRule.onNodeWithTag(ATTENDANCE_WEEK_TAG).performScrollToIndex(0)
    }

    private fun openAttendance(): AppViewModel {
        composeRule.setContent {
            CongregationAssistantTheme {
                shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
            }
        }
        val store = ViewModelStore().also(stores::add)
        lateinit var viewModel: AppViewModel
        instrumentation.runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(context.applicationContext as Application)
            viewModel = ViewModelProvider(store, factory)[AppViewModel::class.java]
            shown = viewModel
        }
        viewModel.awaitConnectionRead()
        waitFor("the first load") {
            viewModel.state.session != null && !viewModel.state.loading && viewModel.connectedLoadFinished
        }
        // Its row of More opens it, and its button at the top goes back to More.
        repeat(2) {
            openAttendanceFromMore(viewModel)
            if (it == 0) {
                composeRule.onNodeWithContentDescription("Back to More").performClick()
                waitFor("More again") { viewModel.state.activeSurface() == ConnectedSurface.More }
            }
        }
        return viewModel
    }

    private fun waitFor(description: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $description", timeout)
        }
    }

    // ---- the fake server --------------------------------------------------------------------

    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        val uri = Uri.parse(request.url)
        val path = uri.path.orEmpty()
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") -> MobileHttpResponse(
                200,
                schedule(uri.getQueryParameter("from").orEmpty(), uri.getQueryParameter("to").orEmpty()),
            )
            path.endsWith("/attendance") -> MobileHttpResponse(
                200,
                month(uri.getQueryParameter("month")!!.toInt(), uri.getQueryParameter("year")!!.toInt()),
            )
            path.endsWith("/attendance/service-year") && elder -> MobileHttpResponse(200, serviceYear())
            else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
        }
    }

    private fun session(): MobileSession = MobileSession(
        server = "https://example.org/wp-json/clm-mobile/v1",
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
        .put("participant", JSONObject().put("participantId", "p-sam").put("displayName", "Sam Sound"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .put("canViewAttendance", elder)
        .put("canEditAttendance", elder)
        .apply { if (!elder && attendant) put("attendanceEntry", entryDays()) }
        .toString()

    private fun entryDays(): JSONObject = JSONObject().put("from", monday.minusWeeks(1).toString()).put("to", today.toString())

    /** This week's meeting with one count, and one that was not held, each in the month of its day. */
    private fun month(month: Int, year: Int): String {
        val meetings = listOf(
            meeting("midweek", monday).put("attendance", 71).put("inPersonAttendance", 71),
            meeting("weekend", monday).put("skipped", true).put("manualSkip", true)
                .put("skipReason", if (elder) "Hall maintenance" else JSONObject.NULL),
        )
        return JSONObject()
            .put("month", month)
            .put("year", year)
            .put("meetings", JSONArray(if (monday.monthValue == month && monday.year == year) meetings else emptyList<JSONObject>()))
            .put("graphs", elder)
            .put("split", true)
            .apply { if (elder) put("memorial", memorial(month, year)) else put("attendanceEntry", entryDays()) }
            .toString()
    }

    /** As plugins 0.1.323 to 0.1.326 name it: in every month, with its date only in its own. */
    private fun memorial(month: Int, year: Int): JSONObject = JSONObject()
        .put("year", year)
        .put("date", if (memorialDay.monthValue == month && memorialDay.year == year) memorialDay.toString() else JSONObject.NULL)

    private fun meeting(kind: String, date: LocalDate): JSONObject = JSONObject()
        .put("kind", kind)
        .put("weekStart", monday.toString())
        .put("date", date.toString())
        .put("attendance", JSONObject.NULL)
        .put("inPersonAttendance", JSONObject.NULL)
        .put("onlineAttendance", JSONObject.NULL)
        .put("skipped", false)
        .put("manualSkip", false)
        .put("skipReason", JSONObject.NULL)
        .put("automaticSkip", false)
        .put("automaticReason", JSONObject.NULL)
        .put("circuitVisit", false)
        .put("onlineExpected", true)
        .apply { if (!elder) put("inPersonLocked", true).put("onlineLocked", kind == "weekend") }

    private fun serviceYear(): String {
        val year = if (today.monthValue >= 9) today.year + 1 else today.year
        val none = JSONObject().put("meetings", 0).put("total", 0).put("average", JSONObject.NULL)
        val months = (0 until 12).map { index ->
            JSONObject()
                .put("month", (index + 8) % 12 + 1)
                .put("year", if (index < 4) year - 1 else year)
                .put("midweek", none)
                .put("weekend", none)
        }
        return JSONObject()
            .put("serviceYear", year)
            .put("currentServiceYear", year)
            .put("months", JSONArray(months))
            .put("averageAttendanceMonth", JSONObject().put("midweek", JSONObject.NULL).put("weekend", JSONObject.NULL))
            .toString()
    }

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
        val SCOPES = listOf("schedule:read", "assignments:self")
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L
    }
}
