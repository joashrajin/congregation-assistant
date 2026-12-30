package za.org.congregationassistant

import android.accessibilityservice.AccessibilityService
import android.accessibilityservice.AccessibilityServiceInfo
import android.app.Application
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.ParcelFileDescriptor
import android.os.SystemClock
import android.view.accessibility.AccessibilityNodeInfo
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.TemporalAdjusters
import kotlinx.coroutines.CompletableDeferred
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.FixMethodOrder
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.junit.runners.MethodSorters
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.NotificationAccess
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationContract
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.appDialogOpen
import za.org.congregationassistant.ui.components.STARTUP_LOADING_TAG
import za.org.congregationassistant.ui.screens.NOTIFICATIONS_CARD_TAG
import za.org.congregationassistant.ui.screens.NOTIFICATIONS_OFF_CARD_TAG
import za.org.congregationassistant.ui.screens.NOTIFICATIONS_OFF_OPEN_SETTINGS_TAG
import za.org.congregationassistant.ui.screens.NOTIFICATIONS_STATUS_TAG
import za.org.congregationassistant.ui.screens.NotificationsCardAction
import za.org.congregationassistant.ui.screens.SETTINGS_PULL_TO_REFRESH_TAG
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The real app, connected through a fake server, against Android's own
 * notification dialog. On Android 13 and later the tests tap the dialog's
 * buttons; on Android 10 to 12 they check that nothing is ever asked.
 *
 * Android ends the app's process when a granted runtime permission is taken
 * back, so these tests can't revoke one. They need notifications not yet
 * allowed for the debug app when they start: Gradle's connected run installs
 * it fresh, and this class runs before the notification tests that grant the
 * permission. For a run on an existing install, first run
 * `adb shell pm revoke com.congregation_assistant.debug android.permission.POST_NOTIFICATIONS`.
 * Refusals, including two made "before the update", are set and undone with
 * permission flags, which needs no revoke. The test that allows notifications
 * runs after the ones that need them not yet allowed, and the tests after it
 * are a phone connecting again with them allowed.
 */
@RunWith(AndroidJUnit4::class)
@FixMethodOrder(MethodSorters.NAME_ASCENDING)
class NotificationPermissionTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val automation get() = instrumentation.uiAutomation
    private val askingAndroid13 = Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)
    private val noticesShown = java.util.concurrent.CopyOnWriteArrayList<String>()

    /** Holds the assignments request until the test lets it through, so a first load can be slow. */
    @Volatile
    private var assignmentsGate: CompletableDeferred<Unit>? = null

    /**
     * While set, the fake server answers every assignments request with an error,
     * including any from a reminder check still running from an earlier test.
     */
    @Volatile
    private var assignmentsFailing = false

    @Before
    fun setUp() {
        automation.serviceInfo = automation.serviceInfo.apply {
            flags = flags or AccessibilityServiceInfo.FLAG_REPORT_VIEW_IDS
        }
        resetNotificationState()
        composeRule.setContent {
            CongregationAssistantTheme {
                shown?.let { viewModel ->
                    key(viewModel) {
                        // Notices close by themselves after a few seconds, which the test clock
                        // skips, so record each one the app shows.
                        LaunchedEffect(viewModel) {
                            snapshotFlow { viewModel.state.notice }.collect { notice ->
                                if (notice != null) noticesShown += notice
                            }
                        }
                        CongregationAssistantApp(viewModel)
                    }
                }
            }
        }
    }

    @After
    fun tearDown() {
        assignmentsGate?.complete(Unit)
        assignmentsGate = null
        assignmentsFailing = false
        instrumentation.runOnMainSync {
            shown = null
            stores.forEach(ViewModelStore::clear)
        }
        resetNotificationState()
        MobileApiProvider.clearInstrumentationInstance()
    }

    @Test
    fun firstAsk_afterConnectingOnceThenFromSettingsUntilAndroidStopsAskingThenItsSettings() {
        installClient(participantSession())
        var viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)

        if (!askingAndroid13) {
            // Android 10 to 12 have no dialog: nothing is asked, now or later.
            assertNoPermissionDialog()
            assertFalse("Nothing may be requested before Android 13", NotificationPromptStore(context).asked())
            // Nothing is recorded either, so an update to Android 13 still gets the one-time ask.
            assertFalse(NotificationPromptStore(context).askedOnConnection())
            assertFalse(viewModel.state.notificationAccess.askedOnConnection)
            assertEquals(NotificationAccess.ALLOWED, viewModel.state.notificationAccess.status)
            // An existing connection keeps its reminder choices.
            assertNoRemindersOn(viewModel)
            openNotificationsCard(viewModel)
            composeRule.onNodeWithTag(NOTIFICATIONS_STATUS_TAG).assertTextEquals("Allowed")
            composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).assertDoesNotExist()
            return
        }

        assertNotificationsNotYetAllowed()
        // 1. Once connected and loaded, Android's dialog shows by itself.
        tapPermissionDialog(allow = false)
        assertTrue(viewModel.state.notificationAccess.askedOnConnection)
        waitFor("Android to allow another ask") {
            viewModel.state.notificationAccess.status == NotificationAccess.ASK
        }
        // Refusing turns nothing on, and Android can still ask, so there is no card about its settings.
        assertNoRemindersOn(viewModel)
        assertFalse(viewModel.state.notificationAccess.offerSettingsCard)

        // 2. Opening the app again never asks by itself again.
        viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        assertNoPermissionDialog()
        assertFalse(viewModel.state.notificationAccess.askedThisRun)

        // 3. Settings asks again while Android will still show its dialog.
        openNotificationsCard(viewModel)
        composeRule.onNodeWithTag(NOTIFICATIONS_STATUS_TAG).assertTextEquals("Off")
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).performClick()
        tapPermissionDialog(allow = false)

        // 4. After a second refusal Android stops asking, so Settings opens Android's page.
        waitFor("Settings to offer Android's settings") {
            viewModel.state.notificationAccess.status == NotificationAccess.REFUSED
        }
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).assertDoesNotExist()
        composeRule.onNodeWithTag(NotificationsCardAction.OPEN_SETTINGS.tag).performClick()
        waitFor("Android's settings to open", app = false) { activeWindowPackage() == SETTINGS_PACKAGE }

        // While the person is there, Android's state changes; the card follows it on the way back.
        shell("pm clear-permission-flags ${context.packageName} ${ParticipantNotificationContract.PERMISSION} user-fixed")
        automation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_BACK)
        waitFor("the app to come back", app = false) { activeWindowPackage() == context.packageName }
        waitFor("the card to offer the dialog again") {
            viewModel.state.notificationAccess.status == NotificationAccess.ASK
        }
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).assertExists()
        assertNoRemindersOn(viewModel)
    }

    @Test
    fun firstAsk_refusedTwiceBeforeTheUpdateGetsAOneTimeCard() {
        if (askingAndroid13) {
            assertNotificationsNotYetAllowed()
            // Two "Don't allow"s before this version: Android won't show its dialog again.
            shell(
                "pm set-permission-flags ${context.packageName} " +
                    "${ParticipantNotificationContract.PERMISSION} user-set user-fixed",
            )
        }
        installClient(participantSession())
        var viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)

        if (!askingAndroid13) {
            // Android 10 to 12 allow notifications already and have no dialog: no card either.
            assertNoPermissionDialog()
            assertFalse(viewModel.state.notificationAccess.offerSettingsCard)
            waitForStartupMarkToGo()
            composeRule.onNodeWithTag(NOTIFICATIONS_OFF_CARD_TAG).assertDoesNotExist()
            return
        }

        // Android answered no without showing anything, so the Overview says where to turn them on.
        waitFor("the one-time card") { viewModel.state.notificationAccess.offerSettingsCard }
        assertTrue(viewModel.state.notificationAccess.askedOnConnection)
        assertNoPermissionDialog()
        // The app can't tell this from a dialog closed with Back, which Android doesn't count,
        // so it doesn't say Android won't ask: asking from Settings tries first.
        assertEquals(NotificationAccess.ASK, viewModel.state.notificationAccess.status)
        waitForStartupMarkToGo()
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_CARD_TAG).assertExists()
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_OPEN_SETTINGS_TAG).performScrollTo().performClick()
        waitFor("Android's settings to open", app = false) { activeWindowPackage() == SETTINGS_PACKAGE }
        automation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_BACK)
        waitFor("the app to come back", app = false) { activeWindowPackage() == context.packageName }

        // Used once, it is gone, and the next open shows neither the card nor the dialog.
        waitFor("the card to go") { !viewModel.state.notificationAccess.offerSettingsCard }
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_CARD_TAG).assertDoesNotExist()
        viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        assertNoPermissionDialog()
        assertFalse(viewModel.state.notificationAccess.offerSettingsCard)
        waitForStartupMarkToGo()
        composeRule.onNodeWithTag(NOTIFICATIONS_OFF_CARD_TAG).assertDoesNotExist()
        // Settings asks; Android shows nothing again, so the app opens Android's settings instead.
        openNotificationsCard(viewModel)
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).performClick()
        waitFor("Android's settings to open", app = false) { activeWindowPackage() == SETTINGS_PACKAGE }
        automation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_BACK)
        waitFor("the app to come back", app = false) { activeWindowPackage() == context.packageName }
        composeRule.waitForIdle()
        assertFalse(viewModel.state.notificationAccess.offerSettingsCard)
    }

    @Test
    fun firstAsk_closedWithBackStillLetsSettingsAsk() {
        installClient(participantSession())
        val viewModel = showNewViewModel()
        waitForFirstLoad(viewModel)
        if (!askingAndroid13) {
            assertNoPermissionDialog()
            return
        }

        assertNotificationsNotYetAllowed()
        // The one-time dialog shows, and Back closes it unanswered, which Android doesn't count.
        waitFor("Android's notification dialog", app = false) { permissionButton(ALLOW_BUTTON) != null }
        automation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_BACK)
        waitFor("the app to come back", app = false) {
            permissionButton(ALLOW_BUTTON) == null && activeWindowPackage() == context.packageName
        }
        // Like an ask Android didn't show, it gets the one-time card...
        waitFor("the one-time card") { viewModel.state.notificationAccess.offerSettingsCard }
        // ...but Android would still show its dialog, so Settings doesn't say it won't.
        assertEquals(NotificationAccess.ASK, viewModel.state.notificationAccess.status)
        openNotificationsCard(viewModel)
        composeRule.onNodeWithTag(NotificationsCardAction.OPEN_SETTINGS.tag).assertDoesNotExist()
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).performClick()
        // Android shows its dialog again, and a refusal there leaves the person in the app.
        tapPermissionDialog(allow = false)
        assertEquals(context.packageName, activeWindowPackage())
        waitFor("Android to allow another ask") {
            viewModel.state.notificationAccess.status == NotificationAccess.ASK
        }
    }

    @Test
    fun firstAsk_neverFollowsADialogAskedForDuringTheFirstLoad() {
        val gate = CompletableDeferred<Unit>().also { assignmentsGate = it }
        installClient(participantSession())
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }
        if (askingAndroid13) {
            // While the first load waits, the person allows notifications from Settings and refuses.
            assertNotificationsNotYetAllowed()
            openNotificationsCard(viewModel)
            composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).performClick()
            tapPermissionDialog(allow = false)
            assertTrue("The first load must still be running", viewModel.state.loading)
        }
        gate.complete(Unit)
        waitForFirstLoad(viewModel)

        // Android would still ask, but that dialog took the one-time ask's place.
        assertNoPermissionDialog()
        if (askingAndroid13) {
            assertTrue(viewModel.state.notificationAccess.askedOnConnection)
            assertEquals(NotificationAccess.ASK, viewModel.state.notificationAccess.status)
        }
    }

    @Test
    fun firstAsk_waitsWhileADialogIsOpenOnTheScreen() {
        val gate = CompletableDeferred<Unit>().also { assignmentsGate = it }
        installClient(participantSession())
        val viewModel = showNewViewModel()
        waitFor("the first load to start") { viewModel.state.loading }
        // During the first load the person opens Settings' open-source notices, a dialog Settings keeps to itself.
        openNotificationsCard(viewModel)
        settingsList().performScrollToNode(hasText("Open-source licenses"))
        composeRule.onNodeWithText("Open-source licenses").performClick()
        composeRule.onNode(isDialog()).assertExists()
        gate.complete(Unit)
        waitForFirstLoad(viewModel)

        // Android's dialog waits for it, so a tap meant for the app's dialog can't land on Allow.
        assertNoPermissionDialog()
        composeRule.onNode(hasText("Close") and hasAnyAncestor(isDialog())).performClick()
        if (askingAndroid13) {
            // With the app's dialog closed, Android's shows.
            waitFor("the one-time ask") { viewModel.state.notificationAccess.askedOnConnection }
            tapPermissionDialog(allow = false)
        } else {
            assertNoPermissionDialog()
        }
    }

    @Test
    fun newConnection_allowingNotificationsStartsWithTheDayBeforeAndOnTheDay() {
        installClient(session = null)
        val viewModel = showNewViewModel()
        instrumentation.runOnMainSync {
            viewModel.pair(SERVER, "a".repeat(43), DeviceMode.PARTICIPANT, "Test phone")
        }
        waitForFirstLoad(viewModel)

        if (askingAndroid13) {
            assertNotificationsNotYetAllowed()
            try {
                waitFor("the one-time ask") { viewModel.state.notificationAccess.askedOnConnection }
            } catch (timeout: AssertionError) {
                throw AssertionError(
                    "${timeout.message}: ${viewModel.state.notificationAccess}, " +
                        "dialogOpen=${viewModel.state.appDialogOpen()}, prompts asked=" +
                        "${NotificationPromptStore(context).asked()}",
                )
            }
            tapPermissionDialog(allow = true)
        } else {
            // Android 10 to 12 already allow notifications and have no dialog.
            assertNoPermissionDialog()
            assertFalse("Nothing may be requested before Android 13", NotificationPromptStore(context).asked())
        }

        waitFor("the two reminders to be on") {
            viewModel.state.reminders.oneDayBeforeEnabled && viewModel.state.reminders.dailyEnabled
        }
        assertFalse(viewModel.state.reminders.sevenDaysBeforeEnabled)
        assertFalse(viewModel.state.reminders.weeklyEnabled)
        waitFor("the reminders notice") { REMINDER_DEFAULTS_NOTICE in noticesShown }
        // It is a confirmation, so it closes by itself.
        waitFor("the reminders notice to close") { viewModel.state.notice == null }
        composeRule.onNodeWithText(REMINDER_DEFAULTS_NOTICE).assertDoesNotExist()
        assertEquals(NotificationAccess.ALLOWED, viewModel.state.notificationAccess.status)
        openNotificationsCard(viewModel)
        composeRule.onNodeWithTag(NOTIFICATIONS_STATUS_TAG).assertTextEquals("Allowed")
        composeRule.onNodeWithTag(NotificationsCardAction.ALLOW.tag).assertDoesNotExist()
    }

    @Test
    fun newConnection_startingRemindersWaitForALoadThatReadsTheAssignments() {
        // After the test that allows notifications: a phone connecting with them allowed.
        assignmentsFailing = true
        installClient(session = null)
        var viewModel = showNewViewModel()
        instrumentation.runOnMainSync {
            viewModel.pair(SERVER, "a".repeat(43), DeviceMode.PARTICIPANT, "Test phone")
        }
        waitForFirstLoad(viewModel)
        // Run on its own, notifications aren't allowed yet: allowing them in the dialog waits the same way.
        if (askingAndroid13 && !permissionGranted()) tapPermissionDialog(allow = true)

        // The first load couldn't read the assignments, so whether the plugin sends "1 day before"
        // is unknown: nothing turns on yet, and the reminders stay due with the connection.
        assertNoRemindersOn(viewModel)
        assertTrue(ParticipantNotificationCoordinator(context).reminderDefaultsDue())

        // Android ends the app before another load; the next start reads them and turns on both.
        endApp()
        assignmentsFailing = false
        viewModel = showNewViewModel()
        waitFor("the two reminders to be on") {
            viewModel.state.reminders.oneDayBeforeEnabled && viewModel.state.reminders.dailyEnabled
        }
        assertFalse(viewModel.state.reminders.sevenDaysBeforeEnabled)
        assertFalse(viewModel.state.reminders.weeklyEnabled)
        waitFor("the reminders notice") { REMINDER_DEFAULTS_NOTICE in noticesShown }
        assertFalse(ParticipantNotificationCoordinator(context).reminderDefaultsDue())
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

    /**
     * A start-up mark that appeared stays for one turn of its arc after the first load
     * (STARTUP_MIN_DISPLAY_MILLIS); the Overview's cards are drawn only once it has gone.
     * Only while the app is in front: Android's own screens can stop it.
     */
    private fun waitForStartupMarkToGo() {
        waitFor("the start-up mark to go") {
            composeRule.onAllNodesWithTag(STARTUP_LOADING_TAG).fetchSemanticsNodes().isEmpty()
        }
    }

    private fun waitForFirstLoad(viewModel: AppViewModel) {
        try {
            waitFor("the first load after connecting") {
                viewModel.state.session != null && !viewModel.state.loading && viewModel.connectedLoadFinished
            }
        } catch (timeout: AssertionError) {
            val state = viewModel.state
            throw AssertionError(
                "${timeout.message}: session=${state.session != null}, pairing=${state.pairing}, " +
                    "loading=${state.loading}, loadFinished=${viewModel.connectedLoadFinished}, error=${state.error}",
            )
        }
    }

    /** As if Android ended the app: its view models go, with any load still running. */
    private fun endApp() {
        instrumentation.runOnMainSync {
            shown = null
            stores.forEach(ViewModelStore::clear)
            stores.clear()
        }
        composeRule.waitForIdle()
    }

    private fun openNotificationsCard(viewModel: AppViewModel) {
        instrumentation.runOnMainSync {
            // The fake server's missing routes leave an error banner; they go first, so the
            // card is easy to reach on a small screen with large text.
            viewModel.dismissMessage()
            viewModel.selectTab(AppTab.SETTINGS)
        }
        composeRule.waitForIdle()
        settingsList().performScrollToNode(hasTestTag(NOTIFICATIONS_CARD_TAG))
    }

    private fun settingsList() =
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(SETTINGS_PULL_TO_REFRESH_TAG)))

    private fun assertNoRemindersOn(viewModel: AppViewModel) {
        val reminders = viewModel.state.reminders
        assertFalse(
            "No reminder may be turned on",
            reminders.sevenDaysBeforeEnabled ||
                reminders.oneDayBeforeEnabled ||
                reminders.dailyEnabled ||
                reminders.weeklyEnabled,
        )
    }

    private fun assertNotificationsNotYetAllowed() {
        assertFalse(
            "Notifications are already allowed for ${context.packageName}; this test needs a fresh " +
                "install or `adb shell pm revoke ${context.packageName} " +
                "${ParticipantNotificationContract.PERMISSION}` before the run.",
            permissionGranted(),
        )
    }

    /** Waits for Android's dialog, taps Allow or Don't allow, and waits for the app to return. */
    private fun tapPermissionDialog(allow: Boolean) {
        waitFor("Android's notification dialog", app = false) { permissionButton(ALLOW_BUTTON) != null }
        val button = if (allow) {
            permissionButton(ALLOW_BUTTON)
        } else {
            permissionButton(DENY_BUTTON, DENY_AND_DONT_ASK_AGAIN_BUTTON)
        }
        assertTrue("The dialog's button could be pressed", button?.performAction(AccessibilityNodeInfo.ACTION_CLICK) == true)
        waitFor("the app to come back", app = false) {
            permissionButton(ALLOW_BUTTON) == null && activeWindowPackage() == context.packageName
        }
        composeRule.waitForIdle()
    }

    private fun assertNoPermissionDialog() {
        val end = SystemClock.uptimeMillis() + NO_DIALOG_WATCH_MILLIS
        while (SystemClock.uptimeMillis() < end) {
            // Let the app recompose and run its effects, so a wrong ask would show here.
            composeRule.waitForIdle()
            assertNull("Android's notification dialog must not show", permissionButton(ALLOW_BUTTON, DENY_BUTTON))
            Thread.sleep(POLL_MILLIS)
        }
    }

    private fun permissionButton(vararg names: String): AccessibilityNodeInfo? = readActiveWindow { root ->
        PERMISSION_CONTROLLERS.firstNotNullOfOrNull { controller ->
            names.firstNotNullOfOrNull { name ->
                root?.findAccessibilityNodeInfosByViewId("$controller:id/$name")?.firstOrNull()
            }
        }
    }

    private fun activeWindowPackage(): String? = readActiveWindow { root -> root?.packageName?.toString() }

    /**
     * Reads the window in front. When it closes during the read, Android's accessibility client can
     * throw a NullPointerException of its own (seen once on API 35, 2026-12-22). That says nothing of
     * what is in front, so it is read again; it never counts as "no dialog", and one that goes on
     * failing fails the test.
     */
    private fun <T> readActiveWindow(read: (AccessibilityNodeInfo?) -> T): T {
        repeat(ACTIVE_WINDOW_READS - 1) {
            try {
                return read(automation.rootInActiveWindow)
            } catch (_: NullPointerException) {
                Thread.sleep(POLL_MILLIS)
            }
        }
        return read(automation.rootInActiveWindow)
    }

    /**
     * Waits for [condition]. The test's Compose clock moves only when the test
     * syncs with it, so a wait on the app lets it recompose and run its effects;
     * a wait on Android's own screens ([app] false) doesn't, since the app may be
     * stopped behind them.
     */
    private fun waitFor(description: String, app: Boolean = true, condition: () -> Boolean) {
        val deadline = SystemClock.uptimeMillis() + WAIT_MILLIS
        while (true) {
            if (app) composeRule.waitForIdle()
            if (condition()) return
            if (SystemClock.uptimeMillis() > deadline) throw AssertionError("Timed out waiting for $description")
            Thread.sleep(POLL_MILLIS)
        }
    }

    private fun permissionGranted(): Boolean =
        context.checkSelfPermission(ParticipantNotificationContract.PERMISSION) == PackageManager.PERMISSION_GRANTED

    /** As if the app had just been installed, short of taking back a granted permission. */
    private fun resetNotificationState() {
        context.getSharedPreferences(NotificationPromptStore.PREFERENCES_NAME, Context.MODE_PRIVATE)
            .edit().clear().commit()
        ParticipantNotificationCoordinator(context).clearForDisconnect()
        CongregationMessageWorkScheduler.cancel(context)
        if (askingAndroid13 && !permissionGranted()) {
            shell(
                "pm clear-permission-flags ${context.packageName} " +
                    "${ParticipantNotificationContract.PERMISSION} user-set user-fixed",
            )
        }
    }

    private fun shell(command: String): String =
        ParcelFileDescriptor.AutoCloseInputStream(automation.executeShellCommand(command))
            .bufferedReader()
            .use { it.readText() }

    private fun installClient(session: MobileSession?) {
        MobileApiProvider.installInstrumentationInstance(
            MobileApiClient(
                sessionStore = FakeSessionStore(session),
                keyManager = FakeSigningKey,
                transport = { request ->
                    if (request.url.contains("/assignments")) assignmentsGate?.await()
                    respond(request)
                },
            ),
        )
    }

    /** The pairing exchange and the signed assignments; any other request is an older plugin's 404. */
    private fun respond(request: MobileHttpRequest): MobileHttpResponse = when {
        request.url.endsWith("/pair") -> MobileHttpResponse(201, participantCredentials())
        request.url.contains("/assignments") && assignmentsFailing ->
            MobileHttpResponse(500, """{"code":"internal_error","message":"Please try again."}""")
        request.url.contains("/assignments") -> MobileHttpResponse(200, signedOverviewResponse())
        else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
    }

    private fun participantSession(): MobileSession = MobileSession(
        server = SERVER,
        deviceId = "notification-test-device",
        mode = DeviceMode.PARTICIPANT,
        scopes = listOf("assignments:self", "schedule:read"),
        accessToken = "access-token",
        accessExpiresAt = "2099-01-01 00:15:00",
        refreshToken = "refresh-token",
        refreshExpiresAt = "2099-01-31 00:00:00",
    )

    private fun participantCredentials(): String = JSONObject()
        .put("deviceId", "notification-test-new-device")
        .put("mode", "participant")
        .put("scopes", JSONArray(listOf("assignments:self", "schedule:read")))
        // Credentials have the server's 43-character form.
        .put("accessToken", "E".repeat(43))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshToken", "F".repeat(43))
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .toString()

    private fun signedOverviewResponse(): String {
        val today = LocalDate.now(SITE_ZONE)
        val weekStart = today.with(TemporalAdjusters.previousOrSame(DayOfWeek.MONDAY))
        return JSONObject()
            .put("contractVersion", 2)
            .put("from", today.minusDays(10).toString())
            .put("to", today.plusDays(10).toString())
            .put("assignments", JSONArray())
            .put("supportAssignments", JSONArray())
            .put("serviceAssignments", JSONArray())
            .put("publicTalkAssignments", JSONArray())
            .put(
                "overview",
                JSONObject()
                    .put("contractVersion", 1)
                    .put("generatedAt", today.atTime(12, 0).atZone(SITE_ZONE).toOffsetDateTime().toString())
                    .put("timezone", SITE_ZONE.id)
                    .put("from", today.minusDays(10).toString())
                    .put("to", today.plusDays(10).toString())
                    .put("today", today.toString())
                    .put("weekStart", weekStart.toString())
                    .put("weekEnd", weekStart.plusDays(6).toString())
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
    }

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val SETTINGS_PACKAGE = "com.android.settings"
        val PERMISSION_CONTROLLERS = listOf("com.android.permissioncontroller", "com.google.android.permissioncontroller")
        const val ALLOW_BUTTON = "permission_allow_button"
        const val DENY_BUTTON = "permission_deny_button"
        const val DENY_AND_DONT_ASK_AGAIN_BUTTON = "permission_deny_and_dont_ask_again_button"
        const val WAIT_MILLIS = 20_000L
        const val POLL_MILLIS = 100L
        const val ACTIVE_WINDOW_READS = 5
        const val NO_DIALOG_WATCH_MILLIS = 2_000L
        const val REMINDER_DEFAULTS_NOTICE =
            "Reminders are on for the day before and the day of each assignment. You can change them in Settings."
    }
}
