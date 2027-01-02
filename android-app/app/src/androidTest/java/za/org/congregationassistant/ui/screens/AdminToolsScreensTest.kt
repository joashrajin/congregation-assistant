package za.org.congregationassistant.ui.screens

import android.content.ClipboardManager
import androidx.activity.ComponentActivity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.remember
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.LocalSaveableStateRegistry
import androidx.compose.runtime.saveable.SaveableStateRegistry
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.unit.Density
import androidx.test.espresso.Espresso
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.time.LocalDate
import java.time.ZoneId
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.AppConnection
import za.org.congregationassistant.data.AppConnectionStatus
import za.org.congregationassistant.data.AppConnections
import za.org.congregationassistant.data.ConnectClientType
import za.org.congregationassistant.data.ConnectKind
import za.org.congregationassistant.data.ConnectLink
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.ConnectLinkStatus
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode
import za.org.congregationassistant.data.HandledNotice
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.PublisherRequests
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import za.org.congregationassistant.ui.theme.Dimens

/**
 * More > Requests, More > Connect's app connections and the talk coordinator's hospitality
 * summary, at large text, as an administrator phone shows them (the screens are drawn with
 * the data WordPress sends; admin mode itself needs a screen lock an emulator hasn't got).
 */
@RunWith(AndroidJUnit4::class)
class AdminToolsScreensTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    private val terminology = ScheduleTerminology(midweekMeetingLabel = "Thursday meeting", weekendMeetingLabel = "Sunday meeting")

    // Wednesday 9 January 2030, the congregation's date.
    private val today = LocalDate.of(2030, 1, 9)

    private fun setLargeText(content: @androidx.compose.runtime.Composable () -> Unit) {
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, 2f)) {
                CongregationAssistantTheme(darkTheme = false, content = content)
            }
        }
    }

    private fun notice(id: String, kind: String, date: String, part: String, role: String, name: String, reason: String = "") =
        PublisherNotice(
            id = id,
            kind = kind,
            target = if (kind == "public_talk") "talk:$id:watchtower_reader" else "meeting:$id",
            date = date,
            participantName = name,
            part = part,
            role = role,
            reason = reason,
            sentAt = "2030-01-07T09:00:00Z",
        )

    @Test
    fun requests_largeTextCountsEachKindAndWeekThenShowsThePartOrMarksItHandled() {
        val handled = mutableListOf<String>()
        val shown = mutableListOf<Pair<String, String>>()
        val open = listOf(
            notice("n-1", "midweek", "2030-01-10", "Starting a conversation", "Student", "Ada Example", "Night shift"),
            notice("n-2", "public_talk", "2030-01-13", "No. 12 Keep on the watch", "Watchtower reader", "Ben Example"),
            notice("n-3", "midweek", "2030-01-17", "Bible reading", "Student", "Cara Example"),
        )
        val requests = PublisherRequests(
            kinds = listOf("midweek", "service", "public_talk"),
            handledDays = 14,
            open = open,
            handled = listOf(
                HandledNotice("h-1", "midweek", "meeting:h-1", "2030-01-08", "Dan Example", "Talk", "Speaker", "2030-01-06T16:40:00Z", "Chris Coordinator"),
            ),
        )
        setLargeText {
            RequestsScreen(
                open = open,
                requests = requests,
                historyUnavailable = false,
                terminology = terminology,
                today = today,
                loading = false,
                saving = false,
                onRefresh = {},
                onMarkHandled = { handled += it },
                onShowInSchedule = { shown += it.date to it.target },
                zone = ZoneId.of("Africa/Johannesburg"),
            )
        }

        // The dashboard: open requests, by kind (every kind this account schedules) and by week.
        composeRule.onNodeWithTag(REQUESTS_SUMMARY_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("3 open").assertIsDisplayed()
        composeRule.onNodeWithText("Thursday meeting: 2").assertExists()
        composeRule.onNodeWithText("Field service: 0").assertExists()
        composeRule.onNodeWithText("Sunday meeting — Public talk: 1").assertExists()
        composeRule.onNodeWithText("This week: 2").assertExists()
        composeRule.onNodeWithText("Next week: 1").assertExists()
        composeRule.onNodeWithText("Handled in the last 14 days: 1").assertExists()

        // Each request says who, which part, the part's own day, and why. The day is the full
        // weekday and date, next to the part, and not the "Sent …" time.
        val list = composeRule.onNodeWithTag(REQUESTS_LIST_TAG)
        list.performScrollToNode(hasTestTag(requestCardTag("n-1")))
        composeRule.onNodeWithText("Starting a conversation · Student").assertIsDisplayed()
        composeRule.onNode(
            hasText(friendlyDate("2030-01-10")) and hasAnyAncestor(hasTestTag(requestCardTag("n-1"))),
        ).assertIsDisplayed()
        composeRule.onNodeWithText("Ada Example can’t do it").assertExists()
        composeRule.onNodeWithText("Reason: “Night shift”").assertExists()
        // In the phone's own time zone (Johannesburg here), whichever clock style it uses.
        composeRule.onNode(hasText("Sent Mon 7 Jan, 11:00", substring = true) and hasAnyAncestor(hasTestTag(requestCardTag("n-1"))))
            .assertExists()

        // Show in schedule opens the part's week at the part; Mark handled sends just that one.
        list.performScrollToNode(hasTestTag(requestShowInScheduleTag("n-2")))
        composeRule.onNodeWithTag(requestShowInScheduleTag("n-2"))
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(listOf("2030-01-13" to "talk:n-2:watchtower_reader"), shown) }
        list.performScrollToNode(hasTestTag(requestHandledTag("n-3")))
        composeRule.onNodeWithTag(requestHandledTag("n-3"))
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(listOf("n-3"), handled) }

        // Handled lately: the part's day stays, and who handled it (and when) is a separate line.
        list.performScrollToNode(hasTestTag(handledRequestTag("h-1")))
        composeRule.onNode(
            hasText(friendlyDate("2030-01-08")) and hasAnyAncestor(hasTestTag(handledRequestTag("h-1"))),
        ).assertExists()
        composeRule.onNodeWithText("Handled by Chris Coordinator Sun 6 Jan, ", substring = true).assertExists()
    }

    @Test
    fun requests_aFieldServiceMeetingLeadsToChangeOverseerNotTheSchedule() {
        val changed = mutableListOf<String>()
        val meeting = notice("n-1", "field_service", "2030-01-12", "Field service meeting — Group 1, 08:30", "", "Ada Example")
            .copy(target = "fsm:arr-sat:2030-01-12")
        val part = notice("n-2", "midweek", "2030-01-10", "Bible reading", "Student", "Cara Example")
        val open = listOf(part, meeting)
        setLargeText {
            RequestsScreen(
                open = open,
                requests = PublisherRequests(listOf("midweek", "field_service"), 14, open, emptyList()),
                historyUnavailable = false,
                terminology = terminology,
                today = today,
                loading = false,
                saving = false,
                onRefresh = {},
                onMarkHandled = {},
                onShowInSchedule = {},
                onChangeOverseer = { changed += it.target },
                zone = ZoneId.of("Africa/Johannesburg"),
            )
        }
        composeRule.onNodeWithText("Field service meeting: 1").assertExists()
        val list = composeRule.onNodeWithTag(REQUESTS_LIST_TAG)
        list.performScrollToNode(hasTestTag(requestShowInScheduleTag("n-2")))
        composeRule.onNodeWithTag(requestChangeOverseerTag("n-2")).assertDoesNotExist()
        list.performScrollToNode(hasTestTag(requestChangeOverseerTag("n-1")))
        composeRule.onNodeWithTag(requestShowInScheduleTag("n-1")).assertDoesNotExist()
        composeRule.onNodeWithTag(requestChangeOverseerTag("n-1"))
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(listOf("fsm:arr-sat:2030-01-12"), changed) }
    }

    @Test
    fun requests_noneOpenSaysSoAndAnOlderPluginStillShowsTheOpenOnes() {
        val open = mutableStateOf(emptyList<PublisherNotice>())
        val historyUnavailable = mutableStateOf(false)
        val hasSchedule = mutableStateOf(true)
        setLargeText {
            RequestsScreen(
                open = open.value,
                requests = PublisherRequests(listOf("midweek"), 14, open.value, emptyList()).takeUnless { historyUnavailable.value },
                historyUnavailable = historyUnavailable.value,
                terminology = terminology,
                today = today,
                loading = false,
                saving = false,
                onRefresh = {},
                onMarkHandled = {},
                onShowInSchedule = if (hasSchedule.value) ({}) else null,
            )
        }
        composeRule.onNodeWithText("No open requests").assertIsDisplayed()
        composeRule.onNodeWithTag(REQUESTS_LIST_TAG).performScrollToNode(hasText("None in the last 14 days."))

        // An older plugin has no handled list, but the open requests the schedule brought still show.
        composeRule.runOnIdle {
            open.value = listOf(notice("n-1", "midweek", "2030-01-10", "Starting a conversation", "Student", "Ada Example"))
            historyUnavailable.value = true
        }
        composeRule.onNodeWithText("1 open").assertExists()
        val list = composeRule.onNodeWithTag(REQUESTS_LIST_TAG)
        list.performScrollToNode(hasTestTag(requestCardTag("n-1")))
        composeRule.onNodeWithTag(requestCardTag("n-1")).assertIsDisplayed()
        composeRule.onNodeWithText("Ada Example can’t do it").assertIsDisplayed()
        list.performScrollToNode(hasTestTag(requestShowInScheduleTag("n-1")))
        composeRule.onNodeWithTag(requestShowInScheduleTag("n-1")).assertIsDisplayed()
        // Without a schedule on this phone, there's nowhere to show the part.
        composeRule.runOnIdle { hasSchedule.value = false }
        composeRule.onNodeWithTag(requestShowInScheduleTag("n-1")).assertDoesNotExist()
        composeRule.onNodeWithTag(requestHandledTag("n-1")).assertExists()
        list.performScrollToNode(hasText("Ask an administrator to update the WordPress plugin to see the requests handled lately."))
    }

    @Test
    fun requests_thatCouldNotBeLoadedSaySoAndOfferToTryAgain() {
        // WordPress sent the schedule without them, and the refresh as the page opened failed too.
        val open = mutableStateOf<List<PublisherNotice>?>(null)
        val loading = mutableStateOf(false)
        var refreshes = 0
        setLargeText {
            RequestsScreen(
                open = open.value,
                requests = null,
                historyUnavailable = false,
                terminology = terminology,
                today = today,
                loading = loading.value,
                saving = false,
                onRefresh = {
                    refreshes += 1
                    loading.value = true
                },
                onMarkHandled = {},
                onShowInSchedule = {},
            )
        }
        composeRule.onNodeWithText(REQUESTS_NOT_LOADED_MESSAGE).assertIsDisplayed()
        // Never as if there were none.
        composeRule.onNodeWithText("No open requests").assertDoesNotExist()
        composeRule.onNode(hasText("Try again") and hasClickAction())
            .assertIsDisplayed()
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()
        composeRule.runOnIdle { assertEquals(1, refreshes) }
        composeRule.onNodeWithText("Loading requests…").assertIsDisplayed()
        composeRule.onNodeWithText("Try again").assertDoesNotExist()
        composeRule.runOnIdle {
            open.value = emptyList()
            loading.value = false
        }
        composeRule.onNodeWithText("No open requests").assertIsDisplayed()
        composeRule.onNodeWithText(REQUESTS_NOT_LOADED_MESSAGE).assertDoesNotExist()
    }

    @Test
    fun requests_staleRequestsFromTwoPastWeeksShareOneEarlierHeading() {
        // A copy saved on the phone a while ago still holds requests from two past weeks.
        // Each past week once got the same list key, "Earlier", and the screen crashed.
        val stale = listOf(
            notice("n-1", "midweek", "2029-12-27", "Bible reading", "Student", "Ada Example"),
            notice("n-2", "midweek", "2030-01-03", "Starting a conversation", "Student", "Ben Example"),
            notice("n-3", "midweek", "2030-01-10", "Talk", "Speaker", "Cara Example"),
        )
        setLargeText {
            RequestsScreen(
                open = stale,
                requests = null,
                historyUnavailable = false,
                terminology = terminology,
                today = today,
                loading = false,
                saving = false,
                onRefresh = {},
                onMarkHandled = {},
                onShowInSchedule = {},
            )
        }
        composeRule.onNodeWithText("Earlier: 2").assertExists()
        val list = composeRule.onNodeWithTag(REQUESTS_LIST_TAG)
        list.performScrollToNode(hasText("Earlier (2)"))
        composeRule.onAllNodesWithText("Earlier (2)").assertCountEquals(1)
        list.performScrollToNode(hasTestTag(requestCardTag("n-2")))
        list.performScrollToNode(hasText("This week (1)"))
        list.performScrollToNode(hasTestTag(requestCardTag("n-3")))
    }

    private fun connection(
        id: String,
        person: String,
        administrator: Boolean = false,
        web: Boolean = false,
        deviceName: String? = null,
        status: AppConnectionStatus = AppConnectionStatus.CONNECTED,
        thisDevice: Boolean = false,
    ) = AppConnection(
        id = id,
        administrator = administrator,
        web = web,
        deviceName = deviceName ?: if (web) "iPad" else "Galaxy A15",
        participantName = if (administrator) null else person,
        ownerName = if (administrator) person else null,
        pairedByName = null,
        lastSeenAt = "2030-01-09 08:15:00",
        status = status,
        thisDevice = thisDevice,
    )

    /** Text in an open warning, not the card behind it that says the same. */
    private fun inDialog(text: String) = hasText(text, substring = true) and hasAnyAncestor(isDialog())

    private fun setConnect(connections: AppConnections, revoked: MutableList<String>) {
        setLargeText {
            ConnectScreen(
                showLinks = false,
                overview = null,
                busy = false,
                created = null,
                onRefresh = {},
                onCreate = {},
                onRevoke = {},
                onDismissCreated = {},
                connections = connections,
                connectionsBusy = false,
                connectionsError = null,
                onRevokeConnection = { revoked += it },
                zone = ZoneId.of("Africa/Johannesburg"),
            )
        }
    }

    @Test
    fun connect_disconnectingWarnsTwiceAndNeedsTheTypedName() {
        // The screen is at 200%. The warnings are dialogs, which get their own window and so
        // the phone's own text size, not this test's 200%.
        val revoked = mutableListOf<String>()
        setConnect(
            AppConnections(
                listOf(
                    connection("this-phone", "Chris Coordinator", administrator = true, thisDevice = true),
                    connection("jordan", "Jordan Ellis"),
                ),
            ),
            revoked,
        )
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)
        list.performScrollToNode(hasTestTag(appConnectionRevokeTag("jordan")))
        composeRule.onNodeWithTag(appConnectionRevokeTag("jordan"))
            .assertHeightIsAtLeast(Dimens.minTouchTarget)
            .performClick()

        // The first warning says which phone and what happens; Cancel revokes nothing.
        composeRule.onNodeWithText("Disconnect Jordan Ellis’s phone?").assertIsDisplayed()
        composeRule.onNode(inDialog("Publisher · Android app · Galaxy A15. Last used ")).assertIsDisplayed()
        composeRule.onNodeWithText("signed out on that phone at once", substring = true).assertExists()
        composeRule.onNodeWithText("a new connect link or one-time code", substring = true).assertExists()
        composeRule.onNode(hasText("Cancel") and hasAnyAncestor(isDialog())).performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()
        composeRule.runOnIdle { assertTrue(revoked.isEmpty()) }

        // Again: past the first warning, Disconnect stays off until the name is typed.
        composeRule.onNodeWithTag(appConnectionRevokeTag("jordan")).performScrollTo().performClick()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        composeRule.onNodeWithText("Are you sure?").assertIsDisplayed()
        val confirm = composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG)
        confirm.assertIsNotEnabled()
        val field = composeRule.onNodeWithTag(REVOKE_NAME_FIELD_TAG)
        field.performTextInput("Jordan")
        confirm.assertIsNotEnabled()
        field.performTextReplacement("jordan  ellis")
        confirm.assertIsEnabled()
        // Keep it backs out even now.
        composeRule.onNode(hasText("Keep it") and hasClickAction()).performClick()
        composeRule.runOnIdle { assertTrue(revoked.isEmpty()) }

        composeRule.onNodeWithTag(appConnectionRevokeTag("jordan")).performScrollTo().performClick()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        // The second step starts empty each time.
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsNotEnabled()
        composeRule.onNodeWithTag(REVOKE_NAME_FIELD_TAG).performTextInput("Jordan Ellis")
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsEnabled().performClick()
        composeRule.runOnIdle { assertEquals(listOf("jordan"), revoked) }
        composeRule.onNode(isDialog()).assertDoesNotExist()
    }

    /**
     * Android closed the app while the second warning for one phone was filled in, and it comes
     * back before the list has loaded. The warning waits for the list and comes back for that
     * phone. If that phone was disconnected meanwhile, nothing comes back, and the same person's
     * other phone starts at the first warning with nothing typed: a saved step never skips a
     * warning for another connection.
     */
    @Test
    fun connect_aWarningRestoredAfterAndroidClosedTheAppStaysWithItsConnection() {
        val revoked = mutableListOf<String>()
        val galaxy = connection("jordan-a15", "Jordan Ellis", deviceName = "Galaxy A15")
        val pixel = connection("jordan-pixel", "Jordan Ellis", deviceName = "Pixel 7")
        val connections = mutableStateOf<AppConnections?>(AppConnections(listOf(galaxy, pixel)))
        // Stands in for the activity's saved state, as StateRestorationTester does: the screen is
        // dropped and shown again in the same place, with a registry restored from what it saved.
        val shown = mutableStateOf(true)
        var restoredFrom: Map<String, List<Any?>>? = null
        var registry: SaveableStateRegistry? = null
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                val activity = checkNotNull(LocalSaveableStateRegistry.current)
                if (shown.value) {
                    // Checks each value as the activity does, so one a Bundle can't hold fails here.
                    val current = remember { SaveableStateRegistry(restoredFrom) { activity.canBeSaved(it) } }
                    registry = current
                    CompositionLocalProvider(LocalSaveableStateRegistry provides current) {
                        ConnectScreen(
                            showLinks = false,
                            overview = null,
                            busy = false,
                            created = null,
                            onRefresh = {},
                            onCreate = {},
                            onRevoke = {},
                            onDismissCreated = {},
                            connections = connections.value,
                            connectionsBusy = connections.value == null,
                            connectionsError = null,
                            onRevokeConnection = { revoked += it },
                            zone = ZoneId.of("Africa/Johannesburg"),
                        )
                    }
                }
            }
        }
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)

        // Android closes the app; it comes back before the list has loaded, then the list loads.
        fun closeAndReopenWith(reloaded: AppConnections) {
            composeRule.runOnIdle {
                restoredFrom = checkNotNull(registry).performSave()
                shown.value = false
            }
            composeRule.runOnIdle {
                connections.value = null
                shown.value = true
            }
            composeRule.onNode(isDialog()).assertDoesNotExist()
            composeRule.runOnIdle { connections.value = reloaded }
        }

        list.performScrollToNode(hasTestTag(appConnectionRevokeTag("jordan-a15")))
        composeRule.onNodeWithTag(appConnectionRevokeTag("jordan-a15")).performClick()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        composeRule.onNodeWithTag(REVOKE_NAME_FIELD_TAG).performTextInput("Jordan Ellis")
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsEnabled()

        // The warning comes back for the same phone, where it was.
        closeAndReopenWith(AppConnections(listOf(galaxy, pixel)))
        composeRule.onNode(inDialog("Publisher · Android app · Galaxy A15")).assertIsDisplayed()
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsEnabled()

        // Again, but that phone was disconnected meanwhile (in WordPress, say): its warning is
        // gone, and the other phone's warning doesn't pick up its step or typed name.
        closeAndReopenWith(AppConnections(listOf(galaxy.copy(status = AppConnectionStatus.DISCONNECTED), pixel)))
        composeRule.onNode(isDialog()).assertDoesNotExist()
        list.performScrollToNode(hasTestTag(appConnectionRevokeTag("jordan-pixel")))
        composeRule.onNodeWithTag(appConnectionRevokeTag("jordan-pixel")).performClick()
        composeRule.onNode(inDialog("Publisher · Android app · Pixel 7")).assertIsDisplayed()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).assertIsDisplayed()
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsNotEnabled()
        composeRule.runOnIdle { assertTrue(revoked.isEmpty()) }
    }

    /**
     * A warning open when its list is emptied (the screen lock removed, or WordPress refusing the
     * account) ends there: when the list loads again it doesn't come back by itself. Meanwhile
     * the connect links part says why its links couldn't be loaded, in their place.
     */
    @Test
    fun connect_aWarningOpenWhenItsListIsEmptiedDoesNotComeBackByItself() {
        val revokedLinks = mutableListOf<String>()
        val revoked = mutableListOf<String>()
        val links = ConnectLinkOverview(
            people = listOf(ConnectLinkPerson("participant-2", "Alex Mokoena", "Group 2")),
            links = listOf(
                ConnectLink(
                    id = "link-waiting",
                    participantId = "participant-2",
                    participantName = "Alex Mokoena",
                    groupLabel = "Group 2",
                    createdByName = null,
                    createdAt = "2030-01-01 12:00:00",
                    expiresAt = "2030-01-02 12:00:00",
                    usedAt = null,
                    revokedAt = null,
                    revokedByName = null,
                    status = ConnectLinkStatus.WAITING,
                ),
            ),
        )
        val loaded = AppConnections(listOf(connection("jordan", "Jordan Ellis")))
        val overview = mutableStateOf<ConnectLinkOverview?>(links)
        val linksError = mutableStateOf<String?>(null)
        val connections = mutableStateOf<AppConnections?>(loaded)
        composeRule.setContent {
            CongregationAssistantTheme(darkTheme = false) {
                ConnectScreen(
                    showLinks = true,
                    overview = overview.value,
                    busy = false,
                    linksError = linksError.value,
                    created = null,
                    onRefresh = {},
                    onCreate = {},
                    onRevoke = { revokedLinks += it },
                    onDismissCreated = {},
                    connections = connections.value,
                    connectionsBusy = false,
                    connectionsError = null,
                    onRevokeConnection = { revoked += it },
                    zone = ZoneId.of("Africa/Johannesburg"),
                )
            }
        }
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)

        // A link's second warning, filled in.
        list.performScrollToNode(hasText("Revoke"))
        composeRule.onNode(hasText("Revoke") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        composeRule.onNodeWithTag(REVOKE_NAME_FIELD_TAG).performTextInput("Alex Mokoena")
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsEnabled()
        // The links are emptied (here they then fail to load): the warning goes, and the links
        // part says why in their place.
        composeRule.runOnIdle {
            overview.value = null
            linksError.value = "No internet connection."
        }
        composeRule.onNode(isDialog()).assertDoesNotExist()
        list.performScrollToNode(hasText("No internet connection."))
        composeRule.onNodeWithText("Loading links…").assertDoesNotExist()
        // They load again: the warning doesn't come back by itself.
        composeRule.runOnIdle {
            overview.value = links
            linksError.value = null
        }
        composeRule.onNode(isDialog()).assertDoesNotExist()

        // The same for a connection's second warning.
        list.performScrollToNode(hasTestTag(appConnectionRevokeTag("jordan")))
        composeRule.onNodeWithTag(appConnectionRevokeTag("jordan")).performClick()
        composeRule.onNodeWithTag(REVOKE_CONTINUE_TAG).performClick()
        composeRule.onNodeWithTag(REVOKE_NAME_FIELD_TAG).performTextInput("Jordan Ellis")
        composeRule.onNodeWithTag(REVOKE_CONFIRM_TAG).assertIsEnabled()
        composeRule.runOnIdle { connections.value = null }
        composeRule.onNode(isDialog()).assertDoesNotExist()
        composeRule.runOnIdle { connections.value = loaded }
        composeRule.onNode(isDialog()).assertDoesNotExist()
        composeRule.runOnIdle {
            assertTrue(revokedLinks.isEmpty())
            assertTrue(revoked.isEmpty())
        }
    }

    /**
     * Where the site has the iPhone/iPad web app, Connect someone asks for the person, then the
     * device: Android, first, makes a link as before; iPhone or iPad makes a code. The code's card
     * shows the web app's address and the code (spelled out for TalkBack), shares it, and copies
     * the same message marked sensitive. Each recent one says which it is, and a code's warning
     * says code.
     */
    @Test
    fun connect_anIphoneOrIpadGetsACodeAndItsAddressToShareOrCopy() {
        val links = mutableListOf<String>()
        val codes = mutableListOf<String>()
        val shares = mutableListOf<String>()
        val created = mutableStateOf<CreatedWebCode?>(null)
        val overview = ConnectLinkOverview(
            people = listOf(
                ConnectLinkPerson("participant-1", "Jordan Ellis", "Group 1"),
                ConnectLinkPerson("participant-2", "Alex Mokoena", "Group 2"),
            ),
            links = listOf(
                ConnectLink(
                    id = "code-waiting",
                    participantId = "participant-2",
                    participantName = "Alex Mokoena",
                    groupLabel = "Group 2",
                    createdByName = "Sam Secretary",
                    createdAt = "2030-01-01 11:00:00",
                    expiresAt = "2030-01-02 11:00:00",
                    usedAt = null,
                    revokedAt = null,
                    revokedByName = null,
                    status = ConnectLinkStatus.WAITING,
                    clientType = ConnectClientType.WEB,
                ),
                ConnectLink(
                    id = "link-used",
                    participantId = "participant-1",
                    participantName = "Jordan Ellis",
                    groupLabel = "Group 1",
                    createdByName = null,
                    createdAt = "2030-01-01 08:00:00",
                    expiresAt = "2030-01-02 08:00:00",
                    usedAt = "2030-01-01 08:30:00",
                    revokedAt = null,
                    revokedByName = null,
                    status = ConnectLinkStatus.USED,
                ),
            ),
            webCodes = true,
        )
        setLargeText {
            ConnectScreen(
                showLinks = true,
                overview = overview,
                busy = false,
                created = null,
                onRefresh = {},
                onCreate = { links += it },
                onRevoke = {},
                onDismissCreated = { created.value = null },
                connections = AppConnections(emptyList()),
                connectionsBusy = false,
                connectionsError = null,
                onRevokeConnection = {},
                zone = ZoneId.of("Africa/Johannesburg"),
                createdCode = created.value,
                onCreateCode = { codes += it },
                onShareCode = { shares += it.id },
            )
        }
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)
        composeRule.onNodeWithText("Send a connect link or code").assertExists()

        // Each recent one says which it is.
        list.performScrollToNode(hasTestTag(connectLinkCardTag("code-waiting")))
        composeRule.onNode(hasText("Connection code") and hasAnyAncestor(hasTestTag(connectLinkCardTag("code-waiting")))).assertExists()
        list.performScrollToNode(hasTestTag(connectLinkCardTag("link-used")))
        composeRule.onNode(hasText("Connect link") and hasAnyAncestor(hasTestTag(connectLinkCardTag("link-used")))).assertExists()
        composeRule.onNodeWithText("The web app is connected.", substring = true).assertDoesNotExist()
        // A waiting code's warning says code.
        list.performScrollToNode(hasText("Revoke") and hasClickAction())
        composeRule.onNode(hasText("Revoke") and hasClickAction()).performClick()
        composeRule.onNodeWithText("Revoke the code for Alex Mokoena?").assertExists()
        composeRule.onNode(hasText("Cancel") and hasAnyAncestor(isDialog())).performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()

        // The person comes first: Next stays off until one is chosen. The dialog takes the phone's
        // own text size, not this test's: at 2.0 on a small phone the people can be below the
        // fold, so each row is scrolled into view before it is tapped.
        list.performScrollToNode(hasTestTag(CONNECT_LINK_CREATE_TAG))
        composeRule.onNodeWithTag(CONNECT_LINK_CREATE_TAG).assert(hasText(CONNECT_SOMEONE)).performClick()
        composeRule.onNodeWithText("Who is it for?").assertExists()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertIsNotEnabled()
        composeRule.onNode(hasText("Jordan Ellis") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertIsEnabled().performClick()
        // Then the device, Android first, which makes a link as before. The choice is named, so
        // TalkBack says what it is about.
        composeRule.onNodeWithText("Connect Jordan Ellis").assertExists()
        composeRule.onNode(hasText(CONNECT_KIND_HEADING) and hasAnyAncestor(isDialog())).assertExists()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create link"))
        composeRule.onNode(hasText("iPhone or iPad") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNode(hasText(connectDeviceNote(ConnectKind.PUBLISHER, ConnectClientType.WEB)) and hasAnyAncestor(isDialog()))
            .assertExists()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create code")).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("participant-1"), codes)
            assertTrue(links.isEmpty())
        }
        // Opened again, it starts at the people, then Android; Back goes from the device to the people.
        list.performScrollToNode(hasTestTag(CONNECT_LINK_CREATE_TAG))
        composeRule.onNodeWithTag(CONNECT_LINK_CREATE_TAG).performClick()
        composeRule.onNode(hasText("Alex Mokoena") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).performClick()
        composeRule.onNodeWithTag(CONNECT_DEVICE_BACK_TAG).performClick()
        composeRule.onNodeWithText("Who is it for?").assertExists()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertIsEnabled().performClick()
        // Android's own Back (TalkBack's back gesture too) does the same, keeping the person chosen,
        // rather than closing the dialog.
        composeRule.onNodeWithText("Connect Alex Mokoena").assertExists()
        Espresso.pressBack()
        composeRule.onNodeWithText("Who is it for?").assertExists()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertIsEnabled().performClick()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create link")).performClick()
        composeRule.runOnIdle { assertEquals(listOf("participant-2"), links) }

        val code = CreatedWebCode(
            id = "code-new",
            code = "7KQ4M9X2B6TD",
            appUrl = "https://example.test/clm/app/",
            expiresAt = "2030-01-02 12:00:00",
            participantName = "Jordan Ellis",
        )
        composeRule.runOnUiThread { created.value = code }
        // TalkBack reads the card's title out when it appears.
        list.performScrollToNode(hasText("Code for Jordan Ellis is ready"))
        composeRule.onNodeWithText("Code for Jordan Ellis is ready")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite))
        list.performScrollToNode(hasTestTag(WEB_CODE_ADDRESS_TAG))
        composeRule.onNodeWithTag(WEB_CODE_ADDRESS_TAG).assert(hasText("https://example.test/clm/app/"))
        list.performScrollToNode(hasTestTag(WEB_CODE_TAG))
        composeRule.onNodeWithTag(WEB_CODE_TAG)
            .assert(hasText("7KQ4-M9X2-B6TD"))
            .assert(hasContentDescription("Connection code: 7 K Q 4, M 9 X 2, B 6 T D"))
        list.performScrollToNode(hasText("Tap Share, then Add to Home Screen.", substring = true))
        list.performScrollToNode(hasText(WEB_CODE_IOS_NOTE))
        list.performScrollToNode(hasText("Send it only to Jordan Ellis.", substring = true))

        list.performScrollToNode(hasTestTag(WEB_CODE_SHARE_TAG))
        composeRule.onNodeWithTag(WEB_CODE_SHARE_TAG).assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.runOnIdle { assertEquals(listOf("code-new"), shares) }
        list.performScrollToNode(hasTestTag(WEB_CODE_COPY_TAG))
        composeRule.onNodeWithTag(WEB_CODE_COPY_TAG).assertHeightIsAtLeast(Dimens.minTouchTarget).performClick()
        composeRule.waitForIdle()
        val copied = composeRule.runOnUiThread {
            composeRule.activity.getSystemService(ClipboardManager::class.java).primaryClip
        }
        assertEquals(webCodeShareText(code), copied?.getItemAt(0)?.text?.toString())
        assertTrue(copied?.description?.extras?.getBoolean(IS_SENSITIVE_EXTRA) == true)

        list.performScrollToNode(hasText("Done") and hasClickAction())
        composeRule.onNode(hasText("Done") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(WEB_CODE_CARD_TAG).assertDoesNotExist()
    }

    /**
     * On the Secretary's phone, WordPress lists him as an administrator he may connect himself,
     * and the Coordinator as one he may not, with its reason. The dialog says so, the device step
     * says what an administrator's link or code gives, and the card for a new administrator link
     * names it, with the screen lock its phone needs. A recent administrator link says so, and so
     * does its warning.
     */
    @Test
    fun connect_theSecretaryConnectsHimselfAsAnAdministratorButNotTheCoordinator() {
        val links = mutableListOf<String>()
        val codes = mutableListOf<String>()
        val created = mutableStateOf<CreatedConnectLink?>(null)
        val reason = "Only the Coordinator can connect another administrator's app."
        val overview = ConnectLinkOverview(
            people = listOf(
                ConnectLinkPerson("participant-1", "Jordan Ellis", "Group 1"),
                ConnectLinkPerson("participant-3", "Sam Secretary", "Group 1", ConnectKind.ADMINISTRATOR, "Secretary"),
                ConnectLinkPerson(
                    "participant-4", "Chris Coordinator", "Group 2", ConnectKind.ADMINISTRATOR, "Coordinator",
                    available = false, reason = reason,
                ),
            ),
            links = listOf(
                ConnectLink(
                    id = "admin-link-waiting",
                    participantId = "participant-3",
                    participantName = "Sam Secretary",
                    groupLabel = "Group 1",
                    createdByName = "Sam Secretary",
                    createdAt = "2030-01-01 12:30:00",
                    expiresAt = "2030-01-02 12:30:00",
                    usedAt = null,
                    revokedAt = null,
                    revokedByName = null,
                    status = ConnectLinkStatus.WAITING,
                    clientType = ConnectClientType.ANDROID,
                    kind = ConnectKind.ADMINISTRATOR,
                    roleLabel = "Secretary",
                ),
            ),
            webCodes = true,
            decidesKind = true,
        )
        setLargeText {
            ConnectScreen(
                showLinks = true,
                overview = overview,
                busy = false,
                created = created.value,
                onRefresh = {},
                onCreate = { links += it },
                onRevoke = {},
                onDismissCreated = { created.value = null },
                connections = AppConnections(emptyList()),
                connectionsBusy = false,
                connectionsError = null,
                onRevokeConnection = {},
                onShare = {},
                zone = ZoneId.of("Africa/Johannesburg"),
                onCreateCode = { codes += it },
            )
        }
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)
        // The part says who gets an administrator's.
        list.performScrollToNode(hasText(connectAdministratorNote(codes = true)))

        // A recent administrator link says so, and so does its warning.
        list.performScrollToNode(hasTestTag(connectLinkCardTag("admin-link-waiting")))
        composeRule.onNode(
            hasText("Administrator Android link (Secretary)") and hasAnyAncestor(hasTestTag(connectLinkCardTag("admin-link-waiting"))),
        ).assertExists()
        list.performScrollToNode(hasText("Revoke") and hasClickAction())
        composeRule.onNode(hasText("Revoke") and hasClickAction()).performClick()
        composeRule.onNodeWithText("Revoke the administrator link for Sam Secretary?").assertExists()
        composeRule.onNode(hasText("Cancel") and hasAnyAncestor(isDialog())).performClick()
        composeRule.onNode(isDialog()).assertDoesNotExist()

        // The Coordinator shows as an administrator who can't be chosen here, with WordPress's reason.
        list.performScrollToNode(hasTestTag(CONNECT_LINK_CREATE_TAG))
        composeRule.onNodeWithTag(CONNECT_LINK_CREATE_TAG).performClick()
        composeRule.onNode(hasText("Chris Coordinator") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .assertIsNotEnabled()
            .assert(hasText(reason))
            .assert(hasText("Administrator · Coordinator", substring = true))
            .performClick()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertIsNotEnabled()
        // He may connect himself: he is listed as an administrator, the Secretary.
        composeRule.onNode(hasText("Sam Secretary") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .assertIsEnabled()
            .assert(hasText("Administrator · Secretary", substring = true))
            .performClick()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertIsEnabled().performClick()
        composeRule.onNodeWithText("Connect Sam Secretary").assertExists()
        composeRule.onNode(
            hasText(connectDeviceNote(ConnectKind.ADMINISTRATOR, ConnectClientType.ANDROID)) and hasAnyAncestor(isDialog()),
        ).performScrollTo()
        composeRule.onNode(hasText("iPhone or iPad") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNode(
            hasText(connectDeviceNote(ConnectKind.ADMINISTRATOR, ConnectClientType.WEB)) and hasAnyAncestor(isDialog()),
        ).performScrollTo()
        // The button names what WordPress will make, as the device step does.
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create administrator code"))
        composeRule.onNode(hasText("Android phone") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create administrator link")).performClick()
        composeRule.runOnIdle {
            assertEquals(listOf("participant-3"), links)
            assertTrue(codes.isEmpty())
        }

        // WordPress made an administrator link: its card names it and the screen lock it needs.
        composeRule.runOnUiThread {
            created.value = CreatedConnectLink(
                "link-new",
                "https://example.test/clm/connect/#c=${"N".repeat(43)}&r=%2Fwp-json%2Fclm-mobile%2Fv1&m=a",
                "2030-01-02 12:30:00",
                "Sam Secretary",
                ConnectKind.ADMINISTRATOR,
                "Secretary",
            )
        }
        list.performScrollToNode(hasText("Administrator link for Sam Secretary (Secretary) is ready"))
        composeRule.onNodeWithText("Administrator link for Sam Secretary (Secretary) is ready")
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite))
        list.performScrollToNode(hasText("Whoever opens it first gets their administrator access.", substring = true))
        list.performScrollToNode(hasText(ADMINISTRATOR_LINK_PHONE_NOTE))
        composeRule.onNodeWithText("N".repeat(43), substring = true).assertDoesNotExist()
        list.performScrollToNode(hasText("Done") and hasClickAction())
        composeRule.onNode(hasText("Done") and hasClickAction()).performClick()
        composeRule.onNodeWithTag(CREATED_LINK_CARD_TAG).assertDoesNotExist()
    }

    /**
     * Where WordPress can't serve the web app (webCodes false) but still decides the kind, there is
     * no device step to say what an administrator's link gives. Once one is chosen, the people step
     * says it under the people, and its button that it makes an administrator link.
     */
    @Test
    fun connect_withoutCodesAnAdministratorsLinkSaysWhatItGivesBeforeItIsMade() {
        val links = mutableListOf<String>()
        val adminNote = connectDeviceNote(ConnectKind.ADMINISTRATOR, ConnectClientType.ANDROID)
        val overview = ConnectLinkOverview(
            people = listOf(
                ConnectLinkPerson("participant-1", "Jordan Ellis", "Group 1"),
                ConnectLinkPerson("participant-3", "Sam Secretary", "Group 1", ConnectKind.ADMINISTRATOR, "Secretary"),
            ),
            links = emptyList(),
            webCodes = false,
            decidesKind = true,
        )
        setLargeText {
            ConnectScreen(
                showLinks = true,
                overview = overview,
                busy = false,
                created = null,
                onRefresh = {},
                onCreate = { links += it },
                onRevoke = {},
                onDismissCreated = {},
                connections = AppConnections(emptyList()),
                connectionsBusy = false,
                connectionsError = null,
                onRevokeConnection = {},
                onShare = {},
                zone = ZoneId.of("Africa/Johannesburg"),
            )
        }
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)
        composeRule.onNodeWithText("Send a connect link").assertExists()
        list.performScrollToNode(hasText(connectAdministratorNote(codes = false)))
        list.performScrollToNode(hasTestTag(CONNECT_LINK_CREATE_TAG))
        composeRule.onNodeWithTag(CONNECT_LINK_CREATE_TAG).assert(hasText(CONNECT_SOMEONE)).performClick()

        // No device to choose: the people step makes the link, once someone is chosen.
        composeRule.onNodeWithText("Who is the link for?").assertExists()
        composeRule.onNodeWithTag(CONNECT_PERSON_NEXT_TAG).assertDoesNotExist()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assertIsNotEnabled()
        composeRule.onNode(hasText(adminNote) and hasAnyAncestor(isDialog())).assertDoesNotExist()

        // An administrator chosen: the button, and a note under the people (read out by TalkBack), say what it makes.
        composeRule.onNode(hasText("Sam Secretary") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .assert(hasText("Administrator · Secretary", substring = true))
            .performClick()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG)
            .assertIsEnabled()
            .assert(hasText("Create administrator link"))
        composeRule.onNode(hasText(adminNote) and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite))

        // A publisher chosen instead: a link, as before, and no note.
        composeRule.onNode(hasText("Jordan Ellis") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create link"))
        composeRule.onNode(hasText(adminNote) and hasAnyAncestor(isDialog())).assertDoesNotExist()

        composeRule.onNode(hasText("Sam Secretary") and hasClickAction() and hasAnyAncestor(isDialog()))
            .performScrollTo()
            .performClick()
        composeRule.onNodeWithTag(CONNECT_LINK_CONFIRM_CREATE_TAG).assert(hasText("Create administrator link")).performClick()
        composeRule.runOnIdle { assertEquals(listOf("participant-3"), links) }
        composeRule.onNode(isDialog()).assertDoesNotExist()
    }

    @Test
    fun connect_thisPhoneIsNeverDisconnectedFromTheListAndDisconnectedOnesAreApart() {
        val revoked = mutableListOf<String>()
        setConnect(
            AppConnections(
                listOf(
                    connection("this-phone", "Chris Coordinator", administrator = true, thisDevice = true),
                    connection("sam-ipad", "Sam Secretary", administrator = true, web = true, status = AppConnectionStatus.NEEDS_ATTENTION),
                    connection("alex", "Alex Mokoena", web = true, status = AppConnectionStatus.DISCONNECTED),
                    connection("old", "Jordan Ellis", status = AppConnectionStatus.EXPIRED),
                ),
            ),
            revoked,
        )
        val list = composeRule.onNodeWithTag(CONNECT_LINKS_LIST_TAG)
        // Only Connected counts as connected, as on WordPress's Mobile App page.
        list.performScrollToNode(hasText("Connected (1)"))
        // This phone says where it is disconnected instead of offering Disconnect.
        list.performScrollToNode(hasTestTag(appConnectionCardTag("this-phone")))
        composeRule.onNodeWithText("This is the phone you’re using. To disconnect it, use Settings > Disconnect.").assertExists()
        composeRule.onNodeWithTag(appConnectionRevokeTag("this-phone")).assertDoesNotExist()
        composeRule.onNodeWithTag(appConnectionCardTag("sam-ipad")).assertDoesNotExist()
        composeRule.onNodeWithTag(appConnectionCardTag("alex")).assertDoesNotExist()

        // Needs attention, expired and disconnected ones are listed apart.
        list.performScrollToNode(hasText("Disconnected (3)"))
        composeRule.onNodeWithText("Disconnected (3)").performClick()
        list.performScrollToNode(hasTestTag(appConnectionCardTag("sam-ipad")))
        composeRule.onNodeWithText("Administrator · web app · iPad").assertExists()
        composeRule.onNodeWithText("Needs attention").assertExists()
        // It can still be disconnected for good.
        composeRule.onNodeWithTag(appConnectionRevokeTag("sam-ipad")).assertExists()
        list.performScrollToNode(hasTestTag(appConnectionCardTag("alex")))
        composeRule.onNodeWithTag(appConnectionRevokeTag("alex")).assertDoesNotExist()
        // An expired connection can still be disconnected for good.
        list.performScrollToNode(hasTestTag(appConnectionRevokeTag("old")))
        composeRule.onNodeWithTag(appConnectionCardTag("this-phone")).assertDoesNotExist()
        composeRule.runOnIdle { assertTrue(revoked.isEmpty()) }
    }

    private fun visitingTalk(id: String, date: String, speaker: String, hospitality: PublicTalkHospitality?, stays: Boolean = false) = PublicTalk(
        id = id,
        date = date,
        talkNumber = 12,
        title = "A Hope for the Future",
        speakerName = speaker,
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = "Riley Example",
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = "Jamie Example",
        songNumber = 32,
        status = "planned",
        rowVersion = 1,
        hospitality = hospitality,
        speakerCongregation = "Hollybank",
        hasMedia = false,
        speakerStays = stays,
    )

    @Test
    fun publicTalks_aTalkCoordinatorSeesWhoHostsEachVisitingSpeakerAndWhoHasNoOffer() {
        val opened = mutableListOf<Pair<LocalDate, String?>>()
        val manager = mutableStateOf(true)
        setLargeText {
            val shown = manager.value
            val hosted = if (shown) {
                PublicTalkHospitality(canOffer = false, arranged = true, mine = false, hostName = "Ada Host", hostShown = true)
            } else {
                PublicTalkHospitality(canOffer = true, arranged = true, mine = false)
            }
            val open = if (shown) {
                PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true)
            } else {
                PublicTalkHospitality(canOffer = true, arranged = false, mine = false)
            }
            PublicTalksScreen(
                schedule = Schedule(
                    from = "2030-01-09",
                    to = "2030-04-09",
                    weeks = emptyList(),
                    serviceAssignments = emptyList(),
                    publicTalks = listOf(
                        visitingTalk("t-1", "2030-01-13", "Vic Visitor", hosted),
                        visitingTalk("t-2", "2030-01-20", "Sam Visitor", open, stays = true),
                    ),
                    canManagePublicTalks = shown,
                ),
                loading = false,
                today = today,
                onRefresh = {},
                onOpenSchedule = { date, focus -> opened += date to focus },
            )
        }

        val list = composeRule.onNode(hasScrollAction())
        composeRule.onNodeWithTag(HOSPITALITY_SUMMARY_TAG).assertIsDisplayed()
        composeRule.onNodeWithText("1 of 2 visiting speakers has a host.").assertIsDisplayed()
        composeRule.onNodeWithText("Host: Ada Host").assertExists()
        composeRule.onNodeWithText("No offer yet").assertExists()
        composeRule.onNodeWithText("Stays for hospitality").assertExists()
        // Tapping a speaker opens that talk in the schedule.
        composeRule.onNodeWithTag(hospitalitySummaryRowTag("t-2")).performScrollTo().performClick()
        composeRule.runOnIdle { assertEquals(listOf(LocalDate.of(2030, 1, 20) to "talk:t-2"), opened) }
        // Each talk's card says it too.
        list.performScrollToNode(hasText("Hospitality is arranged: Ada Host."))
        list.performScrollToNode(hasText(NO_HOSPITALITY_OFFER_TEXT))

        // A phone WordPress doesn't tell who hosts shows no summary and no names.
        composeRule.runOnIdle { manager.value = false }
        list.performScrollToNode(hasText("Hospitality is arranged."))
        composeRule.onNodeWithTag(HOSPITALITY_SUMMARY_TAG).assertDoesNotExist()
        composeRule.onNodeWithText("Ada Host", substring = true).assertDoesNotExist()
        composeRule.onNodeWithText(NO_HOSPITALITY_OFFER_TEXT).assertDoesNotExist()
    }
}
