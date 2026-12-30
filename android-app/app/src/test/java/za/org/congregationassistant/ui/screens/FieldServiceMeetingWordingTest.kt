package za.org.congregationassistant.ui.screens

import java.nio.file.Files
import java.time.LocalDate
import java.time.YearMonth
import java.util.Locale
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingRepeat
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingType
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceTurnEvent
import za.org.congregationassistant.data.FieldServiceTurnSkip
import za.org.congregationassistant.data.GroupTurnsFixture
import za.org.congregationassistant.data.GroupTurnsFixture.turnsDate
import za.org.congregationassistant.data.GroupTurnsFixture.turnsMeeting
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.ui.FieldServiceDateAction
import za.org.congregationassistant.ui.fieldServiceMeetingProblem

/**
 * The text the app shows for meeting types, monthly meetings and the schedule PDF is, word for
 * word, the "wording" of contracts/fixtures/mobile-field-service-meetings-v1.json. The
 * WordPress page's tests compare its own text with the same values, so the two say the same.
 */
class FieldServiceMeetingWordingTest {
    private val fixture = JSONObject(
        Files.readString(MeetingsContractHarness.findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")),
    )
    private val wording = fixture.getJSONObject("wording")
    private val weekly = FieldServiceRepeat.WEEKLY
    private val monthly = FieldServiceRepeat.MONTHLY
    private val english = Locale.ENGLISH

    private fun text(vararg path: String): String {
        val owner = path.dropLast(1).fold(wording) { json, key -> json.getJSONObject(key) }
        return owner.getString(path.last())
    }

    /** A fixture sentence with its placeholders filled in. */
    private fun filled(text: String, vararg values: Pair<String, String>): String =
        values.fold(text) { sentence, (name, value) -> sentence.replace("{$name}", value) }.also { sentence ->
            assertFalse("A placeholder is left in: $sentence", sentence.contains("{"))
        }

    private fun word(repeat: FieldServiceRepeat): String = repeat.wire

    private fun weeks(repeat: FieldServiceRepeat): String = text("weeks", repeat.wire)

    private fun details(cart: Boolean): String = text("details", if (cart) "cart" else "default")

    @Test
    fun theLabelsOfTheControlsAreTheFixtures() {
        val labels = fixture.getJSONObject("types").getJSONObject("labels")
        FieldServiceMeetingType.entries.forEach { type -> assertEquals(labels.getString(type.wire), type.label) }
        assertEquals(FieldServiceMeetingType.entries.map { labels.getString(it.wire) }, MEETING_TYPE_NAMES)
        assertEquals(text("fieldLabels", "type"), MEETING_TYPE_HEADING)
        assertEquals(text("fieldLabels", "repeats"), MEETING_REPEATS_HEADING)
        assertEquals(text("fieldLabels", "monthWeek"), MEETING_MONTH_WEEK_HEADING)
        assertEquals(text("fieldLabels", "day"), MEETING_DAY_HEADING)
        assertEquals(text("fieldLabels", "startTime"), MEETING_START_TIME_HEADING)
        // The switcher's order is the enum's: Weekly first.
        assertEquals(FieldServiceRepeat.entries.map { text("repeats", it.wire) }, MEETING_REPEAT_NAMES)
        val weekLabels = fixture.getJSONObject("monthly").getJSONObject("monthWeekLabels")
        assertEquals((1..5).map { weekLabels.getString(it.toString()) }, MONTH_WEEK_NAMES)
        (1..5).forEach { week -> assertEquals(weekLabels.getString(week.toString()), monthWeekName(week)) }
    }

    @Test
    fun aRepeatingMeetingIsNamedAsTheFixtureNamesIt() {
        assertEquals(filled(text("repeatLabel", "weekly"), "weekday" to "Saturday"), repeatLabel(weekly, 6, null, english))
        assertEquals(
            filled(text("repeatLabel", "monthly"), "Position" to "First", "weekday" to "Saturday"),
            repeatLabel(monthly, 6, 1, english),
        )
        assertEquals(
            filled(text("repeatLabel", "monthly"), "Position" to "Last", "weekday" to "Sunday"),
            repeatLabel(monthly, 7, 5, english),
        )
        val arrangement = FieldServiceArrangement(
            "arr", 1, 1, "Group 1", 6, "14:00", "Kingdom Hall", null, null, null, null,
            repeat = monthly,
            monthWeek = 1,
        )
        assertEquals("First Saturday of the month", arrangement.repeatLabel(english))
        assertEquals("First Saturday of the month at 14:00", arrangement.whenLabel(english))
        assertEquals(text("repeatingHeading"), REPEATING_MEETINGS_HEADING)
        assertEquals(text("emptySection"), NO_REPEATING_MEETINGS_OF_TYPE)
        assertEquals(text("addRepeating"), ADD_REPEATING_MEETING_LABEL)
    }

    @Test
    fun titlesNoticesAndQuestionsSayWeeklyOrMonthly() {
        listOf(weekly, monthly).forEach { repeat ->
            assertEquals(text("editTitle", repeat.wire), editRepeatingMeetingTitle(repeat))
            assertEquals(text("added", repeat.wire), repeatingMeetingAddedNotice(repeat))
            assertEquals(text("saved", repeat.wire), repeatingMeetingSavedNotice(repeat))
            assertEquals(text("retired", repeat.wire), repeatingMeetingRetiredNotice(repeat))
            assertEquals(text("retireQuestion", repeat.wire), retireRepeatingMeetingQuestion(repeat))
            assertEquals(text("rotationExplanation", repeat.wire), rotationExplanation(repeat))
            assertEquals(filled(text("rotationLine", repeat.wire), "date" to "Sat 6 Feb"), rotationFirstTurnLine(repeat, "Sat 6 Feb"))
            assertEquals(text("backLabel", repeat.wire), backToMeetingLabel(repeat))
            assertEquals(filled(text("backQuestion"), "repeat" to word(repeat)), backToMeetingQuestion(repeat))
            assertEquals(filled(text("backNotice"), "repeat" to word(repeat)), backToMeetingNotice(repeat))
            assertEquals(filled(text("oneDate"), "date" to "Sat 6 Feb", "weeks" to weeks(repeat)), oneDateLine("Sat 6 Feb", repeat))
            assertEquals(
                filled(text("oneDateRestore"), "date" to "Sat 6 Feb", "weeks" to weeks(repeat)),
                oneDateRestoreLine("Sat 6 Feb", repeat),
            )
            listOf(false, true).forEach { cart ->
                assertEquals(
                    filled(text("backExplanation"), "repeat" to word(repeat), "details" to details(cart)),
                    backToMeetingExplanation(repeat, cart),
                )
                assertEquals(
                    filled(text("restoreAsNow"), "repeat" to word(repeat), "details" to details(cart)),
                    restoreAsNowExplanation(repeat, cart),
                )
            }
        }
        assertEquals(text("retireExplanation"), RETIRE_REPEATING_MEETING_EXPLANATION)
        assertEquals(text("restoreKeepsChanges"), restoreKeepsChangesExplanation(cart = false))
        assertEquals(text("restoreKeepsChangesCart"), restoreKeepsChangesExplanation(cart = true))
        // The away line is the one-date sentence with who is away said in between.
        val away = oneDateAwayLine("Sat 6 Feb", monthly, " Alan Elder ")
        assertEquals("Sat 6 Feb only. Alan Elder is away: choose another conductor. Other months stay as they are.", away)
        assertEquals(oneDateLine("Sat 6 Feb", monthly), away.replace("Alan Elder is away: choose another conductor. ", ""))
        assertTrue(oneDateAwayLine("Sat 6 Feb", weekly, null).contains("The brother whose turn it is is away"))
    }

    @Test
    fun theProblemsTheFormSaysAreTheFixtures() {
        assertEquals(filled(text("firstTurnProblem", "weekly"), "weekday" to "Saturday"), firstTurnProblem(weekly, 6, null, english))
        assertEquals(
            filled(text("firstTurnProblem", "monthly"), "position" to "first", "weekday" to "Saturday"),
            firstTurnProblem(monthly, 6, 1, english),
        )
        assertEquals(
            filled(text("firstTurnProblem", "monthly"), "position" to "last", "weekday" to "Sunday"),
            firstTurnProblem(monthly, 7, 5, english),
        )
        assertEquals(text("missingWeek"), CHOOSE_MONTH_WEEK_MESSAGE)
        assertEquals(text("cartLine"), CART_WITNESSING_LINE)
        assertEquals(text("cartGroupProblem"), CART_WITNESSING_GROUP_MESSAGE)
        assertEquals(text("tooMany"), TOO_MANY_MEETINGS_MESSAGE)
        // The limit is said in WordPress's own sentence, which is the fixture's; the app's own only without one.
        assertEquals(text("tooMany"), fieldServiceMeetingProblem(ApiException(409, "clm_too_many_arrangements", text("tooMany"))))
        assertEquals(text("tooMany"), fieldServiceMeetingProblem(ApiException(409, "too_many_arrangements", " ")))
        // The cart group sentence is also what WordPress answers, so a refusal reads the same as the form.
        assertEquals(text("cartGroupProblem"), fieldServiceMeetingProblem(ApiException(403, "clm_group_forbidden", text("cartGroupProblem"))))
    }

    @Test
    fun theExportDialogSaysWhatTheWordPressPageSaysExceptForItsAction() {
        assertEquals(text("export", "button"), EXPORT_MEETINGS_PDF_LABEL)
        assertEquals(text("export", "title"), EXPORT_MEETINGS_PDF_TITLE)
        assertEquals(text("export", "starting"), EXPORT_MEETINGS_STARTING_HEADING)
        assertEquals(text("export", "months"), EXPORT_MEETINGS_MONTHS_HEADING)
        val choices = wording.getJSONObject("export").getJSONArray("monthChoices")
        assertEquals(List(choices.length()) { choices.getString(it) }, EXPORT_MEETINGS_MONTH_CHOICES)
        assertEquals(text("export", "explanation"), EXPORT_MEETINGS_EXPLANATION)
        // WordPress downloads the PDF; the phone shares it.
        assertEquals(text("export", "action", "android"), EXPORT_MEETINGS_SHARE_LABEL)
        assertEquals("Share PDF", EXPORT_MEETINGS_SHARE_LABEL)
        // As many lengths as the fixture's schedulePdf section offers.
        assertEquals(fixture.getJSONObject("schedulePdf").getJSONArray("monthCounts").length(), EXPORT_MEETINGS_MONTH_CHOICES.size)
    }

    @Test
    fun thePdfStartsThisMonthOrOneOfTheNextFiveNeverEarlier() {
        val today = LocalDate.parse("2027-01-20")
        val months = fieldServiceMeetingsExportStartMonths(today)
        assertEquals(
            listOf("2027-01", "2027-02", "2027-03", "2027-04", "2027-05", "2027-06").map { YearMonth.parse(it) },
            months,
        )
        // Never last month: the PDF only looks forward, and WordPress refuses a period that is past.
        assertFalse(YearMonth.parse("2026-12") in months)
        assertEquals(YearMonth.from(today), months.first())
        // The public talks export offers last month; this one must not be built from it.
        assertTrue(YearMonth.parse("2026-12") in publicTalkExportStartMonths(today))
        // Over a year end, on the last day of a month.
        assertEquals(
            listOf("2026-11", "2026-12", "2027-01", "2027-02", "2027-03", "2027-04").map { YearMonth.parse(it) },
            fieldServiceMeetingsExportStartMonths(LocalDate.parse("2026-11-30")),
        )
        assertEquals("this month and the next five", fixture.getJSONObject("schedulePdf").getString("startMonthsOffered"))
    }

    @Test
    fun theScreensShowThoseTextsForADateOfAWeeklyAMonthlyAndACartMeeting() {
        fun date(repeat: FieldServiceMeetingRepeat, type: FieldServiceMeetingType, cancelled: Boolean = false, detailsChanged: Boolean = true) =
            FieldServiceMeeting(
                key = "arr|2027-02-06",
                arrangementId = "arr",
                overrideId = "ovr-1",
                rowVersion = 2,
                date = "2027-02-06",
                status = if (cancelled) FieldServiceMeetingStatus.CANCELLED else FieldServiceMeetingStatus.SCHEDULED,
                changed = true,
                detailsChanged = detailsChanged,
                groupId = 1,
                groupName = "Group 1",
                startTime = "14:00",
                locationLabel = "Kingdom Hall",
                conductorParticipantId = null,
                conductorName = null,
                zoomUrl = null,
                locationNotes = null,
                type = type,
                repeat = repeat,
            )
        val day = friendlyDate("2027-02-06")
        listOf(FieldServiceMeetingRepeat.WEEKLY to weekly, FieldServiceMeetingRepeat.MONTHLY to monthly).forEach { (meetingRepeat, repeat) ->
            FieldServiceMeetingType.entries.forEach { type ->
                val cart = type == FieldServiceMeetingType.CART_WITNESSING
                val changed = date(meetingRepeat, type)
                assertEquals(repeat, meetingRepeat.ofMeeting)
                // The button, its question and its explanation.
                assertEquals(text("backLabel", repeat.wire), dateActionLabel(changed, FieldServiceDateAction.RESTORE))
                val back = dateQuestion(changed, FieldServiceDateAction.RESTORE)
                assertEquals(filled(text("backQuestion"), "repeat" to word(repeat)), back.title)
                assertEquals(filled(text("backExplanation"), "repeat" to word(repeat), "details" to details(cart)), back.explanation)
                assertEquals(text("backLabel", repeat.wire), back.confirmLabel)
                // A cancelled date: with its own changes, or as the meeting is now.
                assertEquals(
                    text(if (cart) "restoreKeepsChangesCart" else "restoreKeepsChanges"),
                    dateQuestion(date(meetingRepeat, type, cancelled = true), FieldServiceDateAction.RESTORE).explanation,
                )
                assertEquals(
                    filled(text("restoreAsNow"), "repeat" to word(repeat), "details" to details(cart)),
                    dateQuestion(date(meetingRepeat, type, cancelled = true, detailsChanged = false), FieldServiceDateAction.RESTORE).explanation,
                )
                // The editor of one date.
                assertEquals(filled(text("oneDate"), "date" to day, "weeks" to weeks(repeat)), changeDateHeading(changed).subtitle)
                assertEquals(
                    filled(text("oneDateRestore"), "date" to day, "weeks" to weeks(repeat)),
                    changeDateHeading(date(meetingRepeat, type, cancelled = true)).subtitle,
                )
            }
        }
        // A one-off has no meeting to go back to: its button keeps its own word.
        val oneOff = date(FieldServiceMeetingRepeat.ONCE, FieldServiceMeetingType.MIDWEEK, cancelled = true).copy(arrangementId = null)
        assertEquals("Restore", dateActionLabel(oneOff, FieldServiceDateAction.RESTORE))
        // The type above a dated meeting, in capitals.
        assertEquals("CART WITNESSING", meetingTypeLabel(FieldServiceMeetingType.CART_WITNESSING))
        assertEquals("MIDWEEK", meetingTypeLabel(FieldServiceMeetingType.MIDWEEK))
        assertEquals("AFTERNOON WITNESSING", meetingTypeLabel(FieldServiceMeetingType.AFTERNOON_WITNESSING))
        assertEquals(
            listOf("type-heading:midweek", "type-heading:cart_witnessing", "type-heading:afternoon_witnessing"),
            FieldServiceMeetingType.entries.map(::meetingTypeHeadingTag),
        )
    }

    @Test
    fun theTextsOnlyThePhoneHasAreAsAgreed() {
        // The time dialog: a button, never a field that needs a ":" key.
        assertEquals("Start time", MEETING_START_TIME_HEADING)
        assertEquals("Choose a time", CHOOSE_MEETING_TIME_LABEL)
        assertEquals("Choose the start time.", MEETING_TIME_MESSAGE)
        assertEquals("Not chosen: the first turn is the next meeting.", ROTATION_NEXT_MEETING_LINE)
        val dialogs = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/FieldServiceMeetingDialogs.kt"),
        )
        val timeField = dialogs.substringAfter("internal fun MeetingTimeField(").substringBefore("private fun FieldServiceMeetingExportPdfDialog(")
        assertTrue(timeField.contains("TimeInput(state = pickerState)"))
        assertTrue(timeField.contains("is24Hour = true"))
        // The boxes open the keyboard at once, so this is a dialog people type into: it keeps
        // itself above the keyboard and its boxes scroll, so OK can be reached with large text.
        // A plain dialog is left to Android, which can put OK under the keyboard.
        assertTrue(timeField.contains("FormAlertDialog("))
        assertTrue(timeField.contains("ScrollingDialogBody(problem = null) {"))
        assertFalse(Regex("""(?<!Form)AlertDialog\(""").containsMatchIn(timeField))
        assertFalse(timeField.contains("secureDialogProperties("))
        assertTrue(timeField.contains("Text(\"OK\")"))
        assertTrue(timeField.contains("Text(\"Cancel\")"))
        assertTrue(timeField.contains("onPick(meetingTimeText(pickerState.hour, pickerState.minute))"))
        // No start-time text field is left, and so no number keyboard that may lack a ":" key.
        assertFalse(dialogs.contains("KeyboardType.Number"))
        // What is typed in an editor is kept under what it edits, and with nothing else: saved
        // state is found by its place in the app, so the whole editor sits under that key and a
        // draft Android kept for one meeting is never restored into another.
        val editor = dialogs.substringAfter("private fun FieldServiceMeetingEditDialog(").substringBefore("private fun MeetingGroupChoice(")
        listOf("RebasingFormEditDialog(", "dialogKey = dialogKey", "MeetingEditBaseSaver", "FieldServiceMeetingDraftSaver", "MeetingTimeField(").forEach { part ->
            assertTrue(part, editor.contains(part))
        }
        val rebasingDialog = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/RebasingEditDialog.kt"),
        ).substringAfter("internal fun <Draft, Base> RebasingFormEditDialog(")
        val keyed = rebasingDialog.substringAfter("    key(dialogKey) {\n", missingDelimiterValue = "")
        listOf("rememberSaveable(dialogKey, stateSaver = baseSaver)", "rememberSaveable(dialogKey, stateSaver = draftSaver)", "rememberSaveable(dialogKey)", "FormAlertDialog(").forEach { part ->
            assertTrue(part, keyed.contains(part))
            assertFalse(part, rebasingDialog.substringBefore("    key(dialogKey) {\n").contains(part))
        }
        assertFalse(dialogs.contains("24-hour time, such as"))
        val export = dialogs.substringAfter("private fun FieldServiceMeetingExportPdfDialog(")
        assertTrue(export.contains("problemTitle = \"Not shared\""))
        assertTrue(export.contains("if (busy) \"Preparing…\" else EXPORT_MEETINGS_SHARE_LABEL"))
        assertTrue(export.contains("fieldServiceMeetingsExportStartMonths(today)"))
        assertFalse(export.contains("publicTalkExportStartMonths"))
        // Cancel works while the PDF is being prepared.
        assertTrue(export.contains("TextButton(onClick = onDismiss, modifier = Modifier.testTag(FIELD_SERVICE_MEETINGS_EXPORT_CANCEL_TAG))"))
        val screen = Files.readString(
            MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/FieldServiceMeetingsScreen.kt"),
        )
        assertTrue(screen.contains("if (state.pdfBusy) \"Preparing PDF…\" else EXPORT_MEETINGS_PDF_LABEL"))
        assertTrue(screen.contains("SectionHeading(REPEATING_MEETINGS_HEADING)"))
        assertTrue(screen.contains("Text(NO_REPEATING_MEETINGS_OF_TYPE"))
        assertTrue(screen.contains("Text(ADD_REPEATING_MEETING_LABEL)"))
        // The old weekly-only texts are gone from the screen and the dialogs.
        listOf("Weekly meetings", "Add a weekly meeting", "No weekly meetings are arranged yet.").forEach { old ->
            assertFalse(old, screen.contains(old) || dialogs.contains(old))
        }
    }

    // ---- Groups take turns at Cart Witnessing (plugin 0.1.334) ------------------------------

    private fun turnText(key: String, vararg values: Pair<String, String>): String =
        filled(text("groupTurns", key), *values)

    @Test
    fun theFormOfGroupsThatTakeTurnsSaysWhatTheFixtureSays() {
        assertEquals(turnText("whoGoes"), WHO_GOES_HEADING)
        assertEquals(listOf(turnText("oneGroup"), turnText("takeTurns")), WHO_GOES_CHOICES)
        listOf(weekly to "week", monthly to "month").forEach { (repeat, week) ->
            assertEquals(turnText("explanation", "week" to week), groupTurnsExplanation(repeat))
            assertEquals(turnText("firstTurnHelp", "week" to week), groupTurnsStartHelp(repeat))
        }
        assertEquals(turnText("order"), GROUP_TURNS_ORDER_HEADING)
        assertEquals(turnText("addGroup"), GROUP_TURNS_ADD_LABEL)
        assertEquals(turnText("firstTurn"), GROUP_TURNS_START_LABEL)
        assertEquals(turnText("listProblem"), GROUP_TURNS_LIST_PROBLEM)
        assertEquals(turnText("groupForDate"), GROUP_FOR_DATE_HEADING)
        assertEquals(turnText("whoeversTurn", "group" to "Group 2"), whoeversTurnLabel("Group 2"))
        assertEquals(turnText("changeExplanation"), GROUP_TURN_CHANGE_EXPLANATION)
        assertEquals(turnText("readOnly"), GROUP_TURNS_READ_ONLY_MESSAGE)
    }

    @Test
    fun theMeetingSaysItsGroupsAndWhoGoesNextAsTheFixtureDoes() {
        val turns = requireNotNull(GroupTurnsFixture.bundle().turnsMeeting.groupTurns)
        assertEquals(turnText("line", "groups" to "Group 2, Group 3, Group 4, Group 1"), groupTurnsLine(turns.groups))
        val next = turnText("next", "goes" to "Group 2", "date" to friendlyDate("2027-01-16"))
        assertEquals(next, nextGroupTurnLine(turns))
        // Today's meeting has begun: the next is the one after it, for the group that was chosen for it.
        val begun = turns.copy(dates = turns.dates.map { if (it.date == "2027-01-16") it.copy(started = true) else it })
        assertEquals(turnText("next", "goes" to "Group 4", "date" to friendlyDate("2027-01-23")), nextGroupTurnLine(begun))
        // A skipped date is nobody's next.
        val fromAssembly = turns.copy(dates = turns.dates.filter { it.date >= "2027-02-06" })
        assertEquals(turnText("next", "goes" to "Group 1", "date" to friendlyDate("2027-02-13")), nextGroupTurnLine(fromAssembly))
        assertEquals(null, nextGroupTurnLine(turns.copy(dates = emptyList())))
        assertEquals(turnText("button"), WHOSE_TURN_LABEL)
        assertEquals(turnText("title"), WHOSE_TURN_LABEL)
        assertEquals(turnText("titleHelp", "week" to "week"), whoseTurnHelp(weekly))
        assertEquals(turnText("titleHelp", "week" to "month"), whoseTurnHelp(monthly))
        assertEquals(turnText("none"), NO_GROUP_TURNS_MESSAGE)
    }

    @Test
    fun eachDateOfWhoseTurnSaysWhoGoesOrWhatHappensToTheTurn() {
        val bundle = GroupTurnsFixture.bundle()
        assertEquals("Group 2", groupTurnText(bundle.turnsDate("2027-01-16")))
        assertEquals(emptyList<String>(), groupTurnNotes(bundle.turnsDate("2027-01-16")))
        // A chosen group goes; whose turn it was is said under it.
        val chosen = bundle.turnsDate("2027-01-23")
        assertEquals("Group 4", groupTurnText(chosen))
        assertEquals(listOf(turnText("chosenNote", "group" to "Group 3", "chosen" to "Group 4")), groupTurnNotes(chosen))
        // Skipped by itself: the events are in the line, and are not said twice.
        val assembly = bundle.turnsDate("2027-02-06")
        assertEquals(
            turnText("skippedEvent", "events" to "Assembly with Branch Representative", "group" to "Group 1"),
            groupTurnText(assembly),
        )
        assertEquals(emptyList<String>(), groupTurnNotes(assembly))
        val skipped = bundle.turnsDate("2027-02-20")
        assertEquals(turnText("skippedMovesOn", "group" to "Group 2"), groupTurnText(skipped))
        assertEquals(
            turnText("skippedMisses", "group" to "Group 2"),
            groupTurnText(skipped.copy(groupTurn = skipped.groupTurn?.copy(movesOn = false))),
        )
        // An event that cancels nothing is only mentioned; two are joined with a comma.
        val visit = bundle.turnsDate("2027-03-06")
        assertEquals("Group 3", groupTurnText(visit))
        assertEquals(listOf(turnText("events", "events" to "Circuit Visit Week")), groupTurnNotes(visit))
        val two = visit.copy(groupTurn = visit.groupTurn?.let { it.copy(events = it.events + FieldServiceTurnEvent("other", "Hall cleaning")) })
        assertEquals(listOf(turnText("events", "events" to "Circuit Visit Week, Hall cleaning")), groupTurnNotes(two))
        // Cancelled by hand in a week with an event: both are said.
        val byHand = two.copy(groupTurn = two.groupTurn?.copy(skipped = FieldServiceTurnSkip.CANCELLED, movesOn = true))
        assertEquals(turnText("skippedMovesOn", "group" to "Group 3"), groupTurnText(byHand))
        assertEquals(1, groupTurnNotes(byHand).size)
        assertEquals(turnText("skippedBadge"), GROUP_TURN_SKIPPED_BADGE)
        // An ordinary date is its group's.
        assertEquals("Group 1", groupTurnText(bundle.meetings.single { it.key == "fsm-one-1" }))
    }

    @Test
    fun skippingATurnAsksWhatTheFixtureAsks() {
        val bundle = GroupTurnsFixture.bundle()
        val date = bundle.turnsDate("2027-01-30")
        assertEquals(
            SkipTurnQuestion(
                title = turnText("skipQuestion", "date" to friendlyDate("2027-01-30")),
                heading = turnText("skipWho"),
                movesOn = turnText("skipMoveOn", "group" to "Group 4", "week" to "week"),
                hint = null,
                misses = turnText("skipMiss", "group" to "Group 4"),
                seen = turnText("skipSeen", "goes" to "Group 4"),
                confirmLabel = turnText("skip", "week" to "week"),
            ),
            bundle.skipTurnQuestion(date),
        )
        // The next date has a group chosen for it, so the turn's group would still not go then.
        val before = bundle.skipTurnQuestion(bundle.turnsDate("2027-01-16"))
        assertEquals(
            turnText("skipChosenNext", "chosen" to "Group 4", "date" to friendlyDate("2027-01-23"), "group" to "Group 2"),
            before.hint,
        )
        // Another group was chosen for the date itself: it is that one that sees it as cancelled.
        val chosen = bundle.skipTurnQuestion(bundle.turnsDate("2027-01-23"))
        assertEquals(turnText("skipMoveOn", "group" to "Group 3", "week" to "week"), chosen.movesOn)
        assertEquals(turnText("skipSeen", "goes" to "Group 4"), chosen.seen)
        assertEquals(turnText("skip", "week" to "month"), skipTurnLabel(monthly))
        assertEquals(turnText("skipDone", "date" to friendlyDate("2027-01-30")), turnSkippedNotice(friendlyDate("2027-01-30")))
        // A date in between whose turn moves on is passed over: it takes no turn.
        val withChosenAfterAssembly = GroupTurnsFixture.bundle { meeting ->
            meeting.getJSONObject("groupTurns").getJSONArray("dates").getJSONObject(4)
                .put("groupId", 3).put("groupName", "Group 3").getJSONObject("groupTurn").put("chosen", true)
        }
        assertEquals(
            turnText("skipChosenNext", "chosen" to "Group 3", "date" to friendlyDate("2027-02-13"), "group" to "Group 4"),
            withChosenAfterAssembly.skipTurnQuestion(withChosenAfterAssembly.turnsDate("2027-01-30")).hint,
        )
    }

    /** Under "goes next time instead": what becomes of the turn there, in every case of the fixture. */
    @Test
    fun skippingATurnSaysWhenTheGroupWouldStillNotGoNextTime() {
        val cases = GroupTurnsFixture.section.getJSONObject("skipHint").getJSONArray("cases").let { cases -> List(cases.length()) { cases.getJSONObject(it) } }
        cases.forEach { case ->
            val name = case.getString("name")
            val group = "Group ${case.getInt("group")}"
            val later = case.getJSONArray("later")
            val bundle = GroupTurnsFixture.bundle { meeting ->
                val dates = meeting.getJSONObject("groupTurns").getJSONArray("dates")
                // The dates up to the skipped one, whose turn is the case's group; then the case's.
                while (dates.length() > 3 + later.length()) dates.remove(dates.length() - 1)
                dates.getJSONObject(2).put("groupId", case.getInt("group")).put("groupName", group)
                    .getJSONObject("groupTurn").put("turnGroupId", case.getInt("group")).put("turnGroupName", group)
                for (index in 0 until later.length()) {
                    val date = later.getJSONObject(index)
                    dates.getJSONObject(3 + index).put("groupId", date.getInt("groupId")).put("groupName", "Group ${date.getInt("groupId")}")
                        .getJSONObject("groupTurn").put("chosen", date.getBoolean("chosen")).put("skipped", date.getString("skipped")).put("movesOn", date.getBoolean("movesOn"))
                }
            }
            val expected = if (case.isNull("hint")) {
                null
            } else {
                val on = requireNotNull(bundle.turnsMeeting.groupTurns).dates[3 + case.getInt("on")]
                turnText(case.getString("hint"), "chosen" to on.groupName, "date" to friendlyDate(on.date), "group" to group)
            }
            assertEquals(name, expected, bundle.skipTurnQuestion(bundle.turnsDate("2027-01-30")).hint)
        }
        assertEquals(setOf("skipChosenNext", "skipNextMisses"), cases.filterNot { it.isNull("hint") }.map { it.getString("hint") }.toSet())
    }

    @Test
    fun aGroupThatWasChosenForTheNextDateAnywayIsNotToldItWouldNotGo() {
        // Group 2's turn is skipped, and Group 2 was chosen for the next date: it does go then.
        val bundle = GroupTurnsFixture.bundle { meeting ->
            meeting.getJSONObject("groupTurns").getJSONArray("dates").getJSONObject(1).put("groupId", 2).put("groupName", "Group 2")
        }
        assertEquals(null, bundle.skipTurnQuestion(bundle.turnsDate("2027-01-16")).hint)
    }

    @Test
    fun holdingASkippedDateAsksWhatTheFixtureAsks() {
        val bundle = GroupTurnsFixture.bundle()
        val assembly = bundle.turnsDate("2027-02-06")
        assertEquals(
            DateQuestion(
                turnText("holdQuestion", "date" to friendlyDate("2027-02-06")),
                turnText("holdExplanation", "goes" to "Group 1", "week" to "week"),
                turnText("hold"),
            ),
            dateQuestion(assembly, FieldServiceDateAction.HOLD),
        )
        assertEquals(turnText("holdDone", "goes" to "Group 1", "date" to friendlyDate("2027-02-06")), turnHeldNotice("Group 1", friendlyDate("2027-02-06")))
        val skipped = bundle.turnsDate("2027-02-20")
        assertEquals(
            DateQuestion(
                turnText("undoQuestion", "date" to friendlyDate("2027-02-20")),
                turnText("undoExplanation", "goes" to "Group 2", "week" to "week"),
                turnText("undo"),
            ),
            dateQuestion(skipped, FieldServiceDateAction.UNDO_SKIP),
        )
        // Its group had missed its turn: nothing after it moves.
        val missed = skipped.copy(groupTurn = skipped.groupTurn?.copy(movesOn = false))
        assertEquals(turnText("undoExplanationMisses", "goes" to "Group 2"), dateQuestion(missed, FieldServiceDateAction.UNDO_SKIP).explanation)
        assertEquals(turnText("undoExplanation", "goes" to "Group 2", "week" to "month"), turnComesBackExplanation("Group 2", monthly))
    }

    @Test
    fun theOtherWeeksAreNeverSaidToStayAsTheyAreWhenTurnsMove() {
        val bundle = GroupTurnsFixture.bundle()
        val texts = listOf(
            dateQuestion(bundle.turnsDate("2027-01-30"), FieldServiceDateAction.SKIP),
            dateQuestion(bundle.turnsDate("2027-02-06"), FieldServiceDateAction.HOLD),
            dateQuestion(bundle.turnsDate("2027-02-20"), FieldServiceDateAction.UNDO_SKIP),
        ).map { it.explanation }
        val otherWeeks = text("oneDate").substringAfter("{date} only. ").replace("{weeks}", weeks(weekly))
        assertTrue(text("oneDateRestore").replace("{weeks}", weeks(weekly)).contains(otherWeeks, ignoreCase = true))
        texts.forEach { said -> assertFalse(said, said.contains(otherWeeks, ignoreCase = true)) }
        // One changed date says that the other turns stay.
        assertEquals(
            friendlyDate("2027-01-30") + ". " + turnText("changeExplanation"),
            changeDateHeading(bundle.turnsDate("2027-01-30")).subtitle,
        )
    }

    /** A sentence added to the fixture has to be shown, or looked at, here too. */
    @Test
    fun everySentenceOfGroupTurnsIsTheAppsToo() {
        val known = setOf(
            "whoGoes", "oneGroup", "takeTurns", "explanation", "order", "addGroup", "firstTurn", "firstTurnHelp", "listProblem",
            "line", "next", "button", "title", "titleHelp", "none", "skippedMovesOn", "skippedMisses", "skippedEvent", "skippedBadge",
            "events", "chosenNote", "skip", "skipQuestion", "skipWho", "skipMoveOn", "skipMiss", "skipChosenNext", "skipNextMisses", "skipSeen",
            "skipDone", "hold", "holdQuestion", "holdExplanation", "holdDone", "undo", "undoQuestion", "undoExplanation",
            "undoExplanationMisses", "groupForDate", "whoeversTurn", "changeExplanation", "readOnly",
        )
        assertEquals(known, wording.getJSONObject("groupTurns").keys().asSequence().toSet() - "_comment")
        // What WordPress calls the group of such a meeting is the choice's own name.
        assertEquals(GroupTurnsFixture.section.getString("groupName"), WHO_GOES_CHOICES.last())
    }
}
