package za.org.congregationassistant

import android.app.Application
import android.app.NotificationManager
import android.content.Context
import android.net.Uri
import android.os.Build
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.io.IOException
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicReference
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MobileApiClient
import za.org.congregationassistant.data.MobileApiProvider
import za.org.congregationassistant.data.MobileHttpRequest
import za.org.congregationassistant.data.MobileHttpResponse
import za.org.congregationassistant.data.MobileSession
import za.org.congregationassistant.notifications.CongregationMessageWorkScheduler
import za.org.congregationassistant.notifications.InboxFeedOrder
import za.org.congregationassistant.notifications.InboxNotificationCoordinator
import za.org.congregationassistant.notifications.InboxNotificationPublisher
import za.org.congregationassistant.notifications.InboxNotificationWorkScheduler
import za.org.congregationassistant.notifications.NotificationPromptStore
import za.org.congregationassistant.notifications.ParticipantNotificationContract
import za.org.congregationassistant.notifications.ParticipantNotificationCoordinator
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.AppViewModel
import za.org.congregationassistant.ui.SELF_EMERGENCY_CHANGED_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_CONFIRMED_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_NOT_PRIMARY_MESSAGE
import za.org.congregationassistant.ui.SELF_EMERGENCY_SAVED_MESSAGE
import za.org.congregationassistant.ui.tabsFor
import za.org.congregationassistant.ui.screens.EMERGENCY_REQUEST_CARD_TAG
import za.org.congregationassistant.ui.screens.EMERGENCY_REQUEST_OPEN_TAG
import za.org.congregationassistant.ui.screens.HOUSEHOLD_EMERGENCY_ENTRY_TAG
import za.org.congregationassistant.ui.screens.SELF_EMERGENCY_CONFIRM_TAG
import za.org.congregationassistant.ui.screens.SELF_EMERGENCY_DIALOG_TAG
import za.org.congregationassistant.ui.screens.SELF_EMERGENCY_EDIT_TAG
import za.org.congregationassistant.ui.screens.SELF_EMERGENCY_VIEW_TAG
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The real view model, connected through a fake server: a publisher's phone has no Emergency
 * tab, and opens its own family's emergency info from More, or from the Overview while the
 * congregation asks for it. It is read only then.
 *
 * One test allows notifications. Classes run by name, so this one's name must come after
 * [NotificationPermissionTest], which needs them not yet allowed.
 */
@RunWith(AndroidJUnit4::class)
class OwnFamilyEmergencyTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)
    private val deviceId = "household-${UUID.randomUUID().toString().take(8)}"
    private val householdRequests = AtomicInteger()
    private val household = AtomicReference<JSONObject>()
    /** GET /me's emergencyInfoRequest, while the congregation asks for it. */
    private val asked = AtomicReference<JSONObject?>()
    /** The bodies sent to the server, by route. */
    private val sent = CopyOnWriteArrayList<Pair<String, JSONObject>>()
    /** Whether WordPress has marked the Inbox item about the request read; null on a site without an Inbox. */
    private val inboxAnswered = AtomicReference<Boolean?>()
    private val inboxRequests = AtomicInteger()

    @Volatile
    private var inboxFails = false

    /** The answer to a save or "Still up to date" is lost on the way back, after WordPress has saved it. */
    @Volatile
    private var loseTheAnswer = false
    private val today: LocalDate = LocalDate.now(SITE_ZONE)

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
        InboxNotificationCoordinator.clear(context)
        InboxNotificationWorkScheduler.cancel(context)
        MobileApiProvider.clearInstrumentationInstance()
    }

    @Test
    fun aPublisherWhoIsNotThePrimaryContactSeesWhoCanChangeIt() {
        household.set(
            JSONObject()
                .put("familyId", "family-1")
                .put("familyName", "Moyo family")
                .put("hasFamily", true)
                .put("canEdit", false)
                .put("hasRecord", true)
                .put("payload", JSONObject.NULL)
                .put("updatedAt", JSONObject.NULL),
        )
        val viewModel = openMore()

        openHouseholdEmergency(viewModel)
        composeRule.onNodeWithText(SELF_EMERGENCY_NOT_PRIMARY_MESSAGE, substring = true).assertIsDisplayed()
        composeRule.onNodeWithText("Moyo family").assertIsDisplayed()
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).assertDoesNotExist()

        // Closing it drops the record; nothing else reads it again.
        composeRule.onNodeWithText("Close").performClick()
        waitFor("the view to close") { viewModel.state.selfEmergency == null }
        assertEquals(1, householdRequests.get())
    }

    @Test
    fun thePrimaryContactOpensItFromMoreAndCanEdit() {
        household.set(
            JSONObject()
                .put("familyId", "family-1")
                .put("familyName", "Moyo family")
                .put("hasFamily", true)
                .put("canEdit", true)
                .put("hasRecord", true)
                .put(
                    "payload",
                    JSONObject()
                        .put("contactName", "Ruth Moyo")
                        .put("contactPhone", "082 000 0000")
                        .put("emergencyContactName", "Thabo Moyo"),
                )
                .put("updatedAt", "2026-03-30 10:00:00"),
        )
        val viewModel = openMore()

        openHouseholdEmergency(viewModel)
        composeRule.onNode(hasText("Contact name") and hasText("Ruth Moyo")).assertIsDisplayed()
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().assertIsDisplayed().performClick()
        // The editor opens on the record as read.
        composeRule.onNodeWithTag(SELF_EMERGENCY_DIALOG_TAG).assertExists()
        composeRule.onNode(hasText("Emergency info") and hasAnyAncestor(hasTestTag(SELF_EMERGENCY_DIALOG_TAG))).assertExists()
        composeRule.onNode(hasSetTextAction() and hasText("Thabo Moyo")).assertExists()
        assertEquals(1, householdRequests.get())
    }

    @Test
    fun theOverviewsCardOpensItThereAndStillUpToDateAnswersTheRequest() {
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()

        composeRule.onNodeWithTag(EMERGENCY_REQUEST_CARD_TAG).performScrollTo().assertIsDisplayed()
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_OPEN_TAG).performScrollTo().performClick()
        waitFor("the family's answer") { viewModel.state.selfEmergency?.loading == false }
        // Over the Overview: More was not opened for it.
        assertFalse(viewModel.state.moreOpen)
        composeRule.onNodeWithTag(SELF_EMERGENCY_VIEW_TAG).assertExists()

        composeRule.onNodeWithTag(SELF_EMERGENCY_CONFIRM_TAG).performScrollTo().performClick()
        waitFor("the thanks") { viewModel.state.selfEmergency?.message == SELF_EMERGENCY_CONFIRMED_MESSAGE }
        assertEquals("2029-06-30 10:00:00", sent.single().second.getString("expectedUpdatedAt"))
        composeRule.onNodeWithTag(SELF_EMERGENCY_CONFIRM_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_CARD_TAG).assertDoesNotExist()

        // A correction after it goes over the version WordPress gave, not the one before.
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the save") { viewModel.state.selfEmergency?.savedCount == 1 }
        assertEquals("2030-01-07 09:12:44", sent.last().second.getString("expectedUpdatedAt"))
    }

    @Test
    fun aCorrectionIsSavedAfterAnotherMemberOnlySaidStillUpToDate() {
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()
        openFromTheCard(viewModel)
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        typePhone("000 000 0009")

        // Another member of the family confirms the record meanwhile: the same details, a new version.
        household.set(familyRecord("2030-01-07 09:00:00"))
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the save") { viewModel.state.selfEmergency?.savedCount == 1 }
        assertEquals(SELF_EMERGENCY_SAVED_MESSAGE, viewModel.state.selfEmergency?.message)
        assertEquals(
            listOf("2029-06-30 10:00:00", "2030-01-07 09:00:00"),
            sent.map { it.second.getString("expectedUpdatedAt") },
        )
        assertEquals("000 000 0009", household.get().getJSONObject("payload").getString("contactPhone"))
        composeRule.onNodeWithTag(SELF_EMERGENCY_DIALOG_TAG).assertDoesNotExist()
        composeRule.onNode(hasText("Contact phone") and hasText("000 000 0009")).assertExists()
    }

    @Test
    fun aCorrectionIsSavedAfterTheAnswerToTheirOwnStillUpToDateWasLost() {
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()
        openFromTheCard(viewModel)
        loseTheAnswer = true
        composeRule.onNodeWithTag(SELF_EMERGENCY_CONFIRM_TAG).performScrollTo().performClick()
        waitFor("the lost answer") { viewModel.state.selfEmergency?.saveError != null }
        loseTheAnswer = false

        correctThePhone(viewModel, "000 000 0009")
        assertEquals("2030-01-07 09:12:44", sent.last().second.getString("expectedUpdatedAt"))
    }

    @Test
    fun whatWasTypedAfterASaveWhoseAnswerWasLostIsSavedToo() {
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()
        openFromTheCard(viewModel)
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        typePhone("000 000 0005")
        loseTheAnswer = true
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the lost answer") { viewModel.state.selfEmergency?.saveError != null }
        loseTheAnswer = false

        // The phone's own save is no change by somebody else, so the form stays as it is typed.
        typePhone("000 000 0009")
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the save") { viewModel.state.selfEmergency?.savedCount == 1 }
        assertEquals("000 000 0009", household.get().getJSONObject("payload").getString("contactPhone"))
        assertNull(viewModel.state.selfEmergency?.saveError)
    }

    @Test
    fun aRecordSomebodyChangedMeanwhileStartsTheFormAgainAndSaysSo() {
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()
        openFromTheCard(viewModel)
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        typePhone("000 000 0009")

        household.set(familyRecord("2030-01-07 09:00:00", phone = "000 000 0005"))
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the refusal") { viewModel.state.selfEmergency?.saveError == SELF_EMERGENCY_CHANGED_MESSAGE }
        // Theirs is in the form, and nothing went over it.
        composeRule.onNode(hasSetTextAction() and hasText("000 000 0005")).assertExists()
        composeRule.onNode(hasSetTextAction() and hasText("000 000 0009")).assertDoesNotExist()
        composeRule.onNode(hasText(SELF_EMERGENCY_CHANGED_MESSAGE) and hasAnyAncestor(hasTestTag(SELF_EMERGENCY_DIALOG_TAG))).assertExists()
        assertEquals(1, sent.size)

        // The next save goes over what the form shows now.
        typePhone("000 000 0009")
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the save") { viewModel.state.selfEmergency?.savedCount == 1 }
        assertEquals("2030-01-07 09:00:00", sent.last().second.getString("expectedUpdatedAt"))
    }

    @Test
    fun theBellAndTheNotificationGoWithTheAnswerAndAnInboxThatFailsDoesNotDisturbIt() {
        grantNotificationPermission()
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()
        // The background check tells of the item before the app has read its Inbox. Its first
        // answer only records what is there.
        InboxNotificationCoordinator.clear(context)
        checkInbox(JSONArray())
        checkInbox(JSONArray().put(inboxItem()))
        waitFor("the notification") { notificationShows() }
        inboxAnswered.set(false)

        openFromTheCard(viewModel)
        composeRule.onNodeWithTag(SELF_EMERGENCY_CONFIRM_TAG).performScrollTo().performClick()
        waitFor("the notification to go") { !notificationShows() }
        assertEquals(SELF_EMERGENCY_CONFIRMED_MESSAGE, viewModel.state.selfEmergency?.message)

        // Asked again, and now the bell tells of it.
        fun askAgain() {
            waitFor("the Inbox to be free") { !viewModel.state.inboxLoading }
            inboxAnswered.set(false)
            instrumentation.runOnMainSync { viewModel.refreshInbox() }
            waitFor("the bell") { viewModel.state.inbox?.unreadCount == 1 && !viewModel.state.inboxLoading }
        }
        askAgain()
        correctThePhone(viewModel, "000 000 0009")
        waitFor("the bell to be empty") { viewModel.state.inbox?.unreadCount == 0 }

        // The Inbox can't be read after the answer: the save and its message stand.
        askAgain()
        inboxFails = true
        val before = inboxRequests.get()
        val errorBefore = viewModel.state.error
        correctThePhone(viewModel, "000 000 0008")
        waitFor("the Inbox that fails") { inboxRequests.get() > before && !viewModel.state.inboxLoading }
        assertEquals(SELF_EMERGENCY_SAVED_MESSAGE, viewModel.state.selfEmergency?.message)
        assertNull(viewModel.state.selfEmergency?.saveError)
        assertEquals(errorBefore, viewModel.state.error)
    }

    @Test
    fun leavingTheOverviewClosesWhatItsCardOpened() {
        household.set(familyRecord())
        asked.set(request())
        val viewModel = openOverview()
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_OPEN_TAG).performScrollTo().performClick()
        waitFor("the family's answer") { viewModel.state.selfEmergency?.loading == false }

        instrumentation.runOnMainSync { viewModel.selectTab(AppTab.SCHEDULE) }
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(SELF_EMERGENCY_VIEW_TAG).assertDoesNotExist()
        assertNull(viewModel.state.selfEmergency)
        // Not answered, so it is asked again on the Overview.
        instrumentation.runOnMainSync { viewModel.selectTab(AppTab.ASSIGNMENTS) }
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_CARD_TAG).performScrollTo().assertIsDisplayed()
    }

    private fun openFromTheCard(viewModel: AppViewModel) {
        composeRule.onNodeWithTag(EMERGENCY_REQUEST_OPEN_TAG).performScrollTo().performClick()
        waitFor("the family's answer") { viewModel.state.selfEmergency?.loading == false }
    }

    /** Opens the form, types [phone] and saves it. */
    private fun correctThePhone(viewModel: AppViewModel, phone: String) {
        val saves = viewModel.state.selfEmergency?.savedCount ?: 0
        composeRule.onNodeWithTag(SELF_EMERGENCY_EDIT_TAG).performScrollTo().performClick()
        typePhone(phone)
        composeRule.onNode(hasText("Save") and hasClickAction()).performClick()
        waitFor("the save") { viewModel.state.selfEmergency?.savedCount == saves + 1 }
        assertEquals(phone, household.get().getJSONObject("payload").getString("contactPhone"))
    }

    private fun typePhone(phone: String) {
        composeRule.onNode(hasSetTextAction() and hasText("Contact phone")).performScrollTo().performTextReplacement(phone)
    }

    private fun grantNotificationPermission() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return
        instrumentation.uiAutomation.grantRuntimePermission(context.packageName, ParticipantNotificationContract.PERMISSION)
    }

    /** What the background check does with an answer that has [items]. */
    private fun checkInbox(items: JSONArray) {
        InboxNotificationCoordinator.apply(
            context = context,
            deviceId = deviceId,
            feed = JsonCodec.inboxFeed(inbox(items)),
            notify = true,
            stamp = InboxFeedOrder.shared.ticket(),
        )
    }

    private fun notificationShows(): Boolean = context.getSystemService(NotificationManager::class.java)
        .activeNotifications.any { it.id == InboxNotificationPublisher.NOTIFICATION_ID && it.tag == INBOX_ITEM_ID }

    private fun inbox(items: JSONArray): String {
        val unread = (0 until items.length()).count { items.getJSONObject(it).isNull("readAt") }
        return JSONObject()
            .put("version", "${items.length()}$unread".padEnd(32, 'a'))
            .put("versionToken", "a".repeat(64))
            .put("retentionDays", 30)
            .put("unreadCount", unread)
            .put("items", items)
            .toString()
    }

    private fun inboxItem(readAt: String? = null): JSONObject = JSONObject()
        .put("id", INBOX_ITEM_ID)
        .put("kind", "emergency_info_request")
        .put("category", "emergency")
        .put("title", "Update family emergency details")
        .put("body", "Please review or enter your family emergency contact details.")
        .put("targetTab", "assignments")
        .put("createdAt", "${today}T08:00:00Z")
        .put("readAt", readAt ?: JSONObject.NULL)

    private fun familyRecord(updatedAt: String = "2029-06-30 10:00:00", phone: String = "082 000 0000"): JSONObject = JSONObject()
        .put("familyId", "family-1")
        .put("familyName", "Example family")
        .put("hasFamily", true)
        .put("canEdit", true)
        .put("hasRecord", true)
        .put("payload", JSONObject().put("contactName", "Alex Example").put("contactPhone", phone))
        .put("updatedAt", updatedAt)

    private fun request(): JSONObject = JSONObject()
        .put("revision", 2)
        .put("message", "Please review or enter your family emergency contact details.")
        .put("requestedAt", "2030-01-07 08:00:00")
        .put("familyId", "family-1")
        .put("familyName", "Example family")
        .put("hasRecord", true)

    private fun openOverview(): AppViewModel {
        val viewModel = openApp()
        instrumentation.runOnMainSync { viewModel.selectTab(AppTab.ASSIGNMENTS) }
        // The opening view can stay for one turn of its arc after the load.
        waitFor("the Overview's card") {
            composeRule.onAllNodesWithTag(EMERGENCY_REQUEST_CARD_TAG).fetchSemanticsNodes().isNotEmpty()
        }
        return viewModel
    }

    /** A publisher's phone: More, with no Emergency tab in the bar and no record read yet. */
    private fun openMore(): AppViewModel {
        val viewModel = openApp()
        composeRule.onNodeWithContentDescription("Emergency info").assertDoesNotExist()
        assertFalse(AppTab.EMERGENCY in viewModel.state.tabsFor(SCOPES))
        assertEquals(0, householdRequests.get())
        instrumentation.runOnMainSync { viewModel.openMore() }
        composeRule.waitForIdle()
        return viewModel
    }

    private fun openApp(): AppViewModel {
        composeRule.setContent {
            CongregationAssistantTheme {
                shown?.let { viewModel -> key(viewModel) { CongregationAssistantApp(viewModel) } }
            }
        }
        val viewModel = showNewViewModel()
        waitFor("the first load") {
            viewModel.state.session != null && !viewModel.state.loading && viewModel.connectedLoadFinished
        }
        return viewModel
    }

    private fun openHouseholdEmergency(viewModel: AppViewModel) {
        composeRule.onNodeWithTag(HOUSEHOLD_EMERGENCY_ENTRY_TAG).performScrollTo().performClick()
        waitFor("the family's answer") { viewModel.state.selfEmergency?.loading == false }
        composeRule.onNodeWithTag(SELF_EMERGENCY_VIEW_TAG).assertExists()
        // It is called what its row of More is called.
        composeRule.onNode(hasText("Emergency info") and hasAnyAncestor(hasTestTag(SELF_EMERGENCY_VIEW_TAG))).assertExists()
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
        return when {
            path.endsWith("/me") -> MobileHttpResponse(200, profile())
            path.endsWith("/schedule") -> MobileHttpResponse(
                200,
                schedule(
                    uri.getQueryParameter("from").orEmpty(),
                    uri.getQueryParameter("to").orEmpty(),
                ),
            )
            path.endsWith("/self-emergency-info") && request.method == "GET" -> {
                householdRequests.incrementAndGet()
                MobileHttpResponse(200, household.get().toString())
            }
            path.endsWith("/self-emergency-info/confirm") -> {
                val body = JSONObject(String(request.body, Charsets.UTF_8))
                sent += path to body
                if (isStale(body)) return STALE
                answered(JSONObject(household.get().toString()).put("updatedAt", "2030-01-07 09:12:44"))
                if (loseTheAnswer) throw IOException("The connection was lost")
                MobileHttpResponse(200, """{"confirmed":true,"familyId":"family-1","updatedAt":"2030-01-07 09:12:44"}""")
            }
            path.endsWith("/self-emergency-info") -> {
                val body = JSONObject(String(request.body, Charsets.UTF_8))
                sent += path to JSONObject(body.toString())
                if (isStale(body)) return STALE
                body.remove("expectedUpdatedAt")
                answered(familyRecord("2030-01-07 09:20:00").put("payload", body))
                if (loseTheAnswer) throw IOException("The connection was lost")
                MobileHttpResponse(200, household.get().toString())
            }
            path.endsWith("/inbox") && inboxAnswered.get() != null -> {
                inboxRequests.incrementAndGet()
                if (inboxFails) return MobileHttpResponse(500, """{"code":"internal_error","message":"No."}""")
                MobileHttpResponse(200, inbox(JSONArray().put(inboxItem(if (inboxAnswered.get() == true) "${today}T09:00:00Z" else null))))
            }
            else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
        }
    }

    /** WordPress refuses a version that is not the record's own. */
    private fun isStale(body: JSONObject): Boolean = body.getString("expectedUpdatedAt") != household.get().getString("updatedAt")

    /** The family's record is as [record] now, which answers the request and its Inbox item. */
    private fun answered(record: JSONObject) {
        household.set(record)
        asked.set(null)
        inboxAnswered.updateAndGet { it?.let { true } }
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
        .put("participant", JSONObject().put("participantId", "p-ruth").put("displayName", "Ruth Moyo"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .apply { asked.get()?.let { put("emergencyInfoRequest", it) } }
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
        val SCOPES = listOf("assignments:self", "schedule:read")
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L
        const val INBOX_ITEM_ID = "emergency-ask"
        val STALE = MobileHttpResponse(409, """{"code":"clm_stale_row","message":"Someone else changed this. Refresh and try again."}""")
    }
}
