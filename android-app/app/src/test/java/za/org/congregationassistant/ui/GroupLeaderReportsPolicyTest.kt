package za.org.congregationassistant.ui

import java.io.IOException
import java.nio.file.Files
import java.nio.file.Path
import java.time.LocalDate
import java.time.YearMonth
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.ApiException
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.FieldServiceReportInput
import za.org.congregationassistant.data.GroupLeaderAccess
import za.org.congregationassistant.data.JsonCodec
import za.org.congregationassistant.data.LedGroup
import za.org.congregationassistant.data.OfflineSnapshotStore
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.ui.screens.FieldServiceRowSentState
import za.org.congregationassistant.ui.screens.GROUP_LEADER_MONTH_NOT_STARTED_MESSAGE
import za.org.congregationassistant.ui.screens.GroupLeaderPageFoot
import za.org.congregationassistant.ui.screens.OwnReportAbove
import za.org.congregationassistant.ui.screens.carryTypedGroupReports
import za.org.congregationassistant.ui.screens.fieldServiceAnyRowEditable
import za.org.congregationassistant.ui.screens.fieldServiceRowSentState
import za.org.congregationassistant.ui.screens.fieldServiceSections
import za.org.congregationassistant.ui.screens.groupLeaderPageFoot
import za.org.congregationassistant.ui.screens.toEditable
import za.org.congregationassistant.ui.screens.validateReportsForSave

/**
 * A group's overseer or assistant sees its field-service reports on his publisher phone: from
 * GET /me's groupLeader, never from a scope, and only while the phone has a screen lock. Read
 * from contracts/fixtures/mobile-group-leader-v1.json. Administrator phones are unchanged.
 */
class GroupLeaderReportsPolicyTest {
    private val fixture = JSONObject(Files.readString(findRepositoryFile("contracts/fixtures/mobile-group-leader-v1.json")))
    private val participantScopes = listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE)
    private val leaderProfile = profile("meLeader")
    private val publisherProfile = profile("meNotLeader")
    private val leaderMonth: FieldServiceMonth = JsonCodec.fieldServiceMonth(fixture.getJSONObject("leaderList").toString())
    private val todaysParticipantTabs = listOf(AppTab.ASSIGNMENTS, AppTab.SCHEDULE, AppTab.FIELD_SERVICE, AppTab.SETTINGS)

    private fun leaderPhone(deviceSecure: Boolean = true) = AppUiState(
        session = AppSession("dev-philip", DeviceMode.PARTICIPANT, participantScopes),
        profile = leaderProfile,
        deviceSecure = deviceSecure,
    )

    // ---- capability helpers --------------------------------------------------------------

    @Test
    fun `a leader's publisher phone with a screen lock sees and fills in his group's reports`() {
        val phone = leaderPhone()

        assertEquals(listOf(LedGroup(3, "Group 2", "overseer")), phone.profile?.groupLeader?.groups)
        assertEquals(GroupReportsAccess.SHOWN, phone.groupReportsAccess())
        assertTrue(phone.isGroupLeaderPhone())
        assertTrue(phone.canViewGroupReports())
        assertTrue(phone.canEnterGroupReports())
    }

    @Test
    fun `a leader who may only read sees the reports but fills in none`() {
        val readOnly = leaderPhone().copy(
            profile = leaderProfile.copy(groupLeader = leaderProfile.groupLeader?.copy(canEnterMissingReports = false)),
        )

        assertTrue(readOnly.canViewGroupReports())
        assertFalse(readOnly.canEnterGroupReports())
    }

    @Test
    fun `a publisher who leads no group sees only his own report, as before`() {
        val phone = leaderPhone().copy(profile = publisherProfile)

        assertEquals(GroupReportsAccess.NONE, phone.groupReportsAccess())
        assertFalse(phone.isGroupLeaderPhone())
        assertFalse(phone.canViewGroupReports())
        assertFalse(phone.canEnterGroupReports())
        // Before GET /me answers there is no flag either.
        assertEquals(GroupReportsAccess.NONE, leaderPhone().copy(profile = null).groupReportsAccess())
    }

    @Test
    fun `a leader's phone without a publisher's own scope sees no group reports`() {
        assertEquals(
            GroupReportsAccess.NONE,
            groupReportsAccess(false, listOf(SCHEDULE_READ_SCOPE), leaderProfile.groupLeader, deviceSecure = true),
        )
    }

    // ---- the screen-lock gate -------------------------------------------------------------

    @Test
    fun `without a screen lock the group's reports give way to a card asking for one`() {
        assertEquals(
            GroupReportsAccess.SCREEN_LOCK_NEEDED,
            groupReportsAccess(false, participantScopes, leaderProfile.groupLeader, deviceSecure = false),
        )
        assertEquals(
            GroupReportsAccess.SHOWN,
            groupReportsAccess(false, participantScopes, leaderProfile.groupLeader, deviceSecure = true),
        )
        // A publisher who leads nothing gets no card at all.
        assertEquals(GroupReportsAccess.NONE, groupReportsAccess(false, participantScopes, null, deviceSecure = false))

        val unlocked = leaderPhone(deviceSecure = false)
        assertEquals(GroupReportsAccess.SCREEN_LOCK_NEEDED, unlocked.groupReportsAccess())
        assertTrue(unlocked.isGroupLeaderPhone())
        assertFalse(unlocked.canViewGroupReports())
        assertFalse(unlocked.canEnterGroupReports())
    }

    @Test
    fun `losing the screen lock takes the reports out of memory but keeps the flag for the card`() {
        val shown = leaderPhone().copy(fieldService = leaderMonth, fieldServiceYear = 2026, fieldServiceMonthValue = 11)

        val locked = shown.copy(deviceSecure = false).withoutGroupLeaderReports(dropLeadership = false)

        assertNull(locked.fieldService)
        assertEquals(0, locked.fieldServiceYear)
        assertEquals(0, locked.fieldServiceMonthValue)
        assertEquals(GroupReportsAccess.SCREEN_LOCK_NEEDED, locked.groupReportsAccess())
    }

    // ---- administrator phones are unchanged ---------------------------------------------------

    @Test
    fun `administrator phones keep their scope checks, whatever the flag or the lock`() {
        val secretary = listOf(SCHEDULE_READ_SCOPE, FIELD_SERVICE_READ_SCOPE, FIELD_SERVICE_WRITE_SCOPE)
        val reader = listOf(SCHEDULE_READ_SCOPE, FIELD_SERVICE_READ_SCOPE)
        val territoryOnly = listOf(TERRITORY_CARDS_READ_SCOPE)
        // Admin phones are blocked as a whole without a screen lock, so this gate never asks.
        listOf(true, false).forEach { secure ->
            assertEquals(GroupReportsAccess.SHOWN, groupReportsAccess(true, secretary, null, secure))
            assertEquals(GroupReportsAccess.NONE, groupReportsAccess(true, territoryOnly, null, secure))
            // An administrator phone never leads a group through /me, even if it were said.
            assertEquals(GroupReportsAccess.NONE, groupReportsAccess(true, territoryOnly, leaderProfile.groupLeader, secure))
            assertEquals(
                GroupReportsAccess.NONE,
                groupReportsAccess(true, listOf(SCHEDULE_READ_SCOPE, ASSIGNMENTS_SELF_SCOPE), leaderProfile.groupLeader, secure),
            )
        }

        fun admin(scopes: List<String>, groupLeader: GroupLeaderAccess? = null) = AppUiState(
            session = AppSession("device-admin", DeviceMode.ADMIN, scopes),
            profile = DeviceProfile(
                deviceId = "device-admin",
                mode = DeviceMode.ADMIN,
                scopes = scopes,
                participant = ParticipantIdentity(null, null),
                accessExpiresAt = "2030-01-01 00:15:00",
                refreshExpiresAt = "2030-01-31 00:00:00",
                groupLeader = groupLeader,
            ),
        )
        listOf(secretary, reader, territoryOnly).forEach { scopes ->
            val phone = admin(scopes, leaderProfile.groupLeader)
            assertEquals(canViewFieldService(scopes), phone.canViewGroupReports())
            assertEquals(hasFieldServiceWriteScope(phone), phone.canEnterGroupReports())
            assertFalse(phone.isGroupLeaderPhone())
        }
    }

    // ---- tabs ---------------------------------------------------------------------------

    @Test
    fun `a leader's phone keeps the participant's tabs, with Field service already among them`() {
        val participantTabs = todaysParticipantTabs - AppTab.SETTINGS + AppTab.MESSAGES + AppTab.SETTINGS
        assertEquals(participantTabs, leaderPhone().tabsFor(participantScopes))
        assertEquals(participantTabs, leaderPhone(deviceSecure = false).tabsFor(participantScopes))
        assertEquals(participantTabs, leaderPhone().copy(profile = publisherProfile).tabsFor(participantScopes))
        assertEquals(AppTab.ASSIGNMENTS, defaultTab(participantScopes))
    }

    @Test
    fun `an Inbox report alert opens Field service`() {
        val tabs = leaderPhone().tabsFor(participantScopes)

        assertEquals(AppTab.FIELD_SERVICE, inboxDestinationTab("field_service", tabs, AppTab.SCHEDULE))
        assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("assignments", tabs, AppTab.SCHEDULE))
        // A phone without Field service opens the Overview, else stays.
        assertEquals(AppTab.ASSIGNMENTS, inboxDestinationTab("field_service", listOf(AppTab.ASSIGNMENTS, AppTab.SETTINGS), AppTab.SETTINGS))
        assertEquals(AppTab.SETTINGS, inboxDestinationTab("field_service", listOf(AppTab.SCHEDULE, AppTab.SETTINGS), AppTab.SETTINGS))
    }

    // ---- rows ---------------------------------------------------------------------------

    @Test
    fun `a saved report is read-only on the leader's page and a missing one may be filled in`() {
        val (thandi, sipho) = leaderMonth.reports

        assertFalse(fieldServiceRowEditable(leaderMonth, thandi, canWrite = true))
        assertTrue(fieldServiceRowEditable(leaderMonth, sipho, canWrite = true))
        assertFalse(fieldServiceRowEditable(leaderMonth, sipho, canWrite = false))
        // A saved row stays read-only on his page even if WordPress said otherwise.
        assertFalse(fieldServiceRowEditable(leaderMonth, thandi.copy(canEdit = true), canWrite = true))
        assertEquals(FieldServiceRowSentState.SENT, fieldServiceRowSentState(leaderMonth, thandi))
        assertEquals(FieldServiceRowSentState.NOT_SENT, fieldServiceRowSentState(leaderMonth, sipho))
    }

    @Test
    fun `an administrator's page still lets every row be changed`() {
        val adminMonth = leaderMonth.copy(
            groupLeaderAccess = false,
            reports = leaderMonth.reports.map { it.copy(canEdit = true) },
        )

        assertTrue(adminMonth.reports.all { fieldServiceRowEditable(adminMonth, it, canWrite = true) })
        assertTrue(adminMonth.reports.none { fieldServiceRowEditable(adminMonth, it, canWrite = false) })
        assertTrue(adminMonth.reports.all { fieldServiceRowSentState(adminMonth, it) == null })
    }

    @Test
    fun `a leader's save sends only the reports he filled in, and never a clear`() {
        val item = fixture.getJSONObject("leaderSave").getJSONObject("body").getJSONArray("reports").getJSONObject(0)
        val sipho = FieldServiceReportInput(
            participantId = item.getString("participantId"),
            groupId = 3,
            ministry = item.getBoolean("ministry"),
            bibleStudies = item.getInt("bibleStudies"),
            hours = null,
            pioneerAux = item.getBoolean("pioneerAux"),
            remarks = item.getString("remarks"),
            clear = false,
        )
        val thandi = sipho.copy(participantId = "p-thandi")
        val stranger = sipho.copy(participantId = "p-elsewhere")

        assertEquals(listOf(sipho), groupLeaderSaveInputs(leaderMonth, listOf(sipho)))
        assertEquals(listOf(sipho), groupLeaderSaveInputs(leaderMonth, listOf(thandi, sipho, stranger)))
        assertEquals(emptyList<FieldServiceReportInput>(), groupLeaderSaveInputs(leaderMonth, listOf(sipho.copy(clear = true))))
        assertEquals(emptyList<FieldServiceReportInput>(), groupLeaderSaveInputs(leaderMonth, listOf(sipho.copy(groupId = 4))))
        // Remarks are never sent with a fill-in (WordPress refuses them with remarks_not_allowed).
        assertEquals(listOf(sipho), groupLeaderSaveInputs(leaderMonth, listOf(sipho.copy(remarks = "Was ill"))))
    }

    // ---- refusals -----------------------------------------------------------------------

    @Test
    fun `each refusal in the fixture means what the contract says`() {
        val errors = fixture.getJSONObject("errors")
        fun refusal(name: String, prefix: String = ""): ApiException {
            val error = errors.getJSONObject(name)
            return ApiException(error.getInt("status"), prefix + error.getString("code"), "Refused")
        }

        assertEquals(GroupLeaderFailure.NOT_LEADER, groupLeaderFailure(refusal("notLeader")))
        assertEquals(GroupLeaderFailure.OUTSIDE_GROUP, groupLeaderFailure(refusal("outsideGroups")))
        assertEquals(GroupLeaderFailure.ALREADY_SENT, groupLeaderFailure(refusal("alreadySent")))
        // A closed month keeps what he typed and says so in WordPress's words.
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(refusal("monthClosed")))
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(refusal("monthClosed", "clm_")))
        // WordPress's clm_ prefix changes nothing.
        assertEquals(GroupLeaderFailure.NOT_LEADER, groupLeaderFailure(refusal("notLeader", "clm_")))
        assertEquals(GroupLeaderFailure.ALREADY_SENT, groupLeaderFailure(refusal("alreadySent", "clm_")))
        // Anything else shows as usual.
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(ApiException(403, "group_forbidden", "No")))
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(ApiException(409, "group_leader_required", "No")))
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(ApiException(429, "rate_limited", "Busy")))
        assertEquals(GroupLeaderFailure.OTHER, groupLeaderFailure(IOException("offline")))
    }

    @Test
    fun `not a group leader any more hides the section until GET me says otherwise`() {
        val shown = leaderPhone().copy(
            fieldService = leaderMonth,
            fieldServiceYear = 2026,
            fieldServiceMonthValue = 11,
            fieldServiceUnsaved = true,
        )

        val refused = shown.withoutGroupLeaderReports(dropLeadership = true)

        assertNull(refused.fieldService)
        assertNull(refused.profile?.groupLeader)
        assertFalse(refused.fieldServiceUnsaved)
        assertEquals(GroupReportsAccess.NONE, refused.groupReportsAccess())
        assertFalse(refused.isGroupLeaderPhone())
        // The Field service tab stays, for his own report.
        assertTrue(AppTab.FIELD_SERVICE in refused.tabsFor(participantScopes))
        // The next GET /me that names the group brings it back.
        assertTrue(refused.copy(profile = leaderProfile).canViewGroupReports())
    }

    // ---- loads and storage ------------------------------------------------------------------

    @Test
    fun `the group's reports are loaded only for a leader and never saved on the phone`() {
        val source = viewModelSource()
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadedTerritoryServant(")
        // Start-up and every return to the app wait for nothing extra on a leader's phone: the
        // full load never asks for the month, it only keeps or drops the one in memory ...
        assertFalse(participantLoad.contains("fetchFieldService("))
        assertTrue(participantLoad.contains("deviceSecure = deviceSecure,"))
        assertTrue(participantLoad.contains(".withFullLoadFieldService(allowed = groupReportsAllowed, answer = null, picked = null)"))
        // ... and reads it once over, only while the Field service page is open.
        assertTrue(
            participantLoad.contains(
                "groupMonthReadPending = !refusedBefore && (groupMonthReadPending || state.groupMonthWantedOnPage())",
            ),
        )
        val selectTab = source.substringAfter("fun selectTab(tab: AppTab) {").substringBefore("\n    }\n")
        assertTrue(selectTab.contains("if (opened && state.groupMonthWantedOnPage()) refreshGroupFieldService()"))
        val onResume = source.substringAfter("fun onResume() {").substringBefore("\n    fun selectTab(")
        assertTrue(onResume.contains("state.fieldService == null && state.groupMonthWantedOnPage()"))
        // The saved copy holds the schedule, Overview, participant id, and Notice Board text, never group reports.
        assertEquals(
            listOf("SCHEDULE", "ASSIGNMENTS", "PARTICIPANT", "MESSAGES"),
            OfflineSnapshotStore.Kind.entries.map { it.name },
        )
        val snapshots = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/data/OfflineSnapshotStore.kt"),
        )
        assertFalse(snapshots.contains("fieldService", ignoreCase = true))
    }

    @Test
    fun `a phone without its connected data has no group reports or flag`() {
        val cleared = leaderPhone().copy(fieldService = leaderMonth).withoutConnectedData()

        assertNull(cleared.fieldService)
        assertNull(cleared.profile)
        assertEquals(GroupReportsAccess.NONE, cleared.groupReportsAccess())
    }

    @Test
    fun `the month is wanted only while the Field service page is open on a leader's phone that may see it`() {
        assertTrue(leaderPhone().copy(tab = AppTab.FIELD_SERVICE).groupMonthWantedOnPage())
        assertFalse(leaderPhone().copy(tab = AppTab.ASSIGNMENTS).groupMonthWantedOnPage())
        assertFalse(leaderPhone(deviceSecure = false).copy(tab = AppTab.FIELD_SERVICE).groupMonthWantedOnPage())
        assertFalse(leaderPhone().copy(tab = AppTab.FIELD_SERVICE, profile = publisherProfile).groupMonthWantedOnPage())
    }

    // ---- refusals while another load runs (F9) ------------------------------------------------

    @Test
    fun `a save refused while a full load runs leaves that load marked and starts no second one`() {
        val loadRunning = leaderPhone().copy(fieldService = leaderMonth, loading = true)

        listOf(GroupLeaderFailure.ALREADY_SENT, GroupLeaderFailure.OUTSIDE_GROUP).forEach { kind ->
            val outcome = requireNotNull(loadRunning.afterGroupLeaderRefusal(kind, ownLoad = false, fullLoadRunning = true))
            assertTrue(outcome.state.loading)
            assertEquals(GroupLeaderFollowUp.NONE, outcome.followUp)
            assertEquals(leaderMonth, outcome.state.fieldService)
        }
        assertEquals(
            GROUP_REPORT_ALREADY_SENT_NOTICE,
            loadRunning.afterGroupLeaderRefusal(GroupLeaderFailure.ALREADY_SENT, ownLoad = false, fullLoadRunning = true)?.state?.notice,
        )
        val lost = requireNotNull(loadRunning.afterGroupLeaderRefusal(GroupLeaderFailure.NOT_LEADER, ownLoad = false, fullLoadRunning = true))
        assertTrue(lost.state.loading)
        assertEquals(GroupLeaderFollowUp.NONE, lost.followUp)
        assertNull(lost.state.profile?.groupLeader)
        assertEquals(GROUP_LEADER_LOST_MESSAGE, lost.state.error)
    }

    @Test
    fun `a save refused with nothing else loading reloads the month, or everything when he leads no group`() {
        val idle = leaderPhone().copy(fieldService = leaderMonth, loading = false)

        val sent = requireNotNull(idle.afterGroupLeaderRefusal(GroupLeaderFailure.ALREADY_SENT, ownLoad = false, fullLoadRunning = false))
        assertFalse(sent.state.loading)
        assertEquals(GroupLeaderFollowUp.RELOAD_MONTH, sent.followUp)
        assertEquals(GROUP_REPORT_ALREADY_SENT_NOTICE, sent.state.notice)
        val outside = requireNotNull(idle.afterGroupLeaderRefusal(GroupLeaderFailure.OUTSIDE_GROUP, ownLoad = false, fullLoadRunning = false))
        assertEquals(GroupLeaderFollowUp.RELOAD_MONTH, outside.followUp)
        assertEquals(GROUP_REPORT_OUTSIDE_GROUP_NOTICE, outside.state.notice)
        val lost = requireNotNull(idle.afterGroupLeaderRefusal(GroupLeaderFailure.NOT_LEADER, ownLoad = false, fullLoadRunning = false))
        assertTrue(lost.state.loading)
        assertEquals(GroupLeaderFollowUp.RELOAD_ALL, lost.followUp)
        assertNull(idle.afterGroupLeaderRefusal(GroupLeaderFailure.OTHER, ownLoad = false, fullLoadRunning = false))
    }

    @Test
    fun `another screen's load, or the month's own read, is not taken for a full load`() {
        // Attendance or Messages loading (the shared mark), or the month being read (its own):
        // neither reads GET /me or the month for him, so the refusal starts the read it needs.
        val attendanceLoading = leaderPhone().copy(fieldService = leaderMonth, loading = true)
        val monthReading = leaderPhone().copy(fieldService = leaderMonth, loading = false, fieldServiceLoading = true)
        listOf(attendanceLoading, monthReading).forEach { phone ->
            val sent = requireNotNull(phone.afterGroupLeaderRefusal(GroupLeaderFailure.ALREADY_SENT, ownLoad = false, fullLoadRunning = false))
            assertEquals(GroupLeaderFollowUp.RELOAD_MONTH, sent.followUp)
            assertEquals(phone.loading, sent.state.loading)
            val lost = requireNotNull(phone.afterGroupLeaderRefusal(GroupLeaderFailure.NOT_LEADER, ownLoad = false, fullLoadRunning = false))
            assertEquals(GroupLeaderFollowUp.RELOAD_ALL, lost.followUp)
            assertTrue(lost.state.loading)
        }
        // A PDF refused while the month is being read leaves that read's mark: its answer ends it.
        val pdfRefused = requireNotNull(monthReading.afterGroupLeaderRefusal(GroupLeaderFailure.NOT_LEADER, ownLoad = false, fullLoadRunning = false))
        assertTrue(pdfRefused.state.fieldServiceLoading)
    }

    @Test
    fun `the month's own refresh refused ends its own mark and is not asked again at once`() {
        // The refresh marked the month's read itself, so the mark is its own.
        val refreshing = leaderPhone().copy(fieldService = leaderMonth, loading = false, fieldServiceLoading = true)

        val sent = requireNotNull(refreshing.afterGroupLeaderRefusal(GroupLeaderFailure.OUTSIDE_GROUP, ownLoad = true, fullLoadRunning = false))
        assertFalse(sent.state.fieldServiceLoading)
        assertFalse(sent.state.loading)
        assertEquals(GroupLeaderFollowUp.NONE, sent.followUp)
        val lost = requireNotNull(refreshing.afterGroupLeaderRefusal(GroupLeaderFailure.NOT_LEADER, ownLoad = true, fullLoadRunning = false))
        assertFalse(lost.state.fieldServiceLoading)
        assertTrue(lost.state.loading)
        assertEquals(GroupLeaderFollowUp.RELOAD_ALL, lost.followUp)
    }

    @Test
    fun `the view model hands each refusal the load it belongs to`() {
        val source = viewModelSource()
        val refresh = source.substringAfter("private fun refreshGroupFieldService() {").substringBefore("\n    fun saveFieldServiceReports(")
        assertTrue(refresh.contains("handleGroupLeaderRefusal(failure, ownLoad = true)"))
        assertFalse(refresh.contains("state.copy(loading = false)"))
        assertFalse(refresh.contains("state.copy(loading = true"))
        val save = source.substringAfter("fun saveFieldServiceReports(").substringBefore("\n    fun shareFieldServiceReport(")
        assertTrue(save.contains("handleGroupLeaderRefusal(failure, ownLoad = false)"))
        val share = source.substringAfter("fun shareFieldServiceReport(").substringBefore("private fun recheckGroupLeaderScreenLock(")
        assertTrue(share.contains("handleGroupLeaderRefusal(failure, ownLoad = false)"))
        // Only a running full load counts as reading GET /me and the month again.
        val handle = source.substringAfter("private fun handleGroupLeaderRefusal(").substringBefore("\n    }\n")
        assertTrue(handle.contains("fullLoadRunning = fullLoadsRunning > 0"))
        val fullLoad = source.substringAfter("private suspend fun loadConnectedData(").substringBefore("private suspend fun loadConnectedDataNow(")
        assertTrue(fullLoad.contains("fullLoadsRunning += 1"))
        assertTrue(fullLoad.contains("fullLoadsRunning -= 1"))
    }

    // ---- the month is read, never skipped (kept 12, kept 18) ---------------------------------

    @Test
    fun `a month read asked for while another runs is remembered and run once it ends`() {
        val source = viewModelSource()
        val refresh = source.substringAfter("private fun refreshGroupFieldService() {").substringBefore("\n    fun saveFieldServiceReports(")
        // Another screen's load (state.loading) no longer holds the month up ...
        assertFalse(refresh.contains("state.loading"))
        // ... and a read, save or full load under way only postpones it.
        assertTrue(refresh.contains("if (fullLoadsRunning > 0 || state.fieldServiceLoading || state.fieldServiceSaving) {\n            groupMonthReadPending = true"))
        assertTrue(refresh.contains("state = state.copy(fieldServiceLoading = true, error = null)"))
        assertTrue(refresh.contains("readPendingGroupMonth()"))
        // A newer read follows at once, so an older answer is not shown in its place.
        assertTrue(refresh.contains("if (groupMonthReadPending && result.isSuccess) return@launch"))
        val pending = source.substringAfter("private fun readPendingGroupMonth() {").substringBefore("\n    }\n")
        assertTrue(pending.contains("refreshGroupFieldService()"))
        assertTrue(pending.contains("if (state.isGroupLeaderPhone() && !state.groupMonthWantedOnPage()) return"))
        // A full load, and a save that failed, read what was asked meanwhile as they end.
        val fullLoad = source.substringAfter("private suspend fun loadConnectedData(").substringBefore("private suspend fun loadConnectedDataNow(")
        assertTrue(fullLoad.contains("readPendingGroupMonth()"))
        val save = source.substringAfter("fun saveFieldServiceReports(").substringBefore("\n    fun shareFieldServiceReport(")
        assertTrue(save.contains("readPendingGroupMonth()"))
        // The page shows the month's read as loading too.
        val app = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("loading = state.loading || state.fieldServiceLoading || viewModel.fieldServiceAwaited,"))
    }

    // ---- his own or his family's report sent above (kept 10) ----------------------------------

    @Test
    fun `a report he sends from the top of the page reads his group's month again`() {
        // While his page is open; an administrator phone reads its month too (see
        // FieldServiceOwnRowReviewAndroidLaneTest).
        assertTrue(leaderPhone().copy(tab = AppTab.FIELD_SERVICE).groupMonthReadAfterOwnReport())
        val submit = viewModelSource().substringAfter("fun submitSelfReport(").substringBefore("private fun selfReportError(")
        assertTrue(submit.contains("if (result.isSuccess && state.groupMonthReadAfterOwnReport()) refreshGroupFieldService()"))
    }

    // ---- a report alert opens its own month (sweep 1) ---------------------------------------------

    @Test
    fun `a report alert opens the month it is about, unless typed reports keep theirs`() {
        val december = YearMonth.of(2026, 12)
        val october = leaderMonth.copy(month = 10, year = 2026)
        // Nothing picked: the page follows WordPress's latest due month, October.
        val shown = leaderPhone().copy(tab = AppTab.FIELD_SERVICE, loading = false, fieldService = october)
        assertNull(fieldServiceRequest(shown, december).period)

        val opened = shown.withReportAlertMonth(11, 2026, december)
        assertEquals(11 to 2026, fieldServiceRequest(opened, december).period)
        assertEquals(11 to 2026, fieldServiceRequest(opened, december).picked)
        // October's reports leave the page while November's load.
        assertNull(opened.fieldService)
        assertEquals(11 to 2026, shownFieldServicePeriod(opened))
        // The alert's month already on screen stays there.
        assertEquals(leaderMonth, shown.copy(fieldService = leaderMonth).withReportAlertMonth(11, 2026, december).fieldService)
        // Typed reports not saved yet keep their month; an alert without a month changes nothing.
        val typing = shown.copy(fieldServiceUnsaved = true)
        assertEquals(typing, typing.withReportAlertMonth(11, 2026, december))
        assertEquals(10 to 2026, fieldServiceRequest(typing.withReportAlertMonth(11, 2026, december), december).period)
        assertEquals(shown, shown.withReportAlertMonth(null, null, december))
        assertEquals(shown, shown.withReportAlertMonth(13, 2026, december))

        val source = viewModelSource()
        val open = source.substringAfter("fun markInboxNotificationRead(").substringBefore("fun markAllInboxRead(")
        assertTrue(open.contains("if (reportAlert) state = state.withReportAlertMonth(month, year, YearMonth.now())"))
        assertTrue(open.indexOf("withReportAlertMonth(") < open.indexOf("selectTab(destinationTab)"))
        val app = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        assertTrue(app.contains("month = item.month,\n                            year = item.year,"))
    }

    // ---- losing the screen lock or the leadership stops work in flight (F10) -------------------

    @Test
    fun `losing access stops the report PDF and drops one waiting for the share sheet, but no other`() {
        val reportPdf = PdfShare(uri = "content://x/report.pdf", fileName = "report.pdf", periodLabel = "November 2026", fieldServiceReport = true)
        val rotaPdf = PdfShare(uri = "content://x/rota.pdf", fileName = "rota.pdf", periodLabel = "Rota", subject = "Hall cleaning")
        val preparing = leaderPhone().copy(fieldService = leaderMonth, fieldServiceReportBusy = true)
        val waiting = leaderPhone().copy(fieldService = leaderMonth, pdfShare = reportPdf)
        val other = leaderPhone().copy(pdfShare = rotaPdf)

        assertTrue(preparing.holdsGroupReports())
        assertTrue(waiting.copy(fieldService = null).holdsGroupReports())
        assertFalse(other.holdsGroupReports())
        listOf(true, false).forEach { dropLeadership ->
            assertFalse(preparing.withoutGroupLeaderReports(dropLeadership).fieldServiceReportBusy)
            assertNull(waiting.withoutGroupLeaderReports(dropLeadership).pdfShare)
            assertEquals(rotaPdf, other.withoutGroupLeaderReports(dropLeadership).pdfShare)
            assertFalse(waiting.withoutGroupLeaderReports(dropLeadership).holdsGroupReports())
        }
    }

    @Test
    fun `a report PDF dropped during its last check is still deleted from the cache`() {
        val source = viewModelSource()
        val share = source.substringAfter("fun shareFieldServiceReport(").substringBefore("private fun recheckGroupLeaderScreenLock(")
        val check = share.substringAfter("stillWanted = {").substringBefore("onDownloadFailure = {")
        val liveCheck = source.substringAfter("private suspend fun CoroutineScope.pdfShareStillLive(session: MobileSession): Boolean {").substringBefore("private fun launchPdfShare(")
        val pipeline = source.substringAfter("private fun launchPdfShare(").substringBefore("private suspend fun stagePdfForSharing(")
        // Dropping the group's reports cancels the job; the check is not stopped half-way, so
        // what follows it (wipe the bytes, delete the staged file) still runs.
        assertTrue(share.contains("jobs.replace(ViewModelJobSlot.FIELD_SERVICE_REPORT, launchPdfShare("))
        assertTrue(check.contains("} else if (!pdfShareStillLive(session)) {"))
        assertFalse(check.contains("|| answerArrivedTooLate(session)"))
        assertTrue(liveCheck.contains("val late = withContext(NonCancellable) { answerArrivedTooLate(session) }"))
        assertTrue(liveCheck.contains("return !late && isActive"))
        val staged = pipeline.substringAfter("val uri = stagePdfForSharing(pdf).getOrNull()")
        assertTrue(
            staged.trimStart().startsWith(
                "val nextState = if (stillWanted()) onStaged(pdf, uri) else null\n        if (nextState == null) {\n            if (uri != null) discardStagedPdf(pdf)",
            ),
        )
    }

    @Test
    fun `a month that arrives once the phone may no longer see it is not shown`() {
        val asked = leaderPhone(deviceSecure = false).copy(loading = true)

        val dropped = asked.copy(fieldServiceLoading = true)
            .afterFieldServiceRefresh("dev-philip", "dev-philip", Result.success(leaderMonth), null, { "x" }, stillAllowed = false)
        assertNull(dropped?.fieldService)
        assertEquals(false, dropped?.fieldServiceLoading)
        val shown = asked.afterFieldServiceRefresh("dev-philip", "dev-philip", Result.success(leaderMonth), null, { "x" })
        assertEquals(leaderMonth, shown?.fieldService)
    }

    @Test
    fun `the view model rechecks access before it applies a month or opens the share sheet`() {
        val source = viewModelSource()
        val refresh = source.substringAfter("private fun refreshGroupFieldService() {").substringBefore("\n    fun saveFieldServiceReports(")
        assertTrue(refresh.contains("stillAllowed = state.canViewGroupReports(),"))
        val share = source.substringAfter("fun shareFieldServiceReport(").substringBefore("private fun recheckGroupLeaderScreenLock(")
        assertTrue(share.contains("isActive && state.fieldServiceReportBusy && state.canViewGroupReports()"))
        assertTrue(share.contains("fieldServiceReport = true,"))
        val drop = source.substringAfter("private fun dropGroupReports(dropLeadership: Boolean) {").substringBefore("\n    }\n")
        assertTrue(drop.contains("jobs.cancel(ViewModelJobSlot.FIELD_SERVICE_REPORT)"))
        assertTrue(drop.contains("SharedReportFiles.discard(cacheDir, staged.fileName)"))
        val recheck = source.substringAfter("private fun recheckGroupLeaderScreenLock() {").substringBefore("\n    }\n")
        assertTrue(recheck.contains("dropGroupReports(dropLeadership = false)"))
        val onResume = source.substringAfter("fun onResume() {").substringBefore("\n    fun selectTab(")
        assertTrue(onResume.contains("!groupReportsPermitted && state.holdsGroupReports()"))
        val handle = source.substringAfter("private fun handleGroupLeaderRefusal(").substringBefore("\n    }\n")
        assertTrue(handle.contains("dropGroupReports(dropLeadership = true)"))
    }

    // ---- the leader's page (F8, F11) -------------------------------------------------------

    @Test
    fun `a reload keeps what the leader typed for publishers still without a report`() {
        val sipho = leaderMonth.reports[1]
        val nomsa = sipho.copy(participantId = "p-nomsa", displayName = "Nomsa Khumalo")
        val before = leaderMonth.copy(reports = leaderMonth.reports + nomsa)
        val typed = before.reports.map { it.toEditable() }.map {
            if (it.report.id == null) it.copy(ministry = true, bibleStudies = "2", remarks = "Typed") else it
        }
        // Nomsa's report was sent meanwhile (the save was refused for it); Sipho still has none.
        val sentNomsa = nomsa.copy(id = "r-nomsa", ministry = true, bibleStudies = 1, canEdit = false)
        val reloaded = before.copy(reports = listOf(leaderMonth.reports[0], sipho, sentNomsa))

        val rows = carryTypedGroupReports(typed, reloaded.reports, groupLeaderAccess = true).associateBy { it.report.participantId }

        assertEquals("Typed", rows.getValue("p-sipho").remarks)
        assertEquals("2", rows.getValue("p-sipho").bibleStudies)
        assertEquals(sipho, rows.getValue("p-sipho").report)
        assertEquals(sentNomsa.toEditable(), rows.getValue("p-nomsa"))
        assertEquals(leaderMonth.reports[0].toEditable(), rows.getValue("p-thandi"))
        // A publisher who moved group, and an administrator's page, start afresh.
        val moved = carryTypedGroupReports(typed, listOf(sipho.copy(groupId = 4)), groupLeaderAccess = true)
        assertEquals(sipho.copy(groupId = 4).toEditable(), moved.single())
        val admin = carryTypedGroupReports(typed, reloaded.reports, groupLeaderAccess = false)
        assertEquals(reloaded.reports.map { it.toEditable() }, admin)
    }

    @Test
    fun `the leader's own row stays visible in the group list with every other publisher`() {
        val sentPhilip = leaderMonth.reports[0].copy(
            id = "r-philip",
            participantId = "p-philip",
            displayName = "Philip Naidoo",
            canEdit = false,
        )
        val unsentPhilip = sentPhilip.copy(id = null, canEdit = true)
        val sentSipho = leaderMonth.reports[1].copy(id = "r-sipho", canEdit = false)
        val sentThandi = leaderMonth.reports[0].copy(canEdit = false)
        val monthWithSentLeader = leaderMonth.copy(reports = listOf(sentThandi, sentSipho, sentPhilip))
        val monthWithUnsentLeader = leaderMonth.copy(reports = listOf(sentThandi, sentSipho, unsentPhilip))
        // His page always has My report at the top (his phone has assignments:self), and it sends
        // his report for an open month, so his own row never offers Save by itself. Without My
        // report the row is filled in like any other (FieldServiceOwnRowReviewAndroidLaneTest).
        val above = OwnReportAbove.SENDS

        assertTrue(fieldServiceSections(monthWithSentLeader, above).own.single().reports.any { it.participantId == "p-philip" })
        assertTrue(fieldServiceSections(monthWithUnsentLeader, above).own.single().reports.any { it.participantId == "p-philip" })
        assertFalse(fieldServiceAnyRowEditable(monthWithSentLeader, fieldServiceSections(monthWithSentLeader, above), canWrite = true))
        assertFalse(fieldServiceAnyRowEditable(monthWithUnsentLeader, fieldServiceSections(monthWithUnsentLeader, above), canWrite = true))
        assertTrue(fieldServiceAnyRowEditable(leaderMonth, fieldServiceSections(leaderMonth, above), canWrite = true))
    }

    // ---- what he fills in follows the app-report rules (kept 8, kept 9) ----------------------

    @Test
    fun `a leader's fill-in is checked with the rules of a report sent from an app, naming the publisher`() {
        val sipho = leaderMonth.reports[1].toEditable()
        fun leaderSave(row: za.org.congregationassistant.ui.screens.EditableReport) =
            listOf(leaderMonth.reports[0].toEditable(), row).validateReportsForSave(groupLeaderAccess = true)

        // More than 744 hours (a typo of 7500 for 75.00) is refused here, not by the whole batch.
        listOf("800", "7500", "744.5").forEach { hours ->
            val error = leaderSave(sipho.copy(ministry = true, pioneerAux = true, hours = hours)).error
            assertEquals(hours, "Enter hours for Sipho Zulu as a number from 0 to 744, for example 12 or 12.5.", error)
        }
        assertNull(leaderSave(sipho.copy(ministry = true, pioneerAux = true, hours = "744")).error)
        // Hours only from a pioneer or an auxiliary pioneer (Sipho is neither).
        assertEquals(
            "Only pioneers and auxiliary pioneers report hours. Clear the hours for Sipho Zulu, or tick Auxiliary pioneer.",
            leaderSave(sipho.copy(ministry = true, hours = "5")).error,
        )
        val pioneer = leaderMonth.reports[1].copy(pioneerStatus = "regular").toEditable()
        assertEquals("75", leaderSave(pioneer.copy(hours = "75")).inputs.single().hours)
        // Bible studies, hours or auxiliary pioneering tick "Shared in the ministry" by itself,
        // as the publisher's own form does.
        listOf(
            sipho.copy(bibleStudies = "2"),
            sipho.copy(pioneerAux = true, hours = "30"),
            sipho.copy(pioneerAux = true),
            pioneer.copy(hours = "12.5"),
        ).forEach { row ->
            val input = leaderSave(row).inputs.single()
            assertTrue(row.toString(), input.ministry)
        }
        // Remarks are never part of his fill-in: alone they are nothing to send, and beside a
        // report they are sent empty.
        assertEquals("No changes to save.", leaderSave(sipho.copy(remarks = "Was ill")).error)
        assertEquals("", leaderSave(sipho.copy(bibleStudies = "1", remarks = "Was ill")).inputs.single().remarks)

        // An administrator's page keeps its own checks: wider hours, ministry as ticked.
        val adminRow = sipho.copy(bibleStudies = "2", hours = "800")
        val admin = listOf(adminRow).validateReportsForSave(groupLeaderAccess = false)
        assertNull(admin.error)
        assertFalse(admin.inputs.single().ministry)
        assertEquals("800", admin.inputs.single().hours)
    }

    @Test
    fun `WordPress's words are shown when it refuses what a leader typed, and the rows stay`() {
        val errors = fixture.getJSONObject("errors")
        val closed = errors.getJSONObject("monthClosed")
        val closedMessage = "Reports can be sent only for last month or this month."
        assertEquals(
            closedMessage,
            groupLeaderSaveFailureMessage(ApiException(closed.getInt("status"), "clm_" + closed.getString("code"), closedMessage)),
        )
        val rules = errors.getJSONObject("fillInRules")
        for (index in 0 until rules.getJSONArray("codes").length()) {
            val code = "clm_" + rules.getJSONArray("codes").getString(index)
            assertEquals(code, "Tick it.", groupLeaderSaveFailureMessage(ApiException(rules.getInt("status"), code, "Tick it.")))
        }
        // More than 744 hours is WordPress's general validation error, shown in its words too
        // (the generic "Please try again" never says what to change).
        val tooMany = ApiException(400, "clm_invalid_request", "hours must be between 0 and 744.")
        assertEquals("hours must be between 0 and 744.", groupLeaderSaveFailureMessage(tooMany))
        assertEquals("The request could not be completed. Please try again.", tooMany.userMessage)
        // Anything else shows as usual.
        assertNull(groupLeaderSaveFailureMessage(ApiException(500, "clm_internal_error", "Internal error.")))
        assertNull(groupLeaderSaveFailureMessage(ApiException(409, "clm_report_already_sent", "Sent.")))
        assertNull(groupLeaderSaveFailureMessage(ApiException(400, "clm_invalid_request", "")))
        assertNull(groupLeaderSaveFailureMessage(IOException("offline")))
        val save = viewModelSource().substringAfter("fun saveFieldServiceReports(").substringBefore("\n    fun shareFieldServiceReport(")
        assertTrue(save.contains("state = state.copy(error = groupLeaderSaveFailureMessage(failure).takeIf { leader } ?: readable(failure))"))
    }

    // ---- months he may no longer fill in ----------------------------------------------------

    @Test
    fun `a closed month reads as not sent, with nothing to fill in and no Save`() {
        // WordPress marks every row of a month other than last month or this month canEdit false.
        val closed = leaderMonth.copy(month = 8, reports = leaderMonth.reports.map { it.copy(month = 8, canEdit = false) })
        val (thandi, sipho) = closed.reports

        assertFalse(fieldServiceRowEditable(closed, sipho, canWrite = true))
        assertEquals(FieldServiceRowSentState.SENT, fieldServiceRowSentState(closed, thandi))
        assertEquals(FieldServiceRowSentState.MISSING, fieldServiceRowSentState(closed, sipho))
        val sections = fieldServiceSections(closed)
        val today = LocalDate.of(2026, 12, 4)
        assertEquals(GroupLeaderPageFoot.CLOSED, groupLeaderPageFoot(closed, sections, canWrite = true, today = today))
        // An open month with a missing report offers Save; one with every report sent says so.
        assertEquals(
            GroupLeaderPageFoot.SAVE,
            groupLeaderPageFoot(leaderMonth, fieldServiceSections(leaderMonth), canWrite = true, today = today),
        )
        val allSent = leaderMonth.copy(reports = listOf(leaderMonth.reports[0]))
        assertEquals(
            GroupLeaderPageFoot.ALL_SENT,
            groupLeaderPageFoot(allSent, fieldServiceSections(allSent), canWrite = true, today = today),
        )
        // A typed row is not carried into a month that can no longer be filled in.
        val typed = leaderMonth.reports.map { it.toEditable() }.map { if (it.report.id == null) it.copy(bibleStudies = "2") else it }
        val carried = carryTypedGroupReports(typed, leaderMonth.reports.map { it.copy(canEdit = false) }, groupLeaderAccess = true)
        assertEquals("", carried[1].bibleStudies)
    }

    @Test
    fun `a month still to come reads as not started, not closed`() {
        // The arrows step past this month; WordPress marks such a month's rows canEdit false too.
        fun monthOf(year: Int, month: Int) = leaderMonth.copy(
            year = year,
            month = month,
            reports = leaderMonth.reports.map { it.copy(year = year, month = month, canEdit = false) },
        )
        fun foot(month: FieldServiceMonth, today: LocalDate) =
            groupLeaderPageFoot(month, fieldServiceSections(month), canWrite = true, today = today)
        val today = LocalDate.of(2026, 12, 4)

        assertEquals(GroupLeaderPageFoot.NOT_STARTED, foot(monthOf(2027, 1), today))
        assertEquals(GroupLeaderPageFoot.NOT_STARTED, foot(monthOf(2027, 6), today))
        // Before last month: closed.
        assertEquals(GroupLeaderPageFoot.CLOSED, foot(monthOf(2026, 10), today))
        // Around midnight on the 1st the site's day can differ from the phone's. A month the site
        // has not opened yet still reads as not started; one it has already closed, as closed.
        assertEquals(GroupLeaderPageFoot.NOT_STARTED, foot(monthOf(2026, 12), LocalDate.of(2026, 12, 1)))
        assertEquals(GroupLeaderPageFoot.CLOSED, foot(monthOf(2026, 11), LocalDate.of(2026, 12, 31)))
        assertEquals("Reports for this month can be filled in from the 1st.", GROUP_LEADER_MONTH_NOT_STARTED_MESSAGE)
        // The page shows it in place of Save.
        val screen = Files.readString(
            findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/screens/FieldServiceScreen.kt"),
        )
        assertTrue(screen.contains("groupLeaderPageFoot(month, sections, canWrite, today)"))
        assertTrue(screen.contains("} else if (leaderFoot == GroupLeaderPageFoot.NOT_STARTED) {"))
    }

    // ---- a failed save keeps its message (review 2) -----------------------------------------

    @Test
    fun `a failed save's message stays when a month read asked for meanwhile follows it`() {
        // The read asked for while the save ran starts before the message is shown, since a read
        // clears the page's message as it starts ...
        val save = viewModelSource().substringAfter("fun saveFieldServiceReports(").substringBefore("\n    fun shareFieldServiceReport(")
        val failed = save.substringAfter("} else {")
        val readAt = failed.indexOf("readPendingGroupMonth()")
        val errorAt = failed.indexOf("state = state.copy(error = groupLeaderSaveFailureMessage(failure).takeIf { leader } ?: readable(failure))")
        val savingEndsAt = failed.indexOf("state = state.copy(fieldServiceSaving = false)")
        assertTrue(savingEndsAt in 0 until readAt)
        assertTrue(readAt in 0 until errorAt)
        // ... and its answer leaves the message alone, so the page still says why nothing was saved.
        val closedMessage = "Only last month's and this month's reports can be filled in here."
        val shown = leaderPhone().copy(fieldServiceLoading = true, error = closedMessage)
            .afterFieldServiceRefresh("dev-philip", "dev-philip", Result.success(leaderMonth), null, { "x" })
        assertEquals(closedMessage, shown?.error)
        assertFalse(shown?.fieldServiceLoading ?: true)
    }

    // ---- the top bar while the month is read (review 3) -------------------------------------

    @Test
    fun `the top bar shows the month's read as a refresh under way`() {
        val app = Files.readString(findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/CongregationAssistantApp.kt"))
        val refreshing = app.substringAfter("refreshing = when (surface) {").substringBefore("bottomBar = {")
        assertTrue(refreshing.contains("(surface.tab == AppTab.FIELD_SERVICE && state.fieldServiceLoading) ||"))
    }

    // ---- a refusal newer than the load's GET /me (review 5) ---------------------------------

    @Test
    fun `a full load whose GET me answered before a refusal does not bring the group back`() {
        val dropped = leaderProfile.copy(groupLeader = null)

        // /me answered, then WordPress said he leads no group: the answer's group stays out.
        assertNull(profileAfterParticipantLoad(leaderProfile, dropped, refusedSinceAnswer = true)?.groupLeader)
        assertEquals(leaderProfile.participant, profileAfterParticipantLoad(leaderProfile, dropped, refusedSinceAnswer = true)?.participant)
        // /me answered after the refusal (or none came): it is taken as it is.
        assertEquals(leaderProfile, profileAfterParticipantLoad(leaderProfile, dropped, refusedSinceAnswer = false))
        // /me failed: the shown profile stays, which the refusal already left without the group.
        assertEquals(dropped, profileAfterParticipantLoad(null, dropped, refusedSinceAnswer = true))
        // The view model counts refusals and notes the count as /me answers.
        val source = viewModelSource()
        val refusal = source.substringAfter("private fun handleGroupLeaderRefusal(").substringBefore("fun pdfShareHandled(")
        assertTrue(refusal.contains("groupLeaderRefusals += 1"))
        val participantLoad = source.substringAfter("private suspend fun loadParticipantData(")
            .substringBefore("private fun loadedTerritoryServant(")
        assertTrue(participantLoad.contains("captureRequest { fetchProfile(deviceId) }.also { refusalsWhenProfileAnswered = groupLeaderRefusals }"))
        assertTrue(participantLoad.contains("refusedSinceAnswer = refusalsWhenProfileAnswered != groupLeaderRefusals,"))
    }

    private fun viewModelSource(): String = Files.readString(
        findRepositoryFile("android-app/app/src/main/java/za/org/congregationassistant/ui/AppViewModel.kt"),
    )

    private fun profile(name: String): DeviceProfile = JsonCodec.profile(
        JSONObject(fixture.getJSONObject(name).toString())
            .put("accessExpiresAt", "2030-01-01 00:15:00")
            .put("refreshExpiresAt", "2030-01-31 00:00:00")
            .toString(),
        expectedMode = DeviceMode.PARTICIPANT,
    )

    private fun findRepositoryFile(relativePath: String): Path {
        val start = Path.of(System.getProperty("user.dir")).toAbsolutePath()
        return generateSequence(start) { it.parent }
            .map { it.resolve(relativePath) }
            .firstOrNull(Files::isRegularFile)
            ?: error("Could not find repository file: $relativePath")
    }
}
