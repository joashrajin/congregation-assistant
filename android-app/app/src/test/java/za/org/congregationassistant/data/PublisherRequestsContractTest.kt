package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * More > Requests against contracts/fixtures/mobile-publisher-requests-v1.json, the
 * fixture the plugin's Mobile::publisher_requests and its notice builders are tested with.
 */
class PublisherRequestsContractTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-publisher-requests-v1.json")))
    private val answer = fixture.getJSONObject("requests")

    @Test
    fun `the requests answer parses into open and recently handled notices`() {
        val requests = JsonCodec.publisherRequests(answer.toString())

        assertEquals(listOf("midweek", "public_talk", "field_service"), requests.kinds)
        assertEquals(14, requests.handledDays)
        assertEquals(listOf("notice-open-1", "notice-open-2", "notice-open-3"), requests.open.map(PublisherNotice::id))
        // Since plugin 0.1.312: a brother who can't make the field service meeting he conducts.
        val meeting = requests.open.last()
        assertEquals("field_service", meeting.kind)
        assertEquals("fsm:fsm-arr-sat-1:2030-02-02", meeting.target)
        assertEquals("2030-02-02", meeting.date)
        val first = requests.open.first()
        assertEquals("meeting:assignment-7", first.target)
        assertEquals("2030-01-17", first.date)
        assertEquals("Ada Example", first.participantName)
        assertEquals("Starting a conversation", first.part)
        assertEquals("Student", first.role)
        assertEquals("Night shift", first.reason)
        assertEquals("2030-01-07T09:00:00Z", first.sentAt)
        assertEquals("", requests.open[1].reason)

        assertEquals(listOf("notice-handled-1", "notice-handled-2"), requests.handled.map(HandledNotice::id))
        val handled = requests.handled.first()
        assertEquals("Cara Example", handled.participantName)
        assertEquals("Bible reading", handled.part)
        assertEquals("2030-01-06T16:40:00Z", handled.handledAt)
        assertEquals("Chris Coordinator", handled.handledByName)
        // A part removed since keeps no title, and an account WordPress no longer knows has no name.
        assertEquals("", requests.handled[1].part)
        assertNull(requests.handled[1].handledByName)
    }

    @Test
    fun `the limits and routes match the plugin's`() {
        val limits = fixture.getJSONObject("limits")
        assertEquals(50, limits.getInt("handledNotices"))
        assertEquals(500, limits.getInt("publisherNotices"))
        assertEquals("/clm-mobile/v1/assignment-notices", fixture.getJSONObject("routes").getJSONObject("requests").getString("path"))
        assertEquals("schedule:read", fixture.getJSONObject("routes").getJSONObject("requests").getString("scope"))

        val tooMany = JSONObject(answer.toString()).put(
            "handledNotices",
            JSONArray().apply { repeat(51) { put(answer.getJSONArray("handledNotices").getJSONObject(0)) } },
        )
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.publisherRequests(tooMany.toString()) }
    }

    @Test
    fun `a notice this app can't read is left out on its own and kinds it doesn't know are dropped`() {
        val changed = JSONObject(answer.toString())
        changed.put("kinds", JSONArray(listOf("midweek", "hall", "public_talk")))
        changed.getJSONArray("handledNotices").getJSONObject(0).put("handledAt", "2030-01-06 16:40:00")
        changed.getJSONArray("publisherNotices").getJSONObject(1).put("kind", "hall")

        val requests = JsonCodec.publisherRequests(changed.toString())

        assertEquals(listOf("midweek", "public_talk"), requests.kinds)
        assertEquals(listOf("notice-open-1", "notice-open-3"), requests.open.map(PublisherNotice::id))
        assertEquals(listOf("notice-handled-2"), requests.handled.map(HandledNotice::id))

        // More kinds than this app knows (a newer plugin): the known ones are kept, not the answer refused.
        val newer = JSONObject(answer.toString()).put(
            "kinds",
            JSONArray(listOf("midweek", "support", "service", "public_talk", "hall", "cart")),
        )
        assertEquals(listOf("midweek", "support", "service", "public_talk"), JsonCodec.publisherRequests(newer.toString()).kinds)
    }

    @Test
    fun `another contract version, a bad window or a missing list is refused`() {
        for (change in listOf<(JSONObject) -> Unit>(
            { it.put("contractVersion", 2) },
            { it.put("handledDays", 0) },
            { it.put("handledDays", "14") },
            { it.remove("handledNotices") },
            { it.remove("publisherNotices") },
            { it.remove("kinds") },
        )) {
            val changed = JSONObject(answer.toString()).also(change)
            assertThrows(IllegalArgumentException::class.java) { JsonCodec.publisherRequests(changed.toString()) }
        }
        assertThrows(IllegalArgumentException::class.java) { JsonCodec.publisherRequests("$answer trailing") }
    }

    @Test
    fun `the schedule's notices read sentAt too, and an older plugin's lack of it is fine`() {
        val notice = answer.getJSONArray("publisherNotices").getJSONObject(0)
        val withoutTime = JSONObject(notice.toString()).apply { remove("sentAt") }
        val parsed = JsonCodec.publisherNoticesResponse(
            JSONObject().put("publisherNotices", JSONArray().put(notice).put(withoutTime.put("id", "notice-2"))).toString(),
        )
        assertEquals(listOf("2030-01-07T09:00:00Z", null), parsed.map(PublisherNotice::sentAt))
        assertTrue(parsed.all { it.participantName == "Ada Example" })
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull { Files.isRegularFile(it) }
            ?: error("Could not find shared contract fixture: $relativePath")
    }
}
