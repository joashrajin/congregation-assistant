package za.org.congregationassistant.ui.screens

import java.time.LocalDate
import java.util.Locale
import org.json.JSONArray
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.Appointment
import za.org.congregationassistant.data.Clearable
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceArrangementSave
import za.org.congregationassistant.data.FieldServiceConductorCandidate
import za.org.congregationassistant.data.FieldServiceDateSave
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingRepeat
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceRotationConductor
import za.org.congregationassistant.data.MAX_ROTATION_CONDUCTORS
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.data.WHOLE_CONGREGATION_GROUP
import za.org.congregationassistant.ui.FieldServiceDateAction

/** The meeting editor: what it accepts, and that a save carries only what changed. */
class FieldServiceMeetingEditingTest {
    private val arrangement = FieldServiceArrangement(
        id = "arr-1",
        rowVersion = 3,
        groupId = 1,
        groupName = "Group 1",
        weekday = 6,
        startTime = "08:30",
        locationLabel = "Kingdom Hall",
        conductorParticipantId = "elder-1",
        conductorName = "Alan Elder",
        zoomUrl = null,
        locationNotes = "Back entrance",
    )

    private fun meeting(overrideId: String? = null, arrangementId: String? = "arr-1", cancelled: Boolean = false) = FieldServiceMeeting(
        key = overrideId ?: "arr-1|2027-01-16",
        arrangementId = arrangementId,
        overrideId = overrideId,
        rowVersion = overrideId?.let { 2 },
        date = "2027-01-16",
        status = if (cancelled) FieldServiceMeetingStatus.CANCELLED else FieldServiceMeetingStatus.SCHEDULED,
        changed = overrideId != null,
        detailsChanged = overrideId != null,
        groupId = 1,
        groupName = "Group 1",
        startTime = "08:30",
        locationLabel = "Kingdom Hall",
        conductorParticipantId = "elder-1",
        conductorName = "Alan Elder",
        zoomUrl = "https://zoom.example/j/1",
        locationNotes = null,
    )

    @Test
    fun timesAreReadTheWayPeopleTypeThem() {
        mapOf(
            "8:30" to "08:30",
            "08:30" to "08:30",
            "830" to "08:30",
            "0830" to "08:30",
            "8.30" to "08:30",
            "8h30" to "08:30",
            " 18:05 " to "18:05",
            "0:00" to "00:00",
        ).forEach { (typed, time) -> assertEquals(typed, time, normalizedMeetingTime(typed)) }
        listOf("", "24:00", "8:60", "8", "8:3", "830am", "12345", "eight").forEach { typed ->
            assertNull(typed, normalizedMeetingTime(typed))
        }
    }

    @Test
    fun aDraftNeedsItsGroupDayTimeAndPlace() {
        val empty = newFieldServiceMeetingDraft(emptyList())
        assertEquals(CHOOSE_GROUP_MESSAGE, empty.problem(repeating = true))
        val grouped = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1")))
        assertEquals(1, grouped.groupId)
        // Two groups: neither is chosen for the person.
        assertNull(newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "A"), FieldServiceMeetingGroup(2, "B"))).groupId)
        assertEquals(CHOOSE_WEEKDAY_MESSAGE, grouped.problem(repeating = true))
        assertEquals(CHOOSE_DATE_MESSAGE, grouped.problem(oneOff = true))
        assertEquals(MEETING_TIME_MESSAGE, grouped.copy(weekday = 1, startTime = "25:00").problem(repeating = true))
        assertEquals(MEETING_PLACE_MESSAGE, grouped.copy(weekday = 1, startTime = "9:00", locationLabel = "  ").problem(repeating = true))
        // The limit counts characters as WordPress does, not UTF-16 units.
        val place = "🏠".repeat(120)
        assertNull(grouped.copy(weekday = 1, startTime = "9:00", locationLabel = place).problem(repeating = true))
        assertTrue(grouped.copy(weekday = 1, startTime = "9:00", locationLabel = "$place!").problem(repeating = true)!!.contains("120"))
        assertTrue(grouped.copy(weekday = 1, startTime = "9:00", locationLabel = "Hall", zoomUrl = "z".repeat(501)).problem(repeating = true)!!.contains("500"))
        assertTrue(grouped.copy(weekday = 1, startTime = "9:00", locationLabel = "Hall", locationNotes = "n".repeat(1_001)).problem(repeating = true)!!.contains("1000"))
        assertEquals(CHOOSE_WEEKDAY_MESSAGE, arrangement.draft().copy(weekday = null).arrangementSave(arrangement).exceptionOrNull()?.message)
    }

    @Test
    fun anEditSendsOnlyWhatChangedAndClearsWithNull() {
        val save = arrangement.draft().copy(
            weekday = 3,
            locationNotes = "",
            conductorParticipantId = null,
            zoomUrl = " https://zoom.example/j/9 ",
        ).arrangementSave(arrangement).getOrThrow()
        assertEquals("arr-1", save?.id)
        assertEquals(3, save?.rowVersion)
        assertEquals(3, save?.weekday)
        assertNull(save?.startTime)
        assertNull(save?.locationLabel)
        assertNull(save?.groupId)
        assertEquals(Clearable(null), save?.locationNotes)
        assertEquals(Clearable(null), save?.conductorParticipantId)
        assertEquals(Clearable("https://zoom.example/j/9"), save?.zoomUrl)
        // Retyping the same place with spaces round it is no change.
        assertNull(arrangement.draft().copy(locationLabel = " Kingdom Hall ", startTime = "830").arrangementSave(arrangement).getOrThrow())
    }

    @Test
    fun aWeeklyDateIsNamedByItsWeeklyMeetingUntilItHasAStoredChange() {
        val weekly = meeting()
        val firstChange = weekly.draft().copy(startTime = "09:00").dateChangeSave(weekly).getOrThrow()
        assertEquals(FieldServiceDateSave(arrangementId = "arr-1", date = "2027-01-16", startTime = "09:00"), firstChange)

        val changed = meeting(overrideId = "ovr-1")
        val again = changed.draft().copy(zoomUrl = "").dateChangeSave(changed).getOrThrow()
        assertEquals(FieldServiceDateSave(overrideId = "ovr-1", rowVersion = 2, zoomUrl = Clearable(null)), again)
        assertNull(changed.draft().dateChangeSave(changed).getOrThrow())

        assertEquals(
            FieldServiceDateSave(overrideId = "ovr-1", rowVersion = 2, status = FieldServiceMeetingStatus.CANCELLED),
            cancelDateSave(changed),
        )
    }

    @Test
    fun aDateChangeSendsOnlyWhatThePersonChangedFromWhatTheEditorOpenedWith() {
        // Opened on Saturday's weekly meeting at 08:30; meanwhile the weekly meeting moved to 09:00.
        val openedOn = meeting()
        val refreshed = openedOn.copy(startTime = "09:00")
        val typed = openedOn.draft().copy(zoomUrl = "https://zoom.example/j/9")
        val save = typed.dateChangeSave(refreshed, openedOn.editBase()).getOrThrow()
        // Only the Zoom link: WordPress takes the rest from the weekly meeting as it is now.
        assertEquals(
            FieldServiceDateSave(arrangementId = "arr-1", date = "2027-01-16", zoomUrl = Clearable("https://zoom.example/j/9")),
            save,
        )
        // Compared with the refreshed meeting instead, 08:30 would have been sent back.
        assertEquals("08:30", typed.dateChangeSave(refreshed).getOrThrow()?.startTime)
    }

    @Test
    fun aDraftMovesOnToTheNewerVersionKeepingWhatWasTyped() {
        val opened = arrangement.draft()
        val theirs = opened.copy(startTime = "09:00", locationNotes = "Front door", conductorParticipantId = "elder-9")
        // Typed: the place, and the time retyped as it was ("830" is 08:30).
        val typed = opened.copy(locationLabel = "Brother Smith's home", startTime = "830")
        assertFalse(typed.sameAs(opened))
        assertTrue(opened.copy(startTime = "8:30", locationLabel = " Kingdom Hall ").sameAs(opened))
        val rebased = typed.rebasedOnto(opened, theirs)
        assertEquals("Brother Smith's home", rebased.locationLabel)
        assertEquals("09:00", rebased.startTime)
        assertEquals("Front door", rebased.locationNotes)
        assertEquals("elder-9", rebased.conductorParticipantId)
        // Both changed the same thing: what was typed stays, and the person is told to check it.
        assertEquals("Hall B", opened.copy(locationLabel = "Hall B").rebasedOnto(opened, theirs.copy(locationLabel = "Hall C")).locationLabel)
        // The save then goes at the newer version with only the typed change.
        val newer = arrangement.copy(rowVersion = 4, startTime = "09:00", locationNotes = "Front door", conductorParticipantId = "elder-9")
        val save = rebased.arrangementSave(newer, newer.editBase()).getOrThrow()
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 4, locationLabel = "Brother Smith's home"), save)
    }

    @Test
    fun aSaveGoesAtTheVersionTheDraftIsBasedOn() {
        // Saved before the editor moved on to version 4: WordPress refuses version 3 as changed meanwhile.
        val newer = arrangement.copy(rowVersion = 4, startTime = "09:00")
        val save = arrangement.draft().copy(locationNotes = "").arrangementSave(newer, arrangement.editBase()).getOrThrow()
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, locationNotes = Clearable(null)), save)
    }

    @Test
    fun changingACancelledDateRestoresItWithWhatIsChosen() {
        val cancelled = meeting(overrideId = "ovr-1", cancelled = true)
        // Another conductor (or none) for a date whose conductor can't take it now.
        val save = cancelled.draft().copy(conductorParticipantId = null).dateChangeSave(cancelled).getOrThrow()
        assertEquals(
            FieldServiceDateSave(
                overrideId = "ovr-1",
                rowVersion = 2,
                status = FieldServiceMeetingStatus.SCHEDULED,
                conductorParticipantId = Clearable(null),
            ),
            save,
        )
        // Nothing else changed: it is still restored.
        assertEquals(
            FieldServiceDateSave(overrideId = "ovr-1", rowVersion = 2, status = FieldServiceMeetingStatus.SCHEDULED),
            cancelled.draft().dateChangeSave(cancelled).getOrThrow(),
        )
        assertEquals(restoreDateSave(cancelled), cancelled.draft().dateChangeSave(cancelled).getOrThrow())
    }

    @Test
    fun detailsWordPressCanNoLongerReadAreBothSent() {
        val save = arrangement.draft().copy(zoomUrl = "https://zoom.example/j/1").arrangementSave(arrangement, bothDetails = true).getOrThrow()
        assertEquals(Clearable("https://zoom.example/j/1"), save?.zoomUrl)
        assertEquals(Clearable("Back entrance"), save?.locationNotes)
        val changed = meeting(overrideId = "ovr-1")
        val date = changed.draft().dateChangeSave(changed, bothDetails = true).getOrThrow()
        assertEquals(Clearable("https://zoom.example/j/1"), date?.zoomUrl)
        assertEquals(Clearable(null), date?.locationNotes)
    }

    @Test
    fun theQuestionsSayWhatWordPressDoes() {
        // Retiring removes the repeating meeting's changed and cancelled dates, as WordPress does; one-offs stay.
        assertTrue(RETIRE_REPEATING_MEETING_EXPLANATION.contains("changed or cancelled dates are removed"))
        assertTrue(RETIRE_REPEATING_MEETING_EXPLANATION.contains("One-off meetings stay"))
        // A restore says which of the two happens.
        val onlyCancelled = meeting(overrideId = "ovr-1", cancelled = true).copy(detailsChanged = false)
        val changedThenCancelled = meeting(overrideId = "ovr-1", cancelled = true)
        assertTrue(dateQuestion(onlyCancelled, FieldServiceDateAction.RESTORE).explanation.contains("as the weekly meeting does now"))
        assertTrue(dateQuestion(changedThenCancelled, FieldServiceDateAction.RESTORE).explanation.contains("with the changes made for this date"))
        assertEquals("Back to weekly", dateQuestion(meeting(overrideId = "ovr-1"), FieldServiceDateAction.RESTORE).confirmLabel)
        assertTrue(dateQuestion(meeting(overrideId = "one-1", arrangementId = null, cancelled = true), FieldServiceDateAction.RESTORE).explanation.contains("checked again"))
        // Changing a cancelled date restores it.
        assertEquals("Change and restore", dateActionLabel(changedThenCancelled, FieldServiceDateAction.CHANGE))
        assertEquals("Change this date", dateActionLabel(meeting(), FieldServiceDateAction.CHANGE))
        assertEquals("Restore", changeDateHeading(changedThenCancelled).confirmLabel)
        assertEquals("Save", changeDateHeading(meeting()).confirmLabel)
    }

    @Test
    fun aNewMeetingSendsOnlyTheDetailsItHas() {
        val save = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1")))
            .copy(weekday = 2, startTime = "9.15", locationLabel = "Hall")
            .arrangementSave(null)
            .getOrThrow()
        assertEquals(1, save?.groupId)
        assertEquals("09:15", save?.startTime)
        assertNull(save?.conductorParticipantId)
        assertNull(save?.zoomUrl)
        assertNull(save?.locationNotes)
        assertNull(save?.id)
        assertNull(save?.rowVersion)
    }

    @Test
    fun theMeetingsGroupComesFirstAndAStoredConductorNoLongerListedStays() {
        val candidates = listOf(
            FieldServiceConductorCandidate("elder-3", "Carl Elder", 2, Appointment.ELDER),
            FieldServiceConductorCandidate("servant-2", "Ben Servant", 1, Appointment.MINISTERIAL_SERVANT),
            FieldServiceConductorCandidate("elder-4", "Dan Elder", null, Appointment.ELDER),
        )
        val groups = listOf(FieldServiceMeetingGroup(1, "Group 1"))
        val choices = conductorChoices(candidates, groupId = 1, groups = groups, storedId = "gone-9", storedName = "Old Elder")
        assertEquals(listOf("gone-9", "servant-2", "elder-3", "elder-4"), choices.map { it.id })
        assertEquals("Not eligible now", choices.first().explanation)
        assertEquals("Ministerial servant · Group 1", choices[1].explanation)
        assertEquals("Elder", choices[2].explanation)
        // A conductor still listed isn't repeated.
        assertEquals(3, conductorChoices(candidates, 1, groups, "elder-3", "Carl Elder").size)
        // Searching keeps the one chosen.
        assertEquals(listOf("servant-2", "elder-3"), filterConductorChoices(choices, "carl", keep = "servant-2").map { it.id })
        assertEquals(listOf("gone-9", "elder-3", "elder-4"), filterConductorChoices(choices, "elder", keep = null).map { it.id })
    }

    @Test
    fun awayBrothersArePlacedAfterAvailableOnesAndMarkedDisabled() {
        val candidates = listOf(
            FieldServiceConductorCandidate("elder-1", "Alan Elder", 1, Appointment.ELDER, awayDates = setOf("2027-01-16")),
            FieldServiceConductorCandidate("servant-2", "Ben Servant", 1, Appointment.MINISTERIAL_SERVANT),
            FieldServiceConductorCandidate("elder-3", "Carl Elder", 2, Appointment.ELDER),
            FieldServiceConductorCandidate("elder-4", "Dan Elder", 2, Appointment.ELDER, awayDates = setOf("2027-01-16")),
        )
        val groups = listOf(FieldServiceMeetingGroup(1, "Group 1"), FieldServiceMeetingGroup(2, "Group 2"))
        val choices = conductorChoices(candidates, groupId = 1, groups = groups, storedId = null, storedName = null, awayOnDate = "2027-01-16")
        assertEquals(listOf("servant-2", "elder-3", "elder-1", "elder-4"), choices.map { it.id })
        assertEquals(listOf(true, true, false, false), choices.map { it.enabled })
        assertEquals("Elder · Group 1 · Away on this date", choices[2].explanation)
        assertEquals("Elder · Group 2 · Away on this date", choices[3].explanation)
        // On another date where they are available, all are enabled in group order.
        val otherDate = conductorChoices(candidates, groupId = 1, groups = groups, storedId = null, storedName = null, awayOnDate = "2027-01-23")
        assertEquals(listOf("elder-1", "servant-2", "elder-3", "elder-4"), otherDate.map { it.id })
        assertTrue(otherDate.all { it.enabled })
    }

    @Test
    fun onlyAnHttpsZoomLinkOpens() {
        assertEquals("https://zoom.example/j/123", openableLink(" https://zoom.example/j/123 "))
        assertNull(openableLink("http://zoom.example/j/123"))
        assertNull(openableLink("javascript:alert(1)"))
        assertNull(openableLink("Meeting ID 123 456"))
        assertNull(openableLink("https://"))
        assertNull(openableLink(null))
    }

    @Test
    fun weekdaysAreNamedInThePhonesLanguage() {
        assertEquals("Every Saturday at 08:30", arrangement.whenLabel(Locale.ENGLISH))
        assertEquals(
            "First Saturday of the month at 08:30",
            arrangement.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 1).whenLabel(Locale.ENGLISH),
        )
        assertEquals("Last Sunday of the month", repeatLabel(FieldServiceRepeat.MONTHLY, 7, 5, Locale.ENGLISH))
        assertEquals("Every Wednesday", repeatLabel(FieldServiceRepeat.WEEKLY, 3, null, Locale.ENGLISH))
        // A monthly meeting whose week is not known is not given a made-up one.
        assertEquals("Every Wednesday", repeatLabel(FieldServiceRepeat.MONTHLY, 3, null, Locale.ENGLISH))
        assertEquals(listOf("First", "Second", "Third", "Fourth", "Last"), (1..5).map(::monthWeekName))
        assertEquals("Monday", weekdayName(1, Locale.ENGLISH))
        assertEquals("Sunday", weekdayName(7, Locale.ENGLISH))
    }

    private val turns = arrangement.copy(
        conductorParticipantId = null,
        conductorName = null,
        conductorRotation = listOf(
            FieldServiceRotationConductor("elder-1", "Alan Elder"),
            FieldServiceRotationConductor("servant-2", "Ben Servant"),
        ),
        rotationStartDate = "2027-01-16",
    )

    @Test
    fun aRotationNeedsTwoToTwelveBrothersAndAFirstTurnOnTheMeetingsDay() {
        val draft = arrangement.draft().copy(takesTurns = true, conductorRotation = listOf("elder-1"))
        assertEquals(ROTATION_TOO_FEW_MESSAGE, draft.problem(repeating = true))
        assertEquals(ROTATION_TOO_MANY_MESSAGE, draft.copy(conductorRotation = List(MAX_ROTATION_CONDUCTORS + 1) { "b-$it" }).problem(repeating = true))
        // 2027-01-17 is a Sunday; the meeting is on Saturdays.
        val sunday = draft.copy(conductorRotation = listOf("elder-1", "servant-2"), rotationStartDate = "2027-01-17")
        assertEquals(firstTurnProblem(FieldServiceRepeat.WEEKLY, 6, null), sunday.problem(repeating = true))
        assertNull(sunday.copy(rotationStartDate = "2027-01-16").problem(repeating = true))
        assertNull(sunday.copy(rotationStartDate = null).problem(repeating = true))
        // One brother: the list doesn't count.
        assertNull(draft.copy(takesTurns = false).problem(repeating = true))
    }

    @Test
    fun theOrderIsChangedWithButtonsOneStepAtATime() {
        val order = listOf("a", "b", "c")
        assertEquals(listOf("b", "a", "c"), movedInRotation(order, 1, -1))
        assertEquals(listOf("a", "c", "b"), movedInRotation(order, 1, 1))
        assertEquals(order, movedInRotation(order, 0, -1))
        assertEquals(order, movedInRotation(order, 2, 1))
        assertEquals(order, addedToRotation(order, "a"))
        assertEquals(order + "d", addedToRotation(order, "d"))
        val full = List(MAX_ROTATION_CONDUCTORS) { "b-$it" }
        assertEquals(full, addedToRotation(full, "d"))
    }

    @Test
    fun aRotationSaveSendsTheWholeListWithTheFirstTurnShown() {
        val opened = turns.draft()
        assertEquals(listOf("elder-1", "servant-2"), opened.conductorRotation)
        assertNull(opened.conductorParticipantId)
        // Another order: the list, with the first turn as it was, so the calendar stays.
        val reordered = requireNotNull(opened.copy(conductorRotation = listOf("servant-2", "elder-1")).arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, conductorRotation = listOf("servant-2", "elder-1"), rotationStartDate = "2027-01-16"), reordered)
        // Only the first turn: the list goes with it, as WordPress needs.
        val moved = requireNotNull(opened.copy(rotationStartDate = "2027-01-23").arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, conductorRotation = listOf("elder-1", "servant-2"), rotationStartDate = "2027-01-23"), moved)
        // Back to the next meeting: the list without a date.
        val next = requireNotNull(opened.copy(rotationStartDate = null).arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, conductorRotation = listOf("elder-1", "servant-2")), next)
        // Another day, its first turn cleared: only the day, and WordPress moves the turns along.
        val sunday = requireNotNull(opened.copy(weekday = 7, rotationStartDate = null).arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, weekday = 7), sunday)
        // Another day and another list: the list without the old day's date.
        val both = requireNotNull(opened.copy(weekday = 7, rotationStartDate = null, conductorRotation = listOf("servant-2", "elder-1")).arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, weekday = 7, conductorRotation = listOf("servant-2", "elder-1")), both)
        assertNull(opened.arrangementSave(turns).getOrThrow())
        assertFalse(opened.sameAs(opened.copy(conductorRotation = listOf("servant-2", "elder-1"))))
    }

    @Test
    fun aRotationChangedMeanwhileTakesTheNewerListUnlessThePersonChangedIt() {
        val opened = turns.draft()
        val now = opened.copy(conductorRotation = listOf("servant-2", "elder-1"), startTime = "09:00")
        assertEquals(now, opened.copy().rebasedOnto(opened, now))
        val typed = opened.copy(conductorRotation = listOf("elder-1", "servant-2", "elder-3"))
        assertEquals(listOf("elder-1", "servant-2", "elder-3"), typed.rebasedOnto(opened, now).conductorRotation)
        assertEquals("09:00", typed.rebasedOnto(opened, now).startTime)
    }

    @Test
    fun rotationRowsKeepABrotherWhoCantBeChosenNow() {
        val choices = listOf(ConductorChoice("elder-1", "Alan Elder", "Elder"))
        assertEquals(
            listOf(RotationRow("elder-1", "Alan Elder", "Elder"), RotationRow("servant-2", "Ben Servant", "Not eligible now")),
            rotationRows(listOf("elder-1", "servant-2"), choices, turns.conductorRotation),
        )
        assertEquals("Taking turns: Alan Elder, Ben Servant", rotationLine(turns.conductorRotation))
    }

    @Test
    fun aDateSaysWhoseTurnItIsAndWhenHeIsAway() {
        val due = meeting().copy(conductorFromRotation = true)
        assertEquals("Conducted by Alan Elder (his turn)", meetingConductorLine(due))
        assertEquals("Alan Elder’s turn, but he is away", meetingConductorLine(due.copy(conductorAway = true)))
        assertEquals("Conducted by Alan Elder", meetingConductorLine(meeting()))
        assertTrue(changeDateHeading(due.copy(conductorAway = true)).subtitle.contains("Alan Elder is away: choose another conductor"))
        // Choosing another conductor for the away date sends only him, for that date.
        val save = requireNotNull(due.draft().copy(conductorParticipantId = "servant-2").dateChangeSave(due).getOrThrow())
        assertEquals(FieldServiceDateSave(arrangementId = "arr-1", date = "2027-01-16", conductorParticipantId = Clearable("servant-2")), save)
    }

    @Test
    fun wholeCongregationIsOfferedOnlyToThoseWhoManageEveryGroup() {
        val group = FieldServiceMeetingGroup(1, "Group 1")
        val bundle = FieldServiceMeetingsBundle("2027-01-11", "2027-01-11", "2027-02-21", false, listOf(group), emptyList(), emptyList(), emptyList())
        assertEquals(listOf(group), bundle.meetingGroupChoices())
        val whole = arrangement.copy(groupId = 0, groupName = "Whole congregation")
        assertFalse(bundle.canManageMeetingsOf(whole))
        assertFalse(bundle.canManageMeetingsOf(meeting().copy(groupId = 0)))
        assertTrue(bundle.canManageMeetingsOf(arrangement))
        assertTrue(bundle.canManageMeetingsOf(meeting()))
        val all = bundle.copy(canManageAllGroups = true)
        assertEquals(listOf(WHOLE_CONGREGATION_GROUP, group), all.meetingGroupChoices())
        assertTrue(all.canManageMeetingsOf(whole))
        assertTrue(all.canManageMeetingsOf(meeting().copy(groupId = 0)))
        // Two choices: neither is made for the person; the whole congregation is a group like any other.
        assertNull(newFieldServiceMeetingDraft(all.meetingGroupChoices()).groupId)
        val wholeDraft = newFieldServiceMeetingDraft(all.meetingGroupChoices()).copy(groupId = 0, weekday = 7, startTime = "09:30", locationLabel = "Hall")
        assertNull(wholeDraft.problem(repeating = true))
    }

    // ---- Types, monthly meetings and the time entry (plugin 0.1.219) ---------------------

    private val fixture = JSONObject(
        java.nio.file.Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")),
    )
    private val monthlyVectors = fixture.getJSONObject("monthly")

    private fun JSONArray.objects(): List<JSONObject> = List(length()) { getJSONObject(it) }

    private fun JSONObject.repeat(): FieldServiceRepeat = requireNotNull(FieldServiceRepeat.fromWire(getString("repeat")))

    private fun JSONObject.week(): Int? = if (isNull("monthWeek")) null else getInt("monthWeek")

    /** Every date from [from] to [to] the app says the meeting is held on, found one after the other. */
    private fun occurrences(repeat: FieldServiceRepeat, weekday: Int, week: Int?, from: LocalDate, to: LocalDate): List<LocalDate> =
        generateSequence(nextMeetingOccurrence(repeat, weekday, week, from)) { nextMeetingOccurrence(repeat, weekday, week, it.plusDays(1)) }
            .takeWhile { !it.isAfter(to) }
            .toList()

    @Test
    fun theDatesOfAMeetingAreTheFixturesForWeeklyAndMonthly() {
        val vectors = monthlyVectors.getJSONArray("occurrences").objects()
        assertTrue(vectors.size >= 14)
        vectors.forEach { vector ->
            val repeat = vector.repeat()
            val weekday = vector.getInt("weekday")
            val week = vector.week()
            val from = LocalDate.parse(vector.getString("from"))
            val to = LocalDate.parse(vector.getString("to"))
            val dates = vector.getJSONArray("dates").let { list -> List(list.length()) { LocalDate.parse(list.getString(it)) } }
            assertEquals(vector.toString(), dates, occurrences(repeat, weekday, week, from, to))
            // Day by day: the listed dates are the meeting's, and no other day of the window is.
            generateSequence(from) { it.plusDays(1) }.takeWhile { !it.isAfter(to) }.forEach { day ->
                assertEquals("$vector $day", day in dates, isMeetingOccurrence(repeat, weekday, week, day))
            }
        }
        // Without its week a monthly meeting is held on no day, and has no next date.
        assertFalse(isMeetingOccurrence(FieldServiceRepeat.MONTHLY, 6, null, LocalDate.parse("2027-02-06")))
        assertNull(nextMeetingOccurrence(FieldServiceRepeat.MONTHLY, 6, null, LocalDate.parse("2027-02-01")))
        assertNull(nextMeetingOccurrence(FieldServiceRepeat.WEEKLY, 0, null, LocalDate.parse("2027-02-01")))
        assertNull(monthlyMeetingDate(6, 6, java.time.YearMonth.of(2027, 2)))
    }

    @Test
    fun theNextMeetingIsFoundByWholeMonths() {
        val vectors = monthlyVectors.getJSONArray("next").objects()
        assertTrue(vectors.isNotEmpty())
        vectors.forEach { vector ->
            assertEquals(
                vector.toString(),
                LocalDate.parse(vector.getString("date")),
                nextMeetingOccurrence(vector.repeat(), vector.getInt("weekday"), vector.week(), LocalDate.parse(vector.getString("from"))),
            )
        }
        // The first turn WordPress chooses when none is sent: the next meeting on or after today.
        val first = monthlyVectors.getJSONObject("firstTurnDefault")
        assertEquals(
            LocalDate.parse(first.getString("rotationStartDate")),
            nextMeetingOccurrence(first.repeat(), first.getInt("weekday"), first.week(), LocalDate.parse(first.getString("today"))),
        )
        // From the 31st of January the last Saturday of February is next: never "the 31st of February".
        assertEquals(LocalDate.parse("2027-02-27"), nextMeetingOccurrence(FieldServiceRepeat.MONTHLY, 6, 5, LocalDate.parse("2027-01-31")))
    }

    /**
     * Whose turn [date] is, counted on the app's own dates of the meeting: one brother for each
     * date from the first turn on, none before it. (WordPress sends each date's conductor; the
     * app only has to agree with it on which days are the meeting's.)
     */
    private fun turnOn(repeat: FieldServiceRepeat, weekday: Int, week: Int?, start: LocalDate, brothers: Int, date: LocalDate): Int? {
        if (date.isBefore(start)) return null
        return (occurrences(repeat, weekday, week, start, date).size - 1).mod(brothers)
    }

    @Test
    fun theBrothersTurnsFollowTheMeetingsDatesOneBrotherForEachDate() {
        val vectors = monthlyVectors.getJSONArray("turns").objects()
        assertTrue(vectors.any { it.isNull("index") })
        vectors.forEach { vector ->
            val repeat = vector.repeat()
            val weekday = vector.getInt("weekday")
            val week = vector.week()
            val start = LocalDate.parse(vector.getString("rotationStartDate"))
            val date = LocalDate.parse(vector.getString("date"))
            // Each is a date the first-turn picker offers and the problem check accepts.
            assertTrue(vector.toString(), isMeetingOccurrence(repeat, weekday, week, start))
            assertTrue(vector.toString(), isMeetingOccurrence(repeat, weekday, week, date))
            val expected = if (vector.isNull("index")) null else vector.getInt("index")
            assertEquals(vector.toString(), expected, turnOn(repeat, weekday, week, start, vector.getInt("brothers"), date))
        }
    }

    @Test
    fun aStartTimeIsReadAsTheFixtureSaysWordPressReadsIt() {
        val input = fixture.getJSONObject("types").getJSONObject("startTimeInput")
        val accepted = input.getJSONObject("accepted")
        assertTrue(accepted.length() >= 7)
        accepted.keys().forEach { typed -> assertEquals(typed, accepted.getString(typed), normalizedMeetingTime(typed)) }
        input.getJSONArray("refused").let { refused -> List(refused.length()) { refused.getString(it) } }.forEach { typed ->
            assertNull(typed, normalizedMeetingTime(typed))
        }
        // The time dialog stores what WordPress stores, and opens on the time chosen so far.
        assertEquals("08:30", meetingTimeText(8, 30))
        assertEquals("00:05", meetingTimeText(0, 5))
        assertEquals("23:59", meetingTimeText(23, 59))
        assertEquals(8 to 30, meetingTimeDialogStart("830"))
        assertEquals(14 to 0, meetingTimeDialogStart("14:00"))
        assertEquals(9 to 0, meetingTimeDialogStart(""))
        assertEquals(9 to 0, meetingTimeDialogStart("soon"))
        assertEquals("Choose the start time.", MEETING_TIME_MESSAGE)
        assertEquals(MEETING_TIME_MESSAGE, arrangement.draft().copy(startTime = "").problem(repeating = true))
    }

    private val monthly = turns.copy(
        type = FieldServiceMeetingType.AFTERNOON_WITNESSING,
        repeat = FieldServiceRepeat.MONTHLY,
        monthWeek = 1,
        rotationStartDate = "2027-02-06",
    )

    @Test
    fun cartWitnessingIsForOneGroupAndHasNoConductor() {
        val group = FieldServiceMeetingGroup(1, "Group 1")
        val all = FieldServiceMeetingsBundle("2027-01-11", "2027-01-11", "2027-02-21", true, listOf(group), emptyList(), emptyList(), emptyList())
        // The whole congregation is not offered for it, to anyone.
        assertEquals(listOf(group), all.meetingGroupChoices(FieldServiceMeetingType.CART_WITNESSING))
        assertEquals(listOf(WHOLE_CONGREGATION_GROUP, group), all.meetingGroupChoices(FieldServiceMeetingType.AFTERNOON_WITNESSING))
        assertEquals(listOf(group), all.copy(canManageAllGroups = false).meetingGroupChoices(FieldServiceMeetingType.CART_WITNESSING))
        val cart = arrangement.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING)
        // A whole-congregation meeting switched to cart is never moved to a group on its own: it asks for one.
        assertEquals(CART_WITNESSING_GROUP_MESSAGE, cart.copy(groupId = 0).problem(repeating = true))
        assertEquals(CART_WITNESSING_GROUP_MESSAGE, cart.copy(groupId = 0, date = "2027-01-21").problem(oneOff = true))
        assertEquals(CART_WITNESSING_GROUP_MESSAGE, cart.copy(groupId = 0).problem())
        assertEquals(CHOOSE_GROUP_MESSAGE, cart.copy(groupId = null).problem(repeating = true))
        assertNull(cart.problem(repeating = true))
        // What the draft still holds of a rotation is not sent for cart, so it is not checked either.
        assertNull(cart.copy(takesTurns = true, conductorRotation = listOf("elder-1"), rotationStartDate = "2027-01-17").problem(repeating = true))

        // A new cart meeting: its type, and nothing about a conductor whatever the draft holds.
        val created = requireNotNull(
            newFieldServiceMeetingDraft(listOf(group)).copy(
                type = FieldServiceMeetingType.CART_WITNESSING,
                weekday = 6,
                startTime = "09:00",
                locationLabel = "Main Road shops",
                conductorParticipantId = "elder-1",
                takesTurns = true,
                conductorRotation = listOf("elder-1", "servant-2"),
                rotationStartDate = "2027-01-16",
            ).arrangementSave(null).getOrThrow(),
        )
        assertEquals(
            FieldServiceArrangementSave(
                groupId = 1,
                weekday = 6,
                startTime = "09:00",
                locationLabel = "Main Road shops",
                type = FieldServiceMeetingType.CART_WITNESSING,
            ),
            created,
        )
        // A stored meeting that becomes cart sends its type only: WordPress clears the conductor and the rotation.
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, type = FieldServiceMeetingType.CART_WITNESSING),
            turns.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING).arrangementSave(turns).getOrThrow(),
        )
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, type = FieldServiceMeetingType.CART_WITNESSING),
            arrangement.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING, conductorParticipantId = "servant-2").arrangementSave(arrangement).getOrThrow(),
        )
        // A stored cart meeting: a conductor left in the draft is never sent, and back to Midweek names the type and him.
        val storedCart = arrangement.copy(type = FieldServiceMeetingType.CART_WITNESSING, conductorParticipantId = null, conductorName = null)
        assertNull(storedCart.draft().copy(conductorParticipantId = "elder-1").arrangementSave(storedCart).getOrThrow())
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, type = FieldServiceMeetingType.MIDWEEK, conductorParticipantId = Clearable("elder-1")),
            storedCart.draft().copy(type = FieldServiceMeetingType.MIDWEEK, conductorParticipantId = "elder-1").arrangementSave(storedCart).getOrThrow(),
        )
    }

    @Test
    fun aDateOfACartMeetingNeverNamesAConductorAndOnlyAOneOffChangesItsType() {
        val cartDate = meeting().copy(type = FieldServiceMeetingType.CART_WITNESSING, conductorParticipantId = null, conductorName = null)
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, cartDate.draft().type)
        // A conductor left in the draft: nothing to send for it.
        assertNull(cartDate.draft().copy(conductorParticipantId = "elder-1").dateChangeSave(cartDate).getOrThrow())
        assertEquals(
            FieldServiceDateSave(arrangementId = "arr-1", date = "2027-01-16", startTime = "09:30"),
            cartDate.draft().copy(conductorParticipantId = "elder-1", startTime = "930").dateChangeSave(cartDate).getOrThrow(),
        )
        // A date of a repeating meeting keeps its meeting's type: a type in its draft is never sent.
        val weekly = meeting()
        assertNull(weekly.draft().copy(type = FieldServiceMeetingType.AFTERNOON_WITNESSING).dateChangeSave(weekly).getOrThrow())
        // A stored one-off may change type; becoming cart sends the type, and no conductor (WordPress clears him).
        val oneOff = meeting(overrideId = "one-1", arrangementId = null)
        assertEquals(
            FieldServiceDateSave(overrideId = "one-1", rowVersion = 2, type = FieldServiceMeetingType.CART_WITNESSING),
            oneOff.draft().copy(type = FieldServiceMeetingType.CART_WITNESSING).dateChangeSave(oneOff).getOrThrow(),
        )
        assertEquals(
            FieldServiceDateSave(overrideId = "one-1", rowVersion = 2, type = FieldServiceMeetingType.AFTERNOON_WITNESSING, startTime = "14:00"),
            oneOff.draft().copy(type = FieldServiceMeetingType.AFTERNOON_WITNESSING, startTime = "14:00").dateChangeSave(oneOff).getOrThrow(),
        )
        assertNull(oneOff.draft().dateChangeSave(oneOff).getOrThrow())
        // A new one-off names its type only when it is not Midweek, and no conductor for cart.
        val new = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1")))
            .copy(date = "2027-01-21", startTime = "10:00", locationLabel = "Main Road shops", conductorParticipantId = "elder-1")
        assertNull(new.oneOffSave().getOrThrow().type)
        assertEquals(Clearable("elder-1"), new.oneOffSave().getOrThrow().conductorParticipantId)
        val cart = new.copy(type = FieldServiceMeetingType.CART_WITNESSING).oneOffSave().getOrThrow()
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, cart.type)
        assertNull(cart.conductorParticipantId)
        // The headings and questions of a date follow its meeting: monthly, and no conductor for cart.
        val monthlyDate = meeting(overrideId = "ovr-1").copy(repeat = FieldServiceMeetingRepeat.MONTHLY)
        assertEquals("Back to monthly", dateActionLabel(monthlyDate, FieldServiceDateAction.RESTORE))
        assertEquals("Back to the monthly meeting?", dateQuestion(monthlyDate, FieldServiceDateAction.RESTORE).title)
        assertEquals("Back to monthly", dateQuestion(monthlyDate, FieldServiceDateAction.RESTORE).confirmLabel)
        assertTrue(changeDateHeading(monthlyDate).subtitle.endsWith("only. Other months stay as they are."))
        assertTrue(changeDateHeading(meeting()).subtitle.endsWith("only. Other weeks stay as they are."))
        assertTrue(changeDateHeading(monthlyDate.copy(status = FieldServiceMeetingStatus.CANCELLED)).subtitle.endsWith("other months stay as they are."))
        assertTrue(changeDateHeading(monthlyDate.copy(conductorFromRotation = true, conductorAway = true)).subtitle.contains("Alan Elder is away: choose another conductor. Other months stay"))
        val changedCart = meeting(overrideId = "ovr-1").copy(type = FieldServiceMeetingType.CART_WITNESSING)
        assertEquals(
            "This date goes back to the weekly meeting’s time and place. What was changed for it is removed.",
            dateQuestion(changedCart, FieldServiceDateAction.RESTORE).explanation,
        )
        val cancelledCart = changedCart.copy(status = FieldServiceMeetingStatus.CANCELLED)
        assertFalse(dateQuestion(cancelledCart, FieldServiceDateAction.RESTORE).explanation.contains("conductor"))
        assertFalse(dateQuestion(cancelledCart.copy(detailsChanged = false), FieldServiceDateAction.RESTORE).explanation.contains("conductor"))
        assertFalse(dateQuestion(cancelledCart.copy(arrangementId = null), FieldServiceDateAction.RESTORE).explanation.contains("conductor"))
    }

    @Test
    fun aMonthlyMeetingNeedsItsWeekAndAFirstTurnOnOneOfItsDates() {
        val draft = arrangement.draft().copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = null)
        assertEquals(CHOOSE_MONTH_WEEK_MESSAGE, draft.problem(repeating = true))
        assertEquals(CHOOSE_MONTH_WEEK_MESSAGE, draft.copy(monthWeek = 6).problem(repeating = true))
        assertEquals(CHOOSE_MONTH_WEEK_MESSAGE, draft.arrangementSave(arrangement).exceptionOrNull()?.message)
        assertNull(draft.copy(monthWeek = 5).problem(repeating = true))
        // The week is asked for before the day, as the form shows them.
        assertEquals(CHOOSE_MONTH_WEEK_MESSAGE, draft.copy(weekday = null).problem(repeating = true))
        assertEquals(CHOOSE_WEEKDAY_MESSAGE, draft.copy(weekday = null, monthWeek = 1).problem(repeating = true))
        // A week kept while Weekly is chosen is no problem and no part of the meeting.
        assertNull(arrangement.draft().copy(monthWeek = 9).problem(repeating = true))
        assertNull(arrangement.draft().copy(monthWeek = 3).patternWeek)
        // A first turn: only on a date of the meeting. 2027-02-13 is the second Saturday.
        val turning = monthly.draft()
        assertNull(turning.problem(repeating = true))
        assertEquals(firstTurnProblem(FieldServiceRepeat.MONTHLY, 6, 1), turning.copy(rotationStartDate = "2027-02-13").problem(repeating = true))
        assertEquals("The first turn must be on the first Saturday of a month.", firstTurnProblem(FieldServiceRepeat.MONTHLY, 6, 1, Locale.ENGLISH))
        assertEquals("The first turn must be on the last Sunday of a month.", firstTurnProblem(FieldServiceRepeat.MONTHLY, 7, 5, Locale.ENGLISH))
        assertEquals("The first turn must be on a Saturday.", firstTurnProblem(FieldServiceRepeat.WEEKLY, 6, null, Locale.ENGLISH))
        assertNull(turning.copy(rotationStartDate = "2027-03-06").problem(repeating = true))
        assertNull(turning.copy(monthWeek = 5, rotationStartDate = "2027-02-27").problem(repeating = true))
    }

    @Test
    fun typeRepeatAndWeekAreSentOnlyWhenTheyChanged() {
        val opened = arrangement.draft()
        assertEquals(FieldServiceMeetingType.MIDWEEK, opened.type)
        assertEquals(FieldServiceRepeat.WEEKLY, opened.repeat)
        assertNull(opened.monthWeek)
        // The type alone.
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, type = FieldServiceMeetingType.AFTERNOON_WITNESSING),
            opened.copy(type = FieldServiceMeetingType.AFTERNOON_WITNESSING).arrangementSave(arrangement).getOrThrow(),
        )
        // Weekly to monthly: the repeat and its week.
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("1")),
            opened.withRepeat(FieldServiceRepeat.MONTHLY, opened).arrangementSave(arrangement).getOrThrow(),
        )
        val stored = arrangement.copy(type = FieldServiceMeetingType.AFTERNOON_WITNESSING, repeat = FieldServiceRepeat.MONTHLY, monthWeek = 1)
        val monthlyOpened = stored.draft()
        assertEquals(1, monthlyOpened.monthWeek)
        // Another week of the month: the week alone.
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, monthWeek = Clearable("5")),
            monthlyOpened.withMonthWeek(5, monthlyOpened).arrangementSave(stored).getOrThrow(),
        )
        // Back to weekly: the repeat, and the week cleared.
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, repeat = FieldServiceRepeat.WEEKLY, monthWeek = Clearable(null)),
            monthlyOpened.withRepeat(FieldServiceRepeat.WEEKLY, monthlyOpened).arrangementSave(stored).getOrThrow(),
        )
        // Back to Midweek is a change that is named.
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, type = FieldServiceMeetingType.MIDWEEK),
            monthlyOpened.copy(type = FieldServiceMeetingType.MIDWEEK).arrangementSave(stored).getOrThrow(),
        )
        // Something else only: none of the three.
        val time = requireNotNull(monthlyOpened.copy(startTime = "15:00").arrangementSave(stored).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, startTime = "15:00"), time)
        assertNull(monthlyOpened.arrangementSave(stored).getOrThrow())
        // A new meeting: Midweek and weekly are what WordPress takes when nothing is said, so nothing is said.
        val new = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1"))).copy(weekday = 6, startTime = "14:00", locationLabel = "Hall")
        val plain = requireNotNull(new.arrangementSave(null).getOrThrow())
        assertNull(plain.type)
        assertNull(plain.repeat)
        assertNull(plain.monthWeek)
        // A week left from looking at Monthly is not sent for a weekly meeting.
        val looked = requireNotNull(new.withRepeat(FieldServiceRepeat.MONTHLY, new).withRepeat(FieldServiceRepeat.WEEKLY, new).arrangementSave(null).getOrThrow())
        assertEquals(plain, looked)
        val newMonthly = requireNotNull(new.withRepeat(FieldServiceRepeat.MONTHLY, new).withMonthWeek(4, new).arrangementSave(null).getOrThrow())
        assertEquals(FieldServiceRepeat.MONTHLY, newMonthly.repeat)
        assertEquals(Clearable("4"), newMonthly.monthWeek)
        assertNull(newMonthly.type)
    }

    @Test
    fun aChangedPatternLeavesTheFirstTurnToWordPress() {
        val opened = turns.draft()
        // Weekly to monthly, the list untouched: only the pattern. WordPress moves the first turn
        // to the next meeting and keeps the brother due next.
        val toMonthly = opened.withRepeat(FieldServiceRepeat.MONTHLY, opened)
        // 2027-01-16 is the third Saturday: not a first Saturday, so the first turn shown is cleared.
        assertNull(toMonthly.rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("1")),
            toMonthly.arrangementSave(turns).getOrThrow(),
        )
        // The third Saturday of the month: the first turn the meeting has (2027-01-16) is one of
        // its dates too. The person did not choose it for the new pattern and WordPress moves the
        // first turn to the next meeting, so the form must not go on showing it: what is shown is
        // what is saved.
        val third = opened.copy(monthWeek = 3).withRepeat(FieldServiceRepeat.MONTHLY, opened)
        assertEquals(3, third.monthWeek)
        assertTrue(third.occursOn(LocalDate.parse("2027-01-16")))
        assertNull(third.rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("3")),
            third.arrangementSave(turns).getOrThrow(),
        )
        // With another list too: the list without a date, and WordPress starts at the next meeting.
        assertEquals(
            FieldServiceArrangementSave(
                id = "arr-1",
                rowVersion = 3,
                repeat = FieldServiceRepeat.MONTHLY,
                monthWeek = Clearable("3"),
                conductorRotation = listOf("servant-2", "elder-1"),
            ),
            third.copy(conductorRotation = listOf("servant-2", "elder-1")).arrangementSave(turns).getOrThrow(),
        )
        // He chooses that very date for the new pattern: it is shown, so it is sent, with the list.
        val thirdChosen = third.copy(rotationStartDate = "2027-01-16")
        assertEquals(
            FieldServiceArrangementSave(
                id = "arr-1",
                rowVersion = 3,
                repeat = FieldServiceRepeat.MONTHLY,
                monthWeek = Clearable("3"),
                conductorRotation = listOf("elder-1", "servant-2"),
                rotationStartDate = "2027-01-16",
            ),
            thirdChosen.arrangementSave(turns).getOrThrow(),
        )
        // Monthly to weekly on the same day always meets this: every monthly date is a weekly one.
        // A first Saturday rotation that begins on 2027-03-06, made weekly: the form says the next
        // meeting, and only the pattern is sent.
        val march = monthly.copy(rotationStartDate = "2027-03-06")
        val marchOpened = march.draft()
        val madeWeekly = marchOpened.withRepeat(FieldServiceRepeat.WEEKLY, marchOpened)
        assertTrue(madeWeekly.occursOn(LocalDate.parse("2027-03-06")))
        assertNull(madeWeekly.rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, repeat = FieldServiceRepeat.WEEKLY, monthWeek = Clearable(null)),
            madeWeekly.arrangementSave(march).getOrThrow(),
        )
        // And the other way: a weekly rotation that begins on a first Saturday, made monthly (first).
        val weeklyMarch = turns.copy(rotationStartDate = "2027-03-06")
        val weeklyMarchOpened = weeklyMarch.draft()
        val madeMonthly = weeklyMarchOpened.withRepeat(FieldServiceRepeat.MONTHLY, weeklyMarchOpened)
        assertNull(madeMonthly.rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, repeat = FieldServiceRepeat.MONTHLY, monthWeek = Clearable("1")),
            madeMonthly.arrangementSave(weeklyMarch).getOrThrow(),
        )
        // Back to Weekly: the meeting's own first turn is shown again, and nothing is sent.
        val weeklyAgain = madeMonthly.withRepeat(FieldServiceRepeat.WEEKLY, weeklyMarchOpened)
        assertEquals("2027-03-06", weeklyAgain.rotationStartDate)
        assertNull(weeklyAgain.arrangementSave(weeklyMarch).getOrThrow())
        // A first turn shown on a changed pattern is never left unsent, however the draft came by it.
        val shown = requireNotNull(weeklyMarchOpened.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 1).arrangementSave(weeklyMarch).getOrThrow())
        assertEquals(listOf("elder-1", "servant-2"), shown.conductorRotation)
        assertEquals("2027-03-06", shown.rotationStartDate)
        // A first turn chosen for the new pattern is sent, with the list.
        assertEquals(
            FieldServiceArrangementSave(
                id = "arr-1",
                rowVersion = 3,
                repeat = FieldServiceRepeat.MONTHLY,
                monthWeek = Clearable("1"),
                conductorRotation = listOf("elder-1", "servant-2"),
                rotationStartDate = "2027-03-06",
            ),
            toMonthly.copy(rotationStartDate = "2027-03-06").arrangementSave(turns).getOrThrow(),
        )
        // Another list on another pattern: the list without a first turn of the old pattern.
        assertEquals(
            FieldServiceArrangementSave(
                id = "arr-1",
                rowVersion = 3,
                repeat = FieldServiceRepeat.MONTHLY,
                monthWeek = Clearable("1"),
                conductorRotation = listOf("servant-2", "elder-1"),
            ),
            toMonthly.copy(conductorRotation = listOf("servant-2", "elder-1")).arrangementSave(turns).getOrThrow(),
        )
        // Another week of a monthly rotation behaves the same.
        val monthlyOpened = monthly.draft()
        val last = monthlyOpened.withMonthWeek(5, monthlyOpened)
        assertNull(last.rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, monthWeek = Clearable("5")),
            last.arrangementSave(monthly).getOrThrow(),
        )
    }

    @Test
    fun switchingRepeatsAndBackSendsNoRotation() {
        val opened = turns.draft()
        // Weekly, Monthly, Weekly again with nothing else changed.
        val looked = opened.withRepeat(FieldServiceRepeat.MONTHLY, opened)
        assertNull(looked.rotationStartDate)
        val back = looked.withRepeat(FieldServiceRepeat.WEEKLY, opened)
        // The first turn the meeting has is put back, so the form is as it was opened.
        assertEquals("2027-01-16", back.rotationStartDate)
        assertTrue(back.sameAs(opened))
        // Nothing changed: no save at all, so no conductorRotation and no rotationStartDate.
        assertNull(back.arrangementSave(turns).getOrThrow())
        // With something else changed too, still no rotation key.
        val withTime = requireNotNull(back.copy(startTime = "09:00").arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, startTime = "09:00"), withTime)
        assertNull(withTime.conductorRotation)
        assertNull(withTime.rotationStartDate)

        // The same for Day: Saturday, Sunday, Saturday.
        val sunday = opened.withWeekday(7, opened)
        assertNull(sunday.rotationStartDate)
        val saturday = sunday.withWeekday(6, opened)
        assertEquals("2027-01-16", saturday.rotationStartDate)
        assertNull(saturday.arrangementSave(turns).getOrThrow())

        // And for the week of a monthly meeting: first, last, first.
        val monthlyOpened = monthly.draft()
        val firstAgain = monthlyOpened.withMonthWeek(5, monthlyOpened).withMonthWeek(1, monthlyOpened)
        assertEquals("2027-02-06", firstAgain.rotationStartDate)
        assertNull(firstAgain.arrangementSave(monthly).getOrThrow())

        // A first turn the person chose for Saturdays does not fit Sundays: back on Saturday the
        // meeting's own first turn is shown, and nothing is sent.
        val chosen = opened.copy(rotationStartDate = "2027-01-23").withWeekday(7, opened).withWeekday(6, opened)
        assertEquals("2027-01-16", chosen.rotationStartDate)
        assertNull(chosen.arrangementSave(turns).getOrThrow())
        // A first turn the person chose that fits every pattern he looked at is kept, and sent as his change.
        val kept = opened.copy(rotationStartDate = "2027-02-06").withRepeat(FieldServiceRepeat.MONTHLY, opened).withRepeat(FieldServiceRepeat.WEEKLY, opened)
        // 2027-02-06 is a first Saturday and a Saturday: it fits both, so it is never replaced.
        assertEquals("2027-02-06", kept.rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, conductorRotation = listOf("elder-1", "servant-2"), rotationStartDate = "2027-02-06"),
            kept.arrangementSave(turns).getOrThrow(),
        )
    }

    @Test
    fun tappingTheChosenOptionAgainKeepsAChosenFirstTurn() {
        // A weekly Saturday rotation that begins on 2027-03-06 (a first Saturday), made monthly:
        // its own first turn is cleared, then the person chooses the same date again.
        val weeklyMarch = turns.copy(rotationStartDate = "2027-03-06")
        val opened = weeklyMarch.draft()
        val chosen = opened.withRepeat(FieldServiceRepeat.MONTHLY, opened).copy(rotationStartDate = "2027-03-06")
        // Saturday, Monthly and First are each tapped again: the pattern does not change, nor the date.
        val sameDay = chosen.withWeekday(6, opened)
        assertEquals("2027-03-06", sameDay.rotationStartDate)
        assertEquals("2027-03-06", chosen.withRepeat(FieldServiceRepeat.MONTHLY, opened).rotationStartDate)
        assertEquals("2027-03-06", chosen.withMonthWeek(1, opened).rotationStartDate)
        assertEquals(
            FieldServiceArrangementSave(
                id = "arr-1",
                rowVersion = 3,
                repeat = FieldServiceRepeat.MONTHLY,
                monthWeek = Clearable("1"),
                conductorRotation = listOf("elder-1", "servant-2"),
                rotationStartDate = "2027-03-06",
            ),
            sameDay.arrangementSave(weeklyMarch).getOrThrow(),
        )
    }

    @Test
    fun cartAndBackKeepsTheConductor() {
        val opened = turns.draft()
        // Cart Witnessing chosen by mistake: only the type changes; the draft keeps the brothers.
        val cart = opened.copy(type = FieldServiceMeetingType.CART_WITNESSING)
        assertTrue(cart.takesTurns)
        assertEquals(listOf("elder-1", "servant-2"), cart.conductorRotation)
        assertEquals("2027-01-16", cart.rotationStartDate)
        // Midweek again, then another time: the save has the time only, no conductor key.
        val back = cart.copy(type = FieldServiceMeetingType.MIDWEEK)
        assertTrue(back.sameAs(opened))
        assertNull(back.arrangementSave(turns).getOrThrow())
        val save = requireNotNull(back.copy(startTime = "09:00").arrangementSave(turns).getOrThrow())
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, startTime = "09:00"), save)
        assertNull(save.conductorParticipantId)
        assertNull(save.conductorRotation)
        assertNull(save.rotationStartDate)
        assertNull(save.type)
        // The same with one brother.
        val one = arrangement.draft()
        val oneBack = one.copy(type = FieldServiceMeetingType.CART_WITNESSING).copy(type = FieldServiceMeetingType.MIDWEEK, startTime = "09:00")
        assertEquals("elder-1", oneBack.conductorParticipantId)
        assertEquals(FieldServiceArrangementSave(id = "arr-1", rowVersion = 3, startTime = "09:00"), oneBack.arrangementSave(arrangement).getOrThrow())
        // The whole congregation is not changed by a look at cart either: it is chosen again afterwards.
        val whole = one.copy(groupId = 0)
        assertEquals(0, whole.copy(type = FieldServiceMeetingType.CART_WITNESSING).copy(type = FieldServiceMeetingType.MIDWEEK).groupId)
    }

    @Test
    fun monthlyStartsOnTheFirstWeekAndRemembersItsWeek() {
        // A new meeting: choosing Monthly gives the first week at once.
        val new = newFieldServiceMeetingDraft(listOf(FieldServiceMeetingGroup(1, "Group 1")))
        assertNull(new.monthWeek)
        val chosen = new.withRepeat(FieldServiceRepeat.MONTHLY, new)
        assertEquals(FieldServiceRepeat.MONTHLY, chosen.repeat)
        assertEquals(1, chosen.monthWeek)
        assertEquals(1, chosen.patternWeek)
        // A stored weekly meeting too.
        val weekly = arrangement.draft()
        assertEquals(1, weekly.withRepeat(FieldServiceRepeat.MONTHLY, weekly).monthWeek)
        // Monthly (third), Weekly, Monthly: third again.
        val third = chosen.withMonthWeek(3, new)
        val asWeekly = third.withRepeat(FieldServiceRepeat.WEEKLY, new)
        assertEquals(3, asWeekly.monthWeek)
        assertNull(asWeekly.patternWeek)
        assertEquals(3, asWeekly.withRepeat(FieldServiceRepeat.MONTHLY, new).monthWeek)
        // A stored monthly meeting opens on the week it has, and comes back to it.
        val stored = arrangement.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 4).draft()
        assertEquals(4, stored.withRepeat(FieldServiceRepeat.WEEKLY, stored).withRepeat(FieldServiceRepeat.MONTHLY, stored).monthWeek)
    }

    @Test
    fun aDraftIsComparedAndBroughtUpToDateWithItsTypeRepeatAndWeek() {
        val opened = arrangement.draft()
        assertFalse(opened.sameAs(opened.copy(type = FieldServiceMeetingType.CART_WITNESSING)))
        assertFalse(opened.sameAs(opened.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 1)))
        assertFalse(opened.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 1).sameAs(opened.copy(repeat = FieldServiceRepeat.MONTHLY, monthWeek = 2)))
        // A week only remembered while Weekly is chosen is no difference.
        assertTrue(opened.sameAs(opened.copy(monthWeek = 3)))
        // Someone else made it a monthly Afternoon Witnessing meeting meanwhile; the person typed a place.
        val now = opened.copy(type = FieldServiceMeetingType.AFTERNOON_WITNESSING, repeat = FieldServiceRepeat.MONTHLY, monthWeek = 2)
        val rebased = opened.copy(locationLabel = "Hall B", monthWeek = 3).rebasedOnto(opened, now)
        assertEquals(FieldServiceMeetingType.AFTERNOON_WITNESSING, rebased.type)
        assertEquals(FieldServiceRepeat.MONTHLY, rebased.repeat)
        assertEquals(2, rebased.monthWeek)
        assertEquals("Hall B", rebased.locationLabel)
        // What the person changed stays: his type, and his week.
        val typed = opened.copy(type = FieldServiceMeetingType.CART_WITNESSING).withRepeat(FieldServiceRepeat.MONTHLY, opened).withMonthWeek(5, opened)
        val kept = typed.rebasedOnto(opened, now)
        assertEquals(FieldServiceMeetingType.CART_WITNESSING, kept.type)
        assertEquals(FieldServiceRepeat.MONTHLY, kept.repeat)
        assertEquals(5, kept.monthWeek)
        // He went back to weekly while it was monthly: weekly stays, with no week of its own.
        val monthlyOpened = now
        val weeklyTyped = monthlyOpened.withRepeat(FieldServiceRepeat.WEEKLY, monthlyOpened).rebasedOnto(monthlyOpened, monthlyOpened.copy(monthWeek = 4))
        assertEquals(FieldServiceRepeat.WEEKLY, weeklyTyped.repeat)
        assertNull(weeklyTyped.patternWeek)
    }
}
