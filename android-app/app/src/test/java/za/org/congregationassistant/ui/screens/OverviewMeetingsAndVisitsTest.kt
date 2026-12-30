package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.FIELD_SERVICE_MEETINGS_OVERVIEW_DAYS
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MAX_OWN_FIELD_SERVICE_MEETINGS
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnShepherdingVisit
import za.org.congregationassistant.data.ShepherdingStatus

/** The Overview's field service meetings and shepherding visits. */
class OverviewMeetingsAndVisitsTest {
    private val today = LocalDate.parse("2027-01-11")

    private fun meeting(key: String, date: String, time: String = "08:30", cancelled: Boolean = false) =
        OwnFieldServiceMeeting(key, date, cancelled, "Group 1", time, "Kingdom Hall", null, null, null)

    private fun visit(id: String, date: String?, status: ShepherdingStatus = ShepherdingStatus.PLANNED) =
        OwnShepherdingVisit(id, date, status, "Dora Publisher", emptyList())

    private fun assignments(meetings: List<OwnFieldServiceMeeting> = emptyList(), visits: List<OwnShepherdingVisit> = emptyList()) =
        OwnAssignments(
            from = "2027-01-04",
            to = "2027-04-11",
            assignments = emptyList(),
            supportAssignments = emptyList(),
            serviceAssignments = emptyList(),
            publicTalkAssignments = emptyList(),
            fieldServiceMeetings = meetings,
            shepherdingVisits = visits,
        )

    @Test
    fun meetingsShowForTwoWeeksFromTodaySoonestFirstCancelledOnesToo() {
        val shown = overviewFieldServiceMeetings(
            assignments(
                listOf(
                    meeting("late", "2027-01-25"),
                    meeting("evening", "2027-01-16", "18:00"),
                    meeting("cancelled", "2027-01-23", cancelled = true),
                    meeting("morning", "2027-01-16", "08:30"),
                    meeting("yesterday", "2027-01-10"),
                    meeting("last", "2027-01-24"),
                ),
            ),
            today,
        )
        assertEquals(listOf("morning", "evening", "cancelled", "last"), shown.map { it.key })
        // A saved copy is read against today, not the day it was loaded; without a date, nothing.
        assertEquals(emptyList<OwnFieldServiceMeeting>(), overviewFieldServiceMeetings(assignments(listOf(meeting("a", "2027-01-12"))), null))
        assertEquals(8, overviewFieldServiceMeetings(assignments(List(12) { meeting("m$it", "2027-01-12") }), today).size)
    }

    @Test
    fun aMeetingsRowNamesItsTypeAndCartWitnessingHasNoConductorLine() {
        val midweek = meeting("m", "2027-01-16").copy(type = FieldServiceMeetingType.MIDWEEK, conductorName = "Alan Elder")
        // The usual kind is the row's title; the others say what they are.
        assertEquals("08:30, Group 1", line(midweek))
        assertEquals("Conducted by Alan Elder", ownMeetingConductorLine(midweek))
        assertEquals("No conductor chosen yet", ownMeetingConductorLine(midweek.copy(conductorName = null)))
        // Who conducts it himself reads "You conduct" on the row, and not his own name below it.
        assertEquals("You conduct, 08:30, Group 1", line(midweek.copy(youConduct = true)))
        assertNull(ownMeetingConductorLine(midweek.copy(youConduct = true)))
        val afternoon = midweek.copy(type = FieldServiceMeetingType.AFTERNOON_WITNESSING)
        assertEquals("08:30, Afternoon Witnessing, Group 1", line(afternoon))
        assertEquals("Conducted by Alan Elder", ownMeetingConductorLine(afternoon))
        // Cart Witnessing has no conductor: no line at all, not "No conductor chosen yet".
        val cart = midweek.copy(type = FieldServiceMeetingType.CART_WITNESSING, conductorName = null)
        assertEquals("08:30, Cart Witnessing, Group 1", line(cart))
        assertNull(ownMeetingConductorLine(cart))
        assertNull(ownMeetingConductorLine(cart.copy(conductorName = "Alan Elder")))
        // The fixture's own cart item, as WordPress sends it.
        val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")))
        val item = fixture.getJSONObject("types").getJSONObject("assignmentsCart")
        val json = JSONObject().put("from", "2027-01-11").put("to", "2027-04-11").put("assignments", JSONArray()).put("fieldServiceMeetings", JSONArray().put(item))
        val parsed = JsonCodec.ownAssignments(json.toString()).fieldServiceMeetings.single()
        assertTrue(line(parsed).contains(", Cart Witnessing, "))
        assertNull(ownMeetingConductorLine(parsed))
        assertEquals(listOf(parsed.key), overviewFieldServiceMeetings(assignments(listOf(parsed)), today).map { it.key })
        // A plugin before 0.1.219 says no type (and a later one may name a type this app does not
        // know): the row says no more than its title, and keeps its conductor line.
        val untyped = meeting("u", "2027-01-16")
        assertNull(untyped.type)
        assertEquals("08:30, Group 1", line(untyped))
        assertEquals("No conductor chosen yet", ownMeetingConductorLine(untyped))
        // What the row opens uses the conductor line with that rule, not the plain one.
        val details = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/OverviewMeetingsAndVisits.kt"))
            .substringAfter("internal fun OwnFieldServiceMeetingDetails(").substringBefore("\n}\n")
        assertTrue(details.contains("conductorText = ownMeetingConductorLine(meeting)"))
        // The window and the cap did not change: two weeks, at most eight.
        assertEquals(14L, FIELD_SERVICE_MEETINGS_OVERVIEW_DAYS)
        assertEquals(8, MAX_OWN_FIELD_SERVICE_MEETINGS)
    }

    @Test
    fun visitsShowFromTodayPlannedOrPostponed() {
        val shown = overviewShepherdingVisits(
            assignments(
                visits = listOf(
                    visit("later", "2027-03-01"),
                    visit("past", "2027-01-10"),
                    visit("done", "2027-01-20", ShepherdingStatus.COMPLETED),
                    visit("postponed", "2027-01-12", ShepherdingStatus.POSTPONED),
                    visit("tbd", null),
                    visit("today", "2027-01-11"),
                ),
            ),
            today,
        )
        assertEquals(listOf("tbd", "today", "postponed", "later"), shown.map { it.id })
        assertEquals(emptyList<OwnShepherdingVisit>(), overviewShepherdingVisits(null, today))
    }

    @Test
    fun aVisitSaysWhoElseGoes() {
        assertEquals("Just you", visitCompanionsLine(emptyList()))
        assertEquals("With Ben Servant", visitCompanionsLine(listOf("Ben Servant")))
        assertEquals("With Ben Servant and Carl Elder", visitCompanionsLine(listOf("Ben Servant", "Carl Elder")))
    }

    @Test
    fun meetingsAndVisitsStandInTheOneListByDateWithKeysOfTheirOwn() {
        val list = comingUpItems(
            today = today,
            overview = null,
            fieldServiceMeetings = listOf(meeting("7", "2027-01-16")),
            shepherdingVisits = listOf(visit("7", "2027-01-15"), visit("8", null)),
        )
        assertEquals(listOf("shepherding:7", "fsm:7", "shepherding:8"), list.map(ComingUpItem::key))
    }

    private fun line(meeting: OwnFieldServiceMeeting): String =
        comingUpRowText(ComingUpItem.ServiceMeeting(meeting, LocalDate.parse("2027-01-16")), today).line

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}
