package za.org.congregationassistant.ui.screens

import java.util.Locale
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AssignmentSlot
import za.org.congregationassistant.data.Candidate
import za.org.congregationassistant.data.MeetingPart
import za.org.congregationassistant.data.PartAssignment
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.ui.FILLS_BOTH_MEETINGS
import za.org.congregationassistant.ui.SwapKind
import za.org.congregationassistant.ui.SwapTarget
import za.org.congregationassistant.ui.meetingSwapTarget
import za.org.congregationassistant.ui.openSlotLabel
import za.org.congregationassistant.ui.publicTalkSwapTarget
import za.org.congregationassistant.ui.serviceSwapTarget

/** The words of the dialog that chooses somebody: the same wherever it opens, and in the web app. */
class SwapCandidateDialogTest {
    private val originalLocale = Locale.getDefault()

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private fun slot(role: String, holder: String?) = AssignmentSlot(
        role = role,
        assignment = holder?.let { PartAssignment("a-$role", role, "p-$role", it) },
        canChange = true,
        canClear = true,
    )

    private fun part(title: String, vararg slots: AssignmentSlot) = MeetingPart(
        id = "part-1",
        section = "ministry",
        partNumber = 4,
        title = title,
        duration = 4,
        partType = "student",
        songNumber = null,
        startTimeOverride = null,
        assignments = slots.mapNotNull(AssignmentSlot::assignment),
        assignmentSlots = slots.toList(),
    )

    private fun candidate(name: String, sameWeekConflict: Boolean = false) =
        Candidate("p-new", name, workedPreviousWeek = false, groupId = null, sameWeekConflict = sameWeekConflict)

    private fun support(holder: String?, alsoChanges: String? = null) = SwapTarget(
        kind = SwapKind.SUPPORT,
        key = "support:week-1:hallAttendant",
        title = "Hall attendant",
        role = "hallAttendant",
        currentParticipantId = holder?.let { "p-1" },
        currentDisplayName = holder,
        allowClear = holder != null,
        allowChange = true,
        supportWeekId = "week-1",
        supportWeekDate = "2027-01-14",
        alsoChanges = alsoChanges,
    )

    @Test
    fun `a part somebody has is replaced, in the words of the Overview's row`() {
        val student = slot("student", "Anna Example")
        val part = part("Following Up", student, slot("assistant", null))
        val target = meetingSwapTarget(part, student)

        assertEquals("Following Up, Student", openSlotLabel(part, student))
        assertEquals("Replace: Following Up, Student", swapTitle(target))
        assertEquals("Currently assigned: Anna Example", swapCurrentText(target))
        assertEquals("Choose a replacement", swapChooseHeading(target))
        assertEquals("Review: Following Up, Student", swapReviewTitle(target))
        assertEquals("Replace Anna Example with Ben Example?", swapReviewText(target, candidate("Ben Example")))
        assertEquals("Clear: Following Up, Student", swapClearTitle(target))
        assertEquals("Anna Example will be removed. The slot will be left empty.", swapClearText(target))
    }

    @Test
    fun `a part nobody has is given, never replaced or changed`() {
        val assistant = slot("assistant", null)
        val target = meetingSwapTarget(part("Following Up", slot("student", "Anna Example"), assistant), assistant)

        assertNull(target.currentDisplayName)
        assertFalse(target.allowClear)
        assertEquals("Choose: Following Up, Assistant", swapTitle(target))
        assertEquals("Currently assigned: Nobody yet", swapCurrentText(target))
        assertEquals("Choose a name", swapChooseHeading(target))
        assertEquals("Assign Ben Example?", swapReviewText(target, candidate("Ben Example")))
        // The one name of a part is its title alone.
        val reading = slot("student", null)
        assertEquals("Choose: Bible Reading", swapTitle(meetingSwapTarget(part("Bible Reading", reading), reading)))
    }

    @Test
    fun `a duty open at both meetings says that one choice fills both`() {
        val open = support(holder = null, alsoChanges = FILLS_BOTH_MEETINGS)
        assertEquals("Choose: Hall attendant", swapTitle(open))
        assertEquals("Assign Ben Example?\n\nFills both meetings.", swapReviewText(open, candidate("Ben Example")))
        // Its holder can't do it at either: clearing him fills nothing, and says only what it does.
        val held = support(holder = "Leo Fischer", alsoChanges = FILLS_BOTH_MEETINGS)
        assertEquals("Leo Fischer will be removed for the week of ${friendlyDate("2027-01-14")}.", swapClearText(held))
    }

    @Test
    fun `a support role is cleared for its whole week, and says what else a choice changes`() {
        val target = support(holder = "Leo Fischer", alsoChanges = "Also changes the Sunday meeting")
        assertEquals("Clear: Hall attendant", swapClearTitle(target))
        assertEquals(
            "Leo Fischer will be removed for the week of Thursday, 14 January 2027.\n\nAlso changes the Sunday meeting.",
            swapClearText(target),
        )
        assertEquals(
            "Replace Leo Fischer with Ben Example?\n\nAlso changes the Sunday meeting.\n\n" +
                "This person already has an assignment this week. Confirm only after reviewing the extra same-week duty.",
            swapReviewText(target, candidate("Ben Example", sameWeekConflict = true)),
        )
    }

    @Test
    fun `a role in a public talk is called by its name, also where nobody has it`() {
        val talk = PublicTalk(
            id = "17",
            date = "2027-01-17",
            talkNumber = 42,
            title = "A Hopeful Future",
            speakerName = "Peter Lang",
            isLocal = false,
            speakerParticipantId = null,
            chairmanParticipantId = "p-carl",
            chairmanName = "Carl Example",
            watchtowerReaderParticipantId = null,
            watchtowerReaderName = null,
            songNumber = null,
            status = "planned",
            rowVersion = 3,
        )
        val chairman = publicTalkSwapTarget(talk, "chairman")
        assertEquals("Replace: Chairman", swapTitle(chairman))
        assertEquals("Carl Example will be removed. The slot will be left empty.", swapClearText(chairman))
        assertTrue(chairman.allowClear)
        val reader = publicTalkSwapTarget(talk, "watchtower_reader")
        assertEquals("Choose: Watchtower reader", swapTitle(reader))
        assertEquals("talk:17:watchtower_reader:3", reader.key)
        assertFalse(reader.allowClear)
        // A visiting speaker has a name and is nobody on this congregation's list.
        val speaker = publicTalkSwapTarget(talk, "speaker")
        assertEquals("Replace: Speaker", swapTitle(speaker))
        assertNull(speaker.currentParticipantId)
        assertEquals("Replace Peter Lang with Ben Example?", swapReviewText(speaker, candidate("Ben Example")))
        assertFalse(speaker.allowClear)
        assertEquals("Choose: Speaker", swapTitle(publicTalkSwapTarget(talk.copy(speakerName = " "), "speaker")))
    }

    @Test
    fun `a phone held sideways is a low window, and no phone held upright is`() {
        assertTrue(isLowWindow(411f))
        assertTrue(isLowWindow(360f))
        assertFalse(isLowWindow(568f))
        assertFalse(isLowWindow(800f))
    }

    @Test
    fun `buttons go beside each other only where no word breaks`() {
        // Clear assignment, Review change, Cancel, each with the space around its longest word.
        val three = listOf(137, 103, 99)
        assertEquals(3, buttonsBesideEachOther(three, available = 819, gap = 10))
        assertEquals(3, buttonsBesideEachOther(three, available = 431, gap = 10))
        // Half of an upright phone: "Clear assignment" goes above the other two.
        assertEquals(2, buttonsBesideEachOther(three, available = 430, gap = 10))
        assertEquals(2, buttonsBesideEachOther(three, available = 298, gap = 10))
        assertEquals(1, buttonsBesideEachOther(three, available = 215, gap = 10))
        assertEquals(1, buttonsBesideEachOther(listOf(137), available = 298, gap = 10))
    }

    @Test
    fun `a service duty comes on many days, so its day is in its name`() {
        val cart = ServiceAssignment(
            id = "9",
            kind = "cart",
            slotKey = "morning",
            date = "2027-01-16",
            groupId = 0,
            groupLabel = "",
            participantId = null,
            participantName = null,
            version = 2,
            canEdit = true,
            needsReview = false,
            kindLabel = "Cart witnessing",
        )
        assertEquals("Choose: Cart witnessing, Saturday, 16 January 2027", swapTitle(serviceSwapTarget(cart)))
        val group = serviceSwapTarget(cart.copy(kind = "cart_group", groupId = 4, groupLabel = "Group 3"))
        assertEquals("Currently assigned: Group 3", swapCurrentText(group))
        assertEquals("4", group.currentParticipantId)
        assertEquals("service:9:2", group.key)
    }

    @Test
    fun `filterSwapCandidates matches displayName case-insensitively and preserves server order`() {
        val candidates = listOf(
            Candidate("p-1", "Zanele Mokoena", workedPreviousWeek = false, groupId = null),
            Candidate("p-2", "Samuel Dlamini", workedPreviousWeek = false, groupId = null),
            Candidate("p-3", "Samson Khumalo", workedPreviousWeek = true, groupId = null, sameWeekConflict = true),
            Candidate("p-4", "Sammy Naidoo", workedPreviousWeek = false, groupId = null),
        )

        assertEquals(
            listOf("p-1", "p-2", "p-3", "p-4"),
            filterSwapCandidates(candidates, query = "", hideSameWeekConflicts = false).map(Candidate::id),
        )
        assertEquals(
            listOf("p-2", "p-3", "p-4"),
            filterSwapCandidates(candidates, query = "  sAm ", hideSameWeekConflicts = false).map(Candidate::id),
        )
        assertEquals(
            listOf("p-2", "p-4"),
            filterSwapCandidates(candidates, query = "sam", hideSameWeekConflicts = true).map(Candidate::id),
        )
        assertEquals(
            listOf("p-1", "p-2", "p-4"),
            filterSwapCandidates(candidates, query = "", hideSameWeekConflicts = true).map(Candidate::id),
        )
        assertTrue(filterSwapCandidates(candidates, query = "nobody", hideSameWeekConflicts = false).isEmpty())
    }

    @Test
    fun `swapCandidateCountText formats singular and plural counts`() {
        assertEquals("Showing 1 of 1 name", swapCandidateCountText(visible = 1, total = 1))
        assertEquals("Showing 0 of 1 name", swapCandidateCountText(visible = 0, total = 1))
        assertEquals("Showing 3 of 42 names", swapCandidateCountText(visible = 3, total = 42))
        assertEquals("Showing 0 of 42 names", swapCandidateCountText(visible = 0, total = 42))
    }
}
