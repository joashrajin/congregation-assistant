package za.org.congregationassistant.ui

import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import org.json.JSONObject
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
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.SelfReport
import za.org.congregationassistant.data.SelfReportMonth
import za.org.congregationassistant.data.SelfReportOverview
import za.org.congregationassistant.data.SelfReportPerson
import za.org.congregationassistant.data.TerritoryGroup
import za.org.congregationassistant.ui.screens.FIELD_SERVICE_OWN_ROW_NOTE
import za.org.congregationassistant.ui.screens.GROUP_LEADER_OTHERS_SENT_TITLE
import za.org.congregationassistant.ui.screens.GroupLeaderPageFoot
import za.org.congregationassistant.ui.screens.OwnReportAbove
import za.org.congregationassistant.ui.screens.fieldServiceAnyRowEditable
import za.org.congregationassistant.ui.screens.fieldServiceOwnRowInMyReport
import za.org.congregationassistant.ui.screens.fieldServicePageRowEditable
import za.org.congregationassistant.ui.screens.fieldServiceRowInMyReport
import za.org.congregationassistant.ui.screens.fieldServiceRowPointsToMyReport
import za.org.congregationassistant.ui.screens.fieldServiceSections
import za.org.congregationassistant.ui.screens.groupLeaderPageFoot
import za.org.congregationassistant.ui.screens.ownReportAbove
import za.org.congregationassistant.ui.screens.selfReportMonthCanSend
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.validateReportsForSave
import za.org.congregationassistant.ui.screens.withOwnRowAsLoaded

/**
 * The phone's own row among Field service's group reports (review of #449, Android lane). It is
 * listed in its group and marked You. For a month My report at the top of the page can send or
 * correct, it is changed only up there: the group list neither fills it in nor saves it, it never
 * offers Save on its own, and its card points to My report. In a month My report can't send (an
 * older one, one the secretary recorded) it is like any other row. A report sent in My report
 * reads the group's month again on an administrator phone too, so that row shows what was sent.
 */
class FieldServiceOwnRowReviewAndroidLaneTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-group-leader-v1.json")))

    /** The contract's leaderList (November 2026), for Philip Palmer (p-philip), who leads Group 2. */
    private val leaderMonth: FieldServiceMonth = JsonCodec.fieldServiceMonth(fixture.getJSONObject("leaderList").toString())
    private val thandi = leaderMonth.reports[0]
    private val sipho = leaderMonth.reports[1]

    /** His own row as WordPress sends it on the leader path: no report yet, so he may fill it in. */
    private val philip = sipho.copy(participantId = "p-philip", displayName = "Philip Palmer")
    private val sentPhilip = philip.copy(id = "r-philip", ministry = true, canEdit = false)
    private val sentSipho = sipho.copy(id = "r-sipho", ministry = true, canEdit = false)
    private val today = LocalDate.of(2026, 12, 4)

    // ---- what My report says about the phone's own month ---------------------------------------

    @Test
    fun `My report holds the own row only for a month it can send or correct`() {
        val november = leaderMonth.copy(reports = listOf(thandi, sipho, philip))
        val december = november.inMonth(12, 2026)

        // No My report on the page (no assignments:self): the row is like any other.
        assertNull(ownReportAbove(null, november))
        // Still loading, or it could not be loaded: not known yet.
        assertEquals(OwnReportAbove.NOT_LOADED, ownReportAbove(SelfReportUiState(), november))
        assertEquals(OwnReportAbove.NOT_LOADED, ownReportAbove(SelfReportUiState(loading = false, error = "Offline"), november))
        // November is due and not sent, or sent from an app: My report sends or corrects it.
        assertEquals(OwnReportAbove.SENDS, ownReportAbove(myReport("p-philip"), november))
        assertEquals(OwnReportAbove.SENDS, ownReportAbove(myReport("p-philip", november = selfMonth(11, sent("you"))), november))
        assertEquals(OwnReportAbove.SENDS, ownReportAbove(myReport("p-philip", november = selfMonth(11, sent("someone-else"))), november))
        // December, still running, is offered early.
        assertEquals(OwnReportAbove.SENDS, ownReportAbove(myReport("p-philip"), december))

        // An older month it does not list, or one still to come, is not My report's.
        assertNull(ownReportAbove(myReport("p-philip"), november.inMonth(9, 2026)))
        assertNull(ownReportAbove(myReport("p-philip"), november.inMonth(1, 2027)))
        // Nor is one the secretary recorded ("Ask the secretary if it needs to change") ...
        val recorded = myReport("p-philip", november = selfMonth(11, sent("congregation", locked = true)))
        assertNull(ownReportAbove(recorded, november))
        // ... or one from before he joined ("No report is needed for this month").
        assertNull(ownReportAbove(myReport("p-philip", november = selfMonth(11, null, dueFrom = null)), november))
        // Only the phone's own entries count: a family member's month holds nothing of his row.
        val familyOnly = recorded.copy(
            overview = recorded.overview?.let { it.copy(people = it.people + person("p-anele", isSelf = false, selfMonth(11, null))) },
        )
        assertNull(ownReportAbove(familyOnly, november))
        // A month with no publisher linked to the phone has no own row.
        assertNull(fieldServiceSections(november.copy(ownParticipantId = null), OwnReportAbove.SENDS).ownRowInMyReport)

        // The same rule decides My report's own Send report, Send early and Correct report buttons.
        assertTrue(selfReportMonthCanSend(selfMonth(11, null)))
        assertTrue(selfReportMonthCanSend(selfMonth(12, null)))
        assertTrue(selfReportMonthCanSend(selfMonth(11, sent("you"))))
        assertFalse(selfReportMonthCanSend(selfMonth(11, sent("congregation", locked = true))))
        assertFalse(selfReportMonthCanSend(selfMonth(11, null, dueFrom = null)))
    }

    // ---- the leader's own row (K23) ----------------------------------------------------------

    @Test
    fun `with My report on the page the leader's own row is listed but filled in only up there`() {
        val month = leaderMonth.copy(reports = listOf(thandi, sipho, philip))
        assertEquals("p-philip", month.ownParticipantId)

        val sections = fieldServiceSections(month, ownReportAbove(myReport("p-philip"), month))

        // Listed with his group, so he sees every publisher of it ...
        assertEquals(listOf("p-thandi", "p-sipho", "p-philip"), sections.own.single().reports.map { it.participantId })
        assertEquals("p-philip", sections.ownRowInMyReport)
        assertEquals(OwnReportAbove.SENDS, sections.ownReportAbove)
        // ... but read-only there, with a line pointing to My report, while Sipho can still be filled in.
        assertFalse(fieldServicePageRowEditable(month, sections, philip, canWrite = true))
        assertTrue(fieldServiceRowInMyReport(month, sections, philip, canWrite = true))
        assertTrue(fieldServiceRowPointsToMyReport(month, sections, philip, canWrite = true))
        assertTrue(fieldServicePageRowEditable(month, sections, sipho, canWrite = true))
        assertFalse(fieldServiceRowPointsToMyReport(month, sections, sipho, canWrite = true))
        assertFalse(fieldServicePageRowEditable(month, sections, thandi, canWrite = true))
        // Once sent, his row is read-only like every sent row on his page, with nothing to point to.
        assertFalse(fieldServiceRowPointsToMyReport(month, sections, sentPhilip, canWrite = true))
        // A phone that may not fill in reports has nothing to point to either.
        assertFalse(fieldServiceRowPointsToMyReport(month, sections, philip, canWrite = false))
        assertEquals("Send or correct your own report in My report above.", FIELD_SERVICE_OWN_ROW_NOTE)
    }

    @Test
    fun `without My report on the page the own row is filled in like any other`() {
        val month = leaderMonth.copy(reports = listOf(thandi, sipho, philip))

        val sections = fieldServiceSections(month, ownReportAbove(null, month))

        assertNull(sections.ownRowInMyReport)
        assertNull(sections.ownReportAbove)
        assertTrue(fieldServicePageRowEditable(month, sections, philip, canWrite = true))
        assertFalse(fieldServiceRowInMyReport(month, sections, philip, canWrite = true))
        assertFalse(fieldServiceRowPointsToMyReport(month, sections, philip, canWrite = true))
        val onlyHisMissing = leaderMonth.copy(reports = listOf(thandi, sentSipho, philip))
        assertTrue(fieldServiceAnyRowEditable(onlyHisMissing, fieldServiceSections(onlyHisMissing), canWrite = true))
    }

    @Test
    fun `while My report is still loading the own row waits read-only, with no line yet`() {
        val month = leaderMonth.copy(reports = listOf(thandi, sentSipho, philip))
        val loading = ownReportAbove(SelfReportUiState(), month)

        val sections = fieldServiceSections(month, loading)

        assertEquals("p-philip", sections.ownRowInMyReport)
        assertEquals(OwnReportAbove.NOT_LOADED, sections.ownReportAbove)
        // Read-only, so nothing typed there is lost when My report comes, but not yet said to be
        // sent up there: My report may turn out not to send this month.
        assertFalse(fieldServicePageRowEditable(month, sections, philip, canWrite = true))
        assertFalse(fieldServiceRowPointsToMyReport(month, sections, philip, canWrite = true))
        // It offers no Save alone, and the foot does not call his open month closed meanwhile.
        assertFalse(fieldServiceAnyRowEditable(month, sections, canWrite = true))
        assertEquals(GroupLeaderPageFoot.OTHERS_SENT, groupLeaderPageFoot(month, sections, canWrite = true, today = today))
        // Something typed in it before My report came is neither shown nor saved.
        val typed = month.reports.map { if (it.participantId == "p-philip") it.toEditable().copy(ministry = true) else it.toEditable() }
        val shown = typed.withOwnRowAsLoaded(fieldServiceOwnRowInMyReport(month, loading))
        assertEquals(month.reports.map { it.toEditable() }, shown)
        assertEquals("No changes to save.", shown.validateReportsForSave(groupLeaderAccess = true).error)
    }

    @Test
    fun `Save never sends the own row My report covers, even with something typed in it`() {
        val month = leaderMonth.copy(reports = listOf(thandi, sipho, philip))
        // His own row typed in the list (before My report came), and Sipho's filled in.
        val typed = month.reports.map { row ->
            when (row.participantId) {
                "p-philip" -> row.toEditable().copy(ministry = true, bibleStudies = "2")
                "p-sipho" -> row.toEditable().copy(ministry = true, bibleStudies = "1")
                else -> row.toEditable()
            }
        }

        val shown = typed.withOwnRowAsLoaded("p-philip")

        // His row shows what WordPress sent; Sipho's keeps what was typed.
        assertEquals(philip.toEditable(), shown.single { it.report.participantId == "p-philip" })
        assertEquals("1", shown.single { it.report.participantId == "p-sipho" }.bibleStudies)
        val inputs = shown.validateReportsForSave(groupLeaderAccess = true).inputs
        assertEquals(listOf("p-sipho"), inputs.map { it.participantId })
        assertEquals(listOf(""), inputs.map { it.remarks })
        // Only his own row typed: nothing to save.
        val onlyHis = typed.map { if (it.report.participantId == "p-sipho") it.report.toEditable() else it }
        assertEquals("No changes to save.", onlyHis.withOwnRowAsLoaded("p-philip").validateReportsForSave(groupLeaderAccess = true).error)
        // Without My report on the page nothing changes.
        assertSame(typed, typed.withOwnRowAsLoaded(null))
    }

    // ---- the foot of his page (K23, K26) -------------------------------------------------------

    @Test
    fun `when only his own report is missing the foot says every other one is sent, with no Save`() {
        fun foot(month: FieldServiceMonth, selfReports: SelfReportUiState?) =
            groupLeaderPageFoot(month, fieldServiceSections(month, ownReportAbove(selfReports, month)), canWrite = true, today = today)
        val his = myReport("p-philip")
        val onlyHisMissing = leaderMonth.copy(reports = listOf(thandi, sentSipho, philip))

        // With My report on the page his row never offers Save alone, and the foot does not say
        // "All reports sent" beside his own "Not sent yet".
        val sections = fieldServiceSections(onlyHisMissing, ownReportAbove(his, onlyHisMissing))
        assertFalse(fieldServiceAnyRowEditable(onlyHisMissing, sections, canWrite = true))
        assertEquals(GroupLeaderPageFoot.OTHERS_SENT, foot(onlyHisMissing, his))
        assertEquals("All other reports sent", GROUP_LEADER_OTHERS_SENT_TITLE)
        // Without My report his row is filled in here, so the page offers Save.
        assertEquals(GroupLeaderPageFoot.SAVE, foot(onlyHisMissing, null))
        // Another missing report still offers Save; with his own sent too, all are sent.
        assertEquals(GroupLeaderPageFoot.SAVE, foot(leaderMonth.copy(reports = listOf(thandi, sipho, philip)), his))
        val allSent = leaderMonth.copy(reports = listOf(thandi, sentSipho, sentPhilip))
        val hisSent = myReport("p-philip", november = selfMonth(11, sent("you")))
        assertEquals(GroupLeaderPageFoot.ALL_SENT, foot(allSent, hisSent))
        assertEquals(GroupLeaderPageFoot.ALL_SENT, foot(allSent, null))
        // A month WordPress closed (every row canEdit false) stays closed, even with only his
        // missing: My report does not list it either.
        val closed = leaderMonth.copy(
            month = 8,
            reports = listOf(thandi, sentSipho, philip).map { it.copy(month = 8, canEdit = false) },
        )
        assertEquals(GroupLeaderPageFoot.CLOSED, foot(closed, his))
        // A month still to come stays not started.
        val next = leaderMonth.copy(
            month = 1,
            year = 2027,
            reports = listOf(thandi, sipho, philip).map { it.copy(month = 1, year = 2027, id = null, canEdit = false) },
        )
        assertEquals(GroupLeaderPageFoot.NOT_STARTED, foot(next, his))
    }

    // ---- an administrator linked to a publisher (K22) -----------------------------------------

    @Test
    fun `an administrator's own row beside My report is read-only, and a stale copy of it is never saved`() {
        val month = adminMonth(11)
        val ruth = month.reports[0]
        val lerato = month.reports[1]
        // She sent November in My report (ministry, 2 studies, a remark): it corrects it there.
        val sentHere = myReport("p-ruth", november = selfMonth(11, sent("you", ministry = true, studies = 2, remarks = "Away two weeks")))
        val sections = fieldServiceSections(month, ownReportAbove(sentHere, month))

        // WordPress lets an administrator change every row, but hers is sent in My report.
        assertTrue(month.reports.all { it.canEdit })
        assertFalse(fieldServicePageRowEditable(month, sections, ruth, canWrite = true))
        assertTrue(fieldServiceRowPointsToMyReport(month, sections, ruth, canWrite = true))
        assertTrue(fieldServicePageRowEditable(month, sections, lerato, canWrite = true))
        // Without My report on the page (no assignments:self) her row is changed like any other.
        assertTrue(fieldServicePageRowEditable(month, fieldServiceSections(month), ruth, canWrite = true))

        // Her row as loaded before she sent November: even "fixed" in the list, Save sends nothing
        // for it, so it can't overwrite her report as the congregation's, wipe her remark or lock
        // My report.
        val fixedInList = month.reports.map { row ->
            if (row.participantId == "p-ruth") row.toEditable().copy(ministry = true, bibleStudies = "2") else row.toEditable()
        }
        val save = fixedInList.withOwnRowAsLoaded(sections.ownRowInMyReport).validateReportsForSave(groupLeaderAccess = false)
        assertEquals("No changes to save.", save.error)
        assertTrue(save.inputs.isEmpty())
    }

    @Test
    fun `an administrator's own row in a month My report can't send is changed like any other, with no line`() {
        val listed = myReport("p-ruth")

        // September, which My report no longer lists ("Ask the secretary to change an older month"):
        // nothing else on the page changes her report then, so the list does, as in WordPress.
        val september = adminMonth(9)
        val ruth = september.reports[0]
        val above = ownReportAbove(listed, september)
        val sections = fieldServiceSections(september, above)
        assertNull(above)
        assertNull(sections.ownRowInMyReport)
        assertTrue(fieldServicePageRowEditable(september, sections, ruth, canWrite = true))
        assertFalse(fieldServiceRowPointsToMyReport(september, sections, ruth, canWrite = true))
        val typed = september.reports.map { if (it.participantId == "p-ruth") it.toEditable().copy(bibleStudies = "3") else it.toEditable() }
        val inputs = typed.withOwnRowAsLoaded(fieldServiceOwnRowInMyReport(september, above)).validateReportsForSave().inputs
        assertEquals(listOf("p-ruth"), inputs.map { it.participantId })
        assertEquals(listOf(3), inputs.map { it.bibleStudies })

        // November, which the secretary recorded in WordPress: My report can't correct it, so the list can.
        val november = adminMonth(11)
        val recorded = myReport("p-ruth", november = selfMonth(11, sent("congregation", locked = true)))
        val recordedSections = fieldServiceSections(november, ownReportAbove(recorded, november))
        assertNull(recordedSections.ownRowInMyReport)
        assertTrue(fieldServicePageRowEditable(november, recordedSections, november.reports[0], canWrite = true))
        assertFalse(fieldServiceRowPointsToMyReport(november, recordedSections, november.reports[0], canWrite = true))

        // December, which My report offers early, is My report's again.
        val december = adminMonth(12)
        val decemberSections = fieldServiceSections(december, ownReportAbove(listed, december))
        assertFalse(fieldServicePageRowEditable(december, decemberSections, december.reports[0], canWrite = true))
        assertTrue(fieldServiceRowPointsToMyReport(december, decemberSections, december.reports[0], canWrite = true))
    }

    @Test
    fun `a report sent in My report reads the group's month again on an administrator phone too`() {
        val secretary = listOf(FIELD_SERVICE_READ_SCOPE, FIELD_SERVICE_WRITE_SCOPE, ASSIGNMENTS_SELF_SCOPE)
        fun admin(scopes: List<String>) = AppUiState(
            session = AppSession("device-ruth", DeviceMode.ADMIN, scopes),
            profile = DeviceProfile(
                deviceId = "device-ruth",
                mode = DeviceMode.ADMIN,
                scopes = scopes,
                participant = ParticipantIdentity("p-ruth", "Ruth Moyo"),
                accessExpiresAt = "2030-01-01 00:15:00",
                refreshExpiresAt = "2030-01-31 00:00:00",
            ),
            deviceSecure = true,
        )
        val ruth = admin(secretary).copy(tab = AppTab.FIELD_SERVICE)

        // Her own row (and her family's) in the group's month shows what she sent ...
        assertFalse(ruth.isGroupLeaderPhone())
        assertFalse(ruth.groupMonthWantedOnPage())
        assertTrue(ruth.groupMonthReadAfterOwnReport())
        // ... unless reports typed there are not saved yet: a read starts that page afresh.
        assertFalse(ruth.copy(fieldServiceUnsaved = true).groupMonthReadAfterOwnReport())
        // An administrator phone without the group's reports has nothing to read.
        assertFalse(admin(listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)).groupMonthReadAfterOwnReport())

        // A group leader's phone reads it as before: while his page is open, typed rows or not
        // (they are kept across the read).
        val leaderProfile = JsonCodec.profile(
            JSONObject(fixture.getJSONObject("meLeader").toString())
                .put("accessExpiresAt", "2030-01-01 00:15:00")
                .put("refreshExpiresAt", "2030-01-31 00:00:00")
                .toString(),
            expectedMode = DeviceMode.PARTICIPANT,
        )
        val leader = AppUiState(
            session = AppSession("dev-philip", DeviceMode.PARTICIPANT, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)),
            profile = leaderProfile,
            deviceSecure = true,
            tab = AppTab.FIELD_SERVICE,
        )
        assertTrue(leader.isGroupLeaderPhone())
        assertTrue(leader.groupMonthReadAfterOwnReport())
        assertTrue(leader.copy(fieldServiceUnsaved = true).groupMonthReadAfterOwnReport())
        assertFalse(leader.copy(tab = AppTab.SCHEDULE).groupMonthReadAfterOwnReport())
        // A publisher who leads no group has no group month.
        assertFalse(leader.copy(profile = leaderProfile.copy(groupLeader = null)).groupMonthReadAfterOwnReport())

        val submit = viewModelSource().substringAfter("fun submitSelfReport(").substringBefore("private fun selfReportError(")
        assertTrue(submit.contains("if (result.isSuccess && state.groupMonthReadAfterOwnReport()) refreshGroupFieldService()"))
        assertFalse(submit.contains("state.groupMonthWantedOnPage()"))
    }

    // ---- helpers ------------------------------------------------------------------------------

    /** The same rows in another month, as WordPress lists them on the same path. */
    private fun FieldServiceMonth.inMonth(month: Int, year: Int): FieldServiceMonth =
        copy(month = month, year = year, reports = reports.map { it.copy(month = month, year = year) })

    /**
     * An administrator's month (every row canEdit, as on that path): Ruth Moyo (p-ruth), linked to
     * the phone, with no report yet, and Lerato North beside her.
     */
    private fun adminMonth(month: Int): FieldServiceMonth {
        val ruth = FieldServiceReport(
            id = null,
            participantId = "p-ruth",
            groupId = 7,
            displayName = "Ruth Moyo",
            month = month,
            year = 2026,
            ministry = false,
            bibleStudies = 0,
            hours = null,
            pioneerAux = false,
            remarks = null,
        )
        return FieldServiceMonth(
            month = month,
            year = 2026,
            reports = listOf(ruth, ruth.copy(participantId = "p-lerato", displayName = "Lerato North")),
            groups = listOf(TerritoryGroup(7, "North group")),
            ownParticipantId = "p-ruth",
            ownGroupId = 7,
        )
    }

    /**
     * My report as WordPress sends it on 4 December 2026 to the phone of [participantId]: last month
     * ([november], due) and this month (December, which may be sent early).
     */
    private fun myReport(participantId: String, november: SelfReportMonth = selfMonth(11, null)): SelfReportUiState =
        SelfReportUiState(
            overview = SelfReportOverview(people = listOf(person(participantId, isSelf = true, november, selfMonth(12, null)))),
            loading = false,
        )

    private fun person(participantId: String, isSelf: Boolean, vararg months: SelfReportMonth) = SelfReportPerson(
        participantId = participantId,
        displayName = participantId,
        isSelf = isSelf,
        pioneerStatus = "none",
        isContinuousAuxiliary = false,
        months = months.toList(),
    )

    /** One month of 2026 in My report, due from the 1st of the next month unless [dueFrom] says otherwise. */
    private fun selfMonth(
        month: Int,
        report: SelfReport?,
        dueFrom: LocalDate? = YearMonth.of(2026, month).plusMonths(1).atDay(1),
    ) = SelfReportMonth(
        month = month,
        year = 2026,
        report = report,
        due = dueFrom != null && !dueFrom.isAfter(today),
        dueFrom = dueFrom,
    )

    private fun sent(
        sentBy: String,
        locked: Boolean = false,
        ministry: Boolean = true,
        studies: Int = 0,
        remarks: String? = null,
    ) = SelfReport(
        sharedInMinistry = ministry,
        bibleStudies = studies,
        auxiliaryPioneer = false,
        hours = null,
        remarks = remarks,
        sentBy = sentBy,
        locked = locked,
    )

    private fun viewModelSource(): String = Files.readString(
        findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
    )

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}
