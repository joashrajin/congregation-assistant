package za.org.congregationassistant.ui.screens

import androidx.compose.runtime.saveable.SaverScope
import java.time.LocalDate
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.CanonicalJson
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.GroupTurnsFixture
import za.org.congregationassistant.data.GroupTurnsFixture.request
import za.org.congregationassistant.data.GroupTurnsFixture.turnsDate
import za.org.congregationassistant.data.GroupTurnsFixture.turnsMeeting
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MAX_GROUP_TURNS
import za.org.congregationassistant.data.MeetingsContractHarness

/**
 * The editor of a Cart Witnessing meeting whose groups take turns: what it checks before sending,
 * and that its saves are the bodies of contracts/fixtures/mobile-field-service-meetings-v1.json.
 */
class FieldServiceGroupTurnsEditingTest {
    private val bundle = GroupTurnsFixture.bundle()
    private val meeting = bundle.turnsMeeting
    private val opened = meeting.draft()
    private val today = LocalDate.parse(bundle.today)
    private val monthly = FieldServiceRepeat.MONTHLY

    private fun assertSends(name: String, save: Result<FieldServiceArrangementSave?>) = assertEquals(
        name,
        MeetingsContractHarness.canonical(request(name)),
        CanonicalJson.encode(JsonCodec.fieldServiceArrangementBody(requireNotNull(save.getOrThrow()))),
    )

    private fun assertDateSends(name: String, save: Result<FieldServiceDateSave?>) = assertEquals(
        name,
        MeetingsContractHarness.canonical(request(name)),
        CanonicalJson.encode(JsonCodec.fieldServiceDateBody(requireNotNull(save.getOrThrow()))),
    )

    private fun FieldServiceMeetingDraft.edited(from: LocalDate? = today) = arrangementSave(meeting, groupTurnsFrom = from)

    private fun FieldServiceMeetingDraft.saved(from: LocalDate? = today): FieldServiceArrangementSave? = edited(from).getOrThrow()

    private fun Result<FieldServiceArrangementSave?>.problem(): String? = exceptionOrNull()?.message

    /** A new Cart Witnessing meeting with a day, time and place, its groups not chosen yet. */
    private val newCart = newFieldServiceMeetingDraft(bundle.meetingGroupChoices(FieldServiceMeetingType.CART_WITNESSING)).copy(
        type = FieldServiceMeetingType.CART_WITNESSING,
        weekday = 6,
        startTime = "9:00",
        locationLabel = " Main Road shops ",
    )

    // ---- a repeating meeting ---------------------------------------------------------------

    @Test
    fun aNewMeetingSendsTheFixturesBody() {
        val turns = newCart.withGroupsTakingTurns(true, bundle.groups)
        // Every group, in the order the bundle has them.
        assertEquals(listOf(1, 2, 3, 4), turns.groupTurns)
        assertTrue(turns.groupTurnsOn)
        val ordered = turns.copy(groupTurns = listOf(2, 3, 4, 1))
        // The first turn the form shows, the next Saturday, is the one that is sent.
        assertEquals(LocalDate.parse("2027-01-16"), ordered.firstGroupTurn(null, today))
        assertSends("create", ordered.arrangementSave(null, groupTurnsFrom = today))
        assertSends("create", ordered.copy(groupTurnsStartDate = "2027-01-16").arrangementSave(null))
        // A group chosen before the turns were switched on is not sent with them.
        assertSends("create", ordered.copy(groupId = 3).arrangementSave(null, groupTurnsFrom = today))
    }

    @Test
    fun theListIsCheckedBeforeItIsSent() {
        val turns = newCart.withGroupsTakingTurns(true, bundle.groups)
        val refused = { draft: FieldServiceMeetingDraft -> draft.arrangementSave(null, groupTurnsFrom = today).problem() }
        assertEquals(GROUP_TURNS_LIST_PROBLEM, refused(turns.copy(groupTurns = emptyList())))
        assertEquals(GROUP_TURNS_LIST_PROBLEM, refused(turns.copy(groupTurns = listOf(2))))
        assertEquals(GROUP_TURNS_LIST_PROBLEM, refused(turns.copy(groupTurns = listOf(2, 3, 2))))
        assertEquals(GROUP_TURNS_LIST_PROBLEM, refused(turns.copy(groupTurns = (1..MAX_GROUP_TURNS + 1).toList())))
        assertNull(refused(turns.copy(groupTurns = (1..MAX_GROUP_TURNS).toList())))
        // The first turn is a date of the meeting: a Sunday is not (the server's invalid_weekday).
        assertEquals(firstTurnProblem(FieldServiceRepeat.WEEKLY, 6, null), refused(turns.copy(groupTurnsStartDate = "2027-01-17")))
        assertEquals(firstTurnProblem(monthly, 6, 1), refused(turns.copy(repeat = monthly, monthWeek = 1, groupTurnsStartDate = "2027-01-16")))
        assertNull(refused(turns.copy(repeat = monthly, monthWeek = 1, groupTurnsStartDate = "2027-02-06")))
        // What every meeting needs is still asked for.
        assertEquals(CHOOSE_WEEKDAY_MESSAGE, refused(turns.copy(weekday = null)))
        assertEquals(MEETING_PLACE_MESSAGE, refused(turns.copy(locationLabel = "")))
    }

    @Test
    fun anUnchangedListIsNotSent() {
        assertNull(opened.saved())
        assertSends("changeTimeOnly", opened.copy(startTime = "08:30").edited())
        // Also a list of one, after two groups were combined: it is WordPress's to keep.
        val one = GroupTurnsFixture.bundle { json ->
            json.getJSONObject("groupTurns").getJSONArray("groups").let { groups -> while (groups.length() > 1) groups.remove(1) }
        }.turnsMeeting
        val save = requireNotNull(one.draft().copy(startTime = "08:30").arrangementSave(one, groupTurnsFrom = today).getOrThrow())
        assertNull(save.groupTurns)
        assertNull(save.groupTurnsStartDate)
        // Changing that list has to make it a list again.
        assertNull(one.draft().copy(groupTurns = listOf(2, 1)).arrangementSave(one, groupTurnsFrom = today).problem())
        assertEquals(GROUP_TURNS_LIST_PROBLEM, one.draft().copy(groupTurns = listOf(3)).arrangementSave(one, groupTurnsFrom = today).problem())
    }

    @Test
    fun aChangedListAlwaysGoesWithItsFirstTurn() {
        assertSends("reorder", opened.copy(groupTurns = movedInRotation(opened.groupTurns, 1, -1)).edited())
        assertSends("reorder", opened.copy(groupTurns = listOf(3, 2, 4, 1)).edited(from = null))
        // A new first turn sends the list with it.
        val later = requireNotNull(opened.copy(groupTurnsStartDate = "2027-01-30").saved())
        assertEquals(listOf(2, 3, 4, 1), later.groupTurns)
        assertEquals("2027-01-30", later.groupTurnsStartDate)
        // Emptied again, it is the meeting's next date.
        assertEquals("2027-01-16", opened.copy(groupTurnsStartDate = null).saved()?.groupTurnsStartDate)
    }

    @Test
    fun endingTheTurnsAsksForTheOneGroup() {
        // No group is chosen for the person.
        val ended = opened.withGroupsTakingTurns(false, bundle.groups)
        assertNull(ended.groupId)
        assertEquals(CHOOSE_GROUP_MESSAGE, ended.edited().problem())
        assertEquals(CART_WITNESSING_GROUP_MESSAGE, ended.copy(groupId = 0).edited().problem())
        assertSends("turnOff", ended.copy(groupId = 2).edited())
        // Switched on again, the list is as it was, and nothing has changed.
        val back = ended.withGroupsTakingTurns(true, bundle.groups)
        assertEquals(listOf(2, 3, 4, 1), back.groupTurns)
        assertNull(back.saved())
    }

    @Test
    fun anotherTypeEndsTheTurnsAndNamesItsGroup() {
        val midweek = opened.copy(type = FieldServiceMeetingType.MIDWEEK)
        assertEquals(CHOOSE_GROUP_MESSAGE, midweek.edited().problem())
        assertEquals(
            FieldServiceArrangementSave(id = meeting.id, rowVersion = 4, groupId = 3, type = FieldServiceMeetingType.MIDWEEK),
            midweek.copy(groupId = 3).saved(),
        )
        // The whole congregation is said too, though the meeting had group 0 while its groups took turns.
        assertEquals(0, midweek.copy(groupId = 0).saved()?.groupId)
        // Looking at another type and back changes nothing.
        assertNull(midweek.copy(type = FieldServiceMeetingType.CART_WITNESSING).saved())
    }

    @Test
    fun anOrdinaryCartMeetingGetsTurnsWithItsNextDateFirst() {
        val ordinary = bundle.arrangements.single { it.id == "fsm-arr-sat-1" }.copy(
            type = FieldServiceMeetingType.CART_WITNESSING,
            conductorParticipantId = null,
            conductorName = null,
        )
        val save = ordinary.draft().withGroupsTakingTurns(true, bundle.groups).arrangementSave(ordinary, groupTurnsFrom = today).getOrThrow()
        assertEquals(
            FieldServiceArrangementSave(
                id = ordinary.id,
                rowVersion = ordinary.rowVersion,
                groupId = 0,
                groupTurns = listOf(1, 2, 3, 4),
                groupTurnsStartDate = "2027-01-16",
            ),
            save,
        )
        JsonCodec.fieldServiceArrangementBody(requireNotNull(save))
        // One made from a meeting with a conductor drops him by its type, never with a conductor key.
        val midweek = bundle.arrangements.single { it.id == "fsm-arr-sat-1" }
        val changed = midweek.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING).withGroupsTakingTurns(true, bundle.groups)
            .arrangementSave(midweek, groupTurnsFrom = today).getOrThrow()
        assertNull(changed?.conductorParticipantId)
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, changed?.type)
        JsonCodec.fieldServiceArrangementBody(requireNotNull(changed))
    }

    @Test
    fun ordinaryMeetingsSendNothingAboutTurns() {
        val weekly = bundle.arrangements.single { it.id == "fsm-arr-sat-1" }
        val save = weekly.draft().copy(startTime = "09:00").arrangementSave(weekly, groupTurnsFrom = today).getOrThrow()
        assertEquals(FieldServiceArrangementSave(id = weekly.id, rowVersion = weekly.rowVersion, startTime = "09:00"), save)
        // "Groups take turns" chosen while Cart Witnessing was showing is not this type's.
        val looked = weekly.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING).withGroupsTakingTurns(true, bundle.groups)
            .copy(type = FieldServiceMeetingType.MIDWEEK)
        assertNull(looked.arrangementSave(weekly, groupTurnsFrom = today).getOrThrow())
        val new = newCart.copy(groupId = 2).arrangementSave(null, groupTurnsFrom = today).getOrThrow()
        assertNull(new?.groupTurns)
        assertNull(new?.groupTurnsStartDate)
        // A new weekly meeting for one group does not say it is weekly, as before.
        assertNull(new?.repeat)
    }

    @Test
    fun aChangedPatternLeavesTheTurnsToWordPress() {
        // Sunday: WordPress moves the first turn, and the group due next stays next.
        val sunday = opened.withWeekday(7, opened)
        assertNull(sunday.groupTurnsStartDate)
        assertEquals(FieldServiceArrangementSave(id = meeting.id, rowVersion = 4, weekday = 7), sunday.saved())
        // The form shows the same date WordPress takes: the next Sunday.
        assertEquals(LocalDate.parse("2027-01-17"), sunday.firstGroupTurn(opened, today))
        val first = opened.withRepeat(monthly, opened)
        assertEquals(FieldServiceArrangementSave(id = meeting.id, rowVersion = 4, repeat = monthly, monthWeek = Clearable("1")), first.saved())
        assertEquals(LocalDate.parse("2027-02-06"), first.firstGroupTurn(opened, today))
        // With a changed list, the shown date is sent.
        val reordered = requireNotNull(sunday.copy(groupTurns = listOf(3, 2, 4, 1)).saved())
        assertEquals("2027-01-17", reordered.groupTurnsStartDate)
        assertEquals(7, reordered.weekday)
        // Back to Saturday: as it was opened.
        assertNull(sunday.withWeekday(6, opened).saved())
        // A first turn chosen for the new day stays when its option is tapped again.
        val chosen = sunday.copy(groupTurnsStartDate = "2027-01-24")
        assertEquals("2027-01-24", chosen.withWeekday(7, opened).groupTurnsStartDate)
        assertEquals("2027-01-24", chosen.saved()?.groupTurnsStartDate)
        assertEquals(listOf(2, 3, 4, 1), chosen.saved()?.groupTurns)
    }

    @Test
    fun aFirstTurnChosenOnAChangedPatternIsSentAlsoWhenItIsTheStoredOne() {
        // The first Saturday of the month, from 6 February, becomes every Saturday: that shows 16 January.
        val first = meeting.copy(
            repeat = monthly,
            monthWeek = 1,
            groupTurns = meeting.groupTurns?.copy(startDate = "2027-02-06"),
        )
        val stored = first.draft()
        val weekly = stored.withRepeat(FieldServiceRepeat.WEEKLY, stored)
        assertEquals(LocalDate.parse("2027-01-16"), weekly.firstGroupTurn(stored, today))
        val left = requireNotNull(weekly.arrangementSave(first, groupTurnsFrom = today).getOrThrow())
        assertNull(left.groupTurns)
        assertNull(left.groupTurnsStartDate)
        // 6 February chosen for it is sent with the list, or the turns would start on 16 January.
        val chosen = weekly.copy(groupTurnsStartDate = "2027-02-06")
        val save = requireNotNull(chosen.arrangementSave(first, groupTurnsFrom = today).getOrThrow())
        assertEquals("2027-02-06", save.groupTurnsStartDate)
        assertEquals(listOf(2, 3, 4, 1), save.groupTurns)
        assertEquals(FieldServiceRepeat.WEEKLY, save.repeat)
        // On the last Saturday of the month that date does not fit, and is said to be wrong.
        assertEquals(
            firstTurnProblem(monthly, 6, 5),
            stored.copy(monthWeek = 5).arrangementSave(first, groupTurnsFrom = today).problem(),
        )
        // On the stored pattern the stored date is no change.
        assertNull(stored.copy(groupTurnsStartDate = "2027-02-06").arrangementSave(first, groupTurnsFrom = today).getOrThrow())
        // Someone else moves the first turn meanwhile: the date chosen here stays, with its list.
        val now = stored.copy(groupTurns = listOf(3, 4, 1, 2), groupTurnsStartDate = "2027-03-06")
        val rebased = chosen.rebasedOnto(stored, now)
        assertEquals("2027-02-06", rebased.groupTurnsStartDate)
        assertEquals(listOf(2, 3, 4, 1), rebased.groupTurns)
    }

    @Test
    fun aFirstTurnStillAheadIsNotBroughtForward() {
        // The turns start on 6 March: another day starts them after that, not next week.
        val ahead = opened.copy(groupTurnsStartDate = "2027-03-06")
        assertEquals(LocalDate.parse("2027-03-07"), ahead.withWeekday(7, ahead).firstGroupTurn(ahead, today))
        // Turns that are under way go on at once, also on a day before the stored first turn.
        val otherDay = GroupTurnsFixture.section.getJSONObject("requests").getJSONObject("otherDay")
        val weekday = otherDay.getJSONObject("request").getInt("weekday")
        assertEquals(LocalDate.parse(otherDay.getString("responseStartDate")), opened.withWeekday(weekday, opened).firstGroupTurn(opened, today))
        assertEquals(
            LocalDate.parse(otherDay.getJSONObject("firstTurnAhead").getString("responseStartDate")),
            ahead.withWeekday(weekday, ahead).firstGroupTurn(ahead, today),
        )
        // A meeting that had no turns has none to wait for.
        assertEquals(LocalDate.parse("2027-01-17"), ahead.withWeekday(7, ahead).firstGroupTurn(null, today))
        assertNull(newCart.copy(weekday = null).firstGroupTurn(null, today))
    }

    private fun JSONObject.repeat() = requireNotNull(FieldServiceRepeat.fromWire(getString("repeat")))

    private fun JSONObject.monthWeek(): Int? = if (isNull("monthWeek")) null else getInt("monthWeek")

    @Test
    fun theFormShowsTheFirstTurnOfTheFixture() {
        val fixture = GroupTurnsFixture.section.getJSONObject("formFirstTurn")
        val day = LocalDate.parse(fixture.getString("today"))
        val cases = fixture.getJSONArray("cases").let { cases -> List(cases.length()) { cases.getJSONObject(it) } }
        assertTrue(cases.size >= 16)
        cases.forEach { case ->
            val name = case.getString("name")
            val stored = if (case.isNull("stored")) null else case.getJSONObject("stored")
            val arrangement = stored?.let {
                val start = if (it.isNull("groupTurnsStartDate")) null else it.getString("groupTurnsStartDate")
                meeting.copy(
                    groupId = if (start == null) 1 else 0,
                    repeat = it.repeat(),
                    weekday = it.getInt("weekday"),
                    monthWeek = it.monthWeek(),
                    startTime = it.getString("startTime"),
                    groupTurns = start?.let { first -> meeting.groupTurns?.copy(startDate = first) },
                )
            }
            val todaysDate = bundle.turnsDate("2027-01-16")
                .takeIf { stored?.isNull("todayStarted") == false }
                ?.copy(started = stored?.optBoolean("todayStarted") == true)
            val loaded = bundle.copy(
                today = day.toString(),
                now = if (case.isNull("now")) null else case.getString("now"),
                meetings = bundle.meetings.filterNot { it.arrangementId == meeting.id } + listOfNotNull(todaysDate),
            )
            val before = arrangement?.draft()
            val form = case.getJSONObject("form")
            val start = before ?: newCart
            val changed = start.withRepeat(form.repeat(), start)
                .let { draft -> form.monthWeek()?.let { draft.withMonthWeek(it, start) } ?: draft }
                .withWeekday(form.getInt("weekday"), start)
                .copy(startTime = form.getString("startTime"))
                .withGroupsTakingTurns(true, bundle.groups)
            val from = loaded.groupTurnsFrom(arrangement?.id, changed.startTime, day)
            val shows = LocalDate.parse(case.getString("shows"))
            assertEquals(name, shows, changed.firstGroupTurn(before, from))
            assertFalse("$name: the calendar offers it", shows.isBefore(from))
            if (normalizedMeetingTime(changed.startTime) == null) return@forEach
            // A list that is new or changed goes with the date the form shows.
            val list = changed.copy(groupTurns = listOf(4, 3, 2, 1))
            assertEquals(name, shows.toString(), list.arrangementSave(arrangement, groupTurnsFrom = from).getOrThrow()?.groupTurnsStartDate)
            // One that was left alone is not sent, whatever day the form shows.
            if (before?.groupTurnsOn == true) {
                val left = changed.arrangementSave(arrangement, groupTurnsFrom = from).getOrThrow()
                assertNull(name, left?.groupTurns)
                assertNull(name, left?.groupTurnsStartDate)
            }
        }
    }

    @Test
    fun theFirstTurnIsNotTodaysMeetingOnceItHasBegun() {
        val saturday = LocalDate.parse("2027-01-16")
        val sunday = saturday.plusDays(1)
        val open = bundle.copy(today = "2027-01-16", now = "14:00")
        // WordPress says of the meeting's own date whether it has begun, not the time in the form.
        assertEquals(saturday, open.groupTurnsFrom(meeting.id, "09:00", saturday))
        val begun = open.copy(meetings = open.meetings.map { if (it.arrangementId == meeting.id && it.date == "2027-01-16") it.copy(started = true) else it })
        assertEquals(sunday, begun.groupTurnsFrom(meeting.id, "15:00", saturday))
        // Another meeting's start says nothing about this one.
        assertEquals(saturday, begun.groupTurnsFrom("fsm-arr-sat-1", "15:00", saturday))
        assertEquals(saturday, begun.groupTurnsFrom(null, "15:00", saturday))
        // Without a date today it is the time in the form, as it is typed.
        listOf("8:30", "0830", "14:00").forEach { assertEquals(it, sunday, open.groupTurnsFrom(null, it, saturday)) }
        listOf("14:01", "1500", "", "25:00").forEach { assertEquals(it, saturday, open.groupTurnsFrom(null, it, saturday)) }
    }

    @Test
    fun aDayThatIsOverIsNotCountedFrom() {
        val loaded = bundle.copy(today = "2027-01-19", now = "14:00", meetings = emptyList())
        val tuesday = LocalDate.parse("2027-01-19")
        // The app's own date is a week behind, as when only the schedule could not be loaded.
        assertEquals(tuesday, loaded.groupTurnsFrom(null, "15:00", LocalDate.parse("2027-01-12")))
        assertEquals(tuesday.plusDays(1), loaded.groupTurnsFrom(null, "09:00", LocalDate.parse("2027-01-12")))
        val turns = newCart.withGroupsTakingTurns(true, bundle.groups)
        val from = loaded.groupTurnsFrom(null, turns.startTime, LocalDate.parse("2027-01-12"))
        assertEquals("2027-01-23", turns.arrangementSave(null, groupTurnsFrom = from).getOrThrow()?.groupTurnsStartDate)
        // The bundle is the older of the two: its time of day says nothing about today.
        val thursday = LocalDate.parse("2027-01-21")
        assertEquals(thursday, loaded.groupTurnsFrom(null, "09:00", thursday))
    }

    // ---- a meeting that changed while its form was open ------------------------------------

    @Test
    fun theListAndItsFirstTurnAreKeptOrTakenTogether() {
        // A week went by: WordPress moved the first turn on and turned the list.
        val now = opened.copy(groupTurns = listOf(3, 4, 1, 2), groupTurnsStartDate = "2027-01-23")
        assertFalse(opened.sameAs(now))
        // Only the time was typed: both are the newer ones, and are not sent.
        val time = opened.copy(startTime = "08:30").rebasedOnto(opened, now)
        assertEquals(listOf(3, 4, 1, 2), time.groupTurns)
        assertEquals("2027-01-23", time.groupTurnsStartDate)
        // The list was changed: it keeps the date it was made for.
        val list = opened.copy(groupTurns = listOf(3, 2, 4, 1)).rebasedOnto(opened, now)
        assertEquals(listOf(3, 2, 4, 1), list.groupTurns)
        assertEquals("2027-01-16", list.groupTurnsStartDate)
        // A date was chosen for the list as it was: it keeps that list.
        val date = opened.copy(groupTurnsStartDate = "2027-01-30").rebasedOnto(opened, now)
        assertEquals(listOf(2, 3, 4, 1), date.groupTurns)
        assertEquals("2027-01-30", date.groupTurnsStartDate)
        // Another day clears the date and says nothing about the list: the newer list stays WordPress's.
        val day = opened.withWeekday(7, opened).rebasedOnto(opened, now)
        assertEquals(listOf(3, 4, 1, 2), day.groupTurns)
        assertNull(day.groupTurnsStartDate)
        val base = MeetingEditBase(draft = now, overrideId = null, rowVersion = 5, cancelled = false)
        assertEquals(
            FieldServiceArrangementSave(id = meeting.id, rowVersion = 5, weekday = 7),
            day.arrangementSave(meeting, base, groupTurnsFrom = today).getOrThrow(),
        )
        // The same once the 16th is over. A date or day someone else chose is theirs, and only the list is kept.
        val typed = opened.copy(groupTurns = listOf(2, 4, 3, 1))
        val sunday = LocalDate.parse("2027-01-17")
        assertEquals("2027-01-16", typed.rebasedOnto(opened, now, sunday).groupTurnsStartDate)
        val put = opened.copy(groupTurnsStartDate = "2027-03-06")
        val moved = opened.copy(weekday = 7, groupTurnsStartDate = "2027-01-17")
        listOf(put to today, put to sunday, now to today, moved to today).forEach { (theirs, from) ->
            val kept = typed.rebasedOnto(opened, theirs, from)
            assertEquals(listOf(2, 4, 3, 1), kept.groupTurns)
            assertEquals(theirs.groupTurnsStartDate, kept.groupTurnsStartDate)
            assertEquals(theirs.weekday, kept.weekday)
        }
        assertEquals("2027-01-30", typed.copy(groupTurnsStartDate = "2027-01-30").rebasedOnto(opened, put, today).groupTurnsStartDate)
        // A group was made active or inactive meanwhile: the newer list is taken, and a date that was chosen is kept.
        val fewer = opened.copy(groupTurns = listOf(3, 1, 2), groupTurnsStartDate = "2027-01-23")
        assertEquals(fewer, typed.rebasedOnto(opened, fewer, sunday))
        assertEquals(
            fewer.copy(groupTurnsStartDate = "2027-01-30"),
            typed.copy(groupTurnsStartDate = "2027-01-30").rebasedOnto(opened, fewer, sunday),
        )
        // Someone else ended the turns meanwhile, and only the time was typed here.
        val ended = opened.copy(groupsTakeTurns = false, groupId = 2, groupTurns = emptyList(), groupTurnsStartDate = null)
        val rebased = opened.copy(startTime = "08:30").rebasedOnto(opened, ended)
        assertFalse(rebased.groupTurnsOn)
        assertEquals(2, rebased.groupId)
    }

    @Test
    fun aDraftOfTurnsIsComparedWithItsListAndFirstTurn() {
        assertTrue(opened.sameAs(meeting.draft()))
        assertFalse(opened.sameAs(opened.copy(groupTurns = listOf(3, 2, 4, 1))))
        assertFalse(opened.sameAs(opened.copy(groupTurnsStartDate = "2027-01-23")))
        assertFalse(opened.sameAs(opened.copy(groupsTakeTurns = false)))
    }

    @Test
    fun whatWasTypedSurvivesTheScreenBeingRecreated() {
        val scope = SaverScope { true }
        val drafts = listOf(
            opened,
            opened.copy(groupTurns = listOf(3, 2, 4, 1), groupTurnsStartDate = null),
            newCart.withGroupsTakingTurns(true, bundle.groups).copy(repeat = monthly, monthWeek = 5),
            newCart,
            bundle.arrangements.single { it.id == "fsm-arr-sat-1" }.draft(),
            bundle.turnsDate("2027-01-30").draft(),
        )
        drafts.forEach { draft ->
            val saved = requireNotNull(with(FieldServiceMeetingDraftSaver) { scope.save(draft) })
            assertEquals(draft, FieldServiceMeetingDraftSaver.restore(saved))
        }
        listOf(meeting.editBase(), bundle.turnsDate("2027-01-23").editBase(), bundle.turnsDate("2027-02-20").editBase()).forEach { base ->
            val saved = requireNotNull(with(MeetingEditBaseSaver) { scope.save(base) })
            assertEquals(base, MeetingEditBaseSaver.restore(saved))
        }
    }

    // ---- one date --------------------------------------------------------------------------

    @Test
    fun oneDateIsForWhoeversTurnItIsOrForAChosenGroup() {
        val held = bundle.turnsDate("2027-01-30")
        assertEquals(0, held.draft().groupId)
        assertNull(held.draft().dateChangeSave(held).getOrThrow())
        assertDateSends("chooseGroup", held.draft().copy(groupId = 1).dateChangeSave(held))
        // Choosing the turn's own group on purpose is a change too: it stays when the turns move.
        assertEquals(4, held.draft().copy(groupId = 4).dateChangeSave(held).getOrThrow()?.groupId)
        // Only the time: the group is not named, so whoever's turn it is still goes.
        assertNull(held.draft().copy(startTime = "10:00").dateChangeSave(held).getOrThrow()?.groupId)

        val chosen = bundle.turnsDate("2027-01-23")
        assertEquals(4, chosen.draft().groupId)
        assertDateSends("whoeversTurn", chosen.draft().copy(groupId = 0).dateChangeSave(chosen))
        // An ordinary Cart Witnessing date is still for one group.
        val ordinary = held.copy(groupTurn = null)
        assertEquals(CART_WITNESSING_GROUP_MESSAGE, ordinary.draft().copy(groupId = 0).dateChangeSave(ordinary).exceptionOrNull()?.message)
    }

    @Test
    fun theGroupsOfOneDateStartWithWhoeversTurnItIs() {
        val choices = bundle.groupTurnDateChoices(bundle.turnsDate("2027-01-23"))
        // The turn's group, not the chosen one.
        assertEquals(FieldServiceMeetingGroup(0, whoeversTurnLabel("Group 3")), choices.first())
        assertEquals(bundle.groups, choices.drop(1))
    }

    // ---- the list in the form --------------------------------------------------------------

    @Test
    fun turnsAreOfferedOnlyWithEveryGroupAndAPluginThatKnowsThem() {
        assertTrue(bundle.offersGroupTurns)
        assertFalse(GroupTurnsFixture.groupOverseerBundle().offersGroupTurns)
        assertFalse(bundle.copy(groupTurnsSupported = false).offersGroupTurns)
    }

    @Test
    fun aGroupIsAddedOnceAndOneNoLongerListedKeepsItsRow() {
        assertEquals(listOf(2, 3, 1), addedToGroupTurns(listOf(2, 3), 1))
        assertEquals(listOf(2, 3), addedToGroupTurns(listOf(2, 3), 3))
        val full = (1..MAX_GROUP_TURNS).toList()
        assertEquals(full, addedToGroupTurns(full, 99))
        val stored = listOf(FieldServiceMeetingGroup(2, "Old name"), FieldServiceMeetingGroup(9, "Group 9"))
        assertEquals(
            // The name as it is now, then the stored one, and never a bare number.
            listOf("Group 2", "Group 9", "A group no longer listed"),
            groupTurnRows(listOf(2, 9, 12), bundle.groups, stored).map { it.name },
        )
    }
}
