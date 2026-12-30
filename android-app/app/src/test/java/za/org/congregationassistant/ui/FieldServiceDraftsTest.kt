package za.org.congregationassistant.ui

import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReport
import za.org.congregationassistant.data.GroupLeaderAccess
import za.org.congregationassistant.data.LedGroup
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.screens.PioneerLogPrefill
import za.org.congregationassistant.ui.screens.initialSelfReportDraft
import za.org.congregationassistant.ui.screens.pioneerLogPrefillSummary
import za.org.congregationassistant.ui.screens.sameAsLoaded
import za.org.congregationassistant.ui.screens.selfReportDraftKey
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.unsavedReportsCountLabel
import za.org.congregationassistant.ui.screens.validateReportsForSave
import za.org.congregationassistant.ui.screens.withPioneerLogPrefill

class FieldServiceDraftsTest {
    private val group1 = TerritoryGroup(id = 1, label = "Group 1")

    private fun report(
        id: String? = null,
        participantId: String,
        name: String,
        groupId: Int = 1,
        pioneerStatus: String = "none",
        canEdit: Boolean = true,
    ) = FieldServiceReport(
        id = id,
        participantId = participantId,
        displayName = name,
        groupId = groupId,
        month = 11,
        year = 2026,
        ministry = id != null,
        bibleStudies = 0,
        hours = null,
        pioneerAux = false,
        remarks = null,
        pioneerStatus = pioneerStatus,
        participantActive = true,
        canEdit = canEdit,
    )

    private val david = report(participantId = "p-david", name = "David Mokoena")
    private val sarah = report(participantId = "p-sarah", name = "Sarah van der Merwe")
    private val thandi = report(id = "r-thandi", participantId = "p-thandi", name = "Thandi Nkosi", canEdit = false)

    private val novemberLeaderMonth = FieldServiceMonth(
        month = 11,
        year = 2026,
        reports = listOf(david, sarah, thandi),
        groups = listOf(group1),
        groupLeaderAccess = true,
        ownGroupId = 1,
    )

    private fun leaderState(): AppUiState = AppUiState(
        session = AppSession("dev-leader", DeviceMode.PARTICIPANT, listOf("schedule:read", "assignments:self")),
        profile = DeviceProfile(
            deviceId = "dev-leader",
            mode = DeviceMode.PARTICIPANT,
            scopes = listOf("schedule:read", "assignments:self"),
            participant = ParticipantIdentity(id = "p-leader", displayName = "Group Leader"),
            accessExpiresAt = "2030-01-01 00:15:00",
            refreshExpiresAt = "2030-01-31 00:00:00",
            groupLeader = GroupLeaderAccess(
                groups = listOf(LedGroup(id = 1, label = "Group 1", role = "overseer")),
                canReadReports = true,
                canEnterMissingReports = true,
            ),
        ),
        deviceSecure = true,
        loading = false,
        fieldService = novemberLeaderMonth,
    )

    @Test
    fun `group drafts are stored in AppUiState, applied to rows, and survive state copies`() {
        val editedDavid = david.toEditable().copy(ministry = true, pioneerAux = true, hours = "30", bibleStudies = "2")
        val editedSarah = sarah.toEditable().copy(ministry = true)

        val state = leaderState()
            .withFieldServiceDraft(novemberLeaderMonth, editedDavid)
            .withFieldServiceDraft(novemberLeaderMonth, editedSarah)

        assertTrue(state.fieldServiceUnsaved)
        assertEquals(2026 to 11, state.fieldServiceDraftPeriod)
        assertEquals(2, state.fieldServiceDrafts.size)

        // Switching bottom tabs leaves drafts intact in AppUiState.
        val afterTabSwitch = state.copy(tab = AppTab.SCHEDULE)
        val rows = applyFieldServiceDrafts(
            afterTabSwitch.fieldService,
            afterTabSwitch.fieldServiceDrafts,
            afterTabSwitch.fieldServiceDraftPeriod,
        )
        assertEquals(2, rows.count { !it.sameAsLoaded() })
        assertEquals("30", rows.first { it.report.participantId == "p-david" }.hours)
        assertEquals("2", rows.first { it.report.participantId == "p-david" }.bibleStudies)
        assertTrue(rows.first { it.report.participantId == "p-sarah" }.ministry)

        // Validating and saving from hoisted drafts produces both inputs.
        val validation = rows.validateReportsForSave(groupLeaderAccess = true)
        assertNull(validation.error)
        assertEquals(listOf("p-david", "p-sarah"), validation.inputs.map { it.participantId })
    }

    @Test
    fun `reverting a publisher row back to loaded removes it from drafts`() {
        val editedDavid = david.toEditable().copy(ministry = true)
        val drafted = leaderState().withFieldServiceDraft(novemberLeaderMonth, editedDavid)
        assertEquals(1, drafted.fieldServiceDrafts.size)
        assertTrue(drafted.fieldServiceUnsaved)

        val reverted = drafted.withFieldServiceDraft(novemberLeaderMonth, david.toEditable())
        assertTrue(reverted.fieldServiceDrafts.isEmpty())
        assertNull(reverted.fieldServiceDraftPeriod)
        assertFalse(reverted.fieldServiceUnsaved)
    }

    @Test
    fun `the suggested Auxiliary pioneer tick stays off once taken off, without counting as unsaved`() {
        // An approved application and no report yet: the row opens with the tick suggested.
        val peter = report(participantId = "p-peter", name = "Peter Dlamini").copy(auxiliaryApproved = true)
        listOf(true, false).forEach { leaderPage ->
            val month = novemberLeaderMonth.copy(reports = listOf(peter, sarah), groupLeaderAccess = leaderPage)
            val start = leaderState().copy(fieldService = month)
            fun AppUiState.peterRow() =
                applyFieldServiceDrafts(month, fieldServiceDrafts, fieldServiceDraftPeriod)
                    .first { it.report.participantId == "p-peter" }
            assertTrue(start.peterRow().pioneerAux)

            // He did not pioneer: the tick is taken off and stays off, with nothing to save yet.
            val unticked = start.withFieldServiceDraft(month, start.peterRow().copy(pioneerAux = false))
            assertFalse(unticked.peterRow().pioneerAux)
            assertTrue(unticked.peterRow().sameAsLoaded())
            assertFalse(unticked.fieldServiceUnsaved)

            // What is typed next is built on the unticked row, so no auxiliary month is sent.
            val typed = unticked.withFieldServiceDraft(month, unticked.peterRow().copy(ministry = true))
            assertTrue(typed.fieldServiceUnsaved)
            val inputs = listOf(typed.peterRow()).validateReportsForSave(groupLeaderAccess = leaderPage).inputs
            assertFalse(inputs.single().pioneerAux)

            // Taking that back leaves the tick off as well.
            val untyped = typed.withFieldServiceDraft(month, typed.peterRow().copy(ministry = false))
            assertFalse(untyped.peterRow().pioneerAux)
            assertFalse(untyped.fieldServiceUnsaved)

            // A reload of the same month keeps it off, still with nothing unsaved ...
            val reloaded = untyped.withFieldServiceLoaded(month, picked = null)
            assertFalse(reloaded.peterRow().pioneerAux)
            assertFalse(reloaded.fieldServiceUnsaved)
            // ... and next to real unsaved work the flag follows that work alone.
            val withSarah = reloaded.withFieldServiceDraft(month, sarah.toEditable().copy(ministry = true))
            assertTrue(withSarah.fieldServiceUnsaved)
            assertFalse(withSarah.withFieldServiceDraft(month, sarah.toEditable()).fieldServiceUnsaved)

            // Ticked again the row is exactly as loaded, and no draft is left.
            val reticked = untyped.withFieldServiceDraft(month, untyped.peterRow().copy(pioneerAux = true))
            assertTrue(reticked.fieldServiceDrafts.isEmpty())
            assertNull(reticked.fieldServiceDraftPeriod)

            // Once the application no longer stands there is no tick to keep off, and no draft.
            val withdrawn = month.copy(reports = listOf(peter.copy(auxiliaryApproved = false), sarah))
            assertTrue(untyped.withFieldServiceLoaded(withdrawn, picked = null).fieldServiceDrafts.isEmpty())
        }
    }

    @Test
    fun `saved rows keep showing what was sent until the month is read again`() {
        val state = leaderState()
            .withFieldServiceDraft(novemberLeaderMonth, david.toEditable().copy(ministry = true))
            .withFieldServiceDraft(novemberLeaderMonth, sarah.toEditable().copy(ministry = true))

        val saved = state.withSavedFieldServiceDrafts(setOf("p-david"))
        assertTrue(saved.fieldServiceDrafts.getValue("p-david").saved)
        assertFalse(saved.fieldServiceDrafts.getValue("p-sarah").saved)
        // Still on screen while the read is on its way, and if it fails.
        val rows = applyFieldServiceDrafts(saved.fieldService, saved.fieldServiceDrafts, saved.fieldServiceDraftPeriod)
        assertTrue(rows.first { it.report.participantId == "p-david" }.ministry)

        val reloaded = novemberLeaderMonth.copy(
            reports = listOf(david.copy(id = "r-david", ministry = true, canEdit = false), sarah, thandi),
        )
        val afterReload = saved.withFieldServiceLoaded(reloaded, picked = null)
        assertEquals(setOf("p-sarah"), afterReload.fieldServiceDrafts.keys)
        assertTrue(afterReload.fieldServiceUnsaved)

        val discarded = state.withoutFieldServiceDrafts()
        assertTrue(discarded.fieldServiceDrafts.isEmpty())
        assertNull(discarded.fieldServiceDraftPeriod)
        assertFalse(discarded.fieldServiceUnsaved)
    }

    @Test
    fun `an administrator's draft goes once someone else changed that report`() {
        val month = novemberLeaderMonth.copy(groupLeaderAccess = false)
        val state = leaderState().copy(fieldService = month)
            .withFieldServiceDraft(month, david.toEditable().copy(ministry = true))
            .withFieldServiceDraft(month, sarah.toEditable().copy(ministry = true))

        val reloaded = month.copy(
            reports = listOf(david, sarah.copy(id = "r-sarah", ministry = true, hours = "50"), thandi),
        )
        val afterReload = state.withFieldServiceLoaded(reloaded, picked = null)
        assertEquals(setOf("p-david"), afterReload.fieldServiceDrafts.keys)
        val rows = applyFieldServiceDrafts(reloaded, state.fieldServiceDrafts, state.fieldServiceDraftPeriod)
        assertEquals("50", rows.first { it.report.participantId == "p-sarah" }.hours)
    }

    @Test
    fun `revoking screen lock or leadership wipes in-memory group drafts immediately`() {
        val editedDavid = david.toEditable().copy(ministry = true, hours = "15", pioneerAux = true)
        val drafted = leaderState().withFieldServiceDraft(novemberLeaderMonth, editedDavid)

        assertTrue(drafted.holdsGroupReports())
        assertTrue(drafted.copy(fieldService = null).holdsGroupReports())

        listOf(false, true).forEach { dropLeadership ->
            val wiped = drafted.withoutGroupLeaderReports(dropLeadership = dropLeadership)
            assertTrue(wiped.fieldServiceDrafts.isEmpty())
            assertNull(wiped.fieldServiceDraftPeriod)
            assertFalse(wiped.fieldServiceUnsaved)
            assertNull(wiped.fieldService)
            assertFalse(wiped.holdsGroupReports())
        }
    }

    @Test
    fun `reloading the month keeps valid unsaved drafts and prunes reports sent meanwhile`() {
        val editedDavid = david.toEditable().copy(ministry = true)
        val editedSarah = sarah.toEditable().copy(ministry = true)
        val drafted = leaderState()
            .withFieldServiceDraft(novemberLeaderMonth, editedDavid)
            .withFieldServiceDraft(novemberLeaderMonth, editedSarah)

        // Sarah's report was sent meanwhile; David still has none.
        val reloaded = novemberLeaderMonth.copy(
            reports = listOf(david, sarah.copy(id = "r-sarah", ministry = true, canEdit = false), thandi),
        )
        val afterReload = drafted.withFieldServiceLoaded(reloaded, picked = null)
        assertEquals(setOf("p-david"), afterReload.fieldServiceDrafts.keys)
        assertEquals(2026 to 11, afterReload.fieldServiceDraftPeriod)
        assertTrue(afterReload.fieldServiceUnsaved)

        // Loading a different month clears drafts from the previous month.
        val october = novemberLeaderMonth.copy(month = 10, reports = listOf(david.copy(month = 10)))
        val afterMonthChange = drafted.withFieldServiceLoaded(october, picked = 10 to 2026)
        assertTrue(afterMonthChange.fieldServiceDrafts.isEmpty())
        assertNull(afterMonthChange.fieldServiceDraftPeriod)
        assertFalse(afterMonthChange.fieldServiceUnsaved)
    }

    @Test
    fun `self-report editor state and drafts survive copies and clear on submit or cancel`() {
        val person = SelfReportPerson(
            participantId = "self-1",
            displayName = "David Mokoena",
            isSelf = true,
            pioneerStatus = "regular",
            isContinuousAuxiliary = false,
            months = emptyList(),
        )
        val entry = SelfReportMonth(
            month = 11,
            year = 2026,
            report = SelfReport(
                sharedInMinistry = false,
                bibleStudies = 0,
                auxiliaryPioneer = false,
                hours = null,
                remarks = null,
                sentBy = "you",
                locked = false,
            ),
            due = true,
            dueFrom = LocalDate.of(2026, 12, 1),
        )
        val key = selfReportDraftKey(person.participantId, entry.year, entry.month)
        val initial = initialSelfReportDraft(person, entry)

        val opened = SelfReportUiState(loading = false).withOpenedEditor(key, initial)
        assertEquals(key, opened.editingKey)
        assertEquals(initial, opened.drafts[key])

        val typed = opened.withUpdatedDraft(
            key,
            initial.copy(
                sharedInMinistry = true,
                bibleStudies = "3",
                hours = "50",
                remarks = "Pioneer school week",
            ),
        )
        assertEquals("50", typed.drafts[key]?.hours)
        assertEquals("3", typed.drafts[key]?.bibleStudies)
        assertEquals("Pioneer school week", typed.drafts[key]?.remarks)

        // Cancelling closes the editor and clears the draft.
        val cancelled = typed.withCancelledEditor()
        assertNull(cancelled.editingKey)
        assertFalse(key in cancelled.drafts)

        // Successful submit closes the editor and clears only the submitted key.
        val submitted = typed.withSubmittedDraftCleared(key)
        assertNull(submitted.editingKey)
        assertFalse(key in submitted.drafts)
    }

    @Test
    fun `a self-report draft goes once WordPress has another report for that month`() {
        val open = SelfReportMonth(month = 11, year = 2026, report = null, due = true, dueFrom = LocalDate.of(2026, 12, 1))
        val person = SelfReportPerson(
            participantId = "self-1",
            displayName = "David Mokoena",
            isSelf = true,
            pioneerStatus = "none",
            isContinuousAuxiliary = false,
            months = listOf(open),
        )
        val key = selfReportDraftKey("self-1", 2026, 11)
        val typed = SelfReportUiState(loading = false)
            .withOpenedEditor(key, initialSelfReportDraft(person, open).copy(bibleStudies = "2"))

        val unchanged = typed.withLoadedOverview(SelfReportOverview(people = listOf(person)))
        assertEquals(key, unchanged.editingKey)
        assertEquals("2", unchanged.drafts[key]?.bibleStudies)

        val sent = SelfReport(
            sharedInMinistry = true,
            bibleStudies = 1,
            auxiliaryPioneer = false,
            hours = null,
            remarks = null,
            sentBy = "someone-else",
            locked = false,
        )
        val changed = typed.withLoadedOverview(
            SelfReportOverview(people = listOf(person.copy(months = listOf(open.copy(report = sent))))),
        )
        assertNull(changed.editingKey)
        assertTrue(changed.drafts.isEmpty())
        assertTrue(typed.withLoadedOverview(SelfReportOverview(people = emptyList())).drafts.isEmpty())
    }

    private val pioneerMonth = SelfReportMonth(
        month = 11,
        year = 2026,
        report = null,
        due = true,
        dueFrom = LocalDate.of(2026, 12, 1),
    )
    private val pioneer = SelfReportPerson(
        participantId = "self-1",
        displayName = "David Mokoena",
        isSelf = true,
        pioneerStatus = "regular",
        isContinuousAuxiliary = false,
        months = listOf(pioneerMonth),
    )
    private val pioneerKey = selfReportDraftKey("self-1", 2026, 11)
    private val logged = PioneerLogPrefill(wholeHours = 52, loggedMinutes = 3_140, creditMinutes = 0, leftoverMinutes = 20)

    @Test
    fun `the pioneer log fills in the hours of the draft as it is when the log arrives`() {
        val opened = SelfReportUiState(loading = false)
            .withOpenedEditor(pioneerKey, initialSelfReportDraft(pioneer, pioneerMonth))
        // "Use my pioneer log" was tapped here. While the log is on its way the person keeps typing.
        val typedWhileLoading = opened
            .withUpdatedDraft(pioneerKey, opened.drafts.getValue(pioneerKey).copy(bibleStudies = "3"))
            .let { it.withUpdatedDraft(pioneerKey, it.drafts.getValue(pioneerKey).copy(remarks = "Pioneer school week")) }
            .let { it.withUpdatedDraft(pioneerKey, it.drafts.getValue(pioneerKey).copy(sharedInMinistry = true)) }

        val filled = typedWhileLoading.withTransformedDraft(pioneerKey) { it.withPioneerLogPrefill(logged) }

        val draft = filled.drafts.getValue(pioneerKey)
        assertEquals("52", draft.hours)
        assertEquals("3", draft.bibleStudies)
        assertEquals("Pioneer school week", draft.remarks)
        assertTrue(draft.sharedInMinistry)
        assertNull(draft.loaded)
        assertEquals(pioneerKey, filled.editingKey)
        // Only the hours differ from what was typed.
        assertEquals(typedWhileLoading.drafts.getValue(pioneerKey).copy(hours = "52"), draft)
    }

    @Test
    fun `an empty or missing pioneer log leaves the typed hours alone`() {
        val typed = initialSelfReportDraft(pioneer, pioneerMonth).copy(hours = "48", bibleStudies = "1")

        assertEquals(typed, typed.withPioneerLogPrefill(null))
        assertEquals(
            typed,
            typed.withPioneerLogPrefill(PioneerLogPrefill(wholeHours = 0, loggedMinutes = 0, creditMinutes = 0, leftoverMinutes = 0)),
        )
        // Under an hour logged is still a log: the whole hours (0) go in, the minutes are left over.
        assertEquals(
            "0",
            typed.withPioneerLogPrefill(PioneerLogPrefill(wholeHours = 0, loggedMinutes = 45, creditMinutes = 0, leftoverMinutes = 45)).hours,
        )
        // Credit time never goes into the hours; without a box for it nothing changes.
        val creditOnly = PioneerLogPrefill(wholeHours = 0, loggedMinutes = 0, creditMinutes = 100, leftoverMinutes = 0)
        assertEquals(typed, typed.withPioneerLogPrefill(creditOnly))
        // With the box, both boxes become what the log holds.
        assertEquals(typed.copy(hours = "", creditHours = "1.67"), typed.withPioneerLogPrefill(creditOnly, reportsCredit = true))
        // Nothing logged at all changes neither.
        val both = typed.copy(creditHours = "5")
        assertEquals(both, both.withPioneerLogPrefill(null, reportsCredit = true))
        assertEquals(both, both.withPioneerLogPrefill(creditOnly.copy(creditMinutes = 0), reportsCredit = true))
    }

    @Test
    fun `the pioneer log empties the box of a kind of time that is not logged, and the note says so`() {
        // Credit that was changed to ministry time in the log after the report was filled in.
        val before = initialSelfReportDraft(pioneer, pioneerMonth).copy(hours = "45", creditHours = "5")
        val ministryOnly = PioneerLogPrefill(wholeHours = 50, loggedMinutes = 3_000, creditMinutes = 0, leftoverMinutes = 0)
        val after = before.withPioneerLogPrefill(ministryOnly, reportsCredit = true)
        assertEquals(before.copy(hours = "50", creditHours = ""), after)
        assertEquals(
            "Filled in 50 hours from your pioneer log. No credit hours are logged, so that box was emptied.",
            pioneerLogPrefillSummary(ministryOnly, "November 2026", reportsCredit = true, before = before),
        )
        // Pressed again, there is nothing more to empty.
        assertEquals(
            "Filled in 50 hours from your pioneer log.",
            pioneerLogPrefillSummary(ministryOnly, "November 2026", reportsCredit = true, before = after),
        )

        // An older version put the credit time into the hours: it comes out of them again.
        val older = before.copy(hours = "8", creditHours = "")
        val creditOnly = PioneerLogPrefill(wholeHours = 0, loggedMinutes = 0, creditMinutes = 480, leftoverMinutes = 0)
        assertEquals(older.copy(hours = "", creditHours = "8"), older.withPioneerLogPrefill(creditOnly, reportsCredit = true))
        assertEquals(
            "Filled in 8 credit hours from your pioneer log. No ministry hours are logged, so that box was emptied.",
            pioneerLogPrefillSummary(creditOnly, "November 2026", reportsCredit = true, before = older),
        )
    }

    @Test
    fun `a pioneer log that arrives after the draft has gone does not bring it back`() {
        val opened = SelfReportUiState(loading = false)
            .withOpenedEditor(pioneerKey, initialSelfReportDraft(pioneer, pioneerMonth).copy(bibleStudies = "2"))
        val fill: (SelfReportDraftState) -> SelfReportDraftState = { it.withPioneerLogPrefill(logged) }

        // Cancelled while the log was loading.
        val cancelled = opened.withCancelledEditor()
        assertSame(cancelled, cancelled.withTransformedDraft(pioneerKey, fill))

        // Sent while the log was loading.
        val sent = opened.withSubmittedDraftCleared(pioneerKey)
        assertSame(sent, sent.withTransformedDraft(pioneerKey, fill))

        // Somebody else recorded that month meanwhile: the draft was dropped, and stays dropped.
        val recorded = SelfReport(
            sharedInMinistry = true,
            bibleStudies = 1,
            auxiliaryPioneer = false,
            hours = "50",
            remarks = null,
            sentBy = "someone-else",
            locked = false,
        )
        val changed = opened.withLoadedOverview(
            SelfReportOverview(people = listOf(pioneer.copy(months = listOf(pioneerMonth.copy(report = recorded))))),
        )
        assertTrue(changed.withTransformedDraft(pioneerKey, fill).drafts.isEmpty())

        // Another month's draft is never touched.
        val otherKey = selfReportDraftKey("self-1", 2026, 10)
        val other = opened.withOpenedEditor(otherKey, initialSelfReportDraft(pioneer, pioneerMonth.copy(month = 10)))
        assertEquals("", other.withTransformedDraft(pioneerKey, fill).drafts.getValue(otherKey).hours)
    }

    @Test
    fun `a prefilled draft is still dropped when its month's report changed, and kept when it did not`() {
        val filled = SelfReportUiState(loading = false)
            .withOpenedEditor(pioneerKey, initialSelfReportDraft(pioneer, pioneerMonth))
            .withTransformedDraft(pioneerKey) { it.withPioneerLogPrefill(logged) }
        val same = SelfReportOverview(people = listOf(pioneer))

        assertEquals("52", filled.withLoadedOverview(same).drafts.getValue(pioneerKey).hours)
        // A full load reads the reports too, and treats the draft the same way.
        val afterFullLoad = selfReportsAfterLoad(filled, Result.success(same), permitted = true)
        assertEquals("52", afterFullLoad?.drafts?.get(pioneerKey)?.hours)
        assertEquals(pioneerKey, afterFullLoad?.editingKey)

        val recorded = SelfReport(
            sharedInMinistry = true,
            bibleStudies = 0,
            auxiliaryPioneer = false,
            hours = "40",
            remarks = null,
            sentBy = "secretary",
            locked = false,
        )
        val changedOverview = SelfReportOverview(
            people = listOf(pioneer.copy(months = listOf(pioneerMonth.copy(report = recorded)))),
        )
        val afterChange = selfReportsAfterLoad(filled, Result.success(changedOverview), permitted = true)
        assertTrue(afterChange?.drafts.orEmpty().isEmpty())
        assertNull(afterChange?.editingKey)
        // Once the phone may no longer send reports, the drafts go with them.
        assertNull(selfReportsAfterLoad(filled, Result.success(same), permitted = false))
    }

    @Test
    fun `self-report drafts go with the session and group drafts with their permission`() {
        val withSelfDraft = leaderState().copy(
            selfReports = SelfReportUiState(loading = false)
                .withOpenedEditor(pioneerKey, initialSelfReportDraft(pioneer, pioneerMonth).copy(hours = "52")),
        ).withFieldServiceDraft(novemberLeaderMonth, david.toEditable().copy(ministry = true))

        // Another session, or none, starts from a new state: nothing typed is carried along.
        val fresh = AppUiState(textScale = withSelfDraft.textScale)
        assertNull(fresh.selfReports)
        assertTrue(fresh.fieldServiceDrafts.isEmpty())
        assertNull(fresh.fieldServiceDraftPeriod)

        // A full load that no longer allows the group's reports drops what was typed into them.
        val denied = withSelfDraft.withFullLoadFieldService(allowed = false, answer = null, picked = null)
        assertTrue(denied.fieldServiceDrafts.isEmpty())
        assertNull(denied.fieldServiceDraftPeriod)
        assertFalse(denied.fieldServiceUnsaved)
        // The phone's own report is another permission: its draft stays.
        assertEquals("52", denied.selfReports?.drafts?.get(pioneerKey)?.hours)
    }

    @Test
    fun `unsaved report count label uses singular and plural wording`() {
        assertEquals("1 unsaved report", unsavedReportsCountLabel(1))
        assertEquals("2 unsaved reports", unsavedReportsCountLabel(2))
        assertEquals("3 unsaved reports", unsavedReportsCountLabel(3))
    }
}
