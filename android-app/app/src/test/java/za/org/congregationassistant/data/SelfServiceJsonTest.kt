package za.org.congregationassistant.data

import java.nio.file.Files
import java.nio.file.Path
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

private const val OWN_KEY = "0f1e2d3c4b5a69788796a5b4c3d2e1f00f1e2d3c4b5a69788796a5b4c3d2e1f0"

/** Away dates and "can't do this part" notices (plugin 0.1.177 and later). */
class SelfServiceJsonTest {
    private fun assignments(selfService: String?): OwnAssignments = JsonCodec.ownAssignments(
        """
        {
          "from": "2030-01-01",
          "to": "2030-03-31",
          "assignments": [],
          "supportAssignments": [],
          "serviceAssignments": [],
          "publicTalkAssignments": []${selfService?.let { ",\n\"selfService\": $it" } ?: ""}
        }
        """.trimIndent(),
    )

    private val selfService = """
        {
          "today": "2030-01-07",
          "awayDates": true,
          "noticeMinDays": 3,
          "reasonMaxLength": 200,
          "noticeTargets": {
            "meeting:a-1": {"until": "2030-01-07"},
            "support:s-1:weekend": {"until": "2030-01-10"},
            "talk:t-1:watchtower_reader": {"until": "2030-01-17"}
          },
          "notices": [
            {"id": "n-1", "target": "support:s-1:weekend", "date": "2030-01-13", "status": "sent", "sentAt": "2030-01-07T07:00:00Z", "withdrawUntil": "2030-01-06"},
            {"id": "n-2", "target": "talk:t-1:watchtower_reader", "date": "2030-01-20", "status": "seen", "sentAt": "2030-01-06T07:00:00Z"}
          ]
        }
    """.trimIndent()

    @Test
    fun `the assignments carry what the publisher can do from the app`() {
        val parsed = assignments(selfService).selfService!!

        assertEquals("2030-01-07", parsed.today)
        assertTrue(parsed.awayDates)
        assertEquals(3, parsed.noticeMinDays)
        assertEquals(200, parsed.reasonMaxLength)
        assertEquals(
            mapOf(
                "meeting:a-1" to "2030-01-07",
                "support:s-1:weekend" to "2030-01-10",
                "talk:t-1:watchtower_reader" to "2030-01-17",
            ),
            parsed.noticeTargets,
        )
        assertEquals(
            listOf(
                OwnNotice(id = "n-1", target = "support:s-1:weekend", date = "2030-01-13", seen = false, withdrawUntil = "2030-01-06"),
                // A handled notice can't be taken back, and a plugin before 0.1.181 sends no last day.
                OwnNotice(id = "n-2", target = "talk:t-1:watchtower_reader", date = "2030-01-20", seen = true),
            ),
            parsed.notices,
        )
    }

    @Test
    fun `a missing or damaged last day to take a notice back drops neither the notice nor the block`() {
        for (bad in listOf("\"Monday\"", "null", "20300106", "\"2030-02-30\"", "{}", "[\"2030-01-06\"]")) {
            val parsed = assignments(selfService.replace("\"withdrawUntil\": \"2030-01-06\"", "\"withdrawUntil\": $bad")).selfService
            assertEquals(bad, listOf("n-1", "n-2"), parsed?.notices?.map(OwnNotice::id))
            // The app then counts a week before the part itself (noticeTakeBackUntil).
            assertNull(bad, parsed!!.notices.first().withdrawUntil)
            assertEquals(
                bad,
                OwnNotice(id = "n-1", target = "service:v-1", date = "2030-01-15", seen = false),
                JsonCodec.ownNotices(
                    """{"notices": [{"id": "n-1", "target": "service:v-1", "date": "2030-01-15", "status": "sent", "withdrawUntil": $bad}]}""",
                ).single(),
            )
        }
    }

    @Test
    fun `WordPress's refusal to take a notice back so close to the part shows in its own words`() {
        // Apps from 0.28.0 show this code's message as it is, so older ones read the new rule too.
        val message = "This part is less than 7 days away, so your notice can’t be taken back in the app. " +
            "If you can do it after all, please tell whoever schedules it directly."
        assertEquals(message, ApiException(409, "clm_notice_too_late", message).userMessage)
    }

    @Test
    fun `an older plugin offers neither, and only a reason limit the phone can't hold hides them`() {
        assertNull(assignments(null).selfService)
        for (damaged in listOf(
            selfService.replace("\"reasonMaxLength\": 200", "\"reasonMaxLength\": 201"),
            selfService.replace("\"reasonMaxLength\": 200", "\"reasonMaxLength\": \"200\""),
        )) {
            val parsed = assignments(damaged)
            assertNull(damaged, parsed.selfService)
            assertEquals("2030-01-01", parsed.from)
        }
        // The plugin turned the features off: the phone offers neither (canUseAwayDates).
        assertFalse(assignments(selfService.replace("\"awayDates\": true", "\"awayDates\": false")).selfService!!.awayDates)
    }

    @Test
    fun `a newer plugin's parts, notice states and dates are left out on their own`() {
        // Fields the phone can do without fall back instead of hiding both features.
        val lenient = assignments(
            selfService
                .replace("\"noticeMinDays\": 3", "\"noticeMinDays\": \"3\"")
                .replace("\"today\": \"2030-01-07\"", "\"today\": null"),
        ).selfService!!
        assertEquals(DEFAULT_NOTICE_MIN_DAYS, lenient.noticeMinDays)
        assertNull(lenient.today)
        assertEquals(3, lenient.noticeTargets.size)
        // The texts follow WordPress's minimum.
        assertEquals(5, assignments(selfService.replace("\"noticeMinDays\": 3", "\"noticeMinDays\": 5")).selfService!!.noticeMinDays)

        val newer = assignments(
            selfService
                .replace("\"meeting:a-1\"", "\"hall:1\"")
                .replace("\"until\": \"2030-01-10\"", "\"until\": \"Monday\"")
                .replace("\"status\": \"sent\"", "\"status\": \"declined\""),
        ).selfService!!
        assertEquals(mapOf("talk:t-1:watchtower_reader" to "2030-01-17"), newer.noticeTargets)
        assertEquals(listOf("n-2"), newer.notices.map(OwnNotice::id))
        assertTrue(newer.awayDates)
    }

    @Test
    fun `away dates show the publisher's own and the secretary's, without the secretary's notes`() {
        val dates = JsonCodec.awayDates(
            """
            {
              "today": "2030-01-07",
              "periods": [
                {"key": null, "start": "2030-02-01", "end": "2030-02-03", "days": "weekend", "note": "", "addedInApp": false},
                {"key": "$OWN_KEY", "start": "2030-03-01", "end": "2030-03-02", "days": "midweek", "note": " Wedding ", "addedInApp": true}
              ],
              "canAdd": true,
              "maxLengthDays": 366,
              "latestStart": "2032-01-07",
              "noteMaxLength": 200
            }
            """.trimIndent(),
        )
        assertEquals("2030-01-07", dates.today)
        assertTrue(dates.canAdd)
        assertEquals(366, dates.maxLengthDays)
        assertEquals("2032-01-07", dates.latestStart)
        assertEquals(200, dates.noteMaxLength)
        assertEquals(
            listOf(
                AwayPeriod(null, "2030-02-01", "2030-02-03", "weekend", "", addedInApp = false),
                AwayPeriod(OWN_KEY, "2030-03-01", "2030-03-02", "midweek", "Wedding", addedInApp = true),
            ),
            dates.periods,
        )
    }

    @Test
    fun `a damaged away dates answer is refused`() {
        val good = """
            {"today": "2030-01-07", "periods": [PERIOD], "canAdd": true, "maxLengthDays": 366, "latestStart": "2032-01-07", "noteMaxLength": 200}
        """.trimIndent()
        val period = """{"key": "$OWN_KEY", "start": "2030-02-01", "end": "2030-02-03", "days": "both", "note": "", "addedInApp": true}"""
        JsonCodec.awayDates(good.replace("PERIOD", period))
        for (bad in listOf(
            period.replace("\"start\": \"2030-02-01\"", "\"start\": \"2030-02-04\""),
            period.replace("\"days\": \"both\"", "\"days\": \"thursday\""),
            period.replace("\"addedInApp\": true", "\"addedInApp\": \"yes\""),
            period.replace("\"key\": \"$OWN_KEY\"", "\"key\": \"2030-02-01|2030-02-03|both\""),
            period.replace("\"note\": \"\"", "\"note\": \"${"x".repeat(MAX_AWAY_NOTE_CODE_POINTS + 1)}\""),
        )) {
            assertThrows(bad, IllegalArgumentException::class.java) { JsonCodec.awayDates(good.replace("PERIOD", bad)) }
        }
        assertThrows(IllegalArgumentException::class.java) {
            JsonCodec.awayDates(good.replace("PERIOD", period).replace("\"noteMaxLength\": 200", "\"noteMaxLength\": 201"))
        }
        // The secretary's periods can't be removed here, so any key sent with one is dropped.
        val secretary = JsonCodec.awayDates(good.replace("PERIOD", period.replace("\"addedInApp\": true", "\"addedInApp\": false")))
        assertNull(secretary.periods.single().key)
    }

    @Test
    fun `a scheduler's phone gets open notices with the schedule, and a damaged list is left out`() {
        val notice = """
            {"id": "n-1", "kind": "midweek", "target": "meeting:a-1", "date": "2030-01-17", "participantId": "ada",
             "participantName": "Ada Example", "part": "Starting a conversation", "role": "Student", "reason": "Night shift",
             "sentAt": "2030-01-07T07:00:00Z"}
        """.trimIndent()
        fun schedule(notices: String?) = JsonCodec.schedule(
            """
            {"contractVersion": 2, "from": "2030-01-01", "to": "2030-01-31", "weeks": [], "serviceAssignments": [],
             "publicTalks": []${notices?.let { ", \"publisherNotices\": $it" } ?: ""}}
            """.trimIndent(),
        )
        assertNull(schedule(null).publisherNotices)
        assertEquals(
            listOf(
                PublisherNotice(
                    id = "n-1",
                    kind = "midweek",
                    target = "meeting:a-1",
                    date = "2030-01-17",
                    participantName = "Ada Example",
                    part = "Starting a conversation",
                    role = "Student",
                    reason = "Night shift",
                    sentAt = "2030-01-07T07:00:00Z",
                ),
            ),
            schedule("[$notice]").publisherNotices,
        )
        assertEquals(emptyList<PublisherNotice>(), schedule("[]").publisherNotices)
        // A kind of part or a target this app doesn't know is left out on its own.
        val hall = notice.replace("\"kind\": \"midweek\"", "\"kind\": \"hall\"").replace("\"id\": \"n-1\"", "\"id\": \"n-2\"")
        val unnamed = notice.replace("\"target\": \"meeting:a-1\"", "\"target\": \"hall:1\"").replace("\"id\": \"n-1\"", "\"id\": \"n-3\"")
        assertEquals(listOf("n-1"), schedule("[$hall, $notice, $unnamed]").publisherNotices?.map(PublisherNotice::id))
        // Only a list longer than the server can send hides them all.
        assertNull(schedule("[${List(501) { notice }.joinToString(",")}]").publisherNotices)
        assertEquals(
            "n-1",
            JsonCodec.publisherNoticesResponse("{\"publisherNotices\": [$notice]}").single().id,
        )
    }

    @Test
    fun `the publisher's notices come back after sending or withdrawing one`() {
        assertEquals(
            listOf(OwnNotice(id = "n-1", target = "service:v-1", date = "2030-01-15", seen = false, withdrawUntil = "2030-01-08")),
            JsonCodec.ownNotices(
                """{"notices": [{"id": "n-1", "target": "service:v-1", "date": "2030-01-15", "status": "sent", "sentAt": "2030-01-07T07:00:00Z", "withdrawUntil": "2030-01-08"}]}""",
            ),
        )
        assertEquals(emptyList<OwnNotice>(), JsonCodec.ownNotices("""{"notices": []}"""))
        // A notice the phone can't read is left out on its own.
        assertEquals(
            emptyList<OwnNotice>(),
            JsonCodec.ownNotices("""{"notices": [{"id": "n 1", "target": "service:v-1", "date": "2030-01-15", "status": "sent"}]}"""),
        )
    }

    @Test
    fun `a prayer at a livestream can be given back, and reaches whoever plans the talks`() {
        val fixture = JSONObject(Files.readString(repositoryFile("contracts/fixtures/mobile-livestream-weekend-v1.json")))
        val targets = fixture.getJSONArray("noticeTargets").let { list -> List(list.length(), list::getString) }
        assertTrue(targets.toString(), fixture.getJSONObject("ownPart").getString("id") in targets)

        val offered = targets.joinToString(",") { "\"$it\": {\"until\": \"2027-01-07\"}" }
        val own = requireNotNull(
            assignments("""{"today": "2027-01-04", "awayDates": true, "noticeMinDays": 3, "reasonMaxLength": 200, "noticeTargets": {$offered}, "notices": []}""").selfService,
        )
        assertEquals(targets.associateWith { "2027-01-07" }, own.noticeTargets)

        val sent = targets.mapIndexed { index, target ->
            """{"id": "n-$index", "kind": "public_talk", "target": "$target", "date": "2027-01-10", "participantName": "Adam Example", "part": "Special program", "role": "Opening prayer", "reason": ""}"""
        }
        val open = JsonCodec.publisherNoticesResponse("""{"publisherNotices": [${sent.joinToString(",")}]}""")
        assertEquals(targets, open.map(PublisherNotice::target))
        val requests = JsonCodec.publisherRequests(
            """{"contractVersion": 1, "kinds": ["public_talk"], "handledDays": 30, "publisherNotices": [${sent[0]}], "handledNotices": [${sent[1].dropLast(1)}, "handledAt": "2027-01-05T07:00:00Z"}]}""",
        )
        assertEquals(targets, requests.open.map(PublisherNotice::target) + requests.handled.map(HandledNotice::target))
    }

    private fun repositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }.map { it.resolve(relativePath) }.first(Files::exists)
    }

    @Test
    fun `only parts a notice can name are accepted as targets`() {
        for (valid in listOf("meeting:a-1", "support:s_1:midweek", "support:s1:weekend", "service:v1", "talk:t1:speaker", "talk:t1:chairman", "talk:t1:watchtower_reader", "talk:t1:opening_prayer", "talk:t1:closing_prayer", "talk:2030-01-20:watchtower_conductor")) {
            assertTrue(valid, NOTICE_TARGET_PATTERN.matches(valid))
        }
        for (invalid in listOf("meeting:a-1:midweek", "support:s1", "talk:t1", "talk:t1:host", "talk:t1:prayer", "meeting:t1:opening_prayer", "service:", "hall:1", "meeting:a b")) {
            assertFalse(invalid, NOTICE_TARGET_PATTERN.matches(invalid))
        }
    }
}
