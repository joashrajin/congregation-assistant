package za.org.congregationassistant.ui.screens

import androidx.activity.ComponentActivity
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotDisplayed
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isFocused
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeUp
import androidx.compose.ui.unit.Density
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import java.time.LocalDate

/**
 * Tapping an assignment on the Overview opens the schedule at it: the right week, scrolled to
 * the part or support role, highlighted for a few seconds and taking input focus once (which
 * TalkBack follows). The request lasts until the highlight ends, and the person's own
 * scrolling (touch or TalkBack) or another week ends it sooner. Most tests step the clock by hand, so the
 * highlight's few seconds can be seen to start and end.
 */
@RunWith(AndroidJUnit4::class)
class ScheduleOpenAtAssignmentTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun largeText_opensAtThePartOnceTheScheduleLoadsAndHighlightsItForAFewSeconds() {
        val screen = ScheduleUnderTest(schedule = null, loading = true, focus = "meeting:a-reader", fontScale = 2f)
        composeRule.onNodeWithText("Loading schedule").assertIsDisplayed()
        stepClockByHand {
            // The first load is still running: the request waits for it.
            frames(10)
            assertEquals(0, screen.handled)
            assertEquals("meeting:a-reader", screen.focus.value)

            // It arrives. The reader's part is the last of a long week, far below the week's date.
            screen.change {
                schedule.value = longSchedule()
                loading.value = false
            }
            advanceUntil("the reader's part to be highlighted") { highlighted() == 1 }
            val row = composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG)
            row.assertTextContains("Reader").assertTextContains("Ruth Reader")
            assertWhollyInView(row)
            // TalkBack starts on it.
            row.assertIsFocused()
            composeRule.onNodeWithText(friendlyDate(LATER_MEETING)).assertIsNotDisplayed()
            // The request lasts while the highlight shows, so a schedule shown again places it again.
            assertEquals(0, screen.handled)

            // A reload lands while it shows (the app refreshes when it comes back): the part stays
            // exactly where it is, frame by frame, without a frame at the card's top.
            val opened = screen.position
            screen.change { loading.value = true }
            repeat(5) {
                composeRule.mainClock.advanceTimeByFrame()
                assertEquals("frame $it of the reload", opened, screen.position)
            }
            screen.change {
                schedule.value = longSchedule()
                loading.value = false
            }
            repeat(20) {
                composeRule.mainClock.advanceTimeByFrame()
                assertEquals("frame $it after the reload", opened, screen.position)
            }
            assertEquals(1, highlighted())

            // The highlight lasts a few seconds, then goes, and the list stays where it is.
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS - 1_000)
            assertEquals(1, highlighted())
            composeRule.mainClock.advanceTimeBy(2_000)
            assertEquals(0, highlighted())
            assertEquals(1, screen.handled)
            assertNull(screen.focus.value)
            assertEquals(opened, screen.position)
            assertWhollyInView(composeRule.onNodeWithText("Ruth Reader"))
        }
    }

    @Test
    fun opensAtASupportRoleOrTalkBelowTheTopCardsAndWaitsForAReloadThatMayBringIt() {
        // An administrator phone: a notices card and the edit card come above the week.
        val screen = ScheduleUnderTest(
            schedule = longSchedule().copy(publisherNotices = listOf(notice())),
            focus = "support:s-platform:weekend",
            scopes = listOf("schedule:read", "schedule:swap"),
        )
        stepClockByHand {
            // A weekend support role, on the week's support card below the long midweek card.
            advanceUntil("the platform role to be highlighted") { highlighted() == 1 }
            val platform = composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG)
            platform.assertTextContains("Platform").assertTextContains("Pule Platform")
            assertWhollyInView(platform)
            platform.assertIsFocused()

            // A newer request replaces it: the whole talk, as the Overview's public talk card opens
            // it. TalkBack starts on the talk's date.
            screen.change { focus.value = "talk:t-later" }
            advanceUntil("the talk to be highlighted") { highlighted(hasText(friendlyDate(LATER_SUNDAY))) == 1 }
            composeRule.onNode(hasText(friendlyDate(LATER_SUNDAY)) and hasAnyAncestor(hasTestTag(SCHEDULE_HIGHLIGHT_TAG)))
                .assertIsFocused()
            assertWhollyInView(composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG))
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS + 1_000)
            assertEquals(1, screen.handled)

            // A part added since this copy: while a reload runs, the request waits for it...
            screen.change {
                loading.value = true
                focus.value = "meeting:a-new"
            }
            frames(10)
            assertEquals(1, screen.handled)
            assertEquals(0, highlighted())
            // ...which brings it.
            screen.change {
                schedule.value = longSchedule(extraPart = true).copy(publisherNotices = listOf(notice()))
                loading.value = false
            }
            advanceUntil("the new part to be highlighted") { highlighted(hasText("Nia New")) == 1 }
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS + 1_000)
            assertEquals(2, screen.handled)

            // A part that has gone is forgotten at once, and the list stays where it is.
            screen.change { focus.value = "meeting:a-gone" }
            frames(10)
            assertEquals(3, screen.handled)
            assertEquals(0, highlighted())
            assertWhollyInView(composeRule.onNodeWithText("Nia New"))
        }
    }

    @Test
    fun opensAtATalkRoleAServiceDutyAMidweekSupportRoleAndAWholeMeeting() {
        val screen = ScheduleUnderTest(schedule = longSchedule())
        stepClockByHand {
            fun opensAt(target: String, holder: String, role: String) {
                screen.change { focus.value = target }
                advanceUntil("$target to be highlighted") { highlighted(hasText(holder)) == 1 }
                val row = composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG)
                row.assertTextContains(role)
                assertWhollyInView(row)
                row.assertIsFocused()
                composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS + 1_000)
                assertEquals(0, highlighted())
            }
            // Next Sunday's Watchtower reader, a group's literature cart and a midweek support role.
            opensAt("talk:t-later:watchtower_reader", holder = "Wendy Watchtower", role = "Watchtower reader")
            opensAt("service:svc-cart", holder = "Group 2", role = "Group")
            opensAt("support:s-sound:midweek", holder = "Sizwe Sound", role = "Sound")
            assertEquals(3, screen.handled)

            // Hosting Sunday's visiting speaker has no row of its own: it opens at the whole talk,
            // which has Withdraw hospitality on it. TalkBack starts on the talk's date.
            screen.change { focus.value = "talk:t-later:hospitality_host" }
            val talkDate = hasText(friendlyDate(LATER_SUNDAY))
            advanceUntil("the hosted talk to be highlighted") { highlighted(talkDate) == 1 }
            composeRule.onNode(talkDate and hasAnyAncestor(hasTestTag(SCHEDULE_HIGHLIGHT_TAG))).assertIsFocused()
            assertWhollyInView(composeRule.onNodeWithTag(SCHEDULE_HIGHLIGHT_TAG))
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS + 1_000)
            assertEquals(4, screen.handled)

            // The Overview's next midweek meeting opens at the whole meeting; TalkBack starts on its date.
            screen.change { focus.value = "week:week-later" }
            val date = hasText(friendlyDate(LATER_MEETING))
            advanceUntil("the meeting to be highlighted") { highlighted(date) == 1 }
            val heading = composeRule.onNode(date and hasAnyAncestor(hasTestTag(SCHEDULE_HIGHLIGHT_TAG)))
            heading.assertIsFocused()
            assertWhollyInView(heading)
        }
    }

    @Test
    fun aReloadThatAddsNoticesShowsThemAtTheTopOfAListAtItsTop() {
        // An administrator's schedule at its top, with no notices yet.
        val screen = ScheduleUnderTest(schedule = longSchedule(), scopes = listOf("schedule:read", "schedule:swap"))
        composeRule.onNodeWithTag(PUBLISHER_NOTICES_TAG).assertDoesNotExist()
        assertEquals(0 to 0, screen.position)

        // A publisher says they can't do a part, and the next load brings the notice: it shows at
        // the top, with its Mark handled button, not out of sight above the week.
        screen.change { schedule.value = longSchedule().copy(publisherNotices = listOf(notice())) }
        composeRule.waitForIdle()
        composeRule.onNodeWithTag(PUBLISHER_NOTICES_TAG).assertIsDisplayed()
        assertEquals(0 to 0, screen.position)
    }

    @Test
    fun theirOwnScrollingWinsOverARequest() {
        // A request waits for a reload to bring the part; meanwhile they scroll the copy on screen.
        val screen = ScheduleUnderTest(schedule = longSchedule(), loading = true, focus = "meeting:a-new", fontScale = 2f)
        composeRule.waitForIdle()
        assertEquals(0, screen.handled)
        val list = composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG)
        list.performTouchInput { swipeUp() }
        composeRule.waitForIdle()
        // Their scrolling wins: the request is forgotten...
        assertEquals(1, screen.handled)
        assertNull(screen.focus.value)
        val scrolled = screen.position
        assertTrue("The swipe must have scrolled the list", scrolled != (0 to 0))
        // ...so the reload that brings the part leaves the list where they put it.
        screen.change {
            schedule.value = longSchedule(extraPart = true)
            loading.value = false
        }
        composeRule.waitForIdle()
        assertEquals(0, highlighted())
        assertEquals(scrolled, screen.position)

        // A finger already on the list when a request comes refuses its scroll, and the request
        // is done with...
        list.performTouchInput {
            down(center)
            moveBy(Offset(0f, -viewConfiguration.touchSlop * 3))
        }
        composeRule.waitForIdle()
        screen.change { focus.value = "meeting:a-reader" }
        composeRule.waitForIdle()
        assertEquals(2, screen.handled)
        assertNull(screen.focus.value)
        assertEquals(0, highlighted())
        list.performTouchInput { up() }
        composeRule.waitForIdle()
        // ...so a later reload doesn't jump to it either.
        val left = screen.position
        screen.change { loading.value = true }
        composeRule.waitForIdle()
        screen.change { loading.value = false }
        composeRule.waitForIdle()
        assertEquals(0, highlighted())
        assertEquals(left, screen.position)

        // A screen reader's scrolling is theirs too, though it is no drag. On a copy without the
        // new part, a request for it waits for a reload while they move on with TalkBack's
        // scroll action...
        screen.change {
            schedule.value = longSchedule()
            loading.value = true
            focus.value = "meeting:a-new"
        }
        composeRule.waitForIdle()
        assertEquals(2, screen.handled)
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(SCHEDULE_PULL_TO_REFRESH_TAG)))
            .performSemanticsAction(SemanticsActions.ScrollBy) { scrollBy -> check(scrollBy(0f, -400f)) }
        composeRule.waitForIdle()
        assertEquals(3, screen.handled)
        assertNull(screen.focus.value)
        // ...and the reload that brings the part leaves them where they are reading.
        val reading = screen.position
        screen.change {
            schedule.value = longSchedule(extraPart = true)
            loading.value = false
        }
        composeRule.waitForIdle()
        assertEquals(0, highlighted())
        assertEquals(reading, screen.position)
    }

    @Test
    fun anotherWeekEndsTheHighlightAndComingBackStaysAtTheWeeksTop() {
        val screen = ScheduleUnderTest(schedule = longSchedule(), focus = "meeting:a-reader", fontScale = 2f)
        stepClockByHand {
            advanceUntil("the reader's part to be highlighted") { highlighted() == 1 }
            // Within the highlight's few seconds they go to the week before (the app forgets the
            // request as it changes the week), then come back.
            screen.change {
                week.value = THIS_WEEK
                focus.value = null
            }
            frames(20)
            assertEquals(0, highlighted())
            screen.change { week.value = LATER_WEEK }
            frames(30)
            // The week opens at its controls, as any week change does, and stays there: the
            // reader's row neither takes focus again nor scrolls back into view.
            assertEquals(0, highlighted())
            assertEquals(0 to 0, screen.position)
            composeRule.onNodeWithText(friendlyDate(LATER_MEETING)).assertIsDisplayed()
            composeRule.onNodeWithText("Ruth Reader").assertIsNotDisplayed()
            assertEquals(0, composeRule.onAllNodes(isFocused(), useUnmergedTree = true).fetchSemanticsNodes().size)
        }
    }

    /** The schedule screen, with inputs the test changes as the app's state would. */
    private inner class ScheduleUnderTest(
        schedule: Schedule?,
        loading: Boolean = false,
        focus: String? = null,
        scopes: List<String> = listOf("schedule:read"),
        fontScale: Float = 1f,
    ) {
        val schedule = mutableStateOf(schedule)
        val loading = mutableStateOf(loading)
        val focus = mutableStateOf(focus)
        val week = mutableStateOf(LATER_WEEK)
        val listState = LazyListState()
        var handled = 0

        val position: Pair<Int, Int>
            get() = listState.firstVisibleItemIndex to listState.firstVisibleItemScrollOffset

        init {
            setSchedule(fontScale) {
                ScheduleScreen(
                    schedule = this.schedule.value,
                    loading = this.loading.value,
                    scopes = scopes,
                    selectedWeekStart = week.value,
                    currentWeekStart = THIS_WEEK,
                    showAllWeeks = false,
                    onRefresh = {},
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                    listState = listState,
                    focus = this.focus.value,
                    onFocusHandled = {
                        handled += 1
                        this.focus.value = null
                    },
                )
            }
        }

        fun change(block: ScheduleUnderTest.() -> Unit) = composeRule.runOnUiThread { block() }
    }

    private fun setSchedule(fontScale: Float, content: @Composable () -> Unit) {
        composeRule.setContent {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale)) {
                CongregationAssistantTheme(darkTheme = false, content = content)
            }
        }
    }

    private fun stepClockByHand(block: () -> Unit) {
        composeRule.mainClock.autoAdvance = false
        try {
            block()
        } finally {
            composeRule.mainClock.autoAdvance = true
        }
    }

    private fun frames(count: Int) = repeat(count) { composeRule.mainClock.advanceTimeByFrame() }

    /** Steps one frame at a time until [condition] holds, as the clock is stepped by hand. */
    private fun advanceUntil(description: String, condition: () -> Boolean) {
        repeat(MAX_FRAMES) {
            if (condition()) return
            composeRule.mainClock.advanceTimeByFrame()
        }
        assertTrue("Timed out waiting for $description", condition())
    }

    /** How many highlighted things show (one at most), optionally only those matching [matcher]. */
    private fun highlighted(matcher: SemanticsMatcher? = null): Int =
        if (matcher == null) {
            composeRule.onAllNodesWithTag(SCHEDULE_HIGHLIGHT_TAG).fetchSemanticsNodes().size
        } else {
            composeRule.onAllNodes(matcher and hasAnyAncestor(hasTestTag(SCHEDULE_HIGHLIGHT_TAG)))
                .fetchSemanticsNodes().size +
                composeRule.onAllNodes(matcher and hasTestTag(SCHEDULE_HIGHLIGHT_TAG)).fetchSemanticsNodes().size
        }

    /** The node is on screen top to bottom, inside the schedule's list. */
    private fun assertWhollyInView(node: SemanticsNodeInteraction) {
        val list = composeRule.onNodeWithTag(SCHEDULE_PULL_TO_REFRESH_TAG).getUnclippedBoundsInRoot()
        val bounds = node.getUnclippedBoundsInRoot()
        assertTrue("$bounds must start inside the list $list", bounds.top >= list.top)
        assertTrue("$bounds must end inside the list $list", bounds.bottom <= list.bottom)
    }

    /**
     * This week's short meeting, then a long one: every part of an ordinary midweek meeting,
     * the reader of the Congregation Bible Study last, its support team, Sunday's talk and a
     * group's literature cart.
     */
    private fun longSchedule(extraPart: Boolean = false): Schedule {
        val parts = listOf(
            part("part-chairman", "treasures", "Chairman", "chairman" to "Chris Chair"),
            part("part-opening-prayer", "treasures", "Opening prayer", "prayer" to "Paul Prayer"),
            part("part-treasures", "treasures", "Treasures From God's Word", "speaker" to "Sam Speaker"),
            part("part-gems", "treasures", "Spiritual Gems", "speaker" to "Gary Gems"),
            part("part-bible-reading", "treasures", "Bible Reading", "student" to "Bongani Bible"),
            part("part-starting", "ministry", "Starting a Conversation", "student" to "Sipho Start", "assistant" to "Ayanda Assist"),
            part("part-following", "ministry", "Following Up", "student" to "Fikile Follow", "assistant" to "Lerato Assist"),
            part("part-disciples", "ministry", "Making Disciples", "student" to "Mandla Make", "assistant" to "Dineo Assist"),
            part("part-living", "living", "Local Needs", "speaker" to "Lwazi Local"),
            part("part-cbs", "living", "Congregation Bible Study", "conductor" to "Thabo Teach", "reader" to "Ruth Reader"),
        ) + if (extraPart) listOf(part("part-new", "living", "Concluding comments", "student" to "Nia New", id = "a-new")) else emptyList()
        val thisWeek = week("week-this", THIS_MEETING, THIS_SUNDAY, parts = parts.take(1), support = emptyList())
        val laterWeek = week(
            "week-later",
            LATER_MEETING,
            LATER_SUNDAY,
            parts = parts,
            support = listOf(
                support("s-sound", "Sound", "Sizwe Sound", "midweek"),
                support("s-microphones", "Microphones", "Mike Microphone", "both"),
                support("s-platform", "Platform", "Pule Platform", "weekend"),
                support("s-attendant", "Attendant", "Andile Attend", "weekend"),
            ),
        )
        return Schedule(
            from = "2030-01-07",
            to = "2030-01-27",
            weeks = listOf(thisWeek, laterWeek),
            serviceAssignments = listOf(cart()),
            publicTalks = listOf(talk("t-this", THIS_SUNDAY), talk("t-later", LATER_SUNDAY)),
            contractVersion = 2,
            terminology = ScheduleTerminology(
                midweekMeetingLabel = "Thursday meeting",
                weekendMeetingLabel = "Sunday meeting",
                publicTalkLabel = "Public talk",
            ),
            siteToday = "2030-01-09",
        )
    }

    private fun week(
        id: String,
        meeting: String,
        sunday: String,
        parts: List<MeetingPart>,
        support: List<SupportAssignment>,
    ): MeetingWeek = MeetingWeek(
        id = id,
        weekDate = meeting,
        bibleReading = "Isaiah 1–2",
        meetingDate = meeting,
        sundayDate = sunday,
        cancelled = false,
        rowVersion = "row-$id",
        parts = parts,
        supportAssignments = support,
        weekendDate = sunday,
    )

    /** A part with its roles and who holds them; each assignment's id is "a-" and the role's name. */
    private fun part(
        partId: String,
        section: String,
        title: String,
        vararg holders: Pair<String, String>,
        id: String? = null,
    ): MeetingPart {
        val slots = holders.map { (role, name) ->
            AssignmentSlot(
                role = role,
                assignment = PartAssignment(
                    id = id ?: if (partId == "part-cbs") "a-$role" else "a-$partId-$role",
                    role = role,
                    participantId = "p-$name",
                    displayName = name,
                ),
                canChange = true,
                canClear = true,
            )
        }
        return MeetingPart(
            id = partId,
            section = section,
            partNumber = 1,
            title = title,
            duration = 5,
            partType = partId,
            songNumber = null,
            startTimeOverride = null,
            assignments = slots.mapNotNull { it.assignment },
            assignmentSlots = slots,
        )
    }

    private fun support(id: String, label: String, name: String, scope: String): SupportAssignment = SupportAssignment(
        id = id,
        role = label.lowercase(),
        participantId = "p-$name",
        displayName = name,
        roleLabel = label,
        meetingScope = scope,
    )

    private fun talk(id: String, date: String): PublicTalk = PublicTalk(
        id = id,
        date = date,
        talkNumber = 12,
        title = "A Hope for the Future",
        speakerName = "Vusi Visitor",
        isLocal = true,
        speakerParticipantId = "p-speaker",
        chairmanParticipantId = "p-chairman",
        chairmanName = "Charles Chair",
        watchtowerReaderParticipantId = "p-watchtower",
        watchtowerReaderName = "Wendy Watchtower",
        songNumber = 32,
        status = "planned",
        rowVersion = 1,
    )

    /** Group 2's literature cart in the later week: a duty for the whole group. */
    private fun cart(): ServiceAssignment = ServiceAssignment(
        id = "svc-cart",
        kind = "cart_group",
        slotKey = "cart_group:2030-01-18",
        date = "2030-01-18",
        groupId = 2,
        groupLabel = "Group 2",
        participantId = null,
        participantName = null,
        version = 1,
        canEdit = false,
        needsReview = false,
        kindLabel = "Literature cart",
    )

    private fun notice(): PublisherNotice = PublisherNotice(
        id = "notice-1",
        kind = "midweek",
        target = "meeting:a-part-gems-speaker",
        date = LATER_MEETING,
        participantName = "Gary Gems",
        part = "Spiritual Gems",
        role = "speaker",
        reason = "",
    )

    private companion object {
        const val MAX_FRAMES = 240
        val THIS_WEEK: LocalDate = LocalDate.parse("2030-01-07")
        const val THIS_MEETING = "2030-01-10"
        const val THIS_SUNDAY = "2030-01-13"
        val LATER_WEEK: LocalDate = LocalDate.parse("2030-01-14")
        const val LATER_MEETING = "2030-01-17"
        const val LATER_SUNDAY = "2030-01-20"
    }
}
