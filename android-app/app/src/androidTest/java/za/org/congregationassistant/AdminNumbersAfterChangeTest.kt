package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.IOException
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.YearMonth
import java.time.ZoneId
import java.time.temporal.TemporalAdjusters
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicInteger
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
import za.org.congregationassistant.data.AttendanceMeetingInput
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceSecurityPolicy
import za.org.congregationassistant.data.DeviceSecurityPolicyProvider
import za.org.congregationassistant.data.HallDutyChoice
import za.org.congregationassistant.data.HallDutyWeekChange
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.ui.AdminNeedKind
import za.org.congregationassistant.ui.AdminOverviewRead
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.ConnectedSurface
import za.org.congregationassistant.ui.MoreEntry
import za.org.congregationassistant.ui.activeSurface
import za.org.congregationassistant.ui.components.STARTUP_LOADING_TAG
import za.org.congregationassistant.ui.screens.CHANGE_OVERSEER_DIALOG_TAG
import za.org.congregationassistant.ui.screens.adminNeedTag
import za.org.congregationassistant.ui.screens.moreRowTag
import za.org.congregationassistant.ui.screens.requestChangeOverseerTag
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * What an administrator's More and Overview say of something that was changed on this phone, while a
 * longer load is under way or when the read that follows the change fails: nothing that is out of
 * date. And what More reads again as it opens.
 */
@RunWith(AndroidJUnit4::class)
class AdminNumbersAfterChangeTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)

    private val deviceId = "after-change-${UUID.randomUUID().toString().take(8)}"

    private val today: LocalDate = LocalDate.now(SITE_ZONE)
    private val thisMonday: LocalDate = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))

    /** Last week's weekend meeting, which has no attendance yet. */
    private val meeting: LocalDate = thisMonday.minusDays(1)
    private val meetingWeek: LocalDate = meeting.minusDays(6)
    private val nextMonth: LocalDate = today.plusMonths(1)

    private val overviewRequests = AtomicInteger(0)
    private val hallRequests = AtomicInteger(0)

    /** While set, GET /overview/admin or GET /hall-duties has no answer. */
    @Volatile
    private var overviewOffline = false

    @Volatile
    private var hallOffline = false

    @Volatile
    private var attendance: Int? = null

    /** The group that cleans this week, as WordPress has it. */
    @Volatile
    private var cleaning = 1

    /** What the schedule and GET /messages hold for a test that needs them, as WordPress has it. */
    @Volatile
    private var scheduleParts: Map<String, Any> = emptyMap()

    @Volatile
    private var notices: JSONObject? = null

    /** By the last part of their path: requests that have no answer, or whose answer waits. */
    private val offline: MutableSet<String> = ConcurrentHashMap.newKeySet()
    private val held = ConcurrentHashMap<String, CountDownLatch>()
    private val asked = ConcurrentHashMap<String, AtomicInteger>()

    /** The schedules that are on their way back, with what WordPress had at that moment. */
    private val answered = AtomicInteger(0)

    private var scopes = SCOPES

    @Before
    fun setUp() {
        NotificationPromptStore(context).skipConnectionAsk()
        DeviceSecurityPolicyProvider.installInstrumentationPolicy(
            object : DeviceSecurityPolicy {
                override fun isDeviceSecure() = true
            },
        )
        connect()
    }

    /** The phone's connection, with what WordPress lets it do. */
    private fun connect(vararg more: String) {
        scopes = SCOPES + more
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
        held.keys.forEach(::release)
        instrumentation.runOnMainSync {
            shown = null
            stores.forEach(ViewModelStore::clear)
        }
        context.getSharedPreferences(NotificationPromptStore.PREFERENCES_NAME, Context.MODE_PRIVATE)
            .edit().clear().commit()
        ParticipantNotificationCoordinator(context).clearForDisconnect()
        CongregationMessageWorkScheduler.cancel(context)
        MobileApiProvider.clearInstrumentationInstance()
        DeviceSecurityPolicyProvider.clearInstrumentationPolicy()
    }

    @Test
    fun attendanceSavedHere_isNoLongerToEnterThoughTheNumbersCouldNotBeReadAgain() {
        connect("field-service:read")
        val viewModel = showApp()
        waitFor("the numbers") { viewModel.state.adminOverview.read == AdminOverviewRead.ANSWERED }
        assertTrue(isShown(ATTENDANCE_NEED))

        // "Reports missing" opens the reports at the ones that are missing, and the arrow goes back.
        composeRule.onNodeWithTag(adminNeedTag(AdminNeedKind.REPORTS_MISSING)).performScrollTo().performClick()
        waitFor("the missing reports") {
            viewModel.state.tab == AppTab.FIELD_SERVICE &&
                composeRule.onAllNodes(hasText("Missing (1)") and isSelected()).fetchSemanticsNodes().isNotEmpty()
        }
        assertFalse(isShown("Rita Reported"))
        composeRule.onNodeWithContentDescription("Back to Overview").performClick()
        waitFor("the Overview again") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS) }
        // By their own button the reports open with everybody.
        composeRule.onNode(hasContentDescription("Field service") and hasClickAction()).performClick()
        waitFor("everybody's reports") {
            composeRule.onAllNodes(hasText("All (2)") and isSelected()).fetchSemanticsNodes().isNotEmpty()
        }
        openOverview(viewModel)

        // From More, where it is to enter, to the page, where it is saved.
        openMore(viewModel)
        assertEquals(listOf("Attendance", "To enter"), row(MoreEntry.ATTENDANCE))
        composeRule.onNodeWithTag(moreRowTag(MoreEntry.ATTENDANCE)).performScrollTo().performClick()
        waitFor("the attendance") {
            viewModel.state.tab == AppTab.ATTENDANCE && !viewModel.state.loading && viewModel.state.attendanceMonths.isNotEmpty()
        }
        overviewOffline = true
        val asked = overviewRequests.get()
        instrumentation.runOnMainSync { viewModel.selectAttendanceWeek(meetingWeek) }
        waitFor("the meeting's month") { !viewModel.state.loading }
        instrumentation.runOnMainSync {
            viewModel.saveAttendance(listOf(AttendanceMeetingInput("weekend", meetingWeek.toString(), 84, skipped = false, skipReason = "")))
        }
        waitFor("the attendance to be saved") { attendance == 84 && !viewModel.state.attendanceSaving }
        waitFor("the read that follows to fail") {
            overviewRequests.get() > asked && viewModel.state.adminOverview.read == AdminOverviewRead.FAILED
        }

        // Neither page goes on asking for it, and More has asked again.
        val askedAfterSave = overviewRequests.get()
        openMore(viewModel)
        waitFor("More to ask again") { overviewRequests.get() > askedAfterSave }
        composeRule.waitForIdle()
        assertEquals(listOf("Attendance"), row(MoreEntry.ATTENDANCE))
        openOverview(viewModel)
        assertFalse(isShown(ATTENDANCE_NEED))
        assertTrue(isShown("Some numbers could not be loaded."))

        // With an answer More says what WordPress has now: this week's meeting has none either.
        overviewOffline = false
        openMore(viewModel)
        waitFor("the numbers read again") { viewModel.state.adminOverview.read == AdminOverviewRead.ANSWERED }
        composeRule.waitForIdle()
        assertEquals(listOf("Attendance", "To enter"), row(MoreEntry.ATTENDANCE))
    }

    @Test
    fun whileTheFirstLoadGoesOn_theOverviewIsStillCheckingAndAMonthAskedForIsReadAsItEnds() {
        connect("field-service:read", "territories:manage")
        hold("territory-requests")
        hold("territory-servant")
        hold("field-service")
        val viewModel = openApp()

        // The meetings are here and the Overview shows, while the card requests and the reports are not.
        waitFor("the first answers") {
            viewModel.state.schedule != null &&
                composeRule.onAllNodesWithTag(STARTUP_LOADING_TAG).fetchSemanticsNodes().isEmpty()
        }
        waitFor("all that the load asks for to be sent") { asked("field-service") == 1 && asked("territory-servant") == 1 }
        composeRule.waitForIdle()
        assertTrue(viewModel.state.loading)
        assertTrue(isShown("Checking what needs you…"))
        assertFalse(isShown("Some numbers could not be loaded."))
        assertFalse(isShown("Nothing waiting"))
        // Nothing may be changed until the load has said what this phone may do.
        assertFalse(viewModel.state.adminDataFresh)

        // The reports of the month before last are asked for meanwhile.
        val due = YearMonth.from(today).minusMonths(1)
        val picked = due.minusMonths(1)
        instrumentation.runOnMainSync {
            viewModel.selectTab(AppTab.FIELD_SERVICE)
            viewModel.selectFieldServicePeriod(picked.year, picked.monthValue)
        }
        assertEquals(1, asked("field-service"))
        listOf("territory-requests", "territory-servant", "field-service").forEach(::release)
        waitFor("the load to end") { !viewModel.state.loading }
        waitFor("the month asked for") { viewModel.state.fieldService != null && !viewModel.state.fieldServiceLoading }
        assertEquals(2, asked("field-service"))
        assertEquals(picked.year to picked.monthValue, viewModel.state.fieldServiceYear to viewModel.state.fieldServiceMonthValue)
        composeRule.waitForIdle()
        assertFalse(isShown("Reports unavailable"))
    }

    @Test
    fun missingReportsOpenedDuringARefresh_showWhatThatRefreshBrings() {
        connect("field-service:read")
        val viewModel = showApp()
        waitFor("the numbers") { viewModel.state.adminOverview.read == AdminOverviewRead.ANSWERED }
        val before = requireNotNull(viewModel.state.fieldService)
        val askedBefore = asked("field-service")

        // The same month is opened from the Overview while a refresh is reading it again.
        hold("field-service")
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the refresh to ask for the reports") { asked("field-service") == askedBefore + 1 }
        composeRule.onNodeWithTag(adminNeedTag(AdminNeedKind.REPORTS_MISSING)).performScrollTo().performClick()
        waitFor("the reports") { viewModel.state.tab == AppTab.FIELD_SERVICE }
        release("field-service")
        waitFor("the refresh to end") { !viewModel.state.loading && !viewModel.state.fieldServiceLoading }
        assertTrue("The reports must be the ones just read", viewModel.state.fieldService !== before)
        assertEquals(before.month to before.year, viewModel.state.fieldServiceMonthValue to viewModel.state.fieldServiceYear)
        assertEquals("and need no second read", askedBefore + 1, asked("field-service"))
    }

    @Test
    fun aHallWeekSavedWithoutAnAnswer_isNotShownAsItWasAndIsReadAgainAsMoreOpens() {
        val viewModel = showApp()
        openMore(viewModel)
        assertEquals(listOf("Hall cleaning", "Group 1"), row(MoreEntry.HALL_CLEANING))

        // WordPress saves the week, and its answer is lost on the way.
        hallOffline = true
        instrumentation.runOnMainSync {
            viewModel.openHallWeek(thisMonday.toString())
            viewModel.saveHallWeek(
                HallDutyWeekChange(thisMonday.toString(), HallDutyChoice.Group(2), HallDutyChoice.NotPlanned),
            )
        }
        waitFor("the save to end") { cleaning == 2 && !viewModel.state.hallDutySaving }
        instrumentation.runOnMainSync { viewModel.closeHallWeek() }
        composeRule.waitForIdle()
        assertEquals(listOf("Hall cleaning"), row(MoreEntry.HALL_CLEANING))

        openOverview(viewModel)
        hallOffline = false
        val asked = hallRequests.get()
        openMore(viewModel)
        waitFor("the plan read again") { hallRequests.get() > asked && row(MoreEntry.HALL_CLEANING).size == 2 }
        assertEquals(listOf("Hall cleaning", "Group 2"), row(MoreEntry.HALL_CLEANING))
    }

    @Test
    fun aChoiceSavedWhileAnOlderLoadIsUnderWay_staysAsThatLoadEnds() {
        val viewModel = showAppWithATalk()
        openMore(viewModel)
        assertEquals(listOf("Requests", "1 waiting"), row(MoreEntry.REQUESTS))

        chooseBesideAnOlderLoad(viewModel)
        waitFor("the schedule with the choice") { !viewModel.state.loading && chairman(viewModel) == null }
        composeRule.waitForIdle()
        assertEquals(listOf("Requests", "None waiting"), row(MoreEntry.REQUESTS))

        // The older load ends. Its schedule, from before the choice, came long ago.
        val loads = overviewRequests.get()
        release("messages")
        waitFor("the older load to end") { overviewRequests.get() > loads }
        composeRule.waitForIdle()
        assertNull(chairman(viewModel))
        assertEquals(listOf("Requests", "None waiting"), row(MoreEntry.REQUESTS))
    }

    @Test
    fun aChoiceWhoseReloadFailsBesideAnOlderLoad_isReadAgainAsThatLoadEnds() {
        val viewModel = showAppWithATalk()
        chooseBesideAnOlderLoad(viewModel, reloadFails = true)
        waitFor("the reload to fail") { !viewModel.state.loading }
        assertEquals("Samuel Example", chairman(viewModel))

        // The older load brings the schedule from before the choice, so it is asked for once more,
        // and what waits in Requests is being checked meanwhile, not missing.
        val schedules = asked("schedule")
        offline -= "schedule"
        hold("schedule")
        release("messages")
        waitFor("the schedule to be asked for again") { asked("schedule") > schedules }
        composeRule.waitForIdle()
        assertTrue(isShown("Checking what needs you…"))
        assertFalse(isShown("Some numbers could not be loaded."))

        release("schedule")
        waitFor("the schedule with the choice") { !viewModel.state.loading && chairman(viewModel) == null }
        composeRule.waitForIdle()
        assertFalse(isShown("Checking what needs you…"))
        assertFalse(isShown("Some numbers could not be loaded."))
        assertEquals(schedules + 1, asked("schedule"))
    }

    @Test
    fun anApplicationOfTheirOwn_countsInRequestsAsItIsSentAndTakenBack() {
        connect("assignments:self")
        scheduleParts = applicationsWaiting(0)
        val viewModel = showApp()
        openMore(viewModel)
        assertEquals(listOf("Requests", "None waiting"), row(MoreEntry.REQUESTS))
        fun openApplication() {
            instrumentation.runOnMainSync { viewModel.selectTab(AppTab.FIELD_SERVICE) }
            waitFor("the application form") { viewModel.state.auxiliaryPioneer?.let { it.form != null && !it.loading } == true }
        }
        /** The change is answered, and the schedule, which counts the applications, is read after it. */
        fun change(waiting: Int, send: () -> Unit) {
            val schedules = asked("schedule")
            instrumentation.runOnMainSync(send)
            waitFor("the schedule read after it") {
                viewModel.state.auxiliaryPioneer?.saving == false && asked("schedule") > schedules && !viewModel.state.loading
            }
            openMore(viewModel)
            assertEquals(listOf("Requests", if (waiting == 0) "None waiting" else "$waiting waiting"), row(MoreEntry.REQUESTS))
        }

        openApplication()
        change(waiting = 1) { viewModel.applyAuxiliaryPioneer(nextMonth.year, nextMonth.monthValue, continuous = false) }
        openApplication()
        change(waiting = 0) { viewModel.withdrawAuxiliaryPioneer(APPLICATION_ID) }
    }

    @Test
    fun whatTheLastLoadDidNotGet_isReadAgainOnceAsMoreOpens() {
        notices = noticeBoard()
        val missed = listOf("hall-duties", "messages", "territory-servant")
        offline += missed
        val viewModel = showApp()
        // Whether this phone answers map card requests is not known.
        waitFor("the Overview to say so") { isShown("Some numbers could not be loaded.") }

        offline.clear()
        val before = missed.map(::asked)
        openMore(viewModel)
        waitFor("the plan, the notices and the card requests") {
            viewModel.state.hallDuties != null && viewModel.state.messages != null && !viewModel.state.territoryServantUnanswered
        }
        composeRule.waitForIdle()
        assertEquals(listOf("Hall cleaning", "Group 1"), row(MoreEntry.HALL_CLEANING))
        assertEquals(listOf("Notice board", "1 up now"), row(MoreEntry.NOTICE_BOARD))
        // Once for each opening, and not again when there is nothing left to ask for.
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        openOverview(viewModel)
        assertFalse(isShown("Some numbers could not be loaded."))
        openMore(viewModel)
        assertEquals(before.map { it + 1 }, missed.map(::asked))

        // The schedule as well, which failed on a later load.
        openOverview(viewModel)
        offline += "schedule"
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the load to fail") { !viewModel.state.loading && !viewModel.state.adminDataFresh }
        offline.clear()
        val schedules = asked("schedule")
        openMore(viewModel)
        waitFor("the schedule read again") { viewModel.state.adminDataFresh }
        composeRule.waitForIdle()
        assertEquals(schedules + 1, asked("schedule"))
    }

    @Test
    fun changeOverseerFromARequest_opensOnItsOwnScreenOnlyAndGoesBackToRequests() {
        connect("field-service:read", "field-service:write")
        scheduleParts = mapOf("canManageFieldServiceMeetings" to true, "publisherNotices" to JSONArray().put(cannotMakeIt()))
        val viewModel = showApp()
        fun openRequests() {
            composeRule.onNodeWithTag(adminNeedTag(AdminNeedKind.REQUESTS)).performScrollTo().performClick()
            waitFor("Requests") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.REQUESTS) }
            composeRule.onNodeWithTag(requestChangeOverseerTag("notice-1")).performScrollTo().performClick()
        }
        fun dialogs() = composeRule.onAllNodesWithTag(CHANGE_OVERSEER_DIALOG_TAG).fetchSemanticsNodes().size

        // More is opened before the meetings come: nothing opens over it, then or later.
        hold("field-service-meetings")
        openRequests()
        waitFor("the meetings to be asked for") { asked("field-service-meetings") > 0 }
        openMore(viewModel)
        release("field-service-meetings")
        waitFor("the meetings") { viewModel.state.fieldServiceMeetings?.let { it.bundle != null && !it.loading } == true }
        composeRule.waitForIdle()
        assertEquals(0, dialogs())
        assertNull(viewModel.state.fieldServiceMeetings?.overseerFor)

        // Waited for, it opens on that date, and back leads to Requests and from there to the Overview.
        openOverview(viewModel)
        openRequests()
        waitFor("the dialog") { dialogs() == 1 }
        assertTrue(isShown("Now: Alan Elder"))
        composeRule.onNode(hasText("Cancel") and hasClickAction()).performClick()
        waitFor("the dialog to close") { dialogs() == 0 }
        composeRule.onNodeWithContentDescription("Back to Requests").performClick()
        waitFor("Requests again") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.REQUESTS) }
        composeRule.onNodeWithContentDescription("Back to Overview").performClick()
        waitFor("the Overview again") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS) }
    }

    /** An account that chooses for public talks, whose chairman has said that they can't do it. */
    private fun showAppWithATalk(): AppViewModel {
        connect("public-talks:swap")
        scheduleParts = talk(chairman = "Samuel Example")
        return showApp()
    }

    private fun chairman(viewModel: AppViewModel): String? = viewModel.state.schedule?.publicTalks?.single()?.chairmanName

    /**
     * Takes the chairman off the talk. A full load goes out while WordPress is saving that: it gets
     * the schedule from before, and then waits for the notices.
     */
    private fun chooseBesideAnOlderLoad(viewModel: AppViewModel, reloadFails: Boolean = false) {
        instrumentation.runOnMainSync {
            viewModel.beginPublicTalkSwap(requireNotNull(viewModel.state.schedule).publicTalks.single(), "chairman")
        }
        waitFor("the chooser") { viewModel.state.swap?.loading == false }
        hold("assignment-slot")
        hold("messages")
        instrumentation.runOnMainSync { viewModel.completeSwap(null) }
        waitFor("the choice to be sent") { asked("assignment-slot") == 1 }
        val schedules = answered.get()
        val messages = asked("messages")
        instrumentation.runOnMainSync { viewModel.refreshAutomatically() }
        waitFor("the older load") { answered.get() > schedules && asked("messages") > messages }
        if (reloadFails) offline += "schedule"
        val before = asked("schedule")
        release("assignment-slot")
        waitFor("the reload after the choice") { asked("schedule") > before }
    }

    private fun asked(path: String): Int = asked[path]?.get() ?: 0

    private fun hold(path: String) {
        held[path] = CountDownLatch(1)
    }

    private fun release(path: String) {
        held.remove(path)?.countDown()
    }

    private fun showApp(): AppViewModel {
        val viewModel = openApp()
        waitFor("the first load") {
            !viewModel.state.loading && viewModel.state.schedule != null &&
                composeRule.onAllNodesWithTag(STARTUP_LOADING_TAG).fetchSemanticsNodes().isEmpty()
        }
        // The phone knows who it is, or it would take the schedule for one that it could not read again.
        assertTrue(viewModel.state.adminDataFresh)
        return viewModel
    }

    /** The app as it opens, its first load still running. */
    private fun openApp(): AppViewModel {
        composeRule.setContent {
            CongregationAssistantTheme {
                shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
            }
        }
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
        return viewModel
    }

    private fun openMore(viewModel: AppViewModel) {
        composeRule.onNode(hasText("More") and hasClickAction()).performClick()
        waitFor("More") { viewModel.state.activeSurface() == ConnectedSurface.More }
        composeRule.waitForIdle()
    }

    private fun openOverview(viewModel: AppViewModel) {
        composeRule.onNode(hasText("Overview") and hasClickAction()).performClick()
        waitFor("the Overview") { viewModel.state.activeSurface() == ConnectedSurface.Tab(AppTab.ASSIGNMENTS) }
        composeRule.waitForIdle()
    }

    /** What a row of More says: its name, and what is known about it. */
    private fun row(entry: MoreEntry): List<String> =
        composeRule.onNodeWithTag(moreRowTag(entry)).performScrollTo().fetchSemanticsNode()
            .config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text }

    private fun isShown(text: String): Boolean =
        composeRule.onAllNodesWithText(text, substring = true, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty()

    private fun waitFor(description: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $description", timeout)
        }
    }

    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        val name = Uri.parse(request.url).lastPathSegment.orEmpty()
        asked.computeIfAbsent(name) { AtomicInteger(0) }.incrementAndGet()
        if (name in offline) throw IOException("No network connection")
        held[name]?.await(WAIT_MILLIS, TimeUnit.MILLISECONDS)
        return answer(request).also { if (name == "schedule") answered.incrementAndGet() }
    }

    private fun answer(request: MobileHttpRequest): MobileHttpResponse {
        val uri = Uri.parse(request.url)
        val path = uri.path.orEmpty()
        val writes = request.method == "PUT"
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") ->
                MobileHttpResponse(200, schedule(uri.getQueryParameter("from").orEmpty(), uri.getQueryParameter("to").orEmpty()))
            path.endsWith("/assignment-slot") && writes -> {
                // Who can't do it is not asked to any more, so that is handled as well.
                scheduleParts = talk(chairman = null)
                MobileHttpResponse(200, "{}")
            }
            path.endsWith("/messages") -> notices?.let { MobileHttpResponse(200, it.toString()) } ?: noRoute()
            path.endsWith("/auxiliary-pioneer") -> {
                if (request.method == "POST") scheduleParts = applicationsWaiting(1)
                MobileHttpResponse(if (request.method == "POST") 201 else 200, applicationForm())
            }
            path.endsWith("/$APPLICATION_ID/withdraw") -> {
                scheduleParts = applicationsWaiting(0)
                MobileHttpResponse(200, applicationForm())
            }
            path.endsWith("/overview/admin") -> {
                overviewRequests.incrementAndGet()
                if (overviewOffline) throw IOException("No network connection")
                MobileHttpResponse(200, overview())
            }
            path.endsWith("/attendance") && writes -> {
                attendance = 84
                MobileHttpResponse(200, attendanceMonth(meeting.monthValue, meeting.year))
            }
            path.endsWith("/attendance") -> MobileHttpResponse(
                200,
                attendanceMonth(uri.getQueryParameter("month").orEmpty().toInt(), uri.getQueryParameter("year").orEmpty().toInt()),
            )
            path.endsWith("/field-service") -> MobileHttpResponse(
                200,
                reports(
                    uri.getQueryParameter("month")?.toInt()?.let { YearMonth.of(uri.getQueryParameter("year").orEmpty().toInt(), it) }
                        ?: YearMonth.from(today).minusMonths(1),
                ),
            )
            path.endsWith("/assignment-notices") -> MobileHttpResponse(200, requests())
            path.endsWith("/field-service-meetings") -> MobileHttpResponse(200, meetings())
            path.endsWith("/hall-duties") -> {
                if (writes) cleaning = 2 else hallRequests.incrementAndGet()
                if (hallOffline) throw IOException("No network connection")
                MobileHttpResponse(200, hallPlan())
            }
            else -> noRoute()
        }
    }

    private fun noRoute() = MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")

    /** A talk two weeks from now; its [chairman] has told WordPress that they can't do it. */
    private fun talk(chairman: String?): Map<String, Any> {
        val date = thisMonday.plusDays(20).toString()
        val notice = JSONObject()
            .put("id", "notice-1")
            .put("kind", "public_talk")
            .put("target", "talk:talk-1:chairman")
            .put("date", date)
            .put("participantId", "p-samuel")
            .put("participantName", chairman.orEmpty())
            .put("part", "Public talk")
            .put("role", "Chairman")
            .put("reason", "")
            .put("sentAt", "2026-12-01T09:00:00Z")
        val talk = JSONObject()
            .put("id", "talk-1")
            .put("date", date)
            .put("talkNumber", 12)
            .put("title", "A public talk")
            .put("speakerName", "Peter Lang")
            .put("isLocal", false)
            .put("speakerParticipantId", JSONObject.NULL)
            .put("chairmanParticipantId", if (chairman == null) JSONObject.NULL else "p-samuel")
            .put("chairmanName", chairman ?: JSONObject.NULL)
            .put("watchtowerReaderParticipantId", "p-reader")
            .put("watchtowerReaderName", "Rory Reader")
            .put("status", "planned")
            .put("rowVersion", 1)
        return mapOf(
            "canManagePublicTalks" to true,
            "publicTalks" to JSONArray().put(talk),
            "publisherNotices" to JSONArray().apply { if (chairman != null) put(notice) },
        )
    }

    /** Alan conducts Group 1's Saturday meeting, and has said that he can't make next week's. */
    private fun cannotMakeIt(): JSONObject = JSONObject()
        .put("id", "notice-1")
        .put("kind", "field_service")
        .put("target", "fsm:arr-sat:${thisMonday.plusDays(12)}")
        .put("date", thisMonday.plusDays(12).toString())
        .put("participantId", "p-alan")
        .put("participantName", "Alan Elder")
        .put("part", "Field service meeting — Group 1, 08:30")
        .put("role", "")
        .put("reason", "")
        .put("sentAt", "2026-12-01T09:00:00Z")

    private fun requests(): String = JSONObject()
        .put("contractVersion", 1)
        .put("kinds", JSONArray().put("field_service"))
        .put("handledDays", 14)
        .put("publisherNotices", JSONArray().put(cannotMakeIt()))
        .put("handledNotices", JSONArray())
        .toString()

    private fun meetings(): String {
        val date = thisMonday.plusDays(12).toString()
        val meeting = JSONObject()
            .put("groupId", 1)
            .put("groupName", "Group 1")
            .put("startTime", "08:30")
            .put("locationLabel", "Kingdom Hall")
            .put("conductorParticipantId", "p-alan")
            .put("conductorName", "Alan Elder")
            .put("zoomUrl", JSONObject.NULL)
            .put("locationNotes", JSONObject.NULL)
            .put("type", "midweek")
            .put("repeat", "weekly")
        fun with(vararg more: Pair<String, Any>) = JSONObject(meeting.toString()).apply { more.forEach { (name, value) -> put(name, value) } }
        fun brother(id: String, name: String) =
            JSONObject().put("id", id).put("displayName", name).put("groupId", 1).put("appointment", "elder")
        return JSONObject()
            .put("today", today.toString())
            .put("from", today.toString())
            .put("to", today.plusDays(41).toString())
            .put("canManageAllGroups", true)
            .put("groups", JSONArray().put(JSONObject().put("id", 1).put("name", "Group 1")))
            .put(
                "arrangements",
                JSONArray().put(
                    with(
                        "id" to "arr-sat",
                        "rowVersion" to 1,
                        "weekday" to 6,
                        "monthWeek" to JSONObject.NULL,
                        "conductorRotation" to JSONArray(),
                        "rotationStartDate" to JSONObject.NULL,
                    ),
                ),
            )
            .put(
                "meetings",
                JSONArray().put(
                    with(
                        "key" to "arr-sat|$date",
                        "arrangementId" to "arr-sat",
                        "overrideId" to JSONObject.NULL,
                        "rowVersion" to JSONObject.NULL,
                        "date" to date,
                        "status" to "scheduled",
                        "changed" to false,
                        "detailsChanged" to false,
                        "started" to false,
                    ),
                ),
            )
            .put("candidates", JSONArray(listOf(brother("p-alan", "Alan Elder"), brother("p-carl", "Carl Elder"))))
            .toString()
    }

    private fun applicationsWaiting(count: Int): Map<String, Any> =
        mapOf("canDecideAuxiliaryPioneer" to true, "auxiliaryPioneerOpenCount" to count)

    /** Their own form: next month is open to them until they have applied for it. */
    private fun applicationForm(): String {
        val applied = scheduleParts["auxiliaryPioneerOpenCount"] == 1
        val month = JSONObject().put("year", nextMonth.year).put("month", nextMonth.monthValue)
        val application = JSONObject()
            .put("id", APPLICATION_ID)
            .put("year", nextMonth.year)
            .put("month", nextMonth.monthValue)
            .put("continuous", false)
            .put("status", "open")
            .put("createdAt", "2026-12-01T09:00:00Z")
            .put("resolvedAt", JSONObject.NULL)
        return JSONObject()
            .put("contractVersion", 1)
            .put("eligible", true)
            .put("openMonths", JSONArray().apply { if (!applied) put(month) })
            .put("applicantName", "Sam Secretary")
            .put("today", today.toString())
            .put("applications", JSONArray().apply { if (applied) put(application) })
            .toString()
    }

    private fun noticeBoard(): JSONObject = JSONObject()
        .put("version", "a".repeat(32))
        .put("canSend", false)
        .put("groups", JSONArray())
        .put(
            "messages",
            JSONArray().put(
                JSONObject()
                    .put("id", "notice-letter")
                    .put("title", "Letter")
                    .put("body", "Please read this before the meeting.")
                    .put("authorName", "Sam Example")
                    .put("createdAt", "2026-12-19 08:00:00")
                    .put("expiresAt", "2099-01-10 08:00:00")
                    .put("mine", false),
            ),
        )

    private fun session(): MobileSession = MobileSession(
        server = SERVER,
        deviceId = deviceId,
        mode = DeviceMode.ADMIN,
        scopes = scopes,
        accessToken = "access-token",
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private fun profile(): String = JSONObject()
        .put("deviceId", deviceId)
        .put("mode", "admin")
        .put("scopes", JSONArray(scopes))
        .put(
            "participant",
            JSONObject()
                .put("participantId", if ("assignments:self" in scopes) "p-sam" else JSONObject.NULL)
                .put("displayName", "Sam Secretary"),
        )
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
            JSONObject()
                .put("midweekMeetingLabel", "Thursday meeting")
                .put("weekendMeetingLabel", "Sunday meeting")
                .put("midweekMeetingDay", "thursday")
                .put("weekendMeetingDay", "sunday")
                .put("publicTalkLabel", "Public talk"),
        )
        .put("weeks", JSONArray())
        .apply { scheduleParts.forEach { (name, value) -> put(name, value) } }
        .toString()

    /** Another meeting stays to be entered, also once [meeting] has its attendance. */
    private fun overview(): String = JSONObject()
        .put("contractVersion", 1)
        .put("today", today.toString())
        .put(
            "reports",
            JSONObject()
                .put("month", today.minusMonths(1).monthValue)
                .put("year", today.minusMonths(1).year)
                .put("received", 1)
                .put("expected", 2),
        )
        .put(
            "attendance",
            JSONObject()
                .put("toEnter", if (attendance == null) 2 else 1)
                .put("latestDate", meeting.toString())
                .put("latestWeekStart", meetingWeek.toString()),
        )
        .toString()

    /** The reports of [due], last month unless another is asked for: one is in, and one is missing. */
    private fun reports(due: YearMonth): String {
        val rows = listOf("Rita Reported" to "r-1", "Max Missing" to null).map { (name, id) ->
            JSONObject()
                .put("id", id ?: JSONObject.NULL)
                .put("participantId", "p-${name.first()}")
                .put("groupId", 1)
                .put("participant", JSONObject().put("firstName", name.substringBefore(' ')).put("lastName", name.substringAfter(' ')))
                .put("month", due.monthValue)
                .put("year", due.year)
                .put("ministry", id != null)
                .put("bibleStudies", 0)
                .put("hours", JSONObject.NULL)
                .put("pioneerAux", false)
                .put("remarks", JSONObject.NULL)
        }
        return JSONObject()
            .put("month", due.monthValue)
            .put("year", due.year)
            .put("reports", JSONArray(rows))
            .put("groups", JSONArray().put(JSONObject().put("id", 1).put("label", "Group 1")))
            .put("ownParticipantId", JSONObject.NULL)
            .put("ownGroupId", JSONObject.NULL)
            .toString()
    }

    private fun attendanceMonth(month: Int, year: Int): String = JSONObject()
        .put("month", month)
        .put("year", year)
        .put(
            "meetings",
            JSONArray().apply {
                if (month == meeting.monthValue && year == meeting.year) {
                    put(
                        JSONObject()
                            .put("kind", "weekend")
                            .put("weekStart", meetingWeek.toString())
                            .put("date", meeting.toString())
                            .put("attendance", attendance ?: JSONObject.NULL)
                            .put("skipped", false)
                            .put("manualSkip", false)
                            .put("skipReason", JSONObject.NULL)
                            .put("automaticSkip", false)
                            .put("automaticReason", JSONObject.NULL)
                            .put("circuitVisit", false),
                    )
                }
            },
        )
        .toString()

    private fun hallPlan(): String {
        fun group(id: Int) = JSONObject().put("groupId", id).put("shared", false).put("label", "Group $id").put("congregationId", JSONObject.NULL)
        return JSONObject()
            .put("canEdit", true)
            .put("ownGroupId", 1)
            .put("from", thisMonday.toString())
            .put("thisWeek", thisMonday.toString())
            .put(
                "weeks",
                JSONArray().put(
                    JSONObject().put("weekStart", thisMonday.toString()).put("cleaning", group(cleaning)).put("gardening", JSONObject.NULL),
                ),
            )
            .put("groups", JSONArray(listOf(1, 2).map { JSONObject().put("id", it).put("label", "Group $it") }))
            .put("congregations", JSONArray())
            .put("sharedCongregation", "Another congregation")
            .toString()
    }

    private companion object {
        const val SERVER = "https://congregation.example"
        const val WAIT_MILLIS = 15_000L
        const val ATTENDANCE_NEED = "Attendance to enter"
        const val APPLICATION_ID = "application-1"
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        val SCOPES = listOf("session:self", "schedule:read", "attendance:read", "attendance:write")
    }
}
