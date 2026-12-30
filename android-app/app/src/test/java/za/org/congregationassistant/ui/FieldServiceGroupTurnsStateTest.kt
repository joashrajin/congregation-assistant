package za.org.congregationassistant.ui

import java.nio.file.Files
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.CanonicalJson
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.FieldServiceTurnSkip
import za.org.congregationassistant.data.GroupTurnsFixture
import za.org.congregationassistant.data.GroupTurnsFixture.request
import za.org.congregationassistant.data.GroupTurnsFixture.turnsDate
import za.org.congregationassistant.data.GroupTurnsFixture.turnsMeeting
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.MeetingsContractHarness
import za.org.congregationassistant.ui.screens.GROUP_TURN_DATE_OVER_MESSAGE
import za.org.congregationassistant.ui.screens.backToMeetingNotice
import za.org.congregationassistant.ui.screens.canManageMeetingsOf
import za.org.congregationassistant.ui.screens.dateChangeSave
import za.org.congregationassistant.ui.screens.draft
import za.org.congregationassistant.ui.screens.friendlyDate
import za.org.congregationassistant.ui.screens.turnHeldNotice
import za.org.congregationassistant.ui.screens.turnSkippedNotice

/**
 * What a date of groups that take turns offers and sends, against "groupTurns.buttons" and
 * "groupTurns.requests" of contracts/fixtures/mobile-field-service-meetings-v1.json, and how
 * Whose turn opens, stays and closes.
 */
class FieldServiceGroupTurnsStateTest {
    private val bundle = GroupTurnsFixture.bundle()
    private val whoseTurn = FieldServiceMeetingDialog.WhoseTurn("fsm-arr-turns-1")
    private val skipQuestion = FieldServiceMeetingDialog.ConfirmDate("fsm-arr-turns-1|2027-01-30", FieldServiceDateAction.SKIP)

    private fun buttonsOf(state: JSONObject): List<FieldServiceDateAction> = state.getJSONArray("buttons").let { buttons ->
        List(buttons.length()) { index ->
            when (val button = buttons.getString(index)) {
                "change" -> FieldServiceDateAction.CHANGE
                "skip" -> FieldServiceDateAction.SKIP
                "hold" -> FieldServiceDateAction.HOLD
                "undoSkip" -> FieldServiceDateAction.UNDO_SKIP
                "back" -> FieldServiceDateAction.RESTORE
                else -> error("Unknown button $button")
            }
        }
    }

    private fun badgeOf(state: JSONObject): GroupTurnBadge? =
        if (state.isNull("badge")) null else GroupTurnBadge.valueOf(state.getString("badge").uppercase())

    /** Whether [meeting] is in the fixture's state [text]; the first that fits counts. */
    private fun fits(text: String, meeting: FieldServiceMeeting): Boolean {
        val turn = requireNotNull(meeting.groupTurn)
        return when {
            text == "skipped is special_week" -> turn.skipped == FieldServiceTurnSkip.SPECIAL_WEEK
            text == "skipped is cancelled" -> turn.skipped == FieldServiceTurnSkip.CANCELLED
            text == "detailsChanged and not specialWeek" -> meeting.detailsChanged && !turn.specialWeek
            text == "detailsChanged and specialWeek" -> meeting.detailsChanged && turn.specialWeek
            text.startsWith("anything else") -> true
            else -> error("Unknown state $text")
        }
    }

    /** A date in every combination of stored, skipped, changed and special week that WordPress can send. */
    private fun everyDate(): List<FieldServiceMeeting> {
        val plain = bundle.turnsDate("2027-01-30")
        return buildList {
            for (skipped in FieldServiceTurnSkip.entries) for (changed in listOf(false, true)) for (special in listOf(false, true)) for (stored in listOf(false, true)) {
                // Skipped by itself: in a special week with nothing stored. By hand, or changed: something is stored.
                if (skipped == FieldServiceTurnSkip.SPECIAL_WEEK && (!special || stored || changed)) continue
                if ((skipped == FieldServiceTurnSkip.CANCELLED || changed) && !stored) continue
                add(
                    plain.copy(
                        overrideId = "stored".takeIf { stored },
                        rowVersion = 5.takeIf { stored },
                        detailsChanged = changed,
                        groupTurn = plain.groupTurn?.copy(skipped = skipped, specialWeek = special, movesOn = skipped != FieldServiceTurnSkip.NONE),
                    ),
                )
            }
        }
    }

    @Test
    fun everyDateOffersTheButtonsAndTheBadgeOfTheFixturesTable() {
        val states = GroupTurnsFixture.section.getJSONObject("buttons").getJSONArray("states")
        val met = mutableSetOf<Int>()
        (everyDate() + requireNotNull(bundle.turnsMeeting.groupTurns).dates).forEach { meeting ->
            val index = (0 until states.length()).first { fits(states.getJSONObject(it).getString("when"), meeting) }
            val state = states.getJSONObject(index)
            assertEquals("$meeting", buttonsOf(state), fieldServiceDateActions(meeting))
            assertEquals("$meeting", badgeOf(state), groupTurnBadge(meeting))
            met += index
        }
        // Every state of the table was tried.
        assertEquals((0 until states.length()).toSet(), met)
        // An ordinary meeting has none of it.
        val ordinary = bundle.meetings.single { it.key == "fsm-arr-sat-1|2027-01-16" }
        assertNull(groupTurnBadge(ordinary))
        assertEquals(listOf(FieldServiceDateAction.CHANGE, FieldServiceDateAction.CANCEL), fieldServiceDateActions(ordinary))
    }

    private fun assertSaves(name: String, date: FieldServiceMeeting, action: FieldServiceDateAction, movesOn: Boolean = true) {
        val write = fieldServiceDateWrite(date, action, movesOn) as FieldServiceDateWrite.Save
        assertEquals(
            name,
            MeetingsContractHarness.canonical(request(name)),
            CanonicalJson.encode(JsonCodec.fieldServiceDateBody(write.save)),
        )
    }

    @Test
    fun everyActionSendsTheFixturesRequest() {
        assertSaves("skipMovesOn", bundle.turnsDate("2027-01-30"), FieldServiceDateAction.SKIP)
        assertSaves("skipMissesTurn", bundle.turnsDate("2027-01-30"), FieldServiceDateAction.SKIP, movesOn = false)
        assertSaves("skipStoredDate", bundle.turnsDate("2027-01-23"), FieldServiceDateAction.SKIP)
        assertSaves("hold", bundle.turnsDate("2027-02-06"), FieldServiceDateAction.HOLD)
        // Only cancelled, in an ordinary week: what is stored is removed.
        val skipped = bundle.turnsDate("2027-02-20")
        val undo = request("undoSkip")
        assertEquals(
            FieldServiceDateWrite.Remove("fsm-turns-date-2", undo.getInt("rowVersion"), undo.getInt("turnGroupId")),
            fieldServiceDateWrite(skipped, FieldServiceDateAction.UNDO_SKIP),
        )
        // With changes of its own, or in a special week, it is saved as going ahead.
        assertSaves("undoSkipKeeping", skipped.copy(detailsChanged = true), FieldServiceDateAction.UNDO_SKIP)
        assertSaves("undoSkipKeeping", skipped.copy(groupTurn = skipped.groupTurn?.copy(specialWeek = true)), FieldServiceDateAction.UNDO_SKIP)
        // Back to weekly removes the stored date, and moves no turn: it does not say whose it was.
        assertEquals(FieldServiceDateWrite.Remove("fsm-turns-date-1", 1), fieldServiceDateWrite(bundle.turnsDate("2027-01-23"), FieldServiceDateAction.RESTORE))
    }

    /** Whose turn the person saw goes with every skip, hold and undo, and with nothing else. */
    @Test
    fun onlySkippingHoldingAndUndoingSayWhoseTurnItWas() {
        val turnActions = setOf(FieldServiceDateAction.SKIP, FieldServiceDateAction.HOLD, FieldServiceDateAction.UNDO_SKIP)
        val written = mutableSetOf<FieldServiceDateAction>()
        val otherGroupChosen = everyDate().filter { it.overrideId != null }.map { it.copy(groupId = 1, groupTurn = it.groupTurn?.copy(chosen = true)) }
        (everyDate() + otherGroupChosen + requireNotNull(bundle.turnsMeeting.groupTurns).dates).forEach { date ->
            fieldServiceDateActions(date).filterNot { it == FieldServiceDateAction.CHANGE }.forEach { action ->
                listOf(true, false).forEach { movesOn ->
                    val sent = when (val write = requireNotNull(fieldServiceDateWrite(date, action, movesOn))) {
                        is FieldServiceDateWrite.Save -> JsonCodec.fieldServiceDateBody(write.save)
                        is FieldServiceDateWrite.Remove -> JsonCodec.fieldServiceDateRemovalBody(write.rowVersion, write.turnGroupId)
                    }
                    // The turn's group, also where another one was chosen for the date.
                    assertEquals("$action $date", date.groupTurn?.turnGroupId.takeIf { action in turnActions }, sent["turnGroupId"])
                    written += action
                }
            }
        }
        assertEquals(turnActions + FieldServiceDateAction.RESTORE, written)
        // "Change this date" on the same dates, whatever was changed.
        val chosen = bundle.turnsDate("2027-01-23")
        val change = requireNotNull(chosen.draft().copy(groupId = 0, startTime = "10:00").dateChangeSave(chosen).getOrThrow())
        assertFalse("turnGroupId" in JsonCodec.fieldServiceDateBody(change))
        // An ordinary date has no turn to name, restored or removed.
        val ordinary = bundle.meetings.single { it.key == "fsm-arr-sat-1|2027-01-23" }
        assertEquals(FieldServiceDateWrite.Remove("fsm-ovr-1", 2, turnGroupId = null), fieldServiceDateWrite(ordinary, FieldServiceDateAction.RESTORE))
        val keeping = fieldServiceDateWrite(ordinary.copy(detailsChanged = true), FieldServiceDateAction.RESTORE) as FieldServiceDateWrite.Save
        assertNull(keeping.save.turnGroupId)
    }

    @Test
    fun aTurnThatIsAnotherGroupsByNowIsSaidAndTheListIsLoadedAgain() {
        val seen = GroupTurnsFixture.section.getJSONObject("requests").getJSONObject("turnSeenHasChanged")
        listOf(FieldServiceDateAction.SKIP, FieldServiceDateAction.HOLD, FieldServiceDateAction.UNDO_SKIP).forEach { action ->
            val refusal = fieldServiceMeetingWriteRefusal(
                skipQuestion.copy(action = action),
                ApiException(seen.getInt("status"), "clm_" + seen.getString("code"), "Someone else changed this. Refresh and try again."),
            )
            assertEquals(MeetingWriteRefusal(STALE_ROW_MESSAGE, reload = true, accessLost = false), refusal)
        }
        // Only a save that was not refused says who goes.
        val write = Files.readString(MeetingsContractHarness.findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
            .substringAfter("private fun writeFieldServiceMeeting(").substringBefore("// ---- More > Shepherding")
        val saved = write.substringAfter("if (failure == null) {").substringBefore("val refusal = ")
        assertTrue(saved.contains("current.withDialogSaved(notice)"))
        assertFalse(write.substringAfter("val refusal = ").contains("notice = notice"))
        assertFalse(write.substringAfter("val refusal = ").contains("withDialogSaved"))
        // The question stays, with why, and shows whose turn the date is now.
        val refused = open(whoseTurn, skipQuestion).copy(dialogError = STALE_ROW_MESSAGE)
        val turned = GroupTurnsFixture.bundle { meeting ->
            meeting.getJSONObject("groupTurns").getJSONArray("dates").getJSONObject(2)
                .put("groupId", 1).put("groupName", "Group 1").getJSONObject("groupTurn").put("turnGroupId", 1).put("turnGroupName", "Group 1")
        }
        val again = refused.withReloadedBundle(turned)
        assertEquals(skipQuestion, again.dialog)
        assertEquals(STALE_ROW_MESSAGE, again.dialogError)
        assertNull(again.turnNotice)
        val next = fieldServiceDateWrite(requireNotNull(turned.meeting(skipQuestion.meetingKey)), FieldServiceDateAction.SKIP) as FieldServiceDateWrite.Save
        assertEquals(1, next.save.turnGroupId)
    }

    @Test
    fun anActionTheDateDoesNotOfferSendsNothing() {
        val held = bundle.turnsDate("2027-01-30")
        listOf(FieldServiceDateAction.CANCEL, FieldServiceDateAction.HOLD, FieldServiceDateAction.UNDO_SKIP, FieldServiceDateAction.RESTORE, FieldServiceDateAction.DELETE)
            .forEach { assertNull(it.name, fieldServiceDateWrite(held, it)) }
        // A change has its own editor.
        assertNull(fieldServiceDateWrite(held, FieldServiceDateAction.CHANGE))
        // An ordinary date is never skipped, so it never says what happens to a turn.
        val ordinary = bundle.meetings.single { it.key == "fsm-arr-sat-1|2027-01-16" }
        assertNull(fieldServiceDateWrite(ordinary, FieldServiceDateAction.SKIP))
        assertNull((fieldServiceDateWrite(ordinary, FieldServiceDateAction.CANCEL) as FieldServiceDateWrite.Save).save.turnMovesOn)
    }

    @Test
    fun ordinaryDatesSendWhatTheyDidBefore() {
        val weekly = bundle.meetings.single { it.key == "fsm-arr-sat-1|2027-01-16" }
        assertEquals("Meeting cancelled for that date.", fieldServiceDateNotice(weekly, FieldServiceDateAction.CANCEL))
        val cancelled = bundle.meetings.single { it.key == "fsm-arr-sat-1|2027-01-23" }
        assertEquals(FieldServiceDateWrite.Remove("fsm-ovr-1", 2), fieldServiceDateWrite(cancelled, FieldServiceDateAction.RESTORE))
        assertEquals("Meeting restored.", fieldServiceDateNotice(cancelled, FieldServiceDateAction.RESTORE))
        val oneOff = bundle.meetings.single { it.key == "fsm-one-1" }
        assertEquals(FieldServiceDateWrite.Remove("fsm-one-1", 1), fieldServiceDateWrite(oneOff, FieldServiceDateAction.DELETE))
        assertEquals("Meeting removed.", fieldServiceDateNotice(oneOff, FieldServiceDateAction.DELETE))
    }

    @Test
    fun onlyAnAccountThatManagesEveryGroupChangesAnyOfIt() {
        val overseer = GroupTurnsFixture.groupOverseerBundle()
        assertTrue(bundle.canManageMeetingsOf(bundle.turnsMeeting))
        assertFalse(overseer.canManageMeetingsOf(overseer.turnsMeeting))
        requireNotNull(overseer.turnsMeeting.groupTurns).dates.forEach { date ->
            assertTrue(bundle.canManageMeetingsOf(date))
            // Also the date his own group goes on.
            assertFalse(date.key, overseer.canManageMeetingsOf(date))
        }
        assertTrue(1 in requireNotNull(overseer.turnsMeeting.groupTurns).dates.map { it.groupId })
        val dialogs = listOf(
            FieldServiceMeetingDialog.EditArrangement("fsm-arr-turns-1"),
            FieldServiceMeetingDialog.RetireArrangement("fsm-arr-turns-1"),
            FieldServiceMeetingDialog.ChangeDate("fsm-arr-turns-1|2027-02-13"),
            skipQuestion,
        )
        dialogs.forEach { dialog ->
            assertTrue("$dialog", fieldServiceMeetingDialogStillOpen(dialog, bundle))
            assertFalse("$dialog", fieldServiceMeetingDialogStillOpen(dialog, overseer))
        }
        // Whose turn only shows.
        assertTrue(fieldServiceMeetingDialogStillOpen(whoseTurn, overseer))
        // His own group's ordinary meeting stays his to change.
        assertTrue(overseer.canManageMeetingsOf(overseer.arrangements.single { it.id == "fsm-arr-sat-1" }))
    }

    @Test
    fun aDateBeyondTheSixWeeksIsFoundByItsKey() {
        val key = "fsm-arr-turns-1|2027-04-10"
        assertTrue(bundle.meetings.none { it.key == key })
        assertEquals("2027-04-10", bundle.meeting(key)?.date)
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeDate(key), bundle))
        assertNull(bundle.meeting("fsm-arr-turns-1|2027-04-17"))
    }

    // ---- Whose turn opens, stays and closes ----------------------------------------------

    private fun open(vararg dialogs: FieldServiceMeetingDialog): FieldServiceMeetingsUiState =
        dialogs.fold(FieldServiceMeetingsUiState(bundle = bundle)) { state, dialog -> state.withDialogOpened(dialog) }

    @Test
    fun whoseTurnShowsAgainAfterACancelledQuestionAndAfterAnAction() {
        val asked = open(whoseTurn, skipQuestion)
        assertEquals(skipQuestion, asked.dialog)
        assertEquals(whoseTurn, asked.returnTo)

        val cancelled = asked.withDialogClosed()
        assertEquals(whoseTurn, cancelled.dialog)
        assertNull(cancelled.returnTo)
        assertNull(cancelled.turnNotice)

        val saved = asked.copy(saving = true, dialogError = "Old").withDialogSaved("Sat is skipped.")
        assertEquals(whoseTurn, saved.dialog)
        assertEquals("Sat is skipped.", saved.turnNotice)
        assertFalse(saved.saving)
        assertNull(saved.dialogError)
        // The notice goes with the next question, and Whose turn itself closes to nothing.
        assertNull(saved.withDialogOpened(skipQuestion).turnNotice)
        assertNull(saved.withDialogClosed().dialog)
        assertNull(saved.withDialogClosed().turnNotice)
    }

    @Test
    fun aDialogOpenedFromTheListClosesToTheList() {
        val asked = open(skipQuestion)
        assertNull(asked.returnTo)
        assertNull(asked.withDialogClosed().dialog)
        val saved = asked.withDialogSaved("Sat is skipped.")
        assertNull(saved.dialog)
        // Nothing to say it in: the notice is shown above the screen.
        assertNull(saved.turnNotice)
    }

    @Test
    fun whoseTurnStaysThroughAReloadAndClosesWhenItsMeetingIsGone() {
        val shown = open(whoseTurn).copy(turnNotice = "Sat is skipped.")
        val again = shown.withReloadedBundle(GroupTurnsFixture.bundle())
        assertEquals(whoseTurn, again.dialog)
        assertEquals("Sat is skipped.", again.turnNotice)

        val gone = bundle.copy(arrangements = bundle.arrangements.filterNot { it.id == "fsm-arr-turns-1" })
        val ordinary = bundle.copy(arrangements = bundle.arrangements.map { it.copy(groupTurns = null) })
        listOf(gone, ordinary, null).forEach { reloaded ->
            val closed = shown.withReloadedBundle(reloaded)
            assertNull(closed.dialog)
            assertNull(closed.turnNotice)
        }
    }

    @Test
    fun aQuestionWhoseDateIsGoneGivesWayToWhoseTurnWithItsProblem() {
        val asked = open(whoseTurn, skipQuestion).copy(dialogError = STALE_ROW_MESSAGE, detailsUnreadable = true)
        // Someone else skipped the date meanwhile.
        val skipped: FieldServiceMeetingsBundle = bundle.copy(
            meetings = bundle.meetings.map { if (it.key == skipQuestion.meetingKey) bundle.turnsDate("2027-02-20").copy(key = it.key) else it },
        )
        val back = asked.withReloadedBundle(skipped)
        assertEquals(whoseTurn, back.dialog)
        assertNull(back.returnTo)
        assertEquals(STALE_ROW_MESSAGE, back.dialogError)
        assertFalse(back.detailsUnreadable)
        // Still offered: the question stays, and still leads back.
        val kept = asked.withReloadedBundle(bundle)
        assertEquals(skipQuestion, kept.dialog)
        assertEquals(whoseTurn, kept.returnTo)
        assertTrue(kept.detailsUnreadable)
        // The whole meeting is gone: so are both.
        val gone = asked.withReloadedBundle(null)
        assertNull(gone.dialog)
        assertNull(gone.returnTo)
        assertNull(gone.dialogError)
    }

    @Test
    fun aDateThatIsOverSaysWhatToDoInsteadAndLoadsTheListAgain() {
        val over = GroupTurnsFixture.section.getJSONObject("requests").getJSONObject("dateIsOver")
        assertEquals(over.getString("message"), GROUP_TURN_DATE_OVER_MESSAGE)
        val refusal = fieldServiceMeetingWriteRefusal(skipQuestion, ApiException(over.getInt("status"), "clm_" + over.getString("code"), over.getString("message")))
        assertEquals(over.getString("message"), refusal.message)
        assertTrue(refusal.reload)
        assertFalse(refusal.accessLost)
        // Another weekday refused on a date still means its meeting moved meanwhile.
        val moved = fieldServiceMeetingWriteRefusal(skipQuestion, ApiException(400, "clm_invalid_weekday", "Bad"))
        assertEquals(STALE_ROW_MESSAGE, moved.message)
    }

    @Test
    fun whatWasDoneIsSaidWithTheDateAndTheGroup() {
        val held = bundle.turnsDate("2027-01-30")
        assertEquals(turnSkippedNotice(friendlyDate(held.date)), fieldServiceDateNotice(held, FieldServiceDateAction.SKIP))
        val assembly = bundle.turnsDate("2027-02-06")
        assertEquals(turnHeldNotice("Group 1", friendlyDate(assembly.date)), fieldServiceDateNotice(assembly, FieldServiceDateAction.HOLD))
        val skipped = bundle.turnsDate("2027-02-20")
        assertEquals(turnHeldNotice("Group 2", friendlyDate(skipped.date)), fieldServiceDateNotice(skipped, FieldServiceDateAction.UNDO_SKIP))
        assertEquals(
            backToMeetingNotice(FieldServiceRepeat.WEEKLY),
            fieldServiceDateNotice(bundle.turnsDate("2027-01-23"), FieldServiceDateAction.RESTORE),
        )
    }
}
