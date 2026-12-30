package za.org.congregationassistant.data

import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test

class AssignmentOverviewContractTest {
    @Test
    fun `overview contract uses site date and canonical server occurrences`() {
        val assignments = JsonCodec.ownAssignments(response().toString())
        val overview = assignments.toOverview()

        assertEquals("Africa/Johannesburg", assignments.overview?.timezone)
        assertEquals("2030-01-09", overview.referenceDate.toString())
        assertEquals(listOf("meeting:assignment-1"), overview.today.map { it.stableId })
        assertEquals(1, overview.todayCount)
        assertEquals("2030-01-08", overview.today.single().previousDate.toString())
        assertEquals(true, overview.today.single().circuitVisit)
    }

    @Test
    fun `overview rejects a bucket that disagrees with site date`() {
        val response = response()
        response.getJSONObject("overview")
            .getJSONArray("items")
            .getJSONObject(0)
            .put("bucket", "upcoming")

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.ownAssignments(response.toString())
        }
    }

    @Test
    fun `overview rejects duplicate stable IDs`() {
        val response = response()
        val items = response.getJSONObject("overview").getJSONArray("items")
        items.put(JSONObject(items.getJSONObject(0).toString()))

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.ownAssignments(response.toString())
        }
    }

    @Test
    fun `overview accepts the shipped camelCase support role IDs`() {
        // Support_Roles::stored_id() permits /\A[a-z][A-Za-z0-9]{0,39}\z/ and the
        // shipped defaults are camelCase, so a participant holding a support duty
        // must not make the whole /assignments response unparseable.
        for (role in listOf("hallAttendant", "parkingAttendant1", "rovingMicLeft", "soundControl2")) {
            val response = response()
            val item = response.getJSONObject("overview").getJSONArray("items").getJSONObject(0)
            item.put("id", "support:assignment-1:midweek")
                .put("type", "support")
                .put("role", role)
                .put("roleLabel", "Hall attendant")

            val assignments = JsonCodec.ownAssignments(response.toString())

            assertEquals(role, assignments.overview?.items?.single()?.role)
        }
    }

    @Test
    fun `overview still rejects a role outside the server contract`() {
        val response = response()
        response.getJSONObject("overview")
            .getJSONArray("items")
            .getJSONObject(0)
            .put("role", "1invalid role")

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.ownAssignments(response.toString())
        }
    }

    @Test
    fun `overview rejects a generated date that disagrees with the site timezone`() {
        val response = response()
        response.getJSONObject("overview")
            .put("generatedAt", "2030-01-08T20:00:00+02:00")

        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.ownAssignments(response.toString())
        }
    }

    private fun response(): JSONObject = JSONObject()
        .put("contractVersion", 2)
        .put("from", "2030-01-01")
        .put("to", "2030-03-31")
        .put(
            "terminology",
            JSONObject()
                .put("midweekMeetingLabel", "Midweek meeting")
                .put("weekendMeetingLabel", "Weekend meeting")
                .put("publicTalkLabel", "Public talk"),
        )
        .put("assignments", JSONArray())
        .put("supportAssignments", JSONArray())
        .put("serviceAssignments", JSONArray())
        .put("publicTalkAssignments", JSONArray())
        .put(
            "overview",
            JSONObject()
                .put("contractVersion", 1)
                .put("generatedAt", "2030-01-09T08:00:00+02:00")
                .put("timezone", "Africa/Johannesburg")
                .put("from", "2030-01-01")
                .put("to", "2030-03-31")
                .put("today", "2030-01-09")
                .put("weekStart", "2030-01-07")
                .put("weekEnd", "2030-01-13")
                .put("revision", "a".repeat(64))
                .put(
                    "counts",
                    JSONObject()
                        .put("today", 1)
                        .put("restOfWeek", 0)
                        .put("thisWeek", 1)
                        .put("upcoming", 0)
                        .put("past", 0)
                        .put("cancelled", 0)
                        .put("total", 1),
                )
                .put(
                    "items",
                    JSONArray().put(
                        JSONObject()
                            .put("id", "meeting:assignment-1")
                            .put("occurrenceDate", "2030-01-09")
                            .put("type", "meeting_part")
                            .put("title", "Apply Yourself to Reading and Teaching")
                            .put("role", "student")
                            .put("roleLabel", "Student")
                            .put("status", "active")
                            .put("contextLabel", "Midweek meeting")
                            .put("previousDate", "2030-01-08")
                            .put("rescheduled", true)
                            .put("circuitVisit", true)
                            .put("bucket", "today")
                            .put("revision", "b".repeat(64)),
                    ),
                ),
        )
}
