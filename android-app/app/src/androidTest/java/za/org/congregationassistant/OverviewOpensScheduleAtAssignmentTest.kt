package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasStateDescription
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.temporal.TemporalAdjusters
import java.util.UUID
import kotlinx.coroutines.CompletableDeferred
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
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
import za.org.congregationassistant.ui.components.STARTUP_LOADING_TAG
import za.org.congregationassistant.ui.screens.ASSIGNMENTS_PULL_TO_REFRESH_TAG
import za.org.congregationassistant.ui.screens.COMING_UP_ALL_TAG
import za.org.congregationassistant.ui.screens.NEXT_PART_HEADING
import za.org.congregationassistant.ui.screens.SCHEDULE_HIGHLIGHT_TAG
import za.org.congregationassistant.ui.screens.SCHEDULE_PULL_TO_REFRESH_TAG
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The real app, connected through a fake server, with large text: tapping an assignment on
 * the Overview opens the schedule on that week, scrolled to the assignment and highlighted,
 * not at the top of the schedule.
 */
@RunWith(AndroidJUnit4::class)
class OverviewOpensScheduleAtAssignmentTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)

    // A new connection for each test, so no copy another test saved on this phone is shown.
    private val deviceId = "schedule-focus-${UUID.randomUUID().toString().take(8)}"

    /** While set, the fake server can't read the schedule. */
    @Volatile
    private var scheduleFailing = false

    /** Holds the schedule until the test lets it through, so a load can still be running. */
    @Volatile
    private var scheduleGate: CompletableDeferred<Unit>? = null

    // The congregation's dates: this week, and next week, which has the publisher's parts.
    private val today: LocalDate = LocalDate.now(SITE_ZONE)
    private val thisMonday: LocalDate = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
    private val nextMonday: LocalDate = thisMonday.plusWeeks(1)
    private val nextMeeting: LocalDate = nextMonday.plusDays(3)
    private val nextSunday: LocalDate = nextMonday.plusDays(6)

    @Before
    fun setUp() {
        // Android's one-time notification dialog would cover the app.
        NotificationPromptStore(context).skipConnectionAsk()
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = FakeSessionStore(session()),
                keyManager = FakeSigningKey,
                transport = { request ->
                    if (request.url.contains("/schedule?")) scheduleGate?.await()
                    respond(request)
                },
            ),
        )
    }

    /** The app with large text; [restoration] can then remove and restore it as a turned phone does. */
    private fun showApp(restoration: StateRestorationTester? = null) {
        val app: @Composable () -> Unit = {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = 2f)) {
                CongregationAssistantTheme {
                    shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
                }
            }
        }
        if (restoration != null) restoration.setContent(app) else composeRule.setContent(app)
    }

    @After
    fun tearDown() {
        scheduleGate?.complete(Unit)
        scheduleGate = null
        scheduleFailing = false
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
    fun largeText_anAssignmentOnTheOverviewOpensTheScheduleAtItHighlighted() {
        showApp()
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        assertEquals(AppTab.ASSIGNMENTS, viewModel.state.tab)

        // Next week's Congregation Bible Study reader: the last part of a long meeting.
        openFromOverview("Congregation Bible Study")
        waitForHighlight("Ruth Reader")
        assertEquals(AppTab.SCHEDULE, viewModel.state.tab)
        val part = composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG)
        part.assertTextContains("Reader")
        // TalkBack starts on it.
        part.assertIsFocused()
        assertWhollyInView(part)

        // Back on the Overview, a support role at next week's Sunday meeting opens at its row on the
        // week's support card.
        Espresso.pressBack()
        waitFor("the Overview") { viewModel.state.tab == AppTab.ASSIGNMENTS }
        scrollOverviewTo(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("See all").performClick()
        scrollOverviewTo(lastServiceMeeting())
        composeRule.onNode(lastServiceMeeting()).performClick()
        val place = openFromOverview("Platform")
        waitForHighlight("Platform")
        assertWhollyInView(composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG))
        assertEquals(AppTab.SCHEDULE, viewModel.state.tab)

        // The arrow says where it goes, and the Overview is as it was left: at the row that was
        // tapped, with all of its rows and the one that was opened.
        composeRule.onNodeWithContentDescription("Back to Overview").performClick()
        waitFor("the Overview again") { viewModel.state.tab == AppTab.ASSIGNMENTS }
        composeRule.waitForIdle()
        assertEquals(place.value, overviewRow("Platform").getUnclippedBoundsInRoot().top.value, 1f)
        scrollOverviewTo(lastServiceMeeting())
        composeRule.onNode(lastServiceMeeting()).assert(hasStateDescription("Open"))
        scrollOverviewTo(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("Show less")

        // Come to by its button in the bar, it starts at the top with the first rows.
        scrollOverviewTo(lastServiceMeeting())
        composeRule.onNode(hasText("Schedule") and hasClickAction()).performClick()
        waitFor("the schedule from the bar") { viewModel.state.tab == AppTab.SCHEDULE }
        composeRule.onNodeWithContentDescription("Back to Overview").assertDoesNotExist()
        composeRule.onNode(hasText("Overview") and hasClickAction()).performClick()
        waitFor("the Overview from the bar") { viewModel.state.tab == AppTab.ASSIGNMENTS }
        composeRule.onNodeWithText(NEXT_PART_HEADING, useUnmergedTree = true).assertIsDisplayed()
        scrollOverviewTo(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("See all")
    }

    @Test
    fun rotation_keepsARequestWhileTheScheduleLoadsAndPlacesAShownPartAgain() {
        val restoration = StateRestorationTester(composeRule)
        showApp(restoration)
        // The first load can't read the schedule, so there is no copy of it on the phone yet.
        scheduleFailing = true
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        assertNull(viewModel.state.schedule)
        instrumentation.runOnMainSync { viewModel.dismissMessage() }

        // A reload is still fetching it when they tap their part.
        scheduleFailing = false
        scrollOverviewTo(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).performClick()
        val gate = CompletableDeferred<Unit>().also { scheduleGate = it }
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the reload to start") { viewModel.state.loading }
        openFromOverview("Congregation Bible Study")
        waitFor("the schedule") { viewModel.state.tab == AppTab.SCHEDULE }
        composeRule.onNodeWithText("Loading schedule").assertExists()

        // The phone turns while it loads: the request survives, and once the schedule arrives
        // it opens at the part.
        restoration.emulateSavedInstanceStateRestore()
        gate.complete(Unit)
        waitForHighlight("Ruth Reader")
        assertWhollyInView(composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG))

        // It turns again while the part is highlighted: the part is placed for the new screen and
        // highlighted again, and TalkBack starts on it.
        restoration.emulateSavedInstanceStateRestore()
        waitForHighlight("Ruth Reader")
        val part = composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG)
        part.assertIsFocused()
        assertWhollyInView(part)

        // Once the highlight has ended the request is done: turning keeps the list where it is,
        // with nothing highlighted.
        waitFor("the highlight to end") {
            composeRule.onAllNodesWithTag(SCHEDULE_HIGHLIGHT_TAG).fetchSemanticsNodes().isEmpty()
        }
        restoration.emulateSavedInstanceStateRestore()
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG).assertDoesNotExist()
        // Her reader's part, not her Platform role on the week's support card just below it.
        assertWhollyInView(composeRule.onNode(hasText("Reader") and hasText("Ruth Reader")))
        assertEquals(AppTab.SCHEDULE, viewModel.state.tab)

        // After all those turns Back still goes to the Overview, with all of its rows as before.
        composeRule.onNodeWithContentDescription("Back to Overview").performClick()
        waitFor("the Overview") { viewModel.state.tab == AppTab.ASSIGNMENTS }
        scrollOverviewTo(hasTestTag(COMING_UP_ALL_TAG))
        composeRule.onNodeWithTag(COMING_UP_ALL_TAG).assertTextEquals("Show less")
    }

    private fun waitForFirstLoad(viewModel: AppViewModel) {
        waitFor("the first load") {
            viewModel.state.session != null && !viewModel.state.loading && viewModel.connectedLoadFinished
        }
        // A start-up mark that appeared stays for one turn of its arc after the load
        // (STARTUP_MIN_DISPLAY_MILLIS), and the Overview is drawn only once it has gone.
        waitFor("the start-up mark to go") {
            composeRule.onAllNodesWithTag(STARTUP_LOADING_TAG).fetchSemanticsNodes().isEmpty()
        }
    }

    private fun scrollOverviewTo(matcher: SemanticsMatcher) {
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(ASSIGNMENTS_PULL_TO_REFRESH_TAG)))
            .performScrollToNode(matcher)
    }

    private fun overviewRow(title: String) = composeRule.onNode(hasText(title) and hasClickAction())

    /** Taps the row, and gives the place on the screen where it was. */
    private fun openFromOverview(title: String): Dp {
        scrollOverviewTo(hasText(title))
        val place = overviewRow(title).getUnclippedBoundsInRoot().top
        overviewRow(title).performClick()
        return place
    }

    /** The row of the last meeting for field service, which only "See all" shows. */
    private fun lastServiceMeeting() = hasText("Group 6", substring = true) and hasClickAction()

    private fun waitForHighlight(text: String) {
        waitFor("$text to be highlighted") {
            composeRule.onAllNodes(hasTestTag(SCHEDULE_HIGHLIGHT_TAG) and hasText(text))
                .fetchSemanticsNodes().isNotEmpty()
        }
    }

    /** The node is on screen top to bottom, inside the schedule's list. */
    private fun assertWhollyInView(node: SemanticsNodeInteraction) {
        val list = composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG).getUnclippedBoundsInRoot()
        val bounds = node.getUnclippedBoundsInRoot()
        assertTrue("$bounds must start inside the schedule $list", bounds.top >= list.top)
        assertTrue("$bounds must end inside the schedule $list", bounds.bottom <= list.bottom)
    }

    private fun waitFor(description: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $description", timeout)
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

    /** The profile, the schedule and the publisher's assignments; any other request is an older plugin's 404. */
    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        val uri = Uri.parse(request.url)
        val path = uri.path.orEmpty()
        val from = uri.getQueryParameter("from").orEmpty()
        val to = uri.getQueryParameter("to").orEmpty()
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") && scheduleFailing ->
                MobileHttpResponse(500, """{"code":"internal_error","message":"Please try again."}""")
            path.endsWith("/schedule") -> MobileHttpResponse(200, schedule(from, to))
            path.endsWith("/assignments") -> MobileHttpResponse(200, assignments(from, to))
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
        .put("participant", JSONObject().put("participantId", PUBLISHER).put("displayName", "Ruth Reader"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .toString()

    private fun terminology(): JSONObject = JSONObject()
        .put("midweekMeetingLabel", "Thursday meeting")
        .put("weekendMeetingLabel", "Sunday meeting")
        .put("publicTalkLabel", "Public talk")

    private fun schedule(from: String, to: String): String = JSONObject()
        .put("contractVersion", 2)
        .put("congregationName", "Riverside Congregation")
        .put("from", from)
        .put("to", to)
        .put("today", today.toString())
        .put("timezone", SITE_ZONE.id)
        .put("canManagePublicTalks", false)
        .put("canExportPublicTalks", false)
        .put("terminology", terminology())
        .put(
            "weeks",
            JSONArray()
                .put(week("week-this", thisMonday, listOf(part("part-chairman-this", "treasures", "Chairman", Triple("chairman", "a-chairman-this", "Chris Chair"))), JSONArray()))
                .put(
                    week(
                        "week-next",
                        nextMonday,
                        listOf(
                            part("part-chairman", "treasures", "Chairman", Triple("chairman", "a-chairman", "Chris Chair")),
                            part("part-treasures", "treasures", "Treasures From God's Word", Triple("speaker", "a-treasures", "Sam Speaker")),
                            part("part-gems", "treasures", "Spiritual Gems", Triple("speaker", "a-gems", "Gary Gems")),
                            part("part-bible-reading", "treasures", "Bible Reading", Triple("student", "a-bible-reading", "Bongani Bible")),
                            part(
                                "part-starting",
                                "ministry",
                                "Starting a Conversation",
                                Triple("student", "a-starting", "Sipho Start"),
                                Triple("assistant", "a-starting-assistant", "Ayanda Assist"),
                            ),
                            part(
                                "part-following",
                                "ministry",
                                "Following Up",
                                Triple("student", "a-following", "Fikile Follow"),
                                Triple("assistant", "a-following-assistant", "Lerato Assist"),
                            ),
                            part(
                                "part-disciples",
                                "ministry",
                                "Making Disciples",
                                Triple("student", "a-disciples", "Mandla Make"),
                                Triple("assistant", "a-disciples-assistant", "Dineo Assist"),
                            ),
                            part("part-living", "living", "Local Needs", Triple("speaker", "a-living", "Lwazi Local")),
                            part(
                                "part-cbs",
                                "living",
                                "Congregation Bible Study",
                                Triple("conductor", "a-conductor", "Thabo Teach"),
                                Triple("reader", "a-reader", "Ruth Reader"),
                            ),
                        ),
                        JSONArray()
                            .put(support("s-sound", "sound", "Sound", "midweek", "Sizwe Sound"))
                            .put(support("s-attendant", "attendant", "Attendant", "both", "Andile Attend"))
                            .put(support("s-platform", "platform", "Platform", "weekend", "Ruth Reader")),
                    ),
                ),
        )
        .put("serviceAssignments", JSONArray())
        .put("publicTalks", JSONArray())
        .toString()

    private fun week(id: String, monday: LocalDate, parts: List<JSONObject>, support: JSONArray): JSONObject {
        val meeting = monday.plusDays(3).toString()
        val sunday = monday.plusDays(6).toString()
        return JSONObject()
            .put("id", id)
            .put("weekDate", meeting)
            .put("bibleReading", "Isaiah 1–2")
            .put("nominalMeetingDate", meeting)
            .put("meetingDate", meeting)
            .put("weekendDate", sunday)
            .put("sundayDate", sunday)
            .put("cancelled", false)
            .put("circuitVisit", false)
            .put("rescheduled", false)
            .put("scheduleMonth", meeting.take(7))
            .put("archived", false)
            .put("readOnly", true)
            .put("canEdit", false)
            .put("canClear", false)
            .put("actionReasonCode", JSONObject.NULL)
            .put("actionReason", JSONObject.NULL)
            .put("rowVersion", "a".repeat(64))
            .put("parts", JSONArray(parts))
            .put("supportAssignments", support)
    }

    /** A part and who holds each of its roles: (role, assignment id, name). */
    private fun part(id: String, section: String, title: String, vararg holders: Triple<String, String, String>): JSONObject {
        val assignments = holders.map { (role, assignmentId, name) ->
            JSONObject()
                .put("id", assignmentId)
                .put("role", role)
                .put("participantId", if (name == "Ruth Reader") PUBLISHER else "p-$assignmentId")
                .put("displayName", name)
        }
        return JSONObject()
            .put("id", id)
            .put("section", section)
            .put("partNumber", 1)
            .put("title", title)
            .put("duration", 5)
            .put("partType", id)
            .put("requiresAssistant", false)
            .put("delegated", false)
            .put("songNumber", JSONObject.NULL)
            .put("startTimeOverride", JSONObject.NULL)
            .put("assignments", JSONArray(assignments))
            .put(
                "assignmentSlots",
                JSONArray(
                    assignments.map { assignment ->
                        JSONObject()
                            .put("role", assignment.getString("role"))
                            .put("assignment", assignment)
                            .put("canChange", false)
                            .put("canClear", false)
                            .put("actionReasonCode", JSONObject.NULL)
                            .put("actionReason", JSONObject.NULL)
                    },
                ),
            )
    }

    private fun support(id: String, role: String, label: String, scope: String, name: String): JSONObject = JSONObject()
        .put("id", id)
        .put("role", role)
        .put("roleLabel", label)
        .put("meetingScope", scope)
        .put("participantId", if (name == "Ruth Reader") PUBLISHER else "p-$id")
        .put("displayName", name)

    /** Ruth's two assignments next week, with the Overview ids WordPress gives them. */
    private fun assignments(from: String, to: String): String {
        val weekEnd = thisMonday.plusDays(6)
        return JSONObject()
            .put("contractVersion", 2)
            .put("from", from)
            .put("to", to)
            .put("terminology", terminology())
            .put("assignments", JSONArray())
            .put("supportAssignments", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalkAssignments", JSONArray())
            // On the day of her second part, so the Overview has more rows than it shows at first.
            .put(
                "fieldServiceMeetings",
                JSONArray(
                    (1..6).map { number ->
                        JSONObject()
                            .put("key", "fsm-$number")
                            .put("date", nextSunday.toString())
                            .put("status", "scheduled")
                            .put("groupName", "Group $number")
                            .put("startTime", "09:3$number")
                            .put("locationLabel", "Kingdom Hall")
                            .put("conductorName", "Daniel Okafor")
                    },
                ),
            )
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
                    .put("weekEnd", weekEnd.toString())
                    .put("revision", "b".repeat(64))
                    .put(
                        "counts",
                        JSONObject()
                            .put("today", 0)
                            .put("restOfWeek", 0)
                            .put("thisWeek", 0)
                            .put("upcoming", 2)
                            .put("past", 0)
                            .put("cancelled", 0)
                            .put("total", 2),
                    )
                    .put(
                        "items",
                        JSONArray()
                            .put(overviewItem("meeting:a-reader", nextMeeting, "meeting_part", "Congregation Bible Study", "reader", "Reader", "Thursday meeting"))
                            .put(overviewItem("support:s-platform:weekend", nextSunday, "support", "Platform", "platform", "Platform", "Sunday meeting")),
                    ),
            )
            .toString()
    }

    private fun overviewItem(
        id: String,
        date: LocalDate,
        type: String,
        title: String,
        role: String,
        roleLabel: String,
        context: String,
    ): JSONObject = JSONObject()
        .put("id", id)
        .put("occurrenceDate", date.toString())
        .put("type", type)
        .put("title", title)
        .put("role", role)
        .put("roleLabel", roleLabel)
        .put("status", "active")
        .put("contextLabel", context)
        .put("rescheduled", false)
        .put("circuitVisit", false)
        .put("previousDate", JSONObject.NULL)
        .put("bucket", "upcoming")
        .put("revision", (if (type == "support") "d" else "c").repeat(64))

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        const val PUBLISHER = "p-ruth"
        val SCOPES = listOf("assignments:self", "schedule:read")
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L
    }
}
