package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import android.os.SystemClock
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.requiredSize
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PixelMap
import androidx.compose.ui.graphics.compositeOver
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ComposeUiTestConfig
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.captureToImage
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpRect
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.temporal.TemporalAdjusters
import java.util.UUID
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlin.math.abs
import kotlin.math.cos
import kotlin.math.sin
import kotlinx.coroutines.CompletableDeferred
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
import za.org.congregationassistant.data.DeviceSecurityPolicy
import za.org.congregationassistant.data.DeviceSecurityPolicyProvider
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.data.MobileSessionStore
import za.org.congregationassistant.data.OfflineSnapshotStore
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.components.LAUNCHER_DISC_UNITS
import za.org.congregationassistant.ui.components.OPENING_LOADING_TAG
import za.org.congregationassistant.ui.components.STARTUP_STATUS_CONNECTION
import za.org.congregationassistant.ui.components.STARTUP_APPEAR_MILLIS
import za.org.congregationassistant.ui.components.STARTUP_MIN_DISPLAY_MILLIS
import za.org.congregationassistant.ui.components.STARTUP_LOADING_TAG
import za.org.congregationassistant.ui.components.STARTUP_MARK_SIZE
import za.org.congregationassistant.ui.components.STARTUP_MARK_TAG
import za.org.congregationassistant.ui.components.STARTUP_RING_GAP
import za.org.congregationassistant.ui.components.STARTUP_RING_STROKE
import za.org.congregationassistant.ui.components.STARTUP_TRACK_ALPHA
import za.org.congregationassistant.ui.components.StartupGate
import za.org.congregationassistant.ui.components.StartupLoading
import za.org.congregationassistant.ui.components.StartupMotion
import za.org.congregationassistant.ui.components.startupPhase
import za.org.congregationassistant.ui.screens.ASSIGNMENTS_PULL_TO_REFRESH_TAG
import za.org.congregationassistant.ui.screens.NEXT_PART_HEADING
import za.org.congregationassistant.ui.screens.OWN_WEEK_HEADING
import za.org.congregationassistant.ui.screens.PAIRING_ADVANCED_TAG
import za.org.congregationassistant.ui.screens.PAIRING_CONNECT_BUTTON_TAG
import za.org.congregationassistant.ui.screens.PRIVACY_NOTICE_SCREEN_TAG
import za.org.congregationassistant.ui.screens.PAIRING_PASTE_LINK_FIELD_TAG
import za.org.congregationassistant.ui.screens.SCHEDULE_PULL_TO_REFRESH_TAG
import za.org.congregationassistant.ui.screens.assignmentsLoadMessage
import za.org.congregationassistant.ui.screens.scheduleLoadMessage
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.DarkColors
import za.org.congregationassistant.ui.theme.LightColors
import za.org.congregationassistant.ui.MOBILE_PAIRING_REQUIRED_MESSAGE
import za.org.congregationassistant.ui.scheduleOwnParticipantId

/**
 * The first load after the app opens: the app's mark and the start screen's loading line until
 * something arrives. Once the mark has appeared it stays for one turn of its arc, so a fast
 * answer doesn't cut it off; a saved copy shows at once without the mark. A later load never
 * brings the mark back, another screen's load finishing first doesn't end it, the first load
 * after unlocking shows it too, phones without an Overview see it on their start screen, it fits
 * a small screen with large text in both themes, and with Android's animations off it stands
 * still and gives way as soon as there is something to show.
 */
@RunWith(AndroidJUnit4::class)
class AppStartLoadingTest {
    /** Compose's animation speed in these tests, standing in for Android's setting: 0 is "animations off". */
    private val motion = TestMotionDurationScale()

    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>(ComposeUiTestConfig(motion))

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)

    // A new connection for each run, so no copy another test saved on this phone shows first.
    private val deviceId = "startup-${UUID.randomUUID().toString().take(8)}"

    /** What the connection may do; without assignments:self a publisher's phone has no Overview. */
    @Volatile
    private var scopes = OVERVIEW_SCOPES

    /** Whose phone it is; an administrator's opens only with a screen lock, which a test stands in for. */
    @Volatile
    private var mode = DeviceMode.PARTICIPANT

    /** Hold the publisher's assignments, or the schedule, until the test lets them through. */
    @Volatile
    private var assignmentsGate: CompletableDeferred<Unit>? = null

    @Volatile
    private var scheduleGate: CompletableDeferred<Unit>? = null

    /**
     * Hold the hall cleaning plan, which the first load asks for and no start screen shows. Only
     * this one: the phone has four requests on their way at most, in no fixed order, so four held
     * ones could keep the first answers waiting as well.
     */
    @Volatile
    private var restGate: CompletableDeferred<Unit>? = null

    /** While set, this phone's person still has to read the congregation's privacy notice. */
    @Volatile
    private var privacyNoticeWaits = false

    /** While set, Ruth has no part anywhere. */
    @Volatile
    private var nothingAssigned = false

    /** While set, WordPress refuses this phone's login, and its renewal. */
    @Volatile
    private var loginEnded = false

    /** While set, the fake server can't read the publisher's assignments. */
    @Volatile
    private var assignmentsFailing = false

    private val today: LocalDate = LocalDate.now(SITE_ZONE)
    private val thisMonday: LocalDate = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
    private val nextMonday: LocalDate = thisMonday.plusWeeks(1)
    private val nextMeeting: LocalDate = nextMonday.plusDays(3)

    @Before
    fun setUp() {
        // Android's one-time notification dialog would cover the app.
        NotificationPromptStore(context).skipConnectionAsk()
        installServer()
    }

    @After
    fun tearDown() {
        assignmentsGate?.complete(Unit)
        scheduleGate?.complete(Unit)
        restGate?.complete(Unit)
        assignmentsGate = null
        scheduleGate = null
        restGate = null
        loginEnded = false
        privacyNoticeWaits = false
        nothingAssigned = false
        assignmentsFailing = false
        instrumentation.runOnMainSync {
            shown = null
            stores.forEach(ViewModelStore::clear)
        }
        OfflineSnapshotStore(context).clear()
        context.getSharedPreferences(NotificationPromptStore.PREFERENCES_NAME, Context.MODE_PRIVATE)
            .edit().clear().commit()
        ParticipantNotificationCoordinator(context).clearForDisconnect()
        CongregationMessageWorkScheduler.cancel(context)
        MobileApiProvider.clearInstrumentationInstance()
        DeviceSecurityPolicyProvider.clearInstrumentationPolicy()
    }

    /** What opening the connection needs may be set up last: a read that ends at once must not open it too early. */
    @Test
    fun opening_aFastConnectionReadWaitsUntilTheAppIsBuilt() {
        val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(context.applicationContext as Application)
        repeat(FAST_STARTS) { start ->
            val store = ViewModelStore().also(stores::add)
            lateinit var viewModel: AppViewModel
            var stillReading = false
            instrumentation.runOnMainSync {
                viewModel = ViewModelProvider(store, factory)[AppViewModel::class.java]
                stillReading = viewModel.state.connectionReading
            }
            assertTrue("Start ${start + 1}: the connection was opened while the app was being built", stillReading)
            viewModel.awaitConnectionRead()
            assertEquals(deviceId, viewModel.state.session?.deviceId)
        }
    }

    @Test
    fun opening_aSlowConnectionReadShowsTheMarkNotThePairingScreen() {
        // Android's Keystore is slow to give the connection back, as on a cold start.
        val read = CountDownLatch(1)
        try {
            installServer(sessionStore = SlowSessionStore(FakeSessionStore(session()), read))
            showApp()
            val viewModel = showNewViewModel(awaitConnectionRead = false)

            // The first frame is drawn while the connection is still being read: after a moment
            // the mark and "Checking the connection…", and never the pairing screen.
            waitFor("the start-up view") { exists(OPENING_LOADING_TAG) }
            assertTrue(viewModel.state.connectionReading)
            composeRule.onNodeWithTag(STARTUP_MARK_TAG).assertIsDisplayed()
            composeRule.onNodeWithText(STARTUP_STATUS_CONNECTION).assertIsDisplayed()
            for (tag in listOf(PAIRING_CONNECT_BUTTON_TAG, PAIRING_ADVANCED_TAG, PAIRING_PASTE_LINK_FIELD_TAG)) {
                composeRule.onNodeWithTag(tag).assertDoesNotExist()
            }
            // A connect link opened meanwhile is kept until the connection is read, and then not
            // used, as on any connected phone.
            instrumentation.runOnMainSync { viewModel.receiveConnectLink(CONNECT_LINK) }
            assertFalse(viewModel.state.connectLinkNotUsed)

            // The connection is read: the connected app opens and its first load starts.
            read.countDown()
            waitFor("the connection") { viewModel.state.session != null }
            waitFor("the start-up view to go") { !exists(OPENING_LOADING_TAG) }
            assertTrue("The link must be answered once the connection is read", viewModel.state.connectLinkNotUsed)
            assertEquals(null, viewModel.state.incomingConnectLink)
            instrumentation.runOnMainSync { viewModel.dismissConnectLinkNotUsed() }
            waitFor("the first load") { viewModel.connectedLoadFinished }
            waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
            composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
        } finally {
            read.countDown()
        }
    }

    @Test
    fun firstLoad_showsTheMarkAndLoadingLineUntilTheAssignmentsArrive() {
        val firstLoad = CompletableDeferred<Unit>().also { assignmentsGate = it }
        showApp(largeText = true)
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }

        // While WordPress answers (and with no copy saved for this connection), the Overview is
        // the mark with the loading line under it.
        waitFor("the mark") { exists(STARTUP_MARK_TAG) }
        val startup = composeRule.onNodeWithTag(STARTUP_LOADING_TAG)
        startup.assertIsDisplayed()
        composeRule.onNodeWithTag(ASSIGNMENTS_PULL_TO_REFRESH_TAG).assertDoesNotExist()
        // TalkBack reads the line, once; the mark is decoration with nothing to read.
        composeRule.onAllNodesWithText(LOADING_LINE).assertCountEquals(1)
        composeRule.onAllNodes(
            hasAnyAncestor(hasTestTag(STARTUP_LOADING_TAG)) and SemanticsMatcher.keyIsDefined(SemanticsProperties.Text),
        ).assertCountEquals(1)
        val mark = composeRule.onNodeWithTag(STARTUP_MARK_TAG)
        mark.assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.ContentDescription))
        mark.assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.Text))
        // With large text both fit the screen, the line under the mark.
        val area = startup.getUnclippedBoundsInRoot()
        val markBounds = mark.getUnclippedBoundsInRoot()
        val line = composeRule.onNodeWithText(LOADING_LINE).getUnclippedBoundsInRoot()
        assertWithin(markBounds, area, "the mark")
        assertWithin(line, area, "the loading line")
        assertTrue("The line $line must be under the mark $markBounds", line.top >= markBounds.bottom)

        // The assignments arrive and the Overview takes its place.
        firstLoad.complete(Unit)
        waitFor("the first load") { !viewModel.state.loading }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
        composeRule.onAllNodesWithText(LOADING_LINE).assertCountEquals(0)
    }

    @Test
    fun firstAnswers_theAppOpensWithThemWhileTheRestOfTheLoadIsOnItsWay() {
        val rest = CompletableDeferred<Unit>().also { restGate = it }
        showApp()
        val viewModel = showNewViewModel()

        // No copy is saved for this connection, and WordPress has not answered the rest: the
        // Overview shows all the same, with the schedule behind it and its own rows known.
        waitFor("the first answers") { viewModel.state.ownAssignments != null }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
        assertEquals(1, viewModel.state.schedule?.weeks?.size)
        assertEquals(PUBLISHER, scheduleOwnParticipantId(viewModel.state))
        // Fresh, so nothing calls it a saved copy; and the load goes on, with all that follows from its end.
        assertEquals(null, viewModel.state.savedScheduleAt)
        assertEquals(null, viewModel.state.savedOverviewAt)
        assertTrue("The app must still say that it loads", viewModel.state.loading)
        assertFalse(viewModel.connectedLoadFinished)
        assertEquals(null, viewModel.state.profile)

        rest.complete(Unit)
        waitFor("the load to end") { !viewModel.state.loading && viewModel.connectedLoadFinished }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
        assertEquals(PUBLISHER, viewModel.state.profile?.participant?.id)
        assertEquals(PUBLISHER, scheduleOwnParticipantId(viewModel.state))
    }

    @Test
    fun firstAnswers_aPrivacyNoticeThatWaitsComesBeforeThem() {
        privacyNoticeWaits = true
        val rest = CompletableDeferred<Unit>().also { restGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first answers") { viewModel.state.ownAssignments != null }
        waitFor("the privacy notice") { exists(PRIVACY_NOTICE_SCREEN_TAG) }
        assertTrue(viewModel.state.loading)
        composeRule.onAllNodesWithText(NEXT_PART_HEADING).assertCountEquals(0)

        rest.complete(Unit)
        waitFor("the load to end") { !viewModel.state.loading }
        composeRule.onNodeWithTag(PRIVACY_NOTICE_SCREEN_TAG).assertIsDisplayed()
        composeRule.onAllNodesWithText(NEXT_PART_HEADING).assertCountEquals(0)
    }

    @Test
    fun firstAnswers_nothingIsSaidToBeAssignedUntilTheHallCleaningIsKnown() {
        nothingAssigned = true
        val rest = CompletableDeferred<Unit>().also { restGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first answers") { viewModel.state.ownAssignments != null }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(LOADING_LINE).assertIsDisplayed()
        composeRule.onAllNodesWithText(NOTHING_COMING_UP).assertCountEquals(0)

        rest.complete(Unit)
        waitFor("the load to end") { !viewModel.state.loading }
        composeRule.onNodeWithText(NOTHING_COMING_UP).assertIsDisplayed()
        composeRule.onAllNodesWithText(LOADING_LINE).assertCountEquals(0)
    }

    @Test
    fun firstAnswers_aLoginEndedBeforeTheRestArrivesLeavesNothingOnTheScreen() {
        val rest = CompletableDeferred<Unit>().also { restGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first answers") { viewModel.state.ownAssignments != null }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()

        // An administrator disconnects this phone while the rest is on its way.
        loginEnded = true
        rest.complete(Unit)
        waitFor("the connection to end") { viewModel.state.session == null }
        waitFor("the pairing screen") { exists(PAIRING_ADVANCED_TAG) || exists(PAIRING_PASTE_LINK_FIELD_TAG) }
        composeRule.onAllNodesWithText(NEXT_PART_HEADING).assertCountEquals(0)
        assertEquals(null, viewModel.state.ownAssignments)
        assertEquals(null, viewModel.state.schedule)
        assertEquals(MOBILE_PAIRING_REQUIRED_MESSAGE, viewModel.state.error)
    }

    @Test
    fun firstLoadFailing_aRefreshShowsThePlainLoadingLineNotTheMark() {
        // The first load can't read the assignments, so the Overview still has nothing after it.
        assignmentsFailing = true
        val firstLoad = CompletableDeferred<Unit>().also { assignmentsGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertIsDisplayed()
        firstLoad.complete(Unit)
        waitFor("the first load") { !viewModel.state.loading && viewModel.connectedLoadFinished }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(NOT_AVAILABLE_LINE).assertIsDisplayed()
        instrumentation.runOnMainSync { viewModel.dismissMessage() }

        // A pull to refresh with nothing on screen yet: the plain loading line in the list, no mark.
        assignmentsFailing = false
        val refresh = CompletableDeferred<Unit>().also { assignmentsGate = it }
        instrumentation.runOnMainSync { viewModel.refresh() }
        waitFor("the refresh to start") { viewModel.state.loading }
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertDoesNotExist()
        composeRule.onNode(hasText(LOADING_LINE) and hasAnyAncestor(hasTestTag(ASSIGNMENTS_PULL_TO_REFRESH_TAG)))
            .assertIsDisplayed()

        // The assignments arrive in the list as before.
        refresh.complete(Unit)
        waitFor("the refresh to finish") { !viewModel.state.loading }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertDoesNotExist()
    }

    @Test
    fun savedCopy_opensAtOnceWithNoMarkWhileWordPressAnswers() {
        // A first load leaves a copy of the Overview on the phone.
        showApp()
        val first = showNewViewModel()
        waitFor("the first load") { !first.state.loading && first.connectedLoadFinished }
        val savedCopies = OfflineSnapshotStore(context)
        waitFor("the saved copy") { savedCopies.load(deviceId, OfflineSnapshotStore.Kind.ASSIGNMENTS) != null }

        // The app opens again while WordPress is slow to answer. Frame by frame, the copy replaces
        // the loading line at once (not in a fade), and the mark never shows.
        val answer = CompletableDeferred<Unit>().also { assignmentsGate = it }
        val second = newViewModel()
        // The connection itself is read before the frames are counted: this is about the copy.
        second.awaitConnectionRead()
        composeRule.mainClock.autoAdvance = false
        instrumentation.runOnMainSync { shown = second }
        var framesWithBoth = 0
        val deadline = SystemClock.uptimeMillis() + WAIT_MILLIS
        while (true) {
            composeRule.mainClock.advanceTimeByFrame()
            assertFalse("The mark must not show before a saved copy", exists(STARTUP_MARK_TAG))
            val overview = composeRule.onAllNodesWithText(NEXT_PART_HEADING).fetchSemanticsNodes().isNotEmpty()
            val startup = exists(STARTUP_LOADING_TAG)
            if (overview && startup) framesWithBoth += 1
            if (overview && !startup) break
            assertTrue("Timed out waiting for the saved copy", SystemClock.uptimeMillis() < deadline)
            Thread.sleep(FRAME_PAUSE_MILLIS)
        }
        assertTrue("The copy must replace the line at once, not fade in ($framesWithBoth frames)", framesWithBoth <= 1)
        assertTrue("WordPress hasn't answered yet", second.state.loading)
        // The app, not the screen, remembers that the Overview has shown, so a rotation or a trip
        // to More while WordPress answers never brings the start-up screen back.
        assertTrue("The app must remember that the Overview has shown", second.state.startupScreenShown)
        composeRule.mainClock.autoAdvance = true
        answer.complete(Unit)
        waitFor("the reload") { !second.state.loading }
        assertFalse(exists(STARTUP_LOADING_TAG))
    }

    @Test
    fun scheduleStart_aPhoneWithoutAnOverviewShowsTheMarkOnTheSchedule() {
        // A phone paired with nothing but the schedule opens on it.
        scopes = SCHEDULE_SCOPES
        installServer()
        val firstLoad = CompletableDeferred<Unit>().also { scheduleGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }
        assertEquals(AppTab.SCHEDULE, viewModel.state.tab)
        waitFor("the mark") { exists(STARTUP_MARK_TAG) }
        composeRule.onNodeWithText(scheduleLoadMessage(loading = true)).assertIsDisplayed()
        composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG).assertDoesNotExist()

        firstLoad.complete(Unit)
        waitFor("the first load") { !viewModel.state.loading }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG).assertExists()
    }

    @Test
    fun administratorStart_aPhoneLinkedToNobodyOpensOnItsOverview() {
        DeviceSecurityPolicyProvider.installInstrumentationPolicy(
            object : DeviceSecurityPolicy {
                override fun isDeviceSecure() = true
            },
        )
        mode = DeviceMode.ADMIN
        scopes = SCHEDULE_SCOPES
        installServer()
        val firstLoad = CompletableDeferred<Unit>().also { scheduleGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }
        assertEquals(AppTab.ASSIGNMENTS, viewModel.state.tab)
        // It waits for the meetings: there are no assignments of its own to load.
        waitFor("the mark") { exists(STARTUP_MARK_TAG) }
        composeRule.onNodeWithText(scheduleLoadMessage(loading = true)).assertIsDisplayed()

        firstLoad.complete(Unit)
        waitFor("the first load") { !viewModel.state.loading }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText("Needs you").assertIsDisplayed()
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertDoesNotExist()
        composeRule.onNodeWithText(OWN_WEEK_HEADING).assertDoesNotExist()
    }

    @Test
    fun attendanceFirst_itsLoadEndingLeavesTheMarkUntilTheAssignmentsArrive() {
        // A phone that also has Attendance, which reads its own months when it is opened.
        scopes = ATTENDANCE_SCOPES
        installServer()
        val firstLoad = CompletableDeferred<Unit>().also { assignmentsGate = it }
        showApp()
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }
        waitFor("the mark") { exists(STARTUP_MARK_TAG) }

        // Attendance is opened while the Overview's first load runs, and its own load ends first
        // (this fake WordPress has no attendance to give).
        instrumentation.runOnMainSync { viewModel.selectTab(AppTab.ATTENDANCE) }
        waitFor("Attendance's load to end") { !viewModel.state.loading }
        assertFalse("The assignments are still on their way", viewModel.connectedLoadFinished)

        // Back on the Overview, the first load still runs, so the mark is still there.
        instrumentation.runOnMainSync { viewModel.selectTab(AppTab.ASSIGNMENTS) }
        composeRule.onNodeWithTag(STARTUP_MARK_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(ASSIGNMENTS_PULL_TO_REFRESH_TAG).assertDoesNotExist()

        // The assignments arrive and the Overview takes its place.
        firstLoad.complete(Unit)
        waitFor("the first load") { viewModel.connectedLoadFinished }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
    }

    @Test
    fun unlocking_theFirstLoadAfterALockedConnectionShowsTheMark() {
        // The app opens while the connection can't be read, as an administrator's can't while
        // Android is locked.
        val store = FakeSessionStore(session()).apply { locked = true }
        installServer(store)
        val firstLoad = CompletableDeferred<Unit>().also { assignmentsGate = it }
        showApp()
        val viewModel = showNewViewModel()
        assertTrue("The app must wait for Android to be unlocked", viewModel.state.connectionTemporarilyLocked)
        assertFalse(exists(STARTUP_LOADING_TAG))

        // Unlocked, the app comes back and loads for the first time: the mark, as when it opens.
        store.locked = false
        instrumentation.runOnMainSync { viewModel.onResume() }
        waitFor("the first load to start") { viewModel.state.loading }
        waitFor("the mark") { exists(STARTUP_MARK_TAG) }
        composeRule.onNodeWithText(LOADING_LINE).assertIsDisplayed()
        composeRule.onNodeWithTag(ASSIGNMENTS_PULL_TO_REFRESH_TAG).assertDoesNotExist()

        // The assignments arrive and the Overview takes its place.
        firstLoad.complete(Unit)
        waitFor("the first load") { !viewModel.state.loading && viewModel.connectedLoadFinished }
        waitFor("the mark to go") { !exists(STARTUP_LOADING_TAG) }
        composeRule.onNodeWithText(NEXT_PART_HEADING).assertIsDisplayed()
    }

    @Test
    fun largeText_theMarkAndLineFitASmallScreenInLightAndDarkAndScrollWhenShort() {
        var dark by mutableStateOf(false)
        var height by mutableStateOf(SMALL_SCREEN_HEIGHT)
        composeRule.setContent {
            LargeText {
                CongregationAssistantTheme(darkTheme = dark) {
                    Box(Modifier.requiredSize(SMALL_SCREEN_WIDTH, height).testTag(FRAME_TAG)) {
                        StartupLoading(message = LOADING_LINE, motion = StartupMotion.STILL)
                    }
                }
            }
        }
        for (darkTheme in listOf(false, true)) {
            composeRule.runOnIdle { dark = darkTheme }
            composeRule.waitForIdle()
            val frame = composeRule.onNodeWithTag(FRAME_TAG).getUnclippedBoundsInRoot()
            val mark = composeRule.onNodeWithTag(STARTUP_MARK_TAG).getUnclippedBoundsInRoot()
            val line = composeRule.onNodeWithText(LOADING_LINE).getUnclippedBoundsInRoot()
            assertWithin(mark, frame, "the mark")
            assertWithin(line, frame, "the loading line")
            assertTrue("The line $line must be under the mark $mark", line.top >= mark.bottom)
            // Nothing to scroll while it fits.
            composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assert(!hasScrollAction())

            // The theme's own background around the app's own mark, inside a ring of the theme's colour.
            val colors = if (darkTheme) DarkColors else LightColors
            val pixels = composeRule.onNodeWithTag(FRAME_TAG).captureToImage().toPixelMap()
            val theme = if (darkTheme) "dark" else "light"
            assertNear(colors.background, pixels.at(frame, frame.left + 4.dp, frame.top + 4.dp), "$theme background")
            val centreX = (mark.left + mark.right) / 2
            val centreY = (mark.top + mark.bottom) / 2
            assertNear(Color.White, pixels.at(frame, centreX, centreY + ICON_UNIT * BOARD_UNITS), "$theme mark's board")
            assertNear(BRAND_BLUE, pixels.at(frame, centreX, centreY + ICON_UNIT * DISC_UNITS), "$theme mark's disc")
            assertNear(
                colors.primary.copy(alpha = STARTUP_TRACK_ALPHA).compositeOver(colors.background),
                pixels.at(frame, centreX, centreY - RING_RADIUS),
                "$theme ring",
            )
        }

        // A short window, as with a phone on its side: the line scrolls into view, never cut off.
        composeRule.runOnIdle { height = SHORT_WINDOW_HEIGHT }
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG)
            .assert(hasScrollAction())
            .performScrollToNode(hasText(LOADING_LINE))
        val frame = composeRule.onNodeWithTag(FRAME_TAG).getUnclippedBoundsInRoot()
        assertWithin(composeRule.onNodeWithText(LOADING_LINE).getUnclippedBoundsInRoot(), frame, "the scrolled line")
    }

    @Test
    fun animationsOff_theMarkStandsStillAtOnceAndFollowsTheSettingWhileShowing() {
        // The test moves the clock itself, so the mark's endless motion runs frame by frame.
        composeRule.mainClock.autoAdvance = false
        var visible by mutableStateOf(false)
        var round by mutableIntStateOf(0)
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                key(round) {
                    Box(Modifier.requiredSize(240.dp).testTag(FRAME_TAG)) {
                        StartupLoading(message = LOADING_LINE, markVisible = visible)
                    }
                }
            }
        }
        composeRule.mainClock.advanceTimeByFrame()
        // While the phone's saved copy is read, the mark's place is empty.
        composeRule.onNodeWithTag(STARTUP_MARK_TAG).assertDoesNotExist()

        // Nothing saved: with animations on the mark fades in, then keeps moving.
        composeRule.runOnIdle { visible = true }
        composeRule.mainClock.advanceTimeByFrame()
        val starting = discPixel()
        composeRule.mainClock.advanceTimeBy(STARTUP_APPEAR_MILLIS + 100L)
        assertNear(BRAND_BLUE, discPixel(), "the disc once it has faded in")
        assertTrue(
            "The mark must fade in, not appear at once: its first frame was $starting",
            distance(starting, LightColors.background) < distance(BRAND_BLUE, LightColors.background) / 2,
        )
        val moving = frameBuffer()
        composeRule.mainClock.advanceTimeBy(MOTION_GAP_MILLIS)
        assertFalse("With animations on the mark must move", moving.contentEquals(frameBuffer()))

        // Android's animations turned off while it shows ("Remove animations"): it stands still at
        // once, as the ring without its arc.
        composeRule.runOnIdle { motion.scaleFactor = 0f }
        composeRule.mainClock.advanceTimeByFrame()
        val still = frameBuffer()
        composeRule.mainClock.advanceTimeBy(MOTION_GAP_MILLIS)
        assertTrue("With animations off the mark must not move", still.contentEquals(frameBuffer()))
        assertNear(BRAND_BLUE, discPixel(), "the still mark's disc")
        assertNear(
            LightColors.primary.copy(alpha = STARTUP_TRACK_ALPHA).compositeOver(LightColors.background),
            ringPixel(degreesFromTop = 60f),
            "the ring where a frozen arc would be",
        )

        // Shown afresh with animations off: whole in its first frame.
        composeRule.runOnIdle { round += 1 }
        composeRule.mainClock.advanceTimeByFrame()
        assertNear(BRAND_BLUE, discPixel(), "the still mark's disc in its first frame")
    }

    @Test
    fun startupGate_theLineStaysPutAndAShownScreenStaysAfterATripAwayAndARecreation() {
        // The first load runs throughout. What the gate reports is kept outside it, as the app
        // keeps it in AppViewModel, so it outlasts the gate itself.
        var readingSavedCopy by mutableStateOf(true)
        var screenShown by mutableStateOf(false)
        var nothingToShow by mutableStateOf(true)
        var onScreen by mutableStateOf(true)
        val restoration = StateRestorationTester(composeRule)
        restoration.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                if (onScreen) {
                    StartupGate(
                        phase = startupPhase(
                            startupLoad = true,
                            savedCopyPending = readingSavedCopy,
                            screenShown = screenShown,
                        ),
                        nothingToShow = nothingToShow,
                        message = LOADING_LINE,
                        onScreenShown = { screenShown = true },
                    ) {
                        Text("The screen", Modifier.testTag(SCREEN_TAG))
                    }
                }
            }
        }
        // While the saved copy is read: the line, with the mark's place empty.
        composeRule.onNodeWithTag(STARTUP_MARK_TAG).assertDoesNotExist()
        val line = composeRule.onNodeWithText(LOADING_LINE).getUnclippedBoundsInRoot()

        // The clock stays put from here, so the mark's minimum doesn't run out while it is checked.
        composeRule.mainClock.autoAdvance = false
        // Nothing saved: the mark appears above the line, which stays where it was.
        composeRule.runOnIdle { readingSavedCopy = false }
        composeRule.mainClock.advanceTimeByFrame()
        composeRule.mainClock.advanceTimeByFrame()
        composeRule.onNodeWithTag(STARTUP_MARK_TAG).assertIsDisplayed()
        assertEquals(line, composeRule.onNodeWithText(LOADING_LINE).getUnclippedBoundsInRoot())
        composeRule.runOnIdle { assertFalse("Only the screen itself counts as shown", screenShown) }

        // A card arrives before the arc has finished its turn: the mark stays, and the screen
        // is not reported yet.
        composeRule.runOnIdle { nothingToShow = false }
        composeRule.mainClock.advanceTimeByFrame()
        composeRule.onNodeWithTag(STARTUP_MARK_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(SCREEN_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertFalse("The screen waits out the mark's turn", screenShown) }

        // One turn of the arc later, the screen takes over and the gate says so.
        composeRule.mainClock.advanceTimeBy(STARTUP_MIN_DISPLAY_MILLIS.toLong())
        composeRule.mainClock.advanceTimeByFrame()
        composeRule.onNodeWithTag(SCREEN_TAG).assertIsDisplayed()
        // Let the hand-off's fade finish before checking the loading view is gone.
        composeRule.mainClock.autoAdvance = true
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertDoesNotExist()
        composeRule.runOnIdle { assertTrue("The gate must report the shown screen", screenShown) }

        // The card is dismissed while the load still runs: the screen stays, without the mark.
        composeRule.runOnIdle { nothingToShow = true }
        composeRule.onNodeWithTag(SCREEN_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertDoesNotExist()

        // A trip to More and back takes the gate away and brings a new one: the screen stays.
        composeRule.runOnIdle { onScreen = false }
        composeRule.onNodeWithTag(SCREEN_TAG).assertDoesNotExist()
        composeRule.runOnIdle { onScreen = true }
        composeRule.onNodeWithTag(SCREEN_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertDoesNotExist()

        // So does a rotation or a theme change, which builds the screens again.
        restoration.emulateSavedInstanceStateRestore()
        composeRule.onNodeWithTag(SCREEN_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(STARTUP_LOADING_TAG).assertDoesNotExist()
    }

    /** The app, as MainActivity shows it; [largeText] doubles the text. */
    private fun showApp(largeText: Boolean = false) {
        composeRule.setContent {
            val density = LocalDensity.current
            val fontScale = if (largeText) 2f else density.fontScale
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale)) {
                CongregationAssistantTheme {
                    shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
                }
            }
        }
    }

    @Composable
    private fun LargeText(content: @Composable () -> Unit) {
        val density = LocalDensity.current
        CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = 2f)) { content() }
    }

    private fun installServer(sessionStore: MobileSessionStore = FakeSessionStore(session())) {
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = sessionStore,
                keyManager = FakeSigningKey,
                transport = { request ->
                    val path = Uri.parse(request.url).path.orEmpty()
                    if (path.endsWith("/assignments")) assignmentsGate?.await()
                    if (path.endsWith("/schedule")) scheduleGate?.await()
                    if (path.endsWith("/hall-duties")) restGate?.await()
                    respond(request)
                },
            ),
        )
    }

    /** A session store whose first read waits for [read], as Android's Keystore can on a cold start. */
    private class SlowSessionStore(
        private val inner: MobileSessionStore,
        private val read: CountDownLatch,
    ) : MobileSessionStore by inner {
        override fun load(): MobileSession? {
            read.await(WAIT_MILLIS, TimeUnit.MILLISECONDS)
            return inner.load()
        }
    }

    private fun newViewModel(): AppViewModel {
        val store = ViewModelStore().also(stores::add)
        lateinit var viewModel: AppViewModel
        instrumentation.runOnMainSync {
            val factory = ViewModelProvider.AndroidViewModelFactory.getInstance(
                context.applicationContext as Application,
            )
            viewModel = ViewModelProvider(store, factory)[AppViewModel::class.java]
        }
        return viewModel
    }

    private fun showNewViewModel(awaitConnectionRead: Boolean = true): AppViewModel {
        val viewModel = newViewModel()
        if (awaitConnectionRead) viewModel.awaitConnectionRead()
        instrumentation.runOnMainSync { shown = viewModel }
        composeRule.waitForIdle()
        return viewModel
    }

    private fun exists(tag: String): Boolean = composeRule.onAllNodesWithTag(tag).fetchSemanticsNodes().isNotEmpty()

    private fun waitFor(description: String, condition: () -> Boolean) {
        try {
            composeRule.waitUntil(WAIT_MILLIS, condition)
        } catch (timeout: Throwable) {
            throw AssertionError("Timed out waiting for $description", timeout)
        }
    }

    private fun assertWithin(inner: DpRect, outer: DpRect, what: String) {
        assertTrue(
            "$what $inner must be wholly inside $outer",
            inner.left >= outer.left && inner.top >= outer.top &&
                inner.right <= outer.right && inner.bottom <= outer.bottom,
        )
    }

    private fun distance(a: Color, b: Color): Float =
        maxOf(abs(a.red - b.red), abs(a.green - b.green), abs(a.blue - b.blue))

    private fun assertNear(expected: Color, actual: Color, what: String) {
        assertTrue("$what: expected $expected, found $actual", distance(expected, actual) <= COLOR_TOLERANCE)
    }

    /** The pixel at ([x], [y]) in the root, from a capture of [frame]. */
    private fun PixelMap.at(frame: DpRect, x: Dp, y: Dp): Color = with(composeRule.density) {
        this@at[(x - frame.left).roundToPx(), (y - frame.top).roundToPx()]
    }

    /** A pixel of the mark, [dx] and [dy] from its centre. */
    private fun markPixel(dx: Dp, dy: Dp): Color {
        val frame = composeRule.onNodeWithTag(FRAME_TAG).getUnclippedBoundsInRoot()
        val mark = composeRule.onNodeWithTag(STARTUP_MARK_TAG).getUnclippedBoundsInRoot()
        val pixels = composeRule.onNodeWithTag(FRAME_TAG).captureToImage().toPixelMap()
        return pixels.at(frame, (mark.left + mark.right) / 2 + dx, (mark.top + mark.bottom) / 2 + dy)
    }

    /** The blue disc below the mark's white board: it contrasts strongly with the background. */
    private fun discPixel(): Color = markPixel(0.dp, ICON_UNIT * DISC_UNITS)

    /** The ring, [degreesFromTop] clockwise from twelve o'clock. */
    private fun ringPixel(degreesFromTop: Float): Color {
        val angle = Math.toRadians(degreesFromTop.toDouble())
        return markPixel(RING_RADIUS * sin(angle).toFloat(), -RING_RADIUS * cos(angle).toFloat())
    }

    private fun frameBuffer(): IntArray = composeRule.onNodeWithTag(FRAME_TAG).captureToImage().toPixelMap().buffer

    /** The profile, the schedule and the publisher's assignment; any other request is an older plugin's 404. */
    private fun respond(request: MobileHttpRequest): MobileHttpResponse {
        val uri = Uri.parse(request.url)
        val path = uri.path.orEmpty()
        val from = uri.getQueryParameter("from").orEmpty()
        val to = uri.getQueryParameter("to").orEmpty()
        return when {
            loginEnded -> MobileHttpResponse(401, """{"code":"clm_mobile_auth_failed","message":"Connect this phone again."}""")
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") -> MobileHttpResponse(200, schedule(from, to))
            path.endsWith("/assignments") && assignmentsFailing ->
                MobileHttpResponse(500, """{"code":"internal_error","message":"Please try again."}""")
            path.endsWith("/assignments") -> MobileHttpResponse(200, assignments(from, to))
            else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
        }
    }

    private fun session(): MobileSession = MobileSession(
        server = SERVER,
        deviceId = deviceId,
        mode = mode,
        scopes = scopes,
        accessToken = "access-token",
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private fun profile(): String = JSONObject()
        .put("deviceId", deviceId)
        .put("mode", mode.wireValue)
        .put("scopes", JSONArray(scopes))
        .put("participant", JSONObject().put("participantId", PUBLISHER).put("displayName", "Ruth Reader"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .apply {
            if (!privacyNoticeWaits) return@apply
            val notice = JSONObject().put("revision", 3).put("text", "How we use your information").put("buttonLabel", "I have read it")
            put("privacyNotice", notice)
        }
        .toString()

    private fun terminology(): JSONObject = JSONObject()
        .put("midweekMeetingLabel", "Thursday meeting")
        .put("weekendMeetingLabel", "Sunday meeting")
        .put("publicTalkLabel", "Public talk")

    /** Next week's meeting, where Ruth reads at the Congregation Bible Study. */
    private fun schedule(from: String, to: String): String {
        val meeting = nextMeeting.toString()
        val sunday = nextMonday.plusDays(6).toString()
        val reader = JSONObject()
            .put("id", "a-reader")
            .put("role", "reader")
            .put("participantId", PUBLISHER)
            .put("displayName", "Ruth Reader")
        val part = JSONObject()
            .put("id", "part-cbs")
            .put("section", "living")
            .put("partNumber", 1)
            .put("title", "Congregation Bible Study")
            .put("duration", 30)
            .put("partType", "part-cbs")
            .put("requiresAssistant", false)
            .put("delegated", false)
            .put("songNumber", JSONObject.NULL)
            .put("startTimeOverride", JSONObject.NULL)
            .put("assignments", JSONArray().put(reader))
            .put(
                "assignmentSlots",
                JSONArray().put(
                    JSONObject()
                        .put("role", "reader")
                        .put("assignment", reader)
                        .put("canChange", false)
                        .put("canClear", false)
                        .put("actionReasonCode", JSONObject.NULL)
                        .put("actionReason", JSONObject.NULL),
                ),
            )
        val week = JSONObject()
            .put("id", "week-next")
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
            .put("parts", JSONArray().put(part))
            .put("supportAssignments", JSONArray())
        return JSONObject()
            .put("contractVersion", 2)
            .put("congregationName", "Riverside Congregation")
            .put("from", from)
            .put("to", to)
            .put("today", today.toString())
            .put("timezone", SITE_ZONE.id)
            .put("canManagePublicTalks", false)
            .put("canExportPublicTalks", false)
            .put("terminology", terminology())
            .put("weeks", JSONArray().put(week))
            .put("serviceAssignments", JSONArray())
            .put("publicTalks", JSONArray())
            .toString()
    }

    /** Ruth's one assignment, with the Overview id WordPress gives it. */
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
                        .put("upcoming", if (nothingAssigned) 0 else 1)
                        .put("past", 0)
                        .put("cancelled", 0)
                        .put("total", if (nothingAssigned) 0 else 1),
                )
                .put(
                    "items",
                    JSONArray().put(
                        JSONObject()
                            .put("id", "meeting:a-reader")
                            .put("occurrenceDate", nextMeeting.toString())
                            .put("type", "meeting_part")
                            .put("title", "Congregation Bible Study")
                            .put("role", "reader")
                            .put("roleLabel", "Reader")
                            .put("status", "active")
                            .put("contextLabel", "Thursday meeting")
                            .put("rescheduled", false)
                            .put("circuitVisit", false)
                            .put("previousDate", JSONObject.NULL)
                            .put("bucket", "upcoming")
                            .put("revision", "c".repeat(64)),
                    ),
                ),
        )
        .apply { if (nothingAssigned) getJSONObject("overview").put("items", JSONArray()) }
        .toString()

    /** Compose's MotionDurationScale, which the tests set as Android's animation setting would. */
    private class TestMotionDurationScale : MotionDurationScale {
        override var scaleFactor by mutableFloatStateOf(1f)
    }

    private companion object {
        val LOADING_LINE = assignmentsLoadMessage(loading = true)
        val NOT_AVAILABLE_LINE = assignmentsLoadMessage(loading = false)
        const val NOTHING_COMING_UP = "Nothing coming up"
        const val FRAME_TAG = "startup-frame"
        const val SCREEN_TAG = "startup-screen"
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        const val PUBLISHER = "p-ruth"
        val OVERVIEW_SCOPES = listOf("assignments:self", "schedule:read")
        val SCHEDULE_SCOPES = listOf("schedule:read")
        val ATTENDANCE_SCOPES = OVERVIEW_SCOPES + "attendance:read"
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L

        /** How often the fast read is tried: which thread is first differs from start to start. */
        const val FAST_STARTS = 20

        /** A connect link from outside; a connected phone does not read what it holds. */
        const val CONNECT_LINK = "https://example.org/clm/connect/#c=CODE&r=/wp-json/clm-mobile/v1"
        const val FRAME_PAUSE_MILLIS = 10L

        /** About the room a small phone leaves between the header and the bottom bar at large text. */
        val SMALL_SCREEN_WIDTH = 320.dp
        val SMALL_SCREEN_HEIGHT = 480.dp
        val SHORT_WINDOW_HEIGHT = 140.dp

        /** The ring's centre line and the icon's disc, from the mark's own sizes. */
        val RING_RADIUS = STARTUP_MARK_SIZE / 2 - STARTUP_RING_STROKE / 2
        private val DISC_RADIUS = RING_RADIUS - STARTUP_RING_STROKE / 2 - STARTUP_RING_GAP

        /** One unit of the launcher icon at the mark's size: the disc is LAUNCHER_DISC_UNITS across. */
        val ICON_UNIT = DISC_RADIUS * 2 / LAUNCHER_DISC_UNITS

        /** Below the icon's centre: its white board (y 73 of 108), then its blue disc (y 92). */
        const val BOARD_UNITS = 19
        const val DISC_UNITS = 38

        /** The disc's colour in res/drawable/ic_launcher.xml, which draws the mark. */
        val BRAND_BLUE = Color(0xFF0E4C8A)
        const val COLOR_TOLERANCE = 0.03f
        const val MOTION_GAP_MILLIS = 350L
    }
}
