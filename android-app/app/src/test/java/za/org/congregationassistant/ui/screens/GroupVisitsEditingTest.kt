package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.GroupVisit
import za.org.congregationassistant.data.GroupVisitReminder
import za.org.congregationassistant.data.GroupVisitSave
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnGroupVisit
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.AppTab
import za.org.congregationassistant.ui.availableTabs

class GroupVisitsEditingTest {
    @Test
    fun `weekend helper suggests Sunday for Saturday start and same day otherwise`() {
        assertEquals(LocalDate.of(2026, 12, 5), nextSaturdayOnOrAfter(LocalDate.of(2026, 12, 1)))
        assertEquals(LocalDate.of(2026, 12, 6), suggestedGroupVisitEnd(LocalDate.of(2026, 12, 5)))
        assertEquals(LocalDate.of(2026, 12, 7), suggestedGroupVisitEnd(LocalDate.of(2026, 12, 7)))
    }

    @Test
    fun `draft validation enforces required fields and 7 day max span`() {
        val valid = GroupVisitDraft(4, "2026-12-05", "2026-12-06", ShepherdingStatus.PLANNED, "")
        assertNull(valid.problem())
        assertEquals(CHOOSE_GROUP_FOR_VISIT_MESSAGE, valid.copy(groupId = null).problem())
        assertEquals(GROUP_VISIT_END_BEFORE_START_MESSAGE, valid.copy(endDate = "2026-12-04").problem())
        assertEquals(GROUP_VISIT_SPAN_TOO_LONG_MESSAGE, valid.copy(endDate = "2026-12-12").problem())
        assertNull(valid.copy(endDate = "2026-12-11").problem())
    }

    @Test
    fun `service overseer with canManageGroupVisits sees Shepherding tab without canManageShepherding`() {
        val tabs = availableTabs(
            scopes = listOf("schedule:read"),
            administrator = true,
            canManageShepherding = false,
            canManageGroupVisits = true,
        )
        assertTrue(AppTab.SHEPHERDING in tabs)

        val tabsWithoutEither = availableTabs(
            scopes = listOf("schedule:read"),
            administrator = true,
            canManageShepherding = false,
            canManageGroupVisits = false,
        )
        assertFalse(AppTab.SHEPHERDING in tabsWithoutEither)
    }

    @Test
    fun `overviewGroupVisits filters to active upcoming visits within horizon and preserves reminders`() {
        val today = LocalDate.of(2026, 11, 24)
        val assignments = OwnAssignments(
            from = "2026-11-24",
            to = "2027-02-24",
            assignments = emptyList(),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = emptyList(),
            groupVisits = listOf(
                OwnGroupVisit("past", 1, "Group 1", "2026-11-14", "2026-11-15", ShepherdingStatus.PLANNED, true, emptyList()),
                OwnGroupVisit("cancelled", 2, "Group 2", "2026-12-12", "2026-12-13", ShepherdingStatus.CANCELLED, true, emptyList()),
                OwnGroupVisit(
                    "upcoming",
                    4,
                    "Group 4",
                    "2026-12-05",
                    "2026-12-06",
                    ShepherdingStatus.PLANNED,
                    true,
                    listOf(GroupVisitReminder.GROUP_OVERSEER),
                ),
            ),
        )
        val shown = overviewGroupVisits(assignments, today)
        assertEquals(listOf("upcoming"), shown.map { it.id })
        assertTrue(groupVisitReminderLine(GroupVisitReminder.GROUP_OVERSEER).contains("week before"))
        assertTrue(groupVisitReminderLine(GroupVisitReminder.SECRETARY).contains("service records"))
    }

    @Test
    fun `groupVisitsShown sorts upcoming ascending and past descending`() {
        val today = LocalDate.of(2026, 12, 10)
        val visits = listOf(
            GroupVisit("v1", 1, 4, "Group 4", "2026-12-05", "2026-12-06", ShepherdingStatus.COMPLETED, null),
            GroupVisit("v2", 1, 3, "Group 3", "2027-01-16", "2027-01-17", ShepherdingStatus.PLANNED, null),
            GroupVisit("v3", 1, 2, "Group 2", "2027-02-13", "2027-02-14", ShepherdingStatus.PLANNED, null),
        )
        assertEquals(listOf("v2", "v3"), groupVisitsShown(visits, today, GroupVisitsFilter.UPCOMING).map { it.id })
        assertEquals(listOf("v1"), groupVisitsShown(visits, today, GroupVisitsFilter.PAST).map { it.id })
        assertEquals(listOf("v1", "v2", "v3"), groupVisitsShown(visits, today, GroupVisitsFilter.ALL).map { it.id })
        assertEquals("5–6 December 2026", formatGroupVisitDateRange("2026-12-05", "2026-12-06"))
    }

    @Test
    fun `group visits offer Upcoming Past and All only, as the web app does`() {
        // Completed belongs to the calls' filter alone, where Upcoming leaves completed calls out.
        assertEquals(listOf("Upcoming", "Past", "All"), GroupVisitsFilter.entries.map(GroupVisitsFilter::label))
        assertEquals(listOf("Upcoming", "Completed", "Past", "All"), ShepherdingFilter.entries.map(ShepherdingFilter::label))
    }

    @Test
    fun `sameAs treats trimmed notes as equivalent and detects changes to any field`() {
        val base = GroupVisitDraft(4, "2026-12-05", "2026-12-06", ShepherdingStatus.PLANNED, "Bring schedule")
        assertTrue(base.sameAs(base))
        assertTrue(base.copy(notes = "  Bring schedule  ").sameAs(base))
        assertFalse(base.copy(groupId = 3).sameAs(base))
        assertFalse(base.copy(startDate = "2026-12-12").sameAs(base))
        assertFalse(base.copy(endDate = "2026-12-07").sameAs(base))
        assertFalse(base.copy(status = ShepherdingStatus.POSTPONED).sameAs(base))
        assertFalse(base.copy(notes = "Updated notes").sameAs(base))
    }

    @Test
    fun `rebasedOnto preserves typed fields while adopting concurrent changes and sends only typed diff`() {
        val visit = GroupVisit(
            id = "visit-1",
            rowVersion = 2,
            groupId = 4,
            groupName = "Group 4",
            startDate = "2026-12-05",
            endDate = "2026-12-06",
            status = ShepherdingStatus.PLANNED,
            notes = "Initial note",
        )
        val opened = visit.draft()
        val theirs = visit.copy(
            rowVersion = 3,
            groupId = 2,
            groupName = "Group 2",
            startDate = "2026-12-12",
            endDate = "2026-12-13",
            status = ShepherdingStatus.POSTPONED,
            notes = "Their note",
        )

        // Untouched draft (including whitespace-only note difference) adopts everything from theirs.
        assertEquals(theirs.draft(), opened.rebasedOnto(opened, theirs.draft()))
        assertEquals(theirs.draft(), opened.copy(notes = "  Initial note  ").rebasedOnto(opened, theirs.draft()))

        // Typing notes keeps typed notes while taking their group, dates, and status.
        val typedNotes = opened.copy(notes = "My updated note")
        val rebasedNotes = typedNotes.rebasedOnto(opened, theirs.draft())
        assertEquals(2, rebasedNotes.groupId)
        assertEquals("2026-12-12", rebasedNotes.startDate)
        assertEquals("2026-12-13", rebasedNotes.endDate)
        assertEquals(ShepherdingStatus.POSTPONED, rebasedNotes.status)
        assertEquals("My updated note", rebasedNotes.notes)
        assertEquals(
            GroupVisitSave(id = "visit-1", rowVersion = 3, notes = Clearable("My updated note")),
            rebasedNotes.save(theirs, theirs.editBase()).getOrThrow(),
        )

        // Editing group, dates, and status keeps those edits while adopting their notes.
        val typedSchedule = opened.copy(
            groupId = 5,
            startDate = "2026-12-19",
            endDate = "2026-12-20",
            status = ShepherdingStatus.COMPLETED,
        )
        val rebasedSchedule = typedSchedule.rebasedOnto(opened, theirs.draft())
        assertEquals(5, rebasedSchedule.groupId)
        assertEquals("2026-12-19", rebasedSchedule.startDate)
        assertEquals("2026-12-20", rebasedSchedule.endDate)
        assertEquals(ShepherdingStatus.COMPLETED, rebasedSchedule.status)
        assertEquals("Their note", rebasedSchedule.notes)
    }
}
