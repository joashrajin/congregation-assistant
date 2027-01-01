package za.org.congregationassistant.ui

import java.lang.reflect.Modifier
import java.time.YearMonth
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import za.org.congregationassistant.data.AppConnections
import za.org.congregationassistant.data.AttendanceMonth
import za.org.congregationassistant.data.CongregationMessages
import za.org.congregationassistant.data.ConnectLinkOverview
import za.org.congregationassistant.data.ConnectLinkPerson
import za.org.congregationassistant.data.CreatedConnectLink
import za.org.congregationassistant.data.CreatedWebCode
import za.org.congregationassistant.data.DeviceMode
import za.org.congregationassistant.data.DeviceProfile
import za.org.congregationassistant.data.Directory
import za.org.congregationassistant.data.EmergencyFamily
import za.org.congregationassistant.data.EmergencyOverview
import za.org.congregationassistant.data.EmergencyParticipantOption
import za.org.congregationassistant.data.Family
import za.org.congregationassistant.data.FamilyList
import za.org.congregationassistant.data.FieldServiceMonth
import za.org.congregationassistant.data.HallDutyPlan
import za.org.congregationassistant.data.OwnAssignments
import za.org.congregationassistant.data.ParticipantIdentity
import za.org.congregationassistant.data.PublisherRequests
import za.org.congregationassistant.data.RecentAttendance
import za.org.congregationassistant.data.RecentAttendanceMeeting
import za.org.congregationassistant.data.Schedule
import za.org.congregationassistant.notifications.NotificationAccess

/** What an administrator phone keeps on screen once it has no screen lock. */
class AdminLockBlockStateTest {
    private val scopes = listOf(
        SCHEDULE_READ_SCOPE,
        ASSIGNMENTS_SELF_SCOPE,
        FIELD_SERVICE_READ_SCOPE,
        ATTENDANCE_READ_SCOPE,
        PARTICIPANTS_READ_SCOPE,
        EMERGENCY_READ_SCOPE,
    )
    private val session = AppSession("device-1", DeviceMode.ADMIN, scopes)

    /** The fields that stay; every other field goes back to what an empty state holds. */
    /** Set, not cleared, by the wipe: see AppUiState.connectedDataWiped. */
    private val wipedMarker = "connectedDataWiped"

    private val kept = setOf(
        "session",
        "tab",
        "scheduleRevision",
        "reminders",
        "offlineMaps",
        "storage",
        "messageSentCount",
        "messageNotifications",
        "notificationAccess",
        "textScale",
        // No data: a save on its way still goes on, and its answer clears it.
        "directorySaving",
    )

    private val loaded = AppUiState(
        session = session,
        profile = DeviceProfile(
            deviceId = "device-1",
            mode = DeviceMode.ADMIN,
            scopes = scopes,
            participant = ParticipantIdentity("p-1", "Pat Example"),
            accessExpiresAt = "2030-01-01 00:00:00",
            refreshExpiresAt = "2030-01-01 00:00:00",
        ),
        schedule = Schedule("2026-10-12", "2026-11-08", emptyList(), emptyList(), emptyList()),
        scheduleRevision = 7L,
        ownAssignments = OwnAssignments("2026-10-12", "2026-11-08", emptyList(), emptyList(), emptyList(), emptyList()),
        territoryRequests = emptyList(),
        territoryRequestCards = emptyList(),
        fieldService = FieldServiceMonth(10, 2026, emptyList()),
        fieldServiceYear = 2026,
        fieldServiceMonthValue = 10,
        fieldServiceSaving = true,
        fieldServiceReportBusy = true,
        pdfShare = PdfShare("content://reports/1", "report.pdf", "October 2026"),
        publicTalkExport = PublicTalkExportUiState(busy = true),
        attendanceMonths = mapOf(YearMonth.of(2026, 10) to AttendanceMonth(10, 2026, emptyList(), graphs = true)),
        attendanceWeekStart = java.time.LocalDate.of(2026, 10, 12),
        attendanceSaving = true,
        memorial = MemorialUiState(2026, saving = true),
        attendanceGraphShown = true,
        attendanceGraph = AttendanceGraphUiState(
            view = AttendanceGraphView.EVERY_MEETING,
            selectedServiceYear = 2027,
            currentServiceYear = 2027,
            recent = RecentAttendance(
                "2026-10-15",
                "2025-10-16",
                "2026-10-15",
                listOf(RecentAttendanceMeeting("midweek", "2026-10-12", "2026-10-15", 104, skipped = false, circuitVisit = false)),
            ),
            recentMonths = 3,
            loading = true,
        ),
        territoryActionSaving = true,
        directory = Directory(emptyList(), emptyList()),
        emergency = EmergencyOverview(emptyList(), emptyList()),
        emergencyContacts = EmergencyContactsUiState(EmergencyFamily("f-1", 1, "Example", 3, true, false)),
        emergencyManage = EmergencyManageUiState(
            participants = listOf(EmergencyParticipantOption("p-1", 1, "Pat", "Example")),
            showFamilyEditor = true,
        ),
        families = FamiliesUiState(
            list = FamilyList(emptyList(), listOf(Family("f-1", 1, "Group 1", "Example family", emptyList()))),
            dialog = FamilyDialog.Add,
        ),
        selfEmergency = SelfEmergencyUiState(overOverview = true),
        directorySaving = true,
        tab = AppTab.DIRECTORY,
        loading = true,
        pairing = true,
        error = "An earlier error",
        notice = "An earlier notice",
        adminDataFresh = true,
        reminders = ParticipantReminderUiState(available = true, dailyEnabled = true),
        selfReports = SelfReportUiState(),
        pioneerHoursSummary = PioneerHoursSummaryUiState(PioneerHoursSummary(2026, 12, 120, 3000)),
        offlineMaps = OfflineMapsUiState(savedCount = 4, message = "4 maps saved"),
        savedScheduleAt = "2026-10-15 07:00:00",
        savedOverviewAt = "2026-10-14 07:00:00",
        offlineMessage = "No connection",
        storage = StorageUiState(keepOfflineCopy = false, savedCopyBytes = 2048, mapsBytes = 4096),
        messages = CongregationMessages(emptyList(), canSend = true, version = "v1"),
        messageSending = true,
        publicTalkSaving = true,
        editingPublicTalkId = "talk-1",
        addingPublicTalk = true,
        publicTalkEditError = "An edit error",
        messageSentCount = 3,
        hallDuties = HallDutyPlan(true, 1, "2026-10-12", "2026-10-12", "Example North", emptyList(), emptyList()),
        editingHallWeek = "2026-10-12",
        hallDutySaving = true,
        hallDutyError = "A hall error",
        hiddenMessageIds = setOf("m-1"),
        messageNotifications = MessageNotificationUiState(enabled = false, promptDismissed = true),
        notificationAccess = NotificationAccessUiState(
            status = NotificationAccess.REFUSED,
            askedOnConnection = true,
            askedThisRun = true,
        ),
        connectLinks = ConnectLinkOverview(listOf(ConnectLinkPerson("p-1", "Pat Example", "Group 1")), emptyList()),
        connectLinkBusy = true,
        createdConnectLink = CreatedConnectLink("link-1", "https://example.test/clm/connect/#c=x", "2030-01-02 12:00:00", "Pat Example"),
        createdWebCode = CreatedWebCode("code-1", "7KQ4M9X2B6TD", "https://example.test/clm/app/", "2030-01-02 12:00:00", "Pat Example"),
        publisherRequests = PublisherRequests(listOf("midweek"), 14, emptyList(), emptyList()),
        requestsBusy = true,
        requestsHistoryUnavailable = true,
        appConnections = AppConnections(emptyList()),
        connectionsBusy = true,
        connectionsError = "A connections error",
        textScale = TextScale.LARGE,
    )

    @Test
    fun `everything from the site is cleared and only the connection and phone settings stay`() {
        val cleared = loaded.withoutConnectedData()
        val empty = AppUiState()
        val fields = AppUiState::class.java.declaredFields.filterNot { Modifier.isStatic(it.modifiers) }
        // The list below must name real fields, or a rename would quietly stop keeping one.
        assertTrue(kept.all { name -> fields.any { it.name == name } })
        for (field in fields) {
            field.isAccessible = true
            if (field.name == wipedMarker) continue
            if (field.name in kept) {
                assertEquals(field.name, field.get(loaded), field.get(cleared))
            } else {
                assertEquals(field.name, field.get(empty), field.get(cleared))
            }
        }
        // The one thing added: a dialog open on the cleared data goes with it, unlike one
        // restored in a new process, which waits for the data to load.
        assertTrue(fields.any { it.name == wipedMarker })
        assertFalse(loaded.connectedDataWiped)
        assertTrue(cleared.connectedDataWiped)
        // The example really had something in the fields that matter most.
        for (name in listOf("profile", "schedule", "ownAssignments", "fieldService", "attendanceMonths",
            "attendanceGraph", "attendanceGraphShown", "directory", "emergency", "emergencyContacts", "emergencyManage", "families",
            "selfEmergency", "messages",
            "hallDuties", "selfReports", "pioneerHoursSummary", "pdfShare", "publicTalkExport", "connectLinks", "createdConnectLink", "createdWebCode",
            "publisherRequests", "appConnections", "connectionsError")) {
            val field = fields.first { it.name == name }
            assertNotEquals(name, field.get(empty), field.get(loaded))
        }
    }

    @Test
    fun `a screen that needs loaded data gives way to the default one`() {
        // Hall duties is listed only while its data says this phone may use it.
        assertEquals(AppTab.ASSIGNMENTS, loaded.copy(tab = AppTab.HALL_DUTIES).withoutConnectedData().tab)
        // So is Requests, which needs the notices the schedule brings.
        assertEquals(AppTab.ASSIGNMENTS, loaded.copy(tab = AppTab.REQUESTS).withoutConnectedData().tab)
        // Connect stays on every administrator phone, without its connect links (they need the
        // role from the loaded profile) and without the connections it had loaded.
        val connect = loaded.copy(tab = AppTab.CONNECT).withoutConnectedData()
        assertEquals(AppTab.CONNECT, connect.tab)
        assertFalse(connect.canManageConnectLinks())
        assertNull(connect.appConnections)
        // A screen the connection's own scopes allow stays selected, and so does Settings. The
        // Notice board is one of them, and says that its notices are not there.
        val board = loaded.copy(tab = AppTab.MESSAGES).withoutConnectedData()
        assertEquals(AppTab.MESSAGES, board.tab)
        assertNull(board.messages)
        assertEquals(AppTab.DIRECTORY, loaded.withoutConnectedData().tab)
        // Families needs the emergency families too: they say that this account manages them.
        assertEquals(AppTab.ASSIGNMENTS, loaded.copy(tab = AppTab.FAMILIES).withoutConnectedData().tab)
        assertEquals(AppTab.SETTINGS, loaded.copy(tab = AppTab.SETTINGS).withoutConnectedData().tab)
        assertEquals(AppTab.PUBLIC_TALKS, loaded.copy(tab = AppTab.PUBLIC_TALKS).withoutConnectedData().tab)
    }

    @Test
    fun `clearing twice changes nothing more`() {
        val once = loaded.withoutConnectedData()
        assertEquals(once, once.withoutConnectedData())
    }
}
