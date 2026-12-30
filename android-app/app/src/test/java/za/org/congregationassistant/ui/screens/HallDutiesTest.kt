package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.HallDuty
import za.org.congregationassistant.data.HallCongregation
import za.org.congregationassistant.data.HallDutyAssignee
import za.org.congregationassistant.data.HallDutyChoice
import za.org.congregationassistant.data.HallDutyGroup
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.HallDutyWeek
import za.org.congregationassistant.notifications.hallDutyReminderOccurrences

class HallDutiesTest {
    private fun group(id: Int) = HallDutyAssignee(groupId = id, shared = false, label = "Group $id")
    private val shared = HallDutyAssignee(groupId = null, shared = true, label = "Riverton South")

    private fun plan(ownGroupId: Int?, cleaning: HallDutyAssignee?, gardening: HallDutyAssignee?) = HallDutyPlan(
        canEdit = false,
        ownGroupId = ownGroupId,
        thisWeek = "2026-10-12",
        from = "2026-10-12",
        sharedCongregation = "Riverton South",
        groups = listOf(HallDutyGroup(1, "Group 1"), HallDutyGroup(2, "Group 2")),
        weeks = listOf(
            HallDutyWeek("2026-10-12", cleaning, gardening),
            HallDutyWeek("2026-10-19", group(1), group(1)),
        ),
    )

    private val cleaning = listOf(HallDuty.CLEANING)
    private val gardening = listOf(HallDuty.GARDENING)
    private val both = listOf(HallDuty.CLEANING, HallDuty.GARDENING)

    private fun thisWeek(duties: List<HallDuty>) = OwnHallDutyWeek("2026-10-12", nextWeek = false, duties = duties)
    private fun nextWeek(duties: List<HallDuty>) = OwnHallDutyWeek("2026-10-19", nextWeek = true, duties = duties)

    /** [plan] with next week's duties given too, instead of both being group 1's. */
    private fun planned(ownGroupId: Int?, thisWeek: List<HallDutyAssignee?>, nextWeek: List<HallDutyAssignee?>) =
        plan(ownGroupId, null, null).copy(
            weeks = listOf(
                HallDutyWeek("2026-10-12", thisWeek[0], thisWeek[1]),
                HallDutyWeek("2026-10-19", nextWeek[0], nextWeek[1]),
                HallDutyWeek("2026-10-26", group(3), group(3)),
            ),
        )

    @Test
    fun theOverviewSaysWhatTheGroupDoesThisWeekAndNextWeek() {
        val nobody = listOf(null, null)
        assertEquals(
            listOf(thisWeek(cleaning), nextWeek(both)),
            ownHallDutyWeeks(plan(1, group(1), group(2))),
        )
        // A duty next week shows on its own, before the week has come.
        assertEquals(listOf(nextWeek(gardening)), ownHallDutyWeeks(planned(1, nobody, listOf(shared, group(1)))))
        assertEquals(listOf(thisWeek(gardening)), ownHallDutyWeeks(planned(2, listOf(group(1), group(2)), nobody)))
        assertEquals(listOf(thisWeek(both)), ownHallDutyWeeks(planned(1, listOf(group(1), group(1)), listOf(shared, shared))))
        // The other congregation's weeks, unplanned weeks, the week after next, and a phone without a publisher.
        assertEquals(emptyList<OwnHallDutyWeek>(), ownHallDutyWeeks(planned(1, listOf(shared, shared), nobody)))
        assertEquals(emptyList<OwnHallDutyWeek>(), ownHallDutyWeeks(planned(3, nobody, nobody)))
        assertEquals(emptyList<OwnHallDutyWeek>(), ownHallDutyWeeks(plan(null, group(1), group(1))))
        assertEquals(emptyList<OwnHallDutyWeek>(), ownHallDutyWeeks(null))
    }

    @Test
    fun aPlanLoadedLastWeekStillNamesTheRightWeek() {
        val loaded = planned(1, listOf(group(2), null), listOf(group(1), null))
        // All through the week it was loaded in, to its Sunday, the duty is next week's.
        listOf("2026-10-12", "2026-10-15", "2026-10-18").forEach { day ->
            assertEquals(day, listOf(nextWeek(cleaning)), ownHallDutyWeeks(loaded, LocalDate.parse(day)))
        }
        // From the Monday on it is this week's, though the plan was not loaded again.
        listOf("2026-10-19", "2026-10-25").forEach { day ->
            assertEquals(
                day,
                listOf(OwnHallDutyWeek("2026-10-19", nextWeek = false, duties = cleaning)),
                ownHallDutyWeeks(loaded, LocalDate.parse(day)),
            )
        }
        // Then it is over. A date behind the plan's own week never brings an earlier week back.
        assertEquals(emptyList<OwnHallDutyWeek>(), ownHallDutyWeeks(loaded, LocalDate.parse("2026-10-26")))
        assertEquals(listOf(nextWeek(cleaning)), ownHallDutyWeeks(loaded, LocalDate.parse("2026-10-11")))
    }

    /** Every reminder of a hall duty opens the Overview, so the duty must be there on the day it comes. */
    @Test
    fun theOverviewHasTheDutyOnEveryDayAReminderOfItCanCome() {
        val plan = planned(1, listOf(null, null), listOf(group(1), group(1)))
        val duty = hallDutyReminderOccurrences(plan).map { it.date }.distinct().single()
        // From "7 days before", which a phone that was off gets late, to "On the day".
        (7L downTo 0L).forEach { daysBefore ->
            val shown = ownHallDutyWeeks(plan, duty.minusDays(daysBefore)).map { LocalDate.parse(it.weekStart) }
            assertEquals("$daysBefore days before", listOf(duty), shown)
        }
    }

    @Test
    fun theEditorOffersEachGroupTheSharedCongregationAndNobody() {
        val options = hallDutyOptions(plan(1, group(1), null), group(1))
        assertEquals(listOf("Group 1", "Group 2", "Riverton South", "Not planned yet"), options.map { it.title })
        // Only this phone's own group is captioned; other groups show their name alone.
        assertEquals(listOf("Your group", null), options.take(2).map { it.explanation })
        assertEquals(listOf(null, null), hallDutyOptions(plan(null, null, null), null).take(2).map { it.explanation })
        assertEquals(
            listOf(HallDutyChoice.Group(1), HallDutyChoice.Group(2), HallDutyChoice.Shared, HallDutyChoice.NotPlanned),
            options.map { it.choice },
        )
        // A group that has closed stays listed while it is still chosen.
        val closed = HallDutyAssignee(groupId = 7, shared = false, label = "Old group")
        assertEquals("Old group", hallDutyOptions(plan(1, closed, null), closed)[2].title)

        assertEquals(HallDutyChoice.Group(1), hallDutyChoice(group(1)))
        assertEquals(HallDutyChoice.Shared, hallDutyChoice(shared))
        assertEquals(HallDutyChoice.NotPlanned, hallDutyChoice(null))
        assertEquals("Not planned yet", hallDutyAssigneeText(null))
        assertEquals("Riverton South", hallDutyAssigneeText(shared))
    }

    private fun hallPlan(cleaning: HallDutyAssignee?) = plan(1, cleaning, null).copy(
        canEdit = true,
        congregations = listOf(HallCongregation(1, "Lakeside"), HallCongregation(2, "Hillview")),
    )

    private fun congregation(id: Int, label: String) =
        HallDutyAssignee(groupId = null, shared = true, label = label, congregationId = id)

    @Test
    fun theEditorOffersEachGroupEachCongregationAtTheHallAndNobody() {
        val options = hallDutyOptions(hallPlan(null), null)
        assertEquals(listOf("Group 1", "Group 2", "Lakeside", "Hillview", "Not planned yet"), options.map { it.title })
        assertEquals(
            listOf(
                HallDutyChoice.Group(1),
                HallDutyChoice.Group(2),
                HallDutyChoice.Congregation(1),
                HallDutyChoice.Congregation(2),
                HallDutyChoice.NotPlanned,
            ),
            options.map { it.choice },
        )
        assertEquals(HALL_CONGREGATION_EXPLANATION, options[2].explanation)
        // No single "shared" choice once the server lists the congregations.
        assertTrue(options.none { it.choice == HallDutyChoice.Shared })

        // A closed group and a congregation no longer listed stay while they are chosen.
        val closed = HallDutyAssignee(groupId = 7, shared = false, label = "Old group")
        assertEquals(HallDutyChoice.Group(7), hallDutyOptions(hallPlan(closed), closed)[2].choice)
        val gone = congregation(9, "Former congregation")
        val withGone = hallDutyOptions(hallPlan(gone), gone)
        assertEquals("Former congregation", withGone[4].title)
        assertEquals(HallDutyChoice.Congregation(9), withGone[4].choice)
        assertEquals(HallDutyChoice.Congregation(2), hallDutyChoice(congregation(2, "Hillview")))
        assertEquals(HallDutyChoice.Shared, hallDutyChoice(shared))
    }

    @Test
    fun theRotationHelperUsesGroupsThenCongregationsInTurn() {
        val plan = hallPlan(null)
        assertEquals(
            listOf("Group 1", "Group 2", "Lakeside", "Hillview"),
            hallPatternOptions(plan).map { it.title },
        )
        assertTrue(hallRotaToolsAvailable(plan))
        // An older plugin has no helper, and someone who only reads the plan sees no tools.
        assertEquals(emptyList<Any>(), hallPatternOptions(plan.copy(congregations = null)))
        assertFalse(hallRotaToolsAvailable(plan.copy(congregations = null)))
        assertFalse(hallRotaToolsAvailable(plan.copy(canEdit = false)))

        val pattern = listOf(HallDutyChoice.Group(2), HallDutyChoice.Congregation(1))
        assertEquals("Group 2, Lakeside", hallPatternText(plan, pattern))
        assertNull(hallPatternText(plan, emptyList()))
        assertEquals(
            listOf(HallDutyChoice.Group(2), HallDutyChoice.Congregation(1), HallDutyChoice.Group(2), HallDutyChoice.Congregation(1)),
            (0 until 4).map { hallPatternChoiceFor(pattern, it) },
        )
        assertNull(hallPatternChoiceFor(emptyList(), 0))

        // Choices survive a rotation of the screen.
        listOf(HallDutyChoice.NotPlanned, HallDutyChoice.Shared, HallDutyChoice.Group(4), HallDutyChoice.Congregation(3))
            .forEach { assertEquals(it, hallDutyChoiceFromKey(hallDutyChoiceKey(it))) }
    }

    @Test
    fun aWeekRunsFromMondayToSunday() {
        assertEquals(true, hallWeekRange("2026-10-12").endsWith("18 Oct 2026"))
        assertEquals(true, hallWeekRange("2026-12-28").endsWith("3 Jan 2027"))
        assertEquals("not-a-date", hallWeekRange("not-a-date"))
    }
}
