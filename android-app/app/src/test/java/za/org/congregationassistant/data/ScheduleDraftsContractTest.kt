package za.org.congregationassistant.data

import java.net.URI
import java.time.LocalDate
import java.time.YearMonth
import kotlinx.coroutines.runBlocking
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.ui.DRAFT_LABEL
import za.org.congregationassistant.ui.NOT_PUBLISHED_TEXT
import za.org.congregationassistant.ui.PublishDraftFailure
import za.org.congregationassistant.ui.SCHEDULE_DRAFT_INBOX_KIND
import za.org.congregationassistant.ui.publishDraftFailure
import za.org.congregationassistant.ui.publishScope
import za.org.congregationassistant.ui.scheduleName

/**
 * Schedules that stay a draft until they are published, against
 * contracts/fixtures/mobile-schedule-drafts-v1.json.
 */
class ScheduleDraftsContractTest {
    private val harness = MeetingsContractHarness("contracts/fixtures/mobile-schedule-drafts-v1.json")
    private val fixture = harness.fixture
    private val january = YearMonth.of(2030, 1)
    private val february = YearMonth.of(2030, 2)

    /** What a publisher's phone gets, with the fixture's months and what [change] makes of it. */
    private fun publisherSchedule(change: JSONObject.() -> Unit = {}): Schedule =
        JsonCodec.schedule(scheduleJson().apply(change).toString())

    private fun scheduleJson(): JSONObject =
        JSONObject(participantSchedule.toString()).put("unpublishedMonths", fixture.getJSONObject("unpublishedMonths"))

    /** The participant fixture's one talk with the fields of [name], one of this fixture's talks. */
    private fun talkLike(name: String): JSONArray {
        val talk = JSONObject(participantSchedule.getJSONArray("publicTalks").getJSONObject(0).toString())
        val fields = fixture.getJSONObject(name)
        fields.keys().asSequence().filterNot { it == "_comment" }.forEach { talk.put(it, fields.get(it)) }
        return JSONArray().put(talk)
    }

    @Test
    fun `every schedule request says that this app knows drafts`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, scheduleJson().toString()) }
        client.schedule("2030-01-01", "2030-01-31")

        val asked = URI(harness.url("schedule")).query.split('&').toSet()
        assertTrue("drafts=1" in asked)
        assertEquals(asked, URI(requests.single().url).query.split('&').toSet())
    }

    @Test
    fun `the months that are not published are read, and what this app does not know breaks nothing`() {
        val schedule = publisherSchedule()
        assertEquals(
            mapOf(
                DraftKind.MIDWEEK to setOf(february),
                DraftKind.SUPPORT to setOf(january, february),
                DraftKind.PUBLIC_TALKS to setOf(february),
            ),
            schedule.unpublishedMonths,
        )
        assertNull(schedule.drafts)
        assertTrue(schedule.hidesNames(DraftKind.SUPPORT, january))
        assertFalse(schedule.hidesNames(DraftKind.MIDWEEK, january))
        assertFalse(schedule.hidesNames(DraftKind.SERVICE, february))

        val odd = publisherSchedule {
            put(
                "unpublishedMonths",
                JSONObject().put("midweek", JSONArray(listOf("2030-13", 5, JSONObject.NULL, "2030-02"))).put("hall", JSONArray(listOf("2030-02"))).put("service", "2030-02"),
            )
        }
        assertEquals(mapOf(DraftKind.MIDWEEK to setOf(february)), odd.unpublishedMonths)
        assertEquals(emptyMap<DraftKind, Set<YearMonth>>(), publisherSchedule { put("unpublishedMonths", JSONArray()) }.unpublishedMonths)
    }

    @Test
    fun `a schedule of an older plugin, or a copy saved from one, has no drafts and hides nothing`() {
        val older = publisherSchedule { remove("unpublishedMonths") }
        assertEquals(emptyMap<DraftKind, Set<YearMonth>>(), older.unpublishedMonths)
        assertNull(older.drafts)
        assertTrue(older.publicTalks.all { it.draftRoles.isEmpty() && it.notPublished.isEmpty() })
        assertTrue(DraftKind.entries.none { older.hidesNames(it, january) })
    }

    @Test
    fun `whoever plans a schedule gets a summary of each month and the names marked`() {
        val schedule = publisherSchedule {
            put("drafts", fixture.getJSONArray("drafts"))
            put("publicTalks", talkLike("plannerTalk"))
            val part = getJSONArray("weeks").getJSONObject(0).getJSONArray("parts").getJSONObject(0)
            val marked = fixture.getJSONObject("plannerMidweekAssignment")
            part.put("assignments", JSONArray().put(marked)).getJSONArray("assignmentSlots").getJSONObject(0).put("assignment", marked)
        }
        assertEquals(
            listOf(
                ScheduleDraft(DraftKind.MIDWEEK, january, published = true, waiting = 1, people = 1, firstDate = LocalDate.of(2030, 1, 24), daysLeft = 15, urgent = false),
                ScheduleDraft(DraftKind.SUPPORT, january, published = false, waiting = 2, people = 2, firstDate = LocalDate.of(2030, 1, 10), daysLeft = 1, urgent = true),
                ScheduleDraft(DraftKind.SERVICE, january, published = true, waiting = 0, people = 0, firstDate = null, daysLeft = null, urgent = false),
                ScheduleDraft(DraftKind.PUBLIC_TALKS, february, published = false, waiting = 3, people = 3, firstDate = LocalDate.of(2030, 2, 9), daysLeft = 31, urgent = false),
            ),
            schedule.drafts,
        )
        val chairman = schedule.weeks.single().parts.first().assignmentSlots.first().assignment
        assertEquals("Alex Example", chairman?.displayName)
        assertEquals(true, chairman?.draft)
        // Those that are published carry no mark.
        assertFalse(schedule.weeks.single().supportAssignments.any(SupportAssignment::draft))
        assertFalse(schedule.serviceAssignments.any(ServiceAssignment::draft))
        val talk = schedule.publicTalks.single()
        assertEquals("Sam Example", talk.speakerName)
        assertEquals(setOf(DraftTalkRole.SPEAKER), talk.draftRoles)
        assertEquals(emptySet<DraftTalkRole>(), talk.notPublished)
        // For whoever plans, an empty place is not assigned.
        assertTrue(DraftKind.entries.none { schedule.hidesNames(it, february) })
    }

    @Test
    fun `a summary of a schedule this app does not know is left out, and the others stay`() {
        val drafts = JSONArray(fixture.getJSONArray("drafts").toString())
            .put(JSONObject(fixture.getJSONArray("drafts").getJSONObject(0).toString()).put("kind", "hall"))
            .put(JSONObject().put("kind", "midweek"))
            .put("midweek")
        assertEquals(4, publisherSchedule { put("drafts", drafts) }.drafts?.size)
        // Nobody's schedule: this account still plans one.
        assertEquals(emptyList<ScheduleDraft>(), publisherSchedule { put("drafts", JSONArray()) }.drafts)
    }

    @Test
    fun `everyone else is told which places of a talk are not published`() {
        val talk = publisherSchedule { put("publicTalks", talkLike("publisherTalk")) }.publicTalks.single()
        assertEquals("", talk.speakerName)
        assertEquals("Alex Example", talk.chairmanName)
        assertEquals(setOf(DraftTalkRole.SPEAKER), talk.notPublished)
        assertEquals(emptySet<DraftTalkRole>(), talk.draftRoles)

        // In a month that is not published every empty place of a talk is one; a role of a newer plugin is left out.
        val later = publisherSchedule {
            put("publicTalks", talkLike("publisherTalk"))
            getJSONArray("publicTalks").getJSONObject(0)
                .put("date", "2030-02-09")
                .put("watchtowerReaderName", JSONObject.NULL)
                .put("draftRoles", JSONArray(listOf("host", "microphones")))
        }.publicTalks.single()
        assertEquals(setOf(DraftTalkRole.SPEAKER, DraftTalkRole.WATCHTOWER_READER, DraftTalkRole.HOST), later.notPublished)
    }

    @Test
    fun `each thing belongs to the month it is published with`() {
        // Friday 1 February is in the week of Monday 28 January.
        assertEquals(january, draftMonthOf(LocalDate.of(2030, 2, 1)))
        val schedule = publisherSchedule()
        assertEquals(january, schedule.weeks.single().draftMonth)
        assertEquals(january, schedule.weeks.single().copy(scheduleMonth = null).draftMonth)
        val service = schedule.serviceAssignments.first().copy(date = "2030-02-02", ownerMonth = null)
        assertEquals(january, service.draftMonth)
        assertEquals(february, service.copy(kind = "first_week_afternoon_lead").draftMonth)
        assertEquals(february, service.copy(ownerMonth = "2030-02").draftMonth)
        assertEquals(january, schedule.publicTalks.single().copy(date = "2030-02-03").draftMonth)
    }

    @Test
    fun `the names of a month are read as they are shown before anything is published`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val client = harness.client(requests) { MobileHttpResponse(200, fixture.getJSONObject("detail").toString()) }
        val detail = client.scheduleDraft(DraftKind.SUPPORT, january)

        val request = requests.single()
        assertEquals(harness.route("drafts").getString("method"), request.method)
        assertEquals("${harness.url("drafts")}?kind=support&month=2030-01", request.url)
        assertEquals(2, detail.draft.waiting)
        assertFalse(detail.archived)
        assertEquals(fixture.getJSONObject("detail").getString("stateToken"), detail.stateToken)
        assertEquals(listOf("Jordan Example", "Robin Example"), detail.picks.map(ScheduleDraftPick::name))
        assertEquals(listOf(null, DraftProblem.AWAY), detail.picks.map(ScheduleDraftPick::problem))
        assertTrue(detail.picks.all(ScheduleDraftPick::held))
        // Who has no app gets no notice, and is marked.
        assertEquals(1, detail.withoutApp)
        assertEquals(listOf(false, true), detail.picks.map(ScheduleDraftPick::noApp))
    }

    @Test
    fun `a visiting speaker, a cancelled meeting and a problem of a newer plugin are read too`() {
        val talks = JSONObject(fixture.getJSONObject("detail").toString()).put("kind", "publicTalks").put("picks", fixture.getJSONArray("talkPicks"))
        assertEquals("No. 12 — Example title", JsonCodec.scheduleDraftDetail(talks.toString()).picks.single().context)
        talks.getJSONArray("picks").getJSONObject(0).put("held", false).put("name", "").put("problem", "on_loan")
        val pick = JsonCodec.scheduleDraftDetail(talks.toString()).picks.single()
        assertFalse(pick.held)
        assertEquals("", pick.name)
        assertNull(pick.problem)
        // Without the token nothing could be published, so such an answer is no draft.
        assertThrows(Exception::class.java) { JsonCodec.scheduleDraftDetail(talks.put("stateToken", JSONObject.NULL).toString()) }
    }

    @Test
    fun `publishing sends the token of what was shown`() = runBlocking {
        val requests = mutableListOf<MobileHttpRequest>()
        val publish = fixture.getJSONObject("publish")
        val client = harness.client(requests) { MobileHttpResponse(200, publish.getJSONObject("response").toString()) }
        val answer = client.publishScheduleDraft(DraftKind.SUPPORT, january, fixture.getJSONObject("detail").getString("stateToken"))

        harness.assertWrite(requests.single(), "publish", publish.getJSONObject("request"))
        assertEquals(1, answer.told)
        assertEquals(1, answer.detail.withoutApp)
        assertEquals(
            listOf(
                OfflineFollowUpPick(
                    date = LocalDate.of(2030, 1, 17),
                    participantId = "participant-away",
                    name = "Robin Example",
                    label = "Welcome attendant",
                    context = "",
                ),
            ),
            answer.detail.offlineFollowUp,
        )
        assertTrue(answer.detail.draft.published)
        assertEquals(emptyList<ScheduleDraftPick>(), answer.detail.picks)
    }

    @Test
    fun `WordPress's no says what to do next`() = runBlocking {
        suspend fun refusal(status: Int, code: String): ApiException {
            val client = harness.client(mutableListOf()) {
                MobileHttpResponse(status, JSONObject().put("code", code).put("message", "Why not.").toString())
            }
            return runCatching { client.publishScheduleDraft(DraftKind.SUPPORT, january, "a".repeat(64)) }.exceptionOrNull() as ApiException
        }
        assertEquals(PublishDraftFailure.CHANGED, publishDraftFailure(refusal(409, "clm_draft_changed")))
        assertEquals(PublishDraftFailure.PUBLISHED_ALREADY, publishDraftFailure(refusal(409, "clm_nothing_to_publish")))
        val archived = refusal(409, "clm_month_archived")
        assertEquals(PublishDraftFailure.REFUSED, publishDraftFailure(archived))
        assertEquals("Why not.", archived.userMessage)
        assertEquals(PublishDraftFailure.UNCERTAIN, publishDraftFailure(refusal(500, "internal_server_error")))
    }

    @Test
    fun `the words and the scopes are the fixture's`() {
        val words = fixture.getJSONObject("words")
        assertEquals(words.getString("badge"), DRAFT_LABEL)
        assertEquals(words.getString("emptyUnpublished"), NOT_PUBLISHED_TEXT)
        val names = words.getJSONObject("names")
        assertEquals(names.keys().asSequence().toSet(), DraftKind.entries.map(DraftKind::wire).toSet())
        val scopes = harness.route("publish").getJSONObject("scopes")
        DraftKind.entries.forEach { kind ->
            assertEquals(names.getString(kind.wire), kind.scheduleName)
            assertEquals(scopes.getString(kind.wire), kind.publishScope)
        }
    }

    @Test
    fun `the reminder of a month that waits is an Inbox item with its date`() {
        val item = JSONObject(fixture.getJSONObject("inbox").toString()).put("createdAt", "2030-01-01 08:00:00").put("readAt", JSONObject.NULL)
        item.remove("_comment")
        val feed = JsonCodec.inboxFeed(
            JSONObject().put("items", JSONArray().put(item)).put("unreadCount", 1).put("version", "0123456789abcdef").toString(),
        )
        assertEquals(SCHEDULE_DRAFT_INBOX_KIND, feed.items.single().kind)
        assertEquals("2030-01-15", feed.items.single().occurrenceDate)
    }

    @Test
    fun `WordPress says itself when it has no next talk to tell of`() {
        val answer = JSONObject()
            .put("contractVersion", 2).put("from", "2030-01-01").put("to", "2030-01-31")
            .put("assignments", JSONArray())
        assertFalse(JsonCodec.ownAssignments(answer.toString()).noNextPublicTalk)
        assertTrue(JsonCodec.ownAssignments(answer.put("nextPublicTalk", JSONObject.NULL).toString()).noNextPublicTalk)
        assertFalse(JsonCodec.ownAssignments(answer.put("nextPublicTalk", JSONObject().put("id", "talk-1")).toString()).noNextPublicTalk)
    }

    private companion object {
        val participantSchedule = MeetingsContractHarness("contracts/fixtures/mobile-schedule-participant-v1.json").fixture
    }
}
