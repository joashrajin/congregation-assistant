package za.org.congregationassistant.ui.screens

import androidx.compose.ui.unit.dp
import java.time.LocalDate
import java.util.Locale
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import za.org.congregationassistant.data.AssignmentCategory
import za.org.congregationassistant.data.AssignmentOccurrence
import za.org.congregationassistant.data.AwayClash
import za.org.congregationassistant.data.AwayDates
import za.org.congregationassistant.data.AwayPeriod
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnNotice
import za.org.congregationassistant.data.ScheduleTerminology
import za.org.congregationassistant.data.afterNoticeRefused
import za.org.congregationassistant.data.afterNoticeSent
import za.org.congregationassistant.ui.AwayDatesUiState
import za.org.congregationassistant.ui.awayClashesAfterChange
import za.org.congregationassistant.ui.changing
import za.org.congregationassistant.ui.withDates

class AwayDatesAndNoticesTest {
    private lateinit var originalLocale: Locale

    @Before
    fun englishDates() {
        originalLocale = Locale.getDefault()
        Locale.setDefault(Locale.UK)
    }

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private val dates = AwayDates(
        today = "2030-01-07",
        periods = emptyList(),
        canAdd = true,
        maxLengthDays = 366,
        latestStart = "2032-01-07",
        noteMaxLength = 200,
    )

    private fun problem(
        start: String?,
        end: String?,
        days: String = "both",
        note: String = "",
        from: AwayDates = dates,
    ) = awayDateFormProblem(start?.let(LocalDate::parse), end?.let(LocalDate::parse), days, note, from)

    @Test
    fun `the form refuses what WordPress would refuse and nothing more`() {
        assertNull(problem("2030-01-07", "2030-01-07"))
        // A whole year (366 days) is the longest.
        assertNull(problem("2030-01-07", "2031-01-07"))
        assertNull(problem("2032-01-07", "2032-01-08", "weekend", "x".repeat(200)))
        assertEquals("Choose the first day you’ll be away.", problem(null, "2030-01-08"))
        assertEquals("Choose the last day you’ll be away.", problem("2030-01-08", null))
        assertEquals("Away dates can’t start in the past.", problem("2030-01-06", "2030-01-08"))
        assertEquals("Away dates in the app can start at most two years ahead.", problem("2032-01-08", "2032-01-09"))
        assertEquals("The last day can’t be before the first day.", problem("2030-01-09", "2030-01-08"))
        assertTrue(problem("2030-01-07", "2031-01-08")!!.startsWith("Away dates in the app can cover at most a year."))
        assertEquals("Choose which meetings you’ll miss.", problem("2030-01-08", "2030-01-09", "thursday"))
        assertEquals("The note can be at most 200 characters.", problem("2030-01-08", "2030-01-09", "both", "x".repeat(201)))
        // Emoji count once, as WordPress counts characters.
        assertNull(problem("2030-01-08", "2030-01-09", "both", "🙂".repeat(200)))
        assertEquals(
            "You have too many away dates saved. Ask the secretary to remove old ones.",
            problem("2030-01-08", "2030-01-09", from = dates.copy(canAdd = false)),
        )
    }

    @Test
    fun `away dates read as a range in the congregation's own meeting names`() {
        assertEquals("Mon 7 Jan 2030", awayRangeLabel("2030-01-07", "2030-01-07"))
        assertEquals("Mon 7 Jan – Sun 13 Jan 2030", awayRangeLabel("2030-01-07", "2030-01-13"))
        assertEquals("Tue 31 Dec 2030 – Thu 2 Jan 2031", awayRangeLabel("2030-12-31", "2031-01-02"))
        val terminology = ScheduleTerminology(midweekMeetingLabel = "Thursday meeting", weekendMeetingLabel = "Sunday meeting")
        assertEquals("Both meetings", awayDaysLabel("both", terminology))
        assertEquals("Thursday meeting only", awayDaysLabel("midweek", terminology))
        assertEquals("Sunday meeting only", awayDaysLabel("weekend", terminology))
    }

    @Test
    fun `a notice is possible until its last day, more than two days before the part`() {
        val until = LocalDate.parse("2030-01-07")
        assertTrue(noticeStillPossible(until, LocalDate.parse("2030-01-06")))
        assertTrue(noticeStillPossible(until, until))
        assertFalse(noticeStillPossible(until, LocalDate.parse("2030-01-08")))
    }

    @Test
    fun `a notice can be taken back until a week before the part, as WordPress counts it`() {
        val notice = OwnNotice(id = "n-1", target = "talk:t-1:chairman", date = "2030-01-20", seen = false)
        assertEquals(LocalDate.parse("2030-01-13"), noticeTakeBackUntil(notice))
        assertTrue(noticeCanBeTakenBack(notice, LocalDate.parse("2030-01-07")))
        // Exactly 7 days away it still can; 6 days away it can't.
        assertTrue(noticeCanBeTakenBack(notice, LocalDate.parse("2030-01-13")))
        assertFalse(noticeCanBeTakenBack(notice, LocalDate.parse("2030-01-14")))
        assertFalse(noticeCanBeTakenBack(notice, LocalDate.parse("2030-01-20")))
        // Once someone who schedules it has seen it, or without the congregation's date, it can't.
        assertFalse(noticeCanBeTakenBack(notice.copy(seen = true), LocalDate.parse("2030-01-07")))
        assertFalse(noticeCanBeTakenBack(notice, null))

        // WordPress's own last day wins over the app's count.
        val counted = notice.copy(withdrawUntil = "2030-01-10")
        assertEquals(LocalDate.parse("2030-01-10"), noticeTakeBackUntil(counted))
        assertTrue(noticeCanBeTakenBack(counted, LocalDate.parse("2030-01-10")))
        assertFalse(noticeCanBeTakenBack(counted, LocalDate.parse("2030-01-11")))
        // A last day the app can't read leaves its own count; a part's date it can't read, no way back.
        assertEquals(LocalDate.parse("2030-01-13"), noticeTakeBackUntil(notice.copy(withdrawUntil = "Monday")))
        assertNull(noticeTakeBackUntil(notice.copy(date = "Sunday")))
        assertFalse(noticeCanBeTakenBack(notice.copy(date = "Sunday"), LocalDate.parse("2030-01-07")))
    }

    @Test
    fun `the card and the send dialog say until when a notice can be taken back`() {
        val notice = OwnNotice(id = "n-1", target = "service:v-1", date = "2030-01-20", seen = false)
        val sent = "You said you can’t do this part. Those who schedule it can see that; " +
            "it stays yours until they give it to someone else."
        assertEquals(
            "$sent You can take it back here until Sunday, 13 January 2030.",
            openNoticeText(notice, AssignmentCategory.SERVICE, LocalDate.parse("2030-01-13")),
        )
        assertEquals(
            "$sent It’s less than a week away now. If you can do it after all, please tell whoever schedules it " +
                "(usually the coordinator, the secretary and the service overseer) directly.",
            openNoticeText(notice, AssignmentCategory.SERVICE, LocalDate.parse("2030-01-14")),
        )
        // Without the congregation's date the card doesn't guess how close the part is.
        assertEquals(sent, openNoticeText(notice, AssignmentCategory.SERVICE, null))
        assertEquals(
            "$sent You can take it back here until Thursday, 10 January 2030.",
            openNoticeText(notice.copy(withdrawUntil = "2030-01-10"), AssignmentCategory.SERVICE, LocalDate.parse("2030-01-07")),
        )

        // Sending: a part at least a week away can be taken back; a closer one only before it's sent.
        val part = LocalDate.parse("2030-01-20")
        assertEquals("You can take it back in the app until Sunday, 13 January 2030.", noticeTakeBackHint(part, LocalDate.parse("2030-01-13")))
        assertEquals(
            "It’s less than a week away, so once it’s sent you can’t take it back in the app.",
            noticeTakeBackHint(part, LocalDate.parse("2030-01-14")),
        )
        assertEquals(
            "It’s less than a week away, so once it’s sent you can’t take it back in the app.",
            noticeTakeBackHint(part, LocalDate.parse("2030-01-17")),
        )
    }

    @Test
    fun `each kind of part names everyone who usually schedules it`() {
        // WordPress shows the notice and its reason to every role that schedules the kind of part.
        assertEquals("the coordinator and the secretary", noticeSchedulers(AssignmentCategory.MIDWEEK))
        assertEquals("the coordinator", noticeSchedulers(AssignmentCategory.SUPPORT))
        assertEquals(
            "the coordinator, the secretary and the service overseer",
            noticeSchedulers(AssignmentCategory.SERVICE),
        )
        assertEquals("the coordinator and the public talk coordinator", noticeSchedulers(AssignmentCategory.PUBLIC_TALK))
        val terminology = ScheduleTerminology(weekendMeetingLabel = "Sunday meeting", publicTalkLabel = "Public talk")
        assertEquals("Sunday meeting — Public talk", publisherNoticeKindLabel("public_talk", terminology))
        assertEquals("Support team", publisherNoticeKindLabel("support", terminology))
    }

    @Test
    fun `the notice a part needs is worded from WordPress's minimum`() {
        assertEquals("more than 2 days’ notice", noticeLeadTime(3))
        assertEquals("more than 1 day’s notice", noticeLeadTime(2))
        assertEquals("more than 6 days’ notice", noticeLeadTime(7))
        assertEquals("notice before the day", noticeLeadTime(1))
    }

    @Test
    fun `withdrawing a notice names the part and date in plain language`() {
        val part = AssignmentOccurrence(
            stableId = "midweek:w-1:p-1:student",
            date = LocalDate.parse("2030-01-09"),
            category = AssignmentCategory.MIDWEEK,
            categoryLabel = "Midweek",
            title = "Bible Reading",
            roleLabel = "Student",
        )
        assertEquals(
            "Tell the scheduler you can do Bible Reading on Wednesday 9 January after all?",
            withdrawNoticeConfirmMessage(part),
        )
        val meeting = OwnFieldServiceMeeting(
            key = "arr-sat|2030-01-19",
            date = "2030-01-19",
            cancelled = false,
            groupName = "Group 2",
            startTime = "08:30",
            locationLabel = "Kingdom Hall",
            conductorName = "Alan Elder",
            zoomUrl = null,
            locationNotes = null,
            youConduct = true,
            noticeTarget = "fsm:arr-sat:2030-01-19",
        ).asNoticePart()!!
        assertEquals(
            "Tell the scheduler you can do Field service meeting — Group 2, 08:30 on Saturday 19 January after all?",
            withdrawNoticeConfirmMessage(meeting),
        )
    }

    @Test
    fun `away dates JSON decodes additive clashes and stays backward compatible when clashes is absent`() {
        val withoutClashes = JsonCodec.awayDates(
            """
            {
              "today": "2030-01-07",
              "periods": [],
              "canAdd": true,
              "maxLengthDays": 366,
              "latestStart": "2032-01-07",
              "noteMaxLength": 200
            }
            """.trimIndent(),
        )
        assertEquals(emptyList<AwayClash>(), withoutClashes.clashes)

        val withClashes = JsonCodec.awayDates(
            """
            {
              "today": "2030-01-07",
              "periods": [
                {
                  "key": "${"a".repeat(64)}",
                  "start": "2030-01-08",
                  "end": "2030-01-14",
                  "days": "both",
                  "note": "Trip",
                  "addedInApp": true
                }
              ],
              "canAdd": true,
              "maxLengthDays": 366,
              "latestStart": "2032-01-07",
              "noteMaxLength": 200,
              "clashes": [
                {
                  "date": "2030-01-10",
                  "label": "Starting a conversation",
                  "noticeTarget": "meeting:a-1",
                  "canNotify": true,
                  "alreadyNotified": false,
                  "isHospitalityHost": false
                },
                {
                  "date": "2030-01-13",
                  "label": "Hospitality host",
                  "noticeTarget": null,
                  "canNotify": false,
                  "alreadyNotified": false,
                  "isHospitalityHost": true
                }
              ]
            }
            """.trimIndent(),
        )
        assertEquals(1, withClashes.periods.size)
        assertEquals(
            listOf(
                AwayClash(
                    date = "2030-01-10",
                    label = "Starting a conversation",
                    noticeTarget = "meeting:a-1",
                    canNotify = true,
                    alreadyNotified = false,
                    isHospitalityHost = false,
                ),
                AwayClash(
                    date = "2030-01-13",
                    label = "Hospitality host",
                    noticeTarget = null,
                    canNotify = false,
                    alreadyNotified = false,
                    isHospitalityHost = true,
                ),
            ),
            withClashes.clashes,
        )
    }

    @Test
    fun `away clash maps to an AssignmentOccurrence for the notice dialog and matches web wording`() {
        val terminology = ScheduleTerminology(midweekMeetingLabel = "Midweek meeting", weekendMeetingLabel = "Weekend meeting")
        val talkClash = AwayClash(
            date = "2030-01-13",
            label = "Chairman",
            noticeTarget = "talk:t-1:chairman",
            canNotify = true,
            alreadyNotified = false,
            isHospitalityHost = false,
        )
        val occurrence = awayClashOccurrence(talkClash, terminology)!!
        assertEquals("talk:t-1:chairman", occurrence.stableId)
        assertEquals(LocalDate.parse("2030-01-13"), occurrence.date)
        assertEquals(AssignmentCategory.PUBLIC_TALK, occurrence.category)
        assertEquals("Chairman", occurrence.title)

        val hospitality = AwayClash(
            date = "2030-01-13",
            label = "Hospitality host",
            noticeTarget = null,
            canNotify = false,
            alreadyNotified = false,
            isHospitalityHost = true,
        )
        assertNull(awayClashOccurrence(hospitality, terminology))

        assertEquals(
            "Add the days you’ll be away so planners avoid giving you new parts then. " +
                "Any parts you already have stay yours until a planner replaces you.",
            AWAY_DATES_INTRO_TEXT,
        )
        assertEquals("Away dates saved.", AWAY_DATES_SAVED_TEXT)
        assertEquals("Parts already assigned on these dates", AWAY_CLASH_TITLE)
        assertEquals(
            "You still have these parts on your away dates until a planner replaces you. " +
                "Saving your dates does not tell the planner. " +
                "For each part you can’t do, tap “Can’t do this part?”.",
            awayClashMessage(listOf(hospitality, talkClash), canAsk = true),
        )
        // Nothing to tap: only what the person has to know.
        listOf(
            awayClashMessage(listOf(hospitality), canAsk = true),
            awayClashMessage(listOf(talkClash.copy(canNotify = false, alreadyNotified = true)), canAsk = true),
            awayClashMessage(listOf(talkClash), canAsk = false),
        ).forEach { assertEquals(AWAY_CLASH_BODY, it) }
        assertEquals(
            "This part is too soon to tell them in the app. Tell whoever schedules it directly.",
            AWAY_CLASH_TOO_SOON_TEXT,
        )
        // Several parts can have the button, so TalkBack says which one it is for.
        assertEquals("Can’t do this part? Chairman, Sun 13 Jan 2030", awayClashButtonLabel(talkClash))
        assertEquals(
            "If you can’t host the visiting speaker, withdraw your hospitality on that talk.",
            AWAY_CLASH_HOSPITALITY_TEXT,
        )
        assertEquals("Notice already sent.", AWAY_CLASH_ALREADY_NOTIFIED_TEXT)
        assertEquals("Can’t do this part?", AWAY_CLASH_CANT_DO_LABEL)
    }

    private fun clashesFrom(clashes: String): List<AwayClash> = JsonCodec.awayDates(
        """
        {
          "today": "2030-01-07",
          "periods": [],
          "canAdd": true,
          "maxLengthDays": 366,
          "latestStart": "2032-01-07",
          "noteMaxLength": 200,
          "clashes": $clashes
        }
        """.trimIndent(),
    ).clashes

    @Test
    fun `a clash that cannot be read never makes a save look failed`() {
        val long = "x".repeat(450)
        assertEquals(
            listOf(
                AwayClash(date = "2030-01-10", label = long, noticeTarget = "meeting:a-1", canNotify = true),
                AwayClash(date = "2030-01-11", label = "x".repeat(500)),
            ),
            clashesFrom(
                """
                [
                  {"date": "2030-01-10", "label": "$long", "noticeTarget": "meeting:a-1", "canNotify": true},
                  {"date": "2030-01-11", "label": "${"x".repeat(600)}", "noticeTarget": "no target", "canNotify": true},
                  {"date": "2030-02-30", "label": "No such day"},
                  {"date": 7, "label": "No date"},
                  {"date": "2030-01-10", "label": 7},
                  {"date": "2030-01-10", "label": "  "},
                  "nothing"
                ]
                """.trimIndent(),
            ),
        )
        assertEquals(emptyList<AwayClash>(), clashesFrom("null"))
    }

    @Test
    fun `the clashing parts follow what became of a notice`() {
        val chairman = AwayClash(date = "2030-01-13", label = "Chairman", noticeTarget = "talk:t-1:chairman", canNotify = true)
        val reading = AwayClash(date = "2030-01-10", label = "Bible Reading", noticeTarget = "meeting:a-1", canNotify = true)
        val host = AwayClash(date = "2030-01-13", label = "Hospitality host", isHospitalityHost = true)
        val clashes = listOf(reading, chairman, host)
        val told = chairman.copy(canNotify = false, alreadyNotified = true)

        val notice = OwnNotice(id = "n-1", target = "talk:t-1:chairman", date = "2030-01-13", seen = false)
        assertEquals(listOf(reading, told, host), clashes.afterNoticeSent(listOf(notice)))

        val refused = { code: String -> clashes.afterNoticeRefused("talk:t-1:chairman", code) }
        // Sent from another device.
        assertEquals(listOf(reading, told, host), refused("clm_notice_exists"))
        assertEquals(listOf(reading, chairman.copy(canNotify = false), host), refused("clm_notice_too_late"))
        // Somebody else has it now, or nobody needs to do it.
        assertEquals(listOf(reading, host), refused("clm_notice_part_not_found"))
        assertEquals(listOf(reading, host), refused("clm_notice_part_cancelled"))
        // No connection: nothing is known to have changed.
        assertEquals(clashes, refused("local_network_error"))
    }

    private fun away(start: String, end: String) =
        AwayPeriod(key = null, start = start, end = end, days = "both", note = "", addedInApp = false)

    @Test
    fun `the clashing parts stay until dates no longer cover them`() {
        val reading = AwayClash(date = "2030-01-10", label = "Bible Reading", noticeTarget = "meeting:a-1", canNotify = true)
        val chairman = AwayClash(date = "2030-01-13", label = "Chairman", noticeTarget = "talk:t-1:chairman", canNotify = true)
        val host = AwayClash(date = "2030-01-13", label = "Hospitality host", isHospitalityHost = true)
        val prayer = AwayClash(date = "2030-02-03", label = "Closing prayer", noticeTarget = "talk:t-4:closing_prayer", canNotify = true)
        val january = away("2030-01-08", "2030-01-13")
        val february = away("2030-02-01", "2030-02-05")
        val earlier = listOf(reading, chairman, host)

        // More dates: their parts come with the ones from before, soonest first.
        val both = dates.copy(periods = listOf(january, february))
        assertEquals(listOf(reading, chairman, host, prayer), awayClashesAfterChange(earlier, both.copy(clashes = listOf(prayer))))
        assertEquals(listOf(reading, prayer), awayClashesAfterChange(listOf(prayer), both.copy(clashes = listOf(reading))))
        assertEquals(earlier, awayClashesAfterChange(earlier, both))

        // A part in both is as WordPress has it now, and is there once.
        val told = chairman.copy(canNotify = false, alreadyNotified = true)
        assertEquals(listOf(reading, told, host), awayClashesAfterChange(earlier, both.copy(clashes = listOf(told, host))))

        // Dates removed: only what other dates still cover.
        assertEquals(listOf(prayer), awayClashesAfterChange(earlier + prayer, dates.copy(periods = listOf(february))))
        assertEquals(listOf(chairman, host), awayClashesAfterChange(earlier, dates.copy(periods = listOf(away("2030-01-13", "2030-01-13")))))
        assertEquals(emptyList<AwayClash>(), awayClashesAfterChange(earlier, dates))

        // A notice that was sent stays sent, and a part that went after a refusal stays away.
        val sent = earlier.afterNoticeSent(listOf(OwnNotice(id = "n-1", target = "talk:t-1:chairman", date = "2030-01-13", seen = false)))
            .afterNoticeRefused("meeting:a-1", "clm_notice_part_not_found")
        assertEquals(listOf(told, host, prayer), awayClashesAfterChange(sent, both.copy(clashes = listOf(prayer))))
    }

    @Test
    fun `a second change that is refused leaves the clashing parts on the screen`() {
        val reading = AwayClash(date = "2030-01-10", label = "Bible Reading", noticeTarget = "meeting:a-1", canNotify = true)
        val saved = dates.copy(periods = listOf(away("2030-01-08", "2030-01-13")), clashes = listOf(reading))
        val shown = AwayDatesUiState(dates = dates, saving = true).withDates(saved)
        assertEquals(AwayDatesUiState(dates = saved, clashes = listOf(reading)), shown)

        // On its way, refused, and then the dates read again, as after a conflict.
        val waiting = shown.copy(saved = "Away dates saved.", saveError = "No connection.").changing()
        assertEquals(shown.copy(saving = true), waiting)
        val refused = waiting.copy(saving = false, saveError = "These away dates are already saved.", loading = true)
        assertEquals(
            refused.copy(dates = saved.copy(clashes = emptyList()), loading = false),
            refused.withDates(saved.copy(clashes = emptyList())),
        )
        assertEquals(emptyList<AwayClash>(), refused.withDates(dates).clashes)
    }

    @Test
    fun `on a phone on its side the warning leaves room for the list`() {
        assertEquals(100.dp, awayResultMaxHeight(300.dp, showsClashes = true))
        assertEquals(100.dp, awayResultMaxHeight(300.dp, showsClashes = false))
        assertEquals(280.dp, awayResultMaxHeight(700.dp, showsClashes = true))
        assertEquals(200.dp, awayResultMaxHeight(700.dp, showsClashes = false))
    }
}
