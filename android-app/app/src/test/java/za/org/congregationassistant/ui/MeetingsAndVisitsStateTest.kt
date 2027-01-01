package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.FieldServiceArrangement
import za.org.congregationassistant.data.FieldServiceMeeting
import za.org.congregationassistant.data.FieldServiceMeetingGroup
import za.org.congregationassistant.data.FieldServiceMeetingRepeat
import za.org.congregationassistant.data.FieldServiceMeetingStatus
import za.org.congregationassistant.data.FieldServiceMeetingsBundle
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceRepeat
import za.org.congregationassistant.data.ShepherdingBundle
import za.org.congregationassistant.data.ShepherdingCall
import za.org.congregationassistant.data.ShepherdingStatus
import za.org.congregationassistant.ui.screens.CART_WITNESSING_LINE
import za.org.congregationassistant.ui.screens.backToMeetingNotice

/** What More > Field service meetings and More > Shepherding offer, and when their dialogs close. */
class MeetingsAndVisitsStateTest {
    private fun meeting(
        key: String,
        arrangementId: String?,
        overrideId: String?,
        cancelled: Boolean = false,
        detailsChanged: Boolean = overrideId != null && !cancelled,
    ) = FieldServiceMeeting(
        key = key,
        arrangementId = arrangementId,
        overrideId = overrideId,
        rowVersion = overrideId?.let { 1 },
        date = "2027-01-16",
        status = if (cancelled) FieldServiceMeetingStatus.CANCELLED else FieldServiceMeetingStatus.SCHEDULED,
        changed = overrideId != null,
        detailsChanged = detailsChanged,
        groupId = 1,
        groupName = "Group 1",
        startTime = "08:30",
        locationLabel = "Kingdom Hall",
        conductorParticipantId = null,
        conductorName = null,
        zoomUrl = null,
        locationNotes = null,
    )

    private val weekly = meeting("arr|2027-01-16", "arr", null)
    private val weeklyChanged = meeting("arr|2027-01-23", "arr", "ovr-1")
    private val weeklyCancelled = meeting("arr|2027-01-30", "arr", "ovr-2", cancelled = true)
    /** Moved to another time and place first, then cancelled. */
    private val weeklyChangedThenCancelled = meeting("arr|2027-02-06", "arr", "ovr-3", cancelled = true, detailsChanged = true)
    private val oneOff = meeting("one-1", null, "one-1")
    private val oneOffCancelled = meeting("one-2", null, "one-2", cancelled = true, detailsChanged = true)

    private val bundle = FieldServiceMeetingsBundle(
        today = "2027-01-11",
        from = "2027-01-11",
        to = "2027-02-21",
        canManageAllGroups = false,
        groups = listOf(FieldServiceMeetingGroup(1, "Group 1")),
        arrangements = listOf(
            FieldServiceArrangement("arr", 1, 1, "Group 1", 6, "08:30", "Kingdom Hall", null, null, null, null),
        ),
        meetings = listOf(weekly, weeklyChanged, weeklyCancelled, weeklyChangedThenCancelled, oneOff, oneOffCancelled),
        candidates = emptyList(),
    )

    @Test
    fun aWholeCongregationMeetingIsReadOnlyWithoutEveryGroup() {
        val whole = weekly.copy(key = "w|2027-01-17", arrangementId = "w", groupId = 0, groupName = "Whole congregation")
        val withWhole = bundle.copy(
            arrangements = bundle.arrangements + bundle.arrangements.single().copy(id = "w", groupId = 0, groupName = "Whole congregation"),
            meetings = bundle.meetings + whole,
        )
        val dialogs = listOf(
            FieldServiceMeetingDialog.EditArrangement("w"),
            FieldServiceMeetingDialog.RetireArrangement("w"),
            FieldServiceMeetingDialog.ChangeDate(whole.key),
            FieldServiceMeetingDialog.ConfirmDate(whole.key, FieldServiceDateAction.CANCEL),
        )
        dialogs.forEach { assertFalse(it.toString(), fieldServiceMeetingDialogStillOpen(it, withWhole)) }
        dialogs.forEach { assertTrue(it.toString(), fieldServiceMeetingDialogStillOpen(it, withWhole.copy(canManageAllGroups = true))) }
        // The group's own meeting stays changeable.
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.EditArrangement("arr"), withWhole))
        // An account that manages every group can add a whole-congregation meeting even with no group listed.
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.AddArrangement, withWhole.copy(groups = emptyList())))
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.AddArrangement, withWhole.copy(groups = emptyList(), canManageAllGroups = true)))
    }

    @Test
    fun eachDateOffersWhatCanBeDoneToIt() {
        val change = FieldServiceDateAction.CHANGE
        val cancel = FieldServiceDateAction.CANCEL
        val restore = FieldServiceDateAction.RESTORE
        val delete = FieldServiceDateAction.DELETE
        assertEquals(listOf(change, cancel), fieldServiceDateActions(weekly))
        assertEquals(listOf(change, cancel, restore), fieldServiceDateActions(weeklyChanged))
        // Only cancelled: it can be brought back as the weekly meeting is now.
        assertEquals(listOf(restore), fieldServiceDateActions(weeklyCancelled))
        // A cancelled date restored with its own changes, whose conductor is checked again, can
        // also be changed as it is restored, so another conductor can be chosen.
        assertEquals(listOf(change, restore), fieldServiceDateActions(weeklyChangedThenCancelled))
        assertEquals(listOf(change, cancel, delete), fieldServiceDateActions(oneOff))
        assertEquals(listOf(change, restore, delete), fieldServiceDateActions(oneOffCancelled))
    }

    @Test
    fun aRestoreRemovesTheStoredChangeOnlyWhenItHoldsNothingButTheCancellation() {
        // detailsChanged false: the stored change goes, and the weekly meeting is back as it is now.
        assertEquals(FieldServiceRestore.REMOVE_CHANGE, fieldServiceRestore(weeklyCancelled))
        // detailsChanged true: it goes ahead again with what was changed for that date.
        assertEquals(FieldServiceRestore.KEEP_CHANGES, fieldServiceRestore(weeklyChangedThenCancelled))
        assertEquals(FieldServiceRestore.KEEP_CHANGES, fieldServiceRestore(oneOffCancelled))
        // Back to weekly: a changed date that goes ahead loses its change.
        assertEquals(FieldServiceRestore.REMOVE_CHANGE, fieldServiceRestore(weeklyChanged))
        assertNull(fieldServiceRestore(weekly))
        assertNull(fieldServiceRestore(oneOff))
    }

    @Test
    fun aDialogClosesWhenARefreshNoLongerHasWhatItEdits() {
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.EditArrangement("arr"), bundle))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.EditArrangement("arr"), bundle.copy(arrangements = emptyList())))
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeDate(weekly.key), bundle))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeDate(weeklyCancelled.key), bundle))
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeDate(oneOffCancelled.key), bundle))
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ConfirmDate(weeklyCancelled.key, FieldServiceDateAction.RESTORE), bundle))
        // Change overseer stays while a date can be changed: never a cancelled one.
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeOverseer("arr"), bundle))
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeOverseer("arr", weekly.key), bundle))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeOverseer("arr", weeklyCancelled.key), bundle))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ChangeOverseer("arr"), bundle.copy(meetings = listOf(weeklyCancelled))))
        // Restored meanwhile (in WordPress, say): nothing is left to restore.
        val restored = bundle.copy(meetings = listOf(weekly, meeting(weeklyCancelled.key, "arr", null)))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ConfirmDate(weeklyCancelled.key, FieldServiceDateAction.RESTORE), restored))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.AddArrangement, bundle.copy(groups = emptyList())))
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.AddOneOff, null))
        val calls = ShepherdingBundle("2027-01-11", "2026-10-13", "2027-07-10", emptyList(), emptyList(), emptyList())
        assertTrue(shepherdingDialogStillOpen(ShepherdingDialog.Add, calls))
        assertFalse(shepherdingDialogStillOpen(ShepherdingDialog.Edit("gone"), calls))
    }

    @Test
    fun aStaleSaveSaysSomeoneElseChangedItAndReloads() {
        val stale = ApiException(409, "stale_row", "Stale")
        assertEquals(STALE_ROW_MESSAGE, fieldServiceMeetingProblem(stale))
        assertEquals(STALE_ROW_MESSAGE, shepherdingProblem(stale))
        assertEquals(STALE_ROW_MESSAGE, shepherdingProblem(ApiException(409, "clm_stale_row", "Stale")))
        assertEquals("Someone else changed this. Refresh and try again.", STALE_ROW_MESSAGE)
        assertTrue(stale.showsOutdatedList())
        assertTrue(ApiException(404, "not_found", "Gone").showsOutdatedList())
        assertFalse(ApiException(409, "elder_required", "Elder").showsOutdatedList())
        assertFalse(ApiException(404, "rest_no_route", "No route").showsOutdatedList())
        assertEquals(SHEPHERDING_ELDER_REQUIRED_MESSAGE, shepherdingProblem(ApiException(409, "elder_required", "Elder")))
        assertEquals("That brother is away on this date. Choose someone else, or no conductor.", fieldServiceMeetingProblem(ApiException(409, "conductor_away", "Away")))
        // Anything else is worded as the app words it elsewhere.
        assertNull(fieldServiceMeetingProblem(ApiException(500, "internal", "Oops")))
        assertNull(shepherdingProblem(java.io.IOException("offline")))
    }

    @Test
    fun eachScreenAsksForTheRangeWordPressAllows() {
        val today = LocalDate.parse("2027-01-11")
        assertEquals(LocalDate.parse("2027-01-11") to LocalDate.parse("2027-02-21"), fieldServiceMeetingsRange(today))
        // A year back to 180 days ahead, as the fixture's bundle for the same today.
        assertEquals(LocalDate.parse("2026-01-11") to LocalDate.parse("2027-07-10"), shepherdingRange(today))
    }

    @Test
    fun aDateDialogRefusedForItsWeekdayWasOpenedOnAnOutdatedList() {
        val weekday = ApiException(400, "clm_invalid_weekday", "Wrong day")
        listOf(
            FieldServiceMeetingDialog.ChangeDate(weekly.key),
            FieldServiceMeetingDialog.ConfirmDate(weekly.key, FieldServiceDateAction.CANCEL),
            FieldServiceMeetingDialog.AddOneOff,
        ).forEach { dialog ->
            val refusal = fieldServiceMeetingWriteRefusal(dialog, weekday)
            assertEquals("$dialog", STALE_ROW_MESSAGE, refusal.message)
            assertTrue("$dialog", refusal.reload)
            assertFalse("$dialog", refusal.accessLost)
        }
        // A repeating meeting's own day is what its dialog asks for: WordPress says which day is
        // wrong (the meeting's, or a first turn's), and the app's own words only when it says nothing.
        listOf(FieldServiceMeetingDialog.AddArrangement, FieldServiceMeetingDialog.EditArrangement("arr")).forEach { dialog ->
            val refusal = fieldServiceMeetingWriteRefusal(dialog, weekday)
            assertEquals("Wrong day", refusal.message)
            assertFalse(refusal.reload)
            val firstTurn = ApiException(400, "clm_invalid_weekday", "The first turn must be on a day the meeting is held.")
            assertEquals("The first turn must be on a day the meeting is held.", fieldServiceMeetingWriteRefusal(dialog, firstTurn).message)
            assertEquals("Choose a day the meeting is held.", fieldServiceMeetingWriteRefusal(dialog, ApiException(400, "invalid_weekday", " ")).message)
        }
        // The same rule covers a meeting that became monthly meanwhile: a date that is no longer
        // one of its dates is refused with this code, and the list is loaded again.
        val notAnOccurrence = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")))
            .getJSONObject("monthly").getJSONObject("notAnOccurrence")
        assertEquals("invalid_weekday", notAnOccurrence.getString("code"))
        val stale = fieldServiceMeetingWriteRefusal(
            FieldServiceMeetingDialog.ConfirmDate(weekly.key, FieldServiceDateAction.CANCEL),
            ApiException(notAnOccurrence.getInt("status"), "clm_" + notAnOccurrence.getString("code"), "This meeting is not held on that date."),
        )
        assertEquals(STALE_ROW_MESSAGE, stale.message)
        assertTrue(stale.reload)
        // The PDF export is not about a date.
        assertFalse(FieldServiceMeetingDialog.ExportPdf.isDateDialog)
    }

    @Test
    fun aConductorRefusedBecauseTheMeetingBecameCartWitnessingWasChosenOnAnOutdatedList() {
        val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")))
        // What WordPress answers when a date of a Cart Witnessing meeting is given a conductor: the
        // body is the one a date without a stored change sends (its meeting and date, no version),
        // so nothing else says the list is out of date.
        val refused = fixture.getJSONObject("olderApps").getJSONObject("cartDateConductor")
        assertEquals(setOf("arrangementId", "date", "conductorParticipantId"), refused.getJSONObject("request").keys().asSequence().toSet())
        assertEquals("conductor_not_eligible", refused.getString("code"))
        val cartLine = fixture.getJSONObject("wording").getString("cartLine")
        val becameCart = ApiException(refused.getInt("status"), "clm_" + refused.getString("code"), cartLine)
        // The app never names a conductor for a meeting it lists as Cart Witnessing, so the list is
        // out of date (the meeting was changed elsewhere): no other brother would be accepted
        // either, so the dialog says to refresh and the list is loaded again.
        listOf(
            // A date without a stored change is saved by its meeting and date, with no version.
            FieldServiceMeetingDialog.ChangeDate(weekly.key),
            FieldServiceMeetingDialog.ChangeDate(oneOff.key),
            FieldServiceMeetingDialog.EditArrangement("arr"),
        ).forEach { dialog ->
            val refusal = fieldServiceMeetingWriteRefusal(dialog, becameCart)
            assertEquals("$dialog", STALE_ROW_MESSAGE, refusal.message)
            assertTrue("$dialog", refusal.reload)
            assertFalse("$dialog", refusal.accessLost)
        }
        // A brother who really can't conduct on the date keeps the app's own sentence, and nothing is reloaded.
        listOf("That brother can no longer conduct.", "", "$cartLine ").forEach { other ->
            val refusal = fieldServiceMeetingWriteRefusal(FieldServiceMeetingDialog.ChangeDate(weekly.key), ApiException(409, "clm_conductor_not_eligible", other))
            assertEquals(other, "That brother can't conduct on this date. Choose someone else, or no conductor.", refusal.message)
            assertFalse(other, refusal.reload)
        }
        // The sentence alone, under another code, is not this rule.
        assertFalse(fieldServiceMeetingWriteRefusal(FieldServiceMeetingDialog.ChangeDate(weekly.key), ApiException(409, "clm_conductor_away", cartLine)).reload)
    }

    @Test
    fun thePdfExportStaysOpenWhileThereAreMeetingsToList() {
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ExportPdf, bundle))
        // Also for an account with nothing to add to, and with no meeting at all: the PDF then says so.
        assertTrue(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ExportPdf, bundle.copy(groups = emptyList(), arrangements = emptyList(), meetings = emptyList())))
        // Nothing loaded (a refused load drops the bundle): it closes.
        assertFalse(fieldServiceMeetingDialogStillOpen(FieldServiceMeetingDialog.ExportPdf, null))
        // It counts as an open dialog of the app, and is not busy until Share is tapped.
        assertTrue(AppUiState(fieldServiceMeetings = FieldServiceMeetingsUiState(bundle = bundle, dialog = FieldServiceMeetingDialog.ExportPdf)).appDialogOpen())
        assertFalse(FieldServiceMeetingsUiState().pdfBusy)
    }

    @Test
    fun timeLimitAndPluginRefusalsAreWordedForTypesAndMonthlyMeetings() {
        assertEquals("Choose the start time.", fieldServiceMeetingProblem(ApiException(400, "clm_invalid_time", "Enter the start time, for example 08:30.")))
        // The limit counts every type, weekly and monthly: WordPress's own sentence, never "weekly meetings".
        val limit = "The congregation already has the most field service meetings this can keep. Retire one first."
        assertEquals(limit, fieldServiceMeetingProblem(ApiException(409, "clm_too_many_arrangements", limit)))
        assertEquals(limit, fieldServiceMeetingProblem(ApiException(409, "too_many_arrangements", "")))
        assertFalse(fieldServiceMeetingProblem(ApiException(409, "too_many_arrangements", ""))!!.contains("weekly"))
        // Cart Witnessing: WordPress's sentence for the group; the app's existing one for a conductor.
        val cartGroup = "Cart Witnessing is for one group. Choose a group, not the whole congregation."
        val edit = FieldServiceMeetingDialog.EditArrangement("arr")
        val refusedGroup = fieldServiceMeetingWriteRefusal(edit, ApiException(403, "clm_group_forbidden", cartGroup))
        assertEquals(cartGroup, refusedGroup.message)
        assertFalse(refusedGroup.accessLost)
        val wholeDate = "A date of this meeting is for the whole congregation. Change that date first."
        assertEquals(wholeDate, fieldServiceMeetingWriteRefusal(edit, ApiException(403, "clm_group_forbidden", wholeDate)).message)

        // A plugin before 0.1.219 refuses each of the three new keys by name: it needs updating.
        listOf("type", "repeat", "monthWeek").forEach { key ->
            listOf("invalid_request", "clm_invalid_request").forEach { code ->
                val older = ApiException(400, code, "Unknown field: $key")
                assertTrue(older.refusesMeetingTypeKeys())
                listOf(FieldServiceMeetingDialog.AddArrangement, edit, FieldServiceMeetingDialog.AddOneOff, FieldServiceMeetingDialog.ChangeDate(oneOff.key)).forEach { dialog ->
                    val refusal = fieldServiceMeetingWriteRefusal(dialog, older)
                    assertEquals("$dialog $key", FIELD_SERVICE_MEETING_TYPES_UPDATE_MESSAGE, refusal.message)
                    // Nothing shown is out of date, and the phone keeps the screen.
                    assertFalse(refusal.reload)
                    assertFalse(refusal.accessLost)
                }
            }
        }
        assertEquals(
            "Ask an administrator to update the WordPress plugin to use meeting types and monthly meetings from this app.",
            FIELD_SERVICE_MEETING_TYPES_UPDATE_MESSAGE,
        )
        // Any other request WordPress could not read keeps the usual wording.
        listOf(
            ApiException(400, "clm_invalid_request", "Unknown field: colour"),
            ApiException(400, "clm_invalid_request", "Choose weekly or monthly."),
            ApiException(400, "clm_invalid_request", "Unknown field: type "),
            ApiException(409, "clm_invalid_request", "Unknown field: type"),
        ).forEach { other ->
            assertFalse(other.toString(), other.refusesMeetingTypeKeys())
            assertEquals("WordPress couldn't read this change. Refresh and try again.", fieldServiceMeetingWriteRefusal(edit, other).message)
        }
        assertFalse(java.io.IOException("Unknown field: type").refusesMeetingTypeKeys())
    }

    @Test
    fun aPdfThatCouldNotBePreparedSaysWhyInTheExportDialog() {
        // An older plugin has no such route.
        assertEquals(
            FIELD_SERVICE_MEETINGS_PDF_UPDATE_MESSAGE,
            fieldServiceMeetingsPdfFailureMessage(ApiException(404, "rest_no_route", "No route was found matching the URL and request method.")),
        )
        assertEquals(
            "Ask an administrator to update the WordPress plugin to share the field service meetings from this app.",
            FIELD_SERVICE_MEETINGS_PDF_UPDATE_MESSAGE,
        )
        // Slow, not offline.
        assertEquals(PUBLIC_TALK_EXPORT_TIMEOUT_MESSAGE, fieldServiceMeetingsPdfFailureMessage(java.net.SocketTimeoutException("Read timed out")))
        // This phone's PDF allowance: WordPress's own sentence, with or without the prefix.
        val limited = "This phone has prepared several PDFs already. Wait a few minutes before preparing another."
        assertEquals(limited, fieldServiceMeetingsPdfFailureMessage(ApiException(429, "rate_limited", limited)))
        assertEquals(limited, fieldServiceMeetingsPdfFailureMessage(ApiException(429, "clm_rate_limited", limited)))
        // The account may no longer arrange meetings; too many meetings to list.
        assertEquals(FIELD_SERVICE_MEETINGS_REFUSED_MESSAGE, fieldServiceMeetingsPdfFailureMessage(ApiException(403, "clm_forbidden", "No")))
        val limit = "The congregation already has the most field service meetings this can keep. Retire one first."
        assertEquals(limit, fieldServiceMeetingsPdfFailureMessage(ApiException(409, "clm_too_many_arrangements", limit)))
        // A period that is already past: WordPress's own sentence (the fixture's refusal), with or
        // without the prefix. The app's usual message for the code would say nothing useful.
        val pastPeriod = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-field-service-meetings-v1.json")))
            .getJSONObject("schedulePdf").getJSONObject("pastPeriod")
        val sentence = "That period is already past. Choose this month or a later one."
        listOf(pastPeriod.getString("code"), "clm_" + pastPeriod.getString("code")).forEach { code ->
            val past = ApiException(pastPeriod.getInt("status"), code, sentence)
            assertEquals(sentence, fieldServiceMeetingsPdfFailureMessage(past))
            assertFalse(past.userMessage.contains("past"))
        }
        assertNull(fieldServiceMeetingsPdfFailureMessage(ApiException(400, "clm_invalid_period", " ")))
        // Anything else is left to the usual message.
        assertNull(fieldServiceMeetingsPdfFailureMessage(java.io.IOException("offline")))
        assertNull(fieldServiceMeetingsPdfFailureMessage(ApiException(500, "internal", "Oops")))
    }

    @Test
    fun thePdfIsPreparedOneAtATimeAndStoppedWithItsDialog() {
        val source = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val share = source.substringAfter("fun shareFieldServiceMeetingsPdf(month: Int, year: Int, months: Int) {").substringBefore("private fun writeFieldServiceMeeting(")
        // It sits before the writer, whose text other tests read up to the Shepherding section.
        assertTrue(source.indexOf("fun shareFieldServiceMeetingsPdf(") in 0 until source.indexOf("private fun writeFieldServiceMeeting("))
        assertFalse(source.substringAfter("private fun writeFieldServiceMeeting(").substringBefore("// ---- More > Shepherding").contains("FIELD_SERVICE_MEETINGS_PDF"))
        // Only from the open Export dialog, once, and not during a save.
        assertTrue(share.contains("if (current.dialog != FieldServiceMeetingDialog.ExportPdf || current.pdfBusy || current.saving) return"))
        assertTrue(share.contains("if (!state.canManageFieldServiceMeetings()) return"))
        assertTrue(share.contains("if (blockInsecureAdminAccess(session.mode)) return"))
        // Not while any other PDF is being prepared: they share the folder the share sheet reads from.
        val busyHelper = source.substringAfter("private fun isAnyPdfExportBusy(): Boolean =").substringBefore("private suspend fun CoroutineScope.pdfShareStillLive(")
        val allBusyFlags = listOf(
            "state.fieldServiceReportBusy",
            "state.publicTalkExport?.busy == true",
            "state.awayTalkExport?.busy == true",
            "state.territoryRecord?.busy == true",
            "state.hallRotaPdfBusy",
            "state.groupVisits?.pdfBusy == true",
            "state.fieldServiceMeetings?.pdfBusy == true",
            "state.openingNoticeFile != null",
            "state.maintenancePdfBusy",
        )
        allBusyFlags.forEach { busy -> assertTrue(busy, busyHelper.contains(busy)) }
        val guard = share.substringBefore("PDF_ALREADY_PREPARING_MESSAGE")
        assertTrue(guard.contains("if (isAnyPdfExportBusy())"))
        assertTrue(share.contains("current.copy(dialogError = PDF_ALREADY_PREPARING_MESSAGE)"))
        // Every export uses the shared busy guard so none can omit another export's flag.
        val guards = Regex("""if \((.*)\) \{\n\s+state = state\.copy\([^\n]*PDF_ALREADY_PREPARING_MESSAGE""").findAll(source).map { it.groupValues[1] }.toList()
        assertEquals(9, guards.size)
        assertEquals(9, guards.count { it == "isAnyPdfExportBusy()" })
        // A late answer is wiped and never shared; a failure stays in the dialog.
        // Cancel can land while the lock is checked: the check is not stopped half-way, and the flag
        // Cancel clears is read after it, so the wipe and the delete in launchPdfShare still run.
        val liveCheck = source.substringAfter("private suspend fun CoroutineScope.pdfShareStillLive(session: MobileSession): Boolean {").substringBefore("private fun launchPdfShare(")
        assertTrue(liveCheck.contains("val late = withContext(NonCancellable) { answerArrivedTooLate(session) }"))
        assertTrue(liveCheck.contains("return !late && isActive"))
        assertTrue(share.contains("stillWanted = { pdfShareStillLive(session) && state.fieldServiceMeetings?.pdfBusy == true },"))
        assertFalse(share.contains("pdfBusy == true && !answerArrivedTooLate(session)"))
        val pipeline = source.substringAfter("private fun launchPdfShare(").substringBefore("private suspend fun stagePdfForSharing(")
        assertTrue(pipeline.contains("pdf?.bytes?.fill(0)"))
        assertTrue(pipeline.contains("val uri = stagePdfForSharing(pdf).getOrNull()"))
        assertTrue(pipeline.contains("val nextState = if (stillWanted()) onStaged(pdf, uri) else null"))
        assertTrue(pipeline.contains("if (nextState == null) {\n            if (uri != null) discardStagedPdf(pdf)"))
        // What is written back after the file was staged is the screen as it is then, read after
        // the last check: a refresh that ended meanwhile is not undone, and loading never sticks.
        val staged = share.substringAfter("onStaged = { pdf, uri ->")
        assertTrue(staged.contains("val shown = state.fieldServiceMeetings ?: return@launchPdfShare null"))
        assertEquals(2, Regex("""fieldServiceMeetings = shown\.copy\(""").findAll(staged).count())
        // Nothing the job writes is a copy read before it waited.
        val job = share.substringAfter("jobs.replace(ViewModelJobSlot.FIELD_SERVICE_MEETINGS_PDF, launchPdfShare(")
        assertEquals(
            listOf("shown", "shown", "shown"),
            Regex("""fieldServiceMeetings = (\w+)\.copy\(""").findAll(job).map { it.groupValues[1] }.toList(),
        )
        assertFalse(share.contains("latest"))
        assertTrue(share.contains("dialogError = fieldServiceMeetingsPdfFailureMessage(failure) ?: readable(failure)"))
        assertTrue(share.contains("\"The PDF could not be prepared for sharing on this phone.\""))
        assertTrue(share.contains("subject = \"Field service meetings, \$period\""))
        assertTrue(share.contains("chooserTitle = \"Share field service meetings\""))
        assertTrue(share.contains("periodLabel = period"))
        assertTrue(share.contains("val period = publicTalkSchedulePeriodLabel(month, year, months)"))
        // Cancel (closing the dialog) stops it; no other dialog opens meanwhile.
        val close = source.substringAfter("fun closeFieldServiceMeetingDialog() {").substringBefore("fun saveFieldServiceArrangement(")
        assertTrue(close.substringAfter("if (meetings.pdfBusy) {").substringBefore("}").contains("jobs.cancel(ViewModelJobSlot.FIELD_SERVICE_MEETINGS_PDF)"))
        assertTrue(close.contains("pdfBusy = false"))
        val open = source.substringAfter("fun openFieldServiceMeetingDialog(").substringBefore("fun closeFieldServiceMeetingDialog()")
        assertTrue(open.contains("if (meetings.saving || meetings.pdfBusy) return"))
        // What the dialog would edit must still be there; Change overseer says so when it has no date left.
        val gone = open.substringAfter("if (!fieldServiceMeetingDialogStillOpen(dialog, meetings.bundle)) {").substringBefore("\n        }")
        assertTrue(gone.contains("if (dialog is FieldServiceMeetingDialog.ChangeOverseer) state = state.copy(notice = OVERSEER_NO_DATES_MESSAGE)"))
        assertTrue(gone.trimEnd().endsWith("return"))
        // A refresh that closes the dialog stops it too.
        val load = source.substringAfter("fun refreshFieldServiceMeetings()").substringBefore("fun openFieldServiceMeetingDialog(")
        assertTrue(load.contains("if (current.pdfBusy && dialog == null) {"))
        assertTrue(load.contains("pdfBusy = current.pdfBusy && dialog != null"))
        // The group visits screen does the same.
        val visitsLoad = source.substringAfter("fun refreshGroupVisits()").substringBefore("fun openGroupVisitDialog(")
        assertTrue(
            visitsLoad.substringAfter("if (current.pdfBusy && dialog == null) {").substringBefore("}")
                .contains("jobs.cancel(ViewModelJobSlot.GROUP_VISITS_PDF)"),
        )
        assertTrue(visitsLoad.contains("pdfBusy = current.pdfBusy && dialog != null"))
        // The job goes with the connection, with a lock, and with the view model, via the typed registry.
        assertTrue(
            source.substringAfter("private fun clearConnectionLocalData() {").substringBefore("\n    }\n")
                .contains("jobs.cancelAll(includeAdminCredentialRefresh = true)"),
        )
        assertTrue(
            source.substringAfter("private fun clearInsecureAdminScreens(message: String) {").substringBefore("\n    }\n")
                .contains("jobs.cancelAll(includeAdminCredentialRefresh = false)"),
        )
        assertTrue(
            source.substringAfter("override fun onCleared() {").substringBefore("\n    }\n")
                .contains("jobs.cancelAll(includeAdminCredentialRefresh = true)"),
        )
        // What was typed into the group's reports is kept beside the state, so the wipe of the state misses it.
        assertTrue(
            source.substringAfter("private fun clearInsecureAdminScreens(message: String) {").substringBefore("\n    }\n")
                .contains("fieldServiceDraftState = FieldServiceDraftState()"),
        )
        // A PDF being prepared holds names: a lock clears the staged files.
        assertTrue(source.substringAfter("private fun clearInsecureAdminScreens(").substringBefore("SharedReportFiles.purge(").contains("isAnyPdfExportBusy()"))
        // The notices say weekly or monthly, by the save or else the stored meeting.
        val save = source.substringAfter("fun saveFieldServiceArrangement(").substringBefore("fun saveFieldServiceDate(")
        assertTrue(save.contains("repeatingMeetingAddedNotice(repeat)"))
        assertTrue(save.contains("repeatingMeetingSavedNotice(repeat)"))
        assertTrue(save.contains("repeatingMeetingRetiredNotice(arrangement.repeat)"))
        assertTrue(save.contains("val repeat = save.repeat"))
        assertTrue(source.contains("fieldServiceDateNotice(meeting, dialog.action)"))
        assertEquals(backToMeetingNotice(FieldServiceRepeat.WEEKLY), fieldServiceDateNotice(weeklyChanged, FieldServiceDateAction.RESTORE))
        assertEquals(
            backToMeetingNotice(FieldServiceRepeat.MONTHLY),
            fieldServiceDateNotice(weeklyChanged.copy(repeat = FieldServiceMeetingRepeat.MONTHLY), FieldServiceDateAction.RESTORE),
        )
        assertFalse(source.contains("Weekly meeting added.") || source.contains("Back to the weekly meeting."))
        // The app passes the share and the congregation's date to the dialogs.
        val app = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("onExportPdf = viewModel::shareFieldServiceMeetingsPdf"))
        assertTrue(app.contains("?: meetings.bundle?.today?.let(::parseScheduleDateOrNull)"))
    }

    @Test
    fun aRefusedRestoreSaysHowToChooseAnotherConductor() {
        val restore = FieldServiceMeetingDialog.ConfirmDate(oneOffCancelled.key, FieldServiceDateAction.RESTORE)
        val away = fieldServiceMeetingWriteRefusal(restore, ApiException(409, "clm_conductor_away", "Away"))
        assertEquals("That brother is away on this date. Use Change and restore to choose someone else, or no conductor.", away.message)
        assertTrue(fieldServiceMeetingWriteRefusal(restore, ApiException(409, "conductor_not_eligible", "No")).message!!.contains("Change and restore"))
        // The editor has a conductor list, so it says to choose there.
        assertEquals(
            "That brother is away on this date. Choose someone else, or no conductor.",
            fieldServiceMeetingWriteRefusal(FieldServiceMeetingDialog.ChangeDate(oneOffCancelled.key), ApiException(409, "clm_conductor_away", "Away")).message,
        )
    }

    @Test
    fun aRefusedChangeOfOverseerNamesOnlyWhatItsDialogOffers() {
        val dialog = FieldServiceMeetingDialog.ChangeOverseer("arr", weekly.key)
        val refused = { code: String -> fieldServiceMeetingWriteRefusal(dialog, ApiException(409, code, "No")) }
        assertEquals("That brother is away on this date. Choose someone else.", refused("clm_conductor_away").message)
        assertEquals("That brother can't conduct on this date. Choose someone else.", refused("clm_conductor_not_eligible").message)
        // Made Cart Witnessing meanwhile, the date has no conductor at all.
        val cart = fieldServiceMeetingWriteRefusal(dialog, ApiException(400, "clm_conductor_not_eligible", CART_WITNESSING_LINE))
        assertEquals(STALE_ROW_MESSAGE, cart.message)
        assertTrue(cart.reload)
    }

    @Test
    fun onlyARefusalOfThePhoneItselfDropsTheScreen() {
        val edit = FieldServiceMeetingDialog.EditArrangement("arr")
        // Not this group's: the rest of the screen stays as it is.
        val group = fieldServiceMeetingWriteRefusal(edit, ApiException(403, "clm_group_forbidden", "Not yours"))
        assertFalse(group.accessLost)
        // WordPress's own wording says which group stands in the way.
        assertEquals("Not yours", group.message)
        val otherGroupsDate = "This meeting has a date that belongs to a group you do not manage. Ask someone who manages that group."
        assertEquals(
            otherGroupsDate,
            fieldServiceMeetingWriteRefusal(edit, ApiException(403, "clm_group_forbidden", otherGroupsDate)).message,
        )
        assertEquals(
            "You can't arrange meetings for that group.",
            fieldServiceMeetingWriteRefusal(edit, ApiException(403, "clm_group_forbidden", "")).message,
        )
        val phone = fieldServiceMeetingWriteRefusal(edit, ApiException(403, "clm_forbidden", "No"))
        assertTrue(phone.accessLost)
        assertEquals(FIELD_SERVICE_MEETINGS_REFUSED_MESSAGE, phone.message)
        // Any refusal of a shepherding write: the calls and their notes are dropped.
        assertTrue(shepherdingWriteRefusal(ApiException(403, "clm_shepherding_forbidden", "No")).accessLost)
        assertTrue(shepherdingWriteRefusal(ApiException(403, "mobile_scope_forbidden", "No")).accessLost)
        assertFalse(shepherdingWriteRefusal(ApiException(409, "clm_elder_required", "Elder")).accessLost)
        assertTrue(shepherdingWriteRefusal(ApiException(409, "clm_stale_row", "Stale")).reload)
        // A bundle load refused outright, not one that failed for another reason.
        assertTrue(ApiException(403, "clm_shepherding_forbidden", "No").refusesTheScreen())
        assertFalse(ApiException(500, "internal", "Oops").refusesTheScreen())
        assertFalse(java.io.IOException("offline").refusesTheScreen())
    }

    @Test
    fun aCallThatVisitsTheElderHimselfIsSaidAndReloadedWithoutEndingShepherding() {
        val ownCall = shepherdingWriteRefusal(
            ApiException(409, "clm_shepherding_own_call", "Another elder must arrange a call that visits you."),
        )
        assertFalse(ownCall.accessLost)
        assertTrue(ownCall.reload)
        // Its own words, not the "schedule changed" text of any other 409.
        assertEquals("Another elder must arrange a call that visits you.", ownCall.message)
        assertEquals(SHEPHERDING_OWN_CALL_MESSAGE, ownCall.message)
        // A reply with no message reaches the app as "Request failed"; the words stay the same.
        val noMessage = za.org.congregationassistant.data.MobileHttpResponse(409, "{\"code\":\"clm_shepherding_own_call\"}").toException()
        assertEquals(SHEPHERDING_OWN_CALL_MESSAGE, shepherdingWriteRefusal(noMessage).message)
        // Even sent as a 403, it is about this one call, not this phone.
        val asForbidden = shepherdingWriteRefusal(ApiException(403, "clm_shepherding_own_call", "Another elder must arrange a call that visits you."))
        assertFalse(asForbidden.accessLost)
        assertTrue(asForbidden.reload)
        // shepherding_forbidden still ends Shepherding.
        val forbidden = shepherdingWriteRefusal(ApiException(403, "clm_shepherding_forbidden", "Only active elders can manage shepherding calls."))
        assertTrue(forbidden.accessLost)
        assertFalse(forbidden.reload)
        assertEquals(SHEPHERDING_REFUSED_MESSAGE, forbidden.message)
        // A stale row is as before: the stale wording and a reload, Shepherding kept.
        val stale = shepherdingWriteRefusal(ApiException(409, "clm_stale_row", "Someone else changed this. Refresh and try again."))
        assertFalse(stale.accessLost)
        assertTrue(stale.reload)
        assertEquals(STALE_ROW_MESSAGE, stale.message)
        // Another 409 that a second try can get past is said, and nothing is reloaded.
        val elder = shepherdingWriteRefusal(ApiException(409, "clm_elder_required", "Elder"))
        assertFalse(elder.reload)
        assertEquals(SHEPHERDING_ELDER_REQUIRED_MESSAGE, elder.message)
    }

    @Test
    fun detailsWordPressCanNoLongerReadAreSentAgainFromTheEditor() {
        val unreadable = ApiException(409, "clm_details_unreadable", "Unreadable")
        val edit = fieldServiceMeetingWriteRefusal(FieldServiceMeetingDialog.EditArrangement("arr"), unreadable)
        assertTrue(edit.detailsUnreadable)
        assertEquals(FIELD_SERVICE_DETAILS_UNREADABLE_MESSAGE, edit.message)
        assertTrue(fieldServiceMeetingWriteRefusal(FieldServiceMeetingDialog.ChangeDate(weekly.key), unreadable).detailsUnreadable)
        // A question has no fields to enter them in.
        val cancel = fieldServiceMeetingWriteRefusal(FieldServiceMeetingDialog.ConfirmDate(weekly.key, FieldServiceDateAction.CANCEL), unreadable)
        assertFalse(cancel.detailsUnreadable)
        assertTrue(cancel.message!!.contains("Edit the meeting"))
    }

    @Test
    fun everyCodeTheFixturesListIsWordedWithOrWithoutItsPrefix() {
        listOf(
            "contracts/fixtures/mobile-field-service-meetings-v1.json" to ::fieldServiceMeetingProblem,
            "contracts/fixtures/mobile-shepherding-v1.json" to ::shepherdingProblem,
        ).forEach { (fixture, problem) ->
            val errors = JSONObject(Files.readString(findRepositoryFile(fixture))).getJSONObject("errors")
            errors.keys().forEach { code ->
                val status = errors.getInt(code)
                val bare = problem(ApiException(status, code, "Server text"))
                assertNotNull("$fixture $code", bare)
                // Both route families send the code with clm_ before it.
                assertEquals("$fixture $code", bare, problem(ApiException(status, "clm_$code", "Server text")))
            }
        }
        // Every count other than two: none or one, or three or more.
        listOf("visitors_required", "too_many_visitors").forEach { code ->
            assertEquals(code, "Choose two visiting brothers.", shepherdingProblem(ApiException(400, "clm_$code", "Server text")))
        }
        // No WordPress sends two_visitors_required, so it has no wording of its own.
        assertNull(shepherdingProblem(ApiException(400, "clm_two_visitors_required", "Server text")))
        assertEquals(
            "Choose the visit date before marking the call done or cancelled.",
            shepherdingProblem(ApiException(400, "clm_date_required", "Server text")),
        )
        assertTrue(shepherdingProblem(ApiException(413, "clm_too_many_people", "Many"))!!.contains("WordPress"))
        assertEquals(SHEPHERDING_DATE_WINDOW_MESSAGE, shepherdingProblem(ApiException(400, "clm_date_out_of_range", "Out")))
        assertTrue(ApiException(409, "clm_not_found", "Gone").showsOutdatedList())
    }

    @Test
    fun theDeleteQuestionClosesOnceWordPressSaysThisPhoneMayNotDelete() {
        val call = ShepherdingCall(
            id = "call-1",
            rowVersion = 1,
            visitDate = "2027-01-14",
            status = ShepherdingStatus.PLANNED,
            householdParticipantId = "h-1",
            householdName = "Dora Publisher",
            visitors = emptyList(),
            notes = null,
        )
        val coordinator = ShepherdingBundle("2027-01-11", "2026-10-13", "2027-07-10", listOf(call), emptyList(), emptyList())
        assertTrue(shepherdingDialogStillOpen(ShepherdingDialog.ConfirmDelete("call-1"), coordinator))
        // The Coordinator role moved on while "Delete this call?" was open: it closes, and none opens.
        val elder = coordinator.copy(canDelete = false)
        assertFalse(shepherdingDialogStillOpen(ShepherdingDialog.ConfirmDelete("call-1"), elder))
        // He may still edit the call.
        assertTrue(shepherdingDialogStillOpen(ShepherdingDialog.Edit("call-1"), elder))
    }

    @Test
    fun aCallWithNoDateIsNeverMarkedDoneFromItsCard() {
        val call = ShepherdingCall(
            id = "call-1",
            rowVersion = 1,
            visitDate = "2027-01-14",
            status = ShepherdingStatus.PLANNED,
            householdParticipantId = "h-1",
            householdName = "Dora Publisher",
            visitors = emptyList(),
            notes = null,
        )
        assertTrue(call.canMarkDone())
        assertTrue(call.copy(status = ShepherdingStatus.POSTPONED).canMarkDone())
        assertFalse(call.copy(status = ShepherdingStatus.COMPLETED).canMarkDone())
        // Date TBD: WordPress refuses a call done with no date, so the card never offers it.
        assertFalse(call.copy(visitDate = null).canMarkDone())
        assertFalse(call.copy(visitDate = null, status = ShepherdingStatus.POSTPONED).canMarkDone())
    }

    @Test
    fun aTerritoryOnlyGroupOverseerPhoneLearnsItArrangesMeetingsFromItsGroupReports() {
        // No schedule:read: GET /schedule is never asked, so GET /field-service says it.
        val scopes = listOf("session:self", "territories:cards:read", "territories:request", "field-service:read", "field-service:write")
        val session = AppSession("device-1", DeviceMode.ADMIN, scopes)
        val reports = FieldServiceMonth(10, 2026, emptyList(), canManageFieldServiceMeetings = true)
        val overseer = AppUiState(session = session, fieldService = reports, tab = AppTab.FIELD_SERVICE_MEETINGS)
        assertTrue(overseer.canManageFieldServiceMeetings())
        assertTrue(AppTab.FIELD_SERVICE_MEETINGS in overseer.tabsFor(scopes))
        assertEquals(overseer, overseer.withFieldServiceMeetingsAccessChecked())
        // WordPress no longer says so: the screen and what it showed go.
        val withdrawn = overseer.copy(
            fieldService = reports.copy(canManageFieldServiceMeetings = false),
            fieldServiceMeetings = FieldServiceMeetingsUiState(bundle = bundle),
        ).withFieldServiceMeetingsAccessChecked()
        assertFalse(AppTab.FIELD_SERVICE_MEETINGS in withdrawn.tabsFor(scopes))
        assertNull(withdrawn.fieldServiceMeetings)
        assertEquals(AppTab.TERRITORIES, withdrawn.tab)
        // A participant phone never, whatever WordPress says.
        val participant = overseer.copy(session = session.copy(mode = DeviceMode.PARTICIPANT))
        assertFalse(participant.canManageFieldServiceMeetings())
        // A refusal reloads the group reports with the schedule, so a phone without a schedule hears it too.
        val plan = connectedLoadPlan(scopes)
        assertTrue(plan.afterScheduleEdit(withFieldService = true).fieldService)
        assertFalse(plan.afterScheduleEdit().fieldService)
    }

    @Test
    fun aRefusedLoadOrWriteDropsWhatWordPressNoLongerStandsBehind() {
        val source = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val meetingsLoad = source.substringAfter("fun refreshFieldServiceMeetings()").substringBefore("fun openFieldServiceMeetingDialog(")
        assertTrue(meetingsLoad.contains("result.getOrNull() ?: current.bundle.takeUnless { refused }"))
        assertTrue(meetingsLoad.contains("reloadScheduleAfterRefusal(withFieldService = true)"))
        val callsLoad = source.substringAfter("fun refreshShepherding()").substringBefore("fun openShepherdingDialog(")
        assertTrue(callsLoad.contains("result.getOrNull() ?: current.bundle.takeUnless { refused }"))
        val meetingsWrite = source.substringAfter("private fun writeFieldServiceMeeting(").substringBefore("// ---- More > Shepherding")
        assertTrue(meetingsWrite.contains("fieldServiceMeetingWriteRefusal(dialog, failure)"))
        assertTrue(meetingsWrite.substringAfter("if (refusal.accessLost) {").substringBefore("return@launch").contains("bundle = null"))
        val callsWrite = source.substringAfter("private fun writeShepherding(").substringBefore("private fun reloadScheduleAfterRefusal(")
        assertTrue(callsWrite.contains("shepherdingWriteRefusal(failure)"))
        assertTrue(callsWrite.contains("current.copy(bundle = null, saving = false, loadError = problem, dialog = null, dialogError = null)"))
    }

    @Test
    fun savesNameTheDialogTheyCameFromAndDialogsAreHostedByTheApp() {
        val source = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"))
        val writer = source.substringAfter("private fun writeFieldServiceMeeting(").substringBefore("// ---- More > Shepherding")
        // A save from a dialog that is no longer the one open is dropped.
        assertTrue(writer.contains("if (meetings.saving || meetings.dialog != dialog) return"))
        val shepherdingWriter = source.substringAfter("private fun writeShepherding(").substringBefore("private fun reloadScheduleAfterRefusal(")
        assertTrue(shepherdingWriter.contains("if (shepherding.saving || shepherding.dialog != dialog) return"))
        // The screens open dialogs through the view model; the app shows them.
        val app = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("FieldServiceMeetingDialogs("))
        assertTrue(app.contains("ShepherdingDialogs("))
        listOf("FieldServiceMeetingsScreen.kt", "ShepherdingScreen.kt").forEach { screen ->
            val code = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/$screen"))
            assertFalse("$screen hosts a dialog", code.contains("Dialog("))
        }
    }

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}
