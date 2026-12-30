package za.org.congregationassistant.ui.screens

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
import za.org.congregationassistant.data.AssignmentOverview
import za.org.congregationassistant.data.AssignmentStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.HallDuty
import za.org.congregationassistant.data.HospitalityGroup
import za.org.congregationassistant.data.MeetingWeek
import za.org.congregationassistant.data.OwnFieldServiceMeeting
import za.org.congregationassistant.data.OwnGroupVisit
import za.org.congregationassistant.data.OwnShepherdingVisit
import za.org.congregationassistant.data.OwnWitnessingShift
import za.org.congregationassistant.data.PublicSpecialEvent
import za.org.congregationassistant.data.PublicTalk
import za.org.congregationassistant.data.PublicTalkHospitality
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.data.SpecialEventType
import za.org.congregationassistant.ui.components.StatusKind

/** The one list of what is coming up: each thing once, in order, and what its row says. */
class OverviewTimelineTest {
    private val originalLocale = Locale.getDefault()

    /** A Tuesday. */
    private val today = LocalDate.of(2027, 1, 12)

    @Before
    fun useEnglish() = Locale.setDefault(Locale.ENGLISH)

    @After
    fun restoreLocale() = Locale.setDefault(originalLocale)

    private fun part(
        id: String,
        date: LocalDate,
        title: String = "Bible Reading",
        role: String = "Student",
        category: AssignmentCategory = AssignmentCategory.MIDWEEK,
        status: AssignmentStatus = AssignmentStatus.ACTIVE,
        context: String? = null,
    ) = AssignmentOccurrence(
        stableId = id,
        date = date,
        category = category,
        categoryLabel = "Thursday meeting",
        title = title,
        roleLabel = role,
        contextLabel = context,
        status = status,
    )

    private fun overview(vararg parts: AssignmentOccurrence) = AssignmentOverview(
        referenceDate = today,
        today = parts.filter { it.date == today },
        restOfWeek = emptyList(),
        later = parts.filter { it.date != today },
    )

    private fun talk(
        date: String = "2027-01-17",
        speaker: String = "Peter Lang",
        hospitality: PublicTalkHospitality? = null,
        title: String = "A Hopeful Future",
    ) = PublicTalk(
        id = "17",
        date = date,
        talkNumber = 42,
        title = title,
        speakerName = speaker,
        isLocal = false,
        speakerParticipantId = null,
        chairmanParticipantId = null,
        chairmanName = null,
        watchtowerReaderParticipantId = null,
        watchtowerReaderName = null,
        songNumber = null,
        status = "planned",
        rowVersion = 1,
        hospitality = hospitality,
    )

    private fun fieldService(key: String, date: String, type: FieldServiceMeetingType? = null, cancelled: Boolean = false) =
        OwnFieldServiceMeeting(key, date, cancelled, "Group 3", "09:30", "Kingdom Hall", null, null, null, type)

    private fun groupVisit(start: String, end: String, status: ShepherdingStatus = ShepherdingStatus.PLANNED) =
        OwnGroupVisit("v1", 3, "Group 3", start, end, status, forOwnGroup = true, reminders = emptyList())

    private fun event(start: String, end: String, label: String = "Circuit assembly", type: SpecialEventType = SpecialEventType.ASSEMBLY) =
        PublicSpecialEvent("e1", type, label, start, end)

    /** The meeting of a circuit overseer's visit, moved from the Thursday and without a programme yet. */
    private fun movedMeeting(date: String) = MeetingWeek(
        id = "w1",
        weekDate = "2027-01-11",
        bibleReading = "Proverbs 4–6",
        meetingDate = date,
        sundayDate = "2027-01-17",
        cancelled = false,
        rowVersion = "1",
        parts = emptyList(),
        supportAssignments = emptyList(),
        nominalMeetingDate = "2027-01-14",
        circuitVisit = true,
        rescheduled = true,
    )

    private fun row(item: ComingUpItem, canOffer: Boolean = true) = comingUpRowText(item, today, canOffer)

    private val offer = PublicTalkHospitality(canOffer = true, arranged = false, mine = false)

    // ---- Dates -----------------------------------------------------------------------

    @Test
    fun `a day is today, tomorrow or so many days away`() {
        assertEquals("today", daysUntilLabel(today, today))
        assertEquals("tomorrow", daysUntilLabel(today, today.plusDays(1)))
        assertEquals("in 2 days", daysUntilLabel(today, today.plusDays(2)))
        assertNull("a saved copy's day that has gone", daysUntilLabel(today, today.minusDays(1)))
        assertEquals("Thursday 14 January, in 2 days", overviewDateLine(today, LocalDate.of(2027, 1, 14)))
        assertEquals("Wednesday 13 January, tomorrow", overviewDateLine(today, LocalDate.of(2027, 1, 13)))
        assertEquals("Tuesday 12 January, today", overviewDateLine(today, today))
        assertEquals("Monday 11 January", overviewDateLine(today, today.minusDays(1)))
    }

    @Test
    fun `several days are a range without the year, which what the row opens has`() {
        assertEquals("9–10 January", overviewDateRange("2027-01-09", "2027-01-10"))
        assertEquals("30 January – 1 February", overviewDateRange("2027-01-30", "2027-02-01"))
        assertEquals("31 December – 1 January", overviewDateRange("2027-12-31", "2028-01-01"))
        assertNull("one day is on the tile", overviewDateRange("2027-01-09", "2027-01-09"))
        assertNull("a date the app can't read", overviewDateRange("2027-01-09", "soon"))
        val overTheEnd = row(ComingUpItem.Event(event("2027-01-30", "2027-02-01"), LocalDate.of(2027, 1, 30)))
        assertEquals("Assembly, 30 January – 1 February", overTheEnd.line)
    }

    @Test
    fun `a day and its month, and a dot and the words before it, are drawn on one line`() {
        // A no-break space shows as _ and a word joiner as + here.
        fun drawn(text: String) = unbroken(text).replace('\u00A0', '_').replace('\u2060', '+')
        assertEquals("Group 1, 9–+10_January", drawn("Group 1, 9–10 January"))
        // Between the two dates of a longer range a line may still end.
        assertEquals("30_January – 1_February", drawn("30 January – 1 February"))
        assertEquals("Your part, Chairman_· A Hopeful Future, 7_February", drawn("Your part, Chairman · A Hopeful Future, 7 February"))
        assertEquals("Shows until Thu 10_Jan 2030", drawn("Shows until Thu 10 Jan 2030"))
        assertEquals("09:30, Group 3", drawn("09:30, Group 3"))
        // What is compared, read out or shared has its ordinary spaces.
        val visit = row(ComingUpItem.GroupVisit(groupVisit("2027-01-12", "2027-01-17"), today))
        assertFalse((visit.line + visit.label).any { it == '\u00A0' || it == '\u2060' })
    }

    // ---- What is in the list -----------------------------------------------------------

    @Test
    fun `the part in the header is not in the list again`() {
        val next = part("meeting:1", LocalDate.of(2027, 1, 14))
        val later = part("meeting:2", LocalDate.of(2027, 1, 21))
        val list = comingUpItems(today, overview(next, later))
        assertEquals(listOf("part:meeting:2"), list.map(ComingUpItem::key))
        // An administrator's header holds none, so their own week starts with it.
        assertEquals(
            listOf("part:meeting:1", "part:meeting:2"),
            comingUpItems(today, overview(next, later), headerPart = null).map(ComingUpItem::key),
        )
    }

    @Test
    fun `a cancelled part, or one waiting for review, is never the next one and stays in the list`() {
        val cancelled = part("meeting:1", LocalDate.of(2027, 1, 14), status = AssignmentStatus.CANCELLED)
        val review = part("meeting:2", LocalDate.of(2027, 1, 15), status = AssignmentStatus.NEEDS_REVIEW)
        val next = part("meeting:3", LocalDate.of(2027, 1, 21))
        val overview = overview(cancelled, review, next)
        assertEquals(next, overview.nextActive)
        assertEquals(listOf("part:meeting:1", "part:meeting:2"), comingUpItems(today, overview).map(ComingUpItem::key))
        // With nothing else, the header has none and the list has them all.
        assertNull(overview(cancelled, review).nextActive)
        assertEquals(2, comingUpItems(today, overview(cancelled, review)).size)
    }

    @Test
    fun `the person's own part in the next talk is that talk's one row`() {
        val sunday = LocalDate.of(2027, 1, 17)
        val next = part("meeting:1", LocalDate.of(2027, 1, 14))
        val chairman = part("talk:17:chairman", sunday, "A Hopeful Future", "Chairman", AssignmentCategory.PUBLIC_TALK)
        val list = comingUpItems(today, overview(next, chairman), nextPublicTalk = talk())
        assertEquals(listOf("talk:17"), list.map(ComingUpItem::key))
        assertEquals(listOf(chairman), (list.single() as ComingUpItem.Talk).ownParts)

        // Another talk's id that only starts the same, or the same talk still on its old day, is its own row.
        val other = part("talk:171:chairman", sunday, category = AssignmentCategory.PUBLIC_TALK)
        val moved = part("talk:17:chairman", sunday.plusDays(7), category = AssignmentCategory.PUBLIC_TALK)
        assertEquals(
            listOf("part:talk:171:chairman", "talk:17", "part:talk:17:chairman"),
            comingUpItems(today, overview(next, other, moved), nextPublicTalk = talk()).map(ComingUpItem::key),
        )
    }

    @Test
    fun `the talk of the header stays only for its hospitality`() {
        val chairman = part("talk:17:chairman", LocalDate.of(2027, 1, 17), category = AssignmentCategory.PUBLIC_TALK)
        assertEquals(emptyList<ComingUpItem>(), comingUpItems(today, overview(chairman), nextPublicTalk = talk()))
        val offered = comingUpItems(today, overview(chairman), nextPublicTalk = talk(hospitality = offer)).single() as ComingUpItem.Talk
        assertEquals("the header has that part", emptyList<AssignmentOccurrence>(), offered.ownParts)
        // A second part in the same talk is not in the header.
        val reader = part("talk:17:watchtower_reader", LocalDate.of(2027, 1, 17), role = "Watchtower reader", category = AssignmentCategory.PUBLIC_TALK)
        val both = comingUpItems(today, overview(chairman, reader), nextPublicTalk = talk()).single() as ComingUpItem.Talk
        assertEquals(listOf(reader), both.ownParts)
    }

    @Test
    fun `what lasts days counts from today at the earliest, a week of hall cleaning too, and no date comes last`() {
        val hall = OwnHallDutyWeek("2027-01-11", nextWeek = false, duties = listOf(HallDuty.CLEANING))
        val list = comingUpItems(
            today = today,
            overview = overview(part("meeting:0", today), part("meeting:1", LocalDate.of(2027, 1, 17))),
            nextPublicTalk = talk(),
            fieldServiceMeetings = listOf(fieldService("sat", "2027-01-16"), fieldService("sun", "2027-01-17")),
            groupVisits = listOf(groupVisit("2027-01-11", "2027-01-17")),
            specialEvents = listOf(event("2027-01-17", "2027-01-18")),
            shepherdingVisits = listOf(
                OwnShepherdingVisit("none", null, ShepherdingStatus.PLANNED, "Dora Publisher", emptyList()),
                OwnShepherdingVisit("sun", "2027-01-17", ShepherdingStatus.PLANNED, "Dora Publisher", emptyList()),
            ),
            hallDutyWeeks = listOf(hall),
        )
        assertEquals(
            listOf(
                // The week that began yesterday counts from today, and is the first thing today.
                "hall-duty:2027-01-11", "group-visit:v1", "fsm:sat",
                // All on the Sunday: the congregation's things, then the person's own.
                "special-event:e1", "fsm:sun", "part:meeting:1", "talk:17", "shepherding:sun",
                "shepherding:none",
            ),
            list.map(ComingUpItem::key),
        )
        assertEquals(listOf(today, today), list.take(2).map(ComingUpItem::date))
        assertEquals("keys are never repeated", list.size, list.map(ComingUpItem::key).toSet().size)
        assertEquals(5, COMING_UP_FIRST)
    }

    @Test
    fun `without assignments the rest still shows, and a talk that is over doesn't`() {
        assertEquals(listOf("talk:17"), comingUpItems(today, null, nextPublicTalk = talk()).map(ComingUpItem::key))
        assertEquals(emptyList<ComingUpItem>(), comingUpItems(today, null, nextPublicTalk = talk(date = "2027-01-10")))
        assertEquals(emptyList<ComingUpItem>(), comingUpItems(today, null, nextPublicTalk = talk(date = "soon")))
    }

    @Test
    fun `an administrator's own week has the talk only for what is theirs in it`() {
        val next = part("meeting:1", LocalDate.of(2027, 1, 14))
        val chairman = part("talk:17:chairman", LocalDate.of(2027, 1, 17), category = AssignmentCategory.PUBLIC_TALK)
        assertNull(ownWeekTalk(null, overview(next), canOffer = true))
        assertNull(ownWeekTalk(talk(), overview(next), canOffer = true))
        // They see who offers, which the talk's own page says.
        val watching = PublicTalkHospitality(canOffer = false, arranged = false, mine = false, hostShown = true)
        assertNull(ownWeekTalk(talk(hospitality = watching), overview(next), canOffer = true))
        assertNull(ownWeekTalk(talk(hospitality = watching.copy(canOffer = true, arranged = true)), null, canOffer = true))
        assertNull(ownWeekTalk(talk(hospitality = offer), overview(next), canOffer = false))
        assertEquals("17", ownWeekTalk(talk(hospitality = offer), overview(next), canOffer = true)?.id)
        assertEquals("17", ownWeekTalk(talk(hospitality = offer.copy(mine = true)), null, canOffer = false)?.id)
        assertEquals("17", ownWeekTalk(talk(), overview(next, chairman), canOffer = false)?.id)
    }

    // ---- The words of a row ------------------------------------------------------------

    @Test
    fun `an own part says so, with only what its title leaves out`() {
        val student = row(ComingUpItem.Part(part("meeting:1", LocalDate.of(2027, 1, 14))))
        assertEquals("Bible Reading", student.title)
        assertEquals("Your part, Student", student.line)
        assertTrue(student.own)
        assertEquals(ComingUpTile.Day(LocalDate.of(2027, 1, 14)), student.tile)
        assertEquals("Bible Reading, Your part, Student, Thursday 14 January", student.label)

        val classroom = part("meeting:2", LocalDate.of(2027, 1, 14), context = "Thursday meeting · Auxiliary classroom 1")
        assertEquals("Your part, Student, Auxiliary classroom 1", row(ComingUpItem.Part(classroom)).line)
        // The day is on the tile, so the meeting's own name adds nothing.
        assertEquals(listOf("Student"), overviewPartDetails(classroom.copy(contextLabel = "Thursday meeting")))
        // A support duty's title is its role; an older plugin says only "Support assignment".
        val sound = part("support:4:weekend", LocalDate.of(2027, 1, 17), "Sound operator 1", "Support assignment", AssignmentCategory.SUPPORT)
        assertEquals("Your part", row(ComingUpItem.Part(sound)).line)
        val chairman = part("meeting:3", LocalDate.of(2027, 1, 14), title = "Chairman", role = "Chairman")
        assertEquals("Your part", row(ComingUpItem.Part(chairman)).line)
        // A cart or other service duty names the group it is for.
        val cart = part("service:9", LocalDate.of(2027, 1, 16), "Cart witnessing", "Group 3", AssignmentCategory.SERVICE)
        assertEquals("Your part, Group 3", row(ComingUpItem.Part(cart)).line)
    }

    @Test
    fun `the part in a talk somebody else gives is called by what the person does, everywhere`() {
        val sunday = LocalDate.of(2027, 1, 24)
        fun own(role: String, label: String, title: String = "Why Pray?") =
            part("talk:18:$role", sunday, title, label, AssignmentCategory.PUBLIC_TALK)
        listOf("chairman" to "Chairman", "watchtower_reader" to "Watchtower reader", "hospitality_host" to "Hospitality host").forEach { (role, label) ->
            val words = row(ComingUpItem.Part(own(role, label)))
            assertEquals(label, words.title)
            assertEquals("Your part, Public talk: Why Pray?", words.line)
            assertEquals("$label, Your part, Public talk: Why Pray?, Sunday 24 January", words.label)
            assertEquals(OverviewHeaderText("Your next part", label, "Public talk: Why Pray?"), overviewHeaderWithPart(own(role, label)))
            // "Can't do this part?" never says the same word twice.
            assertEquals("$label on Sunday 24 January.", noticePartSentence(own(role, label)))
        }
        // "Public talk" is what WordPress sends for a talk without a title, and says nothing.
        listOf("Public talk", " ").forEach { none ->
            assertEquals("Your part", row(ComingUpItem.Part(own("chairman", "Chairman", none))).line)
            assertEquals("", overviewHeaderWithPart(own("chairman", "Chairman", none)).line)
        }
        // His own talk, here or in another congregation, keeps its title; so does every other part.
        val speaker = own("speaker", "Speaker")
        assertEquals("Why Pray?", row(ComingUpItem.Part(speaker)).title)
        assertEquals("Your part, Speaker", row(ComingUpItem.Part(speaker)).line)
        val away = part("away-talk:3", sunday, "No. 12 · Is There a Creator?", "Away speaker · Hollybank", AssignmentCategory.PUBLIC_TALK)
        assertEquals("No. 12 · Is There a Creator?", row(ComingUpItem.Part(away)).title)
        // The Watchtower study somebody conducts is called what it is: its id has a date, and no talk's title is on it.
        val study = part("talk:2027-01-24:watchtower_conductor", sunday, "Watchtower study (30 minutes)", "Watchtower conductor", AssignmentCategory.PUBLIC_TALK)
        assertEquals("Watchtower study (30 minutes)", row(ComingUpItem.Part(study)).title)
        assertEquals("Your part, Watchtower conductor", row(ComingUpItem.Part(study)).line)
        val reading = part("meeting:1", sunday)
        assertEquals(OverviewHeaderText("Your next part", "Bible Reading", "Student"), overviewHeaderWithPart(reading))
        assertEquals("Bible Reading on Sunday 24 January.", noticePartSentence(reading))
    }

    @Test
    fun `what is different about a part is words, and a day in another month is written out`() {
        val changed = part("meeting:1", LocalDate.of(2027, 2, 2), status = AssignmentStatus.NEEDS_REVIEW)
            .copy(previousDate = LocalDate.of(2027, 2, 4), circuitVisit = true)
        val words = row(ComingUpItem.Part(changed))
        assertEquals(listOf("Needs review", "Moved from 4 February", "Circuit overseer visit"), words.flags.map(ComingUpFlag::label))
        assertEquals("Your part, Student, 2 February", words.line)
        assertEquals(
            "the date is said once",
            "Bible Reading, Your part, Student, Needs review, Moved from 4 February, Circuit overseer visit, Tuesday 2 February",
            words.label,
        )
        assertEquals(listOf("Cancelled"), overviewPartFlags(changed.copy(status = AssignmentStatus.CANCELLED, previousDate = null, circuitVisit = false)).map(ComingUpFlag::label))
    }

    @Test
    fun `a talk names its speaker, then the person's part, hospitality or its title`() {
        val sunday = LocalDate.of(2027, 1, 17)
        fun words(talk: PublicTalk, vararg own: AssignmentOccurrence, canOffer: Boolean = true) =
            row(ComingUpItem.Talk(talk, sunday, own.toList()), canOffer)
        assertEquals("Public talk: Peter Lang", words(talk()).title)
        assertEquals("A Hopeful Future", words(talk()).line)
        assertFalse(words(talk()).own)
        assertEquals("Public talk", words(talk(speaker = " ")).title)
        assertEquals("Title to be announced", words(talk(title = "")).line)

        assertEquals("Offer hospitality", words(talk(hospitality = offer)).line)
        assertEquals("nothing to press on this phone", "A Hopeful Future", words(talk(hospitality = offer), canOffer = false).line)
        assertEquals("You are providing hospitality", words(talk(hospitality = offer.copy(mine = true, arranged = true))).line)
        assertEquals("A Hopeful Future", words(talk(hospitality = offer.copy(arranged = true))).line)

        val chairman = part("talk:17:chairman", sunday, role = "Chairman", category = AssignmentCategory.PUBLIC_TALK)
        assertEquals("Your part, Chairman, Offer hospitality · A Hopeful Future", words(talk(hospitality = offer), chairman).line)
        assertTrue(words(talk(), chairman).own)
        val host = part("talk:17:hospitality_host", sunday, role = "Hospitality host", category = AssignmentCategory.PUBLIC_TALK)
        assertEquals(
            "Your part, Hospitality host · A Hopeful Future",
            words(talk(hospitality = offer.copy(mine = true, arranged = true)), host).line,
        )
        // The month is said after the title, as on every row.
        val nextMonth = LocalDate.of(2027, 2, 7)
        assertEquals(
            "Your part, Chairman · A Hopeful Future, 7 February",
            row(ComingUpItem.Talk(talk(date = "2027-02-07"), nextMonth, listOf(chairman.copy(date = nextMonth)))).line,
        )
    }

    @Test
    fun `hospitality shows only for a visiting speaker's talk, and when there is something to say`() {
        assertFalse(talk().hasHospitality())
        assertTrue(talk(hospitality = offer).hasHospitality())
        assertFalse(talk(hospitality = offer).copy(isLocal = true).hasHospitality())
        assertFalse(talk(hospitality = offer).copy(status = "cancelled").hasHospitality())
        val nothing = PublicTalkHospitality(canOffer = false, arranged = false, mine = false)
        assertFalse(talk(hospitality = nothing).hasHospitality())
        assertTrue(talk(hospitality = nothing.copy(groups = listOf(HospitalityGroup(2, "Group 2")))).hasHospitality())
    }

    @Test
    fun `the group's meeting says when and which group, and its type unless that is the usual one`() {
        fun words(type: FieldServiceMeetingType? = null, cancelled: Boolean = false) =
            row(ComingUpItem.ServiceMeeting(fieldService("sat", "2027-01-16", type, cancelled), LocalDate.of(2027, 1, 16)))
        assertEquals("Field service meeting", words().title)
        assertEquals("09:30, Group 3", words().line)
        assertEquals("09:30, Group 3", words(FieldServiceMeetingType.MIDWEEK).line)
        assertEquals("09:30, Cart Witnessing, Group 3", words(FieldServiceMeetingType.CART_WITNESSING).line)
        assertEquals(listOf("Cancelled"), words(cancelled = true).flags.map(ComingUpFlag::label))
        assertFalse(words().own)
    }

    @Test
    fun `a field service meeting the person conducts says so and is their own, unless it is cancelled`() {
        val saturday = LocalDate.of(2027, 1, 16)
        fun item(cancelled: Boolean = false, type: FieldServiceMeetingType? = null) =
            ComingUpItem.ServiceMeeting(fieldService("sat", "2027-01-16", type, cancelled).copy(youConduct = true), saturday)
        assertEquals("You conduct, 09:30, Group 3", row(item()).line)
        assertEquals("You conduct, 09:30, Cart Witnessing, Group 3", row(item(type = FieldServiceMeetingType.CART_WITNESSING)).line)
        assertEquals("Field service meeting, You conduct, 09:30, Group 3, Saturday 16 January", row(item()).label)
        assertTrue("the dark tile", row(item()).own)
        assertEquals("09:30, Group 3", row(item(cancelled = true)).line)
        assertFalse(row(item(cancelled = true)).own)

        // It is not behind "See all" this week, and the header does not say that nothing is assigned.
        val others = (0L..5L).map { ComingUpItem.ServiceMeeting(fieldService("other-$it", "2027-01-13"), LocalDate.of(2027, 1, 13)) }
        assertTrue(item() in comingUpFirstRows(others + item(), today, nextPart = null))
        assertFalse(item(cancelled = true) in comingUpFirstRows(others + item(cancelled = true), today, nextPart = null))
        assertEquals("", overviewHeaderWithoutPart(others + item(), today).line)
        assertEquals(EMPTY_OVERVIEW_DETAIL, overviewHeaderWithoutPart(others + item(cancelled = true), today).line)
    }

    @Test
    fun `a booked shift says when and where, is the person's own, and warns about their away dates`() {
        fun shift(date: String, start: String = "09:30", away: Boolean = false) =
            OwnWitnessingShift("shift-1", date, start, "11:00", "Station Square", "1 Rail Road", away)
        fun item(date: String, away: Boolean = false) = ComingUpItem.WitnessingShift(shift(date, away = away), LocalDate.parse(date))
        val saturday = item("2027-01-16")
        assertEquals("Public witnessing", row(saturday).title)
        assertEquals("09:30–11:00, Station Square", row(saturday).line)
        assertEquals("Public witnessing, 09:30–11:00, Station Square, Saturday 16 January", row(saturday).label)
        assertTrue("the dark tile", row(saturday).own)
        assertEquals(emptyList<ComingUpFlag>(), row(saturday).flags)
        assertEquals("09:30–11:00, Station Square, 3 February", row(item("2027-02-03")).line)
        val away = row(item("2027-01-16", away = true))
        assertEquals(listOf(ComingUpFlag(StatusKind.NeedsReview, "During your away dates")), away.flags)
        assertEquals("Public witnessing, 09:30–11:00, Station Square, During your away dates, Saturday 16 January", away.label)

        // Not behind "See all" this week, and the header does not say that nothing is assigned.
        val others = (0L..5L).map { ComingUpItem.ServiceMeeting(fieldService("other-$it", "2027-01-13"), LocalDate.of(2027, 1, 13)) }
        assertTrue(saturday in comingUpFirstRows(others + saturday, today, nextPart = null))
        assertFalse(item("2027-01-20") in comingUpFirstRows(others + item("2027-01-20"), today, nextPart = null))
        assertEquals("", overviewHeaderWithoutPart(others + saturday, today).line)

        // After the field service meetings of its day and before the congregation's meeting and the parts.
        val list = comingUpItems(
            today = today,
            overview = overview(part("meeting:0", today), part("meeting:1", LocalDate.of(2027, 1, 14))),
            midweekMeeting = NextMidweekMeeting(movedMeeting("2027-01-14"), LocalDate.of(2027, 1, 14), "Thursday meeting"),
            fieldServiceMeetings = listOf(fieldService("thu", "2027-01-14")),
            witnessingShifts = listOf(shift("2027-01-14", "07:00"), shift("2027-01-21"), shift("not a date")),
            groupVisits = listOf(groupVisit("2027-01-14", "2027-01-17")),
        )
        assertEquals(
            listOf(
                "fsm:thu", "witnessing:shift-1|2027-01-14", "midweek:w1", "part:meeting:1", "group-visit:v1",
                "witnessing:shift-1|2027-01-21",
            ),
            list.map(ComingUpItem::key),
        )
    }

    @Test
    fun `visits and events say who and how long`() {
        val visiting = row(ComingUpItem.GroupVisit(groupVisit("2027-01-12", "2027-01-17"), today))
        assertEquals("Service Overseer visit", visiting.title)
        assertEquals("Group 3, 12–17 January", visiting.line)
        val postponed = row(ComingUpItem.GroupVisit(groupVisit("2027-01-16", "2027-01-16", ShepherdingStatus.POSTPONED), LocalDate.of(2027, 1, 16)))
        assertEquals("Group 3", postponed.line)
        assertEquals(listOf("Postponed"), postponed.flags.map(ComingUpFlag::label))

        val assembly = row(ComingUpItem.Event(event("2027-01-30", "2027-01-31"), LocalDate.of(2027, 1, 30)))
        assertEquals("Circuit assembly", assembly.title)
        assertEquals("Assembly, 30–31 January", assembly.line)
        // An event without a name of its own is called by its kind, once.
        val memorial = event("2027-03-22", "2027-03-22", "Memorial", SpecialEventType.MEMORIAL)
        assertEquals("22 March", row(ComingUpItem.Event(memorial, LocalDate.of(2027, 3, 22))).line)
        val cancelling = event("2027-01-17", "2027-01-17").copy(type = SpecialEventType.ASSEMBLY, label = "Circuit assembly", cancelsMidweek = false, cancelsWeekend = true)
        assertEquals("Assembly · Cancels the weekend meeting", row(ComingUpItem.Event(cancelling, LocalDate.of(2027, 1, 17))).line)
        assertEquals(
            "Cancels both meetings",
            row(ComingUpItem.Event(cancelling.copy(label = "Assembly", cancelsMidweek = true), LocalDate.of(2027, 1, 17))).line,
        )

        val undated = OwnShepherdingVisit("s1", null, ShepherdingStatus.PLANNED, "Dora Publisher", listOf("Ben Servant"))
        val visit = row(ComingUpItem.ShepherdingVisit(undated, null))
        assertEquals("Visit to Dora Publisher", visit.title)
        assertEquals("No date yet, With Ben Servant", visit.line)
        assertEquals(ComingUpTile.Visit, visit.tile)
        assertEquals("Visit to Dora Publisher, No date yet, With Ben Servant", visit.label)
    }

    @Test
    fun `hall cleaning says which week and never a day`() {
        fun words(nextWeek: Boolean, vararg duties: HallDuty) = row(
            ComingUpItem.HallDutyWeek(OwnHallDutyWeek("2027-02-01", nextWeek, duties.toList()), LocalDate.of(2027, 2, 1)),
        )
        assertEquals("Hall cleaning", words(false, HallDuty.CLEANING).title)
        assertEquals("Your group, this week", words(false, HallDuty.CLEANING).line)
        assertEquals("Your group, next week", words(true, HallDuty.CLEANING).line)
        assertEquals("Gardening", words(true, HallDuty.GARDENING).title)
        assertEquals("Hall cleaning and gardening", words(true, HallDuty.CLEANING, HallDuty.GARDENING).title)
        assertEquals(ComingUpTile.Cleaning, words(true, HallDuty.CLEANING).tile)
        assertEquals("a leaf, not a broom", ComingUpTile.Gardening, words(true, HallDuty.GARDENING).tile)
        assertEquals(ComingUpTile.Cleaning, words(true, HallDuty.CLEANING, HallDuty.GARDENING).tile)
    }

    @Test
    fun `the next midweek meeting says its reading, and that a programme is still missing`() {
        val week = movedMeeting("2027-01-13")
        val words = row(ComingUpItem.MidweekMeeting(NextMidweekMeeting(week, LocalDate.of(2027, 1, 13), "Wednesday meeting")))
        assertEquals("Wednesday meeting", words.title)
        assertEquals("Bible reading: Proverbs 4–6, The programme has not been added yet.", words.line)
        assertEquals(listOf("Moved from 14 January", "Circuit overseer visit"), words.flags.map(ComingUpFlag::label))
        assertFalse(words.own)
    }

    // ---- Add to calendar ---------------------------------------------------------------

    @Test
    fun `add to calendar is on the Overview for what the schedule can't put in it`() {
        val reading = part("meeting:1", LocalDate.of(2027, 1, 14))
        assertFalse("its own row on the schedule has it", calendarOnOverview(reading, opensSchedule = true))
        assertTrue("no schedule on this phone", calendarOnOverview(reading, opensSchedule = false))
        assertTrue(calendarOnOverview(part("away-talk:3", LocalDate.of(2027, 1, 24)), opensSchedule = true))
        assertTrue(calendarOnOverview(part("talk:17:hospitality_host", LocalDate.of(2027, 1, 17)), opensSchedule = true))
        assertFalse(calendarOnOverview(part("talk:17:chairman", LocalDate.of(2027, 1, 17)), opensSchedule = true))
        assertTrue(calendarOnOverview(part("service:9", LocalDate.of(2027, 1, 16), category = AssignmentCategory.SERVICE), opensSchedule = true))
        // Only a part that still stands goes in a calendar.
        assertFalse(calendarOnOverview(reading.copy(status = AssignmentStatus.CANCELLED), opensSchedule = false))
        assertFalse(calendarOnOverview(reading.copy(status = AssignmentStatus.NEEDS_REVIEW), opensSchedule = false))
    }
}
