package za.org.congregationassistant.ui.screens

import android.content.ClipData
import android.content.ClipboardManager
import androidx.activity.ComponentActivity
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollAction
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.unit.Density
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.ConfiguredSupportRole
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublisherNotice
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.SupportCopy
import za.org.congregationassistant.data.SupportCopySection
import za.org.congregationassistant.data.SupportPolicy
import za.org.congregationassistant.ui.theme.CongregationAssistantTheme
import java.time.LocalDate

/**
 * The schedule shows each week's support team once, for both of its meetings: one card, each
 * role on one row, and a role for one meeting only marked with it. Editing, the week's support
 * message, cancelled weeks, the Overview's ids for either meeting and the notices all work on
 * that one card.
 */
@RunWith(AndroidJUnit4::class)
class SupportTeamScheduleTest {
    @get:Rule
    val composeRule = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun aWeekShowsItsSupportTeamOnceWithEachRoleOnOneRow() {
        // A publisher's phone: the schedule to read, with no changes and no message to copy.
        ScheduleUnderTest(schedule())
        val card = hasAnyAncestor(hasTestTag(supportTeamTag(LATER_ID)))
        val anySupportTeam = hasText("support team", substring = true, ignoreCase = true)

        // At the top, the whole midweek card down to its last part: no support team of its own.
        composeRule.onNode(hasText(friendlyDate(LATER_MEETING))).assertExists()
        composeRule.onNode(hasText("Ruth Reader", substring = true)).assertExists()
        // (The support team card's own small "SUPPORT TEAM" label is inside its card.)
        composeRule.onAllNodes(anySupportTeam and !hasText(SUPPORT_TEAM_HEADING) and !card).assertCountEquals(0)
        listOf("Andile Attend", "Sizwe Sound", "Pule Platform").forEach { name ->
            composeRule.onAllNodes(hasText(name, substring = true) and !card).assertCountEquals(0)
        }

        // Then the week's one support team, under its heading, named by both of its meetings.
        scrollTo(hasText(SUPPORT_TEAM_HEADING))
        scrollTo(hasTestTag(supportTeamTag(LATER_ID)))
        composeRule.onNode(hasText(supportTeamDates(LATER_MEETING, LATER_SUNDAY)) and card).assertExists()
        listOf("Andile Attend", "Sizwe Sound", "Pule Platform").forEach { name ->
            composeRule.onAllNodes(hasText(name, substring = true) and card).assertCountEquals(1)
        }
        // A role for both meetings says nothing more; one for a single meeting says which.
        composeRule.onNode(hasText("Andile Attend", substring = true) and card).assertTextEquals("Attendant", "Andile Attend")
        composeRule.onNode(hasText("Sizwe Sound", substring = true) and card)
            .assertTextEquals("Sound", "Sizwe Sound", "Thursday meeting only")
        composeRule.onNode(hasText("Pule Platform", substring = true) and card)
            .assertTextEquals("Platform", "Pule Platform", "Sunday meeting only")
        // Read-only: no roles to fill, nothing to tap, and no message to copy.
        composeRule.onAllNodes(hasText("Unassigned", substring = true) and card).assertCountEquals(0)
        composeRule.onAllNodes(hasClickAction() and card).assertCountEquals(0)
        composeRule.onAllNodesWithTag(SUPPORT_COPY_TAG).assertCountEquals(0)

        // Down to the end of the list, past the public talk: no second team for the weekend meeting.
        scrollTo(hasText("A Hope for the Future", substring = true))
        // (The support team card's own small "SUPPORT TEAM" label is inside its card.)
        composeRule.onAllNodes(anySupportTeam and !hasText(SUPPORT_TEAM_HEADING) and !card).assertCountEquals(0)
        composeRule.onAllNodesWithTag(supportTeamTag(LATER_ID)).assertCountEquals(1)
    }

    @Test
    fun anEditorFillsTheEmptyRolesAndChangesEachRoleOnceForTheWeek() {
        val changed = mutableListOf<Pair<String, SupportAssignment>>()
        ScheduleUnderTest(
            schedule(weeks = listOf(laterWeek(copy = supportCopy()))),
            scopes = EDITOR_SCOPES,
            editMode = true,
            onChangeSupport = { week, assignment -> changed += week.id to assignment },
        )
        val card = hasAnyAncestor(hasTestTag(supportTeamTag(LATER_ID)))
        scrollTo(hasTestTag(supportTeamTag(LATER_ID)))

        // Every enabled role once: those held, then those nobody holds yet. A disabled role isn't offered.
        listOf(
            "Change Attendant",
            "Change Sound",
            "Change Platform",
            "Assign Microphones",
            "Assign Video",
        ).forEach { action -> composeRule.onAllNodes(hasClickLabel(action)).assertCountEquals(1) }
        composeRule.onAllNodes(hasText("Stage", substring = true)).assertCountEquals(0)
        composeRule.onNode(hasClickLabel("Assign Microphones") and card).assertTextEquals("Microphones", "Unassigned")
        composeRule.onNode(hasClickLabel("Assign Video") and card).assertTextEquals("Video", "Unassigned", "Sunday meeting only")

        // A tap changes the role for the week, which covers both meetings.
        scrollTo(hasClickLabel("Change Attendant"))
        composeRule.onNode(hasClickLabel("Change Attendant")).performClick()
        scrollTo(hasClickLabel("Assign Video"))
        composeRule.onNode(hasClickLabel("Assign Video")).performClick()
        composeRule.waitForIdle()
        assertEquals(listOf(LATER_ID, LATER_ID), changed.map { it.first })
        assertEquals("s-attendant", changed[0].second.id)
        assertEquals("p-Andile Attend", changed[0].second.participantId)
        assertEquals("video", changed[1].second.role)
        assertEquals("", changed[1].second.participantId)

        // The week's message is copied from the same card, a section at a time or all of it.
        composeRule.onAllNodesWithTag(SUPPORT_COPY_TAG).assertCountEquals(1)
        scrollTo(hasText("Copy all sections"))
        composeRule.onNode(hasTestTag(SUPPORT_COPY_TAG) and card).assertExists()
        composeRule.onNode(hasText("Copy Security") and card).performClick()
        val securityClip = primaryClip()
        assertEquals(SECURITY_MESSAGE, securityClip?.getItemAt(0)?.text?.toString())
        assertTrue(securityClip?.description?.extras?.getBoolean(IS_SENSITIVE_EXTRA) == true)
        composeRule.onNode(hasText("Copy all sections") and card).performClick()
        val weekClip = primaryClip()
        assertEquals(WEEK_MESSAGE, weekClip?.getItemAt(0)?.text?.toString())
        assertTrue(weekClip?.description?.extras?.getBoolean(IS_SENSITIVE_EXTRA) == true)
    }

    @Test
    fun aCancelledWeekAndAWeekWithoutItsMidweekCardStillShowTheirTeam() {
        val assembly = laterWeek(id = "week-assembly", meeting = ASSEMBLY_MEETING, sunday = ASSEMBLY_SUNDAY)
            .copy(cancelled = true, canEdit = false)
        // Its midweek meeting falls in the week before the one shown, as the schedule can send it.
        val split = laterWeek(id = "week-split", meeting = SPLIT_MEETING, sunday = SPLIT_SUNDAY, copy = supportCopy())
        // A convention week nobody serves at, whose message can still be copied.
        val convention = laterWeek(
            id = "week-convention",
            meeting = CONVENTION_MEETING,
            sunday = CONVENTION_SUNDAY,
            copy = supportCopy(),
            withSupport = false,
        ).copy(cancelled = true, canEdit = false)
        // The circuit overseer's visit moves the Thursday meeting to Tuesday.
        val visit = laterWeek(id = "week-visit", meeting = VISIT_MEETING, sunday = VISIT_SUNDAY)
            .copy(nominalMeetingDate = VISIT_NOMINAL_MEETING, rescheduled = true, circuitVisit = true)
        val screen = ScheduleUnderTest(
            schedule(weeks = listOf(laterWeek(), assembly, split, convention, visit)),
            scopes = EDITOR_SCOPES,
            editMode = true,
            showAllWeeks = true,
        )

        // An assembly week from an older plugin, which sends no support policy: its team stays on
        // view and says the meetings are cancelled, with nothing to change and no roles to fill.
        val assemblyCard = hasAnyAncestor(hasTestTag(supportTeamTag("week-assembly")))
        scrollTo(hasTestTag(supportTeamTag("week-assembly")))
        composeRule.onNode(hasText("Meetings cancelled") and assemblyCard).assertExists()
        composeRule.onAllNodes(hasClickAction() and assemblyCard).assertCountEquals(0)
        composeRule.onAllNodes(hasText("Unassigned") and assemblyCard).assertCountEquals(0)
        composeRule.onNode(hasText("Andile Attend", substring = true) and assemblyCard).assertExists()

        // A cancelled week nobody serves at: its card is there for the message, and says only
        // that the meetings are cancelled, not that roles are still to be assigned.
        val conventionCard = hasAnyAncestor(hasTestTag(supportTeamTag("week-convention")))
        scrollTo(hasTestTag(supportTeamTag("week-convention")))
        composeRule.onNode(hasText("Meetings cancelled") and conventionCard).assertExists()
        composeRule.onAllNodes(hasText("No support roles are assigned yet.") and conventionCard).assertCountEquals(0)
        composeRule.onAllNodes(hasText("Unassigned") and conventionCard).assertCountEquals(0)
        scrollTo(hasTestTag(SUPPORT_COPY_TAG) and conventionCard)
        composeRule.onNode(hasTestTag(SUPPORT_COPY_TAG) and conventionCard).assertExists()

        // A circuit overseer's week: the card names the moved meeting's day and says why a role
        // still reads "Thursday meeting only", as the midweek card does.
        val visitCard = hasAnyAncestor(hasTestTag(supportTeamTag("week-visit")))
        scrollTo(hasTestTag(supportTeamTag("week-visit")))
        composeRule.onNode(hasText(supportTeamDates(VISIT_MEETING, VISIT_SUNDAY)) and visitCard).assertExists()
        composeRule.onNode(hasText("Meeting moved from ${friendlyDate(VISIT_NOMINAL_MEETING)}.") and visitCard).assertExists()
        composeRule.onNode(hasText("Circuit overseer visit this week.") and visitCard).assertExists()
        scrollTo(hasText("Sizwe Sound", substring = true) and visitCard)
        composeRule.onNode(hasText("Sizwe Sound", substring = true) and visitCard).assertTextContains("Thursday meeting only")

        // The week whose Sunday is shown but whose midweek meeting isn't: its team and message still show.
        screen.change {
            showAllWeeks.value = false
            week.value = scheduleWeekStart(LocalDate.parse(SPLIT_SUNDAY))
        }
        composeRule.waitForIdle()
        val splitCard = hasAnyAncestor(hasTestTag(supportTeamTag("week-split")))
        scrollTo(hasTestTag(supportTeamTag("week-split")))
        composeRule.onAllNodes(hasText(friendlyDate(SPLIT_MEETING))).assertCountEquals(0)
        composeRule.onNode(hasText(supportTeamDates(SPLIT_MEETING, SPLIT_SUNDAY)) and splitCard).assertExists()
        composeRule.onNode(hasClickLabel("Change Attendant") and splitCard).assertExists()
        scrollTo(hasText("Copy all sections"))
        composeRule.onNode(hasTestTag(SUPPORT_COPY_TAG) and splitCard).assertExists()
    }

    @Test
    fun aWeeksTeamFollowsTheSupportRostersRulesNotTheMeetingSchedules() {
        val changed = mutableListOf<Pair<String, String>>()
        // The schedule month is archived, so its meetings can't change, but its support month is open.
        // Someone still holds Stage, which WordPress's settings have since disabled.
        val scheduleArchived = laterWeek().let { week ->
            week.copy(
                archived = true,
                readOnly = true,
                canEdit = false,
                canClear = false,
                actionReasonCode = "schedule_month_archived",
                supportAssignments = week.supportAssignments +
                    support("s-stage", "stage", "Stage", "Sipho Stage", "both").copy(roleEnabled = false),
                supportPolicy = SupportPolicy(canEdit = true, canClear = true),
            )
        }
        // A cancelled week: nobody new, but each kept role can still be cleared, as in WordPress.
        val cancelled = laterWeek(id = "week-assembly", meeting = ASSEMBLY_MEETING, sunday = ASSEMBLY_SUNDAY).copy(
            cancelled = true,
            canEdit = false,
            supportPolicy = SupportPolicy(
                canEdit = false,
                canClear = true,
                actionReasonCode = "support_week_cancelled",
                actionReason = SUPPORT_CANCELLED,
            ),
        )
        // The support month is archived while its schedule month stays open.
        val supportArchived = laterWeek(id = "week-support-archived", meeting = CONVENTION_MEETING, sunday = CONVENTION_SUNDAY)
            .copy(
                supportPolicy = SupportPolicy(
                    canEdit = false,
                    canClear = false,
                    actionReasonCode = "support_month_archived",
                    actionReason = SUPPORT_ARCHIVED,
                ),
            )
        ScheduleUnderTest(
            schedule(weeks = listOf(scheduleArchived, cancelled, supportArchived)),
            scopes = EDITOR_SCOPES,
            editMode = true,
            showAllWeeks = true,
            onChangeSupport = { week, assignment -> changed += week.id to assignment.id },
        )

        composeRule.onNode(hasText("Tap an assignment to change it. An archived month is locked until it is restored in WordPress, under View archived months.")).assertExists()

        // Archived meetings with open support: every role can still be changed, or filled.
        val openCard = hasAnyAncestor(hasTestTag(supportTeamTag(LATER_ID)))
        scrollTo(hasTestTag(supportTeamTag(LATER_ID)))
        listOf("Change Attendant", "Change Sound", "Change Platform", "Assign Microphones", "Assign Video")
            .forEach { action -> composeRule.onAllNodes(hasClickLabel(action) and openCard).assertCountEquals(1) }
        // The disabled role takes no new name: its holder can only be cleared.
        composeRule.onAllNodes(hasClickLabel("Change Stage") and openCard).assertCountEquals(0)
        composeRule.onAllNodes(hasClickLabel("Clear Stage") and openCard).assertCountEquals(1)
        scrollTo(hasClickLabel("Change Attendant") and openCard)
        composeRule.onNode(hasClickLabel("Change Attendant") and openCard).performClick()

        // The cancelled week: each held role offers only to be cleared, and the card says why.
        val cancelledCard = hasAnyAncestor(hasTestTag(supportTeamTag("week-assembly")))
        scrollTo(hasTestTag(supportTeamTag("week-assembly")))
        composeRule.onNode(hasText(SUPPORT_CANCELLED) and cancelledCard).assertExists()
        composeRule.onAllNodes(hasText("Unassigned") and cancelledCard).assertCountEquals(0)
        listOf("Clear Attendant", "Clear Sound", "Clear Platform")
            .forEach { action -> composeRule.onAllNodes(hasClickLabel(action) and cancelledCard).assertCountEquals(1) }
        composeRule.onAllNodes(hasClickAction() and cancelledCard).assertCountEquals(3)
        scrollTo(hasClickLabel("Clear Sound") and cancelledCard)
        composeRule.onNode(hasClickLabel("Clear Sound") and cancelledCard).performClick()

        // The archived support month: its team stays on view with nothing to change, and the card says why.
        val archivedCard = hasAnyAncestor(hasTestTag(supportTeamTag("week-support-archived")))
        scrollTo(hasTestTag(supportTeamTag("week-support-archived")))
        composeRule.onNode(hasText(SUPPORT_ARCHIVED) and archivedCard).assertExists()
        composeRule.onNode(hasText("February 2030 is locked") and archivedCard).assertExists()
        composeRule.onAllNodes(hasClickAction() and archivedCard).assertCountEquals(0)
        composeRule.onAllNodes(hasText("Unassigned") and archivedCard).assertCountEquals(0)
        composeRule.onNode(hasText("Andile Attend", substring = true) and archivedCard).assertExists()

        composeRule.waitForIdle()
        assertEquals(listOf(LATER_ID to "s-attendant", "week-assembly" to "s-sound-week-assembly"), changed)
    }

    @Test
    fun largeText_eitherMeetingOfARoleOpensAtItsOneRowAndANoticeSaysWhichMeeting() {
        val screen = ScheduleUnderTest(
            schedule(
                notices = listOf(
                    notice("n-attendant-sunday", "support:s-attendant:weekend", LATER_SUNDAY, "Andile Attend"),
                    notice("n-sound", "support:s-sound:midweek", LATER_MEETING, "Sizwe Sound"),
                ),
            ),
            scopes = listOf("schedule:read", "support-roster:swap"),
            fontScale = 2f,
        )
        val card = hasAnyAncestor(hasTestTag(supportTeamTag(LATER_ID)))

        // The Overview's Sunday duty of a role for both meetings opens at the role's one row.
        stepClockByHand {
            screen.change { focus.value = "support:s-attendant:weekend" }
            advanceUntil("the attendant to be highlighted") { highlighted(hasText("Andile Attend", substring = true)) == 1 }
            val row = composeRule.onNode(hasTestTag(SCHEDULE_HIGHLIGHT_TAG) and card)
            row.assertTextContains("Attendant")
            row.assertIsFocused()
            // At which meeting they said they can't do it.
            row.assertTextContains("Can’t do this part (Sunday meeting): see Notices from publishers")
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS - 1_000)
            assertEquals(1, highlighted())

            // Their Thursday duty, asked for while the row is still highlighted: the same row stays
            // highlighted and focused, frame by frame, and is highlighted for its own few seconds.
            screen.change { focus.value = "support:s-attendant:midweek" }
            repeat(10) { frame ->
                composeRule.mainClock.advanceTimeByFrame()
                assertEquals("frame $frame", 1, highlighted(hasText("Andile Attend", substring = true)))
                composeRule.onNode(hasTestTag(SCHEDULE_HIGHLIGHT_TAG) and card).assertIsFocused()
            }
            composeRule.onAllNodes(hasText("Andile Attend", substring = true) and card).assertCountEquals(1)
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS - 1_000)
            assertEquals(1, highlighted())
            composeRule.mainClock.advanceTimeBy(2_000)
            assertEquals(0, highlighted())
            // The Sunday request it replaced was never done with; the Thursday one is.
            assertEquals(1, screen.handled)

            // A role for one meeting opens at its own row.
            screen.change { focus.value = "support:s-sound:midweek" }
            advanceUntil("the sound role to be highlighted") { highlighted(hasText("Sizwe Sound", substring = true)) == 1 }
            composeRule.onNode(hasTestTag(SCHEDULE_HIGHLIGHT_TAG) and card)
                .assertTextContains("Thursday meeting only")
                // A role for one meeting has that meeting's notice only.
                .assertTextContains(NOTICED_PART_LABEL)
                .assertIsFocused()
            composeRule.mainClock.advanceTimeBy(SCHEDULE_HIGHLIGHT_MILLIS + 1_000)
            assertEquals(0, highlighted())
            assertEquals(2, screen.handled)

            // A role's other meeting, which it doesn't serve at, opens at nothing.
            screen.change { focus.value = "support:s-sound:weekend" }
            frames(10)
            assertEquals(3, screen.handled)
            assertNull(screen.focus.value)
            assertEquals(0, highlighted())
        }

        // Notices for both of a role's meetings say so once.
        screen.change {
            schedule.value = schedule(
                notices = listOf(
                    notice("n-attendant-sunday", "support:s-attendant:weekend", LATER_SUNDAY, "Andile Attend"),
                    notice("n-attendant-thursday", "support:s-attendant:midweek", LATER_MEETING, "Andile Attend"),
                ),
            )
        }
        composeRule.waitForIdle()
        scrollTo(hasText("Andile Attend", substring = true) and card)
        composeRule.onNode(hasText("Andile Attend", substring = true) and card)
            .assertTextContains("Can’t do this part (both meetings): see Notices from publishers")
        scrollTo(hasText("Sizwe Sound", substring = true) and card)
        composeRule.onAllNodes(hasText(NOTICED_PART_LABEL, substring = true) and card).assertCountEquals(0)
    }

    /** The schedule screen, with inputs the test changes as the app's state would. */
    private inner class ScheduleUnderTest(
        schedule: Schedule,
        scopes: List<String> = listOf("schedule:read"),
        editMode: Boolean = false,
        showAllWeeks: Boolean = false,
        fontScale: Float = 1f,
        onChangeSupport: (MeetingWeek, SupportAssignment) -> Unit = { _, _ -> },
    ) {
        val schedule = mutableStateOf(schedule)
        val focus = mutableStateOf<String?>(null)
        val week = mutableStateOf(LATER_WEEK)
        val showAllWeeks = mutableStateOf(showAllWeeks)
        val listState = LazyListState()
        var handled = 0

        init {
            setSchedule(fontScale) {
                ScheduleScreen(
                    schedule = this.schedule.value,
                    loading = false,
                    scopes = scopes,
                    selectedWeekStart = week.value,
                    currentWeekStart = LATER_WEEK,
                    showAllWeeks = this.showAllWeeks.value,
                    onRefresh = {},
                    onChangeAssignment = { _, _ -> },
                    onChangeServiceAssignment = {},
                    onChangePublicTalkAssignment = { _, _ -> },
                    onChangeSupportAssignment = onChangeSupport,
                    editMode = editMode,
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

    /** Scrolls the schedule's list until a node matching [matcher] is composed and shown. */
    private fun scrollTo(matcher: SemanticsMatcher) {
        composeRule.onNode(hasScrollAction() and hasAnyAncestor(hasTestTag(SCHEDULE_PULL_TO_REFRESH_TAG)))
            .performScrollToNode(matcher)
        composeRule.waitForIdle()
    }

    private fun hasClickLabel(label: String) = SemanticsMatcher("has click label \"$label\"") { node ->
        node.config.getOrNull(SemanticsActions.OnClick)?.label == label
    }

    private fun primaryClip(): ClipData? = composeRule.runOnUiThread {
        composeRule.activity.getSystemService(ClipboardManager::class.java).primaryClip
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
            composeRule.onAllNodes(matcher and hasTestTag(SCHEDULE_HIGHLIGHT_TAG)).fetchSemanticsNodes().size
        }

    private fun schedule(
        weeks: List<MeetingWeek> = listOf(laterWeek()),
        notices: List<PublisherNotice> = emptyList(),
    ): Schedule = Schedule(
        from = "2030-01-07",
        to = "2030-02-24",
        weeks = weeks,
        serviceAssignments = emptyList(),
        publicTalks = listOf(talk()),
        contractVersion = 2,
        terminology = ScheduleTerminology(
            midweekMeetingLabel = "Thursday meeting",
            weekendMeetingLabel = "Sunday meeting",
            publicTalkLabel = "Public talk",
        ),
        supportRoles = ROLES,
        siteToday = "2030-01-09",
        publisherNotices = notices,
    )

    /** A week of a few parts, and its support team: a role for both meetings and one for each alone. */
    private fun laterWeek(
        id: String = LATER_ID,
        meeting: String = LATER_MEETING,
        sunday: String = LATER_SUNDAY,
        copy: SupportCopy? = null,
        withSupport: Boolean = true,
    ): MeetingWeek = MeetingWeek(
        id = id,
        weekDate = meeting,
        bibleReading = "Isaiah 1–2",
        meetingDate = meeting,
        sundayDate = sunday,
        cancelled = false,
        rowVersion = "row-$id",
        parts = listOf(
            part("$id-chairman", "treasures", "Chairman", "chairman", "Chris Chair"),
            part("$id-cbs", "living", "Congregation Bible Study", "reader", "Ruth Reader"),
        ),
        supportAssignments = listOf(
            support("s-attendant", "attendant", "Attendant", "Andile Attend", "both"),
            support("s-sound", "sound", "Sound", "Sizwe Sound", "midweek"),
            support("s-platform", "platform", "Platform", "Pule Platform", "weekend"),
        ).map { if (id == LATER_ID) it else it.copy(id = "${it.id}-$id") }.takeIf { withSupport }.orEmpty(),
        weekendDate = sunday,
        supportCopy = copy,
    )

    private fun part(id: String, section: String, title: String, role: String, name: String): MeetingPart {
        val slot = AssignmentSlot(
            role = role,
            assignment = PartAssignment(id = "a-$id", role = role, participantId = "p-$name", displayName = name),
            canChange = true,
            canClear = true,
        )
        return MeetingPart(
            id = id,
            section = section,
            partNumber = 1,
            title = title,
            duration = 5,
            partType = id,
            songNumber = null,
            startTimeOverride = null,
            assignments = listOfNotNull(slot.assignment),
            assignmentSlots = listOf(slot),
        )
    }

    private fun support(id: String, role: String, label: String, name: String, scope: String) = SupportAssignment(
        id = id,
        role = role,
        participantId = "p-$name",
        displayName = name,
        roleLabel = label,
        meetingScope = scope,
    )

    private fun supportCopy() = SupportCopy(
        sections = listOf(
            SupportCopySection(key = "security", label = "Security", message = SECURITY_MESSAGE, assigned = 2, total = 2),
            SupportCopySection(key = "sound", label = "Microphones & Sound", message = SOUND_MESSAGE, assigned = 1, total = 3),
        ),
        message = WEEK_MESSAGE,
        complete = false,
    )

    private fun talk(): PublicTalk = PublicTalk(
        id = "t-later",
        date = LATER_SUNDAY,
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

    private fun notice(id: String, target: String, date: String, name: String) = PublisherNotice(
        id = id,
        kind = "support",
        target = target,
        date = date,
        participantName = name,
        part = "",
        role = "Support",
        reason = "",
    )

    private companion object {
        const val MAX_FRAMES = 240
        const val LATER_ID = "week-later"
        val LATER_WEEK: LocalDate = LocalDate.parse("2030-01-14")
        const val LATER_MEETING = "2030-01-17"
        const val LATER_SUNDAY = "2030-01-20"
        const val ASSEMBLY_MEETING = "2030-01-24"
        const val ASSEMBLY_SUNDAY = "2030-01-27"
        const val SPLIT_MEETING = "2030-01-31"
        const val SPLIT_SUNDAY = "2030-02-10"
        const val CONVENTION_MEETING = "2030-02-14"
        const val CONVENTION_SUNDAY = "2030-02-17"
        const val VISIT_NOMINAL_MEETING = "2030-02-21"
        const val VISIT_MEETING = "2030-02-19"
        const val VISIT_SUNDAY = "2030-02-24"
        const val SECURITY_MESSAGE = "*SECURITY*\n- Attendant: Andile Attend\n- Platform: Pule Platform"
        const val SOUND_MESSAGE = "*MICROPHONES & SOUND*\n- Sound: Sizwe Sound\n- Microphones: UNASSIGNED"
        const val WEEK_MESSAGE = "*Support assignments*\n\n$SECURITY_MESSAGE\n\n$SOUND_MESSAGE"
        const val SUPPORT_ARCHIVED = "The support roster for this month is archived, so nobody can change it."
        const val SUPPORT_CANCELLED =
            "This meeting week is cancelled. Existing support assignments can be cleared, but nobody new can be assigned."
        val EDITOR_SCOPES = listOf("schedule:read", "support-roster:candidates", "support-roster:swap")
        val ROLES = linkedMapOf(
            "attendant" to ConfiguredSupportRole("Attendant", enabled = true, meetingScope = "both"),
            "sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"),
            "platform" to ConfiguredSupportRole("Platform", enabled = true, meetingScope = "weekend"),
            "microphones" to ConfiguredSupportRole("Microphones", enabled = true, meetingScope = "both"),
            "video" to ConfiguredSupportRole("Video", enabled = true, meetingScope = "weekend"),
            "stage" to ConfiguredSupportRole("Stage", enabled = false, meetingScope = "both"),
        )
    }
}
