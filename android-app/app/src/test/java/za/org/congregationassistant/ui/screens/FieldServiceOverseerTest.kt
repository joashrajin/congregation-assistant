package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.util.Locale
import java.time.LocalDate
import org.json.JSONArray
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AssignmentCategory
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.ui.FieldServiceMeetingDialog

/**
 * "Change overseer" and "Can't make it?" against contracts/fixtures/mobile-field-service-meetings-v1.json,
 * the file WordPress and the web app are tested with.
 */
class FieldServiceOverseerTest {
    private lateinit var originalLocale: Locale

    @Before
    fun englishDates() {
        originalLocale = Locale.getDefault()
        Locale.setDefault(Locale.UK)
    }

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private val fixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")),
    )
    private val wording = fixture.getJSONObject("wording").getJSONObject("changeOverseer")
    private val contract = fixture.getJSONObject("changeOverseer")
    private val bundle = JsonCodec.fieldServiceMeetingsBundle(fixture.getJSONObject("bundle").toString())
    private val saturday = bundle.meetings.first { it.key == "fsm-arr-sat-1|2027-01-16" }
    private val repeating = FieldServiceMeetingDialog.ChangeOverseer("fsm-arr-sat-1")

    private fun filled(key: String, name: String = "Alan Elder"): String =
        wording.getString(key).replace("{date}", friendlyDate(saturday.date)).replace("{name}", name)

    private fun fields(json: JSONObject): Map<String, Any?> = json.keys().asSequence().associateWith(json::get)

    @Test
    fun `every text is the one WordPress and the web app show`() {
        assertEquals(wording.getString("button"), CHANGE_OVERSEER_LABEL)
        assertEquals(wording.getString("title"), CHANGE_OVERSEER_LABEL)
        assertEquals(wording.getString("date"), OVERSEER_DATE_HEADING)
        assertEquals(wording.getString("overseer"), NEW_OVERSEER_HEADING)
        assertEquals(wording.getString("missing"), OVERSEER_MISSING_MESSAGE)
        assertEquals(wording.getString("noDates"), OVERSEER_NO_DATES_MESSAGE)
        assertEquals(wording.getString("explanation"), OVERSEER_ONE_DATE_LINE)
        assertEquals(wording.getString("explanationRotation"), OVERSEER_TURNS_LINE)
        assertEquals(wording.getString("explanationOneOff"), OVERSEER_ONE_OFF_LINE)
        assertEquals(fixture.getJSONObject("wording").getString("awayBadge"), CONDUCTOR_AWAY_BADGE)

        val nobody = saturday.copy(conductorParticipantId = null, conductorName = null)
        assertEquals(filled("choice"), overseerChoiceLine(saturday))
        assertEquals(filled("choiceAway"), overseerChoiceLine(saturday.copy(conductorAway = true)))
        assertEquals(filled("choiceNone"), overseerChoiceLine(nobody))
        assertEquals(filled("current"), overseerNowLine(saturday))
        assertEquals(filled("currentAway"), overseerNowLine(saturday.copy(conductorAway = true)))
        assertEquals(filled("currentNone"), overseerNowLine(nobody))
        assertEquals(filled("saved", "Carl Elder"), overseerSavedNotice("Carl Elder", saturday.date))
        assertEquals(16, wording.length())
    }

    @Test
    fun `only the conductor of one date is sent, so the order of the brothers is never touched`() {
        val request = contract.getJSONObject("request")
        val brother = request.getString("conductorParticipantId")
        val save = overseerSave(saturday.copy(date = request.getString("date")), brother)
        assertEquals(
            FieldServiceDateSave(arrangementId = "fsm-arr-sat-1", date = request.getString("date"), conductorParticipantId = Clearable(brother)),
            save,
        )
        // Word for word the body WordPress is tested with: no time, no place, and nothing of the repeating meeting.
        assertEquals(fields(request), JsonCodec.fieldServiceDateBody(save))

        val stored = contract.getJSONObject("requestStored")
        val changed = saturday.copy(overrideId = stored.getString("overrideId"), rowVersion = stored.getInt("rowVersion"))
        assertEquals(fields(stored), JsonCodec.fieldServiceDateBody(overseerSave(changed, brother)))
        assertEquals("Carl Elder takes the meeting on ${friendlyDate(changed.date)}.", bundle.overseerSavedNotice(changed, save))
    }

    @Test
    fun `the dates offered are the meeting's coming ones, never a cancelled one or Cart Witnessing`() {
        assertEquals(listOf(saturday.key), bundle.overseerDates(repeating).map { it.key })
        assertEquals(listOf("fsm-one-1"), bundle.overseerDates(FieldServiceMeetingDialog.ChangeOverseer(null, "fsm-one-1")).map { it.key })
        assertTrue(bundle.overseerDates(FieldServiceMeetingDialog.ChangeOverseer("fsm-arr-sat-1", "fsm-arr-sat-1|2027-01-23")).isEmpty())

        val next = saturday.copy(key = "fsm-arr-sat-1|2027-01-30", date = "2027-01-30")
        val cart = bundle.copy(meetings = listOf(saturday.copy(type = FieldServiceMeetingType.CART_WITNESSING), next))
        assertEquals(listOf(next.key), cart.overseerDates(repeating).map { it.key })
        // The whole congregation's meeting is changed only by an account that manages every group.
        val whole = bundle.copy(meetings = listOf(saturday.copy(groupId = 0)))
        assertTrue(whole.overseerDates(repeating).isEmpty())
        assertEquals(1, whole.copy(canManageAllGroups = true).overseerDates(repeating).size)
    }

    @Test
    fun `the dates start at the first one that has not started, unless the meeting is opened from its own date`() {
        val held = contract.getJSONObject("held")
        val listed = held.getJSONObject("started").let { started ->
            started.keys().asSequence().sorted().map { date ->
                val sent = JSONObject(fixture.getJSONObject("bundle").getJSONArray("meetings").getJSONObject(0).toString())
                    .put("key", "fsm-arr-sat-1|$date").put("date", date).put("started", started.getBoolean(date))
                sent
            }.toList()
        }
        val sent = JSONObject(fixture.getJSONObject("bundle").toString()).put("meetings", JSONArray(listed))
        val later = JsonCodec.fieldServiceMeetingsBundle(sent.toString())
        assertEquals(listOf(true, false), later.meetings.map { it.started })
        assertEquals(listOf(held.getString("firstOffered")), later.overseerDates(repeating).map { it.date })
        val thisMorning = later.meetings.first()
        assertEquals(listOf(thisMorning), later.overseerDates(FieldServiceMeetingDialog.ChangeOverseer("fsm-arr-sat-1", thisMorning.key)))
        // An older plugin does not say it, and every date is offered.
        listed.forEach { it.remove("started") }
        val older = JsonCodec.fieldServiceMeetingsBundle(sent.put("meetings", JSONArray(listed)).toString())
        assertEquals(2, older.overseerDates(repeating).size)
    }

    @Test
    fun `a request opens Change overseer on its own date, and nothing when that date is gone`() {
        assertEquals(
            FieldServiceMeetingDialog.ChangeOverseer("fsm-arr-sat-1", saturday.key),
            bundle.overseerDialogFor("fsm:fsm-arr-sat-1:2027-01-16"),
        )
        assertEquals(FieldServiceMeetingDialog.ChangeOverseer(null, "fsm-one-1"), bundle.overseerDialogFor("fsm:fsm-one-1:2027-01-19"))
        // Cancelled, moved to another day, past the six weeks, or a part of the schedule.
        listOf("fsm:fsm-arr-sat-1:2027-01-23", "fsm:fsm-one-1:2027-01-20", "fsm:fsm-arr-sat-1:2027-06-05", "meeting:a-1")
            .forEach { assertNull(it, bundle.overseerDialogFor(it)) }
        assertEquals(OVERSEER_NOTICE_CANCELLED, bundle.overseerNoticeProblem("fsm:fsm-arr-sat-1:2027-01-23"))
        assertEquals(OVERSEER_NOTICE_UNAVAILABLE, bundle.overseerNoticeProblem("fsm:fsm-arr-sat-1:2027-06-05"))
        assertNull(bundle.overseerNoticeProblem("fsm:fsm-arr-sat-1:2027-01-16"))
        val startedBundle = bundle.copy(meetings = listOf(saturday.copy(started = true)))
        assertNull(startedBundle.overseerDialogFor("fsm:fsm-arr-sat-1:2027-01-16"))
        assertEquals(OVERSEER_NOTICE_STARTED, startedBundle.overseerNoticeProblem("fsm:fsm-arr-sat-1:2027-01-16"))
    }

    @Test
    fun `candidate awayDates are parsed when present and default to empty when absent`() {
        val raw = JSONObject(fixture.getJSONObject("bundle").toString())
        raw.getJSONArray("candidates").getJSONObject(0).put("awayDates", JSONArray(listOf("2027-01-16", "invalid-date")))
        raw.getJSONArray("candidates").getJSONObject(1).remove("awayDates")
        val parsed = JsonCodec.fieldServiceMeetingsBundle(raw.toString())
        assertEquals(setOf("2027-01-16"), parsed.candidates[0].awayDates)
        assertEquals(emptySet<String>(), parsed.candidates[1].awayDates)
    }

    @Test
    fun `an away conductor is said whether he takes turns or not`() {
        val away = saturday.copy(conductorAway = true)
        assertEquals("Conducted by Alan Elder, who is away", meetingConductorLine(away))
        assertEquals("Alan Elder’s turn, but he is away", meetingConductorLine(away.copy(conductorFromRotation = true)))
    }

    @Test
    fun `the brother who conducts a meeting can say he can't make it, and nobody else can`() {
        val cannot = fixture.getJSONObject("cannotMakeIt")
        val target = cannot.getJSONObject("request").getString("target")
        val meetings = JsonCodec.ownAssignments(
            JSONObject()
                .put("from", "2027-01-09")
                .put("to", "2027-04-30")
                .put("assignments", JSONArray())
                .put("fieldServiceMeetings", fixture.getJSONObject("assignmentsYouConduct").getJSONArray("fieldServiceMeetings"))
                .put(
                    "selfService",
                    JSONObject()
                        .put("today", "2027-01-11")
                        .put("awayDates", true)
                        .put("noticeMinDays", 3)
                        .put("reasonMaxLength", 200)
                        .put("noticeTargets", cannot.getJSONObject("noticeTargets"))
                        .put("notices", JSONArray()),
                )
                .toString(),
        )
        assertEquals(mapOf(target to "2027-01-13"), meetings.selfService?.noticeTargets)
        val (own, _, cancelled, others) = meetings.fieldServiceMeetings
        assertEquals(target, own.noticeTarget)
        assertNull(cancelled.noticeTarget)
        assertNull(others.asNoticePart())

        val today = LocalDate.parse("2027-01-11")
        val comingUp = comingUpItems(today, overview = null, fieldServiceMeetings = overviewFieldServiceMeetings(meetings, today))
        val part = ownMeetingNoticePart(comingUp, target)!!
        // Named as WordPress names it to those who get the notice.
        assertEquals(cannot.getJSONObject("publisherNotice").getString("part"), part.title)
        assertEquals("2027-01-16", part.date.toString())
        assertEquals("Field service meeting — Group 1, 08:30 on Saturday 16 January.", noticePartSentence(part))
        assertEquals("the coordinator, the secretary and the service overseer", noticeSchedulers(part.category))
        assertEquals("Can’t make it?", noticeAskLabel(part))
        assertEquals("Can’t do this part?", noticeAskLabel(part.copy(stableId = "service:a-1", category = AssignmentCategory.SERVICE)))
        assertNull(cancelled.asNoticePart())
        assertNull(own.copy(cancelled = true).asNoticePart())
        assertNull(ownMeetingNoticePart(comingUp, "fsm:other:2027-01-16"))

        assertEquals("Field service meeting", publisherNoticeKindLabel("field_service", ScheduleTerminology()))
        assertEquals("Field service", publisherNoticeKindLabel("service", ScheduleTerminology()))
        assertFalse(saturday.copy(status = FieldServiceMeetingStatus.CANCELLED).canChangeOverseer)
    }
}
