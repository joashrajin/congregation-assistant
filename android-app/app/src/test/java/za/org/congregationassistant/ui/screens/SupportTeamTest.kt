package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.time.YearMonth
import java.util.Locale
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ConfiguredSupportRole
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.MeetingsContractHarness.Companion.findRepositoryFile
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.ServiceAssignment
import za.org.congregationassistant.data.SupportAssignment
import za.org.congregationassistant.data.SupportCopy
import za.org.congregationassistant.data.SupportPolicy
import za.org.congregationassistant.ui.supportSwapTarget
import za.org.congregationassistant.ui.supportSwapTargetAgain

/** The week's one support team: each role once, for the meetings it serves at. */
class SupportTeamTest {
    private val terminology = ScheduleTerminology(
        midweekMeetingLabel = "Thursday meeting",
        weekendMeetingLabel = "Sunday meeting",
    )

    @Test
    fun `a role serves at the meeting its scope names, or at both`() {
        assertEquals(listOf("midweek"), supportRoleMeetings("midweek"))
        assertEquals(listOf("weekend"), supportRoleMeetings("weekend"))
        assertEquals(listOf("midweek", "weekend"), supportRoleMeetings("both"))
        // WordPress treats a scope it doesn't know as both meetings.
        assertEquals(listOf("midweek", "weekend"), supportRoleMeetings(""))
        assertEquals(listOf("midweek", "weekend"), supportRoleMeetings("special"))
    }

    @Test
    fun `only a role for one meeting says which, as the away dates do`() {
        assertEquals("Thursday meeting only", supportRoleOnlyNote(listOf("midweek"), terminology))
        assertEquals("Sunday meeting only", supportRoleOnlyNote(listOf("weekend"), terminology))
        assertNull(supportRoleOnlyNote(listOf("midweek", "weekend"), terminology))
        // An older plugin without the congregation's meeting days.
        assertEquals("Weekend meeting only", supportRoleOnlyNote(listOf("weekend"), ScheduleTerminology()))
        // The same words as an away date for one meeting.
        assertEquals(awayDaysLabel("midweek", terminology), supportRoleOnlyNote(listOf("midweek"), terminology))
        assertEquals(awayDaysLabel("weekend", terminology), supportRoleOnlyNote(listOf("weekend"), terminology))
    }

    @Test
    fun `a notice says at which meeting the holder can't do the role`() {
        val both = listOf("midweek", "weekend")
        assertNull(supportNoticeText(both, emptyList(), terminology))
        assertEquals(
            "Can’t do this part (Thursday meeting): see Notices from publishers",
            supportNoticeText(both, listOf("midweek"), terminology),
        )
        assertEquals(
            "Can’t do this part (Sunday meeting): see Notices from publishers",
            supportNoticeText(both, listOf("weekend"), terminology),
        )
        assertEquals(
            "Can’t do this part (both meetings): see Notices from publishers",
            supportNoticeText(both, both, terminology),
        )
        // A role for one meeting has only that meeting's notice, and the row already says which.
        assertEquals(NOTICED_PART_LABEL, supportNoticeText(listOf("weekend"), listOf("weekend"), terminology))
        // Every part's mark is built the same way, so a rewording reaches the support rows too.
        assertEquals(noticedPartLabel(), NOTICED_PART_LABEL)
        assertEquals(noticedPartLabel("Sunday meeting"), supportNoticeText(both, listOf("weekend"), terminology))
        assertEquals(noticedPartLabel("both meetings"), supportNoticeText(both, both, terminology))
    }

    @Test
    fun `the team lists each role once, and an editor also gets the roles nobody holds`() {
        val roles = linkedMapOf(
            "attendant" to ConfiguredSupportRole("Attendant", enabled = true, meetingScope = "weekend"),
            "microphones" to ConfiguredSupportRole("Microphones", enabled = true, meetingScope = "both"),
            "sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"),
            "stage" to ConfiguredSupportRole("Stage", enabled = false, meetingScope = "weekend"),
            "video" to ConfiguredSupportRole("Video", enabled = true, meetingScope = "both"),
        )
        val week = week(
            support = listOf(
                assignment("s-video", "video", "both"),
                assignment("s-attendant", "attendant", "weekend"),
                // A role WordPress no longer has stays as it was saved.
                assignment("s-retired", "retired", "both"),
            ),
        )

        // Read-only: who holds what, in WordPress's order, each role once.
        assertEquals(listOf("video", "attendant", "retired"), supportTeamSlots(week, roles, includeEmpty = false).map { it.role })

        // An editor: then the enabled roles nobody holds, at either meeting, to fill them.
        val slots = supportTeamSlots(week, roles, includeEmpty = true)
        assertEquals(listOf("video", "attendant", "retired", "microphones", "sound"), slots.map { it.role })
        val sound = slots.single { it.role == "sound" }
        assertEquals("", sound.id)
        assertEquals("", sound.participantId)
        assertEquals("Unassigned", sound.displayName)
        assertEquals("Sound", sound.roleLabel)
        assertEquals("midweek", sound.meetingScope)

        // A week nobody serves at yet has only placeholders, and none without the right to change it.
        val empty = week(support = emptyList())
        assertTrue(supportTeamSlots(empty, roles, includeEmpty = false).isEmpty())
        assertEquals(listOf("attendant", "microphones", "sound", "video"), supportTeamSlots(empty, roles, includeEmpty = true).map { it.role })
    }

    @Test
    fun `a week's team is worked out once, with the roles an editor may fill`() {
        val roles = mapOf(
            "sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"),
        )
        val filled = week(support = listOf(assignment("s-video", "video", "both")))
        val empty = week(support = emptyList())
        val message = SupportCopy(sections = emptyList(), message = "Support assignments", complete = false)

        // Read-only: who holds what, and no changes.
        val readOnly = requireNotNull(supportTeamFor(filled, roles, canChangeSupport = false))
        assertEquals(listOf("video"), readOnly.slots.map { it.role })
        assertEquals(false, readOnly.canChange)
        // An editor: the empty roles too, and the team may be changed.
        val editing = requireNotNull(supportTeamFor(filled, roles, canChangeSupport = true))
        assertEquals(listOf("video", "sound"), editing.slots.map { it.role })
        assertTrue(editing.canChange)
        // Nothing to show: no role held, none this phone may fill, no message.
        assertNull(supportTeamFor(empty, roles, canChangeSupport = false))
        assertNull(supportTeamFor(empty, emptyMap(), canChangeSupport = true))
        // A cancelled week takes no placeholders and no changes, but keeps its message to copy.
        val cancelled = requireNotNull(supportTeamFor(empty.copy(cancelled = true, supportCopy = message), roles, canChangeSupport = true))
        assertTrue(cancelled.slots.isEmpty())
        assertEquals(false, cancelled.canChange)
        assertNull(supportTeamFor(empty.copy(cancelled = true), roles, canChangeSupport = true))
    }

    @Test
    fun `from an older plugin, the team follows its meeting week as it always did`() {
        val open = week(support = emptyList())
        assertEquals(SupportPolicy(canEdit = true, canClear = true), open.effectiveSupportPolicy)
        // Read on each use, so a copy with other meeting rules is never answered from the original.
        assertEquals(SupportPolicy(canEdit = false, canClear = false), open.copy(cancelled = true).effectiveSupportPolicy)
        assertEquals(SupportPolicy(canEdit = false, canClear = false), open.copy(archived = true).effectiveSupportPolicy)
        assertEquals(SupportPolicy(canEdit = false, canClear = false), open.copy(canEdit = false).effectiveSupportPolicy)
        // A role was only cleared while its team could be changed.
        assertEquals(SupportPolicy(canEdit = true, canClear = false), open.copy(canClear = false).effectiveSupportPolicy)
    }

    @Test
    fun `the team follows the support roster's own rules, not the meeting programme's`() {
        val roles = mapOf("sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"))
        val held = week(support = listOf(assignment("s-video", "video", "both")))

        // The schedule month is archived and the support month is open: the team can still be changed.
        val scheduleArchived = held.copy(
            archived = true,
            readOnly = true,
            canEdit = false,
            canClear = false,
            supportPolicy = SupportPolicy(canEdit = true, canClear = true),
        )
        val open = requireNotNull(supportTeamFor(scheduleArchived, roles, canChangeSupport = true))
        assertTrue(open.canChange)
        assertEquals(SupportPolicy(canEdit = true, canClear = true), open.policy)
        assertNull(open.reason)
        assertEquals(listOf("video", "sound"), open.slots.map { it.role })
        // A support coordinator without the meeting programme: the same.
        val supportOnly = held.copy(canEdit = false, canClear = false, supportPolicy = SupportPolicy(canEdit = true, canClear = true))
        assertTrue(requireNotNull(supportTeamFor(supportOnly, roles, canChangeSupport = true)).canChange)

        // The support month is archived and the schedule month is open: no change, and the editor sees why.
        val archivedReason = "The support roster for this month is archived, so nobody can change it."
        val supportArchived = held.copy(
            supportPolicy = SupportPolicy(
                canEdit = false,
                canClear = false,
                actionReasonCode = "support_month_archived",
                actionReason = archivedReason,
            ),
        )
        val closed = requireNotNull(supportTeamFor(supportArchived, roles, canChangeSupport = true))
        assertEquals(false, closed.canChange)
        assertEquals(archivedReason, closed.reason)
        assertEquals(listOf("video"), closed.slots.map { it.role })
        assertNull(supportRowActionLabel(closed.slots.single(), closed))
        // Outside edit mode, or without the scope, nobody is told why nothing can be changed.
        val viewing = requireNotNull(supportTeamFor(supportArchived, roles, canChangeSupport = false))
        assertNull(viewing.policy)
        assertNull(viewing.reason)
    }

    @Test
    fun `an archived month is named as locked, and the Edit mode switch says how it opens again`() {
        val roles = mapOf("sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"))
        val open = week(support = listOf(assignment("s-video", "video", "both"))).copy(supportPolicy = SupportPolicy(canEdit = true, canClear = true))
        val supportArchived = open.copy(supportPolicy = SupportPolicy(canEdit = false, canClear = false, actionReasonCode = "support_month_archived"))
        val scheduleArchived = open.copy(archived = true, actionReasonCode = "schedule_month_archived")
        val cancelled = open.copy(cancelled = true, actionReasonCode = "schedule_week_cancelled")
        val duty = ServiceAssignment(
            id = "duty", kind = "weekday_group_lead", slotKey = "duty", date = "2030-01-08", groupId = 1, groupLabel = "Group 1",
            participantId = "p-sam", participantName = "Sam Example", version = 1, canEdit = false, needsReview = false,
            actionReasonCode = "service_schedule_month_archived",
        )
        fun sections(week: MeetingWeek, service: List<ServiceAssignment> = emptyList(), editing: Boolean = true) = ScheduleWeekSections(
            meetingWeeks = listOf(week),
            supportTeams = listOfNotNull(supportTeamFor(week, roles, canChangeSupport = editing)),
            publicTalks = emptyList(),
            serviceAssignments = service,
        )
        assertFalse(sections(open).showsLockedMonth)
        assertFalse(sections(cancelled).showsLockedMonth)
        assertTrue(sections(scheduleArchived).showsLockedMonth)
        assertTrue(sections(supportArchived).showsLockedMonth)
        assertTrue(sections(open, service = listOf(duty)).showsLockedMonth)
        // Also when nobody has a role yet: the card then says why there are no empty roles to fill.
        val nobody = supportArchived.copy(supportAssignments = emptyList())
        assertEquals(emptyList<SupportAssignment>(), requireNotNull(supportTeamFor(nobody, roles, canChangeSupport = true)).slots)
        assertTrue(sections(nobody).showsLockedMonth)
        assertNull(supportTeamFor(nobody, roles, canChangeSupport = false))
        assertNull(supportTeamFor(nobody.copy(cancelled = true), roles, canChangeSupport = true))
        // No role to fill: an open month would show nothing either.
        assertNull(supportTeamFor(nobody, emptyMap(), canChangeSupport = true))
        assertNull(supportTeamFor(nobody.copy(cancelledMeeting = "midweek"), roles, canChangeSupport = true))
        // Without the support roster's own scope its archive is no matter.
        assertFalse(sections(supportArchived, editing = false).showsLockedMonth)

        assertEquals("Tap an assignment to change it.", editModeExplanation(showsLockedMonth = false))
        assertEquals(
            "Tap an assignment to change it. An archived month is locked until it is restored in WordPress, under View archived months.",
            editModeExplanation(showsLockedMonth = true),
        )
        val before = Locale.getDefault()
        try {
            Locale.setDefault(Locale.ENGLISH)
            assertEquals("December 2030 is locked", lockedMonthTitle(YearMonth.of(2030, 12)))
            // A duty early in January can belong to December's schedule, which is then the one to restore.
            assertEquals(
                "Locked: December 2030 is archived on the Service Schedule page.",
                serviceReasonText(duty.copy(date = "2031-01-03", ownerMonth = "2030-12")),
            )
            assertEquals("Its group is gone.", serviceReasonText(duty.copy(actionReasonCode = "group_unavailable", actionReason = "Its group is gone.")))
            assertNull(serviceReasonText(duty.copy(actionReasonCode = null)))
        } finally {
            Locale.setDefault(before)
        }
        // A plugin that sends the code without words still says why.
        assertEquals("This schedule is archived. Restore it in WordPress before making changes.", actionReasonText("support_month_archived", null))
    }

    @Test
    fun `a cancelled week's holder can still be cleared, and nobody new is assigned`() {
        val roles = mapOf("sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"))
        val cancelled = week(support = listOf(assignment("s-video", "video", "both"))).copy(
            cancelled = true,
            canEdit = false,
            supportPolicy = SupportPolicy(
                canEdit = false,
                canClear = true,
                actionReasonCode = "support_week_cancelled",
                actionReason = "This meeting week is cancelled. Existing support assignments can be cleared, but nobody new can be assigned.",
            ),
        )
        val team = requireNotNull(supportTeamFor(cancelled, roles, canChangeSupport = true))
        assertEquals(false, team.canChange)
        // No placeholder for a role nobody holds: it can't be filled.
        assertEquals(listOf("video"), team.slots.map { it.role })
        assertEquals("Clear Video", supportRowActionLabel(team.slots.single(), team))
        assertEquals(
            "This meeting week is cancelled. Existing support assignments can be cleared, but nobody new can be assigned.",
            team.reason,
        )
    }

    @Test
    fun `with one meeting cancelled a role is offered only for the meeting that is held`() {
        val roles = linkedMapOf(
            "sound" to ConfiguredSupportRole("Sound", enabled = true, meetingScope = "midweek"),
            "microphones" to ConfiguredSupportRole("Microphones", enabled = true, meetingScope = "both"),
            "stage" to ConfiguredSupportRole("Stage", enabled = true, meetingScope = "weekend"),
        )
        val open = SupportPolicy(canEdit = true, canClear = true)
        val noMidweek = week(support = listOf(assignment("s-video", "video", "midweek")))
            .copy(cancelledMeeting = "midweek", supportPolicy = open)
        val team = requireNotNull(supportTeamFor(noMidweek, roles, canChangeSupport = true))
        // Video has a holder still; sound has none and nobody can be given it.
        assertEquals(listOf("video", "microphones", "stage"), team.slots.map { it.role })
        assertEquals(
            listOf("Clear Video", "Assign Microphones", "Assign Stage"),
            team.slots.map { supportRowActionLabel(it, team) },
        )
        assertEquals("Midweek meeting cancelled", supportCancelledLabel(noMidweek))
        assertEquals("Weekend meeting cancelled", supportCancelledLabel(noMidweek.copy(cancelledMeeting = "weekend")))
        assertEquals("Meetings cancelled", supportCancelledLabel(noMidweek.copy(cancelled = true)))
        assertNull(supportCancelledLabel(noMidweek.copy(cancelledMeeting = null)))
    }

    @Test
    fun `each row offers what the team allows`() {
        val held = assignment("s-video", "video", "both")
        val empty = held.copy(id = "", participantId = "", displayName = "Unassigned")
        // A role disabled or removed in WordPress's settings takes no new name; its holder can still be cleared.
        val disabled = assignment("s-stage", "stage", "both").copy(roleEnabled = false)
        val week = week(support = listOf(held, disabled))
        val changing = SupportTeam(week, listOf(held, empty, disabled), SupportPolicy(canEdit = true, canClear = true))
        assertEquals("Change Video", supportRowActionLabel(held, changing))
        assertEquals("Assign Video", supportRowActionLabel(empty, changing))
        assertEquals("Clear Stage", supportRowActionLabel(disabled, changing))
        val clearing = SupportTeam(week, listOf(held, disabled), SupportPolicy(canEdit = false, canClear = true))
        assertEquals("Clear Video", supportRowActionLabel(held, clearing))
        assertEquals("Clear Stage", supportRowActionLabel(disabled, clearing))
        assertNull(supportRowActionLabel(empty, clearing))
        val closed = SupportTeam(week, listOf(held, disabled), SupportPolicy(canEdit = false, canClear = false))
        assertNull(supportRowActionLabel(held, closed))
        assertNull(supportRowActionLabel(disabled, closed))
        // A phone that isn't changing support offers nothing.
        assertNull(supportRowActionLabel(held, SupportTeam(week, listOf(held), policy = null)))
    }

    @Test
    fun `a support row opens the swap its week's support rules allow`() {
        val held = assignment("s-video", "video", "both")
        val empty = held.copy(id = "", participantId = "", displayName = "Unassigned")
        // An archived schedule month with its support month open: change or clear.
        val open = week(support = listOf(held)).copy(
            archived = true,
            canEdit = false,
            canClear = false,
            supportPolicy = SupportPolicy(canEdit = true, canClear = true),
        )
        val change = requireNotNull(supportSwapTarget(open, held))
        assertTrue(change.allowChange)
        assertTrue(change.allowClear)
        assertEquals("participant-s-video", change.currentParticipantId)
        assertEquals("support:week-1:video:participant-s-video", change.key)
        assertEquals("Example s-video", change.currentDisplayName)
        // It is cleared for the whole week, which the question names by its midweek meeting.
        assertEquals("2030-01-17", change.supportWeekDate)
        // An empty role: fill it, nothing to clear, and nobody to name ("Unassigned" is no name).
        val fill = requireNotNull(supportSwapTarget(open, empty))
        assertTrue(fill.allowChange)
        assertEquals(false, fill.allowClear)
        assertNull(fill.currentParticipantId)
        assertNull(fill.currentDisplayName)
        assertEquals("support:week-1:video:empty", fill.key)
        // A role disabled in WordPress's settings, in that open week: clear its holder only.
        val disabled = assignment("s-stage", "stage", "both").copy(roleEnabled = false)
        val clearDisabled = requireNotNull(supportSwapTarget(open, disabled))
        assertEquals(false, clearDisabled.allowChange)
        assertTrue(clearDisabled.allowClear)
        // A cancelled week: clear its holder only, and an empty role opens nothing.
        val cancelled = open.copy(cancelled = true, supportPolicy = SupportPolicy(canEdit = false, canClear = true))
        val clear = requireNotNull(supportSwapTarget(cancelled, held))
        assertEquals(false, clear.allowChange)
        assertTrue(clear.allowClear)
        assertNull(supportSwapTarget(cancelled, empty))
        // An archived support month with its schedule month open: nothing.
        val archived = week(support = listOf(held)).copy(supportPolicy = SupportPolicy(canEdit = false, canClear = false))
        assertNull(supportSwapTarget(archived, held))
        assertNull(supportSwapTarget(archived, empty))
        assertNull(supportSwapTarget(archived, disabled))
    }

    @Test
    fun `trying a support swap again still says that the other meeting changes too`() {
        val held = assignment("s-video", "video", "both")
        val open = week(support = listOf(held))
        val opened = requireNotNull(supportSwapTarget(open, held, "Also changes the Thursday meeting"))

        val again = requireNotNull(scheduleOf(open).supportSwapTargetAgain(opened))
        assertEquals("Also changes the Thursday meeting", again.alsoChanges)
        assertEquals(opened, again)
        // Opened from the Schedule, which shows such a duty once, it still says nothing.
        assertNull(requireNotNull(scheduleOf(open).supportSwapTargetAgain(requireNotNull(supportSwapTarget(open, held)))).alsoChanges)

        // Its holder was cleared on another phone meanwhile: the role is offered to be filled.
        val fill = requireNotNull(scheduleOf(week(support = emptyList())).supportSwapTargetAgain(opened))
        assertNull(fill.currentParticipantId)
        assertEquals("Also changes the Thursday meeting", fill.alsoChanges)
        // The role, or its week, has gone from the schedule.
        assertNull(scheduleOf(week(support = emptyList()), roles = emptyMap()).supportSwapTargetAgain(opened))
        assertNull(scheduleOf().supportSwapTargetAgain(opened))

        // "Try again" is this and nothing less.
        val viewModel = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val retry = viewModel.substringAfter("fun retrySwapCandidates() {").substringAfter("SwapKind.SUPPORT -> {").substringBefore("SwapKind.PUBLIC_TALK")
        assertTrue(retry.contains("supportSwapTargetAgain(swap.target)"))
        assertTrue(retry.contains("openSupportSwap(target)"))
        assertFalse(retry.contains("beginSupportSwap("))
    }

    @Test
    fun `the card names both meeting dates once, with the month or year only where they differ`() {
        val english = Locale.UK
        assertEquals("Thursday 17 and Sunday 20 January 2030", supportTeamDates("2030-01-17", "2030-01-20", english))
        assertEquals("Thursday 31 January and Sunday 3 February 2030", supportTeamDates("2030-01-31", "2030-02-03", english))
        assertEquals("Wednesday 31 December 2025 and Saturday 3 January 2026", supportTeamDates("2025-12-31", "2026-01-03", english))
        // Always in the order they come.
        assertEquals("Saturday 19 and Monday 21 January 2030", supportTeamDates("2030-01-21", "2030-01-19", english))
        // One date in full, and a date the app can't read as the server sent it, in the same style.
        assertEquals("Thursday 17 January 2030", supportTeamDates("2030-01-17", "2030-01-17", english))
        assertEquals("Thursday 17 January 2030 and soon", supportTeamDates("2030-01-17", "soon", english))
        assertEquals("Thursday 17 January 2030", supportTeamDates("2030-01-17", "", english))
        // Every form follows the phone's language.
        assertEquals("Donnerstag 17 Januar 2030", supportTeamDates("2030-01-17", "2030-01-17", Locale.GERMANY))
        assertEquals("Donnerstag 17 and Sonntag 20 Januar 2030", supportTeamDates("2030-01-17", "2030-01-20", Locale.GERMANY))
    }

    private fun week(support: List<SupportAssignment>): MeetingWeek = MeetingWeek(
        id = "week-1",
        weekDate = "2030-01-14",
        bibleReading = "",
        meetingDate = "2030-01-17",
        sundayDate = "2030-01-20",
        cancelled = false,
        rowVersion = "row-1",
        parts = emptyList(),
        supportAssignments = support,
        weekendDate = "2030-01-20",
    )

    private fun scheduleOf(
        vararg weeks: MeetingWeek,
        roles: Map<String, ConfiguredSupportRole> = mapOf("video" to ConfiguredSupportRole("Video", enabled = true, meetingScope = "both")),
    ) = Schedule(
        from = "2030-01-14",
        to = "2030-03-10",
        weeks = weeks.toList(),
        serviceAssignments = emptyList(),
        publicTalks = emptyList(),
        supportRoles = roles,
    )

    private fun assignment(id: String, role: String, meetingScope: String) = SupportAssignment(
        id = id,
        role = role,
        participantId = "participant-$id",
        displayName = "Example $id",
        roleLabel = role.replaceFirstChar(Char::titlecase),
        meetingScope = meetingScope,
    )
}
