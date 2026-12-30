package za.org.congregationassistant

import android.app.Application
import android.content.Context
import android.net.Uri
import androidx.activity.ComponentActivity
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isEnabled
import androidx.compose.ui.test.isHeading
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextReplacement
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.ViewModelStore
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import java.time.LocalDate
import java.time.YearMonth
import java.time.ZoneId
import java.util.UUID
import java.util.concurrent.CopyOnWriteArrayList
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
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceSecurityPolicy
import za.org.congregationassistant.data.DeviceSecurityPolicyProvider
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
import za.org.congregationassistant.ui.GROUP_REPORT_ALREADY_SENT_NOTICE
import za.org.congregationassistant.ui.screens.FIELD_SERVICE_OWN_ROW_NOTE
import za.org.congregationassistant.ui.screens.FIELD_SERVICE_PULL_TO_REFRESH_TAG
import za.org.congregationassistant.ui.screens.FIELD_SERVICE_SAVE_TAG
import za.org.congregationassistant.ui.screens.FIELD_SERVICE_SCREEN_LOCK_TAG
import za.org.congregationassistant.ui.screens.GROUP_LEADER_OTHERS_SENT_TITLE
import za.org.congregationassistant.ui.screens.GROUP_REPORTS_SCREEN_LOCK_TITLE
import za.org.congregationassistant.ui.screens.SELF_REPORT_SECTION_TAG
import za.org.congregationassistant.ui.screens.SELF_REPORT_SEND_TAG
import za.org.congregationassistant.ui.screens.fieldServiceReportCardTag
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme

/**
 * The real view model, connected through a fake server, on a publisher ("participant") phone:
 * a group's overseer, named by GET /me's groupLeader, sees his group's month on the Field
 * service page while Android has a screen lock, can fill in only the reports nobody has sent,
 * and keeps what he typed for still-missing rows when WordPress says one was sent meanwhile.
 * His own row is listed with his group and marked You, but is sent only in My report at the
 * top of the page.
 * The answers have the shapes of contracts/fixtures/mobile-group-leader-v1.json (meLeader,
 * meNotLeader, leaderList, leaderSave, errors.alreadySent), which the unit tests read directly.
 */
@RunWith(AndroidJUnit4::class)
class GroupLeaderFieldServiceTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val instrumentation get() = InstrumentationRegistry.getInstrumentation()
    private val context: Context get() = instrumentation.targetContext
    private val stores = mutableListOf<ViewModelStore>()
    private var shown by mutableStateOf<AppViewModel?>(null)
    private val deviceId = "leader-${UUID.randomUUID().toString().take(8)}"
    private val today: LocalDate = LocalDate.now(SITE_ZONE)
    private val screenLock = FakeScreenLock()

    /** Whether GET /me names the group this publisher leads. */
    @Volatile
    private var leadsGroup = true

    /** Whether Sipho's report for the month is saved on the server. */
    @Volatile
    private var siphoSaved = false

    /** Whether Lindiwe's report for the month is saved on the server. */
    @Volatile
    private var lindiweSaved = false

    /** Whether the leader's own report for the month is saved: he sends it in My report. */
    @Volatile
    private var ownReportSaved = false
    private val monthReads = AtomicInteger()
    private val saves = CopyOnWriteArrayList<JSONObject>()
    private val ownReportSends = CopyOnWriteArrayList<JSONObject>()

    /** WordPress's answer to the n-th save (1 for the first). */
    @Volatile
    private var saveAnswer: (Int) -> MobileHttpResponse = { savedAnswer() }

    /** Notices close by themselves after a few seconds, which the test clock skips. */
    private val noticesShown = CopyOnWriteArrayList<String>()

    @Before
    fun setUp() {
        NotificationPromptStore(context).skipConnectionAsk()
        DeviceSecurityPolicyProvider.installInstrumentationPolicy(screenLock)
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
        DeviceSecurityPolicyProvider.clearInstrumentationPolicy()
    }

    @Test
    fun leaderWithAScreenLock_seesSentReportsReadOnlyAndSavesOnlyTheOneHeFilledIn() {
        screenLock.secure = true
        saveAnswer = {
            siphoSaved = true
            savedAnswer()
        }
        val viewModel = openFieldService()
        waitFor("the group's month") { viewModel.state.fieldService != null && !viewModel.state.fieldServiceLoading }
        assertEquals(1, monthReads.get())

        // Thandi's report is saved: marked Sent, and nothing on it can be changed.
        assertReadOnlySent(THANDI)
        // Sipho has none: marked Not sent yet, and every field can be filled in.
        scrollToCard(SIPHO)
        inCard(SIPHO, hasText("Not sent yet")).assertExists()
        composeRule.onAllNodes(ofCard(SIPHO, isToggleable() and isEnabled())).assertCountEquals(2)
        inCard(SIPHO, hasSetTextAction() and hasText("Bible studies")).assertIsEnabled()
        // Lindiwe has none either, and stays empty.
        scrollToCard(LINDIWE)
        inCard(LINDIWE, hasText("Not sent yet")).assertExists()
        // His own row is listed with his group, You and Not sent yet in its heading, but it is
        // filled in only in My report at the top of the page: read-only here, and it says so.
        scrollToCard(LEADER)
        inCard(LEADER, isHeading() and hasText("Philip Palmer") and hasText("You") and hasText("Not sent yet")).assertExists()
        inCard(LEADER, hasText(FIELD_SERVICE_OWN_ROW_NOTE)).assertExists()
        composeRule.onAllNodes(ofCard(LEADER, isToggleable())).assertCountEquals(2)
        composeRule.onAllNodes(ofCard(LEADER, (isToggleable() or hasSetTextAction()) and isEnabled())).assertCountEquals(0)

        scrollToCard(SIPHO)
        inCard(SIPHO, isToggleable() and hasText("Shared in the ministry")).performScrollTo().performClick()
        inCard(SIPHO, hasSetTextAction() and hasText("Bible studies")).performTextReplacement("2")
        save()

        waitFor("the save and the month read again") {
            saves.size == 1 && monthReads.get() == 2 && !viewModel.state.fieldServiceLoading && !viewModel.state.fieldServiceSaving
        }
        val sent = saves.single()
        assertEquals(MONTH, sent.getInt("month"))
        assertEquals(YEAR, sent.getInt("year"))
        val reports = sent.getJSONArray("reports")
        assertEquals("Only the report he filled in is sent", 1, reports.length())
        val sipho = reports.getJSONObject(0)
        assertEquals(SIPHO, sipho.getString("participantId"))
        assertEquals(GROUP_ID, sipho.getInt("groupId"))
        assertTrue(sipho.getBoolean("ministry"))
        assertEquals(2, sipho.getInt("bibleStudies"))
        assertEquals("A fill-in carries no remarks", "", sipho.getString("remarks"))
        assertFalse(sipho.getBoolean("clear"))
        // Sipho's report is saved now, so it is read-only too.
        assertReadOnlySent(SIPHO)

        // He sends his own report in My report: the group's month is read again, and his row
        // shows it as sent, still marked You.
        waitFor("his own report read again after the save") { viewModel.state.selfReports?.loading == false }
        list().performScrollToNode(hasText("Send report") and hasClickAction())
        composeRule.onNode(hasText("Send report") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(SELF_REPORT_SEND_TAG).performScrollTo().performClick()
        waitFor("his own report sent and the month read again") {
            ownReportSends.size == 1 && monthReads.get() == 3 && !viewModel.state.fieldServiceLoading &&
                viewModel.state.fieldService?.reports?.firstOrNull { it.participantId == LEADER }?.id != null
        }
        assertEquals(LEADER, ownReportSends.single().getString("participantId"))
        assertEquals("His fill-ins went in Save; his own report only in My report", 1, saves.size)
        assertReadOnlySent(LEADER)
        inCard(LEADER, isHeading() and hasText("You") and hasText("Sent")).assertExists()
        inCard(LEADER, hasText(FIELD_SERVICE_OWN_ROW_NOTE)).assertDoesNotExist()
    }

    @Test
    fun leaderWithoutAScreenLock_seesTheScreenLockCardAndNoReports() {
        screenLock.secure = false
        val viewModel = openFieldService()
        // His own report is at the top of the page.
        composeRule.onNodeWithTag(SELF_REPORT_SECTION_TAG).assertExists()

        list().performScrollToNode(hasTestTag(FIELD_SERVICE_SCREEN_LOCK_TAG))
        composeRule.onNodeWithTag(FIELD_SERVICE_SCREEN_LOCK_TAG).assertIsDisplayed()
        composeRule.onNodeWithText(GROUP_REPORTS_SCREEN_LOCK_TITLE).assertExists()
        composeRule.onNodeWithTag(fieldServiceReportCardTag(THANDI)).assertDoesNotExist()
        composeRule.onNodeWithTag(FIELD_SERVICE_SAVE_TAG).assertDoesNotExist()
        composeRule.onNodeWithText("Group reports").assertDoesNotExist()
        // Not even asked for: nothing of the group's reports reaches the phone.
        assertEquals(0, monthReads.get())
        assertNull(viewModel.state.fieldService)
        // His own report is still there (large text can push it out of the list's window).
        list().performScrollToNode(hasTestTag(SELF_REPORT_SECTION_TAG))
        composeRule.onNodeWithTag(SELF_REPORT_SECTION_TAG).assertExists()

        // Once a screen lock is set, a refresh shows them.
        screenLock.secure = true
        instrumentation.runOnMainSync { viewModel.refreshFieldService() }
        waitFor("the group's month") { viewModel.state.fieldService != null && !viewModel.state.fieldServiceLoading }
        composeRule.onNodeWithTag(FIELD_SERVICE_SCREEN_LOCK_TAG).assertDoesNotExist()
        assertReadOnlySent(THANDI)
    }

    @Test
    fun publisherWhoLeadsNoGroup_seesOnlyHisOwnReportAsBefore() {
        screenLock.secure = true
        leadsGroup = false
        val viewModel = openFieldService()

        composeRule.onNodeWithTag(SELF_REPORT_SECTION_TAG).assertExists()
        composeRule.onNodeWithText("Group reports").assertDoesNotExist()
        composeRule.onNodeWithTag(FIELD_SERVICE_SCREEN_LOCK_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(FIELD_SERVICE_SAVE_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(fieldServiceReportCardTag(THANDI)).assertDoesNotExist()
        assertEquals(0, monthReads.get())
        assertNull(viewModel.state.fieldService)
        assertNull(viewModel.state.profile?.groupLeader)
    }

    @Test
    fun reportSentMeanwhile_keepsWhatHeTypedForStillMissingRowsAndSaysSo() {
        screenLock.secure = true
        saveAnswer = { count ->
            if (count == 1) {
                // Sipho sent his own report while the leader was typing.
                siphoSaved = true
                MobileHttpResponse(
                    409,
                    """{"code":"report_already_sent","message":"A report for this publisher has already been sent.","data":{"status":409}}""",
                )
            } else {
                lindiweSaved = true
                savedAnswer()
            }
        }
        val viewModel = openFieldService()
        waitFor("the group's month") { viewModel.state.fieldService != null && !viewModel.state.fieldServiceLoading }

        scrollToCard(SIPHO)
        inCard(SIPHO, isToggleable() and hasText("Shared in the ministry")).performScrollTo().performClick()
        scrollToCard(LINDIWE)
        inCard(LINDIWE, isToggleable() and hasText("Shared in the ministry")).performScrollTo().performClick()
        inCard(LINDIWE, hasSetTextAction() and hasText("Bible studies")).performTextReplacement("3")
        save()

        waitFor("the refusal and the month read again") {
            saves.size == 1 && monthReads.get() == 2 && !viewModel.state.fieldServiceLoading &&
                !viewModel.state.fieldServiceSaving && viewModel.state.fieldService?.reports
                    ?.firstOrNull { it.participantId == SIPHO }?.id != null
        }
        assertEquals(2, saves.single().getJSONArray("reports").length())
        assertTrue(
            "The note says a report had been sent: $noticesShown",
            GROUP_REPORT_ALREADY_SENT_NOTICE in noticesShown,
        )
        assertNull(viewModel.state.error)

        // Sipho's report, sent meanwhile, shows what was saved and can't be changed.
        assertReadOnlySent(SIPHO)
        inCard(SIPHO, isToggleable() and hasText("Shared in the ministry")).assertIsOff()
        // What he typed for Lindiwe, still missing, is kept.
        scrollToCard(LINDIWE)
        inCard(LINDIWE, hasText("Not sent yet")).assertExists()
        inCard(LINDIWE, isToggleable() and hasText("Shared in the ministry")).assertIsOn()
        inCard(LINDIWE, hasSetTextAction() and hasText("Bible studies")).assert(hasText("3"))

        // Saving again sends Lindiwe's report alone.
        save()
        waitFor("the second save") { saves.size == 2 && !viewModel.state.fieldServiceSaving }
        val again = saves[1].getJSONArray("reports")
        assertEquals(1, again.length())
        assertEquals(LINDIWE, again.getJSONObject(0).getString("participantId"))
        assertEquals(3, again.getJSONObject(0).getInt("bibleStudies"))

        // Only his own report is missing now, and it is sent in My report: no Save, and the foot
        // says every other report is sent, not that all of them are.
        waitFor("the month read again after the second save") {
            monthReads.get() == 3 && !viewModel.state.fieldServiceLoading &&
                viewModel.state.fieldService?.reports?.firstOrNull { it.participantId == LINDIWE }?.id != null
        }
        scrollToCard(LEADER)
        inCard(LEADER, hasText("Not sent yet")).assertExists()
        list().performScrollToNode(hasText(GROUP_LEADER_OTHERS_SENT_TITLE))
        composeRule.onNodeWithText(GROUP_LEADER_OTHERS_SENT_TITLE).assertIsDisplayed()
        composeRule.onNodeWithText("All reports sent").assertDoesNotExist()
        composeRule.onNodeWithTag(FIELD_SERVICE_SAVE_TAG).assertDoesNotExist()
    }

    // ---- helpers ------------------------------------------------------------------------------

    /** A publisher's phone, on its Field service page once the first load is over. */
    private fun openFieldService(): AppViewModel {
        composeRule.setContent {
            CongregationAssistantTheme {
                shown?.let { viewModel ->
                    key(viewModel) {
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
        val viewModel = showNewViewModel()
        waitFor("the first load") {
            viewModel.state.session != null && !viewModel.state.loading && viewModel.connectedLoadFinished
        }
        instrumentation.runOnMainSync { viewModel.selectTab(AppTab.FIELD_SERVICE) }
        waitFor("the Field service page and the phone's own report") {
            viewModel.state.tab == AppTab.FIELD_SERVICE && viewModel.state.selfReports?.overview != null
        }
        composeRule.waitForIdle()
        return viewModel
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

    private fun list(): SemanticsNodeInteraction =
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(FIELD_SERVICE_PULL_TO_REFRESH_TAG)))

    /** Large text pushes cards below the fold, so the list scrolls to one before it is read. */
    private fun scrollToCard(participantId: String) {
        list().performScrollToNode(hasTestTag(fieldServiceReportCardTag(participantId)))
    }

    /** [matcher] for a node inside one publisher's card. */
    private fun ofCard(participantId: String, matcher: SemanticsMatcher): SemanticsMatcher =
        matcher and hasAnyAncestor(hasTestTag(fieldServiceReportCardTag(participantId)))

    private fun inCard(participantId: String, matcher: SemanticsMatcher): SemanticsNodeInteraction =
        composeRule.onNode(ofCard(participantId, matcher))

    private fun assertReadOnlySent(participantId: String) {
        scrollToCard(participantId)
        inCard(participantId, hasText("Sent")).assertExists()
        composeRule.onAllNodes(ofCard(participantId, isToggleable())).assertCountEquals(2)
        composeRule.onAllNodes(ofCard(participantId, (isToggleable() or hasSetTextAction()) and isEnabled()))
            .assertCountEquals(0)
    }

    /**
     * Closes the keyboard a typed number opened, then taps Save. With the keyboard still settling
     * the list's window shrinks after the scroll and Save drops out of it again (seen on API 35).
     */
    private fun save() {
        Espresso.closeSoftKeyboard()
        composeRule.waitForIdle()
        list().performScrollToNode(hasTestTag(FIELD_SERVICE_SAVE_TAG))
        composeRule.onNodeWithTag(FIELD_SERVICE_SAVE_TAG).performScrollTo().assert(isEnabled()).performClick()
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
            path.endsWith("/reports") && request.method == "GET" -> MobileHttpResponse(200, selfReports())
            path.endsWith("/reports") && request.method == "PUT" -> {
                ownReportSends += JSONObject(String(request.body, Charsets.UTF_8))
                ownReportSaved = true
                MobileHttpResponse(200, selfReports())
            }
            path.endsWith("/field-service") && request.method == "GET" -> {
                monthReads.incrementAndGet()
                val month = uri.getQueryParameter("month")?.toIntOrNull() ?: MONTH
                val year = uri.getQueryParameter("year")?.toIntOrNull() ?: YEAR
                MobileHttpResponse(200, groupMonth(month, year))
            }
            path.endsWith("/field-service") && request.method == "PUT" -> {
                saves += JSONObject(String(request.body, Charsets.UTF_8))
                saveAnswer(saves.size)
            }
            else -> MobileHttpResponse(404, """{"code":"rest_no_route","message":"No route."}""")
        }
    }

    private fun savedAnswer(): MobileHttpResponse = MobileHttpResponse(200, """{"saved":1,"cleared":0}""")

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

    /** The contract's meLeader, or meNotLeader (no groupLeader at all). */
    private fun profile(): String = JSONObject()
        .put("deviceId", deviceId)
        .put("mode", "participant")
        .put("scopes", JSONArray(SCOPES))
        .put("participant", JSONObject().put("participantId", LEADER).put("displayName", "Philip Palmer"))
        .put("accessExpiresAt", "2099-01-01 00:15:00")
        .put("refreshExpiresAt", "2099-01-31 00:00:00")
        .apply {
            if (leadsGroup) {
                put(
                    "groupLeader",
                    JSONObject()
                        .put(
                            "groups",
                            JSONArray().put(JSONObject().put("id", GROUP_ID).put("label", GROUP_LABEL).put("role", "overseer")),
                        )
                        .put("canReadReports", true)
                        .put("canEnterMissingReports", true),
                )
            }
        }
        .toString()

    /**
     * The contract's leaderList: one saved report, and rows with none that he may fill in, then
     * his own row (sent in My report), which WordPress lists with his group like any other.
     */
    private fun groupMonth(month: Int, year: Int): String = JSONObject()
        .put("month", month)
        .put("year", year)
        .put("groups", JSONArray().put(JSONObject().put("id", GROUP_ID).put("label", GROUP_LABEL)))
        .put("ownParticipantId", LEADER)
        .put("ownGroupId", GROUP_ID)
        .put("canManageFieldServiceMeetings", false)
        .put("groupLeaderAccess", true)
        .put(
            "reports",
            JSONArray()
                .put(reportRow(THANDI, "Thandi", "Dlamini", "r-thandi", ministry = true, bibleStudies = 1, month, year))
                .put(
                    if (siphoSaved) {
                        reportRow(SIPHO, "Sipho", "Zulu", "r-sipho", ministry = false, bibleStudies = 0, month, year)
                    } else {
                        reportRow(SIPHO, "Sipho", "Zulu", null, ministry = false, bibleStudies = 0, month, year)
                    },
                )
                .put(
                    if (lindiweSaved) {
                        reportRow(LINDIWE, "Lindiwe", "Khumalo", "r-lindiwe", ministry = true, bibleStudies = 3, month, year)
                    } else {
                        reportRow(LINDIWE, "Lindiwe", "Khumalo", null, ministry = false, bibleStudies = 0, month, year)
                    },
                )
                .put(
                    if (ownReportSaved) {
                        reportRow(LEADER, "Philip", "Palmer", "r-philip", ministry = false, bibleStudies = 0, month, year)
                    } else {
                        reportRow(LEADER, "Philip", "Palmer", null, ministry = false, bibleStudies = 0, month, year)
                    },
                ),
        )
        .toString()

    private fun reportRow(
        participantId: String,
        firstName: String,
        lastName: String,
        id: String?,
        ministry: Boolean,
        bibleStudies: Int,
        month: Int,
        year: Int,
    ): JSONObject = JSONObject()
        .put("id", id ?: JSONObject.NULL)
        .put("participantId", participantId)
        .put("groupId", GROUP_ID)
        .put("participant", JSONObject().put("firstName", firstName).put("lastName", lastName))
        .put("pioneerStatus", "none")
        .put("participantActive", true)
        .put("month", month)
        .put("year", year)
        .put("ministry", ministry)
        .put("bibleStudies", bibleStudies)
        .put("hours", JSONObject.NULL)
        .put("pioneerAux", false)
        .put("remarks", JSONObject.NULL)
        .put("submittedBy", if (id == null) JSONObject.NULL else "self")
        .put("createdAt", if (id == null) JSONObject.NULL else "2026-12-01 08:10:00")
        .put("updatedAt", if (id == null) JSONObject.NULL else "2026-12-01 08:10:00")
        // On the leader path only a row with no saved report may be filled in.
        .put("canEdit", id == null)

    /** His own report for the group's month, due and not sent until he sends it in My report. */
    private fun selfReports(): String {
        val last = YearMonth.of(YEAR, MONTH)
        val report = if (!ownReportSaved) {
            JSONObject.NULL
        } else {
            JSONObject()
                .put("sharedInMinistry", false)
                .put("bibleStudies", 0)
                .put("auxiliaryPioneer", false)
                .put("hours", JSONObject.NULL)
                .put("remarks", JSONObject.NULL)
                .put("sentBy", "you")
                .put("locked", false)
        }
        val person = JSONObject()
            .put("participantId", LEADER)
            .put("displayName", "Philip Palmer")
            .put("isSelf", true)
            .put("pioneerStatus", "none")
            .put("isContinuousAuxiliary", false)
            .put(
                "reports",
                JSONArray().put(
                    JSONObject()
                        .put("month", last.monthValue)
                        .put("year", last.year)
                        .put("due", true)
                        .put("dueFrom", last.plusMonths(1).atDay(1).toString())
                        .put("report", report),
                ),
            )
        return JSONObject().put("people", JSONArray().put(person)).toString()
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

    /** Android's screen lock, as the test sets it. */
    private class FakeScreenLock : DeviceSecurityPolicy {
        @Volatile
        var secure = true

        override fun isDeviceSecure(): Boolean = secure
    }

    private companion object {
        const val SERVER = "https://example.org/wp-json/clm-mobile/v1"
        val SCOPES = listOf("schedule:read", "assignments:self")
        val SITE_ZONE: ZoneId = ZoneId.of("Africa/Johannesburg")
        const val WAIT_MILLIS = 20_000L
        const val MONTH = 11
        const val YEAR = 2026
        const val GROUP_ID = 3
        const val GROUP_LABEL = "Group 2"
        const val LEADER = "p-philip"
        const val THANDI = "p-thandi"
        const val SIPHO = "p-sipho"
        const val LINDIWE = "p-lindiwe"
    }
}
